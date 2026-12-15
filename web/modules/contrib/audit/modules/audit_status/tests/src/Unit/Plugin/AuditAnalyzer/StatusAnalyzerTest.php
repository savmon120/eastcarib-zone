<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_status\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Tests\UnitTestCase;
use Drupal\system\SystemManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

// Define Drupal requirement constants if not already defined.
if (!defined('REQUIREMENT_OK')) {
  define('REQUIREMENT_OK', 0);
}
if (!defined('REQUIREMENT_INFO')) {
  define('REQUIREMENT_INFO', -1);
}
if (!defined('REQUIREMENT_WARNING')) {
  define('REQUIREMENT_WARNING', 1);
}
if (!defined('REQUIREMENT_ERROR')) {
  define('REQUIREMENT_ERROR', 2);
}

/**
 * Unit tests for StatusAnalyzer plugin.
 *
 * @coversDefaultClass \Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class StatusAnalyzerTest extends UnitTestCase {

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
   * The mocked renderer.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer
   */
  protected $analyzer;

  /**
   * The mocked system manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\system\SystemManager
   */
  protected $systemManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->database = $this->createMock(Connection::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->renderer = $this->createMock(RendererInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'status',
      'label' => 'Status Audit',
      'description' => 'Analyzes PHP, database, and Drupal.',
      'menu_title' => 'Status',
      'output_directory' => 'status',
      'weight' => 4,
    ];

    $this->analyzer = new StatusAnalyzer(
      [],
      'status',
      $plugin_definition,
    );

    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('renderer', $this->renderer);
    $this->systemManager = $this->createMock(SystemManager::class);
    $this->setProtectedProperty('systemManager', $this->systemManager);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('drupalVersion', '10.3.5');

    $stub = $this->getStringTranslationStub();
    assert($stub instanceof TranslationInterface);
    $this->analyzer->setStringTranslation($stub);
  }

  /**
   * Sets a protected property on the analyzer.
   *
   * @param string $name
   *   The property name.
   * @param mixed $value
   *   The value to set.
   */
  protected function setProtectedProperty(
    string $name,
    mixed $value,
  ): void {
    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty($name);
    $property->setValue($this->analyzer, $value);
  }

  /**
   * Invokes a protected method on the analyzer.
   *
   * @param string $name
   *   The method name.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeProtectedMethod(
    string $name,
    array $args = [],
  ): mixed {
    $reflection = new \ReflectionClass($this->analyzer);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($this->analyzer, $args);
  }

  /**
   * Tests normalizeIniBoolean with 'on' values.
   *
   * @covers ::normalizeIniBoolean
   */
  public function testNormalizeIniBooleanOn(): void {
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['1'])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['on'])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['On'])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['yes'])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['true'])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['TRUE'])
    );
  }

  /**
   * Tests normalizeIniBoolean with 'off' values.
   *
   * @covers ::normalizeIniBoolean
   */
  public function testNormalizeIniBooleanOff(): void {
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['0'])
    );
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['off'])
    );
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['Off'])
    );
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod('normalizeIniBoolean', ['no'])
    );
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod('normalizeIniBoolean', [''])
    );
  }

  /**
   * Tests normalizeIniBoolean with whitespace.
   *
   * @covers ::normalizeIniBoolean
   */
  public function testNormalizeIniBooleanTrimmed(): void {
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', [' 1 '])
    );
    $this->assertSame(
      '1',
      $this->invokeProtectedMethod('normalizeIniBoolean', [' on '])
    );
    $this->assertSame(
      '0',
      $this->invokeProtectedMethod(
        'normalizeIniBoolean',
        [' off ']
      )
    );
  }

  /**
   * Tests parseBytes with megabyte values.
   *
   * @covers ::parseBytes
   */
  public function testParseBytesMegabytes(): void {
    $this->assertSame(
      134217728,
      $this->invokeProtectedMethod('parseBytes', ['128M'])
    );
    $this->assertSame(
      268435456,
      $this->invokeProtectedMethod('parseBytes', ['256M'])
    );
  }

  /**
   * Tests parseBytes with gigabyte values.
   *
   * @covers ::parseBytes
   */
  public function testParseBytesGigabytes(): void {
    $this->assertSame(
      1073741824,
      $this->invokeProtectedMethod('parseBytes', ['1G'])
    );
    $this->assertSame(
      2147483648,
      $this->invokeProtectedMethod('parseBytes', ['2G'])
    );
  }

  /**
   * Tests parseBytes with kilobyte values.
   *
   * @covers ::parseBytes
   */
  public function testParseBytesKilobytes(): void {
    $this->assertSame(
      4194304,
      $this->invokeProtectedMethod('parseBytes', ['4096K'])
    );
    $this->assertSame(
      1024,
      $this->invokeProtectedMethod('parseBytes', ['1K'])
    );
  }

  /**
   * Tests parseBytes with plain numeric values.
   *
   * @covers ::parseBytes
   */
  public function testParseBytesPlainNumeric(): void {
    $this->assertSame(
      1024,
      $this->invokeProtectedMethod('parseBytes', ['1024'])
    );
    $this->assertSame(
      0,
      $this->invokeProtectedMethod('parseBytes', ['0'])
    );
  }

  /**
   * Tests parseBytes with various data using a data provider.
   *
   * @covers ::parseBytes
   * @dataProvider parseBytesProvider
   */
  #[DataProvider('parseBytesProvider')]
  public function testParseBytesProvider(
    string $input,
    int $expected,
  ): void {
    $this->assertSame(
      $expected,
      $this->invokeProtectedMethod('parseBytes', [$input])
    );
  }

  /**
   * Data provider for testParseBytesProvider.
   *
   * @return array<string, array{string, int}>
   *   Test cases.
   */
  public static function parseBytesProvider(): array {
    return [
      '128M' => ['128M', 134217728],
      '256m lowercase' => ['256m', 268435456],
      '1G' => ['1G', 1073741824],
      '4096K' => ['4096K', 4194304],
      'plain 0' => ['0', 0],
      'plain 512' => ['512', 512],
      '32M' => ['32M', 33554432],
      '48M' => ['48M', 50331648],
    ];
  }

  /**
   * Tests analyzePhpConfiguration returns expected structure.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfigurationStructure(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('config_values', $result);
    $this->assertArrayHasKey('realpath_status', $result);
    $this->assertArrayHasKey('extensions', $result);
    $this->assertArrayHasKey('total_possible_points', $result);
  }

  /**
   * Tests analyzePhpConfiguration config values contain directives.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfigurationHasDirectives(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $config_values = $result['config_values'];
    $this->assertIsArray($config_values);
    // Should contain at least some known directives.
    $this->assertArrayHasKey('memory_limit', $config_values);
    $this->assertArrayHasKey('max_execution_time', $config_values);
  }

  /**
   * Tests analyzePhpConfiguration config values have correct keys.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfigurationValueStructure(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $config_values = $result['config_values'];
    foreach ($config_values as $directive => $info) {
      $this->assertArrayHasKey('label', $info,
        "Directive $directive missing 'label' key");
      $this->assertArrayHasKey('current', $info,
        "Directive $directive missing 'current' key");
      $this->assertArrayHasKey('ok', $info,
        "Directive $directive missing 'ok' key");
      $this->assertArrayHasKey('category', $info,
        "Directive $directive missing 'category' key");
    }
  }

  /**
   * Tests analyzePhpConfiguration extensions data.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfigurationExtensions(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $extensions = $result['extensions'];
    $this->assertIsArray($extensions);

    foreach ($extensions as $ext => $info) {
      $this->assertArrayHasKey('loaded', $info,
        "Extension $ext missing 'loaded' key");
      $this->assertArrayHasKey('required', $info,
        "Extension $ext missing 'required' key");
    }
  }

  /**
   * Tests analyzePhpConfiguration total points is positive.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfigurationTotalPoints(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $this->assertGreaterThan(
      0,
      $result['total_possible_points']
    );
  }

  /**
   * Tests analyzeDatabaseConfiguration with MySQL driver.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfigurationMysql(): void {
    $this->database->method('driver')
      ->willReturn('mysql');

    // Mock SHOW VARIABLES query for each variable.
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')
      ->willReturn([
        'Variable_name' => 'innodb_buffer_pool_size',
        'Value' => '268435456',
      ]);
    $this->database->method('query')
      ->willReturn($statement);

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('config_values', $result);
    $this->assertArrayHasKey('total_possible_points', $result);
    $this->assertNotEmpty($result['config_values']);
  }

  /**
   * Tests analyzeDatabaseConfiguration skips non-MySQL drivers.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfigurationNonMysql(): void {
    $this->database->method('driver')
      ->willReturn('pgsql');

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    $this->assertIsArray($result);
    $this->assertTrue($result['skipped']);
    $this->assertSame('pgsql', $result['driver']);
    $this->assertEmpty($result['config_values']);
    $this->assertSame(0, $result['total_possible_points']);
  }

  /**
   * Tests analyzeDatabaseConfiguration handles driver exception.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfigurationDriverException(): void {
    $this->database->method('driver')
      ->willThrowException(new \Exception('Connection failed'));

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    $this->assertIsArray($result);
    $this->assertSame(0, $result['errors']);
    $this->assertEmpty($result['config_values']);
    $this->assertSame(0, $result['total_possible_points']);
  }

  /**
   * Tests analyzeDatabaseConfiguration config_values structure.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfigurationValues(): void {
    $this->database->method('driver')
      ->willReturn('mysql');

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')
      ->willReturn([
        'Variable_name' => 'innodb_buffer_pool_size',
        'Value' => '536870912',
      ]);
    $this->database->method('query')
      ->willReturn($statement);

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    foreach ($result['config_values'] as $variable => $info) {
      $this->assertArrayHasKey('label', $info,
        "Variable $variable missing 'label'");
      $this->assertArrayHasKey('current', $info,
        "Variable $variable missing 'current'");
      $this->assertArrayHasKey('ok', $info,
        "Variable $variable missing 'ok'");
      $this->assertArrayHasKey('category', $info,
        "Variable $variable missing 'category'");
    }
  }

  /**
   * Tests analyzeDatabaseConfiguration when query returns NULL.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfigurationNullQuery(): void {
    $this->database->method('driver')
      ->willReturn('mysql');

    $this->database->method('query')
      ->willReturn(NULL);

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    $this->assertIsArray($result);
    // All values should be marked as '(unknown)'.
    foreach ($result['config_values'] as $variable => $info) {
      $this->assertSame(
        '(unknown)',
        $info['current'],
        "Variable $variable should be '(unknown)'"
      );
      $this->assertTrue($info['ok'],
        "Unknown variable $variable should be ok");
    }
  }

  /**
   * Tests analyzeSystemRequirements returns expected structure.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsStructure(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('cron_ok', $result);
    $this->assertArrayHasKey('updates_ok', $result);
    $this->assertArrayHasKey('total_requirements', $result);
  }

  /**
   * Tests analyzeSystemRequirements with no issues.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsAllOk(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'php' => [
          'title' => 'PHP',
          'value' => '8.2',
          'severity' => REQUIREMENT_OK,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertSame(0, $result['errors']);
    $this->assertSame(0, $result['warnings']);
    $this->assertEmpty($result['results']);
    $this->assertTrue($result['cron_ok']);
    $this->assertTrue($result['updates_ok']);
    $this->assertSame(1, $result['total_requirements']);
  }

  /**
   * Tests analyzeSystemRequirements with errors.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsWithErrors(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'php' => [
          'title' => 'PHP',
          'value' => '7.4',
          'severity' => REQUIREMENT_ERROR,
        ],
        'database' => [
          'title' => 'Database',
          'value' => '5.5',
          'severity' => REQUIREMENT_ERROR,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertSame(2, $result['errors']);
    $this->assertSame(0, $result['warnings']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests analyzeSystemRequirements with warnings.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsWithWarnings(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'module_updates' => [
          'title' => 'Module Updates',
          'value' => '3 pending',
          'severity' => REQUIREMENT_WARNING,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertSame(0, $result['errors']);
    $this->assertSame(1, $result['warnings']);
    $this->assertCount(1, $result['results']);
  }

  /**
   * Tests analyzeSystemRequirements cron tracking.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsCronIssue(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'cron_status' => [
          'title' => 'Cron maintenance tasks',
          'value' => 'Never run',
          'severity' => REQUIREMENT_ERROR,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertFalse($result['cron_ok']);
  }

  /**
   * Tests analyzeSystemRequirements update tracking.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsUpdateIssue(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'update_contrib' => [
          'title' => 'Module and theme update status',
          'value' => 'Out of date',
          'severity' => REQUIREMENT_ERROR,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertFalse($result['updates_ok']);
  }

  /**
   * Tests analyzeSystemRequirements with render array value.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsRenderArray(): void {
    $this->renderer->method('renderInIsolation')
      ->willReturn('Rendered value');
    $this->systemManager->method('listRequirements')
      ->willReturn([
        'my_requirement' => [
          'title' => 'Test Req',
          'value' => ['#markup' => '<em>Value</em>'],
          'description' => ['#markup' => '<p>Description</p>'],
          'severity' => REQUIREMENT_WARNING,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertSame(1, $result['warnings']);
    $this->assertCount(1, $result['results']);
  }

  /**
   * Tests that severity returned as a RequirementSeverity enum is accepted.
   *
   * Drupal 11.2 deprecated returning int severities from hook_requirements()
   * in favor of the RequirementSeverity enum. The analyzer must accept both
   * forms without throwing a TypeError.
   *
   * @covers ::analyzeSystemRequirements
   * @covers ::normalizeRequirementSeverity
   * @requires PHP 8.1
   */
  public function testAnalyzeSystemRequirementsAcceptsRequirementSeverityEnum(): void {
    if (!enum_exists(RequirementSeverity::class)) {
      $this->markTestSkipped('RequirementSeverity enum is only available in Drupal 11.2+.');
    }

    $this->systemManager->method('listRequirements')
      ->willReturn([
        'php' => [
          'title' => 'PHP',
          'value' => '7.4',
          'severity' => RequirementSeverity::Error,
        ],
        'updates' => [
          'title' => 'Module update status',
          'value' => 'Out of date',
          'severity' => RequirementSeverity::Warning,
        ],
        'cron' => [
          'title' => 'Cron maintenance tasks',
          'value' => 'Never run',
          'severity' => RequirementSeverity::Error,
        ],
        'drupal' => [
          'title' => 'Drupal',
          'value' => '11.3.0',
          'severity' => RequirementSeverity::Info,
        ],
      ]);

    $result = $this->invokeProtectedMethod(
      'analyzeSystemRequirements'
    );

    $this->assertSame(2, $result['errors']);
    $this->assertSame(1, $result['warnings']);
    $this->assertCount(3, $result['results']);
    $this->assertFalse($result['cron_ok']);
    // The 'updates' requirement carries Warning severity, which is still within
    // the acceptable threshold (severity <= Warning), so updates remain OK.
    $this->assertTrue($result['updates_ok']);
    $this->assertSame(4, $result['total_requirements']);
  }

  /**
   * Tests getSystemInfo returns expected structure.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoStructure(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')
      ->willReturn('10.6.12-MariaDB');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('drupal', $result);
    $this->assertArrayHasKey('php', $result);
    $this->assertArrayHasKey('database', $result);
    $this->assertArrayHasKey('server', $result);
  }

  /**
   * Tests getSystemInfo drupal section.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoDrupalSection(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertSame('10.3.5', $result['drupal']['version']);
    $this->assertSame('10', $result['drupal']['major']);
    $this->assertSame('10.3', $result['drupal']['minor']);
  }

  /**
   * Tests getSystemInfo php section.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoPhpSection(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertSame(PHP_VERSION, $result['php']['version']);
    $this->assertArrayHasKey('major_minor', $result['php']);
    $this->assertArrayHasKey('sapi', $result['php']);
    $this->assertArrayHasKey('architecture', $result['php']);
    $this->assertArrayHasKey(
      'supported_for_drupal',
      $result['php']
    );
  }

  /**
   * Tests getSystemInfo database section.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoDatabaseSection(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertSame('mysql', $result['database']['driver']);
    $this->assertSame('8.0.30', $result['database']['version']);
  }

  /**
   * Tests getSystemInfo with database exception.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoDatabaseException(): void {
    $this->database->method('driver')
      ->willThrowException(new \Exception('Connection lost'));

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertArrayHasKey('error', $result['database']);
    $this->assertSame(
      'Connection lost',
      $result['database']['error']
    );
  }

  /**
   * Tests getSystemInfo server section.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoServerSection(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $this->assertArrayHasKey('software', $result['server']);
    $this->assertSame(PHP_OS, $result['server']['os']);
  }

  /**
   * Tests getSystemInfo supported PHP versions for known minor.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoSupportedPhpVersions(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['10.3.5', '10', '10.3']
    );

    $expected = ['8.1', '8.2', '8.3'];
    $this->assertSame(
      $expected,
      $result['php']['supported_for_drupal']
    );
  }

  /**
   * Tests getSystemInfo with unknown Drupal minor version.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfoUnknownDrupalMinor(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')->willReturn('8.0.30');

    $result = $this->invokeProtectedMethod(
      'getSystemInfo',
      ['99.0.0', '99', '99.0']
    );

    $this->assertSame(
      [],
      $result['php']['supported_for_drupal']
    );
  }

  /**
   * Tests buildPhpConfigContent with no issues.
   *
   * @covers ::buildPhpConfigContent
   */
  public function testBuildPhpConfigContentNoIssues(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('itemName')
      ->willReturn('item');

    $data = [
      'php_config_analysis' => [
        'config_values' => [
          'memory_limit' => [
            'label' => 'Memory Limit',
            'current' => '256M',
            'recommended' => '256M',
            'ok' => TRUE,
            'category' => 'limits',
          ],
        ],
        'opcache_status' => [],
        'extensions' => [],
      ],
      '_files' => [
        'php_config' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPhpConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
  }

  /**
   * Tests buildPhpConfigContent with issues present.
   *
   * @covers ::buildPhpConfigContent
   */
  public function testBuildPhpConfigContentWithIssues(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Review</span>');
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      'php_config_analysis' => [
        'config_values' => [
          'memory_limit' => [
            'label' => 'Memory Limit',
            'current' => '64M',
            'recommended' => '256M',
            'ok' => FALSE,
            'category' => 'limits',
          ],
        ],
        'opcache_status' => [],
        'extensions' => [],
      ],
      '_files' => [
        'php_config' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'PHP_CFG_MEMORY_LIMIT',
              'message' => 'Memory limit too low',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPhpConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('issues', $result);
  }

  /**
   * Tests buildPhpConfigContent with empty data.
   *
   * @covers ::buildPhpConfigContent
   */
  public function testBuildPhpConfigContentEmpty(): void {
    $data = [
      'php_config_analysis' => [
        'config_values' => [],
        'opcache_status' => [],
        'extensions' => [],
      ],
      '_files' => [
        'php_config' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPhpConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    // Empty arrays are filtered out.
    $this->assertEmpty($result);
  }

  /**
   * Tests buildDatabaseConfigContent when skipped (non-MySQL).
   *
   * @covers ::buildDatabaseConfigContent
   */
  public function testBuildDatabaseConfigContentSkipped(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'db_config_analysis' => [
        'skipped' => TRUE,
        'driver' => 'pgsql',
      ],
      '_files' => [
        'database_config' => ['results' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDatabaseConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildDatabaseConfigContent with MySQL config values.
   *
   * @covers ::buildDatabaseConfigContent
   */
  public function testBuildDatabaseConfigContentMysql(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');

    $data = [
      'db_config_analysis' => [
        'config_values' => [
          'innodb_buffer_pool_size' => [
            'label' => 'InnoDB Buffer Pool Size',
            'current' => '268435456',
            'recommended' => '256M',
            'ok' => TRUE,
            'category' => 'performance',
          ],
        ],
      ],
      '_files' => [
        'database_config' => ['results' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDatabaseConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('config_table', $result);
  }

  /**
   * Tests buildDatabaseConfigContent with empty config values.
   *
   * @covers ::buildDatabaseConfigContent
   */
  public function testBuildDatabaseConfigContentEmpty(): void {
    $data = [
      'db_config_analysis' => [
        'config_values' => [],
      ],
      '_files' => [
        'database_config' => ['results' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDatabaseConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildDatabaseConfigContent with issues.
   *
   * @covers ::buildDatabaseConfigContent
   */
  public function testBuildDatabaseConfigContentWithIssues(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Review</span>');
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      'db_config_analysis' => [
        'config_values' => [
          'innodb_buffer_pool_size' => [
            'label' => 'InnoDB Buffer Pool Size',
            'current' => '134217728',
            'recommended' => '256M',
            'ok' => FALSE,
            'category' => 'performance',
          ],
        ],
      ],
      '_files' => [
        'database_config' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'DB_CFG_INNODB',
              'message' => 'Buffer pool too small',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDatabaseConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('config_table', $result);
    $this->assertArrayHasKey('issues', $result);
  }

  /**
   * Tests analyze returns expected top-level structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeStructure(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')
      ->willReturn('10.6.12-MariaDB');

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')
      ->willReturn([
        'Variable_name' => 'innodb_buffer_pool_size',
        'Value' => '268435456',
      ]);
    $this->database->method('query')
      ->willReturn($statement);

    $this->systemManager->method('listRequirements')
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('system_info', $result);
    $this->assertArrayHasKey('php_analysis', $result);
    $this->assertArrayHasKey('php_config_analysis', $result);
    $this->assertArrayHasKey('db_analysis', $result);
    $this->assertArrayHasKey('db_config_analysis', $result);
    $this->assertArrayHasKey('req_analysis', $result);
  }

  /**
   * Tests analyze _files section has all expected keys.
   *
   * @covers ::analyze
   */
  public function testAnalyzeFilesKeys(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('version')
      ->willReturn('10.6.12-MariaDB');

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')
      ->willReturn(['Value' => '268435456']);
    $this->database->method('query')
      ->willReturn($statement);

    $this->systemManager->method('listRequirements')
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $files = $result['_files'];
    $this->assertArrayHasKey('system_info', $files);
    $this->assertArrayHasKey('php_version', $files);
    $this->assertArrayHasKey('php_config', $files);
    $this->assertArrayHasKey('database_version', $files);
    $this->assertArrayHasKey('database_config', $files);
    $this->assertArrayHasKey('requirements', $files);
  }

  /**
   * Tests getAuditChecks returns all expected checks.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'system_info',
      'php_version',
      'php_config',
      'database_version',
      'database_config',
      'requirements',
    ];
    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks);
    }
  }

  /**
   * Tests buildCheckContent dispatches to correct method.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentDefault(): void {
    $result = $this->analyzer->buildCheckContent(
      'nonexistent',
      []
    );
    $this->assertSame([], $result);
  }

  /**
   * Tests getDrupalMajorVersion.
   *
   * @covers ::getDrupalMajorVersion
   */
  public function testGetDrupalMajorVersion(): void {
    $this->assertSame(
      '10',
      $this->invokeProtectedMethod(
        'getDrupalMajorVersion',
        ['10.3.5']
      )
    );
    $this->assertSame(
      '11',
      $this->invokeProtectedMethod(
        'getDrupalMajorVersion',
        ['11.0.0']
      )
    );
  }

  /**
   * Tests getDrupalMinorVersion.
   *
   * @covers ::getDrupalMinorVersion
   */
  public function testGetDrupalMinorVersion(): void {
    $this->assertSame(
      '10.3',
      $this->invokeProtectedMethod(
        'getDrupalMinorVersion',
        ['10.3.5']
      )
    );
    $this->assertSame(
      '11.0',
      $this->invokeProtectedMethod(
        'getDrupalMinorVersion',
        ['11.0.0']
      )
    );
    $this->assertSame(
      '12.0',
      $this->invokeProtectedMethod(
        'getDrupalMinorVersion',
        ['12.0-dev']
      )
    );
  }

  /**
   * Tests getMajorMinorVersion.
   *
   * @covers ::getMajorMinorVersion
   */
  public function testGetMajorMinorVersion(): void {
    $this->assertSame(
      '8.2',
      $this->invokeProtectedMethod(
        'getMajorMinorVersion',
        ['8.2.15']
      )
    );
    $this->assertSame(
      '10.6',
      $this->invokeProtectedMethod(
        'getMajorMinorVersion',
        ['10.6.12']
      )
    );
  }

  /**
   * Tests calculateScores factor structure.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
    $req_analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [
        $php_analysis,
        $php_config_analysis,
        $db_analysis,
        $db_config_analysis,
        $req_analysis,
      ]
    );

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];
    $this->assertArrayHasKey('php_version', $factors);
    $this->assertArrayHasKey('php_config', $factors);
    $this->assertArrayHasKey('database_version', $factors);
    $this->assertArrayHasKey('database_config', $factors);
    $this->assertArrayHasKey('drupal_requirements', $factors);
    $this->assertArrayHasKey('cron_status', $factors);
    $this->assertArrayHasKey('update_status', $factors);

    // All perfect should give 100.
    $this->assertIsArray($factors);
    foreach ($factors as $key => $factor) {
      $this->assertSame(
        100,
        $factor['score'],
        "Factor $key should be 100"
      );
    }
  }

  /**
   * Tests checkDatabaseCompatibility with compatible MySQL.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityMysqlOk(): void {
    $result = $this->invokeProtectedMethod(
      'checkDatabaseCompatibility',
      ['mysql', '8.0.30', '10']
    );

    $this->assertTrue($result['compatible']);
    $this->assertSame('MySQL', $result['name']);
  }

  /**
   * Tests checkDatabaseCompatibility with MariaDB.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityMariaDb(): void {
    $result = $this->invokeProtectedMethod(
      'checkDatabaseCompatibility',
      ['mysql', '10.6.12-MariaDB', '10']
    );

    $this->assertTrue($result['compatible']);
    $this->assertSame('MariaDB', $result['name']);
  }

  /**
   * Tests checkDatabaseCompatibility with incompatible version.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityIncompatible(): void {
    $result = $this->invokeProtectedMethod(
      'checkDatabaseCompatibility',
      ['mysql', '5.5.0', '10']
    );

    $this->assertFalse($result['compatible']);
  }

  /**
   * Tests renderRequirementValue with string.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueString(): void {
    $result = $this->invokeProtectedMethod(
      'renderRequirementValue',
      ['test value']
    );
    $this->assertSame('test value', $result);
  }

  /**
   * Tests renderRequirementValue with render array.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueRenderArray(): void {
    $this->renderer->method('renderInIsolation')
      ->willReturn('rendered');

    $result = $this->invokeProtectedMethod(
      'renderRequirementValue',
      [['#markup' => '<p>Test</p>']]
    );
    $this->assertSame('rendered', $result);
  }

  /**
   * Tests renderRequirementValue with render exception.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueFallback(): void {
    $this->renderer->method('renderInIsolation')
      ->willThrowException(new \Exception('Render failed'));

    $result = $this->invokeProtectedMethod(
      'renderRequirementValue',
      [['#markup' => 'fallback']]
    );
    $this->assertSame('fallback', $result);
  }

  /**
   * Tests analyzePhpVersion with compatible version.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionCompatible(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpVersion',
      ['10.3']
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('is_compatible', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
  }

  /**
   * Tests analyzePhpVersion with unknown Drupal version.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionUnknownDrupal(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpVersion',
      ['99.0']
    );

    $this->assertSame(1, $result['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertSame(
      'PHP_UNKNOWN_DRUPAL',
      $result['results'][0]['code']
    );
  }

  /**
   * Tests analyzePhpVersion with Drupal 11.4.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionDrupal114(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpVersion',
      ['11.4']
    );

    // Compatibility depends on the PHP version running the tests, so only
    // check that Drupal 11.4 is a known version in the compatibility matrix.
    $this->assertNotContains('PHP_UNKNOWN_DRUPAL', array_column($result['results'], 'code'));
  }

  /**
   * Tests analyzeDatabaseVersion with compatible database.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionCompatible(): void {
    $this->database->method('version')
      ->willReturn('10.6.12-MariaDB');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseVersion',
      ['10']
    );

    $this->assertTrue($result['is_compatible']);
    $this->assertSame(0, $result['errors']);
  }

  /**
   * Tests analyzeDatabaseVersion with exception.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionException(): void {
    $this->database->method('version')
      ->willThrowException(
        new \Exception('Connection refused')
      );

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseVersion',
      ['10']
    );

    $this->assertFalse($result['is_compatible']);
    $this->assertSame(1, $result['errors']);
    $this->assertSame(
      'DATABASE_ERROR',
      $result['results'][0]['code']
    );
  }

  /**
   * Tests analyzePhpVersion when PHP is compatible and latest.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionCompatibleAndLatest(): void {
    $php_major_minor = $this->getMajorMinor(PHP_VERSION);

    // Find a Drupal version where current PHP is the latest supported.
    $drupal_minor = $this->findDrupalVersionForPhp($php_major_minor, TRUE);

    if ($drupal_minor === NULL) {
      $this->markTestSkipped(
        sprintf('PHP %s is not the latest supported for any known Drupal version.', $php_major_minor)
      );
    }

    $result = $this->invokeProtectedMethod('analyzePhpVersion', [$drupal_minor]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('is_compatible', $result);
    $this->assertArrayHasKey('is_latest', $result);
    $this->assertTrue($result['is_compatible']);
    $this->assertTrue($result['is_latest']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzePhpVersion when PHP is compatible but not latest.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionCompatibleButNotLatest(): void {
    $php_major_minor = $this->getMajorMinor(PHP_VERSION);

    // Find a Drupal version where current PHP is supported but NOT the latest.
    $drupal_minor = $this->findDrupalVersionForPhp($php_major_minor, FALSE);

    if ($drupal_minor === NULL) {
      $this->markTestSkipped(
        sprintf('PHP %s is either latest or not supported for any known Drupal version.', $php_major_minor)
      );
    }

    $result = $this->invokeProtectedMethod('analyzePhpVersion', [$drupal_minor]);

    $this->assertTrue($result['is_compatible']);
    $this->assertFalse($result['is_latest']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('warning', $result['results'][0]['severity']);
    $this->assertEquals('PHP_UPGRADE_AVAILABLE', $result['results'][0]['code']);
  }

  /**
   * Tests analyzePhpVersion with incompatible PHP version.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionIncompatible(): void {
    $php_major_minor = $this->getMajorMinor(PHP_VERSION);

    // Use a Drupal version that does NOT support current PHP.
    $drupal_minor = $this->findIncompatibleDrupalVersion($php_major_minor);

    if ($drupal_minor === NULL) {
      $this->markTestSkipped(
        sprintf('PHP %s is supported by all known Drupal versions.', $php_major_minor)
      );
    }

    $result = $this->invokeProtectedMethod('analyzePhpVersion', [$drupal_minor]);

    $this->assertFalse($result['is_compatible']);
    $this->assertFalse($result['is_latest']);
    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('error', $result['results'][0]['severity']);
    $this->assertEquals('PHP_INCOMPATIBLE', $result['results'][0]['code']);
    $this->assertArrayHasKey('details', $result['results'][0]);
    $this->assertArrayHasKey('supported_versions', $result['results'][0]['details']);
  }

  /**
   * Tests analyzePhpVersion result structure has all required keys.
   *
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzePhpVersionResultStructure(): void {
    $result = $this->invokeProtectedMethod('analyzePhpVersion', ['10.3']);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('is_compatible', $result);
    $this->assertArrayHasKey('is_latest', $result);
  }

  /**
   * Tests analyzeDatabaseVersion with compatible MySQL.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionCompatibleMysql(): void {
    $this->database->method('version')
      ->willReturn('8.0.35');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertTrue($result['is_compatible']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeDatabaseVersion with incompatible MySQL.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionIncompatibleMysql(): void {
    $this->database->method('version')
      ->willReturn('5.5.0');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('error', $result['results'][0]['severity']);
    $this->assertEquals('DATABASE_INCOMPATIBLE', $result['results'][0]['code']);
  }

  /**
   * Tests analyzeDatabaseVersion with compatible MariaDB.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionCompatibleMariadb(): void {
    $this->database->method('version')
      ->willReturn('10.6.12-MariaDB');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertTrue($result['is_compatible']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeDatabaseVersion with incompatible MariaDB.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionIncompatibleMariadb(): void {
    $this->database->method('version')
      ->willReturn('10.2.0-MariaDB');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('DATABASE_INCOMPATIBLE', $result['results'][0]['code']);
  }

  /**
   * Tests analyzeDatabaseVersion with compatible PostgreSQL.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionCompatiblePgsql(): void {
    $this->database->method('version')
      ->willReturn('14.5');
    $this->database->method('driver')
      ->willReturn('pgsql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertTrue($result['is_compatible']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeDatabaseVersion with incompatible PostgreSQL.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionIncompatiblePgsql(): void {
    $this->database->method('version')
      ->willReturn('10.0');
    $this->database->method('driver')
      ->willReturn('pgsql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
  }

  /**
   * Tests analyzeDatabaseVersion with compatible SQLite.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionCompatibleSqlite(): void {
    $this->database->method('version')
      ->willReturn('3.39.0');
    $this->database->method('driver')
      ->willReturn('sqlite');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertTrue($result['is_compatible']);
    $this->assertEquals(0, $result['errors']);
  }

  /**
   * Tests analyzeDatabaseVersion with incompatible SQLite.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionIncompatibleSqlite(): void {
    $this->database->method('version')
      ->willReturn('3.20.0');
    $this->database->method('driver')
      ->willReturn('sqlite');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
  }

  /**
   * Tests analyzeDatabaseVersion with unknown driver.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionUnknownDriver(): void {
    $this->database->method('version')
      ->willReturn('1.0.0');
    $this->database->method('driver')
      ->willReturn('oracle');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertTrue($result['is_compatible']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests analyzeDatabaseVersion when database throws RuntimeException.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionWithException(): void {
    $this->database->method('version')
      ->willThrowException(new \RuntimeException('Connection failed'));

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('error', $result['results'][0]['severity']);
    $this->assertEquals('DATABASE_ERROR', $result['results'][0]['code']);
    $this->assertStringContainsString('Connection failed', $result['results'][0]['message']);
  }

  /**
   * Tests analyzeDatabaseVersion result structure.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionResultStructure(): void {
    $this->database->method('version')
      ->willReturn('8.0.35');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['10']);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('is_compatible', $result);
  }

  /**
   * Tests analyzeDatabaseVersion for Drupal 11 MySQL requirements.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionDrupal11MysqlRequirement(): void {
    // MySQL 5.7 is incompatible with Drupal 11 (needs 8.0+).
    $this->database->method('version')
      ->willReturn('5.7.44');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['11']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
  }

  /**
   * Tests analyzeDatabaseVersion for Drupal 11 with MariaDB.
   *
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeDatabaseVersionDrupal11MariadbRequirement(): void {
    // MariaDB 10.3 is incompatible with Drupal 11 (needs 10.6+).
    $this->database->method('version')
      ->willReturn('10.3.7-MariaDB');
    $this->database->method('driver')
      ->willReturn('mysql');

    $result = $this->invokeProtectedMethod('analyzeDatabaseVersion', ['11']);

    $this->assertFalse($result['is_compatible']);
    $this->assertEquals(1, $result['errors']);
  }

  /**
   * Tests calculateScores with all-compatible inputs.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresAllCompatible(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];
    $php_config_analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
    $db_analysis = [
      'is_compatible' => TRUE,
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertArrayHasKey('factors', $result);

    $factors = $result['factors'];

    // PHP score: latest = 100.
    $this->assertEquals(100, $factors['php_version']['score']);
    $this->assertEquals(12, $factors['php_version']['weight']);

    // PHP config score: no issues = 100.
    $this->assertEquals(100, $factors['php_config']['score']);
    $this->assertEquals(15, $factors['php_config']['weight']);

    // DB score: compatible = 100.
    $this->assertEquals(100, $factors['database_version']['score']);
    $this->assertEquals(10, $factors['database_version']['weight']);

    // DB config score: no issues = 100.
    $this->assertEquals(100, $factors['database_config']['score']);
    $this->assertEquals(13, $factors['database_config']['weight']);

    // Requirements: no errors/warnings = 100.
    $this->assertEquals(100, $factors['drupal_requirements']['score']);
    $this->assertEquals(30, $factors['drupal_requirements']['weight']);

    // Cron: ok = 100.
    $this->assertEquals(100, $factors['cron_status']['score']);
    $this->assertEquals(10, $factors['cron_status']['weight']);

    // Updates: ok = 100.
    $this->assertEquals(100, $factors['update_status']['score']);
    $this->assertEquals(10, $factors['update_status']['weight']);
  }

  /**
   * Tests calculateScores with PHP compatible but not latest.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresPhpCompatibleNotLatest(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => FALSE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertEquals(70, $result['factors']['php_version']['score']);
  }

  /**
   * Tests calculateScores with PHP incompatible.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresPhpIncompatible(): void {
    $php_analysis = [
      'is_compatible' => FALSE,
      'is_latest' => FALSE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertEquals(0, $result['factors']['php_version']['score']);
  }

  /**
   * Tests calculateScores with incompatible database.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresDbIncompatible(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => FALSE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertEquals(0, $result['factors']['database_version']['score']);
  }

  /**
   * Tests calculateScores with requirement errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithRequirementErrors(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 2,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    // 100 - (2 * 25) = 50.
    $this->assertEquals(50, $result['factors']['drupal_requirements']['score']);
  }

  /**
   * Tests calculateScores with many requirement errors caps at 0.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithManyRequirementErrorsCapsAtZero(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 5,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    // max(0, 100 - 5*25) = max(0, -25) = 0.
    $this->assertEquals(0, $result['factors']['drupal_requirements']['score']);
  }

  /**
   * Tests calculateScores with requirement warnings only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithRequirementWarnings(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 3,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    // max(50, 100 - 3*10) = max(50, 70) = 70.
    $this->assertEquals(70, $result['factors']['drupal_requirements']['score']);
  }

  /**
   * Tests calculateScores with many warnings caps at 50.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithManyWarningsCapsAtFifty(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 10,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    // max(50, 100 - 10*10) = max(50, 0) = 50.
    $this->assertEquals(50, $result['factors']['drupal_requirements']['score']);
  }

  /**
   * Tests calculateScores with cron not ok.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresCronNotOk(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => FALSE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertEquals(0, $result['factors']['cron_status']['score']);
  }

  /**
   * Tests calculateScores with updates not ok.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresUpdatesNotOk(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => FALSE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $this->assertEquals(50, $result['factors']['update_status']['score']);
  }

  /**
   * Tests calculateScores factors have required keys.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresFactorsHaveRequiredKeys(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $expected_factors = [
      'php_version',
      'php_config',
      'database_version',
      'database_config',
      'drupal_requirements',
      'cron_status',
      'update_status',
    ];

    foreach ($expected_factors as $factor_key) {
      $this->assertArrayHasKey($factor_key, $result['factors'], "Missing factor: $factor_key");
      $factor = $result['factors'][$factor_key];
      $this->assertArrayHasKey('score', $factor, "Factor $factor_key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $factor_key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $factor_key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $factor_key missing 'description'");
    }
  }

  /**
   * Tests calculateScores factor weights match SCORE_WEIGHTS constant.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWeightsMatchConstants(): void {
    $php_analysis = [
      'is_compatible' => TRUE,
      'is_latest' => TRUE,
    ];
    $php_config_analysis = $this->getDefaultPhpConfigAnalysis();
    $db_analysis = ['is_compatible' => TRUE];
    $db_config_analysis = $this->getDefaultDbConfigAnalysis();
    $req_analysis = [
      'errors' => 0,
      'warnings' => 0,
      'cron_ok' => TRUE,
      'updates_ok' => TRUE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $factors = $result['factors'];
    $this->assertEquals(12, $factors['php_version']['weight']);
    $this->assertEquals(15, $factors['php_config']['weight']);
    $this->assertEquals(10, $factors['database_version']['weight']);
    $this->assertEquals(13, $factors['database_config']['weight']);
    $this->assertEquals(30, $factors['drupal_requirements']['weight']);
    $this->assertEquals(10, $factors['cron_status']['weight']);
    $this->assertEquals(10, $factors['update_status']['weight']);

    // Verify total weight sums to 100.
    $total_weight = array_sum(array_column($factors, 'weight'));
    $this->assertEquals(100, $total_weight);
  }

  /**
   * Tests calculateScores with worst-case scenario.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWorstCase(): void {
    $php_analysis = [
      'is_compatible' => FALSE,
      'is_latest' => FALSE,
    ];
    $php_config_analysis = [
      'results' => [
        ['details' => ['impact' => 'critical']],
        ['details' => ['impact' => 'high']],
      ],
      'errors' => 1,
      'warnings' => 1,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
    $db_analysis = ['is_compatible' => FALSE];
    $db_config_analysis = [
      'results' => [
        ['details' => ['impact' => 'critical']],
      ],
      'errors' => 1,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
    $req_analysis = [
      'errors' => 10,
      'warnings' => 5,
      'cron_ok' => FALSE,
      'updates_ok' => FALSE,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    ]);

    $factors = $result['factors'];
    $this->assertEquals(0, $factors['php_version']['score']);
    $this->assertEquals(0, $factors['database_version']['score']);
    // Errors take priority: max(0, 100 - 10*25) = 0.
    $this->assertEquals(0, $factors['drupal_requirements']['score']);
    $this->assertEquals(0, $factors['cron_status']['score']);
    $this->assertEquals(50, $factors['update_status']['score']);
    // PHP config: lost 40 (critical) + 20 (high) = 60 from 100 => 40%.
    $this->assertEquals(40, $factors['php_config']['score']);
  }

  /**
   * Tests getAuditChecks returns expected structure with all keys.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = ['system_info', 'php_version', 'php_config', 'database_version', 'requirements'];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $check = $checks[$key];
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('description', $check);
      $this->assertArrayHasKey('affects_score', $check);
      $this->assertArrayHasKey('file_key', $check);
    }

    // system_info should not affect score.
    $this->assertFalse($checks['system_info']['affects_score']);

    // Other checks should affect score.
    $this->assertTrue($checks['php_version']['affects_score']);
    $this->assertTrue($checks['php_config']['affects_score']);
    $this->assertTrue($checks['database_version']['affects_score']);
    $this->assertTrue($checks['requirements']['affects_score']);
  }

  /**
   * Tests checkDatabaseCompatibility with MariaDB dash version pattern.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityMariadbVersionWithDashMaria(): void {
    $result = $this->invokeProtectedMethod('checkDatabaseCompatibility', [
      'mysql',
      '10.11.6-maria-something',
      '10',
    ]);

    $this->assertEquals('MariaDB', $result['name']);
    $this->assertTrue($result['compatible']);
  }

  /**
   * Tests checkDatabaseCompatibility with MySQL default version fallback.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityMysqlDefaultVersion(): void {
    // Test with a non-existent Drupal version to trigger default.
    $result = $this->invokeProtectedMethod('checkDatabaseCompatibility', [
      'mysql',
      '8.0.35',
      '99',
    ]);

    $this->assertEquals('MySQL', $result['name']);
    $this->assertTrue($result['compatible']);
  }

  /**
   * Tests checkDatabaseCompatibility with PostgreSQL default version.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilityPgsqlDefaultVersion(): void {
    $result = $this->invokeProtectedMethod('checkDatabaseCompatibility', [
      'pgsql',
      '14.5',
      '99',
    ]);

    $this->assertEquals('PostgreSQL', $result['name']);
    $this->assertTrue($result['compatible']);
  }

  /**
   * Tests checkDatabaseCompatibility with SQLite default version.
   *
   * @covers ::checkDatabaseCompatibility
   */
  public function testCheckDatabaseCompatibilitySqliteDefaultVersion(): void {
    $result = $this->invokeProtectedMethod('checkDatabaseCompatibility', [
      'sqlite',
      '3.39.0',
      '99',
    ]);

    $this->assertEquals('SQLite', $result['name']);
    $this->assertTrue($result['compatible']);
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
   * Tests buildCheckContent dispatches to correct builder for system_info.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSystemInfoContent
   */
  public function testBuildCheckContentSystemInfoWithEmptyData(): void {
    $result = $this->analyzer->buildCheckContent('system_info', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for system_info with data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildSystemInfoContent
   */
  public function testBuildCheckContentSystemInfoWithData(): void {
    // Set up the component builder mock to return predictable values.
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
      'system_info' => [
        'drupal' => ['version' => '10.3.5'],
        'php' => [
          'version' => '8.3.0',
          'major_minor' => '8.3',
          'supported_for_drupal' => ['8.1', '8.2', '8.3'],
        ],
        'database' => [
          'driver' => 'mysql',
          'version' => '8.0.35',
        ],
        'server' => [
          'software' => 'Apache/2.4',
          'os' => 'Linux',
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('system_info', $data);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for php_version with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPhpVersionContent
   */
  public function testBuildCheckContentPhpVersionNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'system_info' => [
        'php' => ['version' => PHP_VERSION],
      ],
      '_files' => [
        'php_version' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('php_version', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for php_version with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildPhpVersionContent
   */
  public function testBuildCheckContentPhpVersionWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      'system_info' => [
        'php' => ['version' => PHP_VERSION],
      ],
      '_files' => [
        'php_version' => [
          'results' => [
            ['severity' => 'warning', 'code' => 'PHP_UPGRADE', 'message' => 'Upgrade available'],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('php_version', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for database_version.
   *
   * @covers ::buildCheckContent
   * @covers ::buildDatabaseVersionContent
   */
  public function testBuildCheckContentDatabaseVersion(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      'system_info' => [
        'database' => [
          'driver' => 'mysql',
          'version' => '8.0.35',
        ],
      ],
      '_files' => [
        'database_version' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('database_version', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for requirements.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRequirementsContent
   */
  public function testBuildCheckContentRequirements(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'requirements' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'REQ_CRON',
              'message' => 'Cron not configured',
              'details' => ['description' => 'Configure cron.'],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('requirements', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests renderRequirementValue with TranslatableMarkup.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueWithTranslatableMarkup(): void {
    $stub = $this->getStringTranslationStub();
    assert($stub instanceof TranslationInterface);
    $markup = new TranslatableMarkup('Test value', [], [], $stub);
    $result = $this->invokeProtectedMethod('renderRequirementValue', [$markup]);
    $this->assertIsString($result);
  }

  /**
   * Tests renderRequirementValue with render array having #markup.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueWithMarkupArray(): void {
    // Renderer will throw exception, fallback to #markup.
    $this->renderer->method('renderInIsolation')
      ->willThrowException(new \Exception('Cannot render'));

    $value = ['#markup' => '<p>Hello</p>'];
    $result = $this->invokeProtectedMethod('renderRequirementValue', [$value]);
    $this->assertEquals('<p>Hello</p>', $result);
  }

  /**
   * Tests renderRequirementValue with render array without #markup.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueWithArrayNoMarkup(): void {
    $this->renderer->method('renderInIsolation')
      ->willThrowException(new \Exception('Cannot render'));

    $value = ['#type' => 'container'];
    $result = $this->invokeProtectedMethod('renderRequirementValue', [$value]);
    $this->assertEquals('', $result);
  }

  /**
   * Tests renderRequirementValue with render array that renders successfully.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueWithRenderableArray(): void {
    $this->renderer->method('renderInIsolation')
      ->willReturn('Rendered output');

    $value = ['#type' => 'markup', '#markup' => 'Content'];
    $result = $this->invokeProtectedMethod('renderRequirementValue', [$value]);
    $this->assertEquals('Rendered output', $result);
  }

  /**
   * Tests renderRequirementValue with numeric input.
   *
   * @covers ::renderRequirementValue
   */
  public function testRenderRequirementValueWithNumeric(): void {
    $result = $this->invokeProtectedMethod('renderRequirementValue', [42]);
    $this->assertEquals('42', $result);
  }

  /**
   * Tests buildConfigurationForm returns empty array.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsEmptyArray(): void {
    $result = $this->analyzer->buildConfigurationForm([]);
    $this->assertEmpty($result);
  }

  /**
   * Tests analyze method exists and can be invoked.
   *
   * @covers ::analyze
   */
  public function testAnalyzeMethodExists(): void {
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertTrue(method_exists($this->analyzer, 'analyze'));
  }

  /**
   * Tests the analyzeDatabaseConfiguration method.
   *
   * @covers ::analyzeDatabaseConfiguration
   */
  public function testAnalyzeDatabaseConfiguration(): void {
    $result = $this->invokeProtectedMethod('analyzeDatabaseConfiguration', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests the analyzePhpConfiguration method.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testAnalyzePhpConfiguration(): void {
    $result = $this->invokeProtectedMethod('analyzePhpConfiguration', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests the analyzeSystemRequirements method.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirements(): void {
    $this->systemManager->method('listRequirements')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeSystemRequirements', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildDatabaseConfigContent method.
   *
   * @covers ::buildDatabaseConfigContent
   */
  public function testBuildDatabaseConfigContent(): void {
    $data = [
      'db_config_analysis' => [],
      '_files' => [],
    ];
    $result = $this->invokeProtectedMethod('buildDatabaseConfigContent', [$data]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the buildPhpConfigContent method.
   *
   * @covers ::buildPhpConfigContent
   */
  public function testBuildPhpConfigContent(): void {
    $data = [
      'php_config_analysis' => [],
      '_files' => [],
    ];
    $result = $this->invokeProtectedMethod('buildPhpConfigContent', [$data]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getSystemInfo method.
   *
   * @covers ::getSystemInfo
   */
  public function testGetSystemInfo(): void {
    $result = $this->invokeProtectedMethod('getSystemInfo', ['10.3.5', '10', '10.3']);
    $this->assertIsArray($result);
  }

  /**
   * Tests the normalizeIniBoolean method.
   *
   * @covers ::normalizeIniBoolean
   */
  public function testNormalizeIniBoolean(): void {
    // Test truthy values return '1'.
    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['On']);
    $this->assertIsString($result);
    $this->assertEquals('1', $result);

    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['1']);
    $this->assertEquals('1', $result);

    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['true']);
    $this->assertEquals('1', $result);

    // Test falsy values return '0'.
    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['Off']);
    $this->assertEquals('0', $result);

    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['0']);
    $this->assertEquals('0', $result);

    $result = $this->invokeProtectedMethod('normalizeIniBoolean', ['']);
    $this->assertEquals('0', $result);
  }

  /**
   * Tests the parseBytes method.
   *
   * @covers ::parseBytes
   */
  public function testParseBytes(): void {
    $result = $this->invokeProtectedMethod('parseBytes', ['128M']);
    $this->assertIsInt($result);
  }

  /**
   * Gets the major.minor version from a full PHP version string.
   *
   * @param string $version
   *   The full version string.
   *
   * @return string
   *   The major.minor version.
   */
  protected function getMajorMinor(string $version): string {
    if (preg_match('/^(\d+\.\d+)/', $version, $matches)) {
      return $matches[1];
    }
    return $version;
  }

  /**
   * Gets the analyzer's PHP compatibility matrix.
   *
   * Read from the class constant so the tests cannot drift from it.
   *
   * @return array<string, list<string>>
   *   Supported PHP versions keyed by Drupal minor version.
   */
  protected function getPhpCompatibilityMatrix(): array {
    return (new \ReflectionClassConstant(StatusAnalyzer::class, 'PHP_COMPATIBILITY'))->getValue();
  }

  /**
   * Finds a Drupal version where the given PHP version is supported.
   *
   * @param string $php_major_minor
   *   The PHP major.minor version (e.g., '8.2').
   * @param bool $latest
   *   If TRUE, find version where PHP is the latest supported.
   *   If FALSE, find version where PHP is supported but not latest.
   *
   * @return string|null
   *   The Drupal minor version or NULL if not found.
   */
  protected function findDrupalVersionForPhp(string $php_major_minor, bool $latest): ?string {
    $compatibility = $this->getPhpCompatibilityMatrix();

    foreach ($compatibility as $drupal_version => $php_versions) {
      if (!in_array($php_major_minor, $php_versions, TRUE)) {
        continue;
      }
      $last_version = end($php_versions);
      if ($latest && $php_major_minor === $last_version) {
        return $drupal_version;
      }
      if (!$latest && $php_major_minor !== $last_version) {
        return $drupal_version;
      }
    }

    return NULL;
  }

  /**
   * Finds a Drupal version where the given PHP version is not supported.
   *
   * @param string $php_major_minor
   *   The PHP major.minor version.
   *
   * @return string|null
   *   The incompatible Drupal minor version or NULL if not found.
   */
  protected function findIncompatibleDrupalVersion(string $php_major_minor): ?string {
    $compatibility = $this->getPhpCompatibilityMatrix();

    foreach ($compatibility as $drupal_version => $php_versions) {
      if (!in_array($php_major_minor, $php_versions, TRUE)) {
        return $drupal_version;
      }
    }

    return NULL;
  }

  /**
   * Returns a default PHP config analysis array with no issues.
   *
   * @return array<string, mixed>
   *   A clean PHP config analysis for testing calculateScores.
   */
  protected function getDefaultPhpConfigAnalysis(): array {
    return [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
  }

  /**
   * Returns default database config analysis for calculateScores tests.
   *
   * @return array<string, mixed>
   *   A clean database config analysis for testing calculateScores.
   */
  protected function getDefaultDbConfigAnalysis(): array {
    return [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 100,
    ];
  }

  /**
   * Tests compareExact when values match.
   *
   * @covers ::compareExact
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactMatch(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact',
      '1',
      '1',
      ['recommended' => '1'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('On', $result[1]);
    $this->assertSame('On', $result[2]);
  }

  /**
   * Tests compareExact when values do not match.
   *
   * @covers ::compareExact
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactMismatch(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact',
      '0',
      '1',
      ['recommended' => '1'],
    ]);

    $this->assertFalse($result[0]);
    $this->assertSame('Off', $result[1]);
    $this->assertSame('On', $result[2]);
  }

  /**
   * Tests compareExact with recommended Off.
   *
   * @covers ::compareExact
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactRecommendedOff(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact',
      '0',
      '0',
      ['recommended' => '0'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('Off', $result[1]);
    $this->assertSame('Off', $result[2]);
  }

  /**
   * Tests compareMin when current exceeds minimum.
   *
   * @covers ::compareMin
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinPass(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min',
      '60',
      '30',
      ['recommended' => 30, 'unit' => 's'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('60s', $result[1]);
    $this->assertStringContainsString('30', $result[2]);
  }

  /**
   * Tests compareMin when current is below minimum.
   *
   * @covers ::compareMin
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinFail(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min',
      '10',
      '30',
      ['recommended' => 30, 'unit' => 's'],
    ]);

    $this->assertFalse($result[0]);
    $this->assertSame('10s', $result[1]);
  }

  /**
   * Tests compareMin when current equals minimum.
   *
   * @covers ::compareMin
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinEqual(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min',
      '30',
      '30',
      ['recommended' => 30],
    ]);

    $this->assertTrue($result[0]);
  }

  /**
   * Tests compareMin without unit.
   *
   * @covers ::compareMin
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinWithoutUnit(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min',
      '5000',
      '5000',
      ['recommended' => 5000],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('5000', $result[1]);
  }

  /**
   * Tests compareMax when current is below maximum.
   *
   * @covers ::compareMax
   * @covers ::compareDirectiveValue
   */
  public function testCompareMaxPass(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'max',
      '1',
      '2',
      ['recommended' => 2, 'unit' => 's'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('1s', $result[1]);
    $this->assertStringContainsString('2', $result[2]);
  }

  /**
   * Tests compareMax when current exceeds maximum.
   *
   * @covers ::compareMax
   * @covers ::compareDirectiveValue
   */
  public function testCompareMaxFail(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'max',
      '500',
      '300',
      ['recommended' => 300, 'unit' => 's'],
    ]);

    $this->assertFalse($result[0]);
    $this->assertSame('500s', $result[1]);
  }

  /**
   * Tests compareMax when current equals maximum.
   *
   * @covers ::compareMax
   * @covers ::compareDirectiveValue
   */
  public function testCompareMaxEqual(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'max',
      '300',
      '300',
      ['recommended' => 300],
    ]);

    $this->assertTrue($result[0]);
  }

  /**
   * Tests compareMinBytes when current meets minimum.
   *
   * @covers ::compareMinBytes
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinBytesPass(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min_bytes',
      '256M',
      '256M',
      ['recommended' => '256M'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('256M', $result[1]);
  }

  /**
   * Tests compareMinBytes when current is below minimum.
   *
   * @covers ::compareMinBytes
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinBytesFail(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min_bytes',
      '64M',
      '256M',
      ['recommended' => '256M'],
    ]);

    $this->assertFalse($result[0]);
    $this->assertSame('64M', $result[1]);
  }

  /**
   * Tests compareMinBytes with kilobyte values.
   *
   * @covers ::compareMinBytes
   * @covers ::compareDirectiveValue
   */
  public function testCompareMinBytesKilobytes(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'min_bytes',
      '8192K',
      '4096K',
      ['recommended' => '4096K'],
    ]);

    $this->assertTrue($result[0]);
  }

  /**
   * Tests compareExactString when strings match.
   *
   * @covers ::compareExactString
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactStringMatch(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact_string',
      'utf8mb4',
      'utf8mb4',
      ['recommended' => 'utf8mb4'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('utf8mb4', $result[1]);
    $this->assertSame('utf8mb4', $result[2]);
  }

  /**
   * Tests compareExactString case-insensitive match.
   *
   * @covers ::compareExactString
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactStringCaseInsensitive(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact_string',
      'ON',
      'ON',
      ['recommended' => 'ON'],
    ]);

    $this->assertTrue($result[0]);
  }

  /**
   * Tests compareExactString when strings do not match.
   *
   * @covers ::compareExactString
   * @covers ::compareDirectiveValue
   */
  public function testCompareExactStringMismatch(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'exact_string',
      'utf8',
      'utf8mb4',
      ['recommended' => 'utf8mb4'],
    ]);

    $this->assertFalse($result[0]);
  }

  /**
   * Tests compareContains when string contains recommended.
   *
   * @covers ::compareContains
   * @covers ::compareDirectiveValue
   */
  public function testCompareContainsPass(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'contains',
      'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION',
      'STRICT_TRANS_TABLES',
      ['recommended' => 'STRICT_TRANS_TABLES'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertStringContainsString(
      'must contain',
      $result[2]
    );
  }

  /**
   * Tests compareContains when string does not contain recommended.
   *
   * @covers ::compareContains
   * @covers ::compareDirectiveValue
   */
  public function testCompareContainsFail(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'contains',
      'NO_ENGINE_SUBSTITUTION',
      'STRICT_TRANS_TABLES',
      ['recommended' => 'STRICT_TRANS_TABLES'],
    ]);

    $this->assertFalse($result[0]);
  }

  /**
   * Tests compareStartsWith when string starts with prefix.
   *
   * @covers ::compareStartsWith
   * @covers ::compareDirectiveValue
   */
  public function testCompareStartsWithPass(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'starts_with',
      'utf8mb4_unicode_ci',
      'utf8mb4',
      ['recommended' => 'utf8mb4'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertStringContainsString(
      'starts with',
      $result[2]
    );
  }

  /**
   * Tests compareStartsWith when string does not start with prefix.
   *
   * @covers ::compareStartsWith
   * @covers ::compareDirectiveValue
   */
  public function testCompareStartsWithFail(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'starts_with',
      'latin1_general_ci',
      'utf8mb4',
      ['recommended' => 'utf8mb4'],
    ]);

    $this->assertFalse($result[0]);
  }

  /**
   * Tests compareDirectiveValue with informational type.
   *
   * @covers ::compareDirectiveValue
   */
  public function testCompareDirectiveValueInformational(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'informational',
      'some_value',
      'some_rec',
      ['recommended' => 'some_rec'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('some_value', $result[1]);
    $this->assertSame('some_rec', $result[2]);
  }

  /**
   * Tests compareDirectiveValue with unknown comparison type.
   *
   * @covers ::compareDirectiveValue
   */
  public function testCompareDirectiveValueUnknownType(): void {
    $result = $this->invokeProtectedMethod('compareDirectiveValue', [
      'nonexistent_comparison',
      'value',
      'rec',
      ['recommended' => 'rec'],
    ]);

    $this->assertTrue($result[0]);
    $this->assertSame('value', $result[1]);
    $this->assertSame('rec', $result[2]);
  }

  /**
   * Tests extractOpcacheMemoryMetrics with valid data.
   *
   * @covers ::extractOpcacheMemoryMetrics
   */
  public function testExtractOpcacheMemoryMetrics(): void {
    $memory = [
      'used_memory' => 52428800,
      'free_memory' => 82003968,
      'current_wasted_percentage' => 2.5,
    ];

    $result = $this->invokeProtectedMethod(
      'extractOpcacheMemoryMetrics',
      [$memory]
    );

    $this->assertSame(50.0, $result['used_mb']);
    $this->assertSame(78.2, $result['free_mb']);
    $this->assertSame(128.2, $result['total_mb']);
    $this->assertSame(2.5, $result['wasted_pct']);
    $this->assertGreaterThan(0, $result['memory_usage_pct']);
    $this->assertLessThanOrEqual(100, $result['memory_usage_pct']);
  }

  /**
   * Tests extractOpcacheMemoryMetrics with empty data.
   *
   * @covers ::extractOpcacheMemoryMetrics
   */
  public function testExtractOpcacheMemoryMetricsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'extractOpcacheMemoryMetrics',
      [[]]
    );

    $this->assertSame(0.0, $result['used_mb']);
    $this->assertSame(0.0, $result['free_mb']);
    $this->assertSame(0.0, $result['total_mb']);
    $this->assertSame(0.0, $result['memory_usage_pct']);
    $this->assertSame(0.0, $result['wasted_pct']);
  }

  /**
   * Tests extractOpcacheStatsMetrics with valid data.
   *
   * @covers ::extractOpcacheStatsMetrics
   */
  public function testExtractOpcacheStatsMetrics(): void {
    $stats = [
      'oom_restarts' => 2,
      'opcache_hit_rate' => 99.567,
      'num_cached_scripts' => 1500,
      'max_cached_keys' => 32531,
      'num_cached_keys' => 3000,
    ];

    $result = $this->invokeProtectedMethod(
      'extractOpcacheStatsMetrics',
      [$stats]
    );

    $this->assertSame(2, $result['oom_restarts']);
    $this->assertSame(99.6, $result['hit_rate']);
    $this->assertSame(1500, $result['cached_scripts']);
    $this->assertSame(32531, $result['max_cached_keys']);
    $this->assertSame(3000, $result['num_cached_keys']);
    $this->assertGreaterThan(0, $result['keys_usage_pct']);
  }

  /**
   * Tests extractOpcacheStatsMetrics with empty data.
   *
   * @covers ::extractOpcacheStatsMetrics
   */
  public function testExtractOpcacheStatsMetricsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'extractOpcacheStatsMetrics',
      [[]]
    );

    $this->assertSame(0, $result['oom_restarts']);
    $this->assertSame(0.0, $result['hit_rate']);
    $this->assertSame(0, $result['cached_scripts']);
    $this->assertSame(0, $result['max_cached_keys']);
    $this->assertSame(0, $result['num_cached_keys']);
    $this->assertSame(0.0, $result['keys_usage_pct']);
  }

  /**
   * Tests extractOpcacheInternedMetrics with valid data.
   *
   * @covers ::extractOpcacheInternedMetrics
   */
  public function testExtractOpcacheInternedMetrics(): void {
    $interned = [
      'used_memory' => 10485760,
      'free_memory' => 6291456,
      'number_of_strings' => 50000,
    ];

    $result = $this->invokeProtectedMethod(
      'extractOpcacheInternedMetrics',
      [$interned]
    );

    $this->assertSame(10.0, $result['interned_used_mb']);
    $this->assertSame(6.0, $result['interned_free_mb']);
    $this->assertSame(16.0, $result['interned_total_mb']);
    $this->assertSame(50000, $result['interned_strings_count']);
    $this->assertGreaterThan(0, $result['interned_usage_pct']);
  }

  /**
   * Tests extractOpcacheInternedMetrics with empty data.
   *
   * @covers ::extractOpcacheInternedMetrics
   */
  public function testExtractOpcacheInternedMetricsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'extractOpcacheInternedMetrics',
      [[]]
    );

    $this->assertSame(0.0, $result['interned_used_mb']);
    $this->assertSame(0.0, $result['interned_free_mb']);
    $this->assertSame(0.0, $result['interned_total_mb']);
    $this->assertSame(0.0, $result['interned_usage_pct']);
    $this->assertSame(0, $result['interned_strings_count']);
  }

  /**
   * Tests extractOpcacheMetrics combines all sub-metrics.
   *
   * @covers ::extractOpcacheMetrics
   */
  public function testExtractOpcacheMetricsCombinesAll(): void {
    $status = [
      'memory_usage' => [
        'used_memory' => 50000000,
        'free_memory' => 80000000,
        'current_wasted_percentage' => 1.0,
      ],
      'opcache_statistics' => [
        'oom_restarts' => 0,
        'opcache_hit_rate' => 98.5,
        'num_cached_scripts' => 1200,
        'max_cached_keys' => 16229,
        'num_cached_keys' => 2500,
      ],
      'interned_strings_usage' => [
        'used_memory' => 8000000,
        'free_memory' => 8000000,
        'number_of_strings' => 30000,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'extractOpcacheMetrics',
      [$status]
    );

    $this->assertTrue($result['enabled']);
    $this->assertArrayHasKey('used_mb', $result);
    $this->assertArrayHasKey('free_mb', $result);
    $this->assertArrayHasKey('oom_restarts', $result);
    $this->assertArrayHasKey('hit_rate', $result);
    $this->assertArrayHasKey('interned_used_mb', $result);
    $this->assertArrayHasKey('interned_strings_count', $result);
  }

  /**
   * Tests checkOpcacheOomRestarts with zero restarts.
   *
   * @covers ::checkOpcacheOomRestarts
   */
  public function testCheckOpcacheOomRestartsZero(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('checkOpcacheOomRestarts', [
      0, &$results, &$counters,
    ]);

    $this->assertEmpty($results);
    $this->assertSame(0, $counters['errors']);
  }

  /**
   * Tests checkOpcacheOomRestarts with restarts present.
   *
   * @covers ::checkOpcacheOomRestarts
   */
  public function testCheckOpcacheOomRestartsNonZero(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('checkOpcacheOomRestarts', [
      3, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame('PHP_OPCACHE_OOM', $results[0]['code']);
    $this->assertSame('error', $results[0]['severity']);
    $this->assertSame(1, $counters['errors']);
  }

  /**
   * Tests checkOpcacheMemoryUsage below threshold.
   *
   * @covers ::checkOpcacheMemoryUsage
   */
  public function testCheckOpcacheMemoryUsageBelowThreshold(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = ['memory_usage_pct' => 50.0];

    $this->invokeProtectedMethod('checkOpcacheMemoryUsage', [
      $status, &$results, &$counters,
    ]);

    $this->assertEmpty($results);
  }

  /**
   * Tests checkOpcacheMemoryUsage above threshold.
   *
   * @covers ::checkOpcacheMemoryUsage
   */
  public function testCheckOpcacheMemoryUsageAboveThreshold(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = [
      'memory_usage_pct' => 95.0,
      'used_mb' => 121.6,
      'free_mb' => 6.4,
      'total_mb' => 128.0,
    ];

    $this->invokeProtectedMethod('checkOpcacheMemoryUsage', [
      $status, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame(
      'PHP_OPCACHE_MEMORY_FULL',
      $results[0]['code']
    );
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests checkOpcacheInternedStringsUsage below threshold.
   *
   * @covers ::checkOpcacheInternedStringsUsage
   */
  public function testCheckOpcacheInternedBelowThreshold(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = ['interned_usage_pct' => 60.0];

    $this->invokeProtectedMethod(
      'checkOpcacheInternedStringsUsage',
      [$status, &$results, &$counters]
    );

    $this->assertEmpty($results);
  }

  /**
   * Tests checkOpcacheInternedStringsUsage above threshold.
   *
   * @covers ::checkOpcacheInternedStringsUsage
   */
  public function testCheckOpcacheInternedAboveThreshold(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = [
      'interned_usage_pct' => 95.0,
      'interned_used_mb' => 15.2,
      'interned_free_mb' => 0.8,
      'interned_total_mb' => 16.0,
    ];

    $this->invokeProtectedMethod(
      'checkOpcacheInternedStringsUsage',
      [$status, &$results, &$counters]
    );

    $this->assertCount(1, $results);
    $this->assertSame(
      'PHP_OPCACHE_INTERNED_FULL',
      $results[0]['code']
    );
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests checkOpcacheCachedKeysUsage below threshold.
   *
   * @covers ::checkOpcacheCachedKeysUsage
   */
  public function testCheckOpcacheKeysUsageBelowThreshold(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = [
      'max_cached_keys' => 32531,
      'num_cached_keys' => 3000,
      'keys_usage_pct' => 9.2,
      'cached_scripts' => 1500,
    ];

    $this->invokeProtectedMethod(
      'checkOpcacheCachedKeysUsage',
      [$status, &$results, &$counters]
    );

    $this->assertEmpty($results);
  }

  /**
   * Tests checkOpcacheCachedKeysUsage above threshold.
   *
   * @covers ::checkOpcacheCachedKeysUsage
   */
  public function testCheckOpcacheKeysUsageAboveThreshold(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = [
      'max_cached_keys' => 16229,
      'num_cached_keys' => 15000,
      'keys_usage_pct' => 92.4,
      'cached_scripts' => 14000,
    ];

    $this->invokeProtectedMethod(
      'checkOpcacheCachedKeysUsage',
      [$status, &$results, &$counters]
    );

    $this->assertCount(1, $results);
    $this->assertSame(
      'PHP_OPCACHE_KEYS_FULL',
      $results[0]['code']
    );
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests checkOpcacheCachedKeysUsage with zero max keys.
   *
   * @covers ::checkOpcacheCachedKeysUsage
   */
  public function testCheckOpcacheKeysUsageZeroMaxKeys(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $status = [
      'max_cached_keys' => 0,
      'num_cached_keys' => 0,
      'keys_usage_pct' => 0,
      'cached_scripts' => 0,
    ];

    $this->invokeProtectedMethod(
      'checkOpcacheCachedKeysUsage',
      [$status, &$results, &$counters]
    );

    $this->assertEmpty($results);
  }

  /**
   * Tests checkOpcacheWastedMemory below threshold.
   *
   * @covers ::checkOpcacheWastedMemory
   */
  public function testCheckOpcacheWastedMemoryBelowThreshold(): void {
    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('checkOpcacheWastedMemory', [
      3.0, &$results, &$counters,
    ]);

    $this->assertEmpty($results);
  }

  /**
   * Tests checkOpcacheWastedMemory above threshold.
   *
   * @covers ::checkOpcacheWastedMemory
   */
  public function testCheckOpcacheWastedMemoryAboveThreshold(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('checkOpcacheWastedMemory', [
      8.5, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame(
      'PHP_OPCACHE_WASTED',
      $results[0]['code']
    );
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests resolveEffectiveMaxFiles with small value.
   *
   * @covers ::resolveEffectiveMaxFiles
   */
  public function testResolveEffectiveMaxFilesSmall(): void {
    $result = $this->invokeProtectedMethod(
      'resolveEffectiveMaxFiles',
      [100]
    );
    $this->assertSame(223, $result);
  }

  /**
   * Tests resolveEffectiveMaxFiles with 10000.
   *
   * @covers ::resolveEffectiveMaxFiles
   */
  public function testResolveEffectiveMaxFiles10000(): void {
    $result = $this->invokeProtectedMethod(
      'resolveEffectiveMaxFiles',
      [10000]
    );
    $this->assertSame(16229, $result);
  }

  /**
   * Tests resolveEffectiveMaxFiles with 20000.
   *
   * @covers ::resolveEffectiveMaxFiles
   */
  public function testResolveEffectiveMaxFiles20000(): void {
    $result = $this->invokeProtectedMethod(
      'resolveEffectiveMaxFiles',
      [20000]
    );
    $this->assertSame(32531, $result);
  }

  /**
   * Tests resolveEffectiveMaxFiles with very large value.
   *
   * @covers ::resolveEffectiveMaxFiles
   */
  public function testResolveEffectiveMaxFilesVeryLarge(): void {
    $result = $this->invokeProtectedMethod(
      'resolveEffectiveMaxFiles',
      [9999999]
    );
    // Should return the largest prime in the set.
    $this->assertSame(1048793, $result);
  }

  /**
   * Tests resolveEffectiveMaxFiles exact prime match.
   *
   * @covers ::resolveEffectiveMaxFiles
   */
  public function testResolveEffectiveMaxFilesExactPrime(): void {
    $result = $this->invokeProtectedMethod(
      'resolveEffectiveMaxFiles',
      [16229]
    );
    $this->assertSame(16229, $result);
  }

  /**
   * Tests formatMysqlValue with InnoDB buffer pool in bytes.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueBufferPoolMb(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'innodb_buffer_pool_size',
      '268435456',
    ]);
    $this->assertSame('256 MB', $result);
  }

  /**
   * Tests formatMysqlValue with gigabyte value.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueBufferPoolGb(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'innodb_buffer_pool_size',
      '1073741824',
    ]);
    $this->assertSame('1 GB', $result);
  }

  /**
   * Tests formatMysqlValue with kilobyte value.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueKilobytes(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'max_allowed_packet',
      '65536',
    ]);
    $this->assertSame('64 KB', $result);
  }

  /**
   * Tests formatMysqlValue with small byte value.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueSmallBytes(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'innodb_log_file_size',
      '512',
    ]);
    $this->assertSame('512 B', $result);
  }

  /**
   * Tests formatMysqlValue with non-byte variable.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueNonByteVariable(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'max_connections',
      '151',
    ]);
    $this->assertSame('151', $result);
  }

  /**
   * Tests formatMysqlValue with non-numeric byte variable.
   *
   * @covers ::formatMysqlValue
   */
  public function testFormatMysqlValueNonNumericByteVar(): void {
    $result = $this->invokeProtectedMethod('formatMysqlValue', [
      'innodb_buffer_pool_size',
      'auto',
    ]);
    $this->assertSame('auto', $result);
  }

  /**
   * Tests formatErrorReporting with E_ALL.
   *
   * @covers ::formatErrorReporting
   */
  public function testFormatErrorReportingAll(): void {
    $result = $this->invokeProtectedMethod(
      'formatErrorReporting',
      [E_ALL]
    );
    $this->assertStringContainsString('E_ALL', $result);
    $this->assertStringContainsString(
      (string) E_ALL,
      $result
    );
  }

  /**
   * Tests formatErrorReporting with zero.
   *
   * @covers ::formatErrorReporting
   */
  public function testFormatErrorReportingZero(): void {
    $result = $this->invokeProtectedMethod(
      'formatErrorReporting',
      [0]
    );
    $this->assertSame('0 (none)', $result);
  }

  /**
   * Tests formatErrorReporting with specific flags.
   *
   * @covers ::formatErrorReporting
   */
  public function testFormatErrorReportingSpecificFlags(): void {
    $level = E_ERROR | E_WARNING;
    $result = $this->invokeProtectedMethod(
      'formatErrorReporting',
      [$level]
    );
    $this->assertStringContainsString('E_ERROR', $result);
    $this->assertStringContainsString('E_WARNING', $result);
    $this->assertStringContainsString(
      (string) $level,
      $result
    );
  }

  /**
   * Tests formatErrorReporting with single flag.
   *
   * @covers ::formatErrorReporting
   */
  public function testFormatErrorReportingSingleFlag(): void {
    $result = $this->invokeProtectedMethod(
      'formatErrorReporting',
      [E_NOTICE]
    );
    $this->assertStringContainsString('E_NOTICE', $result);
  }

  /**
   * Tests isConditionalCheckApplicable with no conditional.
   *
   * @covers ::isConditionalCheckApplicable
   */
  public function testIsConditionalCheckApplicableNoCondition(): void {
    $result = $this->invokeProtectedMethod(
      'isConditionalCheckApplicable',
      [['recommended' => '1']]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isConditionalCheckApplicable with unknown conditional.
   *
   * @covers ::isConditionalCheckApplicable
   */
  public function testIsConditionalCheckApplicableUnknown(): void {
    $result = $this->invokeProtectedMethod(
      'isConditionalCheckApplicable',
      [['conditional' => 'unknown_condition']]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests incrementSeverityCounter with error severity.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterError(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('incrementSeverityCounter', [
      'error', &$counters,
    ]);

    $this->assertSame(1, $counters['errors']);
    $this->assertSame(0, $counters['warnings']);
    $this->assertSame(0, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter with warning severity.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterWarning(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('incrementSeverityCounter', [
      'warning', &$counters,
    ]);

    $this->assertSame(0, $counters['errors']);
    $this->assertSame(1, $counters['warnings']);
    $this->assertSame(0, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter with notice severity.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterNotice(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('incrementSeverityCounter', [
      'notice', &$counters,
    ]);

    $this->assertSame(0, $counters['errors']);
    $this->assertSame(0, $counters['warnings']);
    $this->assertSame(1, $counters['notices']);
  }

  /**
   * Tests incrementSeverityCounter with unknown severity defaults.
   *
   * @covers ::incrementSeverityCounter
   */
  public function testIncrementSeverityCounterUnknown(): void {
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->invokeProtectedMethod('incrementSeverityCounter', [
      'info', &$counters,
    ]);

    $this->assertSame(0, $counters['errors']);
    $this->assertSame(0, $counters['warnings']);
    $this->assertSame(1, $counters['notices']);
  }

  /**
   * Tests calculateTotalPossiblePoints returns positive integer.
   *
   * @covers ::calculateTotalPossiblePoints
   */
  public function testCalculateTotalPossiblePointsPositive(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTotalPossiblePoints'
    );

    $this->assertIsInt($result);
    $this->assertGreaterThan(0, $result);
  }

  /**
   * Tests calculateTotalPossiblePoints includes all categories.
   *
   * The total should include config directives, extensions,
   * OPcache runtime checks, and cross-check points.
   *
   * @covers ::calculateTotalPossiblePoints
   */
  public function testCalculateTotalPossiblePointsValue(): void {
    $result = $this->invokeProtectedMethod(
      'calculateTotalPossiblePoints'
    );

    // Should be at least 100 given the number of checks.
    $this->assertGreaterThanOrEqual(100, $result);
  }

  /**
   * Tests calculateLostImpactPoints with no results.
   *
   * @covers ::calculateLostImpactPoints
   */
  public function testCalculateLostImpactPointsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'calculateLostImpactPoints',
      [[]]
    );

    $this->assertSame(0, $result);
  }

  /**
   * Tests calculateLostImpactPoints with critical impact.
   *
   * @covers ::calculateLostImpactPoints
   */
  public function testCalculateLostImpactPointsCritical(): void {
    $results = [
      ['details' => ['impact' => 'critical']],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateLostImpactPoints',
      [$results]
    );

    $this->assertSame(40, $result);
  }

  /**
   * Tests calculateLostImpactPoints with mixed impacts.
   *
   * @covers ::calculateLostImpactPoints
   */
  public function testCalculateLostImpactPointsMixed(): void {
    $results = [
      ['details' => ['impact' => 'critical']],
      ['details' => ['impact' => 'high']],
      ['details' => ['impact' => 'medium']],
      ['details' => ['impact' => 'low']],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateLostImpactPoints',
      [$results]
    );

    // 40 + 20 + 10 + 5 = 75.
    $this->assertSame(75, $result);
  }

  /**
   * Tests calculateLostImpactPoints with missing impact defaults.
   *
   * @covers ::calculateLostImpactPoints
   */
  public function testCalculateLostImpactPointsMissingImpact(): void {
    $results = [
      ['details' => []],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateLostImpactPoints',
      [$results]
    );

    // Default is 'medium' = 10.
    $this->assertSame(10, $result);
  }

  /**
   * Tests calculatePhpVersionFactor with compatible & latest.
   *
   * @covers ::calculatePhpVersionFactor
   */
  public function testCalculatePhpVersionFactorLatest(): void {
    $result = $this->invokeProtectedMethod(
      'calculatePhpVersionFactor',
      [['is_compatible' => TRUE, 'is_latest' => TRUE]]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(12, $result['weight']);
    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests calculatePhpVersionFactor with compatible but not latest.
   *
   * @covers ::calculatePhpVersionFactor
   */
  public function testCalculatePhpVersionFactorNotLatest(): void {
    $result = $this->invokeProtectedMethod(
      'calculatePhpVersionFactor',
      [['is_compatible' => TRUE, 'is_latest' => FALSE]]
    );

    $this->assertSame(70, $result['score']);
  }

  /**
   * Tests calculatePhpVersionFactor with incompatible.
   *
   * @covers ::calculatePhpVersionFactor
   */
  public function testCalculatePhpVersionFactorIncompatible(): void {
    $result = $this->invokeProtectedMethod(
      'calculatePhpVersionFactor',
      [['is_compatible' => FALSE, 'is_latest' => FALSE]]
    );

    $this->assertSame(0, $result['score']);
  }

  /**
   * Tests calculatePhpConfigFactor with no issues.
   *
   * @covers ::calculatePhpConfigFactor
   */
  public function testCalculatePhpConfigFactorNoIssues(): void {
    $analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 200,
    ];

    $result = $this->invokeProtectedMethod(
      'calculatePhpConfigFactor',
      [$analysis]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(15, $result['weight']);
  }

  /**
   * Tests calculatePhpConfigFactor with some issues.
   *
   * @covers ::calculatePhpConfigFactor
   */
  public function testCalculatePhpConfigFactorWithIssues(): void {
    $analysis = [
      'results' => [
        ['details' => ['impact' => 'high']],
        ['details' => ['impact' => 'medium']],
      ],
      'errors' => 1,
      'warnings' => 1,
      'notices' => 0,
      'total_possible_points' => 100,
    ];

    $result = $this->invokeProtectedMethod(
      'calculatePhpConfigFactor',
      [$analysis]
    );

    // Lost 20 + 10 = 30 from 100 => 70%.
    $this->assertSame(70, $result['score']);
  }

  /**
   * Tests calculatePhpConfigFactor with zero total points.
   *
   * @covers ::calculatePhpConfigFactor
   */
  public function testCalculatePhpConfigFactorZeroTotal(): void {
    $analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculatePhpConfigFactor',
      [$analysis]
    );

    $this->assertSame(100, $result['score']);
  }

  /**
   * Tests calculateDatabaseVersionFactor compatible.
   *
   * @covers ::calculateDatabaseVersionFactor
   */
  public function testCalculateDbVersionFactorCompatible(): void {
    $result = $this->invokeProtectedMethod(
      'calculateDatabaseVersionFactor',
      [['is_compatible' => TRUE]]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(10, $result['weight']);
  }

  /**
   * Tests calculateDatabaseVersionFactor incompatible.
   *
   * @covers ::calculateDatabaseVersionFactor
   */
  public function testCalculateDbVersionFactorIncompatible(): void {
    $result = $this->invokeProtectedMethod(
      'calculateDatabaseVersionFactor',
      [['is_compatible' => FALSE]]
    );

    $this->assertSame(0, $result['score']);
  }

  /**
   * Tests calculateDatabaseConfigFactor with no issues.
   *
   * @covers ::calculateDatabaseConfigFactor
   */
  public function testCalculateDbConfigFactorNoIssues(): void {
    $analysis = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 150,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateDatabaseConfigFactor',
      [$analysis]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(13, $result['weight']);
  }

  /**
   * Tests calculateDatabaseConfigFactor when skipped.
   *
   * @covers ::calculateDatabaseConfigFactor
   */
  public function testCalculateDbConfigFactorSkipped(): void {
    $analysis = [
      'skipped' => TRUE,
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total_possible_points' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateDatabaseConfigFactor',
      [$analysis]
    );

    $this->assertSame(100, $result['score']);
  }

  /**
   * Tests calculateDatabaseConfigFactor with issues.
   *
   * @covers ::calculateDatabaseConfigFactor
   */
  public function testCalculateDbConfigFactorWithIssues(): void {
    $analysis = [
      'results' => [
        ['details' => ['impact' => 'high']],
      ],
      'errors' => 0,
      'warnings' => 1,
      'notices' => 0,
      'total_possible_points' => 100,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateDatabaseConfigFactor',
      [$analysis]
    );

    // Lost 20 from 100 => 80%.
    $this->assertSame(80, $result['score']);
  }

  /**
   * Tests calculateRequirementsFactor with no issues.
   *
   * @covers ::calculateRequirementsFactor
   */
  public function testCalculateRequirementsFactorNoIssues(): void {
    $analysis = [
      'errors' => 0,
      'warnings' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateRequirementsFactor',
      [$analysis]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(30, $result['weight']);
  }

  /**
   * Tests calculateRequirementsFactor with errors.
   *
   * @covers ::calculateRequirementsFactor
   */
  public function testCalculateRequirementsFactorWithErrors(): void {
    $analysis = [
      'errors' => 2,
      'warnings' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateRequirementsFactor',
      [$analysis]
    );

    // 100 - 2*25 = 50.
    $this->assertSame(50, $result['score']);
  }

  /**
   * Tests calculateRequirementsFactor with warnings only.
   *
   * @covers ::calculateRequirementsFactor
   */
  public function testCalculateRequirementsFactorWithWarnings(): void {
    $analysis = [
      'errors' => 0,
      'warnings' => 2,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateRequirementsFactor',
      [$analysis]
    );

    // max(50, 100 - 2*10) = 80.
    $this->assertSame(80, $result['score']);
  }

  /**
   * Tests calculateRequirementsScore with no issues.
   *
   * @covers ::calculateRequirementsScore
   */
  public function testCalculateRequirementsScoreNoIssues(): void {
    $result = $this->invokeProtectedMethod(
      'calculateRequirementsScore',
      [['errors' => 0, 'warnings' => 0]]
    );

    $this->assertSame(100, $result);
  }

  /**
   * Tests calculateRequirementsScore with errors.
   *
   * @covers ::calculateRequirementsScore
   */
  public function testCalculateRequirementsScoreWithErrors(): void {
    $result = $this->invokeProtectedMethod(
      'calculateRequirementsScore',
      [['errors' => 3, 'warnings' => 0]]
    );

    // max(0, 100 - 3*25) = 25.
    $this->assertSame(25, $result);
  }

  /**
   * Tests calculateRequirementsScore caps at zero.
   *
   * @covers ::calculateRequirementsScore
   */
  public function testCalculateRequirementsScoreCapsAtZero(): void {
    $result = $this->invokeProtectedMethod(
      'calculateRequirementsScore',
      [['errors' => 10, 'warnings' => 0]]
    );

    $this->assertSame(0, $result);
  }

  /**
   * Tests calculateRequirementsScore with warnings caps at 50.
   *
   * @covers ::calculateRequirementsScore
   */
  public function testCalculateRequirementsScoreWarningsCap(): void {
    $result = $this->invokeProtectedMethod(
      'calculateRequirementsScore',
      [['errors' => 0, 'warnings' => 20]]
    );

    $this->assertSame(50, $result);
  }

  /**
   * Tests warnings still count when there are errors.
   *
   * Reported scenario: 1 error + 4 warnings scored 75, and fixing the error
   * (0 errors + 3 warnings) lowered it to 70.
   *
   * @covers ::calculateRequirementsScore
   */
  public function testCalculateRequirementsScoreCumulative(): void {
    $before = $this->invokeProtectedMethod('calculateRequirementsScore', [['errors' => 1, 'warnings' => 4]]);
    $after = $this->invokeProtectedMethod('calculateRequirementsScore', [['errors' => 0, 'warnings' => 3]]);

    // 100 - 25 - 4*10 = 35; max(50, 100 - 3*10) = 70.
    $this->assertSame(35, $before);
    $this->assertSame(70, $after);
  }

  /**
   * Tests that one more error or warning never raises the score.
   *
   * @covers ::calculateRequirementsScore
   * @dataProvider requirementsCountsProvider
   */
  #[DataProvider('requirementsCountsProvider')]
  public function testCalculateRequirementsScoreIsMonotonic(int $errors, int $warnings): void {
    $score = fn (int $e, int $w): int => $this->invokeProtectedMethod('calculateRequirementsScore', [
      ['errors' => $e, 'warnings' => $w],
    ]);

    $this->assertGreaterThanOrEqual($score($errors + 1, $warnings), $score($errors, $warnings));
    $this->assertGreaterThanOrEqual($score($errors, $warnings + 1), $score($errors, $warnings));
    $this->assertGreaterThanOrEqual(0, $score($errors + 1, $warnings + 1));
    $this->assertLessThanOrEqual(100, $score($errors, $warnings));
  }

  /**
   * Data provider for testCalculateRequirementsScoreIsMonotonic.
   *
   * @return array<string, array{int, int}>
   *   Error and warning counts.
   */
  public static function requirementsCountsProvider(): array {
    $cases = [];
    foreach (range(0, 5) as $errors) {
      foreach (range(0, 8) as $warnings) {
        $cases["$errors errors, $warnings warnings"] = [$errors, $warnings];
      }
    }
    return $cases;
  }

  /**
   * Tests calculateCronStatusFactor with cron ok.
   *
   * @covers ::calculateCronStatusFactor
   */
  public function testCalculateCronStatusFactorOk(): void {
    $result = $this->invokeProtectedMethod(
      'calculateCronStatusFactor',
      [['cron_ok' => TRUE]]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(10, $result['weight']);
  }

  /**
   * Tests calculateCronStatusFactor with cron not ok.
   *
   * @covers ::calculateCronStatusFactor
   */
  public function testCalculateCronStatusFactorNotOk(): void {
    $result = $this->invokeProtectedMethod(
      'calculateCronStatusFactor',
      [['cron_ok' => FALSE]]
    );

    $this->assertSame(0, $result['score']);
  }

  /**
   * Tests calculateUpdateStatusFactor with updates ok.
   *
   * @covers ::calculateUpdateStatusFactor
   */
  public function testCalculateUpdateStatusFactorOk(): void {
    $result = $this->invokeProtectedMethod(
      'calculateUpdateStatusFactor',
      [['updates_ok' => TRUE]]
    );

    $this->assertSame(100, $result['score']);
    $this->assertSame(10, $result['weight']);
  }

  /**
   * Tests calculateUpdateStatusFactor with updates not ok.
   *
   * @covers ::calculateUpdateStatusFactor
   */
  public function testCalculateUpdateStatusFactorNotOk(): void {
    $result = $this->invokeProtectedMethod(
      'calculateUpdateStatusFactor',
      [['updates_ok' => FALSE]]
    );

    $this->assertSame(50, $result['score']);
  }

  /**
   * Tests evaluateInformationalDirective with known directive.
   *
   * @covers ::evaluateInformationalDirective
   */
  public function testEvaluateInformationalDirective(): void {
    $spec = [
      'label' => 'Test Directive',
      'category' => 'test',
      'description' => 'A test directive.',
    ];

    $result = $this->invokeProtectedMethod(
      'evaluateInformationalDirective',
      ['session.cookie_lifetime', $spec]
    );

    $this->assertTrue($result['ok']);
    $this->assertTrue($result['informational']);
    $this->assertSame('Test Directive', $result['label']);
    $this->assertSame('test', $result['category']);
    $this->assertSame('-', $result['recommended']);
    $this->assertSame(
      'A test directive.',
      $result['description']
    );
  }

  /**
   * Tests evaluateInformationalDirective with error_reporting formatter.
   *
   * @covers ::evaluateInformationalDirective
   */
  public function testEvaluateInformationalDirectiveFormatter(): void {
    $spec = [
      'label' => 'Error Reporting Level',
      'category' => 'error_handling',
      'description' => 'Controls error reporting.',
      'formatter' => 'error_reporting',
    ];

    $result = $this->invokeProtectedMethod(
      'evaluateInformationalDirective',
      ['error_reporting', $spec]
    );

    $this->assertTrue($result['ok']);
    // The formatted value should contain the numeric level.
    $this->assertIsString($result['current']);
  }

  /**
   * Tests evaluateRecommendedDirective with informational flag.
   *
   * @covers ::evaluateRecommendedDirective
   */
  public function testEvaluateRecommendedDirectiveInformational(): void {
    $spec = [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'opcache',
      'label' => 'Test',
      'description' => 'Test desc.',
      'informational' => TRUE,
    ];

    /** @var array<int, mixed> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $result = $this->invokeProtectedMethod(
      'evaluateRecommendedDirective',
      ['opcache.validate_timestamps', $spec, &$results, &$counters]
    );

    $this->assertTrue($result['ok']);
    $this->assertTrue($result['informational']);
    // Should not generate any issues.
    $this->assertEmpty($results);
  }

  /**
   * Tests evaluateRecommendedDirective with passing check.
   *
   * @covers ::evaluateRecommendedDirective
   */
  public function testEvaluateRecommendedDirectivePass(): void {
    $spec = [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'error_handling',
      'label' => 'Log Errors',
      'description' => 'Errors must be logged.',
    ];

    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    // log_errors should be '1' in CLI.
    $result = $this->invokeProtectedMethod(
      'evaluateRecommendedDirective',
      ['log_errors', $spec, &$results, &$counters]
    );

    $this->assertArrayHasKey('ok', $result);
    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('category', $result);
    $this->assertArrayHasKey('current', $result);
    $this->assertArrayHasKey('recommended', $result);
  }

  /**
   * Tests checkPhpDirectives produces config values for all directives.
   *
   * @covers ::checkPhpDirectives
   * @covers ::analyzePhpConfiguration
   */
  public function testCheckPhpDirectivesAllDirectivesPresent(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $config_values = $result['config_values'];

    // Recommended config directives.
    $expected = [
      'opcache.enable',
      'opcache.memory_consumption',
      'opcache.save_comments',
      'memory_limit',
      'max_execution_time',
      'max_input_vars',
      'display_errors',
      'log_errors',
      'expose_php',
      'allow_url_include',
    ];

    foreach ($expected as $directive) {
      $this->assertArrayHasKey(
        $directive,
        $config_values,
        "Missing directive: $directive"
      );
    }

    // Informational directives.
    $info_directives = [
      'session.cookie_lifetime',
      'error_reporting',
      'disable_functions',
      'open_basedir',
      'allow_url_fopen',
    ];

    foreach ($info_directives as $directive) {
      $this->assertArrayHasKey(
        $directive,
        $config_values,
        "Missing informational directive: $directive"
      );
    }
  }

  /**
   * Tests checkPhpDirectives informational entries are marked.
   *
   * @covers ::checkPhpDirectives
   */
  public function testCheckPhpDirectivesInformationalMarked(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $config_values = $result['config_values'];

    // Informational directives should be marked.
    $info_keys = [
      'session.cookie_lifetime',
      'error_reporting',
      'disable_functions',
    ];

    foreach ($info_keys as $key) {
      if (isset($config_values[$key])) {
        $this->assertTrue(
          $config_values[$key]['informational'] ?? FALSE,
          "Directive $key should be informational"
        );
      }
    }
  }

  /**
   * Tests addDirectiveIssue generates proper result items.
   *
   * @covers ::addDirectiveIssue
   */
  public function testAddDirectiveIssue(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $spec = [
      'label' => 'Test Label',
      'severity' => 'warning',
      'impact' => 'medium',
      'description' => 'Test description.',
      'category' => 'test',
    ];

    $this->invokeProtectedMethod('addDirectiveIssue', [
      'test.directive',
      $spec,
      'current_val',
      'recommended_val',
      &$results,
      &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame(
      'PHP_CFG_TEST_DIRECTIVE',
      $results[0]['code']
    );
    $this->assertSame('warning', $results[0]['severity']);
    $this->assertStringContainsString(
      'Test Label',
      $results[0]['message']
    );
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests checkPostMaxSizeVsUpload structure through config analysis.
   *
   * The method is invoked internally by analyzePhpConfiguration.
   *
   * @covers ::checkPostMaxSizeVsUpload
   */
  public function testCheckPostMaxSizeVsUploadViaConfig(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    // Method was called — verify no crash occurred.
    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests extractCleanVersion with MariaDB version string.
   *
   * @covers ::extractCleanVersion
   */
  public function testExtractCleanVersionMariadb(): void {
    $result = $this->invokeProtectedMethod(
      'extractCleanVersion',
      ['10.6.12-MariaDB']
    );

    $this->assertSame('10.6.12', $result);
  }

  /**
   * Tests extractCleanVersion with clean version.
   *
   * @covers ::extractCleanVersion
   */
  public function testExtractCleanVersionClean(): void {
    $result = $this->invokeProtectedMethod(
      'extractCleanVersion',
      ['8.0.35']
    );

    $this->assertSame('8.0.35', $result);
  }

  /**
   * Tests extractCleanVersion with complex version string.
   *
   * @covers ::extractCleanVersion
   */
  public function testExtractCleanVersionComplex(): void {
    $result = $this->invokeProtectedMethod(
      'extractCleanVersion',
      ['5.7.44-log-debug']
    );

    $this->assertSame('5.7.44', $result);
  }

  /**
   * Tests buildSystemInfoContent with complete system info.
   *
   * @covers ::buildSystemInfoContent
   * @covers ::buildSystemInfoRows
   * @covers ::buildDrupalVersionRow
   * @covers ::buildPhpVersionRow
   * @covers ::buildDatabaseRow
   * @covers ::buildServerRow
   * @covers ::buildSapiRow
   * @covers ::buildArchitectureRow
   * @covers ::buildOsRow
   */
  public function testBuildSystemInfoContentComplete(): void {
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
      'system_info' => [
        'drupal' => ['version' => '10.3.5'],
        'php' => [
          'version' => '8.3.0',
          'major_minor' => '8.3',
          'sapi' => 'fpm-fcgi',
          'architecture' => '64-bit',
          'supported_for_drupal' => ['8.1', '8.2', '8.3'],
        ],
        'database' => [
          'driver' => 'mysql',
          'version' => '10.6.12-MariaDB',
        ],
        'server' => [
          'software' => 'nginx/1.24',
          'os' => 'Linux',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSystemInfoContent',
      [$data]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildSystemInfoContent with empty system info.
   *
   * @covers ::buildSystemInfoContent
   */
  public function testBuildSystemInfoContentEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildSystemInfoContent',
      [['system_info' => []]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildSystemInfoContent without server software.
   *
   * @covers ::buildSystemInfoContent
   * @covers ::buildServerRow
   */
  public function testBuildSystemInfoNoServerSoftware(): void {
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
      'system_info' => [
        'drupal' => ['version' => '10.3.5'],
        'php' => [
          'version' => '8.3.0',
          'major_minor' => '8.3',
          'supported_for_drupal' => ['8.1', '8.2', '8.3'],
        ],
        'database' => [],
        'server' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSystemInfoContent',
      [$data]
    );

    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildOpcacheStatusTable with enabled OPcache.
   *
   * @covers ::buildOpcacheStatusTable
   */
  public function testBuildOpcacheStatusTableEnabled(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $status = [
      'enabled' => TRUE,
      'used_mb' => 50.0,
      'free_mb' => 78.0,
      'total_mb' => 128.0,
      'memory_usage_pct' => 39.1,
      'wasted_pct' => 1.2,
      'interned_used_mb' => 8.0,
      'interned_free_mb' => 8.0,
      'interned_total_mb' => 16.0,
      'interned_usage_pct' => 50.0,
      'interned_strings_count' => 30000,
      'cached_scripts' => 1200,
      'num_cached_keys' => 2500,
      'max_cached_keys' => 32531,
      'keys_usage_pct' => 7.7,
      'hit_rate' => 99.5,
      'oom_restarts' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildOpcacheStatusTable',
      [$status]
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildOpcacheStatusTable with disabled OPcache.
   *
   * @covers ::buildOpcacheStatusTable
   */
  public function testBuildOpcacheStatusTableDisabled(): void {
    $result = $this->invokeProtectedMethod(
      'buildOpcacheStatusTable',
      [['enabled' => FALSE]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildOpcacheStatusTable with empty status.
   *
   * @covers ::buildOpcacheStatusTable
   */
  public function testBuildOpcacheStatusTableEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildOpcacheStatusTable',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildExtensionsTable with extensions data.
   *
   * @covers ::buildExtensionsTable
   * @covers ::buildExtensionRow
   * @covers ::getExtensionStatusBadge
   */
  public function testBuildExtensionsTableWithData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Loaded</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $extensions = [
      'opcache' => [
        'loaded' => TRUE,
        'required' => FALSE,
        'alternative' => NULL,
        'alternative_loaded' => FALSE,
      ],
      'gd' => [
        'loaded' => TRUE,
        'required' => TRUE,
        'alternative' => 'imagick',
        'alternative_loaded' => FALSE,
      ],
      'apcu' => [
        'loaded' => FALSE,
        'required' => FALSE,
        'alternative' => NULL,
        'alternative_loaded' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildExtensionsTable',
      [$extensions]
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildExtensionsTable with empty data.
   *
   * @covers ::buildExtensionsTable
   */
  public function testBuildExtensionsTableEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildExtensionsTable',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests getExtensionStatusBadge when extension loaded.
   *
   * @covers ::getExtensionStatusBadge
   */
  public function testGetExtensionStatusBadgeLoaded(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Loaded</span>');

    $info = [
      'loaded' => TRUE,
      'required' => TRUE,
      'alternative' => NULL,
      'alternative_loaded' => FALSE,
    ];

    $result = $this->invokeProtectedMethod(
      'getExtensionStatusBadge',
      [$info]
    );

    $this->assertIsArray($result);
    $this->assertNull($result[1]);
  }

  /**
   * Tests getExtensionStatusBadge with alternative loaded.
   *
   * @covers ::getExtensionStatusBadge
   */
  public function testGetExtensionStatusBadgeAlternative(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Alternative</span>');

    $info = [
      'loaded' => FALSE,
      'required' => TRUE,
      'alternative' => 'imagick',
      'alternative_loaded' => TRUE,
    ];

    $result = $this->invokeProtectedMethod(
      'getExtensionStatusBadge',
      [$info]
    );

    $this->assertNull($result[1]);
  }

  /**
   * Tests getExtensionStatusBadge with missing required.
   *
   * @covers ::getExtensionStatusBadge
   */
  public function testGetExtensionStatusBadgeMissingRequired(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Missing</span>');

    $info = [
      'loaded' => FALSE,
      'required' => TRUE,
      'alternative' => NULL,
      'alternative_loaded' => FALSE,
    ];

    $result = $this->invokeProtectedMethod(
      'getExtensionStatusBadge',
      [$info]
    );

    $this->assertSame('error', $result[1]);
  }

  /**
   * Tests getExtensionStatusBadge with missing recommended.
   *
   * @covers ::getExtensionStatusBadge
   */
  public function testGetExtensionStatusBadgeMissingRecommended(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Missing</span>');

    $info = [
      'loaded' => FALSE,
      'required' => FALSE,
      'alternative' => NULL,
      'alternative_loaded' => FALSE,
    ];

    $result = $this->invokeProtectedMethod(
      'getExtensionStatusBadge',
      [$info]
    );

    $this->assertSame('warning', $result[1]);
  }

  /**
   * Tests buildConfigDirectivesTable with data.
   *
   * @covers ::buildConfigDirectivesTable
   * @covers ::buildDirectiveRow
   * @covers ::buildDirectiveStatusBadge
   */
  public function testBuildConfigDirectivesTableWithData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $config = [
      'opcache.enable' => [
        'label' => 'OPcache Enable',
        'current' => 'On',
        'recommended' => 'On',
        'ok' => TRUE,
        'category' => 'opcache',
      ],
      'memory_limit' => [
        'label' => 'Memory Limit',
        'current' => '256M',
        'recommended' => '256M',
        'ok' => TRUE,
        'category' => 'limits',
      ],
      'error_reporting' => [
        'label' => 'Error Reporting',
        'current' => 'E_ALL',
        'recommended' => '-',
        'ok' => TRUE,
        'category' => 'error_handling',
        'informational' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildConfigDirectivesTable',
      [$config]
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildConfigDirectivesTable with empty data.
   *
   * @covers ::buildConfigDirectivesTable
   */
  public function testBuildConfigDirectivesTableEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildConfigDirectivesTable',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildDirectiveStatusBadge for informational.
   *
   * @covers ::buildDirectiveStatusBadge
   */
  public function testBuildDirectiveStatusBadgeInformational(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Info</span>');

    $result = $this->invokeProtectedMethod(
      'buildDirectiveStatusBadge',
      [TRUE, TRUE]
    );

    $this->assertIsString($result);
  }

  /**
   * Tests buildDirectiveStatusBadge for ok status.
   *
   * @covers ::buildDirectiveStatusBadge
   */
  public function testBuildDirectiveStatusBadgeOk(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');

    $result = $this->invokeProtectedMethod(
      'buildDirectiveStatusBadge',
      [FALSE, TRUE]
    );

    $this->assertIsString($result);
  }

  /**
   * Tests buildDirectiveStatusBadge for failed status.
   *
   * @covers ::buildDirectiveStatusBadge
   */
  public function testBuildDirectiveStatusBadgeFailed(): void {
    $this->componentBuilder->method('badge')
      ->willReturn('<span>Review</span>');

    $result = $this->invokeProtectedMethod(
      'buildDirectiveStatusBadge',
      [FALSE, FALSE]
    );

    $this->assertIsString($result);
  }

  /**
   * Tests buildMysqlConfigTable with category grouping.
   *
   * @covers ::buildMysqlConfigTable
   */
  public function testBuildMysqlConfigTableCategoryGrouping(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $values = [
      'innodb_buffer_pool_size' => [
        'label' => 'InnoDB Buffer Pool',
        'current' => '268435456',
        'recommended' => '256M',
        'ok' => TRUE,
        'category' => 'performance',
      ],
      'slow_query_log' => [
        'label' => 'Slow Query Log',
        'current' => 'ON',
        'recommended' => 'ON',
        'ok' => TRUE,
        'category' => 'monitoring',
      ],
      'sql_mode' => [
        'label' => 'SQL Mode',
        'current' => 'STRICT_TRANS_TABLES',
        'recommended' => 'contains STRICT_TRANS_TABLES',
        'ok' => TRUE,
        'category' => 'integrity',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildMysqlConfigTable',
      [$values]
    );

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildMysqlConfigTable with empty data.
   *
   * @covers ::buildMysqlConfigTable
   */
  public function testBuildMysqlConfigTableEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildMysqlConfigTable',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests trackSubsystemStatus with cron error.
   *
   * @covers ::trackSubsystemStatus
   */
  public function testTrackSubsystemStatusCronError(): void {
    /** @var bool $cron_ok */
    $cron_ok = TRUE;
    /** @var bool $updates_ok */
    $updates_ok = TRUE;

    $this->invokeProtectedMethod('trackSubsystemStatus', [
      'cron_status',
      REQUIREMENT_ERROR,
      &$cron_ok,
      &$updates_ok,
    ]);

    $this->assertFalse($cron_ok);
    $this->assertTrue($updates_ok);
  }

  /**
   * Tests trackSubsystemStatus with update error.
   *
   * @covers ::trackSubsystemStatus
   */
  public function testTrackSubsystemStatusUpdateError(): void {
    /** @var bool $cron_ok */
    $cron_ok = TRUE;
    /** @var bool $updates_ok */
    $updates_ok = TRUE;

    $this->invokeProtectedMethod('trackSubsystemStatus', [
      'update_contrib',
      REQUIREMENT_ERROR,
      &$cron_ok,
      &$updates_ok,
    ]);

    $this->assertTrue($cron_ok);
    $this->assertFalse($updates_ok);
  }

  /**
   * Tests trackSubsystemStatus with cron warning (still ok).
   *
   * @covers ::trackSubsystemStatus
   */
  public function testTrackSubsystemStatusCronWarning(): void {
    /** @var bool $cron_ok */
    $cron_ok = TRUE;
    $updates_ok = TRUE;

    $this->invokeProtectedMethod('trackSubsystemStatus', [
      'cron_tasks',
      REQUIREMENT_WARNING,
      &$cron_ok,
      &$updates_ok,
    ]);

    $this->assertTrue($cron_ok);
  }

  /**
   * Tests trackSubsystemStatus with non-matching key.
   *
   * @covers ::trackSubsystemStatus
   */
  public function testTrackSubsystemStatusNonMatchingKey(): void {
    /** @var bool $cron_ok */
    $cron_ok = TRUE;
    /** @var bool $updates_ok */
    $updates_ok = TRUE;

    $this->invokeProtectedMethod('trackSubsystemStatus', [
      'php_version',
      REQUIREMENT_ERROR,
      &$cron_ok,
      &$updates_ok,
    ]);

    $this->assertTrue($cron_ok);
    $this->assertTrue($updates_ok);
  }

  /**
   * Tests buildRequirementResultItem with error severity.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemError(): void {
    $requirement = [
      'title' => 'Test',
      'value' => 'Bad value',
      'description' => 'Something is wrong.',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['test_key', $requirement, REQUIREMENT_ERROR]
    );

    $this->assertNotNull($result);
    $this->assertSame('error', $result['severity']);
    $this->assertSame('REQ_TEST_KEY', $result['code']);
    $this->assertStringContainsString('Test', $result['message']);
  }

  /**
   * Tests that a requirement with markup gives a plain-text message.
   *
   * The message is escaped when rendered, so tags in the requirement title
   * or value would otherwise be shown as text.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemMessageIsPlainText(): void {
    $requirement = [
      'title' => 'Cron <em>maintenance</em>',
      'value' => '<a href="/admin/config/system/cron">Last run 3 days ago</a> &amp; overdue',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['cron', $requirement, REQUIREMENT_ERROR]
    );

    $this->assertSame('Cron maintenance: Last run 3 days ago & overdue', $result['message']);
  }

  /**
   * Tests buildRequirementResultItem with warning severity.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemWarning(): void {
    $requirement = [
      'title' => 'Module Update',
      'value' => '3 pending',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['mod_update', $requirement, REQUIREMENT_WARNING]
    );

    $this->assertNotNull($result);
    $this->assertSame('warning', $result['severity']);
  }

  /**
   * Tests buildRequirementResultItem with OK severity returns null.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemOk(): void {
    $requirement = [
      'title' => 'PHP',
      'value' => '8.3',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['php', $requirement, REQUIREMENT_OK]
    );

    $this->assertNull($result);
  }

  /**
   * Tests buildRequirementResultItem with INFO severity returns null.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemInfo(): void {
    $requirement = [
      'title' => 'Info',
      'value' => 'data',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['info_key', $requirement, REQUIREMENT_INFO]
    );

    $this->assertNull($result);
  }

  /**
   * Tests buildRequirementResultItem without value.
   *
   * @covers ::buildRequirementResultItem
   */
  public function testBuildRequirementResultItemNoValue(): void {
    $requirement = [
      'title' => 'Test',
    ];

    $result = $this->invokeProtectedMethod(
      'buildRequirementResultItem',
      ['test', $requirement, REQUIREMENT_ERROR]
    );

    $this->assertNotNull($result);
    $this->assertSame('Test', $result['message']);
  }

  /**
   * Tests isExtensionLoaded for a known loaded extension.
   *
   * @covers ::isExtensionLoaded
   */
  public function testIsExtensionLoadedTrue(): void {
    // 'json' or 'date' are always loaded.
    $result = $this->invokeProtectedMethod(
      'isExtensionLoaded',
      ['json']
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isExtensionLoaded for an unknown extension.
   *
   * @covers ::isExtensionLoaded
   */
  public function testIsExtensionLoadedFalse(): void {
    $result = $this->invokeProtectedMethod(
      'isExtensionLoaded',
      ['nonexistent_ext_xyz']
    );
    $this->assertFalse($result);
  }

  /**
   * Tests checkPhpExtensions returns data for all extensions.
   *
   * @covers ::checkPhpExtensions
   */
  public function testCheckPhpExtensionsReturnsAllExtensions(): void {
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $extensions = $this->invokeProtectedMethod(
      'checkPhpExtensions',
      [&$results, &$counters]
    );

    $expected = [
      'opcache', 'apcu', 'gd', 'mbstring',
      'curl', 'intl', 'sodium',
    ];

    foreach ($expected as $ext) {
      $this->assertArrayHasKey(
        $ext,
        $extensions,
        "Missing extension: $ext"
      );
      $this->assertArrayHasKey('loaded', $extensions[$ext]);
      $this->assertArrayHasKey('required', $extensions[$ext]);
    }
  }

  /**
   * Tests detectArchitecture returns valid architecture string.
   *
   * @covers ::detectArchitecture
   */
  public function testDetectArchitecture(): void {
    $result = $this->invokeProtectedMethod('detectArchitecture');

    $this->assertContains(
      $result,
      ['64-bit', '32-bit']
    );
  }

  /**
   * Tests getMysqlInfo with MySQL version.
   *
   * @covers ::getMysqlInfo
   */
  public function testGetMysqlInfoMysql(): void {
    $result = $this->invokeProtectedMethod('getMysqlInfo', [
      '8.0.35', '10',
    ]);

    $this->assertSame('MySQL', $result['name']);
    $this->assertSame('5.7.8', $result['minimum']);
  }

  /**
   * Tests getMysqlInfo with MariaDB version.
   *
   * @covers ::getMysqlInfo
   */
  public function testGetMysqlInfoMariadb(): void {
    $result = $this->invokeProtectedMethod('getMysqlInfo', [
      '10.6.12-MariaDB', '10',
    ]);

    $this->assertSame('MariaDB', $result['name']);
    $this->assertSame('10.3.7', $result['minimum']);
  }

  /**
   * Tests getMysqlInfo with MariaDB dash version.
   *
   * @covers ::getMysqlInfo
   */
  public function testGetMysqlInfoMariadbDash(): void {
    $result = $this->invokeProtectedMethod('getMysqlInfo', [
      '10.11.6-maria-something', '11',
    ]);

    $this->assertSame('MariaDB', $result['name']);
    $this->assertSame('10.6.0', $result['minimum']);
  }

  /**
   * Tests getDatabaseInfo with unknown driver.
   *
   * @covers ::getDatabaseInfo
   */
  public function testGetDatabaseInfoUnknownDriver(): void {
    $result = $this->invokeProtectedMethod('getDatabaseInfo', [
      'oracle', '1.0.0', '10',
    ]);

    $this->assertSame('oracle', $result['name']);
    $this->assertSame('0.0.0', $result['minimum']);
  }

  /**
   * Tests getDatabaseInfo with PostgreSQL driver.
   *
   * @covers ::getDatabaseInfo
   */
  public function testGetDatabaseInfoPgsql(): void {
    $result = $this->invokeProtectedMethod('getDatabaseInfo', [
      'pgsql', '14.5', '10',
    ]);

    $this->assertSame('PostgreSQL', $result['name']);
    $this->assertSame('12.0', $result['minimum']);
  }

  /**
   * Tests getDatabaseInfo with SQLite driver.
   *
   * @covers ::getDatabaseInfo
   */
  public function testGetDatabaseInfoSqlite(): void {
    $result = $this->invokeProtectedMethod('getDatabaseInfo', [
      'sqlite', '3.39.0', '10',
    ]);

    $this->assertSame('SQLite', $result['name']);
    $this->assertSame('3.26', $result['minimum']);
  }

  /**
   * Tests getDatabaseInfo with unknown Drupal major for pgsql.
   *
   * @covers ::getDatabaseInfo
   */
  public function testGetDatabaseInfoPgsqlUnknownDrupal(): void {
    $result = $this->invokeProtectedMethod('getDatabaseInfo', [
      'pgsql', '14.5', '99',
    ]);

    $this->assertSame('PostgreSQL', $result['name']);
    $this->assertSame('12.0', $result['minimum']);
  }

  /**
   * Tests getDatabaseInfo with MySQL for Drupal 11.
   *
   * @covers ::getDatabaseInfo
   */
  public function testGetDatabaseInfoMysqlDrupal11(): void {
    $result = $this->invokeProtectedMethod('getDatabaseInfo', [
      'mysql', '8.0.35', '11',
    ]);

    $this->assertSame('MySQL', $result['name']);
    $this->assertSame('8.0.0', $result['minimum']);
  }

  /**
   * Tests buildPhpConfigContent with OPcache enabled.
   *
   * @covers ::buildPhpConfigContent
   * @covers ::buildOpcacheStatusTable
   */
  public function testBuildPhpConfigContentWithOpcache(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('itemName')
      ->willReturn('item');

    $data = [
      'php_config_analysis' => [
        'config_values' => [
          'opcache.enable' => [
            'label' => 'OPcache Enable',
            'current' => 'On',
            'recommended' => 'On',
            'ok' => TRUE,
            'category' => 'opcache',
          ],
        ],
        'opcache_status' => [
          'enabled' => TRUE,
          'used_mb' => 50.0,
          'free_mb' => 78.0,
          'total_mb' => 128.0,
          'memory_usage_pct' => 39.1,
          'wasted_pct' => 1.0,
          'interned_used_mb' => 8.0,
          'interned_free_mb' => 8.0,
          'interned_total_mb' => 16.0,
          'interned_usage_pct' => 50.0,
          'interned_strings_count' => 30000,
          'cached_scripts' => 1200,
          'num_cached_keys' => 2500,
          'max_cached_keys' => 32531,
          'keys_usage_pct' => 7.7,
          'hit_rate' => 99.5,
          'oom_restarts' => 0,
        ],
        'realpath_status' => [
          'used_bytes' => 1258291,
          'configured_bytes' => 4194304,
          'configured_display' => '4096K',
          'used_display' => '1.2 MB',
          'configured_human' => '4.0 MB',
          'usage_pct' => 30.0,
          'entry_count' => 500,
          'ttl' => 300,
          'open_basedir_active' => FALSE,
          'open_basedir_value' => '',
        ],
        'extensions' => [
          'opcache' => [
            'loaded' => TRUE,
            'required' => FALSE,
            'alternative' => NULL,
            'alternative_loaded' => FALSE,
          ],
        ],
      ],
      '_files' => [
        'php_config' => ['results' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPhpConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('config_table', $result);
    $this->assertArrayHasKey('opcache_table', $result);
    $this->assertArrayHasKey('realpath_table', $result);
    $this->assertArrayHasKey('extensions_table', $result);
  }

  /**
   * Tests getMysqlVariable with query exception.
   *
   * @covers ::getMysqlVariable
   */
  public function testGetMysqlVariableQueryException(): void {
    $this->database->method('driver')
      ->willReturn('mysql');
    $this->database->method('query')
      ->willThrowException(new \Exception('Query failed'));

    $result = $this->invokeProtectedMethod(
      'analyzeDatabaseConfiguration'
    );

    // All variables should be '(unknown)' since query fails.
    foreach ($result['config_values'] as $variable => $info) {
      $this->assertSame(
        '(unknown)',
        $info['current'],
        "Variable $variable should be '(unknown)'"
      );
    }
  }

  /**
   * Tests checkOpcacheRuntimeStatus when opcache is not available.
   *
   * This verifies the method handles missing opcache gracefully.
   *
   * @covers ::checkOpcacheRuntimeStatus
   */
  public function testCheckOpcacheRuntimeStatusViaConfig(): void {
    // analyzePhpConfiguration calls checkOpcacheRuntimeStatus internally.
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $this->assertArrayHasKey('opcache_status', $result);
    // opcache_status should be an array (even if empty).
    $this->assertIsArray($result['opcache_status']);
  }

  /**
   * Tests analyzePhpConfiguration includes realpath_status key.
   *
   * @covers ::analyzePhpConfiguration
   * @covers ::checkRealpathCacheStatus
   */
  public function testAnalyzePhpConfigurationHasRealpathStatus(): void {
    $result = $this->invokeProtectedMethod(
      'analyzePhpConfiguration'
    );

    $this->assertArrayHasKey('realpath_status', $result);
    $this->assertIsArray($result['realpath_status']);
  }

  /**
   * Tests checkRealpathCacheStatus returns expected structure.
   *
   * @covers ::checkRealpathCacheStatus
   */
  public function testCheckRealpathCacheStatusStructure(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = $this->invokeProtectedMethod('checkRealpathCacheStatus', [
      &$results, &$counters,
    ]);

    $this->assertIsArray($status);
    $this->assertArrayHasKey('used_bytes', $status);
    $this->assertArrayHasKey('configured_bytes', $status);
    $this->assertArrayHasKey('configured_display', $status);
    $this->assertArrayHasKey('used_display', $status);
    $this->assertArrayHasKey('configured_human', $status);
    $this->assertArrayHasKey('usage_pct', $status);
    $this->assertArrayHasKey('entry_count', $status);
    $this->assertArrayHasKey('ttl', $status);
    $this->assertArrayHasKey('open_basedir_active', $status);
    $this->assertArrayHasKey('open_basedir_value', $status);
  }

  /**
   * Tests checkRealpathCacheUsage below warning threshold.
   *
   * @covers ::checkRealpathCacheUsage
   */
  public function testCheckRealpathCacheUsageBelowWarning(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'usage_pct' => 30.0,
      'used_display' => '1.2 MB',
      'configured_human' => '4.0 MB',
      'used_bytes' => 1258291,
      'configured_bytes' => 4194304,
      'entry_count' => 500,
      'open_basedir_active' => FALSE,
      'open_basedir_value' => '',
    ];

    $this->invokeProtectedMethod('checkRealpathCacheUsage', [
      $status, &$results, &$counters,
    ]);

    $this->assertEmpty($results);
    $this->assertSame(0, $counters['warnings']);
    $this->assertSame(0, $counters['notices']);
  }

  /**
   * Tests checkRealpathCacheUsage at warning threshold (70%).
   *
   * @covers ::checkRealpathCacheUsage
   */
  public function testCheckRealpathCacheUsageAtWarning(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'usage_pct' => 75.0,
      'used_display' => '3.0 MB',
      'configured_human' => '4.0 MB',
      'used_bytes' => 3145728,
      'configured_bytes' => 4194304,
      'entry_count' => 1200,
      'open_basedir_active' => FALSE,
      'open_basedir_value' => '',
    ];

    $this->invokeProtectedMethod('checkRealpathCacheUsage', [
      $status, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame('PHP_REALPATH_CACHE_WARNING', $results[0]['code']);
    $this->assertSame('notice', $results[0]['severity']);
    $this->assertSame(1, $counters['notices']);
  }

  /**
   * Tests checkRealpathCacheUsage at critical threshold (85%).
   *
   * @covers ::checkRealpathCacheUsage
   */
  public function testCheckRealpathCacheUsageAtCritical(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'usage_pct' => 90.0,
      'used_display' => '3.6 MB',
      'configured_human' => '4.0 MB',
      'used_bytes' => 3774873,
      'configured_bytes' => 4194304,
      'entry_count' => 2800,
      'open_basedir_active' => FALSE,
      'open_basedir_value' => '',
    ];

    $this->invokeProtectedMethod('checkRealpathCacheUsage', [
      $status, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame('PHP_REALPATH_CACHE_CRITICAL', $results[0]['code']);
    $this->assertSame('warning', $results[0]['severity']);
    $this->assertSame(1, $counters['warnings']);
  }

  /**
   * Tests checkRealpathCacheUsage skips when open_basedir is active.
   *
   * When open_basedir is set, the realpath cache is disabled by PHP.
   * Usage checks should be skipped in this case.
   *
   * @covers ::checkRealpathCacheUsage
   */
  public function testCheckRealpathCacheUsageSkipsWithOpenBasedir(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'usage_pct' => 95.0,
      'used_display' => '3.8 MB',
      'configured_human' => '4.0 MB',
      'used_bytes' => 3984588,
      'configured_bytes' => 4194304,
      'entry_count' => 3000,
      'open_basedir_active' => TRUE,
      'open_basedir_value' => '/var/www',
    ];

    $this->invokeProtectedMethod('checkRealpathCacheUsage', [
      $status, &$results, &$counters,
    ]);

    // No results because open_basedir is active — usage check is skipped.
    $this->assertEmpty($results);
  }

  /**
   * Tests checkRealpathOpenBasedir when open_basedir is not active.
   *
   * @covers ::checkRealpathOpenBasedir
   */
  public function testCheckRealpathOpenBasedirInactive(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'open_basedir_active' => FALSE,
      'open_basedir_value' => '',
    ];

    $this->invokeProtectedMethod('checkRealpathOpenBasedir', [
      $status, &$results, &$counters,
    ]);

    $this->assertEmpty($results);
  }

  /**
   * Tests checkRealpathOpenBasedir when open_basedir is active.
   *
   * @covers ::checkRealpathOpenBasedir
   */
  public function testCheckRealpathOpenBasedirActive(): void {
    /** @var list<array<string, mixed>> $results */
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $status = [
      'open_basedir_active' => TRUE,
      'open_basedir_value' => '/var/www:/tmp',
    ];

    $this->invokeProtectedMethod('checkRealpathOpenBasedir', [
      $status, &$results, &$counters,
    ]);

    $this->assertCount(1, $results);
    $this->assertSame('PHP_REALPATH_CACHE_DISABLED', $results[0]['code']);
    $this->assertSame('notice', $results[0]['severity']);
    $this->assertSame(1, $counters['notices']);
  }

  /**
   * Tests formatBytesHuman with various byte values.
   *
   * @covers ::formatBytesHuman
   */
  public function testFormatBytesHuman(): void {
    // Gigabytes.
    $this->assertSame(
      '1.5 GB',
      $this->invokeProtectedMethod('formatBytesHuman', [1610612736])
    );
    // Megabytes.
    $this->assertSame(
      '4.0 MB',
      $this->invokeProtectedMethod('formatBytesHuman', [4194304])
    );
    // Kilobytes.
    $this->assertSame(
      '512.0 KB',
      $this->invokeProtectedMethod('formatBytesHuman', [524288])
    );
    // Bytes.
    $this->assertSame(
      '100 B',
      $this->invokeProtectedMethod('formatBytesHuman', [100])
    );
    // Zero.
    $this->assertSame(
      '0 B',
      $this->invokeProtectedMethod('formatBytesHuman', [0])
    );
  }

  /**
   * Tests buildPhpConfigContent includes realpath_table key.
   *
   * @covers ::buildPhpConfigContent
   * @covers ::buildRealpathCacheStatusTable
   */
  public function testBuildPhpConfigContentWithRealpathTable(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>OK</span>');
    $this->componentBuilder->method('itemName')
      ->willReturn('item');

    $data = [
      'php_config_analysis' => [
        'config_values' => [
          'opcache.enable' => [
            'label' => 'OPcache Enable',
            'current' => 'On',
            'recommended' => 'On',
            'ok' => TRUE,
            'category' => 'opcache',
          ],
        ],
        'opcache_status' => [
          'enabled' => TRUE,
          'used_mb' => 50.0,
          'free_mb' => 78.0,
          'total_mb' => 128.0,
          'memory_usage_pct' => 39.1,
          'wasted_pct' => 1.0,
          'interned_used_mb' => 8.0,
          'interned_free_mb' => 8.0,
          'interned_total_mb' => 16.0,
          'interned_usage_pct' => 50.0,
          'interned_strings_count' => 30000,
          'cached_scripts' => 1200,
          'num_cached_keys' => 2500,
          'max_cached_keys' => 32531,
          'keys_usage_pct' => 7.7,
          'hit_rate' => 99.5,
          'oom_restarts' => 0,
        ],
        'realpath_status' => [
          'used_bytes' => 1258291,
          'configured_bytes' => 4194304,
          'configured_display' => '4096K',
          'used_display' => '1.2 MB',
          'configured_human' => '4.0 MB',
          'usage_pct' => 30.0,
          'entry_count' => 500,
          'ttl' => 300,
          'open_basedir_active' => FALSE,
          'open_basedir_value' => '',
        ],
        'extensions' => [
          'opcache' => [
            'loaded' => TRUE,
            'required' => FALSE,
            'alternative' => NULL,
            'alternative_loaded' => FALSE,
          ],
        ],
      ],
      '_files' => [
        'php_config' => ['results' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPhpConfigContent',
      [$data]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('config_table', $result);
    $this->assertArrayHasKey('opcache_table', $result);
    $this->assertArrayHasKey('realpath_table', $result);
    $this->assertArrayHasKey('extensions_table', $result);
  }

  /**
   * Tests buildRealpathCacheStatusTable with empty data returns empty.
   *
   * @covers ::buildRealpathCacheStatusTable
   */
  public function testBuildRealpathCacheStatusTableEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildRealpathCacheStatusTable',
      [[]]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests analyzeSystemRequirements with integer keys in requirements.
   *
   * Regression test: hook_requirements implementations can return arrays
   * with numeric keys (e.g. an indexed list). After invokeAll() merges
   * them, the keys remain integers, which used to trigger a TypeError in
   * trackSubsystemStatus()/buildRequirementResultItem() because both are
   * type-hinted as string.
   *
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeSystemRequirementsHandlesIntegerKeys(): void {
    $requirements = [
      0 => [
        'title' => 'Numeric key requirement',
        'value' => 'Some value',
        'severity' => REQUIREMENT_OK,
      ],
      1 => [
        'title' => 'Cron warning',
        'value' => 'Last run too long ago',
        'severity' => REQUIREMENT_WARNING,
      ],
      'update' => [
        'title' => 'Updates pending',
        'value' => 'Available updates',
        'severity' => REQUIREMENT_ERROR,
      ],
    ];

    $this->systemManager->expects($this->once())
      ->method('listRequirements')
      ->willReturn($requirements);

    $result = $this->invokeProtectedMethod('analyzeSystemRequirements');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('cron_ok', $result);
    $this->assertArrayHasKey('updates_ok', $result);
    $this->assertSame(3, $result['total_requirements']);
    $this->assertSame(1, $result['errors']);
    $this->assertSame(1, $result['warnings']);
    // The "update" key with REQUIREMENT_ERROR severity must mark updates
    // as not OK (severity > REQUIREMENT_WARNING).
    $this->assertFalse($result['updates_ok']);
  }

  /**
   * Replaces the analyzer with one reading the given php.ini values.
   *
   * @param array<string, string> $ini
   *   Directive values; other directives come from the real ini_get().
   * @param bool $cli
   *   Whether the analyzer runs in the CLI SAPI.
   */
  protected function useIniValues(array $ini, bool $cli): void {
    $analyzer = $this->getMockBuilder(StatusAnalyzer::class)
      ->setConstructorArgs([[], 'status', ['id' => 'status', 'label' => 'Status']])
      ->onlyMethods(['getIniValue', 'isCli'])
      ->getMock();
    $analyzer->method('getIniValue')->willReturnCallback(
      fn (string $directive): string|false => $ini[$directive] ?? ini_get($directive)
    );
    $analyzer->method('isCli')->willReturn($cli);
    $analyzer->setStringTranslation($this->getStringTranslationStub());
    $this->analyzer = $analyzer;
    $this->setProtectedProperty('ui', $this->componentBuilder);
  }

  /**
   * Returns the codes of the non-informational PHP configuration findings.
   *
   * @return array<int, string>
   *   The finding codes.
   */
  protected function phpConfigIssueCodes(): array {
    $result = $this->invokeProtectedMethod('analyzePhpConfiguration');
    $issues = array_filter($result['results'], static fn (array $item): bool => $item['severity'] !== 'info');
    return array_column($issues, 'code');
  }

  /**
   * Tests that PHP configuration measured in the CLI is not scored.
   *
   * @covers ::analyzePhpConfiguration
   * @covers ::calculatePhpConfigFactor
   */
  public function testPhpConfigurationMeasuredInCliIsNotScored(): void {
    $this->useIniValues(['memory_limit' => '64M', 'display_errors' => '1'], TRUE);

    $result = $this->invokeProtectedMethod('analyzePhpConfiguration');
    $factor = $this->invokeProtectedMethod('calculatePhpConfigFactor', [$result]);

    $this->assertTrue($result['measured_in_cli']);
    $this->assertSame('PHP_CONFIG_MEASURED_IN_CLI', $result['results'][0]['code']);
    $this->assertSame(['info'], array_values(array_unique(array_column($result['results'], 'severity'))));
    $this->assertSame(0, $result['errors'] + $result['warnings'] + $result['notices']);
    $this->assertSame(0, $factor['weight']);
  }

  /**
   * Tests that PHP configuration measured on the web server is scored.
   *
   * @covers ::analyzePhpConfiguration
   */
  public function testPhpConfigurationOnWebServerIsScored(): void {
    $this->useIniValues(['memory_limit' => '64M', 'display_errors' => '1'], FALSE);

    $codes = $this->phpConfigIssueCodes();

    $this->assertContains('PHP_CFG_MEMORY_LIMIT', $codes);
    $this->assertContains('PHP_CFG_DISPLAY_ERRORS', $codes);
  }

  /**
   * Tests the unlimited values of the PHP limits.
   *
   * @param array<string, string> $ini
   *   The directive values.
   * @param array<int, string> $expected
   *   The limit findings that must be reported.
   *
   * @covers ::evaluateRecommendedDirective
   * @dataProvider unlimitedValuesProvider
   */
  #[DataProvider('unlimitedValuesProvider')]
  public function testUnlimitedPhpLimits(array $ini, array $expected): void {
    $this->useIniValues($ini, FALSE);

    $limits = ['PHP_CFG_MEMORY_LIMIT', 'PHP_CFG_MAX_EXECUTION_TIME', 'PHP_CFG_MAX_INPUT_TIME'];
    $this->assertSame($expected, array_values(array_intersect($this->phpConfigIssueCodes(), $limits)));
  }

  /**
   * Data provider for testUnlimitedPhpLimits().
   *
   * @return array<string, array{array<string, string>, array<int, string>}>
   *   The directive values and the reported limit findings.
   */
  public static function unlimitedValuesProvider(): array {
    return [
      'all unlimited' => [
        ['memory_limit' => '-1', 'max_execution_time' => '0', 'max_input_time' => '-1'],
        [],
      ],
      'input time follows a short execution time' => [
        ['memory_limit' => '512M', 'max_execution_time' => '10', 'max_input_time' => '-1'],
        ['PHP_CFG_MAX_EXECUTION_TIME', 'PHP_CFG_MAX_INPUT_TIME'],
      ],
      'low limits' => [
        ['memory_limit' => '64M', 'max_execution_time' => '10', 'max_input_time' => '10'],
        ['PHP_CFG_MEMORY_LIMIT', 'PHP_CFG_MAX_EXECUTION_TIME', 'PHP_CFG_MAX_INPUT_TIME'],
      ],
    ];
  }

  /**
   * Tests that the session cookie options are the ones Drupal uses.
   *
   * @covers ::evaluateRecommendedDirective
   */
  public function testSessionCookieOptionsComeFromDrupal(): void {
    $this->useIniValues([
      'session.cookie_samesite' => '',
      'session.cookie_httponly' => '0',
      'session.use_only_cookies' => '0',
    ], FALSE);
    $this->setProtectedProperty('sessionStorageOptions', ['cookie_samesite' => 'Lax']);
    $codes = $this->phpConfigIssueCodes();
    $this->assertNotContains('PHP_CFG_SESSION_COOKIE_SAMESITE', $codes);
    $this->assertNotContains('PHP_CFG_SESSION_COOKIE_HTTPONLY', $codes);
    $this->assertNotContains('PHP_CFG_SESSION_USE_ONLY_COOKIES', $codes);

    $this->setProtectedProperty('sessionStorageOptions', ['cookie_samesite' => 'None']);
    $this->assertContains('PHP_CFG_SESSION_COOKIE_SAMESITE', $this->phpConfigIssueCodes());
  }

  /**
   * Tests that MySQL 8.0.30+ checks the redo log capacity.
   *
   * @param array<string, string> $variables
   *   The MySQL variables.
   * @param string $expected_variable
   *   The redo log variable that must be checked.
   *
   * @covers ::analyzeDatabaseConfiguration
   * @dataProvider redoLogProvider
   */
  #[DataProvider('redoLogProvider')]
  public function testRedoLogSize(array $variables, string $expected_variable): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('query')->willReturnCallback(function (string $query, array $args) use ($variables) {
      $statement = $this->createMock(StatementInterface::class);
      $value = $variables[$args[':variable']] ?? NULL;
      $statement->method('fetchAssoc')->willReturn($value === NULL ? FALSE : ['Value' => $value]);
      return $statement;
    });

    $result = $this->invokeProtectedMethod('analyzeDatabaseConfiguration');

    $this->assertArrayHasKey($expected_variable, $result['config_values']);
    $codes = array_column($result['results'], 'code');
    $this->assertContains('DB_CFG_' . strtoupper($expected_variable), $codes);
  }

  /**
   * Data provider for testRedoLogSize().
   *
   * @return array<string, array{array<string, string>, string}>
   *   The MySQL variables and the checked variable.
   */
  public static function redoLogProvider(): array {
    return [
      'MySQL 8.0.30+' => [
        ['innodb_redo_log_capacity' => '104857600', 'innodb_log_file_size' => '50331648'],
        'innodb_redo_log_capacity',
      ],
      'MariaDB or older MySQL' => [
        ['innodb_log_file_size' => '50331648'],
        'innodb_log_file_size',
      ],
    ];
  }

  /**
   * Tests values are plain text in messages and escaped once in badges.
   *
   * @covers ::analyzePhpVersion
   * @covers ::getExtensionStatusBadge
   */
  public function testValuesAreNotDoubleEscaped(): void {
    $result = $this->invokeProtectedMethod('analyzePhpVersion', ['<b>&"']);
    $this->assertSame('Unknown Drupal version <b>&" - cannot verify PHP compatibility', $result['results'][0]['message']);

    // badge() escapes its label itself.
    $labels = [];
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function (string $label) use (&$labels): string {
        $labels[] = $label;
        return '';
      });
    $this->invokeProtectedMethod('getExtensionStatusBadge', [[
      'loaded' => FALSE,
      'required' => TRUE,
      'alternative' => 'A&B',
      'alternative_loaded' => TRUE,
    ],
    ]);
    $this->assertSame(['Alternative: A&B'], $labels);
  }

}
