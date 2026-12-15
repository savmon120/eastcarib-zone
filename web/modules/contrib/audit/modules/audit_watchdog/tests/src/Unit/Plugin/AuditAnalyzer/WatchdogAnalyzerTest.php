<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_watchdog\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_watchdog\Plugin\AuditAnalyzer\WatchdogAnalyzer;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for the bucketed WatchdogAnalyzer plugin.
 *
 * @coversDefaultClass \Drupal\audit_watchdog\Plugin\AuditAnalyzer\WatchdogAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class WatchdogAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * Fixed "now" used by every test (2026-04-25 12:00:00 UTC).
   */
  protected const FIXED_NOW = 1777291200;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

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
   * The mocked time service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The mocked date formatter.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_watchdog\Plugin\AuditAnalyzer\WatchdogAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->database = $this->createMock(Connection::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);
    $this->time = $this->createMock(TimeInterface::class);
    $this->time->method('getCurrentTime')->willReturn(self::FIXED_NOW);
    $this->dateFormatter = $this->createMock(DateFormatterInterface::class);
    $this->dateFormatter->method('format')->willReturnCallback(
      fn (int $timestamp, string $type = 'medium', string $format = '', $timezone = NULL, $langcode = NULL): string
        => date('Y-m-d H:i:s', $timestamp)
    );

    // Make UI helpers return passthrough render arrays so assertions on
    // structure work without needing to verify exact markup.
    $this->componentBuilder->method('header')->willReturnCallback(
      fn (string $label, ?string $align = 'left') => ['header' => $label, 'align' => $align]
    );
    $this->componentBuilder->method('cell')->willReturnCallback(
      fn ($content, array $options = []) => ['cell' => $content, 'options' => $options]
    );
    $this->componentBuilder->method('row')->willReturnCallback(
      fn (array $cells, ?string $severity = NULL) => ['row' => $cells, 'severity' => $severity]
    );
    $this->componentBuilder->method('table')->willReturnCallback(
      fn (array $headers, array $rows, array $options = []) => [
        '#type' => 'table',
        '#headers' => $headers,
        '#rows' => $rows,
        '#options' => $options,
      ]
    );
    $this->componentBuilder->method('badge')->willReturnCallback(
      fn (string $label, ?string $status = NULL) => ['badge' => $label, 'status' => $status]
    );

    $plugin_definition = [
      'id' => 'watchdog',
      'label' => 'Watchdog Audit',
      'description' => 'Analyzes database logging.',
      'menu_title' => 'Watchdog',
      'output_directory' => 'watchdog',
      'weight' => 2,
    ];

    $this->analyzer = new WatchdogAnalyzer([], 'watchdog', $plugin_definition);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('time', $this->time);
    $this->setProtectedProperty('dateFormatter', $this->dateFormatter);
    $this->setIgnorePatterns('');

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(
      fn ($string) => $string->getUntranslatedString()
    );
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Configures the database mock so every select() throws.
   */
  protected function setupDatabaseException(): void {
    $this->database->method('select')->willThrowException(new \Exception('Table not found'));
  }

  /**
   * Sets the ignore_patterns value of the audit_watchdog settings.
   */
  protected function setIgnorePatterns(string $value): void {
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_watchdog.settings' => ['ignore_patterns' => $value],
      'dblog.settings' => ['row_limit' => 0],
    ]));
  }

  /**
   * Tests that ignore patterns are parsed one per line, skipping blanks.
   *
   * @covers ::getIgnorePatterns
   */
  public function testGetIgnorePatterns(): void {
    $this->setIgnorePatterns("  Attempting to re-run cron  \r\n\n eval()'d code\n");
    $method = new \ReflectionMethod($this->analyzer, 'getIgnorePatterns');
    $this->assertSame(
      ['Attempting to re-run cron', "eval()'d code"],
      $method->invoke($this->analyzer),
    );
  }

  /**
   * Builds a chained Select mock that returns the given iterable from execute.
   *
   * @param iterable<int|string, array<string, mixed>|object> $rows
   *   Rows to yield from the statement.
   *
   * @return \Drupal\Core\Database\Query\Select
   *   The mocked select query.
   */
  protected function mockSelectReturning(iterable $rows): Select {
    $select = $this->createMock(Select::class);
    $select->method('fields')->willReturnSelf();
    $select->method('addField')->willReturnSelf();
    $select->method('addExpression')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('groupBy')->willReturnSelf();
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('countQuery')->willReturnSelf();

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('getIterator')->willReturn(new \ArrayIterator(array_map(
      fn ($r) => is_object($r) ? $r : (object) $r,
      iterator_to_array($rows instanceof \Traversable ? $rows : new \ArrayIterator($rows))
    )));
    $select->method('execute')->willReturn($statement);
    return $select;
  }

  /**
   * Tests checkRequirements when dblog is enabled.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsWithDblogEnabled(): void {
    $this->moduleHandler->method('moduleExists')->with('dblog')->willReturn(TRUE);
    $this->assertEmpty($this->analyzer->checkRequirements());
  }

  /**
   * Tests checkRequirements when dblog is disabled.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsWithDblogDisabled(): void {
    $this->moduleHandler->method('moduleExists')->with('dblog')->willReturn(FALSE);
    $result = $this->analyzer->checkRequirements();
    $this->assertCount(1, $result);
    $this->assertStringContainsString('dblog', $result[0]);
  }

  /**
   * Tests analyze() returns the expected top-level keys when DB is empty.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedStructure(): void {
    $this->setupDatabaseException();
    $this->moduleHandler->method('moduleExists')->willReturn(TRUE);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('bucket_stats', $result);
    $this->assertArrayHasKey('bucket_scores', $result);
    $this->assertArrayHasKey('boundaries', $result);
    $this->assertArrayHasKey('log_age', $result);
  }

  /**
   * Tests analyze() boundaries derive from the time service.
   *
   * @covers ::analyze
   */
  public function testAnalyzeBoundariesDeriveFromTimeService(): void {
    $this->setupDatabaseException();
    $result = $this->analyzer->analyze();
    $this->assertSame(self::FIXED_NOW, $result['boundaries']['now']);
    $this->assertSame(self::FIXED_NOW - 86400, $result['boundaries']['ts_24h']);
    $this->assertSame(self::FIXED_NOW - 86400 * 7, $result['boundaries']['ts_7d']);
  }

  /**
   * Tests analyze() builds three bucket factors with 60/30/10 weights.
   *
   * @covers ::analyze
   * @covers ::buildScoreFactors
   */
  public function testAnalyzeScoreFactorsForBuckets(): void {
    $this->setupDatabaseException();
    $result = $this->analyzer->analyze();

    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('bucket_24h', $factors);
    $this->assertArrayHasKey('bucket_7d', $factors);
    $this->assertArrayHasKey('bucket_older', $factors);

    $this->assertSame(60, $factors['bucket_24h']['weight']);
    $this->assertSame(30, $factors['bucket_7d']['weight']);
    $this->assertSame(10, $factors['bucket_older']['weight']);
  }

  /**
   * Tests that an empty bucket scores 100.
   *
   * @covers ::computeBucketScore
   */
  public function testEmptyBucketScoresOneHundred(): void {
    $stats = $this->invokeProtectedMethod('buildEmptyBucketStats');
    $score = $this->invokeProtectedMethod('computeBucketScore', [$stats, 0]);
    $this->assertSame(100, $score['total']);
    $this->assertSame(100, $score['sub_scores']['php_errors']);
    $this->assertSame(100, $score['sub_scores']['log_errors']);
    $this->assertSame(100, $score['sub_scores']['not_found']);
    $this->assertSame(100, $score['sub_scores']['security']);
    $this->assertSame(100, $score['sub_scores']['log_health']);
  }

  /**
   * Tests that a high-error bucket scores well below 100.
   *
   * @covers ::computeBucketScore
   */
  public function testHighErrorBucketScoresBelowThreshold(): void {
    $stats = $this->invokeProtectedMethod('buildEmptyBucketStats');
    $stats['php_errors']['errors'] = 200;
    $stats['log_errors']['errors'] = 200;
    $stats['critical'] = 250;
    $stats['total'] = 1000;
    $stats['not_found'] = 250;

    $score = $this->invokeProtectedMethod('computeBucketScore', [$stats, 200]);

    // All sub-scores should be at their floor.
    $this->assertLessThanOrEqual(50, $score['sub_scores']['php_errors']);
    $this->assertLessThanOrEqual(50, $score['sub_scores']['log_errors']);
    $this->assertSame(50, $score['sub_scores']['not_found']);
    $this->assertSame(50, $score['sub_scores']['security']);
    $this->assertSame(40, $score['sub_scores']['log_health']);
    $this->assertLessThan(60, $score['total']);
  }

  /**
   * Tests buildBucketStatsFromAggregated correctly folds rows.
   *
   * @covers ::buildBucketStatsFromAggregated
   */
  public function testBuildBucketStatsFromAggregated(): void {
    $rows = [
      // 5 PHP errors (severity 3) in 24h, 2 in 7d, 8 in older.
      ['type' => 'php', 'severity' => 3, 'c_24h' => 5, 'c_7d' => 2, 'c_older' => 8],
      // 1 PHP warning (severity 4) in 24h, 0 in 7d, 4 in older.
      ['type' => 'php', 'severity' => 4, 'c_24h' => 1, 'c_7d' => 0, 'c_older' => 4],
      // 100 page-not-found (severity 5) in 24h, 50 in 7d, 200 in older.
      ['type' => 'page not found', 'severity' => 5, 'c_24h' => 100, 'c_7d' => 50, 'c_older' => 200],
      // 3 system errors (severity 3) in 7d.
      ['type' => 'system', 'severity' => 3, 'c_24h' => 0, 'c_7d' => 3, 'c_older' => 0],
      // 12 security notices (severity 5) in older.
      ['type' => 'security', 'severity' => 5, 'c_24h' => 0, 'c_7d' => 0, 'c_older' => 12],
    ];

    $stats = $this->invokeProtectedMethod('buildBucketStatsFromAggregated', [$rows]);

    // 24h: 5 php-error + 1 php-warning + 100 not-found = 106 entries.
    $this->assertSame(106, $stats[WatchdogAnalyzer::BUCKET_24H]['total']);
    $this->assertSame(5, $stats[WatchdogAnalyzer::BUCKET_24H]['php_errors']['errors']);
    $this->assertSame(1, $stats[WatchdogAnalyzer::BUCKET_24H]['php_errors']['warnings']);
    $this->assertSame(100, $stats[WatchdogAnalyzer::BUCKET_24H]['not_found']);
    $this->assertSame(0, $stats[WatchdogAnalyzer::BUCKET_24H]['security']);
    // Critical = severity <= 3 = the 5 php errors.
    $this->assertSame(5, $stats[WatchdogAnalyzer::BUCKET_24H]['critical']);

    // 7d: 2 php-error + 50 not-found + 3 system errors = 55 entries.
    $this->assertSame(55, $stats[WatchdogAnalyzer::BUCKET_7D]['total']);
    $this->assertSame(3, $stats[WatchdogAnalyzer::BUCKET_7D]['log_errors']['errors']);

    // Older: 8 php-error + 4 php-warning + 200 not-found + 12 security = 224.
    $this->assertSame(224, $stats[WatchdogAnalyzer::BUCKET_OLDER]['total']);
    $this->assertSame(12, $stats[WatchdogAnalyzer::BUCKET_OLDER]['security']);
  }

  /**
   * Characterization pin: the complete folded stats for a mixed row set.
   *
   * @covers ::buildBucketStatsFromAggregated
   */
  public function testBuildBucketStatsFromAggregatedFullStructure(): void {
    $rows = [
      ['type' => 'php', 'severity' => 3, 'c_24h' => 5, 'c_7d' => 0, 'c_older' => 1],
      ['type' => 'php', 'severity' => 4, 'c_24h' => 2, 'c_7d' => 0, 'c_older' => 0],
      ['type' => 'php', 'severity' => 6, 'c_24h' => 7, 'c_7d' => 0, 'c_older' => 0],
      ['type' => 'cron', 'severity' => 3, 'c_24h' => 0, 'c_7d' => 4, 'c_older' => 0],
      ['type' => 'cron', 'severity' => 4, 'c_24h' => 3, 'c_7d' => 1, 'c_older' => 0],
      ['type' => 'page not found', 'severity' => 4, 'c_24h' => 9, 'c_7d' => 0, 'c_older' => 0],
      ['type' => 'page not found', 'severity' => 5, 'c_24h' => 0, 'c_7d' => 6, 'c_older' => 0],
      ['type' => 'security', 'severity' => 2, 'c_24h' => 0, 'c_7d' => 0, 'c_older' => 8],
      ['type' => 'weird', 'severity' => 42, 'c_24h' => 1, 'c_7d' => 0, 'c_older' => 0],
      ['type' => 'zero', 'severity' => 3, 'c_24h' => 0, 'c_7d' => 0, 'c_older' => 0],
      ['type' => 'missing columns', 'severity' => 3, 'c_24h' => 2],
    ];

    $stats = $this->invokeProtectedMethod('buildBucketStatsFromAggregated', [$rows]);

    $this->assertSame([
      'bucket_24h' => [
        'total' => 29,
        'php_errors' => ['errors' => 5, 'warnings' => 2],
        'log_errors' => ['errors' => 2, 'warnings' => 3],
        'not_found' => 9,
        'security' => 0,
        'critical' => 7,
        'by_severity' => ['Error' => 7, 'Warning' => 14, 'Info' => 7, 'Unknown' => 1],
        'by_type' => ['php' => 14, 'cron' => 3, 'page not found' => 9, 'weird' => 1, 'missing columns' => 2],
      ],
      'bucket_7d' => [
        'total' => 11,
        'php_errors' => ['errors' => 0, 'warnings' => 0],
        'log_errors' => ['errors' => 4, 'warnings' => 1],
        'not_found' => 6,
        'security' => 0,
        'critical' => 4,
        'by_severity' => ['Error' => 4, 'Warning' => 1, 'Notice' => 6],
        'by_type' => ['cron' => 5, 'page not found' => 6],
      ],
      'bucket_older' => [
        'total' => 9,
        'php_errors' => ['errors' => 1, 'warnings' => 0],
        'log_errors' => ['errors' => 0, 'warnings' => 0],
        'not_found' => 0,
        'security' => 8,
        'critical' => 9,
        'by_severity' => ['Error' => 1, 'Critical' => 8],
        'by_type' => ['php' => 1, 'security' => 8],
      ],
    ], $stats);
  }

  /**
   * Tests that the 'user' channel is no longer counted as security.
   *
   * @covers ::buildBucketStatsFromAggregated
   */
  public function testUserChannelIsNotCountedAsSecurity(): void {
    $rows = [
      ['type' => 'user', 'severity' => 5, 'c_24h' => 100, 'c_7d' => 0, 'c_older' => 0],
    ];
    $stats = $this->invokeProtectedMethod('buildBucketStatsFromAggregated', [$rows]);
    $this->assertSame(100, $stats[WatchdogAnalyzer::BUCKET_24H]['total']);
    $this->assertSame(0, $stats[WatchdogAnalyzer::BUCKET_24H]['security']);
  }

  /**
   * Tests cascading score arithmetic against documented example.
   *
   * Bucket scores 97 / 80 / 50 with weights 60/30/10 must produce
   * round((97·60 + 80·30 + 50·10) / 100) = 87.
   *
   * @covers ::buildScoreFactors
   */
  public function testCascadingScoreFactorsArePerBucketTotals(): void {
    $stats_all = $this->invokeProtectedMethod('buildEmptyBucketStatsAll');
    $bucket_scores = [
      WatchdogAnalyzer::BUCKET_24H => ['total' => 97, 'sub_scores' => []],
      WatchdogAnalyzer::BUCKET_7D => ['total' => 80, 'sub_scores' => []],
      WatchdogAnalyzer::BUCKET_OLDER => ['total' => 50, 'sub_scores' => []],
    ];
    $factors = $this->invokeProtectedMethod('buildScoreFactors', [$stats_all, $bucket_scores]);

    $this->assertSame(97, $factors['bucket_24h']['score']);
    $this->assertSame(80, $factors['bucket_7d']['score']);
    $this->assertSame(50, $factors['bucket_older']['score']);

    // The audit module computes the analyzer total elsewhere; here we only
    // check that the per-bucket factors carry the expected (score, weight)
    // pairs so the weighted average produces 87.
    $weighted = $factors['bucket_24h']['score'] * $factors['bucket_24h']['weight']
      + $factors['bucket_7d']['score'] * $factors['bucket_7d']['weight']
      + $factors['bucket_older']['score'] * $factors['bucket_older']['weight'];
    $this->assertSame(87, (int) round($weighted / 100));
  }

  /**
   * Tests getAuditChecks returns the bucket-based structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertSame(['bucket_24h', 'bucket_7d', 'bucket_older', 'overview'], array_keys($checks));
    $this->assertFalse($checks['overview']['affects_score']);
    foreach (['bucket_24h', 'bucket_7d', 'bucket_older'] as $bucket_id) {
      $this->assertTrue($checks[$bucket_id]['affects_score']);
      $this->assertSame($bucket_id, $checks[$bucket_id]['score_factor_key']);
      $this->assertSame($bucket_id, $checks[$bucket_id]['file_key']);
    }
  }

  /**
   * Tests buildCheckContent for unknown id returns empty.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUnknownReturnsEmpty(): void {
    $this->assertSame([], $this->analyzer->buildCheckContent('unknown', []));
  }

  /**
   * Tests _files structure contains overview + the three bucket keys.
   *
   * @covers ::buildFilesFromBuckets
   */
  public function testFilesStructureContainsBuckets(): void {
    $this->setupDatabaseException();
    $result = $this->analyzer->analyze();
    $this->assertArrayHasKey('overview', $result['_files']);
    $this->assertArrayHasKey('bucket_24h', $result['_files']);
    $this->assertArrayHasKey('bucket_7d', $result['_files']);
    $this->assertArrayHasKey('bucket_older', $result['_files']);
  }

  /**
   * Tests buildItemsPerBucket emits one item per finding with correct severity.
   *
   * Sub-section counters, bucket-level badges and listing-page totals all
   * derive from these items; misclassifying a severity here would silently
   * skew every counter at once.
   *
   * @covers ::buildItemsPerBucket
   */
  public function testBuildItemsPerBucket(): void {
    $details = [
      'php_errors' => [
        WatchdogAnalyzer::BUCKET_24H => [
          ['message' => 'Boom', 'count' => 5, 'severity' => 'Error'],
          ['message' => 'Warn', 'count' => 1, 'severity' => 'Warning'],
        ],
        WatchdogAnalyzer::BUCKET_7D => [],
        WatchdogAnalyzer::BUCKET_OLDER => [],
      ],
      'log_errors' => [
        WatchdogAnalyzer::BUCKET_24H => [
          'system' => [['message' => 'Cron failed', 'count' => 1, 'severity' => 'Error']],
        ],
        WatchdogAnalyzer::BUCKET_7D => [],
        WatchdogAnalyzer::BUCKET_OLDER => [],
      ],
      'not_found' => [
        WatchdogAnalyzer::BUCKET_24H => [
          ['url' => '/missing', 'count' => 50],
          ['url' => '/gone', 'count' => 3],
        ],
        WatchdogAnalyzer::BUCKET_7D => [],
        WatchdogAnalyzer::BUCKET_OLDER => [],
      ],
      'security' => [
        WatchdogAnalyzer::BUCKET_24H => [],
        WatchdogAnalyzer::BUCKET_7D => [],
        WatchdogAnalyzer::BUCKET_OLDER => [],
      ],
    ];

    $items = $this->invokeProtectedMethod('buildItemsPerBucket', [$details]);

    $bucket_items = $items[WatchdogAnalyzer::BUCKET_24H];
    $by_severity = ['error' => 0, 'warning' => 0, 'notice' => 0];
    foreach ($bucket_items as $item) {
      $by_severity[$item['severity']] = ($by_severity[$item['severity']] ?? 0) + 1;
    }

    // 1 PHP error + 1 log error = 2 errors.
    $this->assertSame(2, $by_severity['error']);
    // 1 PHP warning = 1 warning.
    $this->assertSame(1, $by_severity['warning']);
    // 2 distinct 404 URLs = 2 notices.
    $this->assertSame(2, $by_severity['notice']);
  }

  /**
   * Characterizes the exact items built per bucket (order, codes, messages).
   *
   * @covers ::buildItemsPerBucket
   */
  public function testBuildItemsPerBucketExactItems(): void {
    $php = ['message' => 'Boom', 'count' => 5, 'severity' => 'Error'];
    $warn = ['message' => 'Warn', 'count' => 1, 'severity' => 'Warning'];
    $log = ['message' => 'Cron failed', 'count' => 1, 'severity' => 'Error'];
    $nf = ['url' => '/missing', 'count' => 50];
    $sec = ['type' => 'user', 'message' => 'Login attempt'];
    $details = [
      'php_errors' => [WatchdogAnalyzer::BUCKET_7D => [$php, $warn]],
      'log_errors' => [WatchdogAnalyzer::BUCKET_7D => ['system' => [$log]]],
      'not_found' => [WatchdogAnalyzer::BUCKET_7D => [$nf]],
      'security' => [WatchdogAnalyzer::BUCKET_7D => [$sec, ['x' => 1]]],
    ];

    $items = $this->invokeProtectedMethod('buildItemsPerBucket', [$details]);

    $this->assertSame([], $items[WatchdogAnalyzer::BUCKET_24H]);
    $this->assertSame([], $items[WatchdogAnalyzer::BUCKET_OLDER]);
    $this->assertSame([
      ['error', 'WATCHDOG_PHP', '[php/Error] Boom', $php],
      ['warning', 'WATCHDOG_PHP', '[php/Warning] Warn', $warn],
      ['error', 'WATCHDOG_LOG', '[system/Error] Cron failed', $log + ['type' => 'system']],
      ['notice', 'WATCHDOG_404', '404: /missing', $nf],
      ['notice', 'WATCHDOG_SECURITY', '[user] Login attempt', $sec],
      ['notice', 'WATCHDOG_SECURITY', '[?] ', ['x' => 1]],
    ], array_map(
      fn(array $i): array => [$i['severity'], $i['code'], $i['message'], $i['details']],
      $items[WatchdogAnalyzer::BUCKET_7D],
    ));
  }

  /**
   * Tests _files counters mirror buildItemsPerBucket output.
   *
   * Ensures the listing-page summary stays aligned with the children:
   * runner counts items inside _files[$bucket]['results'] to compute the
   * listing totals.
   *
   * @covers ::buildFilesFromBuckets
   */
  public function testFilesAggregateItemsCounts(): void {
    $items_per_bucket = [
      WatchdogAnalyzer::BUCKET_24H => [
        ['severity' => 'error', 'code' => 'X', 'message' => 'a', 'details' => []],
        ['severity' => 'warning', 'code' => 'Y', 'message' => 'b', 'details' => []],
        ['severity' => 'notice', 'code' => 'Z', 'message' => 'c', 'details' => []],
      ],
      WatchdogAnalyzer::BUCKET_7D => [],
      WatchdogAnalyzer::BUCKET_OLDER => [],
    ];
    $files = $this->invokeProtectedMethod('buildFilesFromBuckets', [$items_per_bucket]);

    $this->assertSame(1, $files[WatchdogAnalyzer::BUCKET_24H]['summary']['errors']);
    $this->assertSame(1, $files[WatchdogAnalyzer::BUCKET_24H]['summary']['warnings']);
    $this->assertSame(1, $files[WatchdogAnalyzer::BUCKET_24H]['summary']['notices']);
    $this->assertCount(3, $files[WatchdogAnalyzer::BUCKET_24H]['results']);
    $this->assertSame(0, $files[WatchdogAnalyzer::BUCKET_7D]['summary']['errors']);
  }

  /**
   * Tests buildBucketContent reads from $data['details'] and fires no DB.
   *
   * After the UNION-ALL refactor, all detail queries run inside analyze();
   * buildCheckContent must be a pure renderer.
   *
   * @covers ::buildBucketContent
   */
  public function testBuildBucketContentDoesNotQueryDatabase(): void {
    $this->database->expects($this->never())->method('select');
    $this->database->expects($this->never())->method('query');

    $stats_all = $this->invokeProtectedMethod('buildEmptyBucketStatsAll');
    $data = [
      'bucket_stats' => $stats_all,
      'bucket_scores' => [
        WatchdogAnalyzer::BUCKET_24H => ['total' => 100, 'sub_scores' => []],
      ],
      'boundaries' => [
        'now' => self::FIXED_NOW,
        'ts_24h' => self::FIXED_NOW - 86400,
        'ts_7d' => self::FIXED_NOW - 86400 * 7,
      ],
      'details' => [
        'php_errors' => [WatchdogAnalyzer::BUCKET_24H => []],
        'log_errors' => [WatchdogAnalyzer::BUCKET_24H => []],
        'not_found' => [WatchdogAnalyzer::BUCKET_24H => []],
        'security' => [WatchdogAnalyzer::BUCKET_24H => []],
      ],
    ];
    $build = $this->analyzer->buildCheckContent(WatchdogAnalyzer::BUCKET_24H, $data);

    $this->assertArrayHasKey('header', $build);
    $this->assertArrayHasKey('php_errors', $build);
    $this->assertArrayHasKey('log_errors', $build);
    $this->assertArrayHasKey('not_found', $build);
    $this->assertArrayHasKey('security', $build);
    $this->assertArrayHasKey('severity', $build);
  }

  /**
   * Tests buildOverviewContent runs zero detail queries.
   *
   * @covers ::buildOverviewContent
   */
  public function testBuildOverviewContentRunsNoDetailQueries(): void {
    $this->database->expects($this->never())->method('select');

    $stats_all = $this->invokeProtectedMethod('buildEmptyBucketStatsAll');
    $data = [
      'bucket_stats' => $stats_all,
      'bucket_scores' => [],
      'log_age' => ['oldest' => NULL, 'newest' => NULL],
    ];
    $build = $this->analyzer->buildCheckContent('overview', $data);
    $this->assertArrayHasKey('summary', $build);
  }

  /**
   * Tests truncateMessage strips HTML and respects max length.
   *
   * @covers ::truncateMessage
   */
  public function testTruncateMessage(): void {
    $short = $this->invokeProtectedMethod('truncateMessage', ['hello', 50]);
    $this->assertSame('hello', $short);

    $stripped = $this->invokeProtectedMethod('truncateMessage', ['<b>bold</b>', 50]);
    $this->assertSame('bold', $stripped);

    $truncated = $this->invokeProtectedMethod('truncateMessage', [str_repeat('a', 100), 10]);
    $this->assertSame('aaaaaaa...', $truncated);
    $this->assertSame(10, strlen($truncated));
  }

  /**
   * Tests truncateMessage cuts UTF-8 strings on character boundaries.
   *
   * @covers ::truncateMessage
   */
  public function testTruncateMessageMultibyte(): void {
    // 10 'á' (2 bytes each in UTF-8) — char length 10, byte length 20.
    $message = str_repeat('á', 10);
    $truncated = $this->invokeProtectedMethod('truncateMessage', [$message, 6]);

    // Result must be 6 visible characters max and remain valid UTF-8.
    $this->assertSame(6, mb_strlen($truncated));
    $this->assertSame('ááá...', $truncated);
    $this->assertSame($message, mb_convert_encoding($message, 'UTF-8', 'UTF-8'));
  }

  /**
   * Tests formatWatchdogMessage substitutes scalar variables.
   *
   * @covers ::formatWatchdogMessage
   */
  public function testFormatWatchdogMessageWithVariables(): void {
    $variables = serialize(['@name' => 'admin', '@count' => 42]);
    $result = $this->invokeProtectedMethod('formatWatchdogMessage', [
      'User @name has @count items',
      $variables,
    ]);
    $this->assertSame('User admin has 42 items', $result);
  }

  /**
   * Tests formatWatchdogMessage returns message unchanged on invalid input.
   *
   * @covers ::formatWatchdogMessage
   */
  public function testFormatWatchdogMessageReturnsRawWhenInvalid(): void {
    $invoke = fn (?string $vars): mixed => $this->invokeProtectedMethod(
      'formatWatchdogMessage',
      ['hello', $vars]
    );
    $this->assertSame('hello', $invoke(NULL));
    $this->assertSame('hello', $invoke(''));
    $this->assertSame('hello', $invoke('not-serialized'));
  }

  /**
   * Tests that arbitrary object placeholders are dropped on unserialize.
   *
   * Stores a serialized \ArrayObject (not in the allow-list) and asserts that
   * the placeholder is not substituted (becomes __PHP_Incomplete_Class and is
   * silently skipped).
   *
   * @covers ::formatWatchdogMessage
   */
  public function testFormatWatchdogMessageDropsDisallowedObjects(): void {
    $serialized = serialize(['@obj' => new \ArrayObject(['a' => 1])]);
    $result = $this->invokeProtectedMethod('formatWatchdogMessage', [
      'value: @obj end',
      $serialized,
    ]);
    // The placeholder remains literal because the object is dropped.
    $this->assertSame('value: @obj end', $result);
  }

  /**
   * Tests label/description/output directory return plugin definition values.
   *
   * @covers ::label
   * @covers ::description
   * @covers ::getOutputDirectory
   */
  public function testPluginDefinitionAccessors(): void {
    $this->assertSame('Watchdog Audit', $this->analyzer->label());
    $this->assertSame('Analyzes database logging.', $this->analyzer->description());
    $this->assertSame('watchdog', $this->analyzer->getOutputDirectory());
  }

  /**
   * Tests that the bucket score description is plain text.
   *
   * A translation may hold HTML entities; the description is printed with
   * autoescaping, so it must not keep them encoded.
   *
   * @covers ::buildBucketScoreDescription
   */
  public function testBucketScoreDescriptionIsPlainText(): void {
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(
      fn ($string) => str_replace('·', '&middot;', $string->getUntranslatedString())
    );
    $this->analyzer->setStringTranslation($translation);

    $this->assertSame(
      '1,234 entries · score 80/100',
      $this->invokeProtectedMethod('buildBucketScoreDescription', [['total' => 1234], 80])
    );
  }

}
