<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_cache\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Database\Schema;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheFactoryInterface;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for CacheAnalyzer plugin.
 *
 * Tests cache analysis logic including backend detection, bin analysis,
 * cache tag usage scanning, and score calculation with mocked dependencies.
 *
 * @coversDefaultClass \Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class CacheAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The mocked module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * The mocked database connection.
   *
   * @var \Drupal\Core\Database\Connection&\PHPUnit\Framework\MockObject\MockObject
   */
  protected Connection $database;

  /**
   * The mocked cache factory.
   *
   * @var \Drupal\Core\Cache\CacheFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected CacheFactoryInterface $cacheFactory;

  /**
   * The mocked component builder.
   *
   * @var \Drupal\audit\Service\AuditComponentBuilder&\PHPUnit\Framework\MockObject\MockObject
   */
  protected AuditComponentBuilder $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer
   */
  protected CacheAnalyzer $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    // The code scan always excludes the audit module.
    $audit = $this->createMock(Extension::class);
    $audit->method('getPath')->willReturn('modules/custom/audit');
    $this->moduleHandler->method('getModule')->with('audit')->willReturn($audit);
    $this->database = $this->createMock(Connection::class);
    $this->cacheFactory = $this->createMock(CacheFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'cache',
      'label' => 'Cache Audit',
      'description' => 'Analyzes cache bins, backend configuration, page cache settings, and cache tag usage in custom code.',
      'menu_title' => 'Cache',
      'output_directory' => 'cache',
      'weight' => 3,
    ];

    $this->analyzer = new CacheAnalyzer(
      [],
      'cache',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('cacheFactory', $this->cacheFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('appRoot', '/tmp/test-app-root');

    // Mock cache tags checksum service (defaults to database backend class).
    $cacheTagsChecksum = $this->createMock(CacheTagsChecksumInterface::class);
    $this->setProtectedProperty('cacheTagsChecksum', $cacheTagsChecksum);

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Replaces the analyzer with one whose given methods are stubbed.
   *
   * @param list<non-empty-string> $methods
   *   The methods to stub.
   *
   * @return \Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer&\PHPUnit\Framework\MockObject\MockObject
   *   The analyzer, with the dependencies of the regular one.
   */
  protected function stubAnalyzerMethods(array $methods): CacheAnalyzer {
    $analyzer = $this->getMockBuilder(CacheAnalyzer::class)
      ->setConstructorArgs([[], 'cache', ['id' => 'cache']])
      ->onlyMethods($methods)
      ->getMock();
    $dependencies = [
      'configFactory',
      'moduleHandler',
      'database',
      'cacheFactory',
      'ui',
      'appRoot',
      'cacheTagsChecksum',
      'stringTranslation',
    ];
    foreach ($dependencies as $name) {
      $property = new \ReflectionProperty(CacheAnalyzer::class, $name);
      $property->setValue($analyzer, $property->getValue($this->analyzer));
    }
    $this->analyzer = $analyzer;
    return $analyzer;
  }

  /**
   * Tests that the cachetags table is only analyzed when it is used.
   *
   * @param string $backend
   *   The backend that stores the cache tag invalidations.
   * @param array<string, int>|null $redis_tags
   *   The tags read from Redis.
   * @param string $unavailable_code
   *   The informational code reported instead of the analysis.
   *
   * @covers ::analyzeCacheTagInvalidations
   * @covers ::readCacheTagsFromActiveBackend
   * @dataProvider unusedCachetagsTableProvider
   */
  #[DataProvider('unusedCachetagsTableProvider')]
  public function testUnusedCachetagsTableIsNotAnalyzed(string $backend, ?array $redis_tags, string $unavailable_code): void {
    $analyzer = $this->stubAnalyzerMethods([
      'detectCacheTagBackend',
      'getCachetagsRowCount',
      'readCacheTagsFromDatabase',
      'readCacheTagsFromRedis',
    ]);
    $analyzer->method('detectCacheTagBackend')->willReturn($backend);
    // Rows left by the database backend, before Redis or Memcache was used.
    $analyzer->method('getCachetagsRowCount')->willReturn(80000);
    $analyzer->expects($this->never())->method('readCacheTagsFromDatabase');
    $analyzer->method('readCacheTagsFromRedis')->willReturn($redis_tags);

    $result = $this->invokeProtectedMethod('analyzeCacheTagInvalidations');

    $codes = array_column($result['results'], 'code');
    $this->assertContains('CACHETAGS_TABLE_UNUSED', $codes);
    $this->assertContains($unavailable_code, $codes);
    $this->assertNotContains('CACHETAGS_TABLE_BLOAT', $codes);
    $this->assertSame(0, $result['summary']['errors']);
    $this->assertSame(0, $result['summary']['warnings']);
  }

  /**
   * Data provider for testUnusedCachetagsTableIsNotAnalyzed().
   *
   * @return array<string, array{string, array<string, int>|null, string}>
   *   The backend, the tags read from Redis and the expected info code.
   */
  public static function unusedCachetagsTableProvider(): array {
    return [
      'memcache' => ['memcache', NULL, 'CACHETAGS_UNAVAILABLE'],
      'unknown backend' => ['unknown', NULL, 'CACHETAGS_UNAVAILABLE'],
      'redis with entity tags only' => ['redis', ['node:1' => 3], 'CACHETAGS_EMPTY'],
    ];
  }

  /**
   * Tests that a large cachetags table is reported with the database backend.
   *
   * @covers ::analyzeCacheTagInvalidations
   */
  public function testCachetagsTableBloatCountsEveryRow(): void {
    $analyzer = $this->stubAnalyzerMethods([
      'detectCacheTagBackend',
      'getCachetagsRowCount',
      'readCacheTagsFromDatabase',
    ]);
    $analyzer->method('detectCacheTagBackend')->willReturn('database');
    $analyzer->method('getCachetagsRowCount')->willReturn(1000000);
    // Only analyzed tags are read, none on this site.
    $analyzer->method('readCacheTagsFromDatabase')->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeCacheTagInvalidations');

    $codes = array_column($result['results'], 'code');
    $this->assertContains('CACHETAGS_TABLE_BLOAT', $codes);
    $this->assertNotContains('CACHETAGS_TABLE_UNUSED', $codes);
    $this->assertSame(1, $result['summary']['errors']);
  }

  /**
   * Runs analyzeCacheTagInvalidations() against a stored snapshot.
   *
   * @param array<string, mixed>|null $stored
   *   The stored snapshot, or NULL for none.
   * @param \Drupal\Core\State\StateInterface&\PHPUnit\Framework\MockObject\MockObject $state
   *   The state mock, with its expectations already set.
   *
   * @return array<string, mixed>
   *   The analysis result.
   */
  protected function runTagInvalidationAnalysis(?array $stored, StateInterface $state): array {
    $analyzer = $this->stubAnalyzerMethods([
      'detectCacheTagBackend',
      'getCachetagsRowCount',
      'readCacheTagsFromDatabase',
    ]);
    $analyzer->method('detectCacheTagBackend')->willReturn('database');
    $analyzer->method('getCachetagsRowCount')->willReturn(10);
    $analyzer->method('readCacheTagsFromDatabase')->willReturn([
      'node_list' => 100,
      'config:system.site' => 20,
      'user_list' => 10,
      'node:5' => 9,
    ]);
    $state->method('get')->with('audit_cache.cachetag_snapshot')->willReturn($stored);
    $this->setProtectedProperty('state', $state);

    return $this->invokeProtectedMethod('analyzeCacheTagInvalidations');
  }

  /**
   * Characterizes the analysis without a previous snapshot.
   *
   * @covers ::analyzeCacheTagInvalidations
   */
  public function testAnalyzeCacheTagInvalidationsFirstSnapshot(): void {
    $state = $this->createMock(StateInterface::class);
    $state->expects($this->once())->method('set')->with(
      'audit_cache.cachetag_snapshot',
      $this->callback(function (array $value): bool {
        $tags = ['node_list' => 100, 'config:system.site' => 20, 'user_list' => 10];
        return $value['tags'] === $tags && abs($value['timestamp'] - time()) < 5;
      }),
    );

    $result = $this->runTagInvalidationAnalysis(NULL, $state);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('CACHETAGS_BACKEND_DETECTED', $codes);
    $this->assertSame(['CACHETAGS_SOURCES', 'SNAPSHOT_FIRST', 'TAG_INVALIDATION_DATA'], array_slice($codes, -3));
    $by_code = array_column($result['results'], NULL, 'code');
    $this->assertSame(['Database' => 3], $by_code['CACHETAGS_SOURCES']['details']['source_counts']);
    $this->assertFalse($by_code['SNAPSHOT_FIRST']['details']['has_previous']);
    $this->assertTrue($by_code['SNAPSHOT_FIRST']['details']['snapshot_saved']);
    $this->assertSame(
      'First snapshot saved. Run the audit again to see deltas grow over time. Snapshot renews after 12 h.',
      $by_code['SNAPSHOT_FIRST']['message'],
    );
    $data = $by_code['TAG_INVALIDATION_DATA']['details'];
    $this->assertSame(3, $data['total_tags']);
    $this->assertSame(130, $data['total_invalidations']);
    $this->assertSame(0, $data['total_delta']);
    $this->assertSame(43.33, $data['average_invalidations']);
    $this->assertSame(0.0, $data['frequency_per_hour']);
    $this->assertSame(
      [['node_list', 100, 0], ['config:system.site', 20, 0], ['user_list', 10, 0]],
      array_map(fn(array $t): array => [$t['tag'], $t['invalidations'], $t['delta']], $data['tags']),
    );
    $this->assertSame('3 cache tags, 130 total invalidations (avg 43.3/tag).', $by_code['TAG_INVALIDATION_DATA']['message']);
    $this->assertCount($result['summary']['errors'] + $result['summary']['warnings'] + $result['summary']['notices'], array_filter(
      $result['results'],
      fn(array $r): bool => in_array($r['severity'], ['error', 'warning', 'notice'], TRUE),
    ));
  }

  /**
   * Characterizes the analysis against a young and an old snapshot.
   *
   * @param int $age
   *   Age of the stored snapshot in seconds.
   * @param string $code
   *   The expected snapshot status code.
   * @param bool $saved
   *   Whether the snapshot is overwritten.
   *
   * @covers ::analyzeCacheTagInvalidations
   * @dataProvider snapshotAgeProvider
   */
  #[DataProvider('snapshotAgeProvider')]
  public function testAnalyzeCacheTagInvalidationsWithSnapshot(int $age, string $code, bool $saved): void {
    $state = $this->createMock(StateInterface::class);
    $state->expects($saved ? $this->once() : $this->never())->method('set');
    $stored = [
      'timestamp' => time() - $age,
      'tags' => ['node_list' => 40, 'config:system.site' => 20, 'user_list' => 4, 'gone' => 3],
    ];

    $result = $this->runTagInvalidationAnalysis($stored, $state);

    $codes = array_column($result['results'], 'code');
    $this->assertContains($code, $codes);
    $by_code = array_column($result['results'], NULL, 'code');
    $this->assertTrue($by_code[$code]['details']['has_previous']);
    $this->assertSame($saved, $by_code[$code]['details']['snapshot_saved']);
    $this->assertEqualsWithDelta($age, $by_code[$code]['details']['snapshot_age_seconds'], 5);
    $data = $by_code['TAG_INVALIDATION_DATA']['details'];
    $this->assertSame(66, $data['total_delta']);
    $this->assertSame(
      [['node_list', 100, 60], ['user_list', 10, 6], ['config:system.site', 20, 0]],
      array_map(fn(array $t): array => [$t['tag'], $t['invalidations'], $t['delta']], $data['tags']),
    );
    $this->assertEqualsWithDelta(66 / ($age / 3600), $data['frequency_per_hour'], 0.2);
    $this->assertStringContainsString('66 invalidations', $by_code[$code]['message']);
  }

  /**
   * Data provider for testAnalyzeCacheTagInvalidationsWithSnapshot().
   *
   * @return array<string, array{int, string, bool}>
   *   The snapshot age, the expected code and whether it is overwritten.
   */
  public static function snapshotAgeProvider(): array {
    return [
      'young snapshot is kept' => [7200, 'SNAPSHOT_ACTIVE', FALSE],
      'old snapshot is renewed' => [50000, 'SNAPSHOT_RENEWED', TRUE],
    ];
  }

  /**
   * Replaces the component builder with a stub that records what it builds.
   *
   * Each component becomes a small array, so tests assert the literal
   * structure the analyzer assembles.
   */
  protected function stubComponentBuilder(): void {
    $ui = $this->createMock(AuditComponentBuilder::class);
    $ui->method('message')->willReturnCallback(fn($text, $type = 'info') => ['message', $text, $type]);
    $ui->method('badge')->willReturnCallback(fn($label, $type) => '[badge:' . $label . ':' . $type . ']');
    $ui->method('itemName')->willReturnCallback(fn($label) => '[name:' . $label . ']');
    $ui->method('cell')->willReturnCallback(fn($content, $options = []) => ['cell', $content, $options]);
    $ui->method('row')->willReturnCallback(fn($cells, $severity = NULL) => ['row', $cells, $severity]);
    $ui->method('header')->willReturnCallback(
      fn($label, $align = 'left', $width = '') => ['header', strip_tags($label), $width],
    );
    $ui->method('table')->willReturnCallback(fn($headers, $rows) => ['table', $headers, $rows]);
    $this->setProtectedProperty('ui', $ui);
    $date_formatter = $this->createMock(DateFormatterInterface::class);
    $date_formatter->method('format')->willReturnCallback(fn(int $ts, string $type) => $type . ':' . $ts);
    $this->setProtectedProperty('dateFormatter', $date_formatter);
  }

  /**
   * Tests the tag invalidations section for the unavailable/empty states.
   *
   * @param array<int, array<string, mixed>> $results
   *   The tag_invalidations results.
   * @param array<string, mixed> $expected
   *   The expected render array.
   *
   * @covers ::buildTagInvalidations
   * @dataProvider tagInvalidationsEmptyProvider
   */
  #[DataProvider('tagInvalidationsEmptyProvider')]
  public function testBuildTagInvalidationsEmptyStates(array $results, array $expected): void {
    $this->stubComponentBuilder();

    $build = $this->invokeProtectedMethod('buildTagInvalidations', [['tag_invalidations' => ['results' => $results]]]);

    $this->assertSame($expected, $build);
  }

  /**
   * Data provider for testBuildTagInvalidationsEmptyStates().
   *
   * @return array<string, array{array<int, array<string, mixed>>, array<string, mixed>}>
   *   The results and the expected render array.
   */
  public static function tagInvalidationsEmptyProvider(): array {
    return [
      'no section data' => [[], ['message' => ['message', 'No cache tag invalidation data.', 'info']]],
      'empty tags' => [
        [['code' => 'CACHETAGS_EMPTY', 'message' => 'None <b>here</b>']],
        ['message' => ['message', 'None &lt;b&gt;here&lt;/b&gt;', 'info']],
      ],
      'unavailable table' => [
        [['code' => 'CACHETAGS_TABLE_UNAVAILABLE']],
        ['message' => ['message', 'No data.', 'info']],
      ],
      'empty after other items' => [
        [['code' => 'CACHETAGS_BACKEND_DETECTED'], ['code' => 'CACHETAGS_EMPTY', 'message' => 'Empty']],
        ['message' => ['message', 'Empty', 'info']],
      ],
      'only a backend item' => [
        [['code' => 'CACHETAGS_BACKEND_DETECTED']],
        ['message' => ['message', 'No cache tag invalidation data.', 'info']],
      ],
    ];
  }

  /**
   * Builds the results of an analysis for the tag invalidations section.
   *
   * @param bool $previous
   *   Whether a previous snapshot exists.
   *
   * @return array<string, mixed>
   *   The files array.
   */
  protected function tagInvalidationFiles(bool $previous): array {
    $results = [
      ['code' => 'CACHETAGS_BACKEND_DETECTED', 'message' => 'Backend'],
      [
        'code' => $previous ? 'SNAPSHOT_ACTIVE' : 'SNAPSHOT_FIRST',
        'message' => 'Snapshot <status>',
        'details' => [],
      ],
      [
        'code' => 'TAG_INVALIDATION_DATA',
        'message' => 'Data',
        'details' => [
          'total_tags' => 1234,
          'total_invalidations' => 56789,
          'total_delta' => 66,
          'average_invalidations' => 12.5,
          'frequency_per_hour' => 33.04,
          'tags' => [
            ['tag' => 'node_list', 'invalidations' => 100, 'delta' => 60, 'type' => 'Entity list', 'source' => 'Redis'],
          ],
          'type_distribution' => [
            'Entity list' => [
              'count' => 1500,
              'total_invalidations' => 2000,
              'total_delta' => 60,
              'sources' => ['Redis' => 3, 'Database (stale)' => 2],
            ],
          ],
          'snapshot' => [
            'has_previous' => $previous,
            'snapshot_timestamp' => 1000,
            'current_timestamp' => 8200,
            'snapshot_age_seconds' => 7200,
          ],
        ],
      ],
    ];
    return ['tag_invalidations' => ['results' => $results]];
  }

  /**
   * Characterizes the tag invalidations section with a previous snapshot.
   *
   * @covers ::buildTagInvalidations
   */
  public function testBuildTagInvalidationsWithDelta(): void {
    $this->stubComponentBuilder();

    $build = $this->invokeProtectedMethod('buildTagInvalidations', [$this->tagInvalidationFiles(TRUE)]);

    $this->assertSame(
      ['snapshot_status', 'summary', 'comparison', 'help', 'distribution_label', 'distribution', 'tags_label', 'tags'],
      array_keys($build),
    );
    $this->assertSame(['message', 'Snapshot &lt;status&gt;', 'info'], $build['snapshot_status']);
    $this->assertSame('<p>1,234 unique tags, 56,789 total invalidations.</p>', $build['summary']['#markup']);
    $this->assertSame(
      '<p><strong>Comparison period:</strong> short:1000 → short:8200 (2 h)<br><strong>Activity:</strong> 66 invalidations (33.0/hour)</p>',
      $build['comparison']['#markup'],
    );
    $this->assertSame(
      '<p><em>Hover over column headers for detailed explanations. Tags with entity IDs (node:42, user:1) are excluded to keep the table manageable.</em></p>',
      $build['help']['#markup'],
    );
    $this->assertSame(
      '<h4>Invalidations by tag type</h4><p>Groups tags by category to identify which area of the site generates the most cache clearing activity.</p>',
      $build['distribution_label']['#markup'],
    );
    $this->assertSame(
      '<h4>Cache tag detail (sorted by recent activity)</h4><p>Each row is one cache tag. Tags that invalidate frequently force Drupal to rebuild cached pages more often, reducing performance.</p>',
      $build['tags_label']['#markup'],
    );
    $this->assertSame(
      [
        'table',
        [
          ['header', 'Tag type', '30%'],
          ['header', 'Tag count', '10%'],
          ['header', 'Total inv.', '15%'],
          ['header', 'Source', '20%'],
          ['header', 'Since snapshot', '25%'],
        ],
        [
          [
            'row',
            [
              ['cell', 'Entity list', []],
              ['cell', '1,500', []],
              ['cell', '2,000', []],
              ['cell', 'Redis: 3, Database (stale): 2', []],
              ['cell', '+60', []],
            ],
            NULL,
          ],
        ],
      ],
      $build['distribution'],
    );
    $this->assertSame(
      [
        'table',
        [
          ['header', 'Cache tag', '25%'],
          ['header', 'Type', '12%'],
          ['header', 'Source', '13%'],
          ['header', 'Total inv.', '10%'],
          ['header', 'Since snapshot', '10%'],
          ['header', 'Inv./hour', '10%'],
          ['header', 'Status', '20%'],
        ],
        [
          [
            'row',
            [
              '[name:node_list]',
              ['cell', 'Entity list', []],
              ['cell', 'Redis', []],
              ['cell', '100', []],
              ['cell', '+60', []],
              ['cell', '30.0', []],
              ['cell', '[badge:High:warning]', []],
            ],
            'warning',
          ],
        ],
      ],
      $build['tags'],
    );
  }

  /**
   * Characterizes the tag invalidations section for a first snapshot.
   *
   * @covers ::buildTagInvalidations
   */
  public function testBuildTagInvalidationsFirstSnapshot(): void {
    $this->stubComponentBuilder();
    $files = $this->tagInvalidationFiles(FALSE);
    $files['tag_invalidations']['results'][2]['details']['type_distribution'] = [];
    $files['tag_invalidations']['results'][2]['details']['tags'] = [];

    $build = $this->invokeProtectedMethod('buildTagInvalidations', [$files]);

    $this->assertSame(['snapshot_status', 'summary', 'help'], array_keys($build));
    $this->assertSame(['message', 'Snapshot &lt;status&gt;', 'warning'], $build['snapshot_status']);

    $files = $this->tagInvalidationFiles(FALSE);
    unset($files['tag_invalidations']['results'][1]);
    $build = $this->invokeProtectedMethod('buildTagInvalidations', [$files]);
    $this->assertSame(
      ['summary', 'help', 'distribution_label', 'distribution', 'tags_label', 'tags'],
      array_keys($build),
    );
    $this->assertStringContainsString('Cache tag detail (sorted by total invalidations)', $build['tags_label']['#markup']);
    // Without a previous snapshot there are no delta columns.
    $this->assertCount(4, $build['distribution'][1]);
    $this->assertCount(5, $build['tags'][1]);
    $this->assertSame(['header', 'Status', '40%'], $build['tags'][1][4]);
  }

  /**
   * Characterizes a row of the tag detail table.
   *
   * @param array<string, mixed> $tag_info
   *   The tag data.
   * @param float $avg
   *   The average invalidations per tag.
   * @param bool $show_delta
   *   Whether the snapshot columns are shown.
   * @param int $period
   *   The snapshot period in seconds.
   * @param array<string, mixed> $expected
   *   The expected row.
   *
   * @covers ::buildTagDetailRow
   * @dataProvider tagDetailRowProvider
   */
  #[DataProvider('tagDetailRowProvider')]
  public function testBuildTagDetailRow(array $tag_info, float $avg, bool $show_delta, int $period, array $expected): void {
    $this->stubComponentBuilder();

    $row = $this->invokeProtectedMethod('buildTagDetailRow', [$tag_info, $avg, $show_delta, $period]);

    $this->assertSame($expected, $row);
  }

  /**
   * Data provider for testBuildTagDetailRow().
   *
   * @return array<string, array<int, mixed>>
   *   The tag, average, delta flag, period and expected row.
   */
  public static function tagDetailRowProvider(): array {
    $tag = ['tag' => 'node_list', 'invalidations' => 1000, 'delta' => 0, 'type' => 'Entity list', 'source' => 'Redis'];
    $normal = '[badge:Normal:success]';
    $high = '[badge:High:warning]';
    $excessive = '[badge:Excessive:error]';
    $row = fn(array $cells, ?string $severity): array => ['row', $cells, $severity];
    $base = fn(string $inv, array $source = ['cell', 'Redis', []]): array => [
      '[name:node_list]', ['cell', 'Entity list', []], $source, ['cell', $inv, []],
    ];
    return [
      'delta excessive' => [
        ['delta' => 1000] + $tag, 10.0, TRUE, 3600,
        $row([...$base('1,000'), ['cell', '+1,000', []], ['cell', '1,000.0', []], ['cell', $excessive, []]], 'error'),
      ],
      'delta high' => [
        ['delta' => 20] + $tag, 10.0, TRUE, 3600,
        $row([...$base('1,000'), ['cell', '+20', []], ['cell', '20.0', []], ['cell', $high, []]], 'warning'),
      ],
      'delta normal' => [
        ['delta' => 5] + $tag, 10.0, TRUE, 3600,
        $row([...$base('1,000'), ['cell', '+5', []], ['cell', '5.0', []], ['cell', $normal, []]], NULL),
      ],
      'delta without period counts as one hour' => [
        ['delta' => 50] + $tag, 10.0, TRUE, 0,
        $row([...$base('1,000'), ['cell', '+50', []], ['cell', '-', []], ['cell', $high, []]], 'warning'),
      ],
      'no delta stays normal even with a high ratio' => [
        $tag, 10.0, TRUE, 3600,
        $row([...$base('1,000'), ['cell', '0', []], ['cell', '-', []], ['cell', $normal, []]], NULL),
      ],
      'ratio excessive' => [
        ['invalidations' => 200] + $tag, 10.0, FALSE, 0,
        $row([...$base('200'), ['cell', $excessive, []]], 'error'),
      ],
      'ratio high' => [
        ['invalidations' => 50] + $tag, 10.0, FALSE, 0,
        $row([...$base('50'), ['cell', $high, []]], 'warning'),
      ],
      'ratio normal' => [
        ['invalidations' => 49] + $tag, 10.0, FALSE, 0,
        $row([...$base('49'), ['cell', $normal, []]], NULL),
      ],
      'no average' => [
        $tag, 0.0, FALSE, 0,
        $row([...$base('1,000'), ['cell', $normal, []]], NULL),
      ],
      'stale source raises a normal row' => [
        ['invalidations' => 49, 'source' => 'Database (stale)'] + $tag, 10.0, FALSE, 0,
        $row([...$base('49', ['cell', 'Database (stale)', ['status' => 'warning']]), ['cell', $normal, []]], 'warning'),
      ],
      'stale source keeps an error row' => [
        ['invalidations' => 200, 'source' => 'Database (stale)'] + $tag, 10.0, FALSE, 0,
        $row([...$base('200', ['cell', 'Database (stale)', ['status' => 'warning']]), ['cell', $excessive, []]], 'error'),
      ],
      'missing keys' => [
        [], 0.0, FALSE, 0,
        $row(['[name:]', ['cell', 'Other', []], ['cell', 'Unknown', []], ['cell', '0', []], ['cell', $normal, []]], NULL),
      ],
    ];
  }

  /**
   * Tests that Redis keys are read in batches, without entity-specific tags.
   *
   * @covers ::readCacheTagsFromRedis
   */
  public function testReadCacheTagsFromRedisInBatches(): void {
    $store = [];
    for ($i = 1; $i <= 1200; $i++) {
      $store['pfx:cachetags:node:' . $i] = 1;
    }
    $store['pfx:cachetags:node_list'] = 30;
    $store['pfx:cachetags:config:system.site'] = 5;
    $client = new class($store) {

      /**
       * The keys of each MGET call.
       *
       * @var list<list<string>>
       */
      public array $mgetCalls = [];

      /**
       * Constructs the fake client.
       *
       * @param array<string, int> $store
       *   The stored values keyed by Redis key.
       */
      public function __construct(protected array $store) {}

      /**
       * Returns the keys in batches, like PhpRedis.
       *
       * @param int|null $iterator
       *   The cursor, 0 when the scan is complete.
       * @param string $pattern
       *   The key pattern.
       * @param int $count
       *   The batch size.
       *
       * @param-out int $iterator
       *
       * @return list<string>
       *   The keys of the batch.
       */
      public function scan(?int &$iterator, string $pattern, int $count): array {
        $offset = (int) $iterator;
        $keys = array_slice(array_keys($this->store), $offset, $count);
        $iterator = $offset + $count >= count($this->store) ? 0 : $offset + $count;
        return $keys;
      }

      /**
       * Returns the values of the keys.
       *
       * @param list<string> $keys
       *   The keys.
       *
       * @return list<int|null>
       *   The values.
       */
      public function mget(array $keys): array {
        $this->mgetCalls[] = $keys;
        return array_map(fn (string $key): ?int => $this->store[$key] ?? NULL, $keys);
      }

    };
    $analyzer = $this->stubAnalyzerMethods(['getRedisCacheTagPrefix', 'getRedisClient']);
    $analyzer->method('getRedisCacheTagPrefix')->willReturn('pfx');
    $analyzer->method('getRedisClient')->willReturn($client);

    $tags = $this->invokeProtectedMethod('readCacheTagsFromRedis');

    $this->assertSame(['node_list' => 30, 'config:system.site' => 5], $tags);
    // Only the analyzed tags are read: one MGET for the last batch.
    $this->assertSame([['pfx:cachetags:node_list', 'pfx:cachetags:config:system.site']], $client->mgetCalls);
  }

  /**
   * Tests isDatabaseBackend identifies database backend class.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithDatabaseClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\Core\Cache\DatabaseBackend',
    ]);
    $this->assertTrue($result);
  }

  /**
   * Tests isDatabaseBackend identifies class containing "Database".
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithDatabaseInClassName(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\custom\Cache\CustomDatabaseBackend',
    ]);
    $this->assertTrue($result);
  }

  /**
   * Tests isDatabaseBackend returns false for Redis backend.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithRedisClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\redis\Cache\PhpRedis',
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests isDatabaseBackend returns false for Memcache backend.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithMemcacheClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\memcache\MemcacheBackend',
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests isDatabaseBackend returns false for APCu backend.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithApcuClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\Core\Cache\ApcuBackend',
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests isDatabaseBackend returns false for ChainedFast backend.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithChainedFastClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\Core\Cache\ChainedFastBackend',
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests isDatabaseBackend returns false for unknown non-database class.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendWithUnknownClass(): void {
    $result = $this->invokeProtectedMethod('isDatabaseBackend', [
      'Drupal\custom\Cache\CustomBackend',
    ]);
    $this->assertFalse($result);
  }

  /**
   * Tests getBackendLabel labels the class of the bin backend instance.
   *
   * The cache factory returns backend instances (PhpRedis, ChainedFastBackend,
   * DatabaseBackend...), never the factory classes.
   *
   * @covers ::getBackendLabel
   * @dataProvider backendLabelProvider
   */
  #[DataProvider('backendLabelProvider')]
  public function testGetBackendLabelForBackendInstanceClass(string $backend_class, string $expected): void {
    $result = $this->invokeProtectedMethod('getBackendLabel', [$backend_class]);
    $this->assertSame($expected, $result);
  }

  /**
   * Provides backend instance classes and their expected labels.
   *
   * @return array<string, array{string, string}>
   *   The backend class and the expected label.
   */
  public static function backendLabelProvider(): array {
    return [
      'Redis (PhpRedis)' => ['Drupal\redis\Cache\PhpRedis', 'Redis'],
      'Redis (Predis)' => ['Drupal\redis\Cache\Predis', 'Redis'],
      'Redis (Relay)' => ['Drupal\redis\Cache\Relay', 'Redis'],
      'Memcache' => ['Drupal\memcache\MemcacheBackend', 'Memcache'],
      'APCu' => ['Drupal\Core\Cache\ApcuBackend', 'APCu'],
      'ChainedFast' => ['Drupal\Core\Cache\ChainedFastBackend', 'ChainedFast'],
      'Database' => ['Drupal\Core\Cache\DatabaseBackend', 'Database'],
    ];
  }

  /**
   * Tests getBackendLabel extracts short name for unknown backend.
   *
   * @covers ::getBackendLabel
   */
  public function testGetBackendLabelUnknownExtractsShortName(): void {
    $result = $this->invokeProtectedMethod('getBackendLabel', [
      'Drupal\custom\Cache\SuperFastBackend',
    ]);
    $this->assertEquals('SuperFastBackend', $result);
  }

  /**
   * Tests getDefaultBackendClass returns correct class.
   *
   * @covers ::getDefaultBackendClass
   */
  public function testGetDefaultBackendClassReturnsCorrectClass(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $result = $this->invokeProtectedMethod('getDefaultBackendClass', []);
    $this->assertEquals(get_class($mockBackend), $result);
  }

  /**
   * Tests getDefaultBackendClass returns "unknown" on exception.
   *
   * @covers ::getDefaultBackendClass
   */
  public function testGetDefaultBackendClassReturnsUnknownOnException(): void {
    $this->cacheFactory->method('get')
      ->with('default')
      ->willThrowException(new \Exception('Cache factory error'));

    $result = $this->invokeProtectedMethod('getDefaultBackendClass', []);
    $this->assertEquals('unknown', $result);
  }

  /**
   * Tests analyzeCacheBackend with database default backend.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendWithDatabaseBackend(): void {
    $mockBackend = $this->createMock(DatabaseBackend::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', FALSE],
        ['memcache', FALSE],
        ['page_cache', TRUE],
        ['dynamic_page_cache', TRUE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertGreaterThan(0, $result['summary']['warnings']);

    // Should have DEFAULT_BACKEND_DATABASE warning.
    $codes = array_column($result['results'], 'code');
    $this->assertContains('DEFAULT_BACKEND_DATABASE', $codes);
    // Should have NO_FAST_BACKEND_MODULE warning.
    $this->assertContains('NO_FAST_BACKEND_MODULE', $codes);
  }

  /**
   * Tests analyzeCacheBackend with fast backend and Redis module.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendWithFastBackend(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', TRUE],
        ['memcache', FALSE],
        ['page_cache', TRUE],
        ['dynamic_page_cache', TRUE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(7200);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    // Should have notices but no errors for backend and modules.
    $codes = array_column($result['results'], 'code');
    $this->assertContains('DEFAULT_BACKEND_FAST', $codes);
    $this->assertContains('FAST_BACKEND_MODULE_INSTALLED', $codes);
    $this->assertContains('PAGE_CACHE_MAX_AGE_OK', $codes);
    $this->assertEquals(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeCacheBackend detects disabled page cache.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendPageCacheDisabled(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', TRUE],
        ['memcache', FALSE],
        ['page_cache', FALSE],
        ['dynamic_page_cache', FALSE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('PAGE_CACHE_DISABLED', $codes);
    $this->assertContains('DYNAMIC_PAGE_CACHE_DISABLED', $codes);
    $this->assertGreaterThanOrEqual(2, $result['summary']['errors']);
  }

  /**
   * Runs analyzeCacheBackend with a non-database backend.
   *
   * @param list<string> $installed
   *   The installed module names.
   * @param string $not_needed
   *   The audit.settings not_needed_modules value.
   *
   * @return array<string, mixed>
   *   The analyzeCacheBackend() result.
   */
  protected function runCacheBackendAnalysis(array $installed, string $not_needed): array {
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($this->createMock(CacheBackendInterface::class));
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn (string $module): bool => in_array($module, $installed, TRUE));

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')->with('cache.page.max_age')->willReturn(3600);
    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method('get')
      ->willReturnCallback(fn (string $key) => $key === 'not_needed_modules' ? $not_needed : NULL);
    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => match ($name) {
        'system.performance' => $perfConfig,
        'audit.settings' => $auditConfig,
        default => $this->createMock(ImmutableConfig::class),
      });

    return $this->invokeProtectedMethod('analyzeCacheBackend', []);
  }

  /**
   * Tests page_cache listed as not needed is acknowledged, not counted.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendNotNeededPageCache(): void {
    $result = $this->runCacheBackendAnalysis(['redis'], 'page_cache');

    $items = array_column($result['results'], NULL, 'code');
    $this->assertSame('info', $items['PAGE_CACHE_DISABLED']['severity']);
    $this->assertTrue($items['PAGE_CACHE_DISABLED']['details']['acknowledged']);
    // Only dynamic_page_cache, not listed, is still an error.
    $this->assertSame('error', $items['DYNAMIC_PAGE_CACHE_DISABLED']['severity']);
    $this->assertSame(1, $result['summary']['errors']);
  }

  /**
   * Tests that listing only dynamic_page_cache keeps PAGE_CACHE_DISABLED.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendPageCacheNotListed(): void {
    $result = $this->runCacheBackendAnalysis(['redis'], 'dynamic_page_cache');

    $items = array_column($result['results'], NULL, 'code');
    $this->assertSame('error', $items['PAGE_CACHE_DISABLED']['severity']);
    $this->assertSame('info', $items['DYNAMIC_PAGE_CACHE_DISABLED']['severity']);
    $this->assertSame(1, $result['summary']['errors']);
  }

  /**
   * Tests the no fast backend warning with and without both modules listed.
   *
   * @covers ::analyzeCacheBackend
   * @dataProvider providerNoFastBackendNotNeeded
   */
  #[DataProvider('providerNoFastBackendNotNeeded')]
  public function testNoFastBackendNotNeeded(string $not_needed, string $severity, int $warnings): void {
    $result = $this->runCacheBackendAnalysis(['page_cache', 'dynamic_page_cache'], $not_needed);

    $items = array_column($result['results'], NULL, 'code');
    $this->assertSame($severity, $items['NO_FAST_BACKEND_MODULE']['severity']);
    $this->assertSame($warnings, $result['summary']['warnings']);
  }

  /**
   * Data provider for testNoFastBackendNotNeeded.
   *
   * @return array<string, array{string, string, int}>
   *   Not needed list, expected severity, expected warnings.
   */
  public static function providerNoFastBackendNotNeeded(): array {
    return [
      'both listed' => ["redis\nmemcache", 'info', 0],
      'only redis listed' => ['redis', 'warning', 1],
      'none listed' => ['', 'warning', 1],
    ];
  }

  /**
   * Tests analyzeCacheBackend with max-age zero.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendMaxAgeZero(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', TRUE],
        ['memcache', FALSE],
        ['page_cache', TRUE],
        ['dynamic_page_cache', TRUE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(0);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('PAGE_CACHE_MAX_AGE_ZERO', $codes);
  }

  /**
   * Tests analyzeCacheBackend with low max-age.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendMaxAgeLow(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', TRUE],
        ['memcache', FALSE],
        ['page_cache', TRUE],
        ['dynamic_page_cache', TRUE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(1800);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('PAGE_CACHE_MAX_AGE_LOW', $codes);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheBackend with Memcache module installed.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendWithMemcacheModule(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturnMap([
        ['redis', FALSE],
        ['memcache', TRUE],
        ['page_cache', TRUE],
        ['dynamic_page_cache', TRUE],
      ]);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('FAST_BACKEND_MODULE_INSTALLED', $codes);
    $this->assertNotContains('NO_FAST_BACKEND_MODULE', $codes);
  }

  /**
   * Tests analyzeCacheBackend result has correct structure.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendResultStructure(): void {
    $mockBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')
      ->with('default')
      ->willReturn($mockBackend);

    $this->moduleHandler->method('moduleExists')
      ->willReturn(TRUE);

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $this->configFactory->method('get')
      ->willReturnCallback(fn (string $name) => $name === 'system.performance' ? $perfConfig : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result['summary']);
    $this->assertArrayHasKey('warnings', $result['summary']);
    $this->assertArrayHasKey('notices', $result['summary']);
    $this->assertIsArray($result['results']);

    // Each result item should have standard structure.
    foreach ($result['results'] as $item) {
      $this->assertArrayHasKey('severity', $item);
      $this->assertArrayHasKey('code', $item);
      $this->assertArrayHasKey('message', $item);
      $this->assertArrayHasKey('details', $item);
    }
  }

  /**
   * Tests analyzeCacheTagUsage with no custom code paths.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageNoCustomPaths(): void {
    // appRoot is set to /tmp/test-app-root which has no modules/custom.
    $this->setAuditSettings([]);
    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);

    // Should have TAG_SCAN_SUMMARY notice.
    $codes = array_column($result['results'], 'code');
    $this->assertContains('TAG_SCAN_SUMMARY', $codes);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheTagUsage detects generic node_list tag.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsGenericNodeListTag(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['tags' => ['node_list']]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('GENERIC_NODE_LIST_TAG', $codes);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheTagUsage detects generic taxonomy_term_list tag.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsGenericTaxonomyTermListTag(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['tags' => ['taxonomy_term_list']]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('GENERIC_TAXONOMY_LIST_TAG', $codes);
  }

  /**
   * Tests analyzeCacheTagUsage detects rendered tag.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsRenderedTag(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['tags' => ['rendered']]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('RENDERED_TAG_USED', $codes);
    $this->assertGreaterThan(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeCacheTagUsage detects max-age zero.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsMaxAgeZero(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['max-age' => 0]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('CACHE_MAX_AGE_ZERO', $codes);
    $this->assertGreaterThan(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeCacheTagUsage detects page cache kill switch.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsPageCacheKillSwitch(): void {
    $this->setUpTempCodeDirectory("<?php\n\$service = \\Drupal::service('page_cache_kill_switch');\n\$service->trigger();");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('PAGE_CACHE_KILL_SWITCH', $codes);
    $this->assertGreaterThan(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeCacheTagUsage detects cache clear all.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsCacheClearAll(): void {
    $this->setUpTempCodeDirectory("<?php\n\\Drupal::cache()->deleteAll();");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('CACHE_CLEAR_ALL', $codes);
    $this->assertGreaterThan(0, $result['summary']['errors']);
  }

  /**
   * Tests analyzeCacheTagUsage detects generic config tag.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageDetectsGenericConfigTag(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['tags' => ['config']]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('GENERIC_CONFIG_TAG', $codes);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheTagUsage with clean code reports no issues.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageCleanCode(): void {
    $this->setUpTempCodeDirectory("<?php\n\$build = ['#cache' => ['tags' => ['node_list:article'], 'max-age' => 3600]];");

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    // Filter out the TAG_SCAN_SUMMARY notice.
    $issues = array_filter(
      $result['results'],
      fn($r) => $r['code'] !== 'TAG_SCAN_SUMMARY'
    );

    $this->assertEmpty($issues);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheTagUsage detects multiple issues in same file.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageMultipleIssues(): void {
    $code = "<?php\n\$build = ['#cache' => ['tags' => ['node_list']]];\n\$other = ['#cache' => ['max-age' => 0]];\n\\Drupal::cache()->deleteAll();";
    $this->setUpTempCodeDirectory($code);

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('GENERIC_NODE_LIST_TAG', $codes);
    $this->assertContains('CACHE_MAX_AGE_ZERO', $codes);
    $this->assertContains('CACHE_CLEAR_ALL', $codes);
  }

  /**
   * Tests analyzeCacheTagUsage reports correct file path and line.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageReportsFileAndLine(): void {
    $code = "<?php\n\n\n\$build = ['#cache' => ['tags' => ['node_list']]];";
    $this->setUpTempCodeDirectory($code);

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $node_list_results = array_filter(
      $result['results'],
      fn($r) => $r['code'] === 'GENERIC_NODE_LIST_TAG'
    );

    $this->assertNotEmpty($node_list_results);
    $item = reset($node_list_results);
    $this->assertArrayHasKey('details', $item);
    $this->assertArrayHasKey('file', $item['details']);
    $this->assertArrayHasKey('line', $item['details']);
    $this->assertEquals(4, $item['details']['line']);
  }

  /**
   * Tests calculateScores with no issues produces perfect scores.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresNoIssues(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        'results' => [],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        'results' => [],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    $this->assertEquals(100, $factors['backend_config']['score']);
    $this->assertEquals(100, $factors['bin_config']['score']);
    $this->assertEquals(100, $factors['tag_usage']['score']);
  }

  /**
   * Tests calculateScores with backend errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithBackendErrors(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 2, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // 100 - (2 * 25) = 50.
    $this->assertEquals(50, $result['factors']['backend_config']['score']);
  }

  /**
   * Tests calculateScores with backend warnings only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithBackendWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 2, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(40, 100 - 2*20) = max(40, 60) = 60.
    $this->assertEquals(60, $result['factors']['backend_config']['score']);
  }

  /**
   * Tests calculateScores backend warnings cap at 40.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresBackendWarningsCappedAtForty(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 5, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(40, 100 - 5*20) = max(40, 0) = 40.
    $this->assertEquals(40, $result['factors']['backend_config']['score']);
  }

  /**
   * Tests calculateScores backend errors cap at 0.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresBackendErrorsCappedAtZero(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 5, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(0, 100 - 5*25) = max(0, -25) = 0.
    $this->assertEquals(0, $result['factors']['backend_config']['score']);
  }

  /**
   * Tests calculateScores with bin warnings.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithBinWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 3, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(40, 100 - 3*15) = max(40, 55) = 55.
    $this->assertEquals(55, $result['factors']['bin_config']['score']);
  }

  /**
   * Tests calculateScores bin warnings cap at 40.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresBinWarningsCappedAtForty(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 10, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(40, 100 - 10*15) = max(40, -50) = 40.
    $this->assertEquals(40, $result['factors']['bin_config']['score']);
  }

  /**
   * Tests calculateScores with tag usage errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithTagUsageErrors(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 2, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // 100 - (2 * 25) = 50.
    $this->assertEquals(50, $result['factors']['tag_usage']['score']);
  }

  /**
   * Tests calculateScores with tag usage warnings only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithTagUsageWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 3, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(40, 100 - 3*15) = max(40, 55) = 55.
    $this->assertEquals(55, $result['factors']['tag_usage']['score']);
  }

  /**
   * Tests calculateScores tag usage errors cap at 0.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresTagUsageErrorsCappedAtZero(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 5, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // max(0, 100 - 5*25) = max(0, -25) = 0.
    $this->assertEquals(0, $result['factors']['tag_usage']['score']);
  }

  /**
   * Tests calculateScores with missing sections defaults to 100.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithMissingSections(): void {
    $files = [];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertEquals(100, $result['factors']['backend_config']['score']);
    $this->assertEquals(100, $result['factors']['bin_config']['score']);
    $this->assertEquals(100, $result['factors']['tag_usage']['score']);
  }

  /**
   * Tests calculateScores factors have required keys.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresFactorsHaveRequiredKeys(): void {
    $files = [
      'backend_config' => ['summary' => ['errors' => 0, 'warnings' => 0]],
      'bin_config' => ['summary' => ['errors' => 0, 'warnings' => 0]],
      'tag_usage' => ['summary' => ['errors' => 0, 'warnings' => 0]],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $expected_factors = ['backend_config', 'bin_config', 'tag_usage'];

    foreach ($expected_factors as $factor_key) {
      $this->assertArrayHasKey($factor_key, $result['factors'], "Missing factor: $factor_key");
      $factor = $result['factors'][$factor_key];
      $this->assertArrayHasKey('score', $factor, "Factor $factor_key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $factor_key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $factor_key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $factor_key missing 'description'");
      $this->assertIsInt($factor['score']);
      $this->assertIsInt($factor['weight']);
      $this->assertIsString($factor['label']);
      $this->assertIsString($factor['description']);
    }
  }

  /**
   * Tests calculateScores factor weights match SCORE_WEIGHTS constant.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWeightsMatchConstants(): void {
    $files = [];
    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $factors = $result['factors'];
    $this->assertEquals(35, $factors['backend_config']['weight']);
    $this->assertEquals(30, $factors['bin_config']['weight']);
    $this->assertEquals(35, $factors['tag_usage']['weight']);

    // Verify total weight sums to 100.
    $total_weight = array_sum(array_column($factors, 'weight'));
    $this->assertEquals(100, $total_weight);
  }

  /**
   * Tests calculateScores worst-case scenario.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWorstCase(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 10, 'warnings' => 5, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 10, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 10, 'warnings' => 5, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertEquals(0, $result['factors']['backend_config']['score']);
    $this->assertEquals(40, $result['factors']['bin_config']['score']);
    $this->assertEquals(0, $result['factors']['tag_usage']['score']);
  }

  /**
   * Tests calculateScores counts warnings alongside errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresErrorsPriorityOverWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    // 100 - (1 * 25) - (2 * 20) = 35.
    $this->assertEquals(35, $result['factors']['backend_config']['score']);
  }

  /**
   * Tests calculateScores description varies with errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresDescriptionWithErrors(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 2, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertStringContainsString('2', $result['factors']['backend_config']['description']);
    $this->assertStringContainsString('critical', $result['factors']['backend_config']['description']);
  }

  /**
   * Tests calculateScores description varies with warnings.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresDescriptionWithWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 3, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertStringContainsString('3', $result['factors']['backend_config']['description']);
    $this->assertStringContainsString('warning', $result['factors']['backend_config']['description']);
  }

  /**
   * Tests calculateScores description when properly configured.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresDescriptionWhenProperly(): void {
    $files = [
      'backend_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'bin_config' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
      'tag_usage' => [
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$files]);

    $this->assertStringContainsString('properly configured', $result['factors']['backend_config']['description']);
    $this->assertStringContainsString('properly configured', $result['factors']['bin_config']['description']);
    $this->assertStringContainsString('correctly', $result['factors']['tag_usage']['description']);
  }

  /**
   * Tests that the tag scan skips excluded files and the audit module.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageSkipsExcludedFiles(): void {
    $this->setAuditSettings(['exclude_patterns' => "*Test.php\ntests/"]);
    $code = "<?php\n\$build = ['#cache' => ['tags' => ['rendered']]];";
    $this->setUpTempCodeFiles([
      'web/modules/custom/test_module/src/TestService.php' => $code,
      'web/modules/custom/test_module/src/ServiceTest.php' => $code,
      'web/modules/custom/test_module/tests/src/Unit/Helper.php' => $code,
      'web/modules/custom/audit/src/Rules.php' => $code,
    ]);

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $files = array_column(array_column($result['results'], 'details'), 'file');
    $this->assertSame(['web/modules/custom/test_module/src/TestService.php'], array_values(array_filter($files)));
    $this->assertSame(1, $result['summary']['errors']);
  }

  /**
   * Tests that rule overrides and audit-ignore markers apply to the tag scan.
   *
   * @covers ::analyzeCacheTagUsage
   */
  public function testAnalyzeCacheTagUsageAppliesOverridesAndMarkers(): void {
    $this->setAuditSettings(['rule_overrides' => "CACHE_CLEAR_ALL disabled\nRENDERED_TAG_USED */Legacy* notice"]);
    $this->setUpTempCodeFiles([
      'web/modules/custom/test_module/src/Marked.php' => implode("\n", [
        '<?php',
        '// audit-ignore-next-line: CACHE_MAX_AGE_ZERO -- per-user output.',
        "\$build = ['#cache' => ['max-age' => 0]];",
        '\\Drupal::cache()->deleteAll();',
        '// audit-ignore-next-line: GENERIC_NODE_LIST_TAG -- every "bundle".',
        "\$list = ['#cache' => ['tags' => ['node_list']]];",
      ]),
      'web/modules/custom/test_module/src/Legacy.php' => "<?php\n\$build = ['#cache' => ['tags' => ['rendered']]];",
    ]);

    $result = $this->invokeProtectedMethod('analyzeCacheTagUsage', []);

    $by_code = array_column($result['results'], NULL, 'code');
    $this->assertArrayNotHasKey('CACHE_CLEAR_ALL', $by_code);
    $this->assertSame('info', $by_code['CACHE_MAX_AGE_ZERO']['severity']);
    $this->assertTrue($by_code['CACHE_MAX_AGE_ZERO']['details']['acknowledged']);
    // Quotes stay plain text in acknowledged messages.
    $this->assertSame(
      'Generic "node_list" tag causes invalidation on ANY node save (acknowledged: every "bundle".)',
      $by_code['GENERIC_NODE_LIST_TAG']['message'],
    );
    $this->assertSame('notice', $by_code['RENDERED_TAG_USED']['severity']);
    $this->assertSame(['errors' => 0, 'warnings' => 0, 'notices' => 1], $result['summary']);
  }

  /**
   * Tests the code detectors on real and false positive snippets.
   *
   * @param string $code
   *   PHP code to scan.
   * @param string $finding_code
   *   The finding code under test.
   * @param bool $expected
   *   Whether the finding must be reported.
   *
   * @covers ::scanFileForTagPatterns
   * @covers ::scanFileForContextCacheIssues
   * @covers ::isInsideCacheArray
   * @covers ::detectMetadataBubblingLost
   * @covers ::detectMissingUrlContext
   * @covers ::detectMissedDrupalStatic
   * @dataProvider codeDetectorProvider
   */
  #[DataProvider('codeDetectorProvider')]
  public function testCodeDetectors(string $code, string $finding_code, bool $expected): void {
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $this->invokeProtectedMethod('scanFileForTagPatterns', [$code, 'test.php', &$results, &$counters]);
    $this->invokeProtectedMethod('scanFileForContextCacheIssues', [$code, 'test.php', &$results, &$counters]);

    $this->assertSame($expected, in_array($finding_code, array_column($results, 'code'), TRUE));
  }

  /**
   * Data provider for testCodeDetectors().
   *
   * @return array<string, array{0: string, 1: string, 2: bool}>
   *   Code, finding code and whether it must be reported.
   */
  public static function codeDetectorProvider(): array {
    $route_function = static fn (string $cache): string => implode("\n", [
      '<?php',
      'function build() {',
      '  $id = $this->routeMatch->getParameter(\'node\');',
      '  return [\'#markup\' => $id, \'#cache\' => ' . $cache . '];',
      '}',
    ]);
    return [
      'config tag in #cache' => [
        "<?php\n\$build = ['#cache' => ['contexts' => ['user'], 'tags' => ['config']]];",
        'GENERIC_CONFIG_TAG',
        TRUE,
      ],
      'config tag outside #cache' => [
        "<?php\n\$item = ['label' => 'Status', 'tags' => ['config']];",
        'GENERIC_CONFIG_TAG',
        FALSE,
      ],
      'node_list after a closed #cache' => [
        "<?php\n\$a = ['#cache' => ['max-age' => 60]];\n\$b = ['tags' => ['node_list']];",
        'GENERIC_NODE_LIST_TAG',
        FALSE,
      ],
      'merge of render arrays' => [
        "<?php\nfunction a() {\n  \$build['#markup'] = 'x';\n  return array_merge(\$build, \$other);\n}",
        'METADATA_BUBBLING_LOST',
        TRUE,
      ],
      'merge of a render array literal' => [
        "<?php\nfunction a() {\n  return array_merge(\$build, ['#markup' => 'x']);\n}",
        'METADATA_BUBBLING_LOST',
        TRUE,
      ],
      'merge of option arrays next to a render array' => [
        "<?php\nfunction a() {\n  \$options = array_merge(\$defaults, \$overrides);\n  return ['#theme' => 'x', '#options' => \$options];\n}",
        'METADATA_BUBBLING_LOST',
        FALSE,
      ],
      'route dependent #cache without context' => [
        $route_function("['contexts' => ['user']]"),
        'MISSING_URL_CONTEXT',
        TRUE,
      ],
      'route dependent #cache with the route context' => [
        $route_function("['tags' => ['node_list:article'], 'contexts' => ['route']]"),
        'MISSING_URL_CONTEXT',
        FALSE,
      ],
      'route dependent #cache with the url context' => [
        $route_function("['contexts' => ['url']]"),
        'MISSING_URL_CONTEXT',
        FALSE,
      ],
      'route used in another function' => [
        implode("\n", [
          '<?php',
          'function a() {',
          '  return $this->routeMatch->getParameter(\'node\');',
          '}',
          'function b() {',
          '  return [\'#markup\' => \'x\', \'#cache\' => [\'contexts\' => [\'user\']]];',
          '}',
        ]),
        'MISSING_URL_CONTEXT',
        FALSE,
      ],
      'expensive function called twice' => [
        "<?php\nfunction expensive() {\n  return \\Drupal::entityQuery('node')->execute();\n}\nexpensive();\nexpensive();",
        'MISSED_DRUPAL_STATIC',
        TRUE,
      ],
      'expensive function called once' => [
        "<?php\nfunction expensive() {\n  return \\Drupal::entityQuery('node')->execute();\n}\nexpensive();",
        'MISSED_DRUPAL_STATIC',
        FALSE,
      ],
      'entity storage load called twice' => [
        "<?php\nfunction parents() {\n  return \$this->entityTypeManager->getStorage('taxonomy_term')->loadAllParents(1);\n}\nparents();\nparents();",
        'MISSED_DRUPAL_STATIC',
        FALSE,
      ],
    ];
  }

  /**
   * Tests that outliers caused by rebuilds are collapsed into one info item.
   *
   * @covers ::analyzeTagOutlier
   * @covers ::collapseRebuildOutliers
   */
  public function testCollapseRebuildOutliers(): void {
    $outliers = [];
    // Three menu tags invalidated together, a core rebuild tag on its own,
    // and one real outlier.
    $tags = [
      'config:system.menu.main' => 54,
      'config:system.menu.admin' => 54,
      'config:system.menu.footer' => 54,
      'routes' => 55,
      'node_list' => 70,
    ];
    foreach ($tags as $tag => $count) {
      $outliers[] = $this->invokeProtectedMethod('analyzeTagOutlier', [
        ['tag' => $tag, 'invalidations' => $count, 'type' => 'Other'],
        7.0,
      ]);
    }

    $result = $this->invokeProtectedMethod('collapseRebuildOutliers', [$outliers]);

    $this->assertCount(2, $result);
    $this->assertSame('TAG_HIGH_INVALIDATIONS', $result[0]['item']['code']);
    $this->assertSame('notice', $result[0]['item']['severity']);
    $this->assertSame('node_list', $result[0]['item']['details']['tag']);
    $this->assertSame('TAG_REBUILD_INVALIDATIONS', $result[1]['item']['code']);
    $this->assertSame('info', $result[1]['item']['severity']);
    $this->assertSame(['routes', 'config:system.menu.main', 'config:system.menu.admin', 'config:system.menu.footer'], array_keys($result[1]['item']['details']['tags']));
  }

  /**
   * Tests that the database backend can be accepted without hiding page cache.
   *
   * @covers ::analyzeCacheBackend
   */
  public function testAnalyzeCacheBackendAcceptsDatabaseBackend(): void {
    $this->cacheFactory->method('get')->willReturn($this->createMock(DatabaseBackend::class));
    $this->moduleHandler->method('moduleExists')->willReturnMap([
      ['redis', FALSE],
      ['memcache', FALSE],
      ['page_cache', FALSE],
      ['dynamic_page_cache', TRUE],
    ]);
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_cache.settings' => ['ignore_fast_backend_warnings' => TRUE],
      'system.performance' => ['cache.page.max_age' => 3600],
    ]));

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $by_code = array_column($result['results'], NULL, 'code');
    $this->assertSame('info', $by_code['DEFAULT_BACKEND_DATABASE']['severity']);
    $this->assertSame('info', $by_code['NO_FAST_BACKEND_MODULE']['severity']);
    $this->assertSame('error', $by_code['PAGE_CACHE_DISABLED']['severity']);
    $this->assertSame(1, $result['summary']['errors']);
    $this->assertSame(0, $result['summary']['warnings']);
  }

  /**
   * Characterization pin: analyzeCacheBackend() across the branch matrix.
   *
   * @param bool $database
   *   Whether the default backend is the database backend.
   * @param list<string> $installed
   *   The installed module names.
   * @param array<string, mixed> $audit
   *   The audit.settings values.
   * @param bool $ignore_fast
   *   The audit_cache.settings ignore_fast_backend_warnings value.
   * @param int $max_age
   *   The effective cache.page.max_age.
   * @param int|null $stored_max_age
   *   The stored max-age when overridden in the environment, or NULL.
   * @param array<string, mixed> $expected
   *   The expected "code:severity[:acknowledged]" list and summary counts.
   *
   * @covers ::analyzeCacheBackend
   * @dataProvider providerCacheBackendMatrix
   */
  #[DataProvider('providerCacheBackendMatrix')]
  public function testAnalyzeCacheBackendMatrixPin(bool $database, array $installed, array $audit, bool $ignore_fast, int $max_age, ?int $stored_max_age, array $expected): void {
    $this->cacheFactory->method('get')->willReturn($this->createMock($database ? DatabaseBackend::class : CacheBackendInterface::class));
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn (string $module): bool => in_array($module, $installed, TRUE));
    $perf = $this->createMock(ImmutableConfig::class);
    $perf->method('get')->willReturn($max_age);
    $perf->method('hasOverrides')->willReturn($stored_max_age !== NULL);
    $perf->method('getOriginal')->willReturn($stored_max_age);
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')->willReturnCallback(fn (string $key) => $audit[$key] ?? NULL);
    $cache_config = $this->createMock(ImmutableConfig::class);
    $cache_config->method('get')->willReturnCallback(fn (string $key) => $key === 'ignore_fast_backend_warnings' ? $ignore_fast : NULL);
    $this->configFactory->method('get')->willReturnCallback(fn (string $name) => match ($name) {
      'system.performance' => $perf,
      'audit.settings' => $audit_config,
      'audit_cache.settings' => $cache_config,
      default => $this->createMock(ImmutableConfig::class),
    });

    $result = $this->invokeProtectedMethod('analyzeCacheBackend', []);

    $rows = array_map(
      static fn(array $item): string => $item['code'] . ':' . $item['severity'] . (empty($item['details']['acknowledged']) ? '' : ':ack'),
      $result['results'],
    );
    $this->assertSame($expected, [
      'rows' => $rows,
      'errors' => $result['summary']['errors'],
      'warnings' => $result['summary']['warnings'],
      'notices' => $result['summary']['notices'],
    ]);
  }

  /**
   * Data provider for testAnalyzeCacheBackendMatrixPin().
   *
   * @return array<string, array<int, mixed>>
   *   The scenarios.
   */
  public static function providerCacheBackendMatrix(): array {
    $both = ['page_cache', 'dynamic_page_cache'];
    return [
      'database, nothing installed, max-age 0' => [
        TRUE,
        [],
        [],
        FALSE,
        0,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_DATABASE:warning',
            'NO_FAST_BACKEND_MODULE:warning',
            'PAGE_CACHE_DISABLED:error',
            'DYNAMIC_PAGE_CACHE_DISABLED:error',
            'PAGE_CACHE_MAX_AGE_ZERO:error',
          ],
          'errors' => 3,
          'warnings' => 2,
          'notices' => 0,
        ],
      ],
      'fast, memcache, pages on, low max-age' => [
        FALSE,
        array_merge(['memcache'], $both),
        [],
        FALSE,
        600,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_MAX_AGE_LOW:warning',
          ],
          'errors' => 0,
          'warnings' => 1,
          'notices' => 0,
        ],
      ],
      'fast, redis, pages on, ok max-age' => [
        FALSE,
        array_merge(['redis'], $both),
        [],
        FALSE,
        3600,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_MAX_AGE_OK:info',
          ],
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'database accepted' => [
        TRUE,
        $both,
        [],
        TRUE,
        3600,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_DATABASE:info:ack',
            'NO_FAST_BACKEND_MODULE:info:ack',
            'PAGE_CACHE_MAX_AGE_OK:info',
          ],
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'database accepted, pages off' => [
        TRUE,
        [],
        [],
        TRUE,
        0,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_DATABASE:info:ack',
            'NO_FAST_BACKEND_MODULE:info:ack',
            'PAGE_CACHE_DISABLED:error',
            'DYNAMIC_PAGE_CACHE_DISABLED:error',
            'PAGE_CACHE_MAX_AGE_ZERO:error',
          ],
          'errors' => 3,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'no fast module, both not needed' => [
        FALSE,
        $both,
        ['not_needed_modules' => "redis\nmemcache"],
        FALSE,
        3600,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'NO_FAST_BACKEND_MODULE:info:ack',
            'PAGE_CACHE_MAX_AGE_OK:info',
          ],
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'pages not needed' => [
        FALSE,
        ['redis'],
        ['not_needed_modules' => "page_cache\ndynamic_page_cache"],
        FALSE,
        3600,
        NULL,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_DISABLED:info:ack',
            'DYNAMIC_PAGE_CACHE_DISABLED:info:ack',
            'PAGE_CACHE_MAX_AGE_OK:info',
          ],
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'max-age overridden, stored safe, accepted' => [
        FALSE,
        array_merge(['redis'], $both),
        ['accept_environment_overrides' => TRUE],
        FALSE,
        0,
        7200,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_MAX_AGE_ZERO:info:ack',
          ],
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'max-age overridden, stored unsafe' => [
        FALSE,
        array_merge(['redis'], $both),
        ['accept_environment_overrides' => TRUE],
        FALSE,
        0,
        60,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_MAX_AGE_ZERO:error',
          ],
          'errors' => 1,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
      'max-age overridden, setting off' => [
        FALSE,
        array_merge(['redis'], $both),
        [],
        FALSE,
        0,
        7200,
        [
          'rows' => [
            'DEFAULT_BACKEND_FAST:info',
            'FAST_BACKEND_MODULE_INSTALLED:info',
            'PAGE_CACHE_MAX_AGE_ZERO:error',
          ],
          'errors' => 1,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
    ];
  }

  /**
   * Makes the config factory return the given audit.settings values.
   *
   * @param array<string, string> $values
   *   The audit.settings values.
   */
  protected function setAuditSettings(array $values): void {
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub(['audit.settings' => $values]));
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'backend_issues',
      'bin_issues',
      'tag_issues',
      'bin_inventory',
      'backend_status',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $check = $checks[$key];
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('description', $check);
      $this->assertArrayHasKey('affects_score', $check);
      $this->assertArrayHasKey('file_key', $check);
    }

    // Score-affecting checks.
    $this->assertTrue($checks['backend_issues']['affects_score']);
    $this->assertTrue($checks['bin_issues']['affects_score']);
    $this->assertTrue($checks['tag_issues']['affects_score']);

    // Informational checks.
    $this->assertFalse($checks['bin_inventory']['affects_score']);
    $this->assertFalse($checks['backend_status']['affects_score']);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS constant.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals(35, $checks['backend_issues']['weight']);
    $this->assertEquals(30, $checks['bin_issues']['weight']);
    $this->assertEquals(35, $checks['tag_issues']['weight']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsFormElements(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('ignore_bin_analysis', $form);
    $this->assertArrayHasKey('ignore_backend_analysis', $form);
    $this->assertArrayHasKey('ignore_tag_analysis', $form);

    // All should be checkboxes.
    foreach ($form as $element) {
      $this->assertEquals('checkbox', $element['#type']);
    }
  }

  /**
   * Tests buildConfigurationForm respects default values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormRespectsDefaults(): void {
    $form = $this->analyzer->buildConfigurationForm([
      'ignore_bin_analysis' => TRUE,
      'ignore_backend_analysis' => FALSE,
    ]);

    $this->assertTrue($form['ignore_bin_analysis']['#default_value']);
    $this->assertFalse($form['ignore_backend_analysis']['#default_value']);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent dispatches backend_issues.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBackendIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'backend_config' => [
          'results' => [
            ['severity' => 'notice', 'code' => 'DEFAULT_BACKEND_FAST', 'message' => 'Fast backend'],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('backend_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent dispatches backend_issues with issues.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBackendIssuesWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'backend_config' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'DEFAULT_BACKEND_DATABASE',
              'message' => 'Database backend',
              'details' => ['recommendation' => 'Use Redis'],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('backend_issues', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent dispatches bin_issues with no issues.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBinIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'bin_config' => [
          'results' => [
            ['severity' => 'notice', 'code' => 'BIN_SUMMARY', 'message' => 'Summary'],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('bin_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent dispatches tag_issues with no issues.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentTagIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'tag_usage' => [
          'results' => [
            ['severity' => 'notice', 'code' => 'TAG_SCAN_SUMMARY', 'message' => 'Scanned files'],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('tag_issues', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent dispatches bin_inventory with data.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBinInventoryWithData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'bin_config' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'BIN_SUMMARY',
              'message' => 'Summary',
              'details' => [
                'bins' => [
                  'cache_default' => [
                    'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
                    'backend_label' => 'Database',
                  ],
                  'cache_render' => [
                    'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
                    'backend_label' => 'Redis',
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('bin_inventory', $data);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent dispatches bin_inventory with empty data.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBinInventoryNoData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'bin_config' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('bin_inventory', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent dispatches backend_status with data.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBackendStatusWithData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'backend_config' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'DEFAULT_BACKEND_FAST',
              'message' => 'Fast backend',
              'details' => [
                'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
                'backend_label' => 'Redis',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('backend_status', $data);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent dispatches backend_status with empty data.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBackendStatusNoData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'backend_config' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('backend_status', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests analyzeCacheBins returns correct structure.
   *
   * @covers ::analyzeCacheBins
   */
  public function testAnalyzeCacheBinsReturnsCorrectStructure(): void {
    $cacheBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')->willReturn($cacheBackend);
    $this->setProtectedProperty('cacheBins', ['cache.default' => 'default']);

    $result = $this->invokeProtectedMethod('analyzeCacheBins', []);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('metadata', $result);
    $this->assertIsArray($result['results']);

    // Should have at least BIN_SUMMARY.
    $codes = array_column($result['results'], 'code');
    $this->assertContains('BIN_SUMMARY', $codes);
  }

  /**
   * Tests analyzeCacheBins warns on high-traffic bins with database.
   *
   * @covers ::analyzeCacheBins
   */
  public function testAnalyzeCacheBinsWarnsHighTrafficOnDatabase(): void {
    $dbBackend = $this->createMock(DatabaseBackend::class);
    $this->cacheFactory->method('get')->willReturn($dbBackend);
    $this->setProtectedProperty('cacheBins', ['cache.default' => 'default', 'cache.render' => 'render']);

    $result = $this->invokeProtectedMethod('analyzeCacheBins', []);

    // Should have BIN_ON_DATABASE warnings for high-traffic bins.
    $codes = array_column($result['results'], 'code');
    $this->assertContains('BIN_ON_DATABASE', $codes);
    $this->assertGreaterThan(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheBins no warnings with fast backend.
   *
   * @covers ::analyzeCacheBins
   */
  public function testAnalyzeCacheBinsNoWarningsWithFastBackend(): void {
    $fastBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')->willReturn($fastBackend);
    $this->setProtectedProperty('cacheBins', ['cache.default' => 'default', 'cache.render' => 'render']);

    $result = $this->invokeProtectedMethod('analyzeCacheBins', []);

    $codes = array_column($result['results'], 'code');
    $this->assertNotContains('BIN_ON_DATABASE', $codes);
    $this->assertEquals(0, $result['summary']['warnings']);
  }

  /**
   * Tests analyzeCacheBins summary counts bins correctly.
   *
   * @covers ::analyzeCacheBins
   */
  public function testAnalyzeCacheBinsSummaryCountsBins(): void {
    $fastBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')->willReturn($fastBackend);
    $this->setProtectedProperty('cacheBins', ['cache.default' => 'default', 'cache.render' => 'render']);

    $result = $this->invokeProtectedMethod('analyzeCacheBins', []);

    // Find the BIN_SUMMARY result.
    $summary_items = array_filter(
      $result['results'],
      fn($r) => ($r['code'] ?? '') === 'BIN_SUMMARY'
    );
    $this->assertNotEmpty($summary_items);

    $summary = reset($summary_items);
    $details = $summary['details'];
    $this->assertArrayHasKey('total_bins', $details);
    $this->assertArrayHasKey('fast_bins', $details);
    $this->assertArrayHasKey('database_bins', $details);
    $this->assertArrayHasKey('bins', $details);
    $this->assertGreaterThan(0, $details['total_bins']);
  }

  /**
   * Tests buildBackendIssues with no issues shows success.
   *
   * @covers ::buildBackendIssues
   */
  public function testBuildBackendIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message', '#message' => 'success']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'DEFAULT_BACKEND_FAST',
            'message' => 'Fast backend',
            'details' => [],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBackendIssues with warnings delegates to issue list.
   *
   * @covers ::buildBackendIssues
   */
  public function testBuildBackendIssuesWithWarnings(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'DEFAULT_BACKEND_DATABASE',
            'message' => 'Database backend',
            'details' => [
              'recommendation' => 'Use Redis',
              'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildBackendIssues with empty files.
   *
   * @covers ::buildBackendIssues
   */
  public function testBuildBackendIssuesEmptyFiles(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod('buildBackendIssues', [[]]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBackendIssues with errors.
   *
   * @covers ::buildBackendIssues
   */
  public function testBuildBackendIssuesWithErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PAGE_CACHE_DISABLED',
            'message' => 'Page cache disabled',
            'details' => [
              'module' => 'page_cache',
              'recommendation' => 'Enable page cache',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildBackendStatus returns table with results.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusReturnsTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'DEFAULT_BACKEND_FAST',
            'message' => 'Fast backend',
            'details' => [
              'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
              'backend_label' => 'Redis',
            ],
          ],
          [
            'severity' => 'info',
            'code' => 'FAST_BACKEND_MODULE_INSTALLED',
            'message' => 'Redis installed',
            'details' => [
              'redis_installed' => TRUE,
              'memcache_installed' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [$files]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBackendStatus with empty results shows message.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusEmptyResultsShowsMessage(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);

    $files = ['backend_config' => ['results' => []]];

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [$files]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBackendStatus with warning-severity results.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusWithWarnings(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'DEFAULT_BACKEND_DATABASE',
            'message' => 'Database backend',
            'details' => [
              'backend_label' => 'Database',
            ],
          ],
          [
            'severity' => 'warning',
            'code' => 'NO_FAST_BACKEND_MODULE',
            'message' => 'No fast backend',
            'details' => [
              'redis_installed' => FALSE,
              'memcache_installed' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [$files]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBackendStatus with page cache disabled.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusWithPageCacheDisabled(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PAGE_CACHE_DISABLED',
            'message' => 'Page cache disabled',
            'details' => ['module' => 'page_cache'],
          ],
          [
            'severity' => 'error',
            'code' => 'DYNAMIC_PAGE_CACHE_DISABLED',
            'message' => 'Dynamic page cache disabled',
            'details' => ['module' => 'dynamic_page_cache'],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [$files]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBackendStatus with max-age results.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusWithMaxAgeResults(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PAGE_CACHE_MAX_AGE_ZERO',
            'message' => 'Max-age is 0',
            'details' => ['value' => 0],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [$files]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBackendStatus with no backend_config data.
   *
   * @covers ::buildBackendStatus
   */
  public function testBuildBackendStatusNoBackendConfig(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);

    $result = $this->invokeProtectedMethod(
      'buildBackendStatus',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBinInventory with bins data returns table.
   *
   * @covers ::buildBinInventory
   */
  public function testBuildBinInventoryWithBinsReturnsTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'BIN_SUMMARY',
            'message' => 'Summary',
            'details' => [
              'bins' => [
                'cache_default' => [
                  'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
                  'backend_label' => 'Database',
                ],
                'cache_render' => [
                  'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
                  'backend_label' => 'Redis',
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinInventory',
      [$files]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBinInventory with empty bins shows message.
   *
   * @covers ::buildBinInventory
   */
  public function testBuildBinInventoryEmptyBinsShowsMessage(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'bin_config' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinInventory',
      [$files]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBinInventory with no bin_config data.
   *
   * @covers ::buildBinInventory
   */
  public function testBuildBinInventoryNoBinConfigData(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildBinInventory',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBinInventory with non-BIN_SUMMARY results.
   *
   * @covers ::buildBinInventory
   */
  public function testBuildBinInventoryNoBinSummaryResult(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BIN_ON_DATABASE',
            'message' => 'Bin on database',
            'details' => ['bin' => 'cache_default'],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinInventory',
      [$files]
    );

    // No BIN_SUMMARY means no bins extracted.
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBinIssues with no issues shows success.
   *
   * @covers ::buildBinIssues
   */
  public function testBuildBinIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message', '#message' => 'success']);

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'BIN_SUMMARY',
            'message' => '10 bins',
            'details' => [],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [$files]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBinIssues with warnings delegates to issue list.
   *
   * @covers ::buildBinIssues
   */
  public function testBuildBinIssuesWithWarnings(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BIN_ON_DATABASE',
            'message' => 'High-traffic bin on database',
            'details' => [
              'bin' => 'cache_default',
              'backend_label' => 'Database',
              'description' => 'General cache',
              'recommendation' => 'Use fast backend',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [$files]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildBinIssues with empty files.
   *
   * @covers ::buildBinIssues
   */
  public function testBuildBinIssuesEmptyFiles(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildTagIssues with no issues shows success.
   *
   * @covers ::buildTagIssues
   */
  public function testBuildTagIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message', '#message' => 'success']);

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'TAG_SCAN_SUMMARY',
            'message' => 'Scanned 5 files',
            'details' => ['files_scanned' => 5],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildTagIssues with warnings delegates to issue list.
   *
   * @covers ::buildTagIssues
   */
  public function testBuildTagIssuesWithWarnings(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'GENERIC_NODE_LIST_TAG',
            'message' => 'Generic node_list tag',
            'details' => [
              'file' => 'modules/custom/mymodule/src/Service.php',
              'line' => 42,
              'pattern_id' => 'generic_node_list',
              'recommendation' => 'Use node_list:bundle',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildTagIssues with errors.
   *
   * @covers ::buildTagIssues
   */
  public function testBuildTagIssuesWithErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'CACHE_MAX_AGE_ZERO',
            'message' => 'Cache max-age zero',
            'details' => [
              'file' => 'modules/custom/mymodule/src/Block.php',
              'line' => 10,
              'pattern_id' => 'max_age_zero',
              'recommendation' => 'Use lazy_builder',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildTagIssues with empty files.
   *
   * @covers ::buildTagIssues
   */
  public function testBuildTagIssuesEmptyFiles(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests discoverCacheBins lists exactly the registered cache bins.
   *
   * The cache factory returns a backend for any bin name, so bins that are
   * not registered (cache_page without page_cache, cache_toolbar...) must not
   * be listed, and registered bins outside any hard-coded list must be.
   *
   * @covers ::discoverCacheBins
   */
  public function testDiscoverCacheBinsListsOnlyRegisteredBins(): void {
    $this->setProtectedProperty('cacheBins', [
      'cache.render' => 'render',
      'cache.default' => 'default',
      'cache.custom_bin' => 'custom_bin',
    ]);
    $cacheBackend = $this->createMock(CacheBackendInterface::class);
    $this->cacheFactory->method('get')->willReturn($cacheBackend);

    $result = $this->invokeProtectedMethod('discoverCacheBins', []);

    $this->assertSame(['cache_custom_bin', 'cache_default', 'cache_render'], array_keys($result));
    foreach ($result as $bin_info) {
      $this->assertSame(get_class($cacheBackend), $bin_info['backend_class']);
      $this->assertArrayHasKey('backend_label', $bin_info);
    }
  }

  /**
   * Tests discoverCacheBins skips bins whose backend cannot be instantiated.
   *
   * @covers ::discoverCacheBins
   */
  public function testDiscoverCacheBinsHandlesExceptions(): void {
    $this->setProtectedProperty('cacheBins', ['cache.default' => 'default']);
    $this->cacheFactory->method('get')
      ->willThrowException(new \Exception('Bin not found'));

    $result = $this->invokeProtectedMethod('discoverCacheBins', []);

    $this->assertSame([], $result);
  }

  /**
   * Sets up a temporary directory with a PHP file for tag usage testing.
   *
   * Creates a temporary directory structure at appRoot/modules/custom/
   * with a test PHP file containing the given code.
   *
   * @param string $code
   *   The PHP code to write to the test file.
   */
  protected function setUpTempCodeDirectory(string $code): void {
    $this->setAuditSettings([]);
    $this->setUpTempCodeFiles(['web/modules/custom/test_module/src/TestService.php' => $code]);
  }

  /**
   * Creates a temporary project with the given files and points to it.
   *
   * @param array<string, string> $files
   *   File contents keyed by path relative to the project root. The Drupal
   *   root is the project's web directory.
   */
  protected function setUpTempCodeFiles(array $files): void {
    $tmpDir = sys_get_temp_dir() . '/test-cache-analyzer-' . uniqid();
    foreach ($files as $path => $code) {
      if (!is_dir(dirname($tmpDir . '/' . $path))) {
        mkdir(dirname($tmpDir . '/' . $path), 0777, TRUE);
      }
      file_put_contents($tmpDir . '/' . $path, $code);
    }

    $this->setProtectedProperty('appRoot', $tmpDir . '/web');

    // Register cleanup.
    register_shutdown_function(function () use ($tmpDir): void {
      $this->recursiveDelete($tmpDir);
    });
  }

  /**
   * Tests analyze() returns correct structure with all sections enabled.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsCorrectStructure(): void {
    // Create a fresh config factory mock to avoid conflicts with setUp mock.
    $configFactory = $this->createMock(ConfigFactoryInterface::class);

    $cacheConfig = $this->createMock(ImmutableConfig::class);
    $cacheConfig->method('get')
      ->willReturnCallback(function (string $key) {
        $values = [
          'ignore_bin_analysis' => FALSE,
          'ignore_backend_analysis' => FALSE,
          'ignore_tag_analysis' => FALSE,
        ];
        return $values[$key] ?? NULL;
      });

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $configFactory->method('get')
      ->willReturnMap([
        ['audit_cache.settings', $cacheConfig],
        ['system.performance', $perfConfig],
        ['audit.settings', $this->createMock(ImmutableConfig::class)],
      ]);

    $this->setProtectedProperty('configFactory', $configFactory);

    // Mock cache factory to return a database backend for all bins.
    $cacheBackend = $this->createMock(DatabaseBackend::class);
    $this->cacheFactory->method('get')
      ->willReturn($cacheBackend);

    // Mock module handler.
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    // Mock the database schema.
    $schema = $this->createMock(Schema::class);
    $schema->method('findTables')
      ->willReturn([]);
    $this->database->method('schema')
      ->willReturn($schema);

    // Set appRoot to empty temp dir for tag analysis.
    $tmpDir = sys_get_temp_dir() . '/audit_analyze_test_' . uniqid();
    mkdir($tmpDir, 0755, TRUE);
    $this->setProtectedProperty('appRoot', $tmpDir);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertIsArray($result['_files']);
    $this->assertIsArray($result['score']);
    $this->assertArrayHasKey('factors', $result['score']);
    $this->assertArrayHasKey('bin_config', $result['_files']);
    $this->assertArrayHasKey('backend_config', $result['_files']);
    $this->assertArrayHasKey('tag_usage', $result['_files']);

    rmdir($tmpDir);
  }

  /**
   * Tests analyze() skips disabled sections.
   *
   * @covers ::analyze
   */
  public function testAnalyzeSkipsDisabledSections(): void {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);

    $cacheConfig = $this->createMock(ImmutableConfig::class);
    $cacheConfig->method('get')
      ->willReturnCallback(function (string $key) {
        $values = [
          'ignore_bin_analysis' => TRUE,
          'ignore_backend_analysis' => FALSE,
          'ignore_tag_analysis' => TRUE,
        ];
        return $values[$key] ?? NULL;
      });

    $perfConfig = $this->createMock(ImmutableConfig::class);
    $perfConfig->method('get')
      ->with('cache.page.max_age')
      ->willReturn(3600);

    $configFactory->method('get')
      ->willReturnMap([
        ['audit_cache.settings', $cacheConfig],
        ['system.performance', $perfConfig],
      ]);

    $this->setProtectedProperty('configFactory', $configFactory);

    // Mock cache factory for backend analysis.
    $cacheBackend = $this->createMock(DatabaseBackend::class);
    $this->cacheFactory->method('get')
      ->willReturn($cacheBackend);

    // Mock module handler.
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayNotHasKey('bin_config', $result['_files']);
    $this->assertArrayHasKey('backend_config', $result['_files']);
    $this->assertArrayNotHasKey('tag_usage', $result['_files']);
  }

  /**
   * Tests analyze() with all sections disabled.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithAllSectionsDisabled(): void {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);

    $cacheConfig = $this->createMock(ImmutableConfig::class);
    $cacheConfig->method('get')
      ->willReturnCallback(function (string $key) {
        return TRUE;
      });

    $configFactory->method('get')
      ->with('audit_cache.settings')
      ->willReturn($cacheConfig);

    $this->setProtectedProperty('configFactory', $configFactory);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertEmpty($result['_files']);
    $this->assertArrayHasKey('factors', $result['score']);
  }

  /**
   * Tests analyzeDefaultBackend returns warning for database backend.
   *
   * Verifies that when the default backend is database-based,
   * the method returns a warning item with recommendation.
   *
   * @covers ::analyzeDefaultBackend
   */
  public function testAnalyzeDefaultBackendDatabase(): void {
    $result = $this->invokeProtectedMethod('analyzeDefaultBackend', [
      TRUE,
      'Drupal\Core\Cache\DatabaseBackendFactory',
      'Database',
    ]);

    $this->assertTrue($result['is_warning']);
    $this->assertEquals('warning', $result['item']['severity']);
    $this->assertEquals(
      'DEFAULT_BACKEND_DATABASE',
      $result['item']['code']
    );
    $this->assertArrayHasKey('recommendation', $result['item']['details']);
    $this->assertEquals(
      'Database',
      $result['item']['details']['backend_label']
    );
  }

  /**
   * Tests analyzeDefaultBackend returns info for fast backend.
   *
   * Verifies that when the default backend is fast (e.g., Redis),
   * the method returns an info item with no warning.
   *
   * @covers ::analyzeDefaultBackend
   */
  public function testAnalyzeDefaultBackendFast(): void {
    $result = $this->invokeProtectedMethod('analyzeDefaultBackend', [
      FALSE,
      'Drupal\redis\Cache\CacheBackendFactory',
      'Redis',
    ]);

    $this->assertFalse($result['is_warning']);
    $this->assertEquals('info', $result['item']['severity']);
    $this->assertEquals(
      'DEFAULT_BACKEND_FAST',
      $result['item']['code']
    );
    $this->assertEquals(
      'Redis',
      $result['item']['details']['backend_label']
    );
  }

  /**
   * Tests analyzeFastBackendModules when neither is installed.
   *
   * Verifies a warning is returned when no fast backend module
   * (Redis or Memcache) is installed.
   *
   * @covers ::analyzeFastBackendModules
   */
  public function testAnalyzeFastBackendModulesNone(): void {
    $result = $this->invokeProtectedMethod(
      'analyzeFastBackendModules',
      [FALSE, FALSE]
    );

    $this->assertTrue($result['is_warning']);
    $this->assertEquals('warning', $result['item']['severity']);
    $this->assertEquals(
      'NO_FAST_BACKEND_MODULE',
      $result['item']['code']
    );
    $this->assertFalse($result['item']['details']['redis_installed']);
    $this->assertFalse(
      $result['item']['details']['memcache_installed']
    );
  }

  /**
   * Tests analyzeFastBackendModules when Redis is installed.
   *
   * Verifies an info item is returned indicating Redis module
   * availability.
   *
   * @covers ::analyzeFastBackendModules
   */
  public function testAnalyzeFastBackendModulesRedis(): void {
    $result = $this->invokeProtectedMethod(
      'analyzeFastBackendModules',
      [TRUE, FALSE]
    );

    $this->assertFalse($result['is_warning']);
    $this->assertEquals('info', $result['item']['severity']);
    $this->assertEquals(
      'FAST_BACKEND_MODULE_INSTALLED',
      $result['item']['code']
    );
    $this->assertTrue($result['item']['details']['redis_installed']);
  }

  /**
   * Tests analyzeFastBackendModules when Memcache is installed.
   *
   * Verifies an info item is returned indicating Memcache module
   * availability when Redis is not installed.
   *
   * @covers ::analyzeFastBackendModules
   */
  public function testAnalyzeFastBackendModulesMemcache(): void {
    $result = $this->invokeProtectedMethod(
      'analyzeFastBackendModules',
      [FALSE, TRUE]
    );

    $this->assertFalse($result['is_warning']);
    $this->assertEquals('info', $result['item']['severity']);
    $this->assertTrue(
      $result['item']['details']['memcache_installed']
    );
  }

  /**
   * Tests analyzePageCache returns null when page cache enabled.
   *
   * Verifies no issue is reported when the Internal Page Cache
   * module is enabled.
   *
   * @covers ::analyzePageCache
   */
  public function testAnalyzePageCacheEnabled(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCache',
      [TRUE]
    );

    $this->assertNull($result);
  }

  /**
   * Tests analyzePageCache returns error when disabled.
   *
   * Verifies an error item is returned when the Internal Page Cache
   * module is not enabled.
   *
   * @covers ::analyzePageCache
   */
  public function testAnalyzePageCacheDisabled(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCache',
      [FALSE]
    );

    $this->assertNotNull($result);
    $this->assertEquals(1, $result['error_count']);
    $this->assertEquals('error', $result['item']['severity']);
    $this->assertEquals(
      'PAGE_CACHE_DISABLED',
      $result['item']['code']
    );
    $this->assertEquals(
      'page_cache',
      $result['item']['details']['module']
    );
  }

  /**
   * Tests analyzeDynamicPageCache returns null when enabled.
   *
   * Verifies no issue is reported when the Dynamic Page Cache
   * module is enabled.
   *
   * @covers ::analyzeDynamicPageCache
   */
  public function testAnalyzeDynamicPageCacheEnabled(): void {
    $result = $this->invokeProtectedMethod(
      'analyzeDynamicPageCache',
      [TRUE]
    );

    $this->assertNull($result);
  }

  /**
   * Tests analyzeDynamicPageCache returns error when disabled.
   *
   * Verifies an error item is returned when the Dynamic Page Cache
   * module is not enabled.
   *
   * @covers ::analyzeDynamicPageCache
   */
  public function testAnalyzeDynamicPageCacheDisabled(): void {
    $result = $this->invokeProtectedMethod(
      'analyzeDynamicPageCache',
      [FALSE]
    );

    $this->assertNotNull($result);
    $this->assertEquals(1, $result['error_count']);
    $this->assertEquals('error', $result['item']['severity']);
    $this->assertEquals(
      'DYNAMIC_PAGE_CACHE_DISABLED',
      $result['item']['code']
    );
    $this->assertEquals(
      'dynamic_page_cache',
      $result['item']['details']['module']
    );
  }

  /**
   * Tests analyzePageCacheMaxAge with zero value.
   *
   * Verifies an error is returned when the page cache max-age
   * is set to zero, meaning caching is effectively disabled.
   *
   * @covers ::analyzePageCacheMaxAge
   */
  public function testAnalyzePageCacheMaxAgeZero(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCacheMaxAge',
      [0]
    );

    $this->assertEquals(1, $result['error_count']);
    $this->assertEquals(0, $result['warning_count']);
    $this->assertEquals('error', $result['item']['severity']);
    $this->assertEquals(
      'PAGE_CACHE_MAX_AGE_ZERO',
      $result['item']['code']
    );
    $this->assertEquals(0, $result['item']['details']['value']);
  }

  /**
   * Tests analyzePageCacheMaxAge with low value under 3600.
   *
   * Verifies a warning is returned when the page cache max-age
   * is positive but below the recommended 3600 seconds.
   *
   * @covers ::analyzePageCacheMaxAge
   */
  public function testAnalyzePageCacheMaxAgeLow(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCacheMaxAge',
      [1800]
    );

    $this->assertEquals(0, $result['error_count']);
    $this->assertEquals(1, $result['warning_count']);
    $this->assertEquals('warning', $result['item']['severity']);
    $this->assertEquals(
      'PAGE_CACHE_MAX_AGE_LOW',
      $result['item']['code']
    );
    $this->assertEquals(1800, $result['item']['details']['value']);
  }

  /**
   * Tests analyzePageCacheMaxAge with good value of 3600.
   *
   * Verifies an info item is returned when the page cache max-age
   * is at the recommended threshold of 3600 seconds.
   *
   * @covers ::analyzePageCacheMaxAge
   */
  public function testAnalyzePageCacheMaxAgeGood(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCacheMaxAge',
      [3600]
    );

    $this->assertEquals(0, $result['error_count']);
    $this->assertEquals(0, $result['warning_count']);
    $this->assertEquals('info', $result['item']['severity']);
    $this->assertEquals(
      'PAGE_CACHE_MAX_AGE_OK',
      $result['item']['code']
    );
    $this->assertEquals(3600, $result['item']['details']['value']);
  }

  /**
   * Tests analyzePageCacheMaxAge with high value of 7200.
   *
   * Verifies an info item is returned when the page cache max-age
   * is above the recommended threshold.
   *
   * @covers ::analyzePageCacheMaxAge
   */
  public function testAnalyzePageCacheMaxAgeHigh(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePageCacheMaxAge',
      [7200]
    );

    $this->assertEquals(0, $result['error_count']);
    $this->assertEquals(0, $result['warning_count']);
    $this->assertEquals('info', $result['item']['severity']);
    $this->assertEquals(
      'PAGE_CACHE_MAX_AGE_OK',
      $result['item']['code']
    );
  }

  /**
   * Tests computeScoreFromIssues with no issues returns 100.
   *
   * Verifies the perfect score is returned when there are no
   * errors or warnings.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesNoIssues(): void {
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      0, 25, 0, 0, 20, 40,
    ]);

    $this->assertEquals(100, $result);
  }

  /**
   * Tests computeScoreFromIssues with errors applies penalty.
   *
   * Verifies that errors correctly reduce the score by the error
   * penalty amount per error.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesWithErrors(): void {
    // 100 - (2 * 25) = 50, floor 0.
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      2, 25, 0, 0, 20, 40,
    ]);

    $this->assertEquals(50, $result);
  }

  /**
   * Tests computeScoreFromIssues with errors respects floor.
   *
   * Verifies that when error penalties would push the score below
   * the error floor, the floor value is returned instead.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesErrorsFloor(): void {
    // 100 - (10 * 25) = -150, capped at floor 0.
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      10, 25, 0, 0, 20, 40,
    ]);

    $this->assertEquals(0, $result);
  }

  /**
   * Tests computeScoreFromIssues with warnings only.
   *
   * Verifies that warnings reduce the score by the warning penalty
   * amount when there are no errors.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesWarningsOnly(): void {
    // 100 - (2 * 20) = 60, floor 40.
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      0, 25, 0, 2, 20, 40,
    ]);

    $this->assertEquals(60, $result);
  }

  /**
   * Tests computeScoreFromIssues warnings respect floor.
   *
   * Verifies that when warning penalties would push the score below
   * the warning floor, the floor value is returned.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesWarningsFloor(): void {
    // 100 - (5 * 20) = 0, capped at floor 40.
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      0, 25, 0, 5, 20, 40,
    ]);

    $this->assertEquals(40, $result);
  }

  /**
   * Tests computeScoreFromIssues subtracts errors and warnings together.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesErrorsAndWarnings(): void {
    // 100 - (1 * 25) - (2 * 20) = 35, floor 0.
    $result = $this->invokeProtectedMethod('computeScoreFromIssues', [
      1, 25, 0, 2, 20, 40,
    ]);

    $this->assertEquals(35, $result);
  }

  /**
   * Tests that fixing an issue never lowers the score.
   *
   * @covers ::computeScoreFromIssues
   */
  public function testComputeScoreFromIssuesIsMonotonic(): void {
    for ($errors = 0; $errors <= 5; $errors++) {
      for ($warnings = 0; $warnings <= 6; $warnings++) {
        $score = $this->invokeProtectedMethod('computeScoreFromIssues', [$errors, 25, 0, $warnings, 20, 40]);
        if ($errors > 0) {
          $fixed_error = $this->invokeProtectedMethod('computeScoreFromIssues', [$errors - 1, 25, 0, $warnings, 20, 40]);
          $this->assertGreaterThanOrEqual($score, $fixed_error, "$errors errors, $warnings warnings");
        }
        if ($warnings > 0) {
          $fixed_warning = $this->invokeProtectedMethod('computeScoreFromIssues', [
            $errors, 25, 0, $warnings - 1, 20, 40,
          ]);
          $this->assertGreaterThanOrEqual($score, $fixed_warning, "$errors errors, $warnings warnings");
        }
      }
    }
  }

  /**
   * Tests describeIssues returns error message when errors exist.
   *
   * Verifies the error description is returned when there are
   * error-level issues present.
   *
   * @covers ::describeIssues
   */
  public function testDescribeIssuesWithErrors(): void {
    $result = $this->invokeProtectedMethod('describeIssues', [
      2, 'Error msg', 1, 'Warning msg', 'Success msg',
    ]);

    $this->assertEquals('Error msg', $result);
  }

  /**
   * Tests describeIssues returns warning message when only warnings.
   *
   * Verifies the warning description is returned when there are
   * no errors but warnings are present.
   *
   * @covers ::describeIssues
   */
  public function testDescribeIssuesWithWarnings(): void {
    $result = $this->invokeProtectedMethod('describeIssues', [
      0, 'Error msg', 3, 'Warning msg', 'Success msg',
    ]);

    $this->assertEquals('Warning msg', $result);
  }

  /**
   * Tests describeIssues returns success when no issues.
   *
   * Verifies the success description is returned when there are
   * neither errors nor warnings.
   *
   * @covers ::describeIssues
   */
  public function testDescribeIssuesSuccess(): void {
    $result = $this->invokeProtectedMethod('describeIssues', [
      0, 'Error msg', 0, 'Warning msg', 'Success msg',
    ]);

    $this->assertEquals('Success msg', $result);
  }

  /**
   * Tests incrementSeverityCounter increments error counter.
   *
   * Verifies the errors counter is incremented when the severity
   * is 'error'.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterError(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $this->invokeProtectedMethod('incrementSeverityCounter', [
      &$counters, 'error',
    ]);

    $this->assertEquals(1, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertEquals(0, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter increments warning counter.
   *
   * Verifies the warnings counter is incremented when the severity
   * is 'warning'.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterWarning(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $this->invokeProtectedMethod('incrementSeverityCounter', [
      &$counters, 'warning',
    ]);

    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(1, $counters['warnings']);
    $this->assertEquals(0, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter increments notice counter.
   *
   * Verifies the notices counter is incremented for any severity
   * that is not 'error' or 'warning' (e.g. 'notice').
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterNotice(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $this->invokeProtectedMethod('incrementSeverityCounter', [
      &$counters, 'notice',
    ]);

    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertEquals(1, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter does not count informational items.
   *
   * Informational and acknowledged items fall through to the default branch
   * and leave every counter unchanged.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterDefault(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $this->invokeProtectedMethod('incrementSeverityCounter', [
      &$counters, 'info',
    ]);

    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertEquals(0, $counters['notices']);
  }

  /**
   * Tests scanFileForTagPatterns detects multiple patterns in one file.
   *
   * Verifies that scanning a file with multiple problematic patterns
   * appends all detected issues and increments appropriate counters.
   *
   * @covers ::scanFileForTagPatterns
   */
  public function testScanFileForTagPatternsMultiplePatterns(): void {
    $content = "<?php\n"
      . "\$a = ['#cache' => ['tags' => ['node_list']]];\n"
      . "\$b = ['#cache' => ['tags' => ['rendered']]];\n";
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('scanFileForTagPatterns', [
      $content, 'test/file.php', &$results, &$counters,
    ]);

    $codes = array_column($results, 'code');
    $this->assertContains('GENERIC_NODE_LIST_TAG', $codes);
    $this->assertContains('RENDERED_TAG_USED', $codes);
    $this->assertGreaterThan(0, $counters['warnings']);
    $this->assertGreaterThan(0, $counters['errors']);
  }

  /**
   * Tests scanFileForTagPatterns reports correct line numbers.
   *
   * Verifies that the line number reported for a match is calculated
   * correctly based on the offset of the match in the content.
   *
   * @covers ::scanFileForTagPatterns
   */
  public function testScanFileForTagPatternsLineNumbers(): void {
    $content = "<?php\n\n\n\n\$a = ['#cache' => ['tags' => ['node_list']]];\n";
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('scanFileForTagPatterns', [
      $content, 'module/src/Test.php', &$results, &$counters,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertNotEmpty($results);
    $this->assertEquals(5, $results[0]['details']['line']);
    $this->assertEquals(
      'module/src/Test.php',
      $results[0]['details']['file']
    );
    $this->assertEquals(
      'generic_node_list',
      $results[0]['details']['pattern_id']
    );
  }

  /**
   * Tests scanFileForTagPatterns with no matches.
   *
   * Verifies that a file with clean code produces no results and
   * counters remain at zero.
   *
   * @covers ::scanFileForTagPatterns
   */
  public function testScanFileForTagPatternsNoMatches(): void {
    $content = "<?php\n\$build = ['#cache' => ['tags' => "
      . "['node_list:article'], 'max-age' => 3600]];\n";
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('scanFileForTagPatterns', [
      $content, 'clean/file.php', &$results, &$counters,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertEmpty($results);
    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertEquals(0, $counters['notices']);
  }

  /**
   * Tests scanFileForTagPatterns detects permanent cache without tags.
   *
   * Verifies that the PERMANENT_CACHE_NO_TAGS pattern is detected
   * when a permanent max-age is set without cache tags.
   *
   * @covers ::scanFileForTagPatterns
   */
  public function testScanFileForTagPatternsPermanentNoTags(): void {
    $content = "<?php\n\$build = ['#cache' => "
      . "['max-age' => Cache::PERMANENT]];\n";
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('scanFileForTagPatterns', [
      $content, 'module/src/Block.php', &$results, &$counters,
    ]);

    $codes = array_column($results, 'code');
    $this->assertContains('PERMANENT_CACHE_NO_TAGS', $codes);
    $this->assertGreaterThan(0, $counters['warnings']);
  }

  /**
   * Tests calculateBackendConfigFactor with no data returns perfect.
   *
   * Verifies that missing backend_config data produces a perfect
   * score of 100 with the correct weight and label.
   *
   * @covers ::calculateBackendConfigFactor
   */
  public function testCalculateBackendConfigFactorNoData(): void {
    $result = $this->invokeProtectedMethod(
      'calculateBackendConfigFactor',
      [[]]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(35, $result['weight']);
    $this->assertIsString($result['label']);
    $this->assertIsString($result['description']);
  }

  /**
   * Tests calculateBackendConfigFactor with errors.
   *
   * Verifies that backend configuration errors produce the expected
   * penalty and error-specific description.
   *
   * @covers ::calculateBackendConfigFactor
   */
  public function testCalculateBackendConfigFactorWithErrors(): void {
    $files = [
      'backend_config' => [
        'summary' => [
          'errors' => 2,
          'warnings' => 1,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateBackendConfigFactor',
      [$files]
    );

    // 100 - (2 * 25) - (1 * 20) = 30, floor 0.
    $this->assertEquals(30, $result['score']);
    $this->assertStringContainsString(
      'critical',
      $result['description']
    );
  }

  /**
   * Tests calculateBackendConfigFactor with warnings only.
   *
   * Verifies that backend configuration warnings produce the expected
   * penalty and warning-specific description.
   *
   * @covers ::calculateBackendConfigFactor
   */
  public function testCalculateBackendConfigFactorWithWarnings(): void {
    $files = [
      'backend_config' => [
        'summary' => [
          'errors' => 0,
          'warnings' => 2,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateBackendConfigFactor',
      [$files]
    );

    // max(40, 100 - (2 * 20)) = 60.
    $this->assertEquals(60, $result['score']);
    $this->assertStringContainsString(
      'warning',
      $result['description']
    );
  }

  /**
   * Tests calculateBinConfigFactor with no data returns perfect.
   *
   * Verifies that missing bin_config data produces a perfect score
   * of 100.
   *
   * @covers ::calculateBinConfigFactor
   */
  public function testCalculateBinConfigFactorNoData(): void {
    $result = $this->invokeProtectedMethod(
      'calculateBinConfigFactor',
      [[]]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(30, $result['weight']);
    $this->assertStringContainsString(
      'properly configured',
      $result['description']
    );
  }

  /**
   * Tests calculateBinConfigFactor with warnings.
   *
   * Verifies that bin configuration warnings reduce the score by
   * 15 points each with a floor of 40.
   *
   * @covers ::calculateBinConfigFactor
   */
  public function testCalculateBinConfigFactorWithWarnings(): void {
    $files = [
      'bin_config' => [
        'summary' => [
          'errors' => 0,
          'warnings' => 2,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateBinConfigFactor',
      [$files]
    );

    // max(40, 100 - (2 * 15)) = 70.
    $this->assertEquals(70, $result['score']);
    $this->assertStringContainsString(
      'database backend',
      $result['description']
    );
  }

  /**
   * Tests calculateTagUsageFactor with no data returns perfect.
   *
   * Verifies that missing tag_usage data produces a perfect score
   * of 100.
   *
   * @covers ::calculateTagUsageFactor
   */
  public function testCalculateTagUsageFactorNoData(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTagUsageFactor',
      [[]]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(35, $result['weight']);
    $this->assertStringContainsString(
      'correctly',
      $result['description']
    );
  }

  /**
   * Tests calculateTagUsageFactor with errors.
   *
   * Verifies that cache tag errors produce the expected score
   * penalty and error description.
   *
   * @covers ::calculateTagUsageFactor
   */
  public function testCalculateTagUsageFactorWithErrors(): void {
    $files = [
      'tag_usage' => [
        'summary' => [
          'errors' => 3,
          'warnings' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateTagUsageFactor',
      [$files]
    );

    // 100 - (3 * 25) = 25, floor 0.
    $this->assertEquals(25, $result['score']);
    $this->assertStringContainsString(
      'critical',
      $result['description']
    );
  }

  /**
   * Tests calculateTagUsageFactor with warnings only.
   *
   * Verifies that cache tag warnings produce the expected score
   * penalty and warning description.
   *
   * @covers ::calculateTagUsageFactor
   */
  public function testCalculateTagUsageFactorWithWarnings(): void {
    $files = [
      'tag_usage' => [
        'summary' => [
          'errors' => 0,
          'warnings' => 2,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateTagUsageFactor',
      [$files]
    );

    // max(40, 100 - (2 * 15)) = 70.
    $this->assertEquals(70, $result['score']);
    $this->assertStringContainsString(
      'warning',
      $result['description']
    );
  }

  /**
   * Tests buildBackendIssueItem creates correct item structure.
   *
   * Verifies that the backend issue item builder correctly maps
   * severity, code, label, and recommendation from input data.
   *
   * @covers ::buildBackendIssueItem
   */
  public function testBuildBackendIssueItemStructure(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'DEFAULT_BACKEND_DATABASE',
            'message' => 'Database backend',
            'details' => [
              'recommendation' => 'Use Redis',
              'setting' => 'cache.default',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
    $item = $result[0];
    $this->assertEquals('warning', $item['severity']);
    $this->assertEquals(
      'DEFAULT_BACKEND_DATABASE',
      $item['code']
    );
    $this->assertEquals('Database backend', $item['label']);
    $this->assertEquals('cache.default', $item['file']);
    $this->assertNotNull($item['description']);
    $this->assertContains('backend', $item['tags']);
    $this->assertContains('config', $item['tags']);
  }

  /**
   * Tests buildBackendIssueItem with module detail instead of setting.
   *
   * Verifies that when a backend issue has a 'module' detail
   * instead of 'setting', it is used for the file field.
   *
   * @covers ::buildBackendIssueItem
   */
  public function testBuildBackendIssueItemWithModule(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PAGE_CACHE_DISABLED',
            'message' => 'Page cache disabled',
            'details' => [
              'module' => 'page_cache',
              'recommendation' => 'Enable page cache',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $item = $result[0];
    $this->assertEquals('page_cache', $item['file']);
  }

  /**
   * Tests buildBackendIssueItem with empty recommendation.
   *
   * Verifies that when no recommendation is present in the details,
   * the description is null.
   *
   * @covers ::buildBackendIssueItem
   */
  public function testBuildBackendIssueItemNoRecommendation(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'backend_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'SOME_ISSUE',
            'message' => 'Some issue',
            'details' => [],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBackendIssues',
      [$files]
    );

    $item = $result[0];
    $this->assertNull($item['description']);
  }

  /**
   * Tests buildBinIssueItem creates correct item structure.
   *
   * Verifies that the bin issue item builder correctly maps bin name,
   * description, recommendation, and backend label from input data.
   *
   * @covers ::buildBinIssueItem
   * @covers ::buildBinIssueDescription
   */
  public function testBuildBinIssueItemStructure(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BIN_ON_DATABASE',
            'message' => 'High-traffic bin on database',
            'details' => [
              'bin' => 'cache_render',
              'backend_label' => 'Database',
              'description' => 'Render cache',
              'recommendation' => 'Use fast backend',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [$files]
    );

    $item = $result[0];
    $this->assertEquals('warning', $item['severity']);
    $this->assertEquals('BIN_ON_DATABASE', $item['code']);
    $this->assertEquals('cache_render', $item['file']);
    $this->assertContains('bin', $item['tags']);
    $this->assertContains('Database', $item['tags']);
    // Description should combine description + recommendation.
    $this->assertNotNull($item['description']);
  }

  /**
   * Tests buildBinIssueDescription with description and recommendation.
   *
   * Verifies that both description and recommendation are combined
   * into a single description string.
   *
   * @covers ::buildBinIssueDescription
   */
  public function testBuildBinIssueDescriptionCombined(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BIN_ON_DATABASE',
            'message' => 'Bin warning',
            'details' => [
              'bin' => 'cache_default',
              'backend_label' => 'Database',
              'description' => 'General cache',
              'recommendation' => 'Use Redis',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [$files]
    );

    $item = $result[0];
    // formatDescriptionMarkup wraps in <p> tag.
    $this->assertStringContainsString(
      'General cache',
      $item['description']['#markup']
    );
    $this->assertStringContainsString(
      'Use Redis',
      $item['description']['#markup']
    );
  }

  /**
   * Tests buildBinIssueDescription with empty recommendation.
   *
   * Verifies that when no recommendation is provided, only the
   * description text is used.
   *
   * @covers ::buildBinIssueDescription
   */
  public function testBuildBinIssueDescriptionNoRecommendation(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'bin_config' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BIN_ON_DATABASE',
            'message' => 'Bin warning',
            'details' => [
              'bin' => 'cache_default',
              'backend_label' => 'Database',
              'description' => 'General cache',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildBinIssues',
      [$files]
    );

    $item = $result[0];
    $this->assertStringContainsString(
      'General cache',
      $item['description']['#markup']
    );
  }

  /**
   * Tests buildTagIssueItem creates correct item structure.
   *
   * Verifies that the tag issue item builder correctly maps file,
   * line, recommendation, and pattern_id from input data.
   *
   * @covers ::buildTagIssueItem
   * @covers ::buildFileInfo
   */
  public function testBuildTagIssueItemStructure(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'CACHE_MAX_AGE_ZERO',
            'message' => 'Max-age zero found',
            'details' => [
              'file' => 'modules/custom/test/src/Block.php',
              'line' => 42,
              'pattern_id' => 'max_age_zero',
              'recommendation' => 'Use lazy_builder',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $item = $result[0];
    $this->assertEquals('error', $item['severity']);
    $this->assertEquals('CACHE_MAX_AGE_ZERO', $item['code']);
    $this->assertEquals(
      'modules/custom/test/src/Block.php:42',
      $item['file']
    );
    $this->assertContains('cache-tag', $item['tags']);
    $this->assertContains('max_age_zero', $item['tags']);
    $this->assertNotNull($item['description']);
  }

  /**
   * Tests buildFileInfo with file and line.
   *
   * Verifies that file info string is formatted as "file:line"
   * when both file and line are provided.
   *
   * @covers ::buildFileInfo
   */
  public function testBuildFileInfoWithLine(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'GENERIC_NODE_LIST_TAG',
            'message' => 'Generic node_list tag',
            'details' => [
              'file' => 'src/Service.php',
              'line' => 100,
              'pattern_id' => 'generic_node_list',
              'recommendation' => 'Use bundle-specific tag',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertEquals('src/Service.php:100', $result[0]['file']);
  }

  /**
   * Tests buildFileInfo with file but no line.
   *
   * Verifies that file info string contains only the file path
   * when no line number is provided.
   *
   * @covers ::buildFileInfo
   */
  public function testBuildFileInfoWithoutLine(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'GENERIC_NODE_LIST_TAG',
            'message' => 'Generic tag',
            'details' => [
              'file' => 'src/Service.php',
              'pattern_id' => 'generic_node_list',
              'recommendation' => 'Fix it',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertEquals('src/Service.php', $result[0]['file']);
  }

  /**
   * Tests buildFileInfo with empty file.
   *
   * Verifies that an empty string is returned when no file path
   * is provided in the details.
   *
   * @covers ::buildFileInfo
   */
  public function testBuildFileInfoEmpty(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $ui = $this->componentBuilder;
        $items = [];
        foreach ($results as $item) {
          $items[] = $callback($item, $ui);
        }
        return $items;
      });

    $files = [
      'tag_usage' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'CACHE_CLEAR_ALL',
            'message' => 'Cache clear all',
            'details' => [
              'pattern_id' => 'cache_clear_all',
              'recommendation' => 'Do not clear all',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildTagIssues',
      [$files]
    );

    $this->assertEquals('', $result[0]['file']);
  }

  /**
   * Tests buildBackendStatusRow dispatches to default backend row.
   *
   * Verifies that DEFAULT_BACKEND_FAST code dispatches to the
   * correct row builder and the ui->row method is called.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildDefaultBackendRow
   */
  public function testBuildBackendStatusRowDefaultBackend(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row', 'cells' => 'default']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'DEFAULT_BACKEND_FAST',
        'severity' => 'info',
        'details' => [
          'backend_label' => 'Redis',
          'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
        ],
      ],
    ]);

    $this->assertNotNull($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildBackendStatusRow with database backend warning.
   *
   * Verifies that DEFAULT_BACKEND_DATABASE code with warning severity
   * dispatches correctly and produces a row.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildDefaultBackendRow
   */
  public function testBuildBackendStatusRowDatabaseWarning(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'DEFAULT_BACKEND_DATABASE',
        'severity' => 'warning',
        'details' => [
          'backend_label' => 'Database',
        ],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow dispatches fast backend module.
   *
   * Verifies that FAST_BACKEND_MODULE_INSTALLED code dispatches
   * to the fast backend module row builder.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildFastBackendModuleRow
   */
  public function testBuildBackendStatusRowFastModule(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'FAST_BACKEND_MODULE_INSTALLED',
        'severity' => 'info',
        'details' => [
          'redis_installed' => TRUE,
          'memcache_installed' => FALSE,
        ],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow with no fast backend module warning.
   *
   * Verifies that NO_FAST_BACKEND_MODULE code dispatches to the fast
   * backend module row builder with correct details.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildFastBackendModuleRow
   */
  public function testBuildBackendStatusRowNoFastModule(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'NO_FAST_BACKEND_MODULE',
        'severity' => 'warning',
        'details' => [
          'redis_installed' => FALSE,
          'memcache_installed' => FALSE,
        ],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow with memcache only installed.
   *
   * Verifies that the fast backend module row shows Memcache
   * label when only Memcache is installed.
   *
   * @covers ::buildFastBackendModuleRow
   */
  public function testBuildBackendStatusRowMemcacheModule(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'FAST_BACKEND_MODULE_INSTALLED',
        'severity' => 'info',
        'details' => [
          'redis_installed' => FALSE,
          'memcache_installed' => TRUE,
        ],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow dispatches page cache disabled.
   *
   * Verifies that PAGE_CACHE_DISABLED code dispatches to the
   * correct page cache disabled row builder.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildPageCacheDisabledRow
   */
  public function testBuildBackendStatusRowPageCacheDisabled(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'PAGE_CACHE_DISABLED',
        'severity' => 'error',
        'details' => ['module' => 'page_cache'],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow dispatches dynamic page cache disabled.
   *
   * Verifies that DYNAMIC_PAGE_CACHE_DISABLED code dispatches to
   * the dynamic page cache disabled row builder.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildDynamicPageCacheDisabledRow
   */
  public function testBuildBackendStatusRowDynamicCacheDisabled(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'DYNAMIC_PAGE_CACHE_DISABLED',
        'severity' => 'error',
        'details' => ['module' => 'dynamic_page_cache'],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow dispatches max age zero.
   *
   * Verifies that PAGE_CACHE_MAX_AGE_ZERO code dispatches to the
   * max age row builder with error severity.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildPageCacheMaxAgeRow
   * @covers ::formatMaxAgeDisplay
   */
  public function testBuildBackendStatusRowMaxAgeZero(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'PAGE_CACHE_MAX_AGE_ZERO',
        'severity' => 'error',
        'message' => 'Max-age is 0',
        'details' => ['value' => 0],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow dispatches max age low.
   *
   * Verifies that PAGE_CACHE_MAX_AGE_LOW code dispatches to the
   * max age row builder with warning severity.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildPageCacheMaxAgeRow
   * @covers ::formatMaxAgeDisplay
   */
  public function testBuildBackendStatusRowMaxAgeLow(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'PAGE_CACHE_MAX_AGE_LOW',
        'severity' => 'warning',
        'message' => 'Max-age is low',
        'details' => ['value' => 1800],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests that result messages are plain text and escaped once in tables.
   *
   * @covers ::analyzeDefaultBackend
   * @covers ::buildPageCacheMaxAgeRow
   */
  public function testResultMessagePlainTextAndEscapedOnceInRow(): void {
    $label = 'Tom & "Jerry" <b>\'s';
    $result = $this->invokeProtectedMethod('analyzeDefaultBackend', [FALSE, 'Foo', $label]);
    $this->assertSame('Default cache backend is Tom & "Jerry" <b>\'s.', $result['item']['message']);

    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')->willReturnArgument(0);

    $row = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'PAGE_CACHE_MAX_AGE_OK',
        'severity' => 'info',
        'message' => $label,
        'details' => ['value' => 7200],
      ],
    ]);

    $this->assertSame('Tom &amp; &quot;Jerry&quot; &lt;b&gt;&#039;s', $row[2]);
  }

  /**
   * Tests buildBackendStatusRow dispatches max age ok.
   *
   * Verifies that PAGE_CACHE_MAX_AGE_OK code dispatches to the
   * max age row builder with info severity.
   *
   * @covers ::buildBackendStatusRow
   * @covers ::buildPageCacheMaxAgeRow
   * @covers ::formatMaxAgeDisplay
   */
  public function testBuildBackendStatusRowMaxAgeOk(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'PAGE_CACHE_MAX_AGE_OK',
        'severity' => 'info',
        'message' => 'Max-age OK',
        'details' => ['value' => 7200],
      ],
    ]);

    $this->assertNotNull($result);
  }

  /**
   * Tests buildBackendStatusRow returns null for unknown code.
   *
   * Verifies that an unrecognized result code causes the method
   * to return null.
   *
   * @covers ::buildBackendStatusRow
   */
  public function testBuildBackendStatusRowUnknownCode(): void {
    $result = $this->invokeProtectedMethod('buildBackendStatusRow', [
      [
        'code' => 'UNKNOWN_CODE',
        'severity' => 'info',
        'details' => [],
      ],
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests formatMaxAgeDisplay with zero value returns disabled.
   *
   * Verifies that a max-age of zero renders as "Disabled".
   *
   * @covers ::formatMaxAgeDisplay
   */
  public function testFormatMaxAgeDisplayZero(): void {
    $result = $this->invokeProtectedMethod(
      'formatMaxAgeDisplay',
      [0]
    );

    $this->assertEquals('Disabled', $result);
  }

  /**
   * Tests formatMaxAgeDisplay with value under 3600 shows minutes.
   *
   * Verifies that a max-age under 3600 renders as minutes.
   *
   * @covers ::formatMaxAgeDisplay
   */
  public function testFormatMaxAgeDisplayMinutes(): void {
    $result = $this->invokeProtectedMethod(
      'formatMaxAgeDisplay',
      [1800]
    );

    $this->assertStringContainsString('30', $result);
    $this->assertStringContainsString('minutes', $result);
  }

  /**
   * Tests formatMaxAgeDisplay with value of exactly 3600.
   *
   * Verifies that a max-age of exactly 3600 renders as minutes
   * since the condition is > 3600 for hours.
   *
   * @covers ::formatMaxAgeDisplay
   */
  public function testFormatMaxAgeDisplayExactly3600(): void {
    $result = $this->invokeProtectedMethod(
      'formatMaxAgeDisplay',
      [3600]
    );

    // 3600 is NOT > 3600, so it shows minutes.
    $this->assertStringContainsString('60', $result);
    $this->assertStringContainsString('minutes', $result);
  }

  /**
   * Tests formatMaxAgeDisplay with value above 3600 shows hours.
   *
   * Verifies that a max-age above 3600 renders as hours.
   *
   * @covers ::formatMaxAgeDisplay
   */
  public function testFormatMaxAgeDisplayHours(): void {
    $result = $this->invokeProtectedMethod(
      'formatMaxAgeDisplay',
      [7200]
    );

    $this->assertStringContainsString('2', $result);
    $this->assertStringContainsString('hours', $result);
  }

  /**
   * Tests buildBinInventoryHeaders returns four header columns.
   *
   * Verifies the bin inventory table has the expected four header
   * columns: Bin, Backend, Traffic, Status.
   *
   * @covers ::buildBinInventoryHeaders
   */
  public function testBuildBinInventoryHeaders(): void {
    $this->componentBuilder->method('header')
      ->willReturnCallback(function ($label) {
        return ['#label' => $label];
      });

    $result = $this->invokeProtectedMethod(
      'buildBinInventoryHeaders',
      []
    );

    $this->assertCount(4, $result);
  }

  /**
   * Tests buildBinInventoryRow for high-traffic database bin.
   *
   * Verifies that a high-traffic bin on database backend produces
   * a row with warning severity.
   *
   * @covers ::buildBinInventoryRow
   * @covers ::getTrafficLabel
   * @covers ::getBinStatusBadge
   */
  public function testBuildBinInventoryRowHighTrafficDb(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('cache_default');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return [
          '#type' => 'row',
          '#severity' => $severity,
          '#cells' => $cells,
        ];
      });

    $result = $this->invokeProtectedMethod('buildBinInventoryRow', [
      'cache_default',
      [
        'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
        'backend_label' => 'Database',
      ],
    ]);

    $this->assertEquals('warning', $result['#severity']);
  }

  /**
   * Tests buildBinInventoryRow for non-problematic bin.
   *
   * Verifies that a bin with fast backend or low traffic produces
   * a row without warning severity.
   *
   * @covers ::buildBinInventoryRow
   * @covers ::getTrafficLabel
   * @covers ::getBinStatusBadge
   */
  public function testBuildBinInventoryRowNonProblematic(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('cache_default');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return [
          '#type' => 'row',
          '#severity' => $severity,
          '#cells' => $cells,
        ];
      });

    $result = $this->invokeProtectedMethod('buildBinInventoryRow', [
      'cache_default',
      [
        'backend_class' => 'Drupal\redis\Cache\CacheBackendFactory',
        'backend_label' => 'Redis',
      ],
    ]);

    $this->assertNull($result['#severity']);
  }

  /**
   * Tests buildBinInventoryRow for low-traffic database bin.
   *
   * Verifies that a low-traffic bin on database backend does NOT
   * get flagged as problematic.
   *
   * @covers ::buildBinInventoryRow
   * @covers ::getTrafficLabel
   * @covers ::getBinStatusBadge
   */
  public function testBuildBinInventoryRowLowTrafficDb(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('cache_bootstrap');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return [
          '#type' => 'row',
          '#severity' => $severity,
        ];
      });

    $result = $this->invokeProtectedMethod('buildBinInventoryRow', [
      'cache_bootstrap',
      [
        'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
        'backend_label' => 'Database',
      ],
    ]);

    // Low-traffic bin on database is not problematic.
    $this->assertNull($result['#severity']);
  }

  /**
   * Tests getTrafficLabel returns High for high-traffic bins.
   *
   * Verifies the correct label is returned for high-traffic status.
   *
   * @covers ::getTrafficLabel
   */
  public function testGetTrafficLabelHigh(): void {
    $result = $this->invokeProtectedMethod(
      'getTrafficLabel',
      [TRUE]
    );

    $this->assertEquals('High', $result);
  }

  /**
   * Tests getTrafficLabel returns Normal for non-high-traffic bins.
   *
   * Verifies the correct label is returned for normal traffic status.
   *
   * @covers ::getTrafficLabel
   */
  public function testGetTrafficLabelNormal(): void {
    $result = $this->invokeProtectedMethod(
      'getTrafficLabel',
      [FALSE]
    );

    $this->assertEquals('Normal', $result);
  }

  /**
   * Tests getBinStatusBadge returns warning badge for problematic bins.
   *
   * Verifies that a problematic bin gets a warning badge string.
   *
   * @covers ::getBinStatusBadge
   */
  public function testGetBinStatusBadgeProblematic(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($label, $type) {
        return '<span class="' . $type . '">' . $label . '</span>';
      });

    $result = $this->invokeProtectedMethod(
      'getBinStatusBadge',
      [TRUE]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('warning', $result);
  }

  /**
   * Tests getBinStatusBadge returns success badge for OK bins.
   *
   * Verifies that a non-problematic bin gets a success badge string.
   *
   * @covers ::getBinStatusBadge
   */
  public function testGetBinStatusBadgeOk(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($label, $type) {
        return '<span class="' . $type . '">' . $label . '</span>';
      });

    $result = $this->invokeProtectedMethod(
      'getBinStatusBadge',
      [FALSE]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('success', $result);
  }

  /**
   * Tests filterIssueResults filters out non-issue severities.
   *
   * Verifies that only error and warning severity items are kept
   * and info/notice items are filtered out.
   *
   * @covers ::filterIssueResults
   */
  public function testFilterIssueResultsFiltersCorrectly(): void {
    $results = [
      ['severity' => 'error', 'code' => 'ERR'],
      ['severity' => 'warning', 'code' => 'WARN'],
      ['severity' => 'info', 'code' => 'INFO'],
      ['severity' => 'notice', 'code' => 'NOTICE'],
    ];

    $filtered = $this->invokeProtectedMethod(
      'filterIssueResults',
      [$results]
    );

    $codes = array_column($filtered, 'code');
    $this->assertContains('ERR', $codes);
    $this->assertContains('WARN', $codes);
    $this->assertNotContains('INFO', $codes);
    $this->assertNotContains('NOTICE', $codes);
    $this->assertCount(2, $filtered);
  }

  /**
   * Tests extractBinsFromResults finds BIN_SUMMARY bins.
   *
   * Verifies that the extractor correctly finds and returns the
   * bins data from a BIN_SUMMARY result item.
   *
   * @covers ::extractBinsFromResults
   */
  public function testExtractBinsFromResultsFound(): void {
    $results = [
      [
        'code' => 'BIN_ON_DATABASE',
        'details' => ['bin' => 'cache_default'],
      ],
      [
        'code' => 'BIN_SUMMARY',
        'details' => [
          'bins' => [
            'cache_default' => [
              'backend_class' => 'Drupal\Core\Cache\DatabaseBackendFactory',
              'backend_label' => 'Database',
            ],
          ],
        ],
      ],
    ];

    $bins = $this->invokeProtectedMethod(
      'extractBinsFromResults',
      [$results]
    );

    $this->assertArrayHasKey('cache_default', $bins);
    $this->assertEquals(
      'Database',
      $bins['cache_default']['backend_label']
    );
  }

  /**
   * Tests extractBinsFromResults returns empty without BIN_SUMMARY.
   *
   * Verifies that an empty array is returned when no BIN_SUMMARY
   * result item is found.
   *
   * @covers ::extractBinsFromResults
   */
  public function testExtractBinsFromResultsNotFound(): void {
    $results = [
      ['code' => 'BIN_ON_DATABASE', 'details' => []],
    ];

    $bins = $this->invokeProtectedMethod(
      'extractBinsFromResults',
      [$results]
    );

    $this->assertEmpty($bins);
  }

  /**
   * Tests formatDescriptionMarkup with non-empty string.
   *
   * Verifies that a non-empty description returns a render array
   * with the text wrapped in a paragraph tag.
   *
   * @covers ::formatDescriptionMarkup
   */
  public function testFormatDescriptionMarkupWithContent(): void {
    $result = $this->invokeProtectedMethod(
      'formatDescriptionMarkup',
      ['Use Redis for better performance']
    );

    $this->assertNotNull($result);
    $this->assertArrayHasKey('#markup', $result);
    $this->assertStringContainsString(
      '<p>Use Redis for better performance</p>',
      $result['#markup']
    );
  }

  /**
   * Tests formatDescriptionMarkup with empty string returns null.
   *
   * Verifies that an empty description returns null to indicate
   * no description render array should be displayed.
   *
   * @covers ::formatDescriptionMarkup
   */
  public function testFormatDescriptionMarkupEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'formatDescriptionMarkup',
      ['']
    );

    $this->assertNull($result);
  }

  /**
   * Tests extractRecommendation returns recommendation from details.
   *
   * Verifies that the recommendation text is extracted from the
   * details array when present.
   *
   * @covers ::extractRecommendation
   */
  public function testExtractRecommendationPresent(): void {
    $result = $this->invokeProtectedMethod('extractRecommendation', [
      ['recommendation' => 'Install Redis'],
    ]);

    $this->assertEquals('Install Redis', $result);
  }

  /**
   * Tests extractRecommendation returns empty when not present.
   *
   * Verifies that an empty string is returned when no recommendation
   * key exists in the details array.
   *
   * @covers ::extractRecommendation
   */
  public function testExtractRecommendationMissing(): void {
    $result = $this->invokeProtectedMethod(
      'extractRecommendation',
      [[]]
    );

    $this->assertEquals('', $result);
  }

  /**
   * Tests buildCheckContent dispatches backend_status with max age rows.
   *
   * Verifies that PAGE_CACHE_MAX_AGE_LOW and PAGE_CACHE_MAX_AGE_OK
   * codes are dispatched to the max age row builder correctly.
   *
   * @covers ::buildCheckContent
   * @covers ::buildBackendStatus
   */
  public function testBuildCheckContentBackendStatusMaxAgeVariants(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'backend_config' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'PAGE_CACHE_MAX_AGE_LOW',
              'message' => 'Max-age low',
              'details' => ['value' => 1800],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'backend_status',
      $data
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent dispatches bin_issues with issues.
   *
   * Verifies the bin issue callback is invoked correctly when
   * there are bin issues present.
   *
   * @covers ::buildCheckContent
   * @covers ::buildBinIssues
   */
  public function testBuildCheckContentBinIssuesWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'bin_config' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'BIN_ON_DATABASE',
              'message' => 'Bin on database',
              'details' => [
                'bin' => 'cache_render',
                'backend_label' => 'Database',
                'description' => 'Render cache',
                'recommendation' => 'Use Redis',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'bin_issues',
      $data
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent dispatches tag_issues with issues.
   *
   * Verifies the tag issue callback is invoked correctly when
   * there are tag issues present.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTagIssues
   */
  public function testBuildCheckContentTagIssuesWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'tag_usage' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'RENDERED_TAG_USED',
              'message' => 'Rendered tag used',
              'details' => [
                'file' => 'src/Block.php',
                'line' => 10,
                'pattern_id' => 'rendered_tag',
                'recommendation' => 'Use specific tags',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'tag_issues',
      $data
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Recursively deletes a directory.
   *
   * @param string $dir
   *   The directory path to delete.
   */
  protected function recursiveDelete(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }
    $items = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
      /** @var \SplFileInfo $item */
      if ($item->isDir()) {
        rmdir($item->getPathname());
      }
      else {
        unlink($item->getPathname());
      }
    }
    rmdir($dir);
  }

}
