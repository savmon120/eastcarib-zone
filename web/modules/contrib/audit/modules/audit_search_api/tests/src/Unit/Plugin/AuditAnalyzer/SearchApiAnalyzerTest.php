<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_search_api\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_search_api\Plugin\AuditAnalyzer\SearchApiAnalyzer;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;

/**
 * Unit tests for SearchApiAnalyzer plugin.
 *
 * Tests the analysis of Search API configuration including servers,
 * indexes, connectivity, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_search_api\Plugin\AuditAnalyzer\SearchApiAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class SearchApiAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The cache backend holding server availability probe results.
   */
  protected MemoryBackend $cache;

  /**
   * The current request time returned by the mocked time service.
   */
  protected int $requestTime = 1700000000;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_search_api\Plugin\AuditAnalyzer\SearchApiAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'search_api',
      'label' => 'Search API Audit',
      'description' => 'Audits Search API indexes and servers.',
      'menu_title' => 'Search API',
      'output_directory' => 'search_api',
      'weight' => 3,
    ];

    $this->analyzer = new SearchApiAnalyzer(
      [],
      'search_api',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')
      ->willReturnCallback(fn() => $this->requestTime);
    $this->cache = new MemoryBackend($time);
    $this->setProtectedProperty('cache', $this->cache);
    $this->setProtectedProperty('time', $time);

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Creates a mock Search API server entity.
   *
   * @param string $id
   *   The server ID.
   * @param string $label
   *   The server label.
   * @param bool $enabled
   *   Whether the server is enabled.
   * @param bool $available
   *   Whether the server is available.
   * @param string $backend_id
   *   The backend ID.
   *
   * @return object
   *   The mock server entity.
   */
  protected function createMockServer(string $id, string $label, bool $enabled, bool $available, string $backend_id = 'search_api_solr'): object {
    $backend = new class ($backend_id) {

      public function __construct(private string $backendId) {}

      /**
       * Gets the backend label.
       *
       * @return string
       *   The backend label.
       */
      public function label(): string {
        return $this->backendId === 'search_api_solr' ? 'Solr' : $this->backendId;
      }

    };

    return new class ($id, $label, $enabled, $available, $backend_id, $backend) {

      public function __construct(
        private string $id,
        private string $label,
        private bool $enabled,
        private bool $available,
        private string $backendId,
        private object $backend,
      ) {}

      /**
       * Gets the server ID.
       *
       * @return string
       *   The server ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Gets the server label.
       *
       * @return string
       *   The server label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Gets the server status.
       *
       * @return bool
       *   TRUE if enabled.
       */
      public function status(): bool {
        return $this->enabled;
      }

      /**
       * Checks if server is available.
       *
       * @return bool
       *   TRUE if available.
       */
      public function isAvailable(): bool {
        return $this->available;
      }

      /**
       * Gets the backend ID.
       *
       * @return string
       *   The backend ID.
       */
      public function getBackendId(): string {
        return $this->backendId;
      }

      /**
       * Gets the backend.
       *
       * @return object
       *   The backend object.
       */
      public function getBackend(): object {
        return $this->backend;
      }

    };
  }

  /**
   * Creates a mock Search API index entity.
   *
   * @param string $id
   *   The index ID.
   * @param string $label
   *   The index label.
   * @param bool $enabled
   *   Whether the index is enabled.
   * @param string|null $server_id
   *   The server ID (NULL if no server).
   * @param list<string> $datasources
   *   The datasource IDs.
   * @param bool $read_only
   *   Whether the index is read-only.
   *
   * @return object
   *   The mock index entity.
   */
  protected function createMockIndex(
    string $id,
    string $label,
    bool $enabled,
    ?string $server_id,
    array $datasources = ['entity:node'],
    bool $read_only = FALSE,
  ): object {
    $tracker = new class () {

      /**
       * Gets the indexed items count.
       *
       * @return int
       *   The count.
       */
      public function getIndexedItemsCount(): int {
        return 100;
      }

      /**
       * Gets the total items count.
       *
       * @return int
       *   The count.
       */
      public function getTotalItemsCount(): int {
        return 150;
      }

    };

    return new class ($id, $label, $enabled, $server_id, $datasources, $read_only, $tracker) {

      /**
       * Constructs the anonymous index class.
       *
       * @param string $id
       *   The index ID.
       * @param string $label
       *   The index label.
       * @param bool $enabled
       *   Whether the index is enabled.
       * @param string|null $serverId
       *   The server ID or NULL.
       * @param list<string> $datasources
       *   The datasource IDs.
       * @param bool $readOnly
       *   Whether the index is read-only.
       * @param object $tracker
       *   The tracker object.
       */
      public function __construct(
        private string $id,
        private string $label,
        private bool $enabled,
        private ?string $serverId,
        private array $datasources,
        private bool $readOnly,
        private object $tracker,
      ) {}

      /**
       * Gets the index ID.
       *
       * @return string
       *   The index ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Gets the index label.
       *
       * @return string
       *   The index label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Gets the index status.
       *
       * @return bool
       *   TRUE if enabled.
       */
      public function status(): bool {
        return $this->enabled;
      }

      /**
       * Gets the server ID.
       *
       * @return string|null
       *   The server ID or NULL.
       */
      public function getServerId(): ?string {
        return $this->serverId;
      }

      /**
       * Gets the datasources.
       *
       * @return array<string, string>
       *   The datasources keyed by datasource ID.
       */
      public function getDatasources(): array {
        return array_combine($this->datasources, $this->datasources);
      }

      /**
       * Checks if index is read-only.
       *
       * @return bool
       *   TRUE if read-only.
       */
      public function isReadOnly(): bool {
        return $this->readOnly;
      }

      /**
       * Gets the tracker instance.
       *
       * @return object
       *   The tracker.
       */
      public function getTrackerInstance(): object {
        return $this->tracker;
      }

    };
  }

  /**
   * Sets up the entity type manager with mock storage.
   *
   * @param array<string, object> $servers
   *   Array of mock server entities keyed by server ID.
   * @param array<string, object> $indexes
   *   Array of mock index entities keyed by index ID.
   */
  protected function setUpEntityStorage(array $servers, array $indexes): void {
    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function ($entity_type) use ($servers, $indexes) {
        $storage = $this->createMock(EntityStorageInterface::class);

        if ($entity_type === 'search_api_server') {
          $storage->method('loadMultiple')
            ->willReturn($servers);
          $storage->method('load')
            ->willReturnCallback(function ($id) use ($servers) {
              return $servers[$id] ?? NULL;
            });
        }
        elseif ($entity_type === 'search_api_index') {
          $storage->method('loadMultiple')
            ->willReturn($indexes);
          $storage->method('load')
            ->willReturnCallback(function ($id) use ($indexes) {
              return $indexes[$id] ?? NULL;
            });
        }

        return $storage;
      });
  }

  /**
   * Tests analyze with no servers or indexes.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoData(): void {
    $this->setUpEntityStorage([], []);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('servers', $result['_files']);
    $this->assertArrayHasKey('indexes', $result['_files']);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('totals', $result);

    // No errors or warnings expected.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Score should be perfect.
    $this->assertEquals(100, $result['score']['overall']);
  }

  /**
   * Tests analyze with healthy server and index.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithHealthyConfiguration(): void {
    $server = $this->createMockServer('solr_server', 'Solr Server', TRUE, TRUE, 'search_api_solr');
    $index = $this->createMockIndex('content_index', 'Content Index', TRUE, 'solr_server',
      ['entity:node'], FALSE);

    $this->setUpEntityStorage(['solr_server' => $server], ['content_index' => $index]);

    $result = $this->analyzer->analyze();

    // No errors or warnings for healthy config.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(100, $result['score']['overall']);

    // Check server results.
    $servers_results = $result['_files']['servers']['results'];
    $this->assertCount(1, $servers_results);
    $this->assertEquals('info', $servers_results[0]['severity']);
    $this->assertEquals('SERVER_OK', $servers_results[0]['code']);

    // Check index results.
    $indexes_results = $result['_files']['indexes']['results'];
    $this->assertCount(1, $indexes_results);
    $this->assertEquals('info', $indexes_results[0]['severity']);
    $this->assertEquals('INDEX_OK', $indexes_results[0]['code']);
  }

  /**
   * Tests analyze detects unavailable server.
   *
   * @covers ::analyze
   * @covers ::analyzeServers
   */
  public function testAnalyzeDetectsUnavailableServer(): void {
    $server = $this->createMockServer('solr_server', 'Solr Server', TRUE, FALSE, 'search_api_solr');
    $index = $this->createMockIndex('content_index', 'Content Index', TRUE, 'solr_server');

    $this->setUpEntityStorage(['solr_server' => $server], ['content_index' => $index]);

    $result = $this->analyzer->analyze();

    // Should have one error for unavailable server.
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Score should be penalized (100 - 25 = 75).
    $this->assertEquals(75, $result['score']['overall']);

    // Check server error.
    $servers_results = $result['_files']['servers']['results'];
    $this->assertEquals('error', $servers_results[0]['severity']);
    $this->assertEquals('SERVER_UNAVAILABLE', $servers_results[0]['code']);
  }

  /**
   * Tests that the availability probe is reused instead of run on every pass.
   *
   * @covers ::analyzeServers
   * @covers ::isServerAvailable
   */
  public function testAvailabilityProbeIsCachedBriefly(): void {
    $server = new class () {

      /**
       * Number of backend probes.
       */
      public int $probes = 0;

      /**
       * Gets the server ID.
       */
      public function id(): string {
        return 'solr_server';
      }

      /**
       * Gets the server label.
       */
      public function label(): string {
        return 'Solr Server';
      }

      /**
       * Gets the server status.
       */
      public function status(): bool {
        return TRUE;
      }

      /**
       * Probes the backend, counting the calls.
       */
      public function isAvailable(): bool {
        $this->probes++;
        return FALSE;
      }

      /**
       * Gets the backend ID.
       */
      public function getBackendId(): string {
        return 'search_api_solr';
      }

      /**
       * Gets the backend, which cannot be loaded here.
       */
      public function getBackend(): object {
        throw new \Exception('No backend.');
      }

    };
    $this->setUpEntityStorage(['solr_server' => $server], []);

    $first = $this->analyzer->analyze();
    $second = $this->analyzer->analyze();
    $this->assertSame(1, $server->probes);
    $this->assertSame('SERVER_UNAVAILABLE', $first['_files']['servers']['results'][0]['code']);
    $this->assertSame('SERVER_UNAVAILABLE', $second['_files']['servers']['results'][0]['code']);

    // Once the cached result expires, the backend is probed again.
    $this->requestTime += 301;
    $this->analyzer->analyze();
    $this->assertSame(2, $server->probes);
  }

  /**
   * Tests analyze detects disabled server.
   *
   * @covers ::analyze
   * @covers ::analyzeServers
   */
  public function testAnalyzeDetectsDisabledServer(): void {
    $server = $this->createMockServer('solr_server', 'Solr Server', FALSE, FALSE, 'search_api_solr');
    $index = $this->createMockIndex('content_index', 'Content Index', TRUE, 'solr_server');

    $this->setUpEntityStorage(['solr_server' => $server], ['content_index' => $index]);

    $result = $this->analyzer->analyze();

    // Should have one warning for disabled server.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);

    // Score should be penalized (100 - 10 = 90).
    $this->assertEquals(90, $result['score']['overall']);

    // Check server warning.
    $servers_results = $result['_files']['servers']['results'];
    $this->assertEquals('warning', $servers_results[0]['severity']);
    $this->assertEquals('SERVER_DISABLED', $servers_results[0]['code']);
  }

  /**
   * Tests analyze detects index without server.
   *
   * @covers ::analyze
   * @covers ::analyzeIndexes
   * @covers ::classifyIndexSeverity
   */
  public function testAnalyzeDetectsIndexWithoutServer(): void {
    $server = $this->createMockServer('solr_server', 'Solr Server', TRUE, TRUE);
    $index = $this->createMockIndex('orphan_index', 'Orphan Index', TRUE, NULL);

    $this->setUpEntityStorage(['solr_server' => $server], ['orphan_index' => $index]);

    $result = $this->analyzer->analyze();

    // Should have one error for index with no server.
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Check index error.
    $indexes_results = $result['_files']['indexes']['results'];
    $this->assertEquals('error', $indexes_results[0]['severity']);
    $this->assertEquals('INDEX_NO_SERVER', $indexes_results[0]['code']);
  }

  /**
   * Tests analyze detects disabled index.
   *
   * @covers ::analyze
   * @covers ::analyzeIndexes
   * @covers ::classifyIndexSeverity
   */
  public function testAnalyzeDetectsDisabledIndex(): void {
    $server = $this->createMockServer('solr_server', 'Solr Server', TRUE, TRUE);
    $index = $this->createMockIndex('disabled_index', 'Disabled Index', FALSE, 'solr_server');

    $this->setUpEntityStorage(['solr_server' => $server], ['disabled_index' => $index]);

    $result = $this->analyzer->analyze();

    // Should have one warning for disabled index.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);

    // Check index warning.
    $indexes_results = $result['_files']['indexes']['results'];
    $this->assertEquals('warning', $indexes_results[0]['severity']);
    $this->assertEquals('INDEX_DISABLED', $indexes_results[0]['code']);
  }

  /**
   * Tests that result messages keep labels as plain text.
   *
   * The messages are escaped when rendered and printed as JSON by Drush, so
   * they must not hold HTML entities.
   *
   * @covers ::analyzeServers
   * @covers ::classifyIndexSeverity
   */
  public function testResultMessagesArePlainText(): void {
    $label = 'Tom & "Jerry" <b>\'s';
    $server = $this->createMockServer('solr_server', $label, FALSE, FALSE);
    $index = $this->createMockIndex('disabled_index', $label, FALSE, 'solr_server');

    $this->setUpEntityStorage(['solr_server' => $server], ['disabled_index' => $index]);

    $result = $this->analyzer->analyze();

    $this->assertSame(
      'Server "Tom & "Jerry" <b>\'s" is disabled.',
      $result['_files']['servers']['results'][0]['message'],
    );
    $this->assertSame(
      'Index "Tom & "Jerry" <b>\'s" is disabled.',
      $result['_files']['indexes']['results'][0]['message'],
    );
  }

  /**
   * Tests analyze with multiple issues.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAnalyzeWithMultipleIssues(): void {
    $server1 = $this->createMockServer('solr_server', 'Solr Server', TRUE, FALSE);
    $server2 = $this->createMockServer('disabled_server', 'Disabled Server', FALSE, FALSE);
    $index1 = $this->createMockIndex('index_no_server', 'Index No Server', TRUE, NULL);
    $index2 = $this->createMockIndex('disabled_index', 'Disabled Index', FALSE, 'solr_server');

    $this->setUpEntityStorage(
      [
        'solr_server' => $server1,
        'disabled_server' => $server2,
      ],
      [
        'index_no_server' => $index1,
        'disabled_index' => $index2,
      ]
    );

    $result = $this->analyzer->analyze();

    // 1 error (unavailable) + 1 error (no server) = 2 errors.
    // 1 warning (disabled server) + 1 warning (disabled index) = 2 warnings.
    $this->assertEquals(2, $result['summary']['errors']);
    $this->assertEquals(2, $result['summary']['warnings']);

    // Score: 100 - (2*25 + 2*10) = 100 - 70 = 30.
    $this->assertEquals(30, $result['score']['overall']);

    // Verify score factors.
    $this->assertArrayHasKey('connectivity', $result['score']['factors']);
    $this->assertArrayHasKey('configuration', $result['score']['factors']);
  }

  /**
   * Tests calculateScores with no issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithNoIssues(): void {
    $result = $this->invokeProtectedMethod('calculateScores', [0, 0]);

    $this->assertEquals(100, $result['overall']);
    $this->assertEquals(100, $result['factors']['connectivity']['score']);
    $this->assertEquals(100, $result['factors']['configuration']['score']);
  }

  /**
   * Tests calculateScores with errors only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithErrorsOnly(): void {
    $result = $this->invokeProtectedMethod('calculateScores', [3, 0]);

    // 3 errors * 25 points = 75 deduction.
    $this->assertEquals(25, $result['overall']);
    $this->assertEquals(25, $result['factors']['connectivity']['score']);
    $this->assertEquals(100, $result['factors']['configuration']['score']);
  }

  /**
   * Tests calculateScores with warnings only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithWarningsOnly(): void {
    $result = $this->invokeProtectedMethod('calculateScores', [0, 5]);

    // 5 warnings * 10 points = 50 deduction.
    $this->assertEquals(50, $result['overall']);
    $this->assertEquals(100, $result['factors']['connectivity']['score']);
    $this->assertEquals(50, $result['factors']['configuration']['score']);
  }

  /**
   * Tests calculateScores caps at zero.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresCapsAtZero(): void {
    // 10 errors * 25 = 250 points would go below zero.
    $result = $this->invokeProtectedMethod('calculateScores', [10, 0]);

    $this->assertEquals(0, $result['overall']);
    $this->assertEquals(0, $result['factors']['connectivity']['score']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey('servers', $checks);
    $this->assertArrayHasKey('indexes', $checks);

    // Verify servers check structure.
    $this->assertArrayHasKey('label', $checks['servers']);
    $this->assertArrayHasKey('description', $checks['servers']);
    $this->assertArrayHasKey('file_key', $checks['servers']);
    $this->assertArrayHasKey('affects_score', $checks['servers']);
    $this->assertArrayHasKey('score_factor_key', $checks['servers']);

    // Verify indexes check structure.
    $this->assertArrayHasKey('label', $checks['indexes']);
    $this->assertArrayHasKey('description', $checks['indexes']);
    $this->assertArrayHasKey('file_key', $checks['indexes']);
    $this->assertArrayHasKey('affects_score', $checks['indexes']);
    $this->assertArrayHasKey('score_factor_key', $checks['indexes']);

    // Both should affect score.
    $this->assertTrue($checks['servers']['affects_score']);
    $this->assertTrue($checks['indexes']['affects_score']);
  }

  /**
   * Tests buildCheckContent for servers.
   *
   * @covers ::buildCheckContent
   * @covers ::getServersContent
   */
  public function testBuildCheckContentServers(): void {
    $this->componentBuilder->method('header')
      ->willReturnCallback(function ($label) {
        return ['label' => $label];
      });
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturnCallback(function ($headers, $rows) {
        return ['#type' => 'table', 'headers' => $headers, 'rows' => $rows];
      });

    $data = [
      '_files' => [
        'servers' => [
          'results' => [
            [
              'severity' => 'info',
              'details' => [
                'id' => 'solr',
                'label' => 'Solr Server',
                'enabled' => TRUE,
                'available' => TRUE,
                'backend_id' => 'search_api_solr',
                'backend_label' => 'Solr',
                'indexes_count' => 2,
              ],
            ],
          ],
        ],
      ],
      'totals' => [],
    ];

    $result = $this->analyzer->buildCheckContent('servers', $data);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildCheckContent for indexes.
   *
   * @covers ::buildCheckContent
   * @covers ::getIndexesContent
   */
  public function testBuildCheckContentIndexes(): void {
    $this->componentBuilder->method('header')
      ->willReturnCallback(function ($label) {
        return ['label' => $label];
      });
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturnCallback(function ($headers, $rows) {
        return ['#type' => 'table', 'headers' => $headers, 'rows' => $rows];
      });

    $data = [
      '_files' => [
        'indexes' => [
          'results' => [
            [
              'severity' => 'info',
              'details' => [
                'id' => 'content',
                'label' => 'Content Index',
                'enabled' => TRUE,
                'server_id' => 'solr',
                'server_name' => 'Solr Server',
                'datasources' => ['entity:node'],
                'indexed_items' => 100,
                'total_items' => 150,
                'read_only' => FALSE,
              ],
            ],
          ],
        ],
      ],
      'totals' => [],
    ];

    $result = $this->analyzer->buildCheckContent('indexes', $data);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('unknown', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests checkRequirements when search_api is not installed.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsModuleNotInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('search_api')
      ->willReturn(FALSE);

    $requirements = $this->analyzer->checkRequirements();

    $this->assertCount(1, $requirements);
    $this->assertStringContainsString('Search API module is not installed', $requirements[0]);
  }

  /**
   * Tests checkRequirements when search_api is installed.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsModuleInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('search_api')
      ->willReturn(TRUE);

    $requirements = $this->analyzer->checkRequirements();

    $this->assertEmpty($requirements);
  }

  /**
   * Tests analyze result structure completeness.
   *
   * @covers ::analyze
   */
  public function testAnalyzeResultStructure(): void {
    $server = $this->createMockServer('solr', 'Solr', TRUE, TRUE);
    $index = $this->createMockIndex('content', 'Content', TRUE, 'solr');

    $this->setUpEntityStorage(['solr' => $server], ['content' => $index]);

    $result = $this->analyzer->analyze();

    // Verify all required keys exist.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('totals', $result);

    // Verify _files structure.
    $files = $result['_files'];
    $this->assertArrayHasKey('servers', $files);
    $this->assertArrayHasKey('indexes', $files);

    // Each file section should have standard createResult structure.
    foreach (['servers', 'indexes'] as $key) {
      $this->assertArrayHasKey('metadata', $files[$key], "File '$key' missing 'metadata'");
      $this->assertArrayHasKey('summary', $files[$key], "File '$key' missing 'summary'");
      $this->assertArrayHasKey('results', $files[$key], "File '$key' missing 'results'");
    }

    // Verify score structure.
    $score = $result['score'];
    $this->assertArrayHasKey('overall', $score);
    $this->assertArrayHasKey('factors', $score);

    // Verify factors.
    $this->assertArrayHasKey('connectivity', $score['factors']);
    $this->assertArrayHasKey('configuration', $score['factors']);

    $this->assertIsArray($score['factors']);
    foreach ($score['factors'] as $key => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor $key missing 'score'");
      $this->assertArrayHasKey('label', $factor, "Factor $key missing 'label'");
    }
  }

  /**
   * Tests getIndexesForServer returns matching indexes.
   *
   * @covers ::getIndexesForServer
   */
  public function testGetIndexesForServer(): void {
    $index1 = $this->createMockIndex('index1', 'Index 1', TRUE, 'server1');
    $index2 = $this->createMockIndex('index2', 'Index 2', TRUE, 'server2');
    $index3 = $this->createMockIndex('index3', 'Index 3', FALSE, 'server1');

    $this->entityTypeManager->method('getStorage')
      ->with('search_api_index')
      ->willReturnCallback(function () use ($index1, $index2, $index3) {
        $storage = $this->createMock(EntityStorageInterface::class);
        $storage->method('loadMultiple')
          ->willReturn([
            'index1' => $index1,
            'index2' => $index2,
            'index3' => $index3,
          ]);
        return $storage;
      });

    $result = $this->invokeProtectedMethod('getIndexesForServer', ['server1']);

    $this->assertCount(2, $result);
    $this->assertEquals('index1', $result[0]['id']);
    $this->assertEquals('index3', $result[1]['id']);
  }

  /**
   * Tests determineServerStatus with various states.
   *
   * @covers ::determineServerStatus
   * @dataProvider serverStatusProvider
   */
  #[DataProvider('serverStatusProvider')]
  public function testDetermineServerStatus(bool $enabled, bool $available, ?string $expected_severity): void {
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    $result = $this->invokeProtectedMethod('determineServerStatus', [$enabled, $available]);

    $this->assertArrayHasKey('icon', $result);
    $this->assertArrayHasKey('text', $result);
    $this->assertArrayHasKey('severity', $result);
    $this->assertEquals($expected_severity, $result['severity']);
  }

  /**
   * Data provider for testDetermineServerStatus.
   *
   * @return array<string, array{bool, bool, string|null}>
   *   Test cases.
   */
  public static function serverStatusProvider(): array {
    return [
      'enabled and available' => [TRUE, TRUE, NULL],
      'enabled but unavailable' => [TRUE, FALSE, 'error'],
      'disabled' => [FALSE, FALSE, 'warning'],
    ];
  }

  /**
   * Tests determineIndexStatus with various states.
   *
   * @covers ::determineIndexStatus
   * @dataProvider indexStatusProvider
   */
  #[DataProvider('indexStatusProvider')]
  public function testDetermineIndexStatus(bool $enabled, bool $has_server, ?string $expected_severity): void {
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    $result = $this->invokeProtectedMethod('determineIndexStatus', [$enabled, $has_server]);

    $this->assertArrayHasKey('icon', $result);
    $this->assertArrayHasKey('text', $result);
    $this->assertArrayHasKey('severity', $result);
    $this->assertEquals($expected_severity, $result['severity']);
  }

  /**
   * Data provider for testDetermineIndexStatus.
   *
   * @return array<string, array{bool, bool, string|null}>
   *   Test cases.
   */
  public static function indexStatusProvider(): array {
    return [
      'enabled with server' => [TRUE, TRUE, NULL],
      'enabled without server' => [TRUE, FALSE, 'error'],
      'disabled' => [FALSE, FALSE, 'warning'],
    ];
  }

  /**
   * Tests buildIndexingMarkup with various states.
   *
   * @param array<string, int> $details
   *   Index details with indexed_items and total_items counts.
   * @param bool $is_enabled
   *   Whether the index is enabled.
   * @param string $expected
   *   The expected markup string.
   *
   * @covers ::buildIndexingMarkup
   * @dataProvider indexingMarkupProvider
   */
  #[DataProvider('indexingMarkupProvider')]
  public function testBuildIndexingMarkup(array $details, bool $is_enabled, string $expected): void {
    $result = $this->invokeProtectedMethod('buildIndexingMarkup', [$details, $is_enabled]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testBuildIndexingMarkup.
   *
   * @return array<string, array{array<string, int>, bool, string}>
   *   Test cases.
   */
  public static function indexingMarkupProvider(): array {
    return [
      'disabled index' => [['indexed_items' => 50, 'total_items' => 100], FALSE, '-'],
      'no items' => [['indexed_items' => 0, 'total_items' => 0], TRUE, '-'],
      '50 percent indexed' => [['indexed_items' => 50, 'total_items' => 100], TRUE, '50 / 100 (50%)'],
      'all indexed' => [['indexed_items' => 100, 'total_items' => 100], TRUE, '100 / 100 (100%)'],
    ];
  }

  /**
   * Tests resolveServerName returns server label when found.
   *
   * @covers ::resolveServerName
   */
  public function testResolveServerNameFound(): void {
    $server = $this->createMockServer('solr', 'Solr Server', TRUE, TRUE);

    $this->entityTypeManager->method('getStorage')
      ->with('search_api_server')
      ->willReturnCallback(function () use ($server) {
        $storage = $this->createMock(EntityStorageInterface::class);
        $storage->method('load')
          ->with('solr')
          ->willReturn($server);
        return $storage;
      });

    $result = $this->invokeProtectedMethod('resolveServerName', ['solr']);

    $this->assertEquals('Solr Server', $result);
  }

  /**
   * Tests resolveServerName returns NULL when not found.
   *
   * @covers ::resolveServerName
   */
  public function testResolveServerNameNotFound(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('search_api_server')
      ->willReturnCallback(function () {
        $storage = $this->createMock(EntityStorageInterface::class);
        $storage->method('load')
          ->willReturn(NULL);
        return $storage;
      });

    $result = $this->invokeProtectedMethod('resolveServerName', ['nonexistent']);

    $this->assertNull($result);
  }

  /**
   * Tests resolveServerName returns NULL for NULL input.
   *
   * @covers ::resolveServerName
   */
  public function testResolveServerNameNullInput(): void {
    $result = $this->invokeProtectedMethod('resolveServerName', [NULL]);

    $this->assertNull($result);
  }

  /**
   * Tests getTrackerCounts for enabled index.
   *
   * @covers ::getTrackerCounts
   */
  public function testGetTrackerCountsEnabled(): void {
    $tracker = new class () {

      /**
       * Gets the indexed items count.
       *
       * @return int
       *   The count.
       */
      public function getIndexedItemsCount(): int {
        return 75;
      }

      /**
       * Gets the total items count.
       *
       * @return int
       *   The count.
       */
      public function getTotalItemsCount(): int {
        return 100;
      }

    };

    $index = new class ($tracker) {

      /**
       * Constructs the mock index.
       *
       * @param object $tracker
       *   The tracker.
       */
      public function __construct(private object $tracker) {}

      /**
       * Gets the tracker instance.
       *
       * @return object
       *   The tracker.
       */
      public function getTrackerInstance(): object {
        return $this->tracker;
      }

    };

    $result = $this->invokeProtectedMethod('getTrackerCounts', [$index, TRUE]);

    $this->assertEquals(75, $result['indexed']);
    $this->assertEquals(100, $result['total']);
  }

  /**
   * Tests getTrackerCounts for disabled index.
   *
   * @covers ::getTrackerCounts
   */
  public function testGetTrackerCountsDisabled(): void {
    $result = $this->invokeProtectedMethod('getTrackerCounts', [new \stdClass(), FALSE]);

    $this->assertEquals(0, $result['indexed']);
    $this->assertEquals(0, $result['total']);
  }

  /**
   * Tests server backend label when backend throws exception.
   *
   * @covers ::analyzeServers
   */
  public function testServerBackendException(): void {
    $server = new class () {

      /**
       * Gets the server ID.
       *
       * @return string
       *   The server ID.
       */
      public function id(): string {
        return 'broken';
      }

      /**
       * Gets the server label.
       *
       * @return string
       *   The server label.
       */
      public function label(): string {
        return 'Broken Server';
      }

      /**
       * Gets the server status.
       *
       * @return bool
       *   TRUE if enabled.
       */
      public function status(): bool {
        return TRUE;
      }

      /**
       * Checks if server is available.
       *
       * @return bool
       *   TRUE if available.
       */
      public function isAvailable(): bool {
        return TRUE;
      }

      /**
       * Gets the backend ID.
       *
       * @return string
       *   The backend ID.
       */
      public function getBackendId(): string {
        return 'broken_backend';
      }

      /**
       * Gets the backend.
       *
       * @return object
       *   The backend.
       *
       * @throws \Exception
       *   When backend not found.
       */
      public function getBackend(): object {
        throw new \Exception('Backend not found');
        // phpcs:ignore -- Unreachable return to satisfy return type.
        return new \stdClass(); // @phpstan-ignore deadCode.unreachable
      }

    };

    $this->setUpEntityStorage(['broken' => $server], []);

    $result = $this->analyzer->analyze();

    // Should still work, using backend_id as fallback.
    $servers_results = $result['_files']['servers']['results'];
    $this->assertEquals('broken_backend', $servers_results[0]['details']['backend_label']);
  }

  /**
   * Tests the static create() factory method.
   *
   * @covers ::create
   */
  public function testCreateMethod(): void {
    $container = $this->createMock(ContainerInterface::class);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $componentBuilder = $this->createMock(AuditComponentBuilder::class);
    $cache = $this->createMock(CacheBackendInterface::class);
    $time = $this->createMock(TimeInterface::class);

    $container->method('get')
      ->willReturnCallback(function ($service) use ($entityTypeManager, $moduleHandler, $componentBuilder, $cache, $time) {
        return match ($service) {
          'entity_type.manager' => $entityTypeManager,
          'module_handler' => $moduleHandler,
          'audit.component_builder' => $componentBuilder,
          'cache.default' => $cache,
          'datetime.time' => $time,
          default => NULL,
        };
      });

    $plugin_definition = [
      'id' => 'search_api',
      'label' => 'Search API Audit',
      'description' => 'Audits Search API indexes and servers.',
      'menu_title' => 'Search API',
      'output_directory' => 'search_api',
      'weight' => 3,
    ];

    $instance = SearchApiAnalyzer::create($container, [], 'search_api', $plugin_definition);

    $this->assertInstanceOf(SearchApiAnalyzer::class, $instance);
  }

  /**
   * Tests the private buildServerRow method.
   *
   * @covers ::buildServerRow
   */
  public function testBuildServerRow(): void {
    $this->componentBuilder->method('icon')
      ->willReturnCallback(function ($type) {
        return $type === 'check' ? '<span class="audit-icon">✓</span>' : '<span class="audit-icon">✗</span>';
      });
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return ['cells' => $cells, 'severity' => $severity];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content, $options = []) {
        return ['content' => $content, 'options' => $options];
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(function ($label, $id) {
        return '<strong>' . $label . '</strong><br><code>' . $id . '</code>';
      });
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<span class="audit-badge audit-badge--' . $type . '">' . $text . '</span>';
      });

    // Test enabled and available server.
    $item = [
      'severity' => 'info',
      'code' => 'SERVER_OK',
      'details' => [
        'id' => 'solr_server',
        'label' => 'Solr Server',
        'enabled' => TRUE,
        'available' => TRUE,
        'backend_id' => 'search_api_solr',
        'backend_label' => 'Solr',
        'indexes_count' => 3,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildServerRow', [$item]);

    $this->assertArrayHasKey('cells', $result);
    $this->assertNull($result['severity']);

    // Test disabled server.
    $itemDisabled = [
      'severity' => 'warning',
      'code' => 'SERVER_DISABLED',
      'details' => [
        'id' => 'disabled_server',
        'label' => 'Disabled Server',
        'enabled' => FALSE,
        'available' => FALSE,
        'backend_id' => 'database',
        'backend_label' => 'Database',
        'indexes_count' => 0,
      ],
    ];

    $resultDisabled = $this->invokeProtectedMethod('buildServerRow', [$itemDisabled]);
    $this->assertEquals('warning', $resultDisabled['severity']);

    // Test unavailable server.
    $itemUnavailable = [
      'severity' => 'error',
      'code' => 'SERVER_UNAVAILABLE',
      'details' => [
        'id' => 'unavailable_server',
        'label' => 'Unavailable Server',
        'enabled' => TRUE,
        'available' => FALSE,
        'backend_id' => 'search_api_solr',
        'backend_label' => 'Solr',
        'indexes_count' => 2,
      ],
    ];

    $resultUnavailable = $this->invokeProtectedMethod('buildServerRow', [$itemUnavailable]);
    $this->assertEquals('error', $resultUnavailable['severity']);
  }

  /**
   * Tests the private buildIndexRow method.
   *
   * @covers ::buildIndexRow
   */
  public function testBuildIndexRow(): void {
    $this->componentBuilder->method('icon')
      ->willReturnCallback(function ($type) {
        return $type === 'check' ? '<span class="audit-icon">✓</span>' : '<span class="audit-icon">✗</span>';
      });
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells, $severity) {
        return ['cells' => $cells, 'severity' => $severity];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content, $options = []) {
        return ['content' => $content, 'options' => $options];
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(function ($label, $id) {
        return '<strong>' . $label . '</strong><br><code>' . $id . '</code>';
      });
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<span class="audit-badge audit-badge--' . $type . '">' . $text . '</span>';
      });

    // Test enabled index with server.
    $item = [
      'severity' => 'info',
      'code' => 'INDEX_OK',
      'details' => [
        'id' => 'content_index',
        'label' => 'Content Index',
        'enabled' => TRUE,
        'server_id' => 'solr',
        'server_name' => 'Solr Server',
        'datasources' => ['entity:node'],
        'indexed_items' => 100,
        'total_items' => 150,
        'read_only' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildIndexRow', [$item]);

    $this->assertArrayHasKey('cells', $result);
    $this->assertNull($result['severity']);

    // Test disabled index.
    $itemDisabled = [
      'severity' => 'warning',
      'code' => 'INDEX_DISABLED',
      'details' => [
        'id' => 'disabled_index',
        'label' => 'Disabled Index',
        'enabled' => FALSE,
        'server_id' => 'solr',
        'server_name' => 'Solr Server',
        'datasources' => ['entity:node'],
        'indexed_items' => 0,
        'total_items' => 0,
        'read_only' => FALSE,
      ],
    ];

    $resultDisabled = $this->invokeProtectedMethod('buildIndexRow', [$itemDisabled]);
    $this->assertEquals('warning', $resultDisabled['severity']);

    // Test index without server.
    $itemNoServer = [
      'severity' => 'error',
      'code' => 'INDEX_NO_SERVER',
      'details' => [
        'id' => 'orphan_index',
        'label' => 'Orphan Index',
        'enabled' => TRUE,
        'server_id' => NULL,
        'server_name' => NULL,
        'datasources' => ['entity:node'],
        'indexed_items' => 50,
        'total_items' => 50,
        'read_only' => FALSE,
      ],
    ];

    $resultNoServer = $this->invokeProtectedMethod('buildIndexRow', [$itemNoServer]);
    $this->assertEquals('error', $resultNoServer['severity']);
  }

  /**
   * Tests exception handling in analyzeServers.
   *
   * @covers ::analyzeServers
   */
  public function testAnalyzeServersException(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('search_api_server')
      ->willThrowException(new \Exception('Storage error'));

    $result = $this->analyzer->analyze();

    // Verify error result is returned.
    $servers_results = $result['_files']['servers']['results'];
    $this->assertCount(1, $servers_results);
    $this->assertEquals('error', $servers_results[0]['severity']);
    $this->assertEquals('SERVER_LOAD_ERROR', $servers_results[0]['code']);
    $this->assertStringContainsString('Storage error', $servers_results[0]['message']);

    // Verify error count.
    $this->assertEquals(1, $result['_files']['servers']['summary']['errors']);
  }

  /**
   * Tests exception handling in analyzeIndexes.
   *
   * @covers ::analyzeIndexes
   */
  public function testAnalyzeIndexesException(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('search_api_index')
      ->willThrowException(new \Exception('Index storage error'));

    $result = $this->analyzer->analyze();

    // Verify error result is returned.
    $indexes_results = $result['_files']['indexes']['results'];
    $this->assertCount(1, $indexes_results);
    $this->assertEquals('error', $indexes_results[0]['severity']);
    $this->assertEquals('INDEX_LOAD_ERROR', $indexes_results[0]['code']);
    $this->assertStringContainsString('Index storage error', $indexes_results[0]['message']);

    // Verify error count.
    $this->assertEquals(1, $result['_files']['indexes']['summary']['errors']);
  }

  /**
   * Tests exception handling in getIndexesForServer.
   *
   * @covers ::getIndexesForServer
   */
  public function testGetIndexesForServerException(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('search_api_index')
      ->willThrowException(new \Exception('Failed to load indexes'));

    $result = $this->invokeProtectedMethod('getIndexesForServer', ['server1']);

    // Verify empty array is returned gracefully.
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

}
