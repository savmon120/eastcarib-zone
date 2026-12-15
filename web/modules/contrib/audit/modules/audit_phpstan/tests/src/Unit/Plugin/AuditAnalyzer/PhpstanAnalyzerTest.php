<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_phpstan\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_phpstan\Plugin\AuditAnalyzer\PhpstanAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\UrlGeneratorInterface;

/**
 * Unit tests for PhpstanAnalyzer plugin.
 *
 * Tests the PHPStan static analysis including PHPStan installation checks,
 * type error detection, score calculation,
 * configuration form handling, and entity mapping.
 *
 * @coversDefaultClass \Drupal\audit_phpstan\Plugin\AuditAnalyzer\PhpstanAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class PhpstanAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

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
   * The mocked logger factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The mocked logger channel.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $loggerChannel;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_phpstan\Plugin\AuditAnalyzer\PhpstanAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Links to routes, such as the audit settings page, are generated
    // through the URL generator.
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturn('/admin/reports/audit/settings');
    $container = new ContainerBuilder();
    $container->set('url_generator', $url_generator);
    \Drupal::setContainer($container);

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->loggerChannel = $this->createMock(LoggerChannelInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $this->loggerFactory->method("get")
      ->with("audit_phpstan")
      ->willReturn($this->loggerChannel);

    $plugin_definition = [
      "id" => "phpstan",
      "label" => "PHPStan Analysis",
      "description" => "Runs PHPStan static analysis to detect potential bugs and type errors.",
      "menu_title" => "PHPStan",
      "output_directory" => "phpstan",
      "weight" => 2,
    ];

    $this->analyzer = new PhpstanAnalyzer(
      [],
      "phpstan",
      $plugin_definition,
    );

    $this->setProtectedProperty("configFactory", $this->configFactory);
    $this->setProtectedProperty("entityTypeManager", $this->entityTypeManager);
    $this->setProtectedProperty("moduleHandler", $this->moduleHandler);
    $this->setProtectedProperty("loggerFactory", $this->loggerFactory);
    $this->setProtectedProperty("ui", $this->componentBuilder);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method("translateString")
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $phpstanValues
   *   PHPStan configuration key-value pairs.
   * @param array<string, mixed> $auditValues
   *   Audit configuration key-value pairs.
   */
  protected function setUpConfig(array $phpstanValues = [], array $auditValues = []): void {
    $phpstanConfig = $this->createMock(ImmutableConfig::class);
    $phpstanConfig->method("get")
      ->willReturnCallback(fn(string $key) => $phpstanValues[$key] ?? NULL);

    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method("get")
      ->willReturnCallback(fn(string $key) => $auditValues[$key] ?? NULL);

    $this->configFactory->method("get")
      ->willReturnCallback(function (string $key) use ($phpstanConfig, $auditConfig) {
        return match ($key) {
          "audit_phpstan.settings" => $phpstanConfig,
          "audit.settings" => $auditConfig,
          default => NULL,
        };
      });
  }

  /**
   * Tests analyze when PHPStan is not installed.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWhenPhpstanNotInstalled(): void {
    $this->setUpConfig();

    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      protected function findBinary(string $name): ?string {
        return NULL;
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("score", $result);
    $this->assertArrayHasKey("stats", $result);
    $this->assertFalse($result["stats"]["available"]);
    $this->assertArrayHasKey("installation_instructions", $result["stats"]);
  }

  /**
   * Tests analyze when no code is found to analyze.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWhenNoCodeFound(): void {
    $this->setUpConfig(
      [],
      ["scan_directories" => ""]
    );

    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {

        return "/vendor/bin/" . $name;
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("score", $result);
    $this->assertTrue($result["stats"]["available"]);
    $this->assertTrue($result["stats"]["no_code"]);
  }

  /**
   * Tests analyze with perfect code (no errors).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithPerfectCode(): void {
    $this->setUpConfig(
      ["level" => 5],
      ["scan_directories" => "web/modules/custom"]
    );

    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {

        return "/vendor/bin/" . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   Scan directories.
       */
      protected function getScanDirectories($audit_config): array {
        return ["/var/www/html/web/modules/custom"];
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $paths
       *   Paths to scan.
       */
      protected function countFilesInPaths(array $paths): int {
        return 10;
      }

      /**
       * {@inheritdoc}
       *
       * @param string $phpstan_path
       *   Path to the phpstan binary.
       * @param array<string, mixed> $config
       *   The phpstan configuration.
       * @param string|null $directory
       *   The extension directory, if any.
       * @param string|null $extension_neon
       *   The extension configuration file, if any.
       *
       * @return array<string, mixed>
       *   The analysis results.
       */
      protected function runPhpstan(string $phpstan_path, array $config, ?string $directory = NULL, ?string $extension_neon = NULL): array {
        return [
          "errors_by_file" => [],
          "total_errors" => 0,
        ];
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("score", $result);
    $this->assertEquals(100, $result["score"]["overall"]);
    $this->assertEquals(100, $result["score"]["factors"]["type_errors"]["score"]);
    $this->assertEquals(100, $result["score"]["factors"]["undefined_issues"]["score"]);
  }

  /**
   * Tests analyze with violations found.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithViolations(): void {
    $this->setUpConfig(
      ["level" => 5, "respect_project_config" => FALSE],
      ["scan_directories" => "web/modules/custom"]
    );

    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {

        return "/vendor/bin/" . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   Scan directories.
       */
      protected function getScanDirectories($audit_config): array {
        return ["/var/www/html/web/modules/custom"];
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $paths
       *   Paths to scan.
       */
      protected function countFilesInPaths(array $paths): int {
        return 10;
      }

      /**
       * {@inheritdoc}
       *
       * @param string $phpstan_path
       *   Path to the phpstan binary.
       * @param array<string, mixed> $config
       *   The phpstan configuration.
       * @param string|null $directory
       *   The extension directory, if any.
       * @param string|null $extension_neon
       *   The extension configuration file, if any.
       *
       * @return array<string, mixed>
       *   The analysis results.
       */
      protected function runPhpstan(string $phpstan_path, array $config, ?string $directory = NULL, ?string $extension_neon = NULL): array {
        return [
          "errors_by_file" => [
            "web/modules/custom/test.module" => [
              [
                "line" => 10,
                "message" => "Parameter expects string, int given.",
                "identifier" => "argument.type",
                "tip" => NULL,
              ],
              [
                "line" => 15,
                "message" => "Call to undefined function undefined_function().",
                "identifier" => "function.notFound",
                "tip" => NULL,
              ],
            ],
          ],
          "total_errors" => 2,
        ];
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey("_files", $result);
    $this->assertArrayHasKey("type_errors", $result["_files"]);
    $this->assertArrayNotHasKey("deprecation_errors", $result["_files"]);
    $this->assertArrayHasKey("undefined_errors", $result["_files"]);
    $this->assertSame(1, $result["_files"]["type_errors"]["summary"]["errors"]);
    $this->assertSame(1, $result["_files"]["undefined_errors"]["summary"]["errors"]);
    $this->assertArrayHasKey("score", $result);
    $this->assertLessThan(100, $result["score"]["overall"]);
    $this->assertGreaterThan(0, $result["stats"]["total_errors"]);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey("type_errors", $checks);
    $this->assertArrayNotHasKey("deprecation_issues", $checks);
    $this->assertArrayHasKey("undefined_issues", $checks);
    $this->assertArrayHasKey("environment_status", $checks);

    $this->assertEquals("Type Errors", $checks["type_errors"]["label"]);
    $this->assertEquals("type_errors", $checks["type_errors"]["file_key"]);
    $this->assertTrue($checks["type_errors"]["affects_score"]);

    $this->assertSame(70, $checks["type_errors"]["weight"]);
    $this->assertSame(30, $checks["undefined_issues"]["weight"]);

    $this->assertEquals("PHPStan Environment", $checks["environment_status"]["label"]);
    $this->assertEquals("environment", $checks["environment_status"]["file_key"]);
    $this->assertFalse($checks["environment_status"]["affects_score"]);

    $this->assertArrayHasKey("project_config", $checks);
    $this->assertEquals("project_config", $checks["project_config"]["file_key"]);
    $this->assertFalse($checks["project_config"]["affects_score"]);
  }

  /**
   * Tests parsing the level from a phpstan.neon body.
   *
   * @covers ::parsePhpstanLevel
   * @dataProvider providerPhpstanLevel
   */
  #[DataProvider('providerPhpstanLevel')]
  public function testParsePhpstanLevel(string $neon, ?int $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod("parsePhpstanLevel", [$neon]));
  }

  /**
   * Data provider for testParsePhpstanLevel.
   *
   * @return array<string, array{0: string, 1: int|null}>
   *   Test cases.
   */
  public static function providerPhpstanLevel(): array {
    return [
      "declared level" => ["parameters:\n  level: 6\n  paths:\n    - web\n", 6],
      "level zero" => ["parameters:\n  level: 0\n", 0],
      "no level" => ["parameters:\n  paths:\n    - web\n", NULL],
      "empty file" => ["", NULL],
    ];
  }

  /**
   * Tests counting baseline entries from a phpstan-baseline.neon body.
   *
   * @covers ::countBaselineEntries
   * @dataProvider providerBaselineEntries
   */
  #[DataProvider('providerBaselineEntries')]
  public function testCountBaselineEntries(string $neon, int $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod("countBaselineEntries", [$neon]));
  }

  /**
   * Data provider for testCountBaselineEntries.
   *
   * @return array<string, array{0: string, 1: int}>
   *   Test cases.
   */
  public static function providerBaselineEntries(): array {
    $with_counts = <<<NEON
parameters:
  ignoreErrors:
    -
      message: "#^Some error\$#"
      count: 3
      path: src/A.php
    -
      message: "#^Other error\$#"
      count: 2
      path: src/B.php
NEON;
    $without_counts = <<<NEON
parameters:
  ignoreErrors:
    - message: "#^Some error\$#"
    - message: "#^Other error\$#"
NEON;
    return [
      "sums count lines" => [$with_counts, 5],
      "falls back to message entries" => [$without_counts, 2],
      "empty baseline" => ["", 0],
    ];
  }

  /**
   * Tests detectProjectConfig returns empty data without an app root.
   *
   * @covers ::detectProjectConfig
   */
  public function testDetectProjectConfigWithoutAppRoot(): void {
    $data = $this->invokeProtectedMethod("detectProjectConfig");

    $this->assertNull($data["config_file"]);
    $this->assertNull($data["level"]);
    $this->assertNull($data["baseline_file"]);
    $this->assertSame(0, $data["baseline_entries"]);
  }

  /**
   * Tests checkRequirements when PHPStan is missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsPhpstanMissing(): void {
    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      protected function findBinary(string $name): ?string {
        return NULL;
      }

    };
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();
    $this->assertEmpty($warnings);
  }

  /**
   * Tests checkRequirements when extensions are missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsExtensionsMissing(): void {
    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {

        return "/vendor/bin/" . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<string, array<string, string>>
       *   Extensions lists.
       */
      protected function detectInstalledExtensions(): array {
        return [
          "installed" => ["phpstan/phpstan" => "Core PHPStan tool"],
          "missing" => [
            "mglaman/phpstan-drupal" => "Drupal-specific rules",
          ],
        ];
      }

    };
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $this->assertNotEmpty($warnings);
    $found = FALSE;
    foreach ($warnings as $warning) {
      if (str_contains($warning, "Missing recommended packages")) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue($found);
  }

  /**
   * Tests checkRequirements when all requirements are met.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsAllMet(): void {
    $analyzer = new class($this->analyzer) extends PhpstanAnalyzer {

      public function __construct(PhpstanAnalyzer $parent) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {

        return "/vendor/bin/" . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<string, array<string, string>>
       *   Extensions lists.
       */
      protected function detectInstalledExtensions(): array {
        return [
          "installed" => [
            "phpstan/phpstan" => "Core PHPStan tool",
            "mglaman/phpstan-drupal" => "Drupal-specific rules",
          ],
          "missing" => [],
        ];
      }

    };
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();
    $this->assertEmpty($warnings);
  }

  /**
   * Tests calculateScores with no issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresNoIssues(): void {
    $stats = [
      "files_analyzed" => 10,
      "type_errors_count" => 0,
      "undefined_count" => 0,
    ];

    $result = $this->invokeProtectedMethod("calculateScores", [$stats]);

    $this->assertEquals(100, $result["overall"]);
    $this->assertEquals(100, $result["factors"]["type_errors"]["score"]);
    $this->assertEquals(100, $result["factors"]["undefined_issues"]["score"]);
  }

  /**
   * Tests calculateScores with type errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithTypeErrors(): void {
    $stats = [
      "files_analyzed" => 10,
      "type_errors_count" => 5,
      "undefined_count" => 0,
    ];

    $result = $this->invokeProtectedMethod("calculateScores", [$stats]);

    $this->assertSame(0, $result["factors"]["type_errors"]["score"]);
    $this->assertSame(30, $result["overall"]);
  }

  /**
   * Tests calculateScores with mixed issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresMixedIssues(): void {
    $stats = [
      "files_analyzed" => 20,
      "type_errors_count" => 2,
      "undefined_count" => 4,
    ];

    $result = $this->invokeProtectedMethod("calculateScores", [$stats]);

    $this->assertSame(75, $result["factors"]["type_errors"]["score"]);
    $this->assertSame(50, $result["factors"]["undefined_issues"]["score"]);
    $this->assertSame(68, $result["overall"]);
  }

  /**
   * Tests createEmptyScores.
   *
   * @covers ::createEmptyScores
   */
  public function testCreateEmptyScores(): void {
    $result = $this->invokeProtectedMethod("createEmptyScores", ["PHPStan not found"]);

    $this->assertEquals(0, $result["overall"]);
    $this->assertEquals(0, $result["factors"]["type_errors"]["score"]);
    $this->assertSame(70, $result["factors"]["type_errors"]["weight"]);
    $this->assertSame(30, $result["factors"]["undefined_issues"]["weight"]);
    $this->assertArrayNotHasKey("deprecations", $result["factors"]);
    $this->assertEquals("PHPStan not found", $result["factors"]["type_errors"]["description"]);
  }

  /**
   * Tests createPerfectScores.
   *
   * @covers ::createPerfectScores
   */
  public function testCreatePerfectScores(): void {
    $result = $this->invokeProtectedMethod("createPerfectScores", []);

    $this->assertEquals(100, $result["overall"]);
    $this->assertEquals(100, $result["factors"]["type_errors"]["score"]);
    $this->assertEquals(100, $result["factors"]["undefined_issues"]["score"]);
    $this->assertArrayNotHasKey("deprecations", $result["factors"]);
    $this->assertStringContainsString("No custom code", $result["factors"]["type_errors"]["description"]);
  }

  /**
   * Tests buildConfigurationForm structure.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormStructure(): void {
    $this->setUpConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey("basic", $form);
    $this->assertArrayHasKey("level", $form["basic"]);
    $this->assertArrayHasKey("memory_limit", $form["basic"]);
    $this->assertArrayHasKey("max_errors_display", $form["basic"]);

    $this->assertArrayHasKey("ignore_options", $form);
    $this->assertArrayNotHasKey("skip_deprecations", $form["ignore_options"]);
    $this->assertArrayHasKey("skip_phpdoc_types", $form["ignore_options"]);
    $this->assertArrayHasKey("skip_entity_mapping", $form["ignore_options"]);

    $this->assertArrayHasKey("entity_mapping", $form);
    $this->assertArrayHasKey("custom_entity_mapping", $form["entity_mapping"]);

    $this->assertArrayHasKey("advanced", $form);
    $this->assertArrayHasKey("report_unmatched_ignored_errors", $form["advanced"]);
    $this->assertArrayHasKey("ignore_errors", $form["advanced"]);
  }

  /**
   * Tests that code examples in descriptions are kept out of t().
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormDescriptionExamples(): void {
    $this->setUpConfig();
    $this->componentBuilder->method("explanation")
      ->willReturnCallback(fn(array $parts): array => ["#theme" => "audit_explanation", "#parts" => $parts]);

    $form = $this->analyzer->buildConfigurationForm([]);

    $mapping = $form["entity_mapping"]["custom_entity_mapping"]["#description"]["#parts"];
    $this->assertSame('my_custom_entity: Drupal\my_module\Entity\MyCustomEntity', $mapping["example"]);
    $this->assertStringNotContainsString("Example", (string) $mapping["text"]);

    $ignore = $form["advanced"]["ignore_errors"]["#description"]["#parts"];
    $this->assertSame('#Access to an undefined property Drupal\\\\Core\\\\Entity\\\\EntityInterface::\\$field_name#', $ignore["example"]);
    $this->assertSame("Patterns of errors to ignore (one per line). Use regular expressions.", (string) $ignore["text"]);
    $this->assertSame("This is useful for known false positives or errors you plan to fix later.", (string) $ignore[0]["text"]);
  }

  /**
   * Tests buildConfigurationForm default values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormDefaults(): void {
    $this->setUpConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertEquals(5, $form["basic"]["level"]["#default_value"]);
    $this->assertEquals("512M", $form["basic"]["memory_limit"]["#default_value"]);
    $this->assertEquals(500, $form["basic"]["max_errors_display"]["#default_value"]);
    $this->assertFalse($form["ignore_options"]["skip_phpdoc_types"]["#default_value"]);
    $this->assertFalse($form["ignore_options"]["skip_entity_mapping"]["#default_value"]);
  }

  /**
   * Tests processConfigurationValue for excluded_paths_info.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueExcludedPathsInfo(): void {
    $result = $this->analyzer->processConfigurationValue("excluded_paths_info", "some value");
    $this->assertNull($result);
  }

  /**
   * Tests processConfigurationValue passes through other values.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePassthrough(): void {
    $this->assertEquals("test", $this->analyzer->processConfigurationValue("level", "test"));
    $this->assertEquals(5, $this->analyzer->processConfigurationValue("level", 5));
  }

  /**
   * Tests truncateMessage method.
   *
   * @covers ::truncateMessage
   */
  public function testTruncateMessage(): void {
    $short = $this->invokeProtectedMethod("truncateMessage", ["Short", 100]);
    $this->assertEquals("Short", $short);

    $long = str_repeat("a", 200);
    $truncated = $this->invokeProtectedMethod("truncateMessage", [$long, 100]);
    $this->assertEquals(100, strlen($truncated));
    $this->assertStringEndsWith("...", $truncated);
  }

  /**
   * Tests buildCheckContent for type_errors check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentForTypeErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'type_errors' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'TYPE_ERROR',
              'message' => 'Parameter expects string, int given',
              'details' => [
                'file' => 'test.php',
                'line' => 10,
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('type_errors', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests that PHPStan deprecation messages are dropped, not rerouted.
   *
   * @covers ::parsePhpstanOutput
   */
  public function testDeprecationMessagesAreDroppedFromParsedOutput(): void {
    $json = json_encode([
      'totals' => ['errors' => 0, 'file_errors' => 4],
      'files' => [
        'web/modules/custom/a.php' => [
          'errors' => 2,
          'messages' => [
            ['message' => 'Call to deprecated function foo().', 'line' => 3, 'identifier' => 'function.deprecated'],
            [
              'message' => 'Parameter #1 $a of function bar expects string, int given.',
              'line' => 7,
              'identifier' => 'argument.type',
            ],
          ],
        ],
        'web/modules/custom/b.php' => [
          'errors' => 2,
          'messages' => [
            [
              'message' => 'Call to deprecated method baz() of class Qux.',
              'line' => 4,
              'identifier' => 'method.deprecated',
            ],
            ['message' => 'Use of Foo is discouraged.', 'line' => 9, 'identifier' => 'class.deprecated'],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $errors_by_file = [];
    $total_errors = 0;
    $method = new \ReflectionMethod($this->analyzer, 'parsePhpstanOutput');
    $method->invokeArgs($this->analyzer, [$json, &$errors_by_file, &$total_errors]);

    $this->assertSame(1, $total_errors);
    $this->assertSame([
      'web/modules/custom/a.php' => [
        [
          'line' => 7,
          'message' => 'Parameter #1 $a of function bar expects string, int given.',
          'identifier' => 'argument.type',
          'tip' => NULL,
        ],
      ],
    ], $errors_by_file);
  }

  /**
   * Tests the decision between PHPStan errors and deprecations.
   *
   * The identifier decides when it is present; the message only when the
   * identifier is empty or missing.
   *
   * @covers ::parsePhpstanOutput
   */
  public function testDeprecationDecisionUsesTheIdentifier(): void {
    $context_key_message = 'Providing context definitions via the "context" key is deprecated in Drupal 8.7.x.';
    $messages = [
      ['message' => 'Call to an undefined method Foo::isDeprecated().', 'line' => 1, 'identifier' => 'method.notFound'],
      ['message' => 'Call to deprecated function foo().', 'line' => 2, 'identifier' => ''],
      [
        'message' => $context_key_message,
        'line' => 3,
        'identifier' => 'pluginAnnotationContextDefinitions.useContextDefinitionsKey',
      ],
      ['message' => 'Call to deprecated function bar().', 'line' => 4],
      ['message' => 'Class DeprecationsAnalyzer not found.', 'line' => 5, 'identifier' => 'class.notFound'],
    ];
    $json = json_encode([
      'totals' => ['errors' => 0, 'file_errors' => 5],
      'files' => ['web/modules/custom/a.php' => ['errors' => 5, 'messages' => $messages]],
    ], JSON_THROW_ON_ERROR);

    $errors_by_file = [];
    $total_errors = 0;
    $method = new \ReflectionMethod($this->analyzer, 'parsePhpstanOutput');
    $method->invokeArgs($this->analyzer, [$json, &$errors_by_file, &$total_errors]);

    $this->assertSame(2, $total_errors);
    /** @var array<string, array<int, array<string, mixed>>> $by_file */
    $by_file = $errors_by_file;
    $this->assertSame([1, 5], array_column($by_file['web/modules/custom/a.php'], 'line'));
  }

  /**
   * Tests that the environment status points to the Deprecations audit.
   *
   * @covers ::buildCheckContent
   * @covers ::buildEnvironmentStatusContent
   */
  public function testEnvironmentStatusPointsToDeprecationsAudit(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn($content): array => ['#markup' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn(array $cells): array => ['cells' => $cells]);
    $this->componentBuilder->method('table')
      ->willReturnCallback(fn(array $headers, array $rows): array => ['rows' => $rows]);

    $result = $this->analyzer->buildCheckContent('environment_status', ['_files' => [], 'stats' => []]);

    $rows = array_map(
      fn(array $row): array => array_map(fn(array $cell): string => (string) $cell['#markup'], $row['cells']),
      $result['config']['rows']
    );
    $this->assertContains(
      ['Deprecations', 'Deprecated code is reported by the Deprecations audit (module audit_deprecations).'],
      $rows
    );
  }

  /**
   * Tests buildCheckContent for environment_status check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentForEnvironmentStatus(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'environment' => [
          'stats' => [
            'phpstan_path' => '/vendor/bin/phpstan',
            'level' => 5,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('environment_status', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('unknown_check', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildDetailedResults creates proper render array.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResults(): void {
    // Mock all ui methods used by buildDetailedResults.
    $this->componentBuilder->method('calculateCounters')
      ->willReturn([
        'errors' => 1,
        'warnings' => 0,
        'notices' => 0,
        'info' => 0,
        'total' => 1,
      ]);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('counterBadges')
      ->willReturn('<span class="counters">1 error</span>');
    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'score']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'type_errors' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'TYPE_ERROR',
              'message' => 'Type mismatch',
              'details' => ['file' => 'test.php', 'line' => 10],
            ],
          ],
          'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
        ],
      ],
      'stats' => [
        'available' => TRUE,
      ],
      'score' => [
        'overall' => 95,
        'factors' => [
          'type_errors' => ['score' => 95, 'weight' => 70],
        ],
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    // buildDetailedResults returns sections keyed by
    // check_id from getAuditChecks().
    $this->assertArrayHasKey('type_errors', $result);
    $this->assertArrayNotHasKey('deprecation_issues', $result);
  }

  /**
   * Tests buildEnvironmentSection.
   *
   * @covers ::buildEnvironmentSection
   */
  public function testBuildEnvironmentSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');

    $stats = [
      'environment' => [
        'extensions' => [
          'installed' => ['phpstan/phpstan' => 'Core'],
          'missing' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEnvironmentSection', [$stats]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildEnvironmentStatusContent.
   *
   * @covers ::buildEnvironmentStatusContent
   */
  public function testBuildEnvironmentStatusContent(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'environment' => [
          'data' => [
            'extensions' => [
              'installed' => ['phpstan/phpstan' => 'Core'],
              'missing' => [],
            ],
            'config' => ['level' => 5],
            'paths_analyzed' => ['/test'],
            'files_analyzed' => 10,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod('buildEnvironmentStatusContent', [$data]);
    $this->assertIsArray($result);
  }

  /**
   * Tests buildErrorDetailsSection.
   *
   * @covers ::buildErrorDetailsSection
   */
  public function testBuildErrorDetailsSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $error_items = [
      [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Type error',
        'details' => [
          'file' => 'test.php',
          'line' => 10,
          'message' => 'Parameter expects string',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildErrorDetailsSection', [$error_items, 500]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildHowToFixSection.
   *
   * @covers ::buildHowToFixSection
   */
  public function testBuildHowToFixSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $stats = [
      'config' => ['level' => 5],
      'total_errors' => 10,
    ];

    $result = $this->invokeProtectedMethod('buildHowToFixSection', [$stats]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildInstallationSection.
   *
   * @covers ::buildInstallationSection
   */
  public function testBuildInstallationSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $stats = [
      'installation_instructions' => [
        'full_install' => 'composer require --dev phpstan',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildInstallationSection', [$stats]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildPhpstanConfig.
   *
   * @covers ::buildPhpstanConfig
   */
  public function testBuildPhpstanConfig(): void {
    $phpstanConfig = $this->createMock(ImmutableConfig::class);
    $phpstanConfig->method('get')
      ->willReturnCallback(function ($key) {
        return match ($key) {
          'level' => 5,
          'memory_limit' => '512M',
          'max_errors_display' => 500,
          'skip_phpdoc_types' => FALSE,
          'skip_entity_mapping' => FALSE,
          'report_unmatched_ignored_errors' => FALSE,
          'ignore_errors' => '',
          'custom_entity_mapping' => '',
          default => NULL,
        };
      });

    $result = $this->invokeProtectedMethod('buildPhpstanConfig', [$phpstanConfig, ['/test'], ['*Test.php']]);

    $this->assertIsArray($result);
    $this->assertEquals(5, $result['level']);
    $this->assertEquals('512M', $result['memory_limit']);
    $this->assertArrayNotHasKey('check_deprecations', $result);
    $this->assertTrue($result['treat_phpdoc_types_as_certain']);
  }

  /**
   * Tests buildResultItems with no errors.
   *
   * @covers ::buildResultItems
   */
  public function testBuildResultItemsNoErrors(): void {
    $analysis_result = [
      'errors_by_file' => [],
      'total_errors' => 0,
    ];

    $result = $this->invokeProtectedMethod('buildResultItems', [$analysis_result]);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);
    $this->assertEquals('info', $result[0]['severity']);
    $this->assertEquals('PHPSTAN_NO_ERRORS', $result[0]['code']);
  }

  /**
   * Tests buildResultItems with errors.
   *
   * @covers ::buildResultItems
   */
  public function testBuildResultItemsWithErrors(): void {
    $analysis_result = [
      'errors_by_file' => [
        'test.php' => [
          [
            'line' => 10,
            'message' => 'Type error',
            'identifier' => 'argument.type',
            'tip' => NULL,
          ],
        ],
      ],
      'total_errors' => 1,
    ];

    $result = $this->invokeProtectedMethod('buildResultItems', [$analysis_result]);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);
    $this->assertEquals('error', $result[0]['severity']);
    $this->assertEquals('PHPSTAN_ERROR', $result[0]['code']);
    $this->assertEquals('test.php', $result[0]['details']['file']);
  }

  /**
   * Tests buildSingleError.
   *
   * @covers ::buildSingleError
   */
  public function testBuildSingleError(): void {
    $this->componentBuilder->method('code')
      ->willReturn(['#type' => 'code']);

    $details = [
      'line' => 10,
      'message' => 'Type error message',
      'identifier' => 'argument.type',
      'tip' => 'Fix this by using correct type',
      'code_context' => [
        'lines' => [
          ['number' => 9, 'content' => '// context', 'is_highlight' => FALSE],
          ['number' => 10, 'content' => '$x = "test";', 'is_highlight' => TRUE],
        ],
        'highlight_line' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildSingleError', [$details]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertArrayHasKey('location', $result);
    $this->assertArrayHasKey('message', $result);
    $this->assertArrayHasKey('tip', $result);
    $this->assertArrayHasKey('identifier', $result);
    $this->assertArrayHasKey('code', $result);
  }

  /**
   * Tests buildStaticAnalysisErrorsContent with no errors.
   *
   * @covers ::buildStaticAnalysisErrorsContent
   */
  public function testBuildStaticAnalysisErrorsContentNoErrors(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'errors' => [
          'results' => [],
        ],
      ],
      'stats' => [
        'files_analyzed' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildStaticAnalysisErrorsContent', [$data]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildStaticAnalysisErrorsContent with errors.
   *
   * @covers ::buildStaticAnalysisErrorsContent
   */
  public function testBuildStaticAnalysisErrorsContentWithErrors(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'errors' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'PHPSTAN_ERROR',
              'message' => 'Type error',
              'details' => ['file' => 'test.php', 'line' => 10],
            ],
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod('buildStaticAnalysisErrorsContent', [$data]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildStats.
   *
   * @covers ::buildStats
   */
  public function testBuildStats(): void {
    $analysis_result = [
      'errors_by_file' => [
        'test.php' => [
          [
            'message' => 'Deprecated function',
            'identifier' => 'function.deprecated',
          ],
        ],
      ],
      'total_errors' => 1,
    ];

    $paths_analyzed = ['/test'];
    $level = 5;
    $max_display = 500;

    $result = $this->invokeProtectedMethod('buildStats', [$analysis_result, $paths_analyzed, $level, $max_display]);

    $this->assertIsArray($result);
    $this->assertTrue($result['available']);
    $this->assertEquals(1, $result['total_errors']);
    $this->assertArrayNotHasKey('deprecation_count', $result);
    $this->assertEquals(['/test'], $result['paths_analyzed']);
    $this->assertEquals(5, $result['config']['level']);
  }

  /**
   * Tests buildStatsSection.
   *
   * @covers ::buildStatsSection
   */
  public function testBuildStatsSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('number')
      ->willReturn('<span class="number">1</span>');
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');

    $stats = [
      'total_errors' => 1,
      'files_with_errors' => 1,
      'files_analyzed' => 10,
      'paths_analyzed' => ['/test'],
      'config' => ['level' => 5],
    ];

    $result = $this->invokeProtectedMethod('buildStatsSection', [$stats]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests countFilesInPaths.
   *
   * @covers ::countFilesInPaths
   */
  public function testCountFilesInPaths(): void {
    // Create a temporary directory with test files.
    $temp_dir = sys_get_temp_dir() . '/phpstan_test_' . uniqid();
    mkdir($temp_dir);
    file_put_contents($temp_dir . '/test.php', '<?php // test');
    file_put_contents($temp_dir . '/test.module', '<?php // test');

    $result = $this->invokeProtectedMethod('countFilesInPaths', [[$temp_dir]]);

    $this->assertEquals(2, $result);

    // Cleanup.
    unlink($temp_dir . '/test.php');
    unlink($temp_dir . '/test.module');
    rmdir($temp_dir);
  }

  /**
   * Tests createNoCodeResult.
   *
   * @covers ::createNoCodeResult
   */
  public function testCreateNoCodeResult(): void {
    $result = $this->invokeProtectedMethod('createNoCodeResult', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertTrue($result['stats']['available']);
    $this->assertTrue($result['stats']['no_code']);
    $this->assertEquals(100, $result['score']['overall']);
  }

  /**
   * Tests createNotInstalledResult.
   *
   * @covers ::createNotInstalledResult
   */
  public function testCreateNotInstalledResult(): void {
    $result = $this->invokeProtectedMethod('createNotInstalledResult', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertArrayHasKey('installation_instructions', $result['stats']);
    $this->assertEquals(0, $result['score']['overall']);
  }

  /**
   * Tests detectAvailableEntityTypes.
   *
   * @covers ::detectAvailableEntityTypes
   */
  public function testDetectAvailableEntityTypes(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function ($module) {
        return in_array($module, ['node', 'user']);
      });

    $result = $this->invokeProtectedMethod('detectAvailableEntityTypes', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('mappings', $result);
    $this->assertArrayHasKey('details', $result);
    $this->assertIsArray($result['mappings']);
    $this->assertIsArray($result['details']);
  }

  /**
   * Pins the exact output of detectAvailableEntityTypes.
   *
   * @covers ::detectAvailableEntityTypes
   */
  public function testDetectAvailableEntityTypesExactOutput(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn ($module) => in_array($module, ['node', 'user', 'file'], TRUE));

    $this->entityTypeManager->method('getDefinition')
      ->willReturnCallback(function (string $id) {
        if ($id === 'node') {
          $definition = $this->createMock(EntityTypeInterface::class);
          $definition->method('getClass')->willReturn('Custom\\NodeClass');
          return $definition;
        }
        if ($id === 'file') {
          throw new \Exception('boom');
        }
        return NULL;
      });

    $result = $this->invokeProtectedMethod('detectAvailableEntityTypes', []);

    $this->assertSame(['node' => 'Custom\\NodeClass'], $result['mappings']);
    $this->assertSame([
      'node', 'user', 'taxonomy_term', 'file', 'media', 'block_content',
      'menu_link_content', 'comment', 'paragraph', 'webform_submission',
      'commerce_product', 'commerce_order',
    ], array_keys($result['details']));
    $this->assertSame([
      'label' => 'Node (Content)',
      'description' => 'Standard content entities like articles, pages, etc.',
      'module' => 'node',
      'class' => 'Custom\\NodeClass',
      'installed' => TRUE,
      'active' => TRUE,
    ], $result['details']['node']);
    $this->assertSame([
      'label' => 'User',
      'description' => 'User accounts and profiles.',
      'module' => 'user',
      'class' => 'Drupal\\user\\Entity\\User',
      'installed' => TRUE,
      'active' => FALSE,
    ], $result['details']['user']);
    $this->assertSame([
      'label' => 'File',
      'description' => 'Uploaded files and documents.',
      'module' => 'file',
      'class' => 'Drupal\\file\\Entity\\File',
      'installed' => TRUE,
      'active' => FALSE,
    ], $result['details']['file']);
    $this->assertSame([
      'label' => 'Paragraph',
      'description' => 'Paragraphs module entities for structured content.',
      'module' => 'paragraphs',
      'class' => 'Drupal\\paragraphs\\Entity\\Paragraph',
      'installed' => FALSE,
      'active' => FALSE,
    ], $result['details']['paragraph']);
  }

  /**
   * Tests detectDrupalCheck.
   *
   * @covers ::detectDrupalCheck
   */
  public function testDetectDrupalCheck(): void {
    // Test when drupal-check is not found (default test environment).
    $result = $this->invokeProtectedMethod('detectDrupalCheck', []);

    // Should return NULL since drupal-check doesn't exist in test environment.
    $this->assertNull($result);
  }

  /**
   * Tests detectInstalledExtensions.
   *
   * @covers ::detectInstalledExtensions
   */
  public function testDetectInstalledExtensions(): void {
    $result = $this->invokeProtectedMethod('detectInstalledExtensions', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('installed', $result);
    $this->assertArrayHasKey('missing', $result);
    $this->assertIsArray($result['installed']);
    $this->assertIsArray($result['missing']);
  }

  /**
   * Tests detectInstalledExtensions no longer lists the deprecation rules.
   *
   * @covers ::detectInstalledExtensions
   */
  public function testDetectInstalledExtensionsDoesNotListDeprecationRules(): void {
    $result = $this->invokeProtectedMethod('detectInstalledExtensions', []);

    $listed = array_merge(array_keys($result['installed']), array_keys($result['missing']));
    sort($listed);
    $this->assertSame(['mglaman/phpstan-drupal', 'phpstan/extension-installer', 'phpstan/phpstan'], $listed);
  }

  /**
   * Tests extractCodeContext with non-existent file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextNonExistentFile(): void {
    $result = $this->invokeProtectedMethod('extractCodeContext', ['non_existent_file.php', 10]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests extractCodeContext with valid file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextValidFile(): void {
    // Create a temporary file.
    $temp_file = sys_get_temp_dir() . '/test_code_' . uniqid() . '.php';
    $content = "<?php\nline1\nline2\nline3\nline4\nline5\n";
    file_put_contents($temp_file, $content);

    $relative_path = str_replace(DRUPAL_ROOT . '/', '', $temp_file);
    $result = $this->invokeProtectedMethod('extractCodeContext', [$relative_path, 3, 1]);

    // Cleanup.
    unlink($temp_file);

    $this->assertIsArray($result);
    if (!empty($result)) {
      $this->assertArrayHasKey('lines', $result);
      $this->assertArrayHasKey('highlight_line', $result);
    }
  }

  /**
   * Tests findBinary.
   *
   * @covers ::findBinary
   */
  public function testFindBinary(): void {
    // Test finding phpstan binary (will return NULL in test environment).
    $result = $this->invokeProtectedMethod('findBinary', ['phpstan']);

    // Should be NULL or string.
    $this->assertTrue($result === NULL || is_string($result));
  }

  /**
   * Tests findDrupalExtension.
   *
   * @covers ::findDrupalExtension
   */
  public function testFindDrupalExtension(): void {
    $result = $this->invokeProtectedMethod('findDrupalExtension', []);

    // Should return boolean indicating if extension is found.
    $this->assertIsBool($result);
  }

  /**
   * Tests generateNeonConfig.
   *
   * @covers ::generateNeonConfig
   */
  public function testGenerateNeonConfig(): void {
    $config = [
      'level' => 5,
      'paths' => ['/test'],
      'exclude_patterns' => ['*Test.php'],
      'excluded_paths' => [],
      'treat_phpdoc_types_as_certain' => TRUE,
      'report_unmatched_ignored_errors' => FALSE,
      'ignore_errors' => [],
      'entity_mapping' => [],
    ];

    $result = $this->invokeProtectedMethod('generateNeonConfig', [$config]);

    $this->assertIsString($result);
    $this->assertStringContainsString('parameters:', $result);
    $this->assertStringContainsString('level: 5', $result);
  }

  /**
   * Tests getEnvironmentContent.
   *
   * @covers ::getEnvironmentContent
   */
  public function testGetEnvironmentContent(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $stats = [
      'environment' => [
        'extensions' => [
          'installed' => ['phpstan/phpstan' => 'Core'],
          'missing' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('getEnvironmentContent', [$stats]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('packages', $result);
  }

  /**
   * Tests getErrorDetailsContent.
   *
   * @covers ::getErrorDetailsContent
   */
  public function testGetErrorDetailsContent(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('code')
      ->willReturn(['#type' => 'code']);

    $error_items = [
      [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Type error',
        'details' => [
          'file' => 'test.php',
          'line' => 10,
          'message' => 'Parameter expects string',
          'identifier' => 'argument.type',
          'tip' => 'Fix this',
          'code_context' => [
            'lines' => [
              ['number' => 9, 'content' => '// line', 'is_highlight' => FALSE],
              ['number' => 10, 'content' => '$x = 1;', 'is_highlight' => TRUE],
            ],
            'highlight_line' => 10,
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('getErrorDetailsContent', [$error_items, 500]);

    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests getHowToFixContent.
   *
   * @covers ::getHowToFixContent
   */
  public function testGetHowToFixContent(): void {
    $stats = [
      'config' => ['level' => 5],
      'total_errors' => 10,
    ];

    $this->componentBuilder->method('explanation')
      ->willReturnCallback(fn(array $parts): array => ['#theme' => 'audit_explanation', '#parts' => $parts]);

    $result = $this->invokeProtectedMethod('getHowToFixContent', [$stats]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('understand', $result);
    // Each common issue is a label/value pair, not markup inside t().
    $parts = $result['understand']['description']['#parts'];
    $this->assertSame('PHPStan detects potential bugs through static analysis. Common issues include:', (string) $parts['text']);
    $this->assertSame(
      ['Type mismatches:', 'Undefined methods/properties:', 'Dead code:', 'Null pointer issues:'],
      array_map(fn(array $detail): string => (string) $detail['label'], $parts[0]['details'])
    );
    $this->assertSame('Type mismatches:', (string) $parts[0]['details'][0]['label']);
    $this->assertArrayHasKey('fix', $result);
    $this->assertArrayHasKey('verify', $result);
    $this->assertArrayHasKey('resources', $result);
  }

  /**
   * Tests getInstallationContent.
   *
   * @covers ::getInstallationContent
   */
  public function testGetInstallationContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $stats = [
      'installation_instructions' => [
        'full_install' => 'composer require --dev phpstan',
      ],
    ];

    $result = $this->invokeProtectedMethod('getInstallationContent', [$stats]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('warning', $result);
    $this->assertArrayHasKey('step1', $result);
    $this->assertArrayHasKey('packages', $result);
    $this->assertArrayHasKey('step2', $result);
  }

  /**
   * Tests getInstallationInstructions.
   *
   * @covers ::getInstallationInstructions
   */
  public function testGetInstallationInstructions(): void {
    $result = $this->invokeProtectedMethod('getInstallationInstructions', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('full_install', $result);
    $this->assertArrayHasKey('phpstan', $result);
    $this->assertArrayHasKey('drupal_extension', $result);
    $this->assertArrayNotHasKey('deprecation_rules', $result);
    $this->assertArrayNotHasKey('drupal_rector', $result);
    $this->assertStringNotContainsString('deprecation', $result['full_install']);
    $this->assertArrayHasKey('drupal_check', $result);
  }

  /**
   * Tests getPhpstanAnalysisContent when not installed.
   *
   * @covers ::getPhpstanAnalysisContent
   */
  public function testGetPhpstanAnalysisContentNotInstalled(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => [
        'available' => FALSE,
        'installation_instructions' => ['full_install' => 'composer require'],
      ],
    ];

    $result = $this->invokeProtectedMethod('getPhpstanAnalysisContent', [$data]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('installation', $result);
  }

  /**
   * Tests getPhpstanAnalysisContent with no code.
   *
   * @covers ::getPhpstanAnalysisContent
   */
  public function testGetPhpstanAnalysisContentNoCode(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => [
        'available' => TRUE,
        'no_code' => TRUE,
      ],
    ];

    $result = $this->invokeProtectedMethod('getPhpstanAnalysisContent', [$data]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('no_code', $result);
  }

  /**
   * Tests getScanDirectories.
   *
   * @covers ::getScanDirectories
   */
  public function testGetScanDirectories(): void {
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')
      ->with('scan_directories')
      ->willReturn("web/modules/custom\nweb/themes/custom");

    $result = $this->invokeProtectedMethod('getScanDirectories', [$audit_config]);

    $this->assertIsArray($result);
  }

  /**
   * Tests getStatsContent.
   *
   * @covers ::getStatsContent
   */
  public function testGetStatsContent(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('number')
      ->willReturn('<span class="number">1</span>');
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');

    $stats = [
      'total_errors' => 5,
      'files_with_errors' => 2,
      'files_analyzed' => 10,
      'paths_analyzed' => ['/test'],
      'config' => ['level' => 5],
    ];

    $result = $this->invokeProtectedMethod('getStatsContent', [$stats]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests getTypeErrorFix for argument mismatch.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForArgumentMismatch(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorFix', ['Parameter expects string, int given', 'argument.type']);

    $this->assertIsString($result);
    $this->assertStringContainsString('argument', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix for return type.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForReturnType(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorFix', ['Return type string, int returned', 'return.type']);

    $this->assertIsString($result);
    $this->assertStringContainsString('return', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix for nullable.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForNullable(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorFix', ['Variable $x cannot be null', '']);

    $this->assertIsString($result);
    $this->assertStringContainsString('null', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix for missing type.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForMissingType(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorFix', ['Parameter $x has no type', 'missingType']);

    $this->assertIsString($result);
    $this->assertStringContainsString('type', strtolower($result));
  }

  /**
   * Tests getTypeErrorLabel for argument mismatch.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForArgumentMismatch(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorLabel', ['Parameter expects string, int given', 'argument.type']);

    $this->assertIsString($result);
  }

  /**
   * Tests getTypeErrorLabel for return type.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForReturnType(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorLabel', [
      'Method should return string but returns int',
      'return.type',
    ]);

    $this->assertIsString($result);
  }

  /**
   * Tests getTypeErrorTags.
   *
   * @covers ::getTypeErrorTags
   */
  public function testGetTypeErrorTags(): void {
    $result = $this->invokeProtectedMethod('getTypeErrorTags', ['Parameter expects string, int given', 'argument.type']);

    $this->assertIsArray($result);
    $this->assertContains('phpstan', $result);
    $this->assertContains('type-error', $result);
    $this->assertContains('argument', $result);
  }

  /**
   * Tests getTypeErrorsContent with no errors.
   *
   * @covers ::getTypeErrorsContent
   */
  public function testGetTypeErrorsContentNoErrors(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'type_errors' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('getTypeErrorsContent', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getTypeErrorsContent with errors.
   *
   * @covers ::getTypeErrorsContent
   */
  public function testGetTypeErrorsContentWithErrors(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $files = [
      'type_errors' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'TYPE_ERROR',
            'message' => 'Type mismatch',
            'details' => [
              'file' => 'test.php',
              'line' => 10,
              'message' => 'Parameter expects string, int given',
              'identifier' => 'argument.type',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('getTypeErrorsContent', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests getUndefinedFix for undefined method.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForMethod(): void {
    $result = $this->invokeProtectedMethod('getUndefinedFix', ['Call to undefined method', 'method.notFound']);

    $this->assertIsString($result);
    $this->assertStringContainsString('method', strtolower($result));
  }

  /**
   * Tests getUndefinedFix for undefined variable.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForVariable(): void {
    $result = $this->invokeProtectedMethod('getUndefinedFix', ['Undefined variable $foo', 'variable.undefined']);

    $this->assertIsString($result);
    $this->assertStringContainsString('variable', strtolower($result));
  }

  /**
   * Tests getUndefinedFix for undefined property.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForProperty(): void {
    $result = $this->invokeProtectedMethod('getUndefinedFix', ['Undefined property', 'property.notFound']);

    $this->assertIsString($result);
    $this->assertStringContainsString('property', strtolower($result));
  }

  /**
   * Tests getUndefinedIssuesContent with no issues.
   *
   * @covers ::getUndefinedIssuesContent
   */
  public function testGetUndefinedIssuesContentNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'undefined_errors' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('getUndefinedIssuesContent', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getUndefinedIssuesContent with issues.
   *
   * @covers ::getUndefinedIssuesContent
   */
  public function testGetUndefinedIssuesContentWithIssues(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $files = [
      'undefined_errors' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'UNDEFINED',
            'message' => 'Undefined variable',
            'details' => [
              'file' => 'test.php',
              'line' => 10,
              'message' => 'Undefined variable $foo',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('getUndefinedIssuesContent', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests getUndefinedLabel for method.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForMethod(): void {
    $result = $this->invokeProtectedMethod('getUndefinedLabel', ['Call to undefined method Foo::bar()']);

    $this->assertIsString($result);
    $this->assertStringContainsString('method', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for variable.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForVariable(): void {
    $result = $this->invokeProtectedMethod('getUndefinedLabel', ['Undefined variable $foo']);

    $this->assertIsString($result);
    $this->assertStringContainsString('variable', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for property.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForProperty(): void {
    $result = $this->invokeProtectedMethod('getUndefinedLabel', ['Access to an undefined property']);

    $this->assertIsString($result);
    $this->assertStringContainsString('property', strtolower($result));
  }

  /**
   * Tests parsePhpstanOutput.
   *
   * @covers ::parsePhpstanOutput
   */
  public function testParsePhpstanOutput(): void {
    $errors_by_file = [];
    $total_errors = 0;

    $output = json_encode([
      'files' => [
        DRUPAL_ROOT . '/test.php' => [
          'messages' => [
            [
              'line' => 10,
              'message' => 'Type error',
              'identifier' => 'test.error',
              'tip' => 'Fix this',
            ],
          ],
        ],
      ],
    ]);

    $this->invokeProtectedMethod('parsePhpstanOutput', [$output, &$errors_by_file, &$total_errors]);

    $this->assertEquals(1, $total_errors);
    $this->assertArrayHasKey('test.php', $errors_by_file);
  }

  /**
   * Tests parsePhpstanOutput with invalid JSON.
   *
   * @covers ::parsePhpstanOutput
   */
  public function testParsePhpstanOutputInvalidJson(): void {
    $errors_by_file = [];
    $total_errors = 0;

    $output = 'invalid json';

    $this->invokeProtectedMethod('parsePhpstanOutput', [$output, &$errors_by_file, &$total_errors]);

    $this->assertEquals(0, $total_errors);
  }

  /**
   * Tests that runPhpstan reports a run without a JSON report as a failure.
   *
   * A binary that cannot run must not be read as an analysis that found no
   * errors.
   *
   * @covers ::runPhpstan
   */
  public function testRunPhpstanFailureThrows(): void {
    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method('get')
      ->willReturnCallback(function (string $key) {
        if ($key === 'execution_timeout') {
          return 60;
        }
        return NULL;
      });
    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($auditConfig);

    $config = [
      'level' => 5,
      'memory_limit' => '512M',
      'paths' => [],
      'treat_phpdoc_types_as_certain' => TRUE,
      'report_unmatched_ignored_errors' => TRUE,
    ];

    // A PHPStan binary that does not exist produces no report.
    $phpstan_path = '/nonexistent/phpstan';

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('without producing a report');
    $this->invokeProtectedMethod('runPhpstan', [$phpstan_path, $config]);
  }

  /**
   * Tests the result of a failed PHPStan run.
   *
   * @covers ::createAnalysisFailedResult
   * @covers ::buildDetailedResults
   */
  public function testAnalysisFailedResult(): void {
    $this->componentBuilder->expects($this->once())
      ->method('message')
      ->with($this->stringContains('Out of memory'), 'error')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod('createAnalysisFailedResult', ['Out of memory']);

    $this->assertSame(0, $result['score']['overall']);
    $this->assertSame('PHPSTAN_ANALYSIS_FAILED', $result['_files']['errors']['results'][0]['code']);
    $this->assertSame(['analysis_failed' => ['#type' => 'message']], $this->analyzer->buildDetailedResults($result));
  }

  /**
   * Tests buildCheckContent environment_status with missing packages.
   *
   * Verifies that the environment status check covers config table,
   * packages section with both installed/missing packages, and
   * the missing packages warning.
   *
   * @covers ::buildCheckContent
   * @covers ::buildEnvironmentStatusContent
   */
  public function testBuildCheckContentEnvironmentWithMissingPackages(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'environment' => [
          'data' => [
            'extensions' => [
              'installed' => ['phpstan/phpstan' => 'Core PHPStan tool'],
              'missing' => [
                'mglaman/phpstan-drupal' => 'Drupal-specific rules',
              ],
            ],
            'config' => ['level' => 8],
            'paths_analyzed' => ['/var/www/html/web/modules/custom'],
            'files_analyzed' => 25,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->analyzer->buildCheckContent('environment_status', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey('config', $result);
    $this->assertArrayHasKey('packages', $result);
    $this->assertArrayHasKey('missing_warning', $result);
  }

  /**
   * Tests buildCheckContent environment_status falls back to stats.
   *
   * @covers ::buildCheckContent
   * @covers ::buildEnvironmentStatusContent
   */
  public function testBuildCheckContentEnvironmentFallbackToStats(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    // No _files environment data, so it should fall back to stats.
    $data = [
      '_files' => [],
      'stats' => [
        'environment' => [
          'extensions' => [
            'installed' => ['phpstan/phpstan' => 'Core'],
            'missing' => [],
          ],
        ],
        'config' => ['level' => 5],
        'files_analyzed' => 10,
        'paths_analyzed' => ['/var/www/html/web/modules/custom'],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('environment_status', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
    $this->assertArrayHasKey('config', $result);
  }

  /**
   * Tests getTypeErrorsContent triggers buildTypeErrorIssue.
   *
   * @covers ::getTypeErrorsContent
   */
  public function testGetTypeErrorsContentBuildIssueDetail(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $files = [
      'type_errors' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'TYPE_ERROR',
            'message' => 'Argument type mismatch',
            'details' => [
              'file' => 'src/Service/MyService.php',
              'line' => 42,
              'message' => 'Parameter #1 expects string, int given',
              'identifier' => 'argument.type',
              'tip' => 'Check argument types',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'getTypeErrorsContent',
      [$files]
    );
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests getUndefinedIssuesContent triggers buildUndefinedIssue.
   *
   * @covers ::getUndefinedIssuesContent
   */
  public function testGetUndefinedIssuesContentBuildIssueDetail(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $files = [
      'undefined_errors' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'UNDEFINED',
            'message' => 'Undefined method',
            'details' => [
              'file' => 'src/Controller/MyController.php',
              'line' => 30,
              'message' => 'Call to undefined method Foo::bar()',
              'identifier' => 'method.notFound',
              'tip' => '',
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'getUndefinedIssuesContent',
      [$files]
    );
    $this->assertIsArray($result);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests getTypeErrorLabel for nullable type.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForNullable(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorLabel',
      ['Value cannot be null but null given', '']
    );
    $this->assertStringContainsString('Nullable', $result);
  }

  /**
   * Tests getTypeErrorLabel for property type.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForPropertyType(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorLabel',
      ['Property $foo has type string but int assigned', '']
    );
    $this->assertStringContainsString('Property', $result);
  }

  /**
   * Tests getTypeErrorLabel for array/iterable type.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForArrayIterable(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorLabel',
      ['Expected iterable value but got string', '']
    );
    $this->assertStringContainsString('iterable', $result);
  }

  /**
   * Tests getTypeErrorLabel for missing type hint.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelForMissingType(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorLabel',
      ['No type declaration found', 'missingType.parameter']
    );
    $this->assertStringContainsString('Missing', $result);
  }

  /**
   * Tests getTypeErrorLabel generic fallback.
   *
   * @covers ::getTypeErrorLabel
   */
  public function testGetTypeErrorLabelGenericFallback(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorLabel',
      ['Some other error', '']
    );
    $this->assertStringContainsString('error', strtolower($result));
  }

  /**
   * Tests getTypeErrorTags includes nullable tag.
   *
   * @covers ::getTypeErrorTags
   */
  public function testGetTypeErrorTagsNullable(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorTags',
      ['Value cannot be null', '']
    );
    $this->assertContains('nullable', $result);
  }

  /**
   * Tests getTypeErrorTags includes missing-type tag.
   *
   * @covers ::getTypeErrorTags
   */
  public function testGetTypeErrorTagsMissingType(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorTags',
      ['Missing type annotation', 'missingType.return']
    );
    $this->assertContains('missing-type', $result);
  }

  /**
   * Tests getTypeErrorFix for iterable mismatch.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForIterable(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorFix',
      ['Value is expected to be iterable', '']
    );
    $this->assertStringContainsString('iterable', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix for missing type annotation.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForMissingTypeAnnotation(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorFix',
      ['Missing type', 'missingType.return']
    );
    $this->assertStringContainsString('type hint', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix for cannot be null.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixForNull(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorFix',
      ['Value cannot be null', '']
    );
    $this->assertStringContainsString('null', strtolower($result));
  }

  /**
   * Tests getTypeErrorFix generic fallback.
   *
   * @covers ::getTypeErrorFix
   */
  public function testGetTypeErrorFixGeneric(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorFix',
      ['Some other type issue', '']
    );
    $this->assertStringContainsString('type', strtolower($result));
  }

  /**
   * Tests getUndefinedFix for class not found.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForClassNotFound(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedFix',
      ['Class Drupal\\foo\\Bar not found', '']
    );
    $this->assertStringContainsString('class', strtolower($result));
  }

  /**
   * Tests getUndefinedFix for function not found.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForFunctionNotFound(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedFix',
      ['Function my_function not found', '']
    );
    $this->assertStringContainsString('function', strtolower($result));
  }

  /**
   * Tests getUndefinedFix for constant.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixForConstant(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedFix',
      ['Constant MY_CONST is not defined', '']
    );
    $this->assertStringContainsString('constant', strtolower($result));
  }

  /**
   * Tests getUndefinedFix generic fallback.
   *
   * @covers ::getUndefinedFix
   */
  public function testGetUndefinedFixGeneric(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedFix',
      ['Some reference issue', '']
    );
    $this->assertStringContainsString('does not exist', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for class not found.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForClassNotFound(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedLabel',
      ['Class Foo not found']
    );
    $this->assertStringContainsString('not found', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for function not found.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForFunctionNotFound(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedLabel',
      ['Function bar not found']
    );
    $this->assertStringContainsString('not found', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for constant not found.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForConstantNotFound(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedLabel',
      ['Constant MY_CONST not found']
    );
    $this->assertStringContainsString('not found', strtolower($result));
  }

  /**
   * Tests getUndefinedLabel for unknown reference.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelForUnknownReference(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedLabel',
      ['Unknown type hint']
    );
    $this->assertStringContainsString('Unknown', $result);
  }

  /**
   * Tests getUndefinedLabel generic fallback.
   *
   * @covers ::getUndefinedLabel
   */
  public function testGetUndefinedLabelGenericFallback(): void {
    $result = $this->invokeProtectedMethod(
      'getUndefinedLabel',
      ['Some weird error message']
    );
    $this->assertStringContainsString('Undefined', $result);
  }

  /**
   * Tests buildStaticAnalysisErrorsContent with results.
   *
   * @covers ::buildStaticAnalysisErrorsContent
   */
  public function testBuildStaticAnalysisErrorsContentWithResults(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('normalizeSeverity')
      ->willReturn('error');

    $data = [
      '_files' => [
        'errors' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'PHPSTAN_ERROR',
              'message' => 'Type mismatch found',
              'details' => [
                'file' => 'src/MyClass.php',
                'line' => 15,
                'message' => 'Parameter expects string, int given',
                'identifier' => 'argument.type',
                'tip' => 'Fix argument',
              ],
            ],
          ],
        ],
      ],
      'stats' => ['files_analyzed' => 10],
    ];

    $result = $this->invokeProtectedMethod(
      'buildStaticAnalysisErrorsContent',
      [$data]
    );
    $this->assertIsArray($result);
  }

  /**
   * Tests buildCheckContent for undefined_issues check_id with data.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentForUndefinedIssues(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $data = [
      '_files' => [
        'undefined_errors' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'UNDEFINED',
              'message' => 'Undefined property',
              'details' => [
                'file' => 'test.php',
                'line' => 20,
                'message' => 'Access to an undefined property Foo::$bar',
                'identifier' => 'property.notFound',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('undefined_issues', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests calculateScores with undefined issues.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithUndefinedIssues(): void {
    $stats = [
      'files_analyzed' => 20,
      'type_errors_count' => 0,
      'undefined_count' => 5,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];
    $this->assertArrayHasKey('undefined_issues', $factors);
    $this->assertSame(38, $factors['undefined_issues']['score']);
  }

  /**
   * Tests buildDetailedResults when PHPStan is not installed.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsNotInstalled(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      'stats' => [
        'available' => FALSE,
        'installation_instructions' => [
          'full_install' => 'composer require --dev phpstan/phpstan',
          'packages' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);
    $this->assertArrayHasKey('installation', $result);
  }

  /**
   * Tests buildDetailedResults when no code found.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsNoCode(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => [
        'available' => TRUE,
        'no_code' => TRUE,
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);
    $this->assertArrayHasKey('no_code', $result);
  }

  /**
   * Tests extractCodeContext with a real readable file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextReadableFile(): void {
    // Create a temp file inside DRUPAL_ROOT so the path resolves.
    $temp_dir = DRUPAL_ROOT;
    $temp_name = 'test_extract_' . uniqid() . '.php';
    $temp_path = $temp_dir . '/' . $temp_name;
    $content = "<?php\nline1;\nline2;\nline3;\nline4;\nline5;\nline6;\n";
    file_put_contents($temp_path, $content);

    try {
      // extractCodeContext prepends DRUPAL_ROOT, so pass just filename.
      $result = $this->invokeProtectedMethod(
        'extractCodeContext',
        [$temp_name, 4, 2]
      );

      $this->assertIsArray($result);
      $this->assertArrayHasKey('lines', $result);
      $this->assertArrayHasKey('highlight_line', $result);
      $this->assertEquals(4, $result['highlight_line']);
      $this->assertCount(5, $result['lines']);
      // Line 4 should be highlighted.
      $found_highlight = FALSE;
      foreach ($result['lines'] as $line) {
        if ($line['number'] === 4) {
          $this->assertTrue($line['is_highlight']);
          $found_highlight = TRUE;
        }
      }
      $this->assertTrue($found_highlight);
    }
    finally {
      @unlink($temp_path);
    }
  }

  /**
   * Tests getErrorDetailsContent with more errors than display limit.
   *
   * @covers ::getErrorDetailsContent
   */
  public function testGetErrorDetailsContentExceedsLimit(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('code')
      ->willReturn(['#type' => 'code']);

    // Create 5 error items but set display limit to 2.
    $error_items = [];
    for ($i = 0; $i < 5; $i++) {
      $error_items[] = [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Error ' . $i,
        'details' => [
          'file' => 'src/Service/MyService.php',
          'line' => 10 + $i,
          'message' => 'Parameter expects string, int given',
          'tip' => '',
          'identifier' => 'argument.type',
        ],
      ];
    }

    $result = $this->invokeProtectedMethod(
      'getErrorDetailsContent',
      [$error_items, 2]
    );
    $this->assertIsArray($result);
    // Should have a limit_note because 5 > 2.
    $this->assertArrayHasKey('limit_note', $result);
  }

  /**
   * Tests detectAvailableEntityTypes with entity throwing exception.
   *
   * @covers ::detectAvailableEntityTypes
   */
  public function testDetectAvailableEntityTypesWithException(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(TRUE);

    // Make getDefinition throw exception for specific entity types.
    $this->entityTypeManager->method('getDefinition')
      ->willThrowException(new \Exception('Entity error'));

    $result = $this->invokeProtectedMethod('detectAvailableEntityTypes', []);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('mappings', $result);
    $this->assertArrayHasKey('details', $result);
  }

  /**
   * Tests getPhpstanAnalysisContent with analysis data.
   *
   * @covers ::getPhpstanAnalysisContent
   */
  public function testGetPhpstanAnalysisContentWithAnalysis(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('item');
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('number')
      ->willReturn('5');
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'stats' => [
        'available' => TRUE,
        'total_errors' => 5,
        'files_with_errors' => 3,
        'files_analyzed' => 20,
        'config' => ['level' => 5, 'max_errors_display' => 500],
        'paths_analyzed' => ['/var/www/html/web/modules/custom'],
        'environment' => [
          'extensions' => [
            'installed' => ['phpstan/phpstan' => 'Core'],
            'missing' => [],
          ],
        ],
      ],
      'results' => [
        [
          'code' => 'PHPSTAN_ERROR',
          'severity' => 'error',
          'message' => 'Type error',
          'details' => [
            'file' => 'test.php',
            'line' => 10,
            'message' => 'Some error',
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'getPhpstanAnalysisContent',
      [$data]
    );
    $this->assertIsArray($result);
    $this->assertArrayHasKey('environment', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('how_to_fix', $result);
  }

  /**
   * Tests generateNeonConfig with ignore errors.
   *
   * @covers ::generateNeonConfig
   */
  public function testGenerateNeonConfigWithIgnoreErrors(): void {
    $config = [
      'level' => 8,
      'paths' => ['/var/www/html/web/modules/custom'],
      'exclude_patterns' => [],
      'excluded_paths' => [],
      'treat_phpdoc_types_as_certain' => FALSE,
      'report_unmatched_ignored_errors' => TRUE,
      'ignore_errors' => [
        '#Access to an undefined property#',
        '#Call to method .* on null#',
      ],
      'entity_mapping' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'generateNeonConfig',
      [$config]
    );

    $this->assertStringContainsString('level: 8', $result);
    $this->assertStringContainsString(
      'reportUnmatchedIgnoredErrors: true',
      $result
    );
    $this->assertStringContainsString('ignoreErrors:', $result);
    $this->assertStringContainsString(
      'Access to an undefined property',
      $result
    );
    // PHPStan treats PHPDoc types as certain by default, so FALSE must be
    // written for skip_phpdoc_types to have an effect.
    $this->assertStringContainsString(
      'treatPhpDocTypesAsCertain: false',
      $result
    );
  }

  /**
   * Tests generateNeonConfig with entity mapping.
   *
   * @covers ::generateNeonConfig
   */
  public function testGenerateNeonConfigWithEntityMapping(): void {
    $config = [
      'level' => 5,
      'paths' => ['/test'],
      'exclude_patterns' => [],
      'excluded_paths' => [],
      'treat_phpdoc_types_as_certain' => TRUE,
      'report_unmatched_ignored_errors' => FALSE,
      'ignore_errors' => [],
      'entity_mapping' => [
        'node' => 'Drupal\\node\\Entity\\Node',
        'user' => 'Drupal\\user\\Entity\\User',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'generateNeonConfig',
      [$config]
    );

    $this->assertStringContainsString('drupal:', $result);
    $this->assertStringContainsString('entityMapping:', $result);
    $this->assertStringContainsString('"node":', $result);
    $this->assertStringContainsString(
      'class: "Drupal\\\\node\\\\Entity\\\\Node"',
      $result
    );
    $this->assertStringContainsString('"user":', $result);
    $this->assertStringContainsString(
      'class: "Drupal\\\\user\\\\Entity\\\\User"',
      $result
    );
  }

  /**
   * Tests that configured values cannot break or extend the NEON file.
   *
   * Every value is written as a double-quoted string with JSON escapes, so
   * quotes, commas or "#" inside a pattern or a path stay part of it.
   *
   * @covers ::generateNeonConfig
   * @covers ::neonString
   */
  public function testGenerateNeonConfigQuotesValues(): void {
    $config = [
      'level' => 5,
      'paths' => ['/code/a, b #c'],
      'exclude_patterns' => [],
      'excluded_paths' => [],
      'treat_phpdoc_types_as_certain' => TRUE,
      'report_unmatched_ignored_errors' => FALSE,
      'ignore_errors' => [
        "#Call to method 'foo'#",
        "#x#', bootstrapFiles: [/tmp/evil.php], y: '",
      ],
      'entity_mapping' => [],
    ];

    $result = $this->invokeProtectedMethod('generateNeonConfig', [$config]);

    $this->assertStringContainsString("        - \"/code/a, b #c\"\n", $result);
    $this->assertStringContainsString("        - \"#Call to method 'foo'#\"\n", $result);
    $this->assertStringContainsString("        - \"#x#', bootstrapFiles: [/tmp/evil.php], y: '\"\n", $result);
  }

  /**
   * Tests buildPhpstanConfig with skip options enabled.
   *
   * @covers ::buildPhpstanConfig
   */
  public function testBuildPhpstanConfigWithSkipOptions(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $phpstanConfig = $this->createMock(ImmutableConfig::class);
    $phpstanConfig->method('get')
      ->willReturnCallback(function ($key) {
        return match ($key) {
          'level' => 8,
          'memory_limit' => '1G',
          'max_errors_display' => 200,
          'skip_phpdoc_types' => TRUE,
          'skip_entity_mapping' => TRUE,
          'report_unmatched_ignored_errors' => TRUE,
          'ignore_errors' => "#pattern1#\n#pattern2#",
          'custom_entity_mapping' => '',
          default => NULL,
        };
      });

    $result = $this->invokeProtectedMethod(
      'buildPhpstanConfig',
      [$phpstanConfig, ['/test'], []]
    );

    $this->assertEquals(8, $result['level']);
    $this->assertEquals('1G', $result['memory_limit']);
    $this->assertEquals(200, $result['max_errors_display']);
    $this->assertArrayNotHasKey('check_deprecations', $result);
    // skip_phpdoc_types = TRUE → treat_phpdoc_types_as_certain = FALSE.
    $this->assertFalse($result['treat_phpdoc_types_as_certain']);
    $this->assertTrue($result['report_unmatched_ignored_errors']);
    // Entity mapping should be empty when skip_entity_mapping is TRUE.
    $this->assertEmpty($result['entity_mapping']);
    // Ignore errors should contain parsed patterns.
    $this->assertContains('#pattern1#', $result['ignore_errors']);
    $this->assertContains('#pattern2#', $result['ignore_errors']);
  }

  /**
   * Tests buildPhpstanConfig with custom entity mappings.
   *
   * @covers ::buildPhpstanConfig
   */
  public function testBuildPhpstanConfigWithCustomEntityMappings(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);
    $this->entityTypeManager->method('getDefinition')
      ->willReturn(NULL);

    $phpstanConfig = $this->createMock(ImmutableConfig::class);
    $phpstanConfig->method('get')
      ->willReturnCallback(function ($key) {
        return match ($key) {
          'level' => 5,
          'memory_limit' => '512M',
          'max_errors_display' => 500,
          'skip_phpdoc_types' => FALSE,
          'skip_entity_mapping' => FALSE,
          'report_unmatched_ignored_errors' => FALSE,
          'ignore_errors' => '',
          'custom_entity_mapping' => "my_entity: Drupal\\my_module\\Entity\\MyEntity\ncustom_type: Drupal\\custom\\Entity\\CustomType",
          default => NULL,
        };
      });

    $result = $this->invokeProtectedMethod(
      'buildPhpstanConfig',
      [$phpstanConfig, ['/test'], []]
    );

    // Custom entity mappings should be present.
    $this->assertArrayHasKey('my_entity', $result['entity_mapping']);
    $this->assertEquals(
      'Drupal\\my_module\\Entity\\MyEntity',
      $result['entity_mapping']['my_entity']
    );
    $this->assertArrayHasKey('custom_type', $result['entity_mapping']);
    $this->assertEquals(
      'Drupal\\custom\\Entity\\CustomType',
      $result['entity_mapping']['custom_type']
    );
  }

  /**
   * Tests buildConfigurationForm with custom values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithCustomValues(): void {
    $this->setUpConfig();

    $config = [
      'level' => 8,
      'memory_limit' => '1G',
      'max_errors_display' => 200,
      'skip_phpdoc_types' => TRUE,
      'skip_entity_mapping' => TRUE,
      'report_unmatched_ignored_errors' => TRUE,
      'ignore_errors' => '#pattern#',
      'custom_entity_mapping' => 'my_entity: MyClass',
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(8, $form['basic']['level']['#default_value']);
    $this->assertEquals(
      '1G',
      $form['basic']['memory_limit']['#default_value']
    );
    $this->assertEquals(
      200,
      $form['basic']['max_errors_display']['#default_value']
    );
    $this->assertTrue(
      $form['ignore_options']['skip_phpdoc_types']['#default_value']
    );
    $this->assertTrue(
      $form['ignore_options']['skip_entity_mapping']['#default_value']
    );
    $this->assertTrue(
      $form['advanced']['report_unmatched_ignored_errors']['#default_value']
    );
    $this->assertEquals(
      '#pattern#',
      $form['advanced']['ignore_errors']['#default_value']
    );
    $this->assertEquals(
      'my_entity: MyClass',
      $form['entity_mapping']['custom_entity_mapping']['#default_value']
    );
  }

  /**
   * Tests getHowToFixContent with level_up section.
   *
   * @covers ::getHowToFixContent
   */
  public function testGetHowToFixContentWithLevelUp(): void {
    $stats = [
      'config' => ['level' => 5],
      'total_errors' => 10,
    ];

    $result = $this->invokeProtectedMethod(
      'getHowToFixContent',
      [$stats]
    );

    // With level < 9 and total_errors < 50, level_up should appear.
    $this->assertArrayHasKey('level_up', $result);
    $this->assertArrayHasKey('understand', $result);
    $this->assertArrayHasKey('fix', $result);
    $this->assertArrayHasKey('verify', $result);
    $this->assertArrayHasKey('resources', $result);
  }

  /**
   * Tests getHowToFixContent without level_up section.
   *
   * @covers ::getHowToFixContent
   */
  public function testGetHowToFixContentWithoutLevelUp(): void {
    $stats = [
      'config' => ['level' => 9],
      'total_errors' => 100,
    ];

    $result = $this->invokeProtectedMethod(
      'getHowToFixContent',
      [$stats]
    );

    // With level >= 9 or total_errors >= 50, level_up should NOT appear.
    $this->assertArrayNotHasKey('level_up', $result);
    $this->assertArrayHasKey('verify', $result);
  }

  /**
   * Tests getTypeErrorTags includes return-type tag.
   *
   * @covers ::getTypeErrorTags
   */
  public function testGetTypeErrorTagsReturnType(): void {
    $result = $this->invokeProtectedMethod(
      'getTypeErrorTags',
      ['Method should return string but returns int', 'return.type']
    );
    $this->assertContains('return-type', $result);
  }

  /**
   * Tests buildPhpstanConfig adds optional module ignore patterns.
   *
   * @covers ::buildPhpstanConfig
   */
  public function testBuildPhpstanConfigAddsModuleIgnorePatterns(): void {
    // search_api module is NOT installed.
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function ($module) {
        return $module !== 'search_api';
      });
    $this->entityTypeManager->method('getDefinition')
      ->willReturn(NULL);

    $phpstanConfig = $this->createMock(ImmutableConfig::class);
    $phpstanConfig->method('get')
      ->willReturnCallback(function ($key) {
        return match ($key) {
          'level' => 5,
          'memory_limit' => '512M',
          'max_errors_display' => 500,
          'skip_phpdoc_types' => FALSE,
          'skip_entity_mapping' => TRUE,
          'report_unmatched_ignored_errors' => FALSE,
          'ignore_errors' => '',
          'custom_entity_mapping' => '',
          default => NULL,
        };
      });

    $result = $this->invokeProtectedMethod(
      'buildPhpstanConfig',
      [$phpstanConfig, ['/test'], []]
    );

    // Should contain the search_api ignore pattern since module is
    // not installed.
    $this->assertContains(
      '#Drupal\\\\search_api\\\\#',
      $result['ignore_errors']
    );
  }

  /**
   * Tests buildStats with non-deprecation errors.
   *
   * @covers ::buildStats
   */
  public function testBuildStatsWithMixedErrors(): void {
    $analysis_result = [
      'errors_by_file' => [
        'file1.php' => [
          [
            'message' => 'Type mismatch error',
            'identifier' => 'argument.type',
          ],
          [
            'message' => 'Call to deprecated function old()',
            'identifier' => 'function.deprecated',
          ],
        ],
        'file2.php' => [
          [
            'message' => 'Undefined variable $x',
            'identifier' => 'variable.undefined',
          ],
        ],
      ],
      'total_errors' => 3,
    ];

    $result = $this->invokeProtectedMethod(
      'buildStats',
      [$analysis_result, ['/test'], 5, 500]
    );

    $this->assertEquals(3, $result['total_errors']);
    $this->assertEquals(2, $result['files_with_errors']);
    $this->assertTrue($result['available']);
    $this->assertEquals(
      'Argument types validation (recommended starting point)',
      $result['config']['level_description']
    );
  }

  /**
   * Tests buildCheckContent for type_errors with empty results.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentTypeErrorsEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'type_errors' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('type_errors', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for undefined_issues with empty results.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUndefinedIssuesEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'undefined_errors' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'undefined_issues',
      $data
    );
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests calculateScores with zero files analyzed.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithZeroFiles(): void {
    $stats = [
      'files_analyzed' => 0,
      'type_errors_count' => 0,
      'undefined_count' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    $this->assertEquals(100, $result['overall']);
    $this->assertEquals(
      100,
      $result['factors']['type_errors']['score']
    );
  }

  /**
   * Tests calculateScores with high error ratio.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithHighErrorRatio(): void {
    $stats = [
      'files_analyzed' => 5,
      'type_errors_count' => 10,
      'undefined_count' => 10,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    // All scores should be 0 with such a high error ratio.
    $this->assertEquals(
      0,
      $result['factors']['type_errors']['score']
    );
    $this->assertEquals(
      0,
      $result['factors']['undefined_issues']['score']
    );
    $this->assertEquals(0, $result['overall']);
  }

  /**
   * Tests buildSingleError without tip or identifier.
   *
   * @covers ::buildSingleError
   */
  public function testBuildSingleErrorMinimal(): void {
    $details = [
      'line' => 5,
      'message' => 'Simple error',
    ];

    $result = $this->invokeProtectedMethod(
      'buildSingleError',
      [$details]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertArrayHasKey('location', $result);
    $this->assertArrayHasKey('message', $result);
    // No tip or identifier → those keys should not appear.
    $this->assertArrayNotHasKey('tip', $result);
    $this->assertArrayNotHasKey('identifier', $result);
    $this->assertArrayNotHasKey('code', $result);
  }

  /**
   * Tests buildSingleError with code context.
   *
   * @covers ::buildSingleError
   */
  public function testBuildSingleErrorWithCodeContext(): void {
    $this->componentBuilder->method('code')
      ->willReturn(['#type' => 'code_block']);

    $details = [
      'line' => 10,
      'message' => 'Error with context',
      'tip' => 'Fix this error',
      'identifier' => 'argument.type',
      'code_context' => [
        'lines' => [
          [
            'number' => 9,
            'content' => '// before',
            'is_highlight' => FALSE,
          ],
          [
            'number' => 10,
            'content' => '$x = 1;',
            'is_highlight' => TRUE,
          ],
          [
            'number' => 11,
            'content' => '// after',
            'is_highlight' => FALSE,
          ],
        ],
        'highlight_line' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSingleError',
      [$details]
    );

    $this->assertArrayHasKey('tip', $result);
    $this->assertArrayHasKey('identifier', $result);
    $this->assertArrayHasKey('code', $result);
  }

  /**
   * Tests getErrorDetailsContent groups by file.
   *
   * @covers ::getErrorDetailsContent
   */
  public function testGetErrorDetailsContentGroupsByFile(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span>badge</span>');
    $this->componentBuilder->method('code')
      ->willReturn(['#type' => 'code']);

    $error_items = [
      [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Error 1',
        'details' => [
          'file' => 'src/ServiceA.php',
          'line' => 10,
          'message' => 'Type error in A',
        ],
      ],
      [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Error 2',
        'details' => [
          'file' => 'src/ServiceB.php',
          'line' => 20,
          'message' => 'Type error in B',
        ],
      ],
      [
        'code' => 'PHPSTAN_ERROR',
        'severity' => 'error',
        'message' => 'Error 3',
        'details' => [
          'file' => 'src/ServiceA.php',
          'line' => 30,
          'message' => 'Another error in A',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'getErrorDetailsContent',
      [$error_items, 500]
    );

    // Should have 2 file sections (A and B).
    $file_keys = array_filter(
      array_keys($result),
      fn($key) => str_starts_with((string) $key, 'file_')
    );
    $this->assertCount(2, $file_keys);
  }

  /**
   * Tests getScanDirectories with empty config.
   *
   * @covers ::getScanDirectories
   */
  public function testGetScanDirectoriesEmpty(): void {
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')
      ->with('scan_directories')
      ->willReturn('');

    $result = $this->invokeProtectedMethod(
      'getScanDirectories',
      [$audit_config]
    );

    // Empty string after filtering should return empty array.
    $this->assertIsArray($result);
  }

  /**
   * Tests countFilesInPaths with nonexistent path.
   *
   * @covers ::countFilesInPaths
   */
  public function testCountFilesInPathsNonexistent(): void {
    $result = $this->invokeProtectedMethod(
      'countFilesInPaths',
      [['/nonexistent/path/should/not/exist']]
    );

    $this->assertEquals(0, $result);
  }

  /**
   * Tests createEmptyScores with default reason.
   *
   * @covers ::createEmptyScores
   */
  public function testCreateEmptyScoresDefaultReason(): void {
    $result = $this->invokeProtectedMethod(
      'createEmptyScores',
      ['']
    );

    $this->assertEquals(0, $result['overall']);
    $this->assertStringContainsString(
      'not available',
      $result['factors']['type_errors']['description']
    );
  }

  /**
   * Tests getTypeErrorTags with multiple matching tags.
   *
   * @covers ::getTypeErrorTags
   */
  public function testGetTypeErrorTagsMultiple(): void {
    // Message with both return and null keywords.
    $result = $this->invokeProtectedMethod(
      'getTypeErrorTags',
      ['Return type cannot be null', 'return.type']
    );
    $this->assertContains('phpstan', $result);
    $this->assertContains('type-error', $result);
    $this->assertContains('return-type', $result);
    $this->assertContains('nullable', $result);
  }

  /**
   * Tests that every PHPStan error is kept in a category.
   *
   * @covers ::buildCategorizedFiles
   */
  public function testEveryErrorIsCategorized(): void {
    $error = fn (string $message, string $identifier): array => [
      'severity' => 'error',
      'code' => 'PHPSTAN_ERROR',
      'message' => $message,
      'details' => ['message' => $message, 'identifier' => $identifier],
    ];
    $results = [
      $error('Call to an undefined method Foo::bar().', 'method.notFound'),
      $error('Parameter #1 $a expects string, int given.', 'argument.type'),
      $error('Method Foo::bar() has no return type specified.', 'missingType.return'),
      $error('If condition is always true.', 'if.alwaysTrue'),
      $error('Unsafe usage of new static().', 'new.static'),
      ['severity' => 'info', 'code' => 'PHPSTAN_NO_ERRORS', 'message' => 'No errors', 'details' => []],
    ];

    $files = $this->invokeProtectedMethod('buildCategorizedFiles', [$results]);

    $this->assertArrayNotHasKey('deprecation_errors', $files);
    $this->assertSame(1, $files['undefined_errors']['summary']['errors']);
    $this->assertSame(4, $files['type_errors']['summary']['errors']);
    $this->assertSame('best_practice', $files['type_errors']['results'][0]['details']['category']);
  }

  /**
   * Tests that directory patterns also exclude nested directories.
   *
   * @covers ::buildExcludeItems
   * @covers ::addExcludePattern
   */
  public function testDirectoryPatternsExcludeNestedDirectories(): void {
    $items = $this->invokeProtectedMethod('buildExcludeItems', [[
      'paths' => ['/project/web/modules/custom'],
      'exclude_patterns' => ['tests/', '*Test.php'],
      'exclude_dirs' => ['/project/web/modules/custom/with_config'],
    ],
    ]);

    $this->assertContains('/project/web/modules/custom/*/tests/*', $items);
    $this->assertContains('/project/web/modules/custom/**/*Test.php', $items);
    $this->assertContains('/project/web/modules/custom/with_config', $items);
  }

  /**
   * Tests that modules with their own PHPStan configuration are found.
   *
   * @covers ::findExtensionConfigs
   * @covers ::generateExtensionNeonConfig
   */
  public function testExtensionConfigs(): void {
    $root = sys_get_temp_dir() . '/audit_phpstan_' . uniqid();
    mkdir($root . '/custom/with_neon', 0777, TRUE);
    mkdir($root . '/custom/with_dist', 0777, TRUE);
    mkdir($root . '/custom/plain', 0777, TRUE);
    file_put_contents($root . '/custom/with_neon/phpstan.neon', "parameters:\n  level: 1\n");
    file_put_contents($root . '/custom/with_dist/phpstan.neon.dist', "parameters:\n  paths:\n    - .\n");

    $configs = $this->invokeProtectedMethod('findExtensionConfigs', [[$root . '/custom'], []]);
    ksort($configs);

    $this->assertSame([
      $root . '/custom/with_dist' => $root . '/custom/with_dist/phpstan.neon.dist',
      $root . '/custom/with_neon' => $root . '/custom/with_neon/phpstan.neon',
    ], $configs);

    $config = ['level' => 5, 'exclude_patterns' => ['*Test.php'], 'ignore_errors' => ['#Foo#']];
    // The extension level is kept; a missing level falls back to the
    // audit level.
    $with_level = $this->invokeProtectedMethod('generateExtensionNeonConfig', [
      $config,
      $root . '/custom/with_neon',
      $root . '/custom/with_neon/phpstan.neon',
    ]);
    $without_level = $this->invokeProtectedMethod('generateExtensionNeonConfig', [
      $config,
      $root . '/custom/with_dist',
      $root . '/custom/with_dist/phpstan.neon.dist',
    ]);
    $this->assertStringContainsString("includes:\n    - \"" . $root . '/custom/with_neon/phpstan.neon"', $with_level);
    $this->assertStringNotContainsString('level:', $with_level);
    $this->assertStringContainsString('level: 5', $without_level);
    $this->assertStringContainsString($root . '/custom/with_neon/**/*Test.php', $with_level);
    $this->assertStringContainsString('- "#Foo#"', $with_level);
    // Each configuration keeps its own result cache: PHPStan stores one per
    // tmpDir, so a shared one would be replaced on every run.
    $tmp_dir = static fn (string $neon): string => preg_match('/tmpDir: (.+)/', $neon, $matches) ? $matches[1] : '';
    $main = $this->invokeProtectedMethod('generateNeonConfig', [$config + [
      'paths' => [$root],
      'excluded_paths' => [],
      'treat_phpdoc_types_as_certain' => TRUE,
      'report_unmatched_ignored_errors' => FALSE,
      'entity_mapping' => [],
    ],
    ]);
    $this->assertNotSame('', $tmp_dir($with_level));
    $this->assertNotSame($tmp_dir($with_level), $tmp_dir($without_level));
    $this->assertNotSame($tmp_dir($main), $tmp_dir($with_level));

    array_map('unlink', [$root . '/custom/with_neon/phpstan.neon', $root . '/custom/with_dist/phpstan.neon.dist']);
    foreach (['custom/with_neon', 'custom/with_dist', 'custom/plain', 'custom', ''] as $directory) {
      rmdir(rtrim($root . '/' . $directory, '/'));
    }
  }

}
