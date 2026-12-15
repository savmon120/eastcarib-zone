<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_database\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;

/**
 * Unit tests for DatabaseAnalyzer plugin.
 *
 * Tests database analysis including table sizes, primary keys, cache bins,
 * logging configuration, fragmentation detection, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class DatabaseAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked logger.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_database\Plugin\AuditAnalyzer\DatabaseAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->database = $this->createMock(Connection::class);
    $this->database->method('databaseType')->willReturn('mysql');
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    // Make buildIssueListFromResults invoke the callback for code coverage.
    $this->componentBuilder->method("buildIssueListFromResults")
      ->willReturnCallback(function (array $results, string $successMessage, callable $callback) {
        if (empty($results)) {
          return ["message" => $successMessage];
        }
        $issues = [];
        foreach ($results as $item) {
          $issues[] = $callback($item, $this->componentBuilder);
        }
        return ["issues" => $issues];
      });
    $this->componentBuilder->method("normalizeSeverity")
      ->willReturnCallback(fn(string $s): string => $s);
    // Expose the explanation parts so tests can assert on them.
    $this->componentBuilder->method("explanation")
      ->willReturnCallback(fn(array $parts): array => ["#theme" => "audit_explanation", "#parts" => $parts]);
    $this->componentBuilder->method("adminMarkup")
      ->willReturnCallback(fn(string $html): string => "filtered:" . $html);

    $plugin_definition = [
      "id" => "database",
      "label" => "Database Audit",
      "description" => "Analyzes database size, table sizes, primary keys, and cache bin configuration.",
      "menu_title" => "Database",
      "output_directory" => "database",
      "weight" => 3,
    ];

    $this->analyzer = new DatabaseAnalyzer(
      [],
      "database",
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty("database", $this->database);
    $this->setProtectedProperty("configFactory", $this->configFactory);
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);
    $this->setProtectedProperty("logger", $this->logger);
    $this->setProtectedProperty("ui", $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    $translation_stub = $this->getStringTranslationStub();
    assert($translation_stub instanceof TranslationInterface);
    $this->analyzer->setStringTranslation($translation_stub);
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpDatabaseConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method("get")
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method("get")
      ->with("audit_database.settings")
      ->willReturn($config);
  }

  /**
   * Tests analyze with empty database (no tables).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoTables(): void {
    $this->setUpDatabaseConfig();
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    // Mock empty table query result.
    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);
    $this->database->method("query")
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("score", $result);
    $this->assertArrayHasKey("config", $result);
    $this->assertIsArray($result["_files"]);
    $this->assertArrayHasKey("database_size", $result["_files"]);
    $this->assertArrayHasKey("table_sizes", $result["_files"]);
    $this->assertArrayHasKey("primary_keys", $result["_files"]);
  }

  /**
   * Tests analyze with healthy database.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithHealthyDatabase(): void {
    $this->setUpDatabaseConfig([
      "table_size_threshold" => 100,
      "database_size_threshold" => 1000,
    ]);
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ["syslog"], TRUE);
      });

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Mock table data with healthy tables.
    $mockRow = (object) [
      "name" => "node_field_data",
      "engine" => "InnoDB",
      "size" => 10485760,
      "data_length" => 5242880,
      "row_count" => 1000,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("table_inventory", $result["_files"]);
    $this->assertArrayHasKey("score", $result);

    // Verify score factors.
    $this->assertArrayHasKey("factors", $result["score"]);
    $factors = $result["score"]["factors"];
    $this->assertArrayHasKey("database_size", $factors);
    $this->assertArrayHasKey("table_sizes", $factors);
    $this->assertArrayHasKey("primary_keys", $factors);
    $this->assertArrayHasKey("cache_backend", $factors);
  }

  /**
   * Tests analyze detects oversized tables.
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsOversizedTables(): void {
    $this->setUpDatabaseConfig([
      "table_size_threshold" => 50,
      "database_size_threshold" => 1000,
    ]);
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Mock oversized table (100 MB, exceeds 50 MB threshold).
    $mockRow = (object) [
      "name" => "cache_render",
      "engine" => "InnoDB",
      "size" => 104857600,
      "data_length" => 52428800,
      "row_count" => 50000,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    // Should detect oversized table.
    $tableSizes = $result["_files"]["table_sizes"];
    $this->assertGreaterThan(0, $tableSizes["summary"]["errors"]);
  }

  /**
   * Tests analyze detects missing primary keys.
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsMissingPrimaryKeys(): void {
    $this->setUpDatabaseConfig();
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Mock table without primary key.
    $mockRow = (object) [
      "name" => "orphan_table",
      "engine" => "InnoDB",
      "size" => 1048576,
      "data_length" => 524288,
      "row_count" => 100,
      "data_free" => 0,
      "has_primary_key" => 0,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    // Should detect missing primary key.
    $primaryKeys = $result["_files"]["primary_keys"];
    $this->assertGreaterThan(0, $primaryKeys["summary"]["errors"]);
  }

  /**
   * Tests analyze detects deleted field tables.
   *
   * @covers ::analyze
   */
  public function testAnalyzeDetectsDeletedFieldTables(): void {
    $this->setUpDatabaseConfig();
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Mock deleted field table.
    $mockRow = (object) [
      "name" => "field_deleted_data_body",
      "engine" => "InnoDB",
      "size" => 2097152,
      "data_length" => 1048576,
      "row_count" => 500,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    // Should detect deleted field table.
    $deletedTables = $result["_files"]["deleted_tables"];
    $this->assertGreaterThan(0, $deletedTables["summary"]["warnings"]);
  }

  /**
   * Tests analyze with Redis enabled.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithRedisEnabled(): void {
    $this->setUpDatabaseConfig();
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return $module === "redis";
      });

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Mock cache tables still in database.
    $mockRow = (object) [
      "name" => "cache_render",
      "engine" => "InnoDB",
      "size" => 52428800,
      "data_length" => 26214400,
      "row_count" => 10000,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    $config = $result["config"];
    $this->assertTrue($config["has_redis"]);
    $this->assertFalse($config["has_memcache"]);

    // Cache backend should be 100 since external cache is available.
    $this->assertEquals(100, $result["score"]["factors"]["cache_backend"]["score"]);
  }

  /**
   * Tests analyze ignores cache warnings when configured.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIgnoresCacheWarningsWhenConfigured(): void {
    $this->setUpDatabaseConfig([
      "ignore_cache_backend_warnings" => TRUE,
    ]);
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    $mockRow = (object) [
      "name" => "cache_render",
      "engine" => "InnoDB",
      "size" => 52428800,
      "data_length" => 26214400,
      "row_count" => 10000,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    $config = $result["config"];
    $this->assertTrue($config["ignore_cache_backend_warnings"]);
    $this->assertEquals(100, $result["score"]["factors"]["cache_backend"]["score"]);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      "database_size",
      "table_sizes",
      "primary_keys",
      "cache_backend",
      "cache_config",
      "logging",
      "fragmentation",
      "deleted_tables",
      "table_inventory",
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey("label", $checks[$key]);
      $this->assertArrayHasKey("description", $checks[$key]);
      $this->assertArrayHasKey("file_key", $checks[$key]);
    }

    // Scoring checks should affect score.
    $this->assertTrue($checks["database_size"]["affects_score"]);
    $this->assertTrue($checks["table_sizes"]["affects_score"]);
    $this->assertTrue($checks["primary_keys"]["affects_score"]);

    // Informational section does not affect score.
    $this->assertFalse($checks["table_inventory"]["affects_score"]);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals(10, $checks["database_size"]["weight"]);
    $this->assertEquals(10, $checks["table_sizes"]["weight"]);
    $this->assertEquals(16, $checks["primary_keys"]["weight"]);
    $this->assertEquals(16, $checks["cache_backend"]["weight"]);
    $this->assertEquals(12, $checks["cache_config"]["weight"]);
    $this->assertEquals(10, $checks["logging"]["weight"]);
    $this->assertEquals(13, $checks["fragmentation"]["weight"]);
    $this->assertEquals(13, $checks["deleted_tables"]["weight"]);
    $this->assertEquals(0, $checks["table_inventory"]["weight"]);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent("nonexistent", []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for database_size check.
   *
   * @covers ::buildCheckContent
   * @covers ::buildDatabaseSizeContent
   */
  public function testBuildCheckContentDatabaseSize(): void {
    $data = [
      "_files" => [
        "database_size" => [
          "results" => [],
          "metrics" => [
            "total_size_mb" => 500,
            "threshold_mb" => 1000,
            "percentage" => 50.0,
          ],
        ],
      ],
      "config" => [
        "database_size_threshold" => 1000,
      ],
    ];

    $result = $this->analyzer->buildCheckContent("database_size", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent for table_sizes check.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTableSizesContent
   */
  public function testBuildCheckContentTableSizes(): void {
    $data = [
      "_files" => [
        "table_sizes" => [
          "results" => [],
          "threshold_mb" => 100,
        ],
      ],
      "config" => [],
    ];

    $result = $this->analyzer->buildCheckContent("table_sizes", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent for primary_keys check.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPrimaryKeysContent
   */
  public function testBuildCheckContentPrimaryKeys(): void {
    $data = [
      "_files" => [
        "primary_keys" => [
          "results" => [],
        ],
      ],
      "config" => [],
    ];

    $result = $this->analyzer->buildCheckContent("primary_keys", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey("table_size_threshold", $form);
    $this->assertEquals("number", $form["table_size_threshold"]["#type"]);
    $this->assertEquals(100, $form["table_size_threshold"]["#default_value"]);

    $this->assertArrayHasKey("database_size_threshold", $form);
    $this->assertEquals("number", $form["database_size_threshold"]["#type"]);
    $this->assertEquals(1000, $form["database_size_threshold"]["#default_value"]);

    $this->assertArrayHasKey("ignore_cache_backend_warnings", $form);
    $this->assertEquals("checkbox", $form["ignore_cache_backend_warnings"]["#type"]);

    $this->assertArrayHasKey("ignore_dblog_warnings", $form);
    $this->assertEquals("checkbox", $form["ignore_dblog_warnings"]["#type"]);
  }

  /**
   * Tests processConfigurationValue for boolean fields.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueBooleans(): void {
    $this->assertTrue($this->analyzer->processConfigurationValue("ignore_cache_backend_warnings", 1));
    $this->assertTrue($this->analyzer->processConfigurationValue("ignore_dblog_warnings", "1"));
    $this->assertFalse($this->analyzer->processConfigurationValue("ignore_cache_backend_warnings", 0));
    $this->assertFalse($this->analyzer->processConfigurationValue("ignore_dblog_warnings", ""));
  }

  /**
   * Tests processConfigurationValue passes through other values.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePassthrough(): void {
    $this->assertEquals(100, $this->analyzer->processConfigurationValue("table_size_threshold", 100));
    $this->assertEquals("test", $this->analyzer->processConfigurationValue("other_key", "test"));
  }

  /**
   * Tests calculateDatabaseSizeScore with various percentages.
   *
   * @covers ::calculateDatabaseSizeScore
   * @dataProvider databaseSizeScoreProvider
   */
  #[DataProvider('databaseSizeScoreProvider')]
  public function testCalculateDatabaseSizeScore(float $totalMb, int $threshold, int $expected): void {
    $result = $this->invokeProtectedMethod("calculateDatabaseSizeScore", [$totalMb, $threshold]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateDatabaseSizeScore.
   *
   * @return array<string, array{float, int, int}>
   *   Test cases.
   */
  public static function databaseSizeScoreProvider(): array {
    return [
      "under 25%" => [100, 1000, 100],
      "25-50%" => [300, 1000, 75],
      "50-80%" => [600, 1000, 50],
      "80-90%" => [850, 1000, 25],
      "over 90%" => [950, 1000, 0],
      "exactly 100%" => [1000, 1000, 0],
      "zero threshold" => [100, 0, 100],
    ];
  }

  /**
   * Tests calculateTableSizesScore with various scenarios.
   *
   * @covers ::calculateTableSizesScore
   * @dataProvider tableSizesScoreProvider
   */
  #[DataProvider('tableSizesScoreProvider')]
  public function testCalculateTableSizesScore(int $tablesOver90, int $tablesOver50, int $expected): void {
    $result = $this->invokeProtectedMethod("calculateTableSizesScore", [$tablesOver90, $tablesOver50]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateTableSizesScore.
   *
   * @return array<string, array{int, int, int}>
   *   Test cases.
   */
  public static function tableSizesScoreProvider(): array {
    return [
      "no issues" => [0, 0, 100],
      "one over 50" => [0, 1, 85],
      "two over 50" => [0, 2, 70],
      "one over 90" => [1, 0, 75],
      "multiple issues" => [2, 3, 20],
    ];
  }

  /**
   * Tests calculatePrimaryKeysScore with various counts.
   *
   * @covers ::calculatePrimaryKeysScore
   * @dataProvider primaryKeysScoreProvider
   */
  #[DataProvider('primaryKeysScoreProvider')]
  public function testCalculatePrimaryKeysScore(int $tablesWithoutPk, int $expected): void {
    $result = $this->invokeProtectedMethod("calculatePrimaryKeysScore", [$tablesWithoutPk]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculatePrimaryKeysScore.
   *
   * @return array<string, array{int, int}>
   *   Test cases.
   */
  public static function primaryKeysScoreProvider(): array {
    return [
      "none missing" => [0, 100],
      "one missing" => [1, 70],
      "two missing" => [2, 40],
      "four missing" => [4, 0],
      "many missing" => [10, 0],
    ];
  }

  /**
   * Tests calculateCacheBackendScore with various scenarios.
   *
   * @covers ::calculateCacheBackendScore
   * @dataProvider cacheBackendScoreProvider
   */
  #[DataProvider('cacheBackendScoreProvider')]
  public function testCalculateCacheBackendScore(bool $hasExternal, bool $ignore, int $tables, int $externalRecommended, int|float $expected): void {
    $cacheStatus = ["has_external_cache" => $hasExternal];
    $cacheAnalysis = ["total_cache_tables" => $tables, "external_recommended_bins_in_db" => $externalRecommended];

    $result = $this->invokeProtectedMethod("calculateCacheBackendScore", [$cacheStatus, $cacheAnalysis, $ignore]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateCacheBackendScore.
   *
   * @return array<string, array{bool, bool, int, int, int|float}>
   *   Test cases.
   */
  public static function cacheBackendScoreProvider(): array {
    return [
      "ignored" => [FALSE, TRUE, 5, 0, 100],
      "has external" => [TRUE, FALSE, 5, 0, 100],
      "no cache tables" => [FALSE, FALSE, 0, 0, 75],
      "with cache tables" => [FALSE, FALSE, 5, 5, 25],
    ];
  }

  /**
   * Tests calculateLoggingScore with various scenarios.
   *
   * @covers ::calculateLoggingScore
   * @dataProvider loggingScoreProvider
   */
  #[DataProvider('loggingScoreProvider')]
  public function testCalculateLoggingScore(bool $hasSyslog, bool $hasDblog, bool $ignore, int $expected): void {
    $loggingStatus = [
      "has_syslog" => $hasSyslog,
      "has_dblog" => $hasDblog,
      "logs_to_database" => $hasDblog && !$hasSyslog,
    ];

    $result = $this->invokeProtectedMethod("calculateLoggingScore", [$loggingStatus, $ignore]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateLoggingScore.
   *
   * @return array<string, array{bool, bool, bool, int}>
   *   Test cases.
   */
  public static function loggingScoreProvider(): array {
    return [
      "ignored" => [FALSE, TRUE, TRUE, 100],
      "has syslog" => [TRUE, TRUE, FALSE, 100],
      "no dblog" => [FALSE, FALSE, FALSE, 100],
      "dblog only" => [FALSE, TRUE, FALSE, 50],
    ];
  }

  /**
   * Tests calculateFragmentationScore with various counts.
   *
   * @covers ::calculateFragmentationScore
   * @dataProvider fragmentationScoreProvider
   */
  #[DataProvider('fragmentationScoreProvider')]
  public function testCalculateFragmentationScore(int $fragmentedTables, int $expected): void {
    $result = $this->invokeProtectedMethod("calculateFragmentationScore", [$fragmentedTables]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateFragmentationScore.
   *
   * @return array<string, array{int, int}>
   *   Test cases.
   */
  public static function fragmentationScoreProvider(): array {
    return [
      "none fragmented" => [0, 100],
      "one fragmented" => [1, 85],
      "two fragmented" => [2, 70],
      "seven fragmented" => [7, 0],
    ];
  }

  /**
   * Tests calculateDeletedTablesScore with various counts.
   *
   * @covers ::calculateDeletedTablesScore
   * @dataProvider deletedTablesScoreProvider
   */
  #[DataProvider('deletedTablesScoreProvider')]
  public function testCalculateDeletedTablesScore(int $deletedTables, int $expected): void {
    $result = $this->invokeProtectedMethod("calculateDeletedTablesScore", [$deletedTables]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateDeletedTablesScore.
   *
   * @return array<string, array{int, int}>
   *   Test cases.
   */
  public static function deletedTablesScoreProvider(): array {
    return [
      "none deleted" => [0, 100],
      "one deleted" => [1, 80],
      "two deleted" => [2, 60],
      "five deleted" => [5, 0],
    ];
  }

  /**
   * Tests formatSize with various byte values.
   *
   * @covers ::formatSize
   * @dataProvider formatSizeProvider
   */
  #[DataProvider('formatSizeProvider')]
  public function testFormatSize(int $bytes, string $expected): void {
    $result = $this->invokeProtectedMethod("formatSize", [$bytes]);
    $this->assertStringContainsString($expected, $result);
  }

  /**
   * Data provider for testFormatSize.
   *
   * @return array<string, array{int, string}>
   *   Test cases.
   */
  public static function formatSizeProvider(): array {
    return [
      "bytes" => [500, "500 B"],
      "kilobytes" => [2048, "2 KB"],
      "megabytes" => [5242880, "5 MB"],
      "large" => [1073741824, "1024 MB"],
    ];
  }

  /**
   * Tests isDeletedFieldTable with various table names.
   *
   * @covers ::isDeletedFieldTable
   * @dataProvider deletedFieldTableProvider
   */
  #[DataProvider('deletedFieldTableProvider')]
  public function testIsDeletedFieldTable(string $tableName, bool $expected): void {
    $result = $this->invokeProtectedMethod("isDeletedFieldTable", [$tableName]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testIsDeletedFieldTable.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function deletedFieldTableProvider(): array {
    return [
      "deleted data" => ["field_deleted_data_body", TRUE],
      "deleted revision" => ["field_deleted_revision_123", TRUE],
      "normal field" => ["node__field_body", FALSE],
      "cache table" => ["cache_render", FALSE],
      "node table" => ["node_field_data", FALSE],
    ];
  }

  /**
   * Tests determineTableStatus with various scenarios.
   *
   * @covers ::determineTableStatus
   * @dataProvider tableStatusProvider
   */
  #[DataProvider('tableStatusProvider')]
  public function testDetermineTableStatus(bool $hasPk, float $percentage, string $severity, bool $fragmented, string $expected): void {
    $result = $this->invokeProtectedMethod("determineTableStatus", [$hasPk, $percentage, $severity, $fragmented]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testDetermineTableStatus.
   *
   * @return array<string, array{bool, float, string, bool, string}>
   *   Test cases.
   */
  public static function tableStatusProvider(): array {
    return [
      "no pk" => [FALSE, 50, "ok", FALSE, "error"],
      "over threshold" => [TRUE, 110, "ok", FALSE, "error"],
      "warning threshold" => [TRUE, 85, "ok", FALSE, "warning"],
      "warning severity" => [TRUE, 50, "warning", FALSE, "warning"],
      "fragmented" => [TRUE, 50, "ok", TRUE, "warning"],
      "ok" => [TRUE, 50, "ok", FALSE, "ok"],
    ];
  }

  /**
   * Tests getCacheStatus with various module configurations.
   *
   * @covers ::getCacheStatus
   */
  public function testGetCacheStatus(): void {
    // No cache modules.
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod("getCacheStatus", []);
    $this->assertFalse($result["has_redis"]);
    $this->assertFalse($result["has_memcache"]);
    $this->assertFalse($result["has_external_cache"]);

    // With Redis.
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return $module === "redis";
      });
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);

    $result = $this->invokeProtectedMethod("getCacheStatus", []);
    $this->assertTrue($result["has_redis"]);
    $this->assertFalse($result["has_memcache"]);
    $this->assertTrue($result["has_external_cache"]);
  }

  /**
   * Tests getLoggingStatus with various module configurations.
   *
   * @covers ::getLoggingStatus
   */
  public function testGetLoggingStatus(): void {
    // No logging modules.
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod("getLoggingStatus", []);
    $this->assertFalse($result["has_syslog"]);
    $this->assertFalse($result["has_dblog"]);
    $this->assertFalse($result["logs_to_database"]);

    // With dblog only.
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return $module === "dblog";
      });
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);

    $result = $this->invokeProtectedMethod("getLoggingStatus", []);
    $this->assertFalse($result["has_syslog"]);
    $this->assertTrue($result["has_dblog"]);
    $this->assertTrue($result["logs_to_database"]);

    // With both syslog and dblog.
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ["syslog", "dblog"], TRUE);
      });
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);

    $result = $this->invokeProtectedMethod("getLoggingStatus", []);
    $this->assertTrue($result["has_syslog"]);
    $this->assertTrue($result["has_dblog"]);
    $this->assertFalse($result["logs_to_database"]);
  }

  /**
   * Tests calculateTableFragmentation for InnoDB tables.
   *
   * @covers ::calculateTableFragmentation
   */
  public function testCalculateTableFragmentationInnodb(): void {
    // Small table with pre-allocated space (should return 0).
    $result = $this->invokeProtectedMethod("calculateTableFragmentation", ["InnoDB", 5242880, 1048576, 4194304]);
    $this->assertEquals(0.0, $result);

    // Large fragmented table.
    $result = $this->invokeProtectedMethod("calculateTableFragmentation", ["InnoDB", 20971520, 15728640, 10485760]);
    $this->assertGreaterThan(0, $result);

    // No free space.
    $result = $this->invokeProtectedMethod("calculateTableFragmentation", ["InnoDB", 10485760, 0, 5242880]);
    $this->assertEquals(0.0, $result);
  }

  /**
   * Tests calculateTableFragmentation for MyISAM tables.
   *
   * @covers ::calculateTableFragmentation
   */
  public function testCalculateTableFragmentationMyisam(): void {
    $result = $this->invokeProtectedMethod("calculateTableFragmentation", ["MyISAM", 10485760, 2097152, 5242880]);
    $expected = round((2097152 / (10485760 + 2097152)) * 100, 1);
    $this->assertEquals($expected, $result);
  }

  /**
   * Tests buildDatabaseSizeFile with critical size.
   *
   * @covers ::buildDatabaseSizeFile
   */
  public function testBuildDatabaseSizeFileCritical(): void {
    $metrics = [
      'total_size' => 1073741824,
      'total_mb' => 1024,
      'total_tables' => 50,
    ];
    $databaseThreshold = 1000;

    $result = $this->invokeProtectedMethod("buildDatabaseSizeFile", [$metrics, $databaseThreshold]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("summary", $result);
    $this->assertArrayHasKey("metrics", $result);
    $this->assertEquals(1024, $result["metrics"]["total_size_mb"]);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["errors"]);
  }

  /**
   * Tests buildDatabaseSizeFile with healthy size.
   *
   * @covers ::buildDatabaseSizeFile
   */
  public function testBuildDatabaseSizeFileHealthy(): void {
    $metrics = [
      'total_size' => 262144000,
      'total_mb' => 250,
      'total_tables' => 50,
    ];
    $databaseThreshold = 1000;

    $result = $this->invokeProtectedMethod("buildDatabaseSizeFile", [$metrics, $databaseThreshold]);

    $this->assertArrayHasKey("results", $result);
    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
  }

  /**
   * Tests buildTableSizesFile with oversized tables.
   *
   * @covers ::buildTableSizesFile
   */
  public function testBuildTableSizesFileWithOversized(): void {
    $tableData = [
      [
        'name' => 'large_table',
        'size_mb' => 150,
        'size_display' => '150 MB',
        'rows' => 10000,
        'percentage_of_threshold' => 150.0,
        'has_primary_key' => TRUE,
      ],
      [
        'name' => 'normal_table',
        'size_mb' => 50,
        'size_display' => '50 MB',
        'rows' => 1000,
        'percentage_of_threshold' => 50.0,
        'has_primary_key' => TRUE,
      ],
    ];
    $tableThreshold = 100;

    $result = $this->invokeProtectedMethod("buildTableSizesFile", [$tableData, $tableThreshold]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("tables", $result);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["errors"]);
    $this->assertEquals(100, $result["threshold_mb"]);
  }

  /**
   * Tests buildTableSizesFile with no oversized tables.
   *
   * @covers ::buildTableSizesFile
   */
  public function testBuildTableSizesFileNoIssues(): void {
    $tableData = [
      [
        'name' => 'small_table',
        'size_mb' => 10,
        'size_display' => '10 MB',
        'rows' => 100,
        'percentage_of_threshold' => 10.0,
        'has_primary_key' => TRUE,
      ],
    ];
    $tableThreshold = 100;

    $result = $this->invokeProtectedMethod("buildTableSizesFile", [$tableData, $tableThreshold]);

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
  }

  /**
   * Tests buildPrimaryKeysFile with missing primary keys.
   *
   * @covers ::buildPrimaryKeysFile
   */
  public function testBuildPrimaryKeysFileWithMissing(): void {
    $tableData = [
      [
        'name' => 'orphan_table',
        'size_display' => '5 MB',
        'rows' => 100,
        'has_primary_key' => FALSE,
      ],
      [
        'name' => 'normal_table',
        'size_display' => '10 MB',
        'rows' => 500,
        'has_primary_key' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildPrimaryKeysFile", [$tableData]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("tables", $result);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["errors"]);
    $this->assertCount(1, $result["tables"]);
    $fix = $result["results"][0]["details"]["fix"];
    $this->assertSame("Add a primary key to improve query performance and data integrity.", $fix["text"]);
    $this->assertSame("ALTER TABLE orphan_table ADD PRIMARY KEY (id);", $fix["example"]);
  }

  /**
   * Tests buildPrimaryKeysFile with all tables having primary keys.
   *
   * @covers ::buildPrimaryKeysFile
   */
  public function testBuildPrimaryKeysFileAllPresent(): void {
    $tableData = [
      [
        'name' => 'table1',
        'size_display' => '10 MB',
        'rows' => 500,
        'has_primary_key' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildPrimaryKeysFile", [$tableData]);

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEmpty($result["tables"]);
  }

  /**
   * Tests buildCacheBackendFile without external cache.
   *
   * @covers ::buildCacheBackendFile
   */
  public function testBuildCacheBackendFileNoExternal(): void {
    $cacheStatus = [
      'has_redis' => FALSE,
      'has_memcache' => FALSE,
      'has_external_cache' => FALSE,
    ];
    $cacheAnalysis = [
      'total_cache_tables' => 5,
      'total_cache_size' => 104857600,
      'external_recommended_bins_in_db' => 3,
    ];
    $metrics = [
      'total_cache_size' => 104857600,
    ];
    $ignoreCacheBackend = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildCacheBackendFile",
      [$cacheStatus, $cacheAnalysis, $metrics, $ignoreCacheBackend],
    );

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("status", $result);
    $this->assertFalse($result["status"]["has_external_cache"]);
    // The stored fix holds explanation parts with plain strings only, so the
    // results stay JSON-encodable.
    $fix = $result["results"][0]["details"]["fix"];
    $this->assertSame("All cache data is stored in MySQL, which adds database load and increases query times.", $fix["problem"]);
    $this->assertSame("Install Redis or Memcache:", $fix["solution"]);
    $this->assertCount(4, $fix[0]["items"]);
    $this->assertSame("Install Redis server: <code>apt install redis-server</code>", $fix[0]["items"][0]);
    $this->assertNotFalse(json_encode($fix));
  }

  /**
   * Tests buildCacheBackendFile with external cache.
   *
   * @covers ::buildCacheBackendFile
   */
  public function testBuildCacheBackendFileWithExternal(): void {
    $cacheStatus = [
      'has_redis' => TRUE,
      'has_memcache' => FALSE,
      'has_external_cache' => TRUE,
    ];
    $cacheAnalysis = [
      'total_cache_tables' => 5,
      'total_cache_size' => 104857600,
      'external_recommended_bins_in_db' => 0,
    ];
    $metrics = [
      'total_cache_size' => 104857600,
    ];
    $ignoreCacheBackend = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildCacheBackendFile",
      [$cacheStatus, $cacheAnalysis, $metrics, $ignoreCacheBackend],
    );

    $this->assertTrue($result["status"]["has_external_cache"]);
    $this->assertTrue($result["status"]["has_redis"]);
  }

  /**
   * Tests buildCacheConfigFile without ignoring cache.
   *
   * @covers ::buildCacheConfigFile
   */
  public function testBuildCacheConfigFileWithWarnings(): void {
    $tableData = [
      [
        'name' => 'cache_render',
        'is_cache_table' => TRUE,
        'cache_bin_type' => 'external_recommended',
        'problem_reason' => '',
        'rows' => 1000,
        'size_display' => '10 MB',
      ],
    ];
    $cacheStatus = [
      'has_external_cache' => TRUE,
    ];
    $cacheAnalysis = [
      'bins_misconfigured' => ['cache_render'],
      'chainedfast_bins_in_db' => 0,
    ];
    $ignoreCacheBackend = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigFile",
      [$tableData, $cacheStatus, $cacheAnalysis, $ignoreCacheBackend],
    );

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("cache_tables", $result);
    $this->assertFalse($result["ignored"]);
  }

  /**
   * Tests buildCacheConfigFile with ignore flag.
   *
   * @covers ::buildCacheConfigFile
   */
  public function testBuildCacheConfigFileIgnored(): void {
    $tableData = [];
    $cacheStatus = [
      'has_external_cache' => FALSE,
    ];
    $cacheAnalysis = [
      'bins_misconfigured' => [],
      'chainedfast_bins_in_db' => 0,
    ];
    $ignoreCacheBackend = TRUE;

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigFile",
      [$tableData, $cacheStatus, $cacheAnalysis, $ignoreCacheBackend],
    );

    $this->assertTrue($result["ignored"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
  }

  /**
   * Tests buildLoggingFile with dblog only.
   *
   * @covers ::buildLoggingFile
   */
  public function testBuildLoggingFileWithDblog(): void {
    $loggingStatus = [
      'has_syslog' => FALSE,
      'has_dblog' => TRUE,
      'logs_to_database' => TRUE,
    ];
    $tableData = [
      [
        'name' => 'watchdog',
        'rows' => 5000,
        'size_display' => '5 MB',
        'size_mb' => 5,
      ],
    ];
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod("buildLoggingFile", [$loggingStatus, $tableData, $ignoreDblog]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("status", $result);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["warnings"]);
  }

  /**
   * Tests buildLoggingFile with syslog enabled.
   *
   * @covers ::buildLoggingFile
   */
  public function testBuildLoggingFileWithSyslog(): void {
    $loggingStatus = [
      'has_syslog' => TRUE,
      'has_dblog' => TRUE,
      'logs_to_database' => FALSE,
    ];
    $tableData = [];
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod("buildLoggingFile", [$loggingStatus, $tableData, $ignoreDblog]);

    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertTrue($result["status"]["has_syslog"]);
  }

  /**
   * Tests buildFragmentationFile with fragmented tables.
   *
   * @covers ::buildFragmentationFile
   */
  public function testBuildFragmentationFileWithFragmentation(): void {
    $tableData = [
      [
        'name' => 'fragmented_table',
        'is_fragmented' => TRUE,
        'fragmentation' => 45.5,
        'data_free' => 52428800,
        'size_display' => '100 MB',
      ],
      [
        'name' => 'clean_table',
        'is_fragmented' => FALSE,
        'fragmentation' => 0,
        'data_free' => 0,
        'size_display' => '50 MB',
      ],
    ];

    $result = $this->invokeProtectedMethod("buildFragmentationFile", [$tableData]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("tables", $result);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["warnings"]);
    $this->assertCount(1, $result["tables"]);
  }

  /**
   * Tests buildFragmentationFile with no fragmentation.
   *
   * @covers ::buildFragmentationFile
   */
  public function testBuildFragmentationFileClean(): void {
    $tableData = [
      [
        'name' => 'clean_table',
        'is_fragmented' => FALSE,
        'fragmentation' => 0,
        'data_free' => 0,
        'size_display' => '50 MB',
      ],
    ];

    $result = $this->invokeProtectedMethod("buildFragmentationFile", [$tableData]);

    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertEquals(0, $result["total_free_space"]);
  }

  /**
   * Tests buildDeletedTablesFile with deleted field tables.
   *
   * @covers ::buildDeletedTablesFile
   */
  public function testBuildDeletedTablesFileWithDeleted(): void {
    $tableData = [
      [
        'name' => 'field_deleted_data_123',
        'is_deleted_field_table' => TRUE,
        'rows' => 100,
        'size_bytes' => 2097152,
        'size_display' => '2 MB',
        'size_mb' => 2,
      ],
      [
        'name' => 'normal_table',
        'is_deleted_field_table' => FALSE,
        'rows' => 500,
        'size_bytes' => 10485760,
        'size_display' => '10 MB',
        'size_mb' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildDeletedTablesFile", [$tableData]);

    $this->assertArrayHasKey("results", $result);
    $this->assertArrayHasKey("tables", $result);
    $this->assertArrayHasKey("totals", $result);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["warnings"]);
    $this->assertEquals(1, $result["totals"]["count"]);
  }

  /**
   * Tests buildDeletedTablesFile with an orphaned field table.
   *
   * @covers ::buildDeletedTablesFile
   */
  public function testBuildDeletedTablesFileWithOrphaned(): void {
    $tableData = [
      [
        'name' => 'node__field_removed',
        'is_deleted_field_table' => FALSE,
        'is_orphaned_field_table' => TRUE,
        'rows' => 100,
        'size_bytes' => 2097152,
        'size_display' => '2 MB',
        'size_mb' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildDeletedTablesFile", [$tableData]);

    $this->assertSame('ORPHANED_FIELD_TABLE', $result["results"][0]["code"]);
    $this->assertSame('warning', $result["results"][0]["severity"]);
    $this->assertEquals(1, $result["totals"]["count"]);
  }

  /**
   * Tests buildDeletedTablesFile with no deleted tables.
   *
   * @covers ::buildDeletedTablesFile
   */
  public function testBuildDeletedTablesFileClean(): void {
    $tableData = [
      [
        'name' => 'normal_table',
        'is_deleted_field_table' => FALSE,
        'rows' => 500,
        'size_bytes' => 10485760,
        'size_display' => '10 MB',
        'size_mb' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildDeletedTablesFile", [$tableData]);

    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertEquals(0, $result["totals"]["count"]);
  }

  /**
   * Tests buildTableInventoryFile.
   *
   * @covers ::buildTableInventoryFile
   */
  public function testBuildTableInventoryFile(): void {
    $tableData = [
      [
        'name' => 'node_field_data',
        'rows' => 1000,
        'size_bytes' => 10485760,
      ],
      [
        'name' => 'users_field_data',
        'rows' => 500,
        'size_bytes' => 5242880,
      ],
    ];
    $tableThreshold = 100;
    $databaseThreshold = 1000;

    $result = $this->invokeProtectedMethod("buildTableInventoryFile", [$tableData, $tableThreshold, $databaseThreshold]);

    $this->assertArrayHasKey("tables", $result);
    $this->assertArrayHasKey("totals", $result);
    $this->assertArrayHasKey("thresholds", $result);
    $this->assertEquals(2, $result["totals"]["total_tables"]);
    $this->assertEquals(100, $result["thresholds"]["table_size_mb"]);
    $this->assertEquals(1000, $result["thresholds"]["database_size_mb"]);
  }

  /**
   * Tests buildSectionFiles.
   *
   * @covers ::buildSectionFiles
   */
  public function testBuildSectionFiles(): void {
    $tableData = [
      [
        'name' => 'test_table',
        'size_bytes' => 10485760,
        'size_mb' => 10,
        'size_display' => '10 MB',
        'rows' => 100,
        'has_primary_key' => TRUE,
        'is_cache_table' => FALSE,
        'is_deleted_field_table' => FALSE,
        'is_fragmented' => FALSE,
        'percentage_of_threshold' => 10.0,
        'cache_bin_type' => '',
        'problem_reason' => '',
      ],
    ];
    $metrics = [
      'total_size' => 10485760,
      'total_mb' => 10,
      'total_tables' => 1,
    ];
    $tableThreshold = 100;
    $databaseThreshold = 1000;
    $cacheStatus = [
      'has_redis' => FALSE,
      'has_memcache' => FALSE,
      'has_external_cache' => FALSE,
    ];
    $cacheAnalysis = [
      'total_cache_tables' => 0,
      'total_cache_size' => 0,
      'external_recommended_bins_in_db' => 0,
      'chainedfast_bins_in_db' => 0,
      'bins_misconfigured' => [],
    ];
    $loggingStatus = [
      'has_syslog' => TRUE,
      'has_dblog' => FALSE,
      'logs_to_database' => FALSE,
    ];
    $ignoreCacheBackend = FALSE;
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod("buildSectionFiles", [
      $tableData, $metrics, $tableThreshold, $databaseThreshold,
      $cacheStatus, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog,
    ]);

    $this->assertArrayHasKey("database_size", $result);
    $this->assertArrayHasKey("table_sizes", $result);
    $this->assertArrayHasKey("primary_keys", $result);
    $this->assertArrayHasKey("cache_backend", $result);
    $this->assertArrayHasKey("cache_config", $result);
    $this->assertArrayHasKey("logging", $result);
    $this->assertArrayHasKey("fragmentation", $result);
    $this->assertArrayHasKey("deleted_tables", $result);
    $this->assertArrayHasKey("table_inventory", $result);
  }

  /**
   * Tests buildTableData.
   *
   * @covers ::buildTableData
   */
  public function testBuildTableData(): void {
    $tables = [
      [
        'name' => 'cache_render',
        'size' => 52428800,
        'rows' => 10000,
        'has_primary_key' => TRUE,
        'engine' => 'InnoDB',
        'fragmentation' => 0,
        'data_free' => 0,
      ],
      [
        'name' => 'node_field_data',
        'size' => 10485760,
        'rows' => 1000,
        'has_primary_key' => TRUE,
        'engine' => 'InnoDB',
        'fragmentation' => 0,
        'data_free' => 0,
      ],
    ];
    $tableThreshold = 100;
    $cacheStatus = [
      'has_external_cache' => FALSE,
    ];
    $ignoreCacheBackend = FALSE;
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildTableData",
      [$tables, $tableThreshold, $cacheStatus, $ignoreCacheBackend, $ignoreDblog],
    );

    $this->assertCount(2, $result);
    $this->assertEquals('cache_render', $result[0]['name']);
    $this->assertTrue($result[0]['is_cache_table']);
    $this->assertFalse($result[1]['is_cache_table']);
    $this->assertArrayHasKey('size_mb', $result[0]);
    $this->assertArrayHasKey('percentage_of_threshold', $result[0]);
  }

  /**
   * Tests calculateMetrics.
   *
   * @covers ::calculateMetrics
   */
  public function testCalculateMetrics(): void {
    $tableData = [
      [
        'name' => 'large_table',
        'size_bytes' => 157286400,
        'rows' => 1000,
        'has_primary_key' => TRUE,
        'is_cache_table' => FALSE,
        'is_deleted_field_table' => FALSE,
        'is_fragmented' => FALSE,
        'percentage_of_threshold' => 150.0,
      ],
      [
        'name' => 'no_pk_table',
        'size_bytes' => 1048576,
        'rows' => 100,
        'has_primary_key' => FALSE,
        'is_cache_table' => FALSE,
        'is_deleted_field_table' => FALSE,
        'is_fragmented' => FALSE,
        'percentage_of_threshold' => 1.0,
      ],
    ];
    $databaseThreshold = 100;
    $cacheAnalysis = [
      'total_cache_tables' => 0,
      'total_cache_size' => 0,
      'bins_misconfigured' => [],
    ];
    $loggingStatus = [
      'has_syslog' => TRUE,
      'has_dblog' => FALSE,
      'logs_to_database' => FALSE,
    ];
    $ignoreCacheBackend = FALSE;
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod("calculateMetrics", [
      $tableData, $databaseThreshold, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog,
    ]);

    $this->assertArrayHasKey('total_size', $result);
    $this->assertArrayHasKey('total_mb', $result);
    $this->assertArrayHasKey('tables_without_pk', $result);
    $this->assertArrayHasKey('oversized_tables', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertEquals(1, $result['tables_without_pk']);
    $this->assertGreaterThanOrEqual(1, $result['errors']);
  }

  /**
   * Tests calculateScores.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $metrics = [
      'total_mb' => 500,
      'tables_over_90' => 1,
      'tables_over_50' => 2,
      'tables_without_pk' => 1,
      'fragmented_tables' => 1,
      'deleted_field_tables' => 1,
    ];
    $databaseThreshold = 1000;
    $cacheStatus = [
      'has_external_cache' => TRUE,
    ];
    $cacheAnalysis = [
      'total_cache_tables' => 5,
      'external_recommended_bins_in_db' => 0,
      'bins_misconfigured' => [],
    ];
    $loggingStatus = [
      'has_syslog' => TRUE,
      'has_dblog' => TRUE,
      'logs_to_database' => FALSE,
    ];
    $ignoreCacheBackend = FALSE;
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod("calculateScores", [
      $metrics, $databaseThreshold, $cacheStatus, $cacheAnalysis, $loggingStatus, $ignoreCacheBackend, $ignoreDblog,
    ]);

    $this->assertArrayHasKey('factors', $result);
    $this->assertArrayHasKey('database_size', $result['factors']);
    $this->assertArrayHasKey('table_sizes', $result['factors']);
    $this->assertArrayHasKey('primary_keys', $result['factors']);
    $this->assertArrayHasKey('cache_backend', $result['factors']);
    $this->assertArrayHasKey('cache_config', $result['factors']);
    $this->assertArrayHasKey('logging', $result['factors']);
    $this->assertArrayHasKey('fragmentation', $result['factors']);
    $this->assertArrayHasKey('deleted_tables', $result['factors']);

    $this->assertIsArray($result['factors']);
    foreach ($result['factors'] as $factor) {
      $this->assertArrayHasKey('score', $factor);
      $this->assertArrayHasKey('weight', $factor);
      $this->assertArrayHasKey('label', $factor);
      $this->assertArrayHasKey('description', $factor);
    }
  }

  /**
   * Tests calculateCacheConfigScore.
   *
   * @covers ::calculateCacheConfigScore
   * @dataProvider cacheConfigScoreProvider
   */
  #[DataProvider('cacheConfigScoreProvider')]
  public function testCalculateCacheConfigScore(bool $hasExternal, bool $ignore, int $misconfigured, int $expected): void {
    $cacheStatus = ['has_external_cache' => $hasExternal];
    $cacheAnalysis = [
      'total_cache_tables' => 5,
      'bins_misconfigured' => array_fill(0, $misconfigured, 'cache_test'),
    ];

    $result = $this->invokeProtectedMethod("calculateCacheConfigScore", [$cacheStatus, $cacheAnalysis, $ignore]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testCalculateCacheConfigScore.
   *
   * @return array<string, array{bool, bool, int, int}>
   *   Test cases.
   */
  public static function cacheConfigScoreProvider(): array {
    return [
      "ignored" => [FALSE, TRUE, 0, 100],
      "no external, no tables" => [FALSE, FALSE, 0, 50],
      "has external, no misconfigured" => [TRUE, FALSE, 0, 100],
      "has external, 1 misconfigured" => [TRUE, FALSE, 1, 85],
      "has external, 3 misconfigured" => [TRUE, FALSE, 3, 55],
    ];
  }

  /**
   * Tests analyzeCacheBins.
   *
   * @covers ::analyzeCacheBins
   */
  public function testAnalyzeCacheBins(): void {
    $tableData = [
      [
        'name' => 'cache_render',
        'is_cache_table' => TRUE,
        'size_bytes' => 52428800,
        'cache_bin_type' => 'external_recommended',
        'rows' => 1000,
      ],
      [
        'name' => 'cache_bootstrap',
        'is_cache_table' => TRUE,
        'size_bytes' => 10485760,
        'cache_bin_type' => 'chainedfast',
        'rows' => 500,
      ],
      [
        'name' => 'cache_form',
        'is_cache_table' => TRUE,
        'size_bytes' => 5242880,
        'cache_bin_type' => 'database_only',
        'rows' => 100,
      ],
      [
        'name' => 'node_field_data',
        'is_cache_table' => FALSE,
        'size_bytes' => 10485760,
      ],
    ];
    $cacheStatus = ['has_external_cache' => TRUE];

    $result = $this->invokeProtectedMethod("analyzeCacheBins", [$tableData, $cacheStatus]);

    $this->assertArrayHasKey('total_cache_tables', $result);
    $this->assertArrayHasKey('total_cache_size', $result);
    $this->assertArrayHasKey('bins_in_database', $result);
    $this->assertArrayHasKey('bins_correctly_configured', $result);
    $this->assertArrayHasKey('bins_misconfigured', $result);
    $this->assertArrayHasKey('chainedfast_bins_in_db', $result);
    $this->assertArrayHasKey('external_recommended_bins_in_db', $result);
    $this->assertEquals(3, $result['total_cache_tables']);
    $this->assertContains('cache_form', $result['bins_correctly_configured']);
  }

  /**
   * Tests getTableInfo.
   *
   * @covers ::getTableInfo
   */
  public function testGetTableInfo(): void {
    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    $mockRow = (object) [
      "name" => "node_field_data",
      "engine" => "InnoDB",
      "size" => 10485760,
      "data_length" => 5242880,
      "row_count" => 1000,
      "data_free" => 0,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->invokeProtectedMethod("getTableInfo", []);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);
    $this->assertEquals("node_field_data", $result[0]["name"]);
    $this->assertEquals("InnoDB", $result[0]["engine"]);
  }

  /**
   * Tests getTableInfo handles database errors gracefully.
   *
   * @covers ::getTableInfo
   */
  public function testGetTableInfoHandlesErrors(): void {
    $this->database->method("query")
      ->willThrowException(new \Exception("Database error"));

    $this->logger->expects($this->once())
      ->method("error");

    $result = $this->invokeProtectedMethod("getTableInfo", []);

    // NULL, not an empty list: a failed query is not an empty database.
    $this->assertNull($result);
  }

  /**
   * Tests that table checks are left out on databases other than MySQL.
   *
   * The query reads MySQL's information_schema; on other databases the
   * checks would otherwise see no tables and pass.
   *
   * @covers ::analyze
   * @covers ::getTableInfo
   * @covers ::buildCheckContent
   */
  public function testAnalyzeOnUnsupportedDatabase(): void {
    $this->setUpDatabaseConfig();
    $this->moduleHandler->method("moduleExists")->willReturn(FALSE);
    $pgsql = $this->createMock(Connection::class);
    $pgsql->method('databaseType')->willReturn('pgsql');
    $pgsql->expects($this->never())->method('query');
    $this->setProtectedProperty("database", $pgsql);
    $this->componentBuilder->method('message')->willReturn(['#type' => 'message']);

    $result = $this->analyzer->analyze();

    $this->assertFalse($result['table_info_available']);
    foreach (['database_size', 'table_sizes', 'primary_keys', 'fragmentation', 'deleted_tables'] as $factor) {
      $this->assertSame(0, $result['score']['factors'][$factor]['weight'], $factor);
    }
    $this->assertGreaterThan(0, $result['score']['factors']['logging']['weight']);
    $this->assertSame(['#type' => 'message'], $this->analyzer->buildCheckContent('primary_keys', $result));
  }

  /**
   * Tests getTableProblemInfo for cache tables.
   *
   * @covers ::getTableProblemInfo
   */
  public function testGetTableProblemInfoCacheTable(): void {
    $cacheStatus = ['has_external_cache' => FALSE];

    $result = $this->invokeProtectedMethod("getTableProblemInfo", [
      'cache_render', TRUE, $cacheStatus, FALSE, FALSE,
    ]);

    $this->assertArrayHasKey('is_problematic', $result);
    $this->assertArrayHasKey('reason', $result);
    $this->assertArrayHasKey('cache_bin_type', $result);
    $this->assertTrue($result['is_problematic']);
  }

  /**
   * Tests getTableProblemInfo for watchdog table.
   *
   * @covers ::getTableProblemInfo
   */
  public function testGetTableProblemInfoWatchdog(): void {
    $result = $this->invokeProtectedMethod("getTableProblemInfo", [
      'watchdog', FALSE, [], FALSE, FALSE,
    ]);

    $this->assertTrue($result['is_problematic']);
  }

  /**
   * Tests getTableProblemInfo for normal tables.
   *
   * @covers ::getTableProblemInfo
   */
  public function testGetTableProblemInfoNormal(): void {
    $result = $this->invokeProtectedMethod("getTableProblemInfo", [
      'node_field_data', FALSE, [], FALSE, FALSE,
    ]);

    $this->assertFalse($result['is_problematic']);
    $this->assertEquals('ok', $result['severity']);
  }

  /**
   * Tests getCacheBinProblemInfo for database only bins.
   *
   * @covers ::getCacheBinProblemInfo
   */
  public function testGetCacheBinProblemInfoDatabaseOnly(): void {
    $cacheStatus = ['has_external_cache' => FALSE];

    $result = $this->invokeProtectedMethod("getCacheBinProblemInfo", [
      'cache_form', $cacheStatus, FALSE,
    ]);

    $this->assertFalse($result['is_problematic']);
    $this->assertEquals('database_only', $result['cache_bin_type']);
    $this->assertEquals('ok', $result['severity']);
  }

  /**
   * Tests getCacheBinProblemInfo for chainedfast bins.
   *
   * @covers ::getCacheBinProblemInfo
   */
  public function testGetCacheBinProblemInfoChainedfast(): void {
    $cacheStatus = ['has_external_cache' => TRUE];

    $result = $this->invokeProtectedMethod("getCacheBinProblemInfo", [
      'cache_bootstrap', $cacheStatus, FALSE,
    ]);

    $this->assertTrue($result['is_problematic']);
    $this->assertEquals('chainedfast', $result['cache_bin_type']);
  }

  /**
   * Tests getCacheBinProblemInfo for external recommended bins.
   *
   * @covers ::getCacheBinProblemInfo
   */
  public function testGetCacheBinProblemInfoExternalRecommended(): void {
    $cacheStatus = ['has_external_cache' => FALSE];

    $result = $this->invokeProtectedMethod("getCacheBinProblemInfo", [
      'cache_render', $cacheStatus, FALSE,
    ]);

    $this->assertTrue($result['is_problematic']);
    $this->assertEquals('external_recommended', $result['cache_bin_type']);
    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests getCacheBinProblemInfo when ignored.
   *
   * @covers ::getCacheBinProblemInfo
   */
  public function testGetCacheBinProblemInfoIgnored(): void {
    $cacheStatus = ['has_external_cache' => FALSE];

    $result = $this->invokeProtectedMethod("getCacheBinProblemInfo", [
      'cache_render', $cacheStatus, TRUE,
    ]);

    $this->assertFalse($result['is_problematic']);
    $this->assertEquals('ok', $result['severity']);
  }

  /**
   * Tests getWatchdogProblemInfo when ignored.
   *
   * @covers ::getWatchdogProblemInfo
   */
  public function testGetWatchdogProblemInfoIgnored(): void {
    $result = $this->invokeProtectedMethod("getWatchdogProblemInfo", [TRUE]);

    $this->assertFalse($result['is_problematic']);
    $this->assertEquals('ok', $result['severity']);
  }

  /**
   * Tests getWatchdogProblemInfo with syslog enabled.
   *
   * @covers ::getWatchdogProblemInfo
   */
  public function testGetWatchdogProblemInfoWithSyslog(): void {
    $this->moduleHandler->method("moduleExists")
      ->willReturnCallback(function (string $module): bool {
        return $module === 'syslog';
      });

    $result = $this->invokeProtectedMethod("getWatchdogProblemInfo", [FALSE]);

    $this->assertFalse($result['is_problematic']);
    $this->assertEquals('ok', $result['severity']);
  }

  /**
   * Tests getWatchdogProblemInfo without syslog.
   *
   * @covers ::getWatchdogProblemInfo
   */
  public function testGetWatchdogProblemInfoWithoutSyslog(): void {
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod("getWatchdogProblemInfo", [FALSE]);

    $this->assertTrue($result['is_problematic']);
    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests buildCacheBackendContent.
   *
   * @covers ::buildCacheBackendContent
   */
  public function testBuildCacheBackendContent(): void {
    $files = [
      'cache_backend' => [
        'results' => [],
        'status' => [
          'has_redis' => TRUE,
          'has_memcache' => FALSE,
          'has_external_cache' => TRUE,
          'total_cache_tables' => 3,
          'total_cache_size_mb' => 50.5,
          'ignored' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod("buildCacheBackendContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildCacheConfigContent.
   *
   * @covers ::buildCacheConfigContent
   */
  public function testBuildCacheConfigContent(): void {
    $files = [
      'cache_config' => [
        'results' => [],
        'cache_tables' => [],
        'ignored' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod("buildCacheConfigContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildLoggingContent.
   *
   * @covers ::buildLoggingContent
   */
  public function testBuildLoggingContent(): void {
    $files = [
      'logging' => [
        'results' => [],
        'status' => [
          'has_syslog' => TRUE,
          'has_dblog' => FALSE,
          'logs_to_database' => FALSE,
          'ignored' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod("buildLoggingContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildFragmentationContent.
   *
   * @covers ::buildFragmentationContent
   */
  public function testBuildFragmentationContent(): void {
    $files = [
      'fragmentation' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod("buildFragmentationContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildDeletedTablesContent.
   *
   * @covers ::buildDeletedTablesContent
   */
  public function testBuildDeletedTablesContent(): void {
    $files = [
      'deleted_tables' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod("buildDeletedTablesContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildTableInventoryContent.
   *
   * @covers ::buildTableInventoryContent
   */
  public function testBuildTableInventoryContent(): void {
    $files = [
      'table_inventory' => [
        'tables' => [
          [
            'name' => 'node_field_data',
            'rows' => 1000,
            'size_display' => '10 MB',
            'has_primary_key' => TRUE,
            'percentage_of_threshold' => 10.0,
            'fragmentation' => 0,
            'is_fragmented' => FALSE,
          ],
        ],
        'totals' => [
          'total_tables' => 1,
          'total_size_display' => '10 MB',
          'total_rows' => 1000,
        ],
        'thresholds' => [
          'table_size_mb' => 100,
          'database_size_mb' => 1000,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod("buildTableInventoryContent", [$files]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildCheckContent for database_size with actual results.
   *
   * Exercises the formatDatabaseSizeItem callback and getDatabaseSizeFix().
   *
   * @covers ::buildCheckContent
   * @covers ::buildDatabaseSizeContent
   */
  public function testBuildCheckContentDatabaseSizeWithResults(): void {
    $data = [
      "_files" => [
        "database_size" => [
          "results" => [
            [
              "severity" => "error",
              "code" => "DATABASE_SIZE_CRITICAL",
              "message" => "Database size (1024 MB) exceeds threshold.",
              "details" => [
                "size_mb" => 1024,
                "threshold_mb" => 1000,
                "percentage" => 102.4,
              ],
            ],
          ],
          "metrics" => [
            "total_size_mb" => 1024,
            "threshold_mb" => 1000,
            "percentage" => 102.4,
          ],
        ],
      ],
      "config" => [
        "database_size_threshold" => 1000,
      ],
    ];

    $result = $this->analyzer->buildCheckContent("database_size", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    $issue = $result["issues"][0];
    $this->assertEquals("error", $issue["severity"]);
    $this->assertEquals("DATABASE_SIZE_CRITICAL", $issue["code"]);
    $parts = $issue["description"]["#parts"];
    $this->assertArrayHasKey("problem", $parts);
    $this->assertCount(6, $parts["solutions"]);
  }

  /**
   * Tests buildCheckContent for table_sizes with actual results.
   *
   * Exercises formatTableSizeItem, buildTableSizeDescription,
   * and the table size explanation.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTableSizesContent
   */
  public function testBuildCheckContentTableSizesWithResults(): void {
    $data = [
      "_files" => [
        "table_sizes" => [
          "results" => [
            [
              "severity" => "error",
              "code" => "TABLE_SIZE_CRITICAL",
              "message" => "Table large_table exceeds threshold.",
              "details" => [
                "table" => "large_table",
                "size_mb" => 200,
                "rows" => 50000,
                "percentage" => 200.0,
              ],
            ],
          ],
          "threshold_mb" => 100,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("table_sizes", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    $issue = $result["issues"][0];
    $this->assertEquals("error", $issue["severity"]);
    $this->assertEquals("TABLE_SIZE_CRITICAL", $issue["code"]);
    $this->assertEquals("large_table", $issue["file"]);
    $parts = $issue["description"]["#parts"];
    $this->assertSame("Details:", (string) $parts[0]["label"]);
    $this->assertSame("50,000 rows, 200 MB (200% of threshold)", (string) $parts[0]["text"]);
    $this->assertArrayHasKey("problem", $parts);
    $this->assertSame("Possible causes and solutions:", (string) $parts[1]["label"]);
    $this->assertCount(5, $parts[1]["details"]);
  }

  /**
   * Tests buildCheckContent for primary_keys with actual results.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPrimaryKeysContent
   */
  public function testBuildCheckContentPrimaryKeysWithResults(): void {
    $data = [
      "_files" => [
        "primary_keys" => [
          "results" => [
            [
              "severity" => "error",
              "code" => "MISSING_PRIMARY_KEY",
              "message" => "Table orphan has no primary key.",
              "details" => [
                "table" => "orphan",
                "rows" => 500,
                "size_display" => "5 MB",
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("primary_keys", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    $issue = $result["issues"][0];
    $this->assertEquals("error", $issue["severity"]);
    $this->assertEquals("orphan", $issue["file"]);
    $parts = $issue["description"]["#parts"];
    $this->assertSame("500 rows, 5 MB", (string) $parts[0]["text"]);
    $this->assertSame("Add a primary key to the table.", (string) $parts["solution"]);
    $this->assertSame("ALTER TABLE table_name ADD PRIMARY KEY (id);", $parts["example"]);
    $this->assertArrayHasKey("note", $parts);
  }

  /**
   * Tests buildCheckContent for fragmentation with actual results.
   *
   * Exercises buildFragmentationIssueItem.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFragmentationContent
   */
  public function testBuildCheckContentFragmentationWithResults(): void {
    $data = [
      "_files" => [
        "fragmentation" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "TABLE_FRAGMENTED",
              "message" => "Table frag_table is fragmented.",
              "details" => [
                "table" => "frag_table",
                "fragmentation" => 45.5,
                "data_free" => 52428800,
                "size_display" => "100 MB",
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("fragmentation", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    $issue = $result["issues"][0];
    $this->assertEquals("warning", $issue["severity"]);
    $this->assertEquals("frag_table", $issue["file"]);
    $parts = $issue["description"]["#parts"];
    $this->assertSame("100 MB, 45.5% fragmented, 50.00 MB reclaimable", (string) $parts[0]["text"]);
    $this->assertSame("ALTER TABLE table_name FORCE;", $parts[1]["code"]);
    $this->assertArrayHasKey("problem", $parts);
    $this->assertArrayHasKey("text", $parts);
    $this->assertArrayHasKey("note", $parts);
  }

  /**
   * Tests buildCheckContent for deleted_tables with actual results.
   *
   * Exercises buildDeletedTableIssueItem and getDeletedTableFixParts.
   *
   * @covers ::buildCheckContent
   * @covers ::buildDeletedTablesContent
   */
  public function testBuildCheckContentDeletedTablesWithResults(): void {
    $data = [
      "_files" => [
        "deleted_tables" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "DELETED_FIELD_TABLE",
              "message" => "Table field_deleted_data_123 is orphaned.",
              "details" => [
                "table" => "field_deleted_data_123",
                "rows" => 100,
                "size_display" => "2 MB",
                "size_mb" => 2,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("deleted_tables", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    $issue = $result["issues"][0];
    $this->assertEquals("warning", $issue["severity"]);
    $this->assertEquals("field_deleted_data_123", $issue["file"]);
    $parts = $issue["description"]["#parts"];
    $this->assertSame("100 rows, 2 MB (2 MB)", (string) $parts[0]["text"]);
    $this->assertSame("Important:", (string) $parts[1]["label"]);
    $this->assertCount(3, $parts[2]["items"]);
    $this->assertSame("Recommended steps:", (string) $parts[3]["label"]);
    $this->assertCount(5, $parts[3]["items"]);
  }

  /**
   * Tests buildCheckContent for cache_backend with actual results.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCacheBackendContent
   */
  public function testBuildCheckContentCacheBackendWithResults(): void {
    $data = [
      "_files" => [
        "cache_backend" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "NO_EXTERNAL_CACHE",
              "message" => "No Redis/Memcache detected.",
              "details" => [
                "fix" => [
                  "problem" => "All cache data is in <code>MySQL</code>.",
                  "solution" => "Install Redis.",
                  ["items" => ["Enable module: <code>drush en redis</code>"]],
                ],
              ],
            ],
          ],
          "status" => [
            "has_redis" => FALSE,
            "has_memcache" => FALSE,
            "has_external_cache" => FALSE,
            "total_cache_tables" => 5,
            "total_cache_size_mb" => 100,
            "ignored" => FALSE,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("cache_backend", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertNotEmpty($result["issues"]);
    // Stored texts are rendered as filtered markup to keep inline <code>.
    $this->assertSame([
      "problem" => "filtered:All cache data is in <code>MySQL</code>.",
      "solution" => "filtered:Install Redis.",
      ["items" => ["filtered:Enable module: <code>drush en redis</code>"]],
    ], $result["issues"][0]["description"]["#parts"]);
  }

  /**
   * Tests that a fix stored as HTML by an older version still renders.
   *
   * @covers ::buildCacheBackendContent
   */
  public function testBuildCacheBackendContentLegacyHtmlFix(): void {
    $data = [
      "_files" => [
        "cache_backend" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "NO_EXTERNAL_CACHE",
              "message" => "No Redis/Memcache detected.",
              "details" => ["fix" => "<p>Install Redis.</p>"],
            ],
          ],
          "status" => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("cache_backend", $data);
    $this->assertSame(["#markup" => "<p>Install Redis.</p>"], $result["issues"][0]["description"]);
  }

  /**
   * Tests buildCheckContent for cache_config with actual results.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCacheConfigContent
   */
  public function testBuildCheckContentCacheConfigWithResults(): void {
    $data = [
      "_files" => [
        "cache_config" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "CACHE_BINS_MISCONFIGURED",
              "message" => "Cache bins misconfigured.",
              "details" => [
                "fix" => [
                  "solution" => "Configure cache bins in settings.php:",
                  ["code" => "\$settings['cache']['default'] = 'cache.backend.redis';"],
                ],
              ],
            ],
          ],
          "cache_tables" => [
            [
              "name" => "cache_render",
              "config_status" => "misconfigured",
            ],
          ],
          "ignored" => FALSE,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("cache_config", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    // Code examples stay plain text; the component escapes them.
    $this->assertSame([
      "solution" => "filtered:Configure cache bins in settings.php:",
      ["code" => "\$settings['cache']['default'] = 'cache.backend.redis';"],
    ], $result["issues"][0]["description"]["#parts"]);
  }

  /**
   * Tests buildCheckContent for logging with actual results.
   *
   * @covers ::buildCheckContent
   * @covers ::buildLoggingContent
   */
  public function testBuildCheckContentLoggingWithResults(): void {
    $data = [
      "_files" => [
        "logging" => [
          "results" => [
            [
              "severity" => "warning",
              "code" => "DBLOG_WITHOUT_SYSLOG",
              "message" => "Database logging enabled without syslog.",
              "details" => [
                "fix" => [
                  "solution" => ["Enable syslog module: <code>drush en syslog</code>"],
                  "note" => "Use external log management tools.",
                ],
              ],
            ],
          ],
          "status" => [
            "has_syslog" => FALSE,
            "has_dblog" => TRUE,
            "logs_to_database" => TRUE,
            "ignored" => FALSE,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent("logging", $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey("issues", $result);
    $this->assertSame([
      "solution" => ["filtered:Enable syslog module: <code>drush en syslog</code>"],
      "note" => "filtered:Use external log management tools.",
    ], $result["issues"][0]["description"]["#parts"]);
  }

  /**
   * Tests buildDatabaseSizeFile with warning range (50-90%).
   *
   * @covers ::buildDatabaseSizeFile
   */
  public function testBuildDatabaseSizeFileWarning(): void {
    $metrics = [
      'total_size' => 629145600,
      'total_mb' => 600,
      'total_tables' => 50,
    ];
    $databaseThreshold = 1000;

    $result = $this->invokeProtectedMethod(
      "buildDatabaseSizeFile",
      [$metrics, $databaseThreshold],
    );

    $this->assertArrayHasKey("results", $result);
    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(1, $result["summary"]["warnings"]);
    $this->assertEquals(60.0, $result["metrics"]["percentage"]);
  }

  /**
   * Tests buildTableSizesFile with warning range tables (80-100%).
   *
   * @covers ::buildTableSizesFile
   */
  public function testBuildTableSizesFileWithWarnings(): void {
    $tableData = [
      [
        'name' => 'warning_table',
        'size_mb' => 85,
        'size_display' => '85 MB',
        'rows' => 5000,
        'percentage_of_threshold' => 85.0,
        'has_primary_key' => TRUE,
      ],
    ];
    $tableThreshold = 100;

    $result = $this->invokeProtectedMethod(
      "buildTableSizesFile",
      [$tableData, $tableThreshold],
    );

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(1, $result["summary"]["warnings"]);
    $this->assertCount(1, $result["tables"]);
  }

  /**
   * Tests buildLoggingFile ignores dblog when configured.
   *
   * @covers ::buildLoggingFile
   */
  public function testBuildLoggingFileIgnoresDblog(): void {
    $loggingStatus = [
      'has_syslog' => FALSE,
      'has_dblog' => TRUE,
      'logs_to_database' => TRUE,
    ];
    $tableData = [
      [
        'name' => 'watchdog',
        'rows' => 5000,
        'size_display' => '5 MB',
        'size_mb' => 5,
      ],
    ];
    $ignoreDblog = TRUE;

    $result = $this->invokeProtectedMethod(
      "buildLoggingFile",
      [$loggingStatus, $tableData, $ignoreDblog],
    );

    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertTrue($result["status"]["ignored"]);
  }

  /**
   * Tests getCacheBackendSuccessMessage with various scenarios.
   *
   * @covers ::buildCacheBackendContent
   */
  public function testBuildCacheBackendContentIgnored(): void {
    $files = [
      'cache_backend' => [
        'results' => [],
        'status' => [
          'has_redis' => FALSE,
          'has_memcache' => FALSE,
          'has_external_cache' => FALSE,
          'total_cache_tables' => 0,
          'total_cache_size_mb' => 0,
          'ignored' => TRUE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildCacheBackendContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests getCacheConfigSuccessMessage with no cache tables.
   *
   * @covers ::buildCacheConfigContent
   */
  public function testBuildCacheConfigContentNoCacheTables(): void {
    $files = [
      'cache_config' => [
        'results' => [],
        'cache_tables' => [],
        'ignored' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests getCacheConfigSuccessMessage with ignored flag.
   *
   * @covers ::buildCacheConfigContent
   */
  public function testBuildCacheConfigContentIgnored(): void {
    $files = [
      'cache_config' => [
        'results' => [],
        'cache_tables' => [
          ['name' => 'cache_render'],
        ],
        'ignored' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests getLoggingSuccessMessage scenarios.
   *
   * @covers ::buildLoggingContent
   */
  public function testBuildLoggingContentIgnored(): void {
    $files = [
      'logging' => [
        'results' => [],
        'status' => [
          'has_syslog' => FALSE,
          'has_dblog' => TRUE,
          'logs_to_database' => TRUE,
          'ignored' => TRUE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildLoggingContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests getLoggingSuccessMessage with no dblog.
   *
   * @covers ::buildLoggingContent
   */
  public function testBuildLoggingContentNoDblog(): void {
    $files = [
      'logging' => [
        'results' => [],
        'status' => [
          'has_syslog' => FALSE,
          'has_dblog' => FALSE,
          'logs_to_database' => FALSE,
          'ignored' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildLoggingContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests buildCacheConfigFile with ChainedFast recommendation.
   *
   * @covers ::buildCacheConfigFile
   */
  public function testBuildCacheConfigFileWithChainedFastRecommendation(): void {
    $tableData = [];
    $cacheStatus = [
      'has_external_cache' => TRUE,
    ];
    $cacheAnalysis = [
      'bins_misconfigured' => [],
      'chainedfast_bins_in_db' => 2,
    ];
    $ignoreCacheBackend = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigFile",
      [$tableData, $cacheStatus, $cacheAnalysis, $ignoreCacheBackend],
    );

    $this->assertGreaterThanOrEqual(1, $result["summary"]["notices"]);
  }

  /**
   * Tests buildTableInventoryContent with empty tables.
   *
   * @covers ::buildTableInventoryContent
   */
  public function testBuildTableInventoryContentEmpty(): void {
    $files = [
      'table_inventory' => [
        'tables' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildTableInventoryContent",
      [$files],
    );

    $this->assertArrayHasKey("#markup", $result);
  }

  /**
   * Tests calculateTableFragmentation for unknown engines.
   *
   * @covers ::calculateTableFragmentation
   */
  public function testCalculateTableFragmentationOtherEngine(): void {
    $result = $this->invokeProtectedMethod(
      "calculateTableFragmentation",
      ["MEMORY", 10485760, 2097152, 5242880],
    );
    $this->assertGreaterThan(0, $result);
  }

  /**
   * Tests buildDatabaseSizeFile with zero threshold.
   *
   * @covers ::buildDatabaseSizeFile
   */
  public function testBuildDatabaseSizeFileZeroThreshold(): void {
    $metrics = [
      'total_size' => 10485760,
      'total_mb' => 10,
      'total_tables' => 5,
    ];
    $databaseThreshold = 0;

    $result = $this->invokeProtectedMethod(
      "buildDatabaseSizeFile",
      [$metrics, $databaseThreshold],
    );

    $this->assertEquals(0, $result["summary"]["errors"]);
    $this->assertEquals(0, $result["summary"]["warnings"]);
    $this->assertEquals(0, $result["metrics"]["percentage"]);
  }

  /**
   * Tests buildLoggingFile when watchdog table is not present.
   *
   * Exercises findWatchdogTable returning NULL and buildDblogWarningResult
   * with a NULL watchdogInfo parameter.
   *
   * @covers ::buildLoggingFile
   */
  public function testBuildLoggingFileWithDblogNoWatchdogTable(): void {
    $loggingStatus = [
      'has_syslog' => FALSE,
      'has_dblog' => TRUE,
      'logs_to_database' => TRUE,
    ];
    // No watchdog table in tableData.
    $tableData = [
      [
        'name' => 'node_field_data',
        'rows' => 1000,
        'size_display' => '10 MB',
        'size_mb' => 10,
      ],
    ];
    $ignoreDblog = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildLoggingFile",
      [$loggingStatus, $tableData, $ignoreDblog],
    );

    $this->assertGreaterThanOrEqual(1, $result["summary"]["warnings"]);
    // Status should show 0 watchdog rows since table not found.
    $this->assertEquals(0, $result["status"]["watchdog_rows"]);
    $this->assertEquals('N/A', $result["status"]["watchdog_size"]);
    $fix = $result["results"][0]["details"]["fix"];
    $this->assertCount(3, $fix["solution"]);
    $this->assertSame("Enable syslog module: <code>drush en syslog</code>", $fix["solution"][0]);
    $this->assertArrayHasKey("note", $fix);
  }

  /**
   * Tests buildCacheConfigFile with both misconfigured and chainedfast.
   *
   * Exercises collectCacheConfigWarnings with bins_misconfigured AND
   * chainedfast_bins_in_db simultaneously.
   *
   * @covers ::buildCacheConfigFile
   */
  public function testBuildCacheConfigFileMisconfiguredAndChainedFast(): void {
    $tableData = [];
    $cacheStatus = [
      'has_external_cache' => TRUE,
    ];
    $cacheAnalysis = [
      'bins_misconfigured' => ['cache_render', 'cache_entity'],
      'chainedfast_bins_in_db' => 3,
    ];
    $ignoreCacheBackend = FALSE;

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigFile",
      [$tableData, $cacheStatus, $cacheAnalysis, $ignoreCacheBackend],
    );

    // Should have both warnings (misconfigured) and notices (chainedfast).
    $this->assertGreaterThanOrEqual(1, $result["summary"]["warnings"]);
    $this->assertGreaterThanOrEqual(1, $result["summary"]["notices"]);
    $misconfigured = $result["results"][0]["details"]["fix"];
    $this->assertSame("Configure cache bins in settings.php:", $misconfigured["solution"]);
    $this->assertSame("\$settings['cache']['default'] = 'cache.backend.redis';", $misconfigured[0]["code"]);
    $chainedFast = $result["results"][1]["details"]["fix"];
    $this->assertSame("Use ChainedFastBackend for high-frequency bins:", $chainedFast["recommendation"]);
    $this->assertCount(3, explode("\n", $chainedFast[0]["code"]));
  }

  /**
   * Tests buildTableInventoryContent with a problematic table.
   *
   * Exercises buildTableInventoryRow with is_problematic=TRUE, triggering
   * itemName() call, and determineThresholdStatus/determineTableRowSeverity.
   *
   * @covers ::buildTableInventoryContent
   */
  public function testBuildTableInventoryContentWithProblematicTable(): void {
    // Set up additional mocks needed by buildTableInventoryRow.
    $this->componentBuilder->method("header")
      ->willReturnCallback(fn(string $label, ?string $align = 'left'): array => [
        'label' => $label,
        'align' => $align ?? 'left',
      ]);
    $this->componentBuilder->method("row")
      ->willReturnCallback(fn(array $cells, ?string $severity = NULL): array => [
        'cells' => $cells,
        'severity' => $severity,
      ]);
    $this->componentBuilder->method("cell")
      ->willReturnCallback(fn($content, array $options = []): array => [
        'content' => $content,
        'options' => $options,
      ]);
    $this->componentBuilder->method("itemName")
      ->willReturnCallback(fn(string $label, ?string $machine = NULL): string => $label . ($machine ? " ($machine)" : ''));
    $this->componentBuilder->method("icon")
      ->willReturnCallback(fn(string $type): string => $type === 'check' ? '✓' : '✗');
    $this->componentBuilder->method("table")
      ->willReturnCallback(fn(array $headers, array $rows, array $options = []): array => [
        '#type' => 'table',
        'headers' => $headers,
        'rows' => $rows,
      ]);

    $files = [
      'table_inventory' => [
        'tables' => [
          [
            'name' => 'cache_render',
            'rows' => 50000,
            'size_display' => '120 MB',
            'has_primary_key' => TRUE,
            'percentage_of_threshold' => 120.0,
            'fragmentation' => 0,
            'is_fragmented' => FALSE,
            'is_problematic' => TRUE,
            'problem_reason' => 'High-volume bin - Redis recommended',
            'is_deleted_field_table' => FALSE,
            'status' => 'error',
          ],
          [
            'name' => 'field_deleted_data_old',
            'rows' => 100,
            'size_display' => '2 MB',
            'has_primary_key' => FALSE,
            'percentage_of_threshold' => 2.0,
            'fragmentation' => 35.5,
            'is_fragmented' => TRUE,
            'is_problematic' => TRUE,
            'problem_reason' => 'Deleted field table',
            'is_deleted_field_table' => TRUE,
            'status' => 'warning',
          ],
          [
            'name' => 'normal_table',
            'rows' => 500,
            'size_display' => '5 MB',
            'has_primary_key' => TRUE,
            'percentage_of_threshold' => 85.0,
            'fragmentation' => 0,
            'is_fragmented' => FALSE,
            'is_problematic' => FALSE,
            'problem_reason' => '',
            'is_deleted_field_table' => FALSE,
            'status' => 'ok',
          ],
        ],
        'totals' => [
          'total_tables' => 3,
          'total_size_display' => '127 MB',
          'total_rows' => 50600,
        ],
        'thresholds' => [
          'table_size_mb' => 100,
          'database_size_mb' => 1000,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildTableInventoryContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCacheConfigContent with cache tables present (success path).
   *
   * Exercises getCacheConfigSuccessMessage with non-empty cache_tables
   * and no ignored flag, returning "All X cache bins correctly configured".
   *
   * @covers ::buildCacheConfigContent
   */
  public function testBuildCacheConfigContentWithCacheTables(): void {
    $files = [
      'cache_config' => [
        'results' => [],
        'cache_tables' => [
          ['name' => 'cache_form'],
          ['name' => 'cache_bootstrap'],
        ],
        'ignored' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildCacheConfigContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests getLoggingSuccessMessage default path (no flags set).
   *
   * Exercises the final return of getLoggingSuccessMessage: no syslog,
   * has dblog but not ignored, resulting in "optimal" message.
   *
   * @covers ::buildLoggingContent
   */
  public function testBuildLoggingContentOptimalDefault(): void {
    $files = [
      'logging' => [
        'results' => [],
        'status' => [
          'has_syslog' => FALSE,
          'has_dblog' => TRUE,
          'logs_to_database' => FALSE,
          'ignored' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildLoggingContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests analyze with fragmented tables.
   *
   * Exercises the fragmentation detection through full analyze() flow,
   * covering resolveTableProblemInfo fragmented branch.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithFragmentedTables(): void {
    $this->setUpDatabaseConfig([
      "table_size_threshold" => 100,
      "database_size_threshold" => 1000,
    ]);
    $this->moduleHandler->method("moduleExists")
      ->willReturn(FALSE);

    $this->database->method("getConnectionOptions")
      ->willReturn(["database" => "testdb"]);

    // Large InnoDB table with significant fragmentation.
    $mockRow = (object) [
      "name" => "node_field_data",
      "engine" => "InnoDB",
      "size" => 20971520,
      "data_length" => 15728640,
      "row_count" => 5000,
      "data_free" => 15728640,
      "has_primary_key" => 1,
    ];

    $this->database->method("query")
      ->willReturn([$mockRow]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $fragmentation = $result["_files"]["fragmentation"];
    $this->assertArrayHasKey("results", $fragmentation);
    $this->assertArrayHasKey("tables", $fragmentation);
  }

  /**
   * Tests buildCacheBackendContent no external cache, no ignored.
   *
   * Exercises getCacheBackendSuccessMessage default branch
   * (no external cache, not ignored).
   *
   * @covers ::buildCacheBackendContent
   */
  public function testBuildCacheBackendContentNoExternal(): void {
    $files = [
      'cache_backend' => [
        'results' => [],
        'status' => [
          'has_redis' => FALSE,
          'has_memcache' => FALSE,
          'has_external_cache' => FALSE,
          'total_cache_tables' => 0,
          'total_cache_size_mb' => 0,
          'ignored' => FALSE,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      "buildCacheBackendContent",
      [$files],
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey("message", $result);
  }

  /**
   * Tests that the dblog warning message is plain text, escaped only once.
   *
   * @covers ::buildDblogWarningResult
   */
  public function testDblogWarningMessageIsPlainText(): void {
    $item = $this->invokeProtectedMethod('buildDblogWarningResult', [
      ['rows' => 1234, 'size_display' => '1 <MB> & "more"'],
    ]);
    $this->assertSame(
      'Database logging (dblog) is enabled without syslog. Watchdog table has 1,234 rows (1 <MB> & "more").',
      $item['message']
    );
  }

}
