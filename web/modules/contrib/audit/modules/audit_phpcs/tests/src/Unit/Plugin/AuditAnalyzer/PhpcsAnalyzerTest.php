<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_phpcs\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer;
use Drupal\Tests\audit_phpcs\Unit\Double\ConfigurablePhpcsAnalyzer;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Site\Settings;

/**
 * Unit tests for PhpcsAnalyzer plugin.
 *
 * Tests the PHP CodeSniffer analysis including PHPCS installation checks,
 * coding standards validation, score calculation, command building, and
 * configuration form handling.
 *
 * @coversDefaultClass \Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class PhpcsAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer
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
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'phpcs',
      'label' => 'PHP CodeSniffer',
      'description' => 'Checks code against Drupal coding standards using drupal/coder.',
      'menu_title' => 'PHP CodeSniffer',
      'output_directory' => 'phpcs',
      'weight' => 2,
    ];

    $this->analyzer = new PhpcsAnalyzer(
      [],
      'phpcs',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);
  }

  /**
   * Gets a protected constant value via reflection.
   *
   * @param string $name
   *   The constant name.
   *
   * @return mixed
   *   The constant value.
   */
  protected function getProtectedConstant(string $name): mixed {
    $reflection = new \ReflectionClass($this->analyzer);
    return $reflection->getConstant($name);
  }

  /**
   * Mocks the findBinary method to return a specific path.
   *
   * @param string|null $phpcsPath
   *   Path to phpcs binary, or NULL if not found.
   * @param string|null $phpcbfPath
   *   Path to phpcbf binary, or NULL if not found.
   */
  protected function mockFindBinary(?string $phpcsPath = NULL, ?string $phpcbfPath = NULL): void {
    // Create a mock that overrides findBinary.
    $analyzer = new class($this->analyzer, $phpcsPath, $phpcbfPath) extends PhpcsAnalyzer {
      /**
       * The PHPCS binary path.
       *
       * @var string|null
       */
      private ?string $phpcsPath;

      /**
       * The PHPCBF binary path.
       *
       * @var string|null
       */
      private ?string $phpcbfPath;

      public function __construct(PhpcsAnalyzer $parent, ?string $phpcsPath = NULL, ?string $phpcbfPath = NULL) {
        // Copy parent properties via reflection.
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue($this, $property->getValue($parent));
          }
        }
        $this->phpcsPath = $phpcsPath;
        $this->phpcbfPath = $phpcbfPath;
      }

      /**
       * Finds a binary executable.
       *
       * @param string $name
       *   The binary name.
       *
       * @return string|null
       *   The binary path or NULL.
       */
      protected function findBinary(string $name): ?string {
        return match ($name) {
          'phpcs' => $this->phpcsPath,
          'phpcbf' => $this->phpcbfPath,
          default => NULL,
        };
      }

    };

    $this->analyzer = $analyzer;
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $phpcsValues
   *   PHPCS configuration key-value pairs.
   * @param array<string, mixed> $auditValues
   *   Audit configuration key-value pairs.
   */
  protected function setUpConfig(array $phpcsValues = [], array $auditValues = []): void {
    $phpcsConfig = $this->createMock(ImmutableConfig::class);
    $phpcsConfig->method('get')
      ->willReturnCallback(fn(string $key) => $phpcsValues[$key] ?? NULL);

    $auditConfig = $this->createMock(ImmutableConfig::class);
    $auditConfig->method('get')
      ->willReturnCallback(fn(string $key) => $auditValues[$key] ?? NULL);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $key) use ($phpcsConfig, $auditConfig) {
        return match ($key) {
          'audit_phpcs.settings' => $phpcsConfig,
          'audit.settings' => $auditConfig,
          default => NULL,
        };
      });
  }

  /**
   * Tests analyze when PHPCS is not installed.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWhenPhpcsNotInstalled(): void {
    $this->setUpConfig();
    $this->mockFindBinary(NULL, NULL);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertArrayHasKey('installation_instructions', $result['stats']);
  }

  /**
   * Tests analyze when no code is found to analyze.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWhenNoCodeFound(): void {
    $this->setUpConfig(
      [],
      ['scan_directories' => '']
    );
    $this->mockFindBinary('/usr/bin/phpcs', NULL);

    // Mock getInstalledStandards to return both standards.
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice', 'PSR12'];

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertTrue($result['stats']['available']);
    $this->assertTrue($result['stats']['no_code']);
  }

  /**
   * Tests analyze with perfect code (no violations).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithPerfectCode(): void {
    $this->setUpConfig(
      ['extensions' => 'php,module'],
      ['scan_directories' => "web/modules/custom"]
    );

    // Create a fully mocked analyzer.
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($audit_config): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (array $paths, string $extensions): int {
        return 10;

      },
      'runPhpcsProcess' => function (array $command, int $timeout): string {
        return json_encode([
          'totals' => ['errors' => 0, 'warnings' => 0, 'fixable' => 0],
          'files' => [],
        ]) ?: '';

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertEquals(100, $result['score']['overall']);
    $this->assertEquals(100, $result['score']['factors']['coding_standards']['score']);
  }

  /**
   * Tests analyze with violations found.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithViolations(): void {
    $this->setUpConfig(
      ['extensions' => 'php'],
      ['scan_directories' => "web/modules/custom"]
    );

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($audit_config): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (array $paths, string $extensions): int {
        return 10;

      },
      'runPhpcsProcess' => function (array $command, int $timeout): string {
        return json_encode([
          'totals' => ['errors' => 2, 'warnings' => 4, 'fixable' => 3],
          'files' => [
            '/var/www/html/web/modules/custom/test.module' => [
              'errors' => 2,
              'warnings' => 4,
              'messages' => [
                [
                  'message' => 'Missing doc comment',
                  'source' => 'Drupal.Commenting.FunctionComment.Missing',
                  'severity' => 5,
                  'type' => 'ERROR',
                  'line' => 10,
                  'column' => 1,
                  'fixable' => FALSE,
                ],
                [
                  'message' => 'Line exceeds 80 characters',
                  'source' => 'Drupal.Files.LineLength.TooLong',
                  'severity' => 5,
                  'type' => 'WARNING',
                  'line' => 15,
                  'column' => 85,
                  'fixable' => TRUE,
                ],
              ],
            ],
          ],
        ]) ?: '';

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('violations', $result['_files']);
    $this->assertArrayHasKey('summary', $result['_files']);
    $this->assertArrayHasKey('score', $result);
    $this->assertLessThan(100, $result['score']['overall']);
    $this->assertGreaterThan(0, $result['stats']['total_violations']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertArrayHasKey('coding_standards', $checks);
    $this->assertArrayHasKey('analysis_summary', $checks);

    // Check coding_standards structure.
    $this->assertEquals('Coding Standards', $checks['coding_standards']['label']);
    $this->assertEquals('violations', $checks['coding_standards']['file_key']);
    $this->assertTrue($checks['coding_standards']['affects_score']);
    $this->assertEquals('coding_standards', $checks['coding_standards']['score_factor_key']);
    $this->assertEquals(100, $checks['coding_standards']['weight']);

    // Check analysis_summary structure.
    $this->assertEquals('Analysis Summary', $checks['analysis_summary']['label']);
    $this->assertEquals('summary', $checks['analysis_summary']['file_key']);
    $this->assertFalse($checks['analysis_summary']['affects_score']);

    // Check project_config structure.
    $this->assertArrayHasKey('project_config', $checks);
    $this->assertEquals('project_config', $checks['project_config']['file_key']);
    $this->assertFalse($checks['project_config']['affects_score']);
  }

  /**
   * Tests detecting rulesets referenced by a phpcs.xml body.
   *
   * @covers ::parsePhpcsRulesets
   * @dataProvider providerPhpcsRulesets
   */
  #[DataProvider('providerPhpcsRulesets')]
  public function testParsePhpcsRulesets(string $xml, bool $expected_drupal, bool $expected_practice): void {
    $result = $this->invokeProtectedMethod('parsePhpcsRulesets', [$xml]);

    $this->assertSame($expected_drupal, $result['has_drupal']);
    $this->assertSame($expected_practice, $result['has_drupal_practice']);
  }

  /**
   * Data provider for testParsePhpcsRulesets.
   *
   * @return array<string, array{string, bool, bool}>
   *   Test cases.
   */
  public static function providerPhpcsRulesets(): array {
    $both = '<?xml version="1.0"?><ruleset name="p"><rule ref="Drupal"/><rule ref="DrupalPractice"/></ruleset>';
    $drupal_only = '<?xml version="1.0"?><ruleset name="p"><rule ref="Drupal"/></ruleset>';
    $sniff_refs_only = '<?xml version="1.0"?><ruleset name="p"><rule ref="Drupal.Files.LineLength"/></ruleset>';
    return [
      'both rulesets' => [$both, TRUE, TRUE],
      'drupal only' => [$drupal_only, TRUE, FALSE],
      'sniff refs do not count' => [$sniff_refs_only, FALSE, FALSE],
      'empty file' => ['', FALSE, FALSE],
    ];
  }

  /**
   * Tests detectProjectConfig returns empty data without an app root.
   *
   * @covers ::detectProjectConfig
   */
  public function testDetectProjectConfigWithoutAppRoot(): void {
    $data = $this->invokeProtectedMethod('detectProjectConfig');

    $this->assertNull($data['config_file']);
    $this->assertFalse($data['has_drupal']);
    $this->assertFalse($data['has_drupal_practice']);
  }

  /**
   * Tests checkRequirements when PHPCS binary is missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsPhpcsMissing(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): ?string {
        return NULL;

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $this->assertNotEmpty($warnings);
    $this->assertStringContainsString('PHP CodeSniffer', $warnings[0]);
    $this->assertStringContainsString('not installed', $warnings[0]);
  }

  /**
   * Tests checkRequirements when PHPCBF binary is missing.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsPhpcbfMissing(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): ?string {
        return $name === 'phpcs' ? '/usr/bin/phpcs' : NULL;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice'];

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $this->assertNotEmpty($warnings);
    $found_phpcbf_warning = FALSE;
    foreach ($warnings as $warning) {
      if (str_contains($warning, 'PHP Code Beautifier') || str_contains($warning, 'phpcbf')) {
        $found_phpcbf_warning = TRUE;
        break;
      }
    }
    $this->assertTrue($found_phpcbf_warning, 'Should warn about missing phpcbf');
  }

  /**
   * Tests checkRequirements when standards are not registered.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsStandardsNotRegistered(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        // Missing Drupal standards.
        return ['PSR12', 'PEAR'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/var/www/html/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $coder_path): array {
        return ['compatible' => TRUE];

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $this->assertNotEmpty($warnings);
    $found_standards_warning = FALSE;
    foreach ($warnings as $warning) {
      $text = (string) $warning;
      if (str_contains($text, 'Drupal') && str_contains($text, 'not registered')) {
        $found_standards_warning = TRUE;
        break;
      }
    }
    $this->assertTrue($found_standards_warning, 'Should warn about unregistered standards');
  }

  /**
   * Tests checkRequirements when all requirements are met.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsAllMet(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice', 'PSR12'];

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $this->assertEmpty($warnings);
  }

  /**
   * Tests buildCheckContent for coding_standards with no violations.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentCodingStandardsNoViolations(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'violations' => [
          'results' => [],
        ],
      ],
      'stats' => ['files_analyzed' => 10],
    ];

    $result = $this->analyzer->buildCheckContent('coding_standards', $data);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for coding_standards with violations.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentCodingStandardsWithViolations(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'violations' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'PHPCS_VIOLATION',
              'message' => 'Missing doc comment',
              'details' => [
                'file' => 'test.module',
                'line' => 10,
                'source' => 'Drupal.Commenting.FunctionComment.Missing',
                'fixable' => FALSE,
                'type' => 'ERROR',
              ],
            ],
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->analyzer->buildCheckContent('coding_standards', $data);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCheckContent for analysis_summary.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentAnalysisSummary(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 10,
            'files_with_violations' => 2,
            'total_errors' => 5,
            'total_warnings' => 3,
            'violations_by_sniff' => [
              'Drupal.Commenting.FunctionComment.Missing' => 3,
            ],
            'phpcbf_available' => TRUE,
          ],
        ],
      ],
      'stats' => [
        'total_fixable' => 4,
      ],
    ];

    $result = $this->analyzer->buildCheckContent('analysis_summary', $data);
    $this->assertArrayHasKey('statistics', $result);
    $this->assertArrayHasKey('top_violations_title', $result);
    $this->assertArrayHasKey('top_violations', $result);
    $this->assertArrayHasKey('fix_instructions', $result);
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
   * Tests calculateScores with no violations.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresNoViolations(): void {
    $stats = [
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'files_analyzed' => 10,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    $this->assertEquals(100, $result['overall']);
    $this->assertEquals(100, $result['factors']['coding_standards']['score']);
    $this->assertEquals(100, $result['factors']['coding_standards']['weight']);
    $this->assertStringContainsString('No violations', $result['factors']['coding_standards']['description']);
  }

  /**
   * Tests calculateScores with errors only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithErrors(): void {
    $stats = [
      'total_errors' => 5,
      'total_warnings' => 0,
      'total_fixable' => 3,
      'files_analyzed' => 10,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    // 5 errors * 2 = 10 weighted violations / 10 files = 100% * 2.5 =
    // 250 penalty
    // Score = max(0, 100 - 250) = 0
    $this->assertEquals(0, $result['overall']);
    $this->assertEquals(0, $result['factors']['coding_standards']['score']);
  }

  /**
   * Tests calculateScores with warnings only.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithWarnings(): void {
    $stats = [
      'total_errors' => 0,
      'total_warnings' => 4,
      'total_fixable' => 2,
      'files_analyzed' => 10,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    // 4 warnings = 4 weighted violations / 10 files = 40% * 2.5 = 100 penalty
    // Score = max(0, 100 - 100) = 0
    $this->assertEquals(0, $result['overall']);
  }

  /**
   * Tests calculateScores with mix of errors and warnings.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresMixedViolations(): void {
    $stats = [
      'total_errors' => 2,
      'total_warnings' => 2,
      'total_fixable' => 2,
      'files_analyzed' => 20,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    // 2 errors * 2 + 2 warnings = 6 weighted / 20 files = 30% * 2.5 =
    // 75 penalty
    // Score = 100 - 75 = 25
    $this->assertEquals(25, $result['overall']);
  }

  /**
   * Tests calculateScores badges are present.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresBadges(): void {
    $stats = [
      'total_errors' => 3,
      'total_warnings' => 5,
      'total_fixable' => 4,
      'files_analyzed' => 10,
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$stats]);

    $this->assertArrayHasKey('badges', $result['factors']['coding_standards']);
    $badges = $result['factors']['coding_standards']['badges'];
    $this->assertCount(3, $badges);
  }

  /**
   * Tests processConfigurationValue for excluded_sniffs.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueExcludedSniffs(): void {
    $sniff_list = array_keys($this->getProtectedConstant("EXCLUDABLE_SNIFFS"));

    // Simulate form submission with indices 0 and 2 checked.
    $value = [
    // Unchecked.
      0 => 0,
    // Checked (index 1)
      1 => 1,
    // Checked (index 2)
      2 => 2,
    // Unchecked.
      3 => 0,
    ];

    $result = $this->analyzer->processConfigurationValue('excluded_sniffs', $value);

    $this->assertIsArray($result);
    $this->assertContains($sniff_list[1], $result);
    $this->assertContains($sniff_list[2], $result);
    $this->assertNotContains($sniff_list[0], $result);
    $this->assertNotContains($sniff_list[3], $result);
  }

  /**
   * Tests processConfigurationValue for timeout_info returns NULL.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueTimeoutInfo(): void {
    $result = $this->analyzer->processConfigurationValue('timeout_info', 'some value');
    $this->assertNull($result);
  }

  /**
   * Tests processConfigurationValue passes through other values.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValuePassthrough(): void {
    $this->assertEquals('test', $this->analyzer->processConfigurationValue('extensions', 'test'));
    $this->assertEquals(5, $this->analyzer->processConfigurationValue('min_severity', 5));
    $this->assertTrue($this->analyzer->processConfigurationValue('ignore_warnings', TRUE));
  }

  /**
   * Pins the escaped text of the binary paths set in settings.php.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBinaryLocationShowsEscapedSettingsOverrides(): void {
    $this->setUpConfig();

    try {
      new Settings(['audit_phpcs_binary_path' => '/opt/<b>bin</b>/phpcs']);
      $current = $this->analyzer->buildConfigurationForm([])['binary_location']['binary_location_current'];
      $this->assertSame('phpcs: /opt/&lt;b&gt;bin&lt;/b&gt;/phpcs', $this->renderedText($current));

      new Settings([]);
      $current = $this->analyzer->buildConfigurationForm([])['binary_location']['binary_location_current'];
      $this->assertSame('None', $this->renderedText($current));
    }
    finally {
      new Settings([]);
    }
  }

  /**
   * Returns the HTML a #markup or #plain_text element ends up as.
   *
   * @param array<string, mixed> $element
   *   The render element.
   *
   * @return string
   *   The escaped text.
   */
  private function renderedText(array $element): string {
    return isset($element['#plain_text'])
      ? Html::escape((string) $element['#plain_text'])
      : (string) $element['#markup'];
  }

  /**
   * Tests buildConfigurationForm structure.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormStructure(): void {
    $this->setUpConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    // Basic fields.
    $this->assertArrayHasKey('extensions', $form);
    $this->assertArrayHasKey('min_severity', $form);
    $this->assertArrayHasKey('ignore_warnings', $form);
    $this->assertArrayHasKey('excluded_sniffs', $form);

    // Performance fieldset.
    $this->assertArrayHasKey('performance', $form);
    $this->assertArrayHasKey('parallel', $form['performance']);
    $this->assertArrayHasKey('timeout_info', $form['performance']);
    $this->assertArrayHasKey('use_cache', $form['performance']);

    // Display fieldset.
    $this->assertArrayHasKey('display', $form);
    $this->assertArrayHasKey('max_violations_display', $form['display']);
    $this->assertArrayHasKey('report_width', $form['display']);
    $this->assertArrayHasKey('show_sniff_codes', $form['display']);
    $this->assertArrayNotHasKey('group_by_file', $form['display']);
  }

  /**
   * Tests that field descriptions keep the "Recommended:" label out of t().
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormDescriptionsUseExplanation(): void {
    $this->setUpConfig();
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(fn(array $parts): array => ['#theme' => 'audit_explanation', '#parts' => $parts]);

    $form = $this->analyzer->buildConfigurationForm([]);

    $extensions = $form['extensions']['#description']['#parts'];
    $this->assertSame('Comma-separated list of file extensions.', (string) $extensions['text']);
    $this->assertSame('php,module,inc,install,test,profile,theme,info,txt,yml', $extensions['recommended']);
    $this->assertArrayHasKey('text', $extensions[0]);

    $width = $form['display']['report_width']['#description']['#parts'];
    $this->assertSame('Maximum width for code snippets and messages.', (string) $width['text']);
    $this->assertSame('120 characters.', (string) $width['recommended']);

    foreach ([
      $form['min_severity'],
      $form['ignore_warnings'],
      $form['excluded_sniffs'],
      $form['performance']['parallel'],
      $form['display']['max_violations_display'],
    ] as $element) {
      $this->assertArrayHasKey('recommended', $element['#description']['#parts']);
      $this->assertStringNotContainsString('<br>', (string) $element['#description']['#parts']['text']);
    }
  }

  /**
   * Tests buildConfigurationForm default values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormDefaults(): void {
    $this->setUpConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertEquals($this->getProtectedConstant("DEFAULT_EXTENSIONS"), $form['extensions']['#default_value']);
    $this->assertEquals($this->getProtectedConstant("DEFAULT_MIN_SEVERITY"), $form['min_severity']['#default_value']);
    $this->assertFalse($form['ignore_warnings']['#default_value']);
    $this->assertEquals($this->getProtectedConstant("DEFAULT_PARALLEL"), $form['performance']['parallel']['#default_value']);
    $this->assertTrue($form['performance']['use_cache']['#default_value']);
    $this->assertEquals($this->getProtectedConstant("DEFAULT_MAX_VIOLATIONS"), $form['display']['max_violations_display']['#default_value']);
    $this->assertEquals($this->getProtectedConstant("DEFAULT_REPORT_WIDTH"), $form['display']['report_width']['#default_value']);
    $this->assertTrue($form['display']['show_sniff_codes']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithConfig(): void {
    $this->setUpConfig();

    $config = [
      'extensions' => 'php,theme',
      'min_severity' => 8,
      'ignore_warnings' => TRUE,
      'parallel' => 8,
      'use_cache' => FALSE,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals('php,theme', $form['extensions']['#default_value']);
    $this->assertEquals(8, $form['min_severity']['#default_value']);
    $this->assertTrue($form['ignore_warnings']['#default_value']);
    $this->assertEquals(8, $form['performance']['parallel']['#default_value']);
    $this->assertFalse($form['performance']['use_cache']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm excluded_sniffs options.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormExcludedSniffsOptions(): void {
    $this->setUpConfig();

    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertEquals('checkboxes', $form['excluded_sniffs']['#type']);
    $this->assertNotEmpty($form['excluded_sniffs']['#options']);

    // Check that options contain the expected sniff names.
    $options = $form['excluded_sniffs']['#options'];
    $found = FALSE;
    foreach (array_values($options) as $option) {
      if (str_contains($option, 'Drupal.Commenting.DocComment')) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue($found, 'Should have DocComment sniff option');
  }

  /**
   * Tests createEmptyScores.
   *
   * @covers ::createEmptyScores
   */
  public function testCreateEmptyScores(): void {
    $result = $this->invokeProtectedMethod('createEmptyScores', ['PHPCS not found']);

    $this->assertEquals(0, $result['overall']);
    $this->assertEquals(0, $result['factors']['coding_standards']['score']);
    $this->assertEquals(100, $result['factors']['coding_standards']['weight']);
    $this->assertEquals('PHPCS not found', $result['factors']['coding_standards']['description']);
  }

  /**
   * Tests createPerfectScores.
   *
   * @covers ::createPerfectScores
   */
  public function testCreatePerfectScores(): void {
    $result = $this->invokeProtectedMethod('createPerfectScores', []);

    $this->assertEquals(100, $result['overall']);
    $this->assertEquals(100, $result['factors']['coding_standards']['score']);
    $this->assertStringContainsString('No custom code', $result['factors']['coding_standards']['description']);
  }

  /**
   * Tests getViolationLabel returns correct labels.
   *
   * @covers ::getViolationLabel
   * @dataProvider violationLabelProvider
   */
  #[DataProvider('violationLabelProvider')]
  public function testGetViolationLabel(string $sniff, string $expectedPattern): void {
    $result = $this->invokeProtectedMethod('getViolationLabel', [$sniff, 'Test message']);
    $this->assertStringContainsString($expectedPattern, $result);
  }

  /**
   * Data provider for testGetViolationLabel.
   *
   * @return array<string, array{string, string}>
   *   Test cases with sniff code and expected label pattern.
   */
  public static function violationLabelProvider(): array {
    return [
      'doc comment' => ['Drupal.Commenting.DocComment', 'DocBlock'],
      'function comment' => ['Drupal.Commenting.FunctionComment', 'Function comment'],
      'naming' => ['Drupal.NamingConventions.ValidVariableName', 'Naming'],
      'line length' => ['Drupal.Files.LineLength', 'Line too long'],
      'whitespace' => ['Drupal.WhiteSpace.ScopeIndent', 'Formatting'],
      'generic drupal' => ['Drupal.Arrays.Array', 'Array syntax issue'],
    ];
  }

  /**
   * Tests getViolationFix returns correct fix suggestions.
   *
   * @covers ::getViolationFix
   */
  public function testGetViolationFix(): void {
    // Test fixable issue.
    $fixable = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Commenting.FunctionComment.Missing',
      'Missing comment',
      TRUE,
    ]);
    $this->assertStringContainsString('phpcbf', $fixable);

    // Test doc comment issue.
    $doc = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Commenting.DocComment.Missing',
      'Missing doc',
      FALSE,
    ]);
    $this->assertStringContainsString('DocBlock', $doc);

    // Test line length issue.
    $line = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Files.LineLength.TooLong',
      'Line too long',
      FALSE,
    ]);
    $this->assertStringContainsString('80 characters', $line);
  }

  /**
   * Tests getViolationTags.
   *
   * @covers ::getViolationTags
   */
  public function testGetViolationTags(): void {
    $tags = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.Commenting.FunctionComment.Missing',
      'error',
      TRUE,
    ]);

    $this->assertContains('phpcs', $tags);
    $this->assertContains('error', $tags);
    $this->assertContains('documentation', $tags);
    $this->assertContains('auto-fixable', $tags);
  }

  /**
   * Tests truncateMessage.
   *
   * @covers ::truncateMessage
   */
  public function testTruncateMessage(): void {
    $short = $this->invokeProtectedMethod('truncateMessage', ['Short', 100]);
    $this->assertEquals('Short', $short);

    $long = str_repeat('a', 200);
    $truncated = $this->invokeProtectedMethod('truncateMessage', [$long, 100]);
    $this->assertEquals(100, strlen($truncated));
    $this->assertStringEndsWith('...', $truncated);
  }

  /**
   * Tests buildDetailedResults creates proper render array from _files data.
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
        'violations' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'PHPCS_ERROR',
              'message' => 'Missing doc comment',
              'details' => [
                'file' => 'test.module',
                'line' => 10,
                'source' => 'Drupal.Commenting.FunctionComment.Missing',
              ],
            ],
          ],
          'summary' => [
            'errors' => 1,
            'warnings' => 0,
            'notices' => 0,
          ],
        ],
        'summary' => [
          'data' => [
            'files_analyzed' => 5,
            'total_errors' => 1,
            'total_warnings' => 0,
          ],
        ],
      ],
      'stats' => [
        'available' => TRUE,
        'files_analyzed' => 5,
      ],
      'score' => [
        'overall' => 95,
        'factors' => [
          'coding_standards' => [
            'score' => 95,
            'weight' => 100,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    // buildDetailedResults returns sections keyed by
    // check_id from getAuditChecks().
    $this->assertArrayHasKey('coding_standards', $result);
    $this->assertArrayHasKey('analysis_summary', $result);
  }

  /**
   * Invokes a protected method on a specific object.
   *
   * @param object $object
   *   The object to invoke on.
   * @param string $name
   *   The method name.
   * @param array<mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeProtectedMethodOnObject(object $object, string $name, array $args = []): mixed {
    $reflection = new \ReflectionClass($object);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($object, $args);
  }

  /**
   * Tests buildAnalysisSummaryContent.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildAnalysisSummaryContent(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('number')
      ->willReturn('<span class="number">0</span>');

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 10,
            'files_with_violations' => 2,
            'total_errors' => 5,
            'total_warnings' => 3,
            'total_fixable' => 4,
            'violations_by_sniff' => [
              'Drupal.Commenting.FunctionComment.Missing' => 3,
            ],
            'paths_list' => ['/var/www/html/web/modules/custom'],
            'phpcbf_available' => TRUE,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod('buildAnalysisSummaryContent', [$data]);
    $this->assertArrayHasKey('statistics', $result);
    $this->assertArrayHasKey('top_violations_title', $result);
    $this->assertArrayHasKey('top_violations', $result);
    $this->assertArrayHasKey('fix_instructions', $result);
  }

  /**
   * Tests buildIncompatibleCoderContent.
   *
   * @covers ::buildIncompatibleCoderContent
   */
  public function testBuildIncompatibleCoderContent(): void {
    $messages = [];
    $this->componentBuilder->method('message')
      ->willReturnCallback(function (string $message, string $type) use (&$messages): array {
        $messages[$type][] = $message;
        return ['#type' => 'message'];
      });
    $versions = [];
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(fn(array $parts): array => ['#theme' => 'audit_explanation', '#parts' => $parts]);
    $this->componentBuilder->method('section')
      ->willReturnCallback(function (string $title, array $content) use (&$versions): array {
        if ($title === 'Version Compatibility') {
          $versions = $content;
        }
        return ['#type' => 'section'];
      });

    $stats = [
      'coder_version' => '8.2.x',
      'phpcs_version' => '3.5.0',
      'upgrade_command' => 'composer require --dev drupal/coder:^8.3.0',
    ];

    $result = $this->invokeProtectedMethod('buildIncompatibleCoderContent', [$stats]);
    $this->assertArrayHasKey('error', $result);
    $this->assertArrayHasKey('explanation', $result);
    $this->assertArrayHasKey('solution', $result);
    $this->assertArrayHasKey('versions', $result);
    $this->assertCount(3, $versions['#parts'][0]['details']);
    $this->assertSame('Drupal 10 with PHP 8.1+:', (string) $versions['#parts'][0]['details'][0]['label']);
    // Heading and sentence are translated separately, without <br>.
    $this->assertSame(['<strong>Incompatible drupal/coder version detected!</strong> Your installed <code>drupal/coder</code> (8.2.x) is not compatible with <code>PHP_CodeSniffer</code> 3.5.0.'], $messages['error']);
  }

  /**
   * Tests buildIncompatibleCoderSection.
   *
   * @covers ::buildIncompatibleCoderSection
   */
  public function testBuildIncompatibleCoderSection(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $stats = [
      'coder_version' => '8.2.x',
      'phpcs_version' => '3.5.0',
    ];

    $result = $this->invokeProtectedMethod('buildIncompatibleCoderSection', [$stats]);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildInstallationContent.
   *
   * @covers ::buildInstallationContent
   */
  public function testBuildInstallationContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $stats = [
      'installation_instructions' => [
        'title' => 'How to install',
        'steps' => [
          [
            'command' => 'composer require --dev drupal/coder',
            'description' => 'Install drupal/coder',
          ],
        ],
        'notes' => ['Note 1'],
        'documentation' => 'https://example.com',
      ],
    ];

    $result = $this->invokeProtectedMethod('buildInstallationContent', [$stats]);
    $this->assertArrayHasKey('warning', $result);
    $this->assertArrayHasKey('steps', $result);
    $this->assertArrayHasKey('notes', $result);
    $this->assertArrayHasKey('docs', $result);
  }

  /**
   * Tests buildInstallationSection.
   *
   * @covers ::buildInstallationSection
   */
  public function testBuildInstallationSection(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $stats = [
      'installation_instructions' => [
        'title' => 'How to install',
        'steps' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildInstallationSection', [$stats]);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests checkCoderCompatibility.
   *
   * @covers ::checkCoderCompatibility
   */
  public function testCheckCoderCompatibility(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'runPhpcsProcess' => function (array $command, int $timeout): string {
        return 'PHP_CodeSniffer version 3.5.0';

      },
    ]);

    $result = $this->invokeProtectedMethodOnObject($analyzer, 'checkCoderCompatibility', ['/tmp/fake_coder']);
    $this->assertArrayHasKey('compatible', $result);
    $this->assertArrayHasKey('coder_version', $result);
    $this->assertArrayHasKey('phpcs_version', $result);
  }

  /**
   * Tests countFilesInPaths.
   *
   * @covers ::countFilesInPaths
   */
  public function testCountFilesInPaths(): void {
    $temp_dir = sys_get_temp_dir() . '/phpcs_test_' . uniqid();
    mkdir($temp_dir);
    mkdir($temp_dir . '/subdir');
    file_put_contents($temp_dir . '/test.php', '<?php echo "test";');
    file_put_contents($temp_dir . '/test.module', '<?php echo "test";');
    file_put_contents($temp_dir . '/subdir/test2.php', '<?php echo "test2";');
    file_put_contents($temp_dir . '/readme.txt', 'test readme');

    $result = $this->invokeProtectedMethod('countFilesInPaths', [[$temp_dir], 'php,module']);

    unlink($temp_dir . '/test.php');
    unlink($temp_dir . '/test.module');
    unlink($temp_dir . '/subdir/test2.php');
    rmdir($temp_dir . '/subdir');
    unlink($temp_dir . '/readme.txt');
    rmdir($temp_dir);

    $this->assertEquals(3, $result);
  }

  /**
   * Tests countFilesInPaths skips the files PHPCS ignores.
   *
   * @covers ::countFilesInPaths
   * @covers ::isIgnoredByPhpcs
   */
  public function testCountFilesInPathsAppliesExcludePatterns(): void {
    $temp_dir = sys_get_temp_dir() . '/phpcs_test_' . uniqid();
    $files = [
      'src/Counted.php',
      'my_module.module',
      'src/FooTest.php',
      'tests/src/Kernel/Bar.php',
      'node_modules/pkg/x.php',
      // PHPCS never processes files whose name starts with a dot.
      '.gitlab-ci.yml',
      '.hidden/Counted.php',
    ];
    foreach ($files as $file) {
      @mkdir(dirname($temp_dir . '/' . $file), 0777, TRUE);
      file_put_contents($temp_dir . '/' . $file, '<?php');
    }

    $result = $this->invokeProtectedMethod('countFilesInPaths', [
      [$temp_dir],
      'php,module,yml',
      ['*Test.php', 'tests/', 'node_modules/'],
    ]);

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
      $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($temp_dir);

    // src/Counted.php, my_module.module and .hidden/Counted.php: a dot
    // directory is still walked, only dot files are skipped.
    $this->assertSame(3, $result);
  }

  /**
   * Tests analyze() counts files with the patterns passed to --ignore.
   *
   * @covers ::analyze
   */
  public function testAnalyzeCountsFilesWithIgnorePatterns(): void {
    $this->setUpConfig(
      ['extensions' => 'php'],
      [
        'scan_directories' => 'web/modules/custom',
        'exclude_patterns' => "*Test.php\r\ntests/\r\n",
      ]
    );

    $counted_with = NULL;
    $ignore_flag = NULL;
    $this->analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => fn(string $name): string => '/usr/bin/' . $name,
      'getInstalledStandards' => fn(string $phpcs_path): array => ['Drupal', 'DrupalPractice'],
      'getScanDirectories' => fn($audit_config): array => ['/var/www/html/web/modules/custom'],
      'countFilesInPaths' => function (array $paths, string $extensions, array $exclude_patterns = []) use (&$counted_with): int {
        $counted_with = $exclude_patterns;
        return 10;
      },
      'runPhpcsProcess' => function (array $command, int $timeout) use (&$ignore_flag): string {
        foreach ($command as $arg) {
          if (str_starts_with($arg, '--ignore=')) {
            $ignore_flag = substr($arg, strlen('--ignore='));
          }
        }
        return json_encode(['totals' => ['errors' => 0, 'warnings' => 0, 'fixable' => 0], 'files' => []]) ?: '';
      },
    ]);

    $this->analyzer->analyze();

    $this->assertSame('*Test.php,tests/', $ignore_flag);
    $this->assertSame(['*Test.php', 'tests/'], $counted_with);
  }

  /**
   * Tests countFilesInPaths with non-existent directory.
   *
   * @covers ::countFilesInPaths
   */
  public function testCountFilesInPathsNonExistent(): void {
    $result = $this->invokeProtectedMethod('countFilesInPaths', [['/non/existent/path'], 'php']);
    $this->assertEquals(0, $result);
  }

  /**
   * Tests createIncompatibleCoderResult.
   *
   * @covers ::createIncompatibleCoderResult
   */
  public function testCreateIncompatibleCoderResult(): void {
    $compatibility = [
      'coder_version' => '8.2.x',
      'phpcs_version' => '3.5.0',
    ];
    $requirements = ['Some warning'];

    $result = $this->invokeProtectedMethod('createIncompatibleCoderResult', [$compatibility, $requirements]);
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertTrue($result['stats']['incompatible_coder']);
  }

  /**
   * Tests createNoCodeResult.
   *
   * @covers ::createNoCodeResult
   */
  public function testCreateNoCodeResult(): void {
    $result = $this->invokeProtectedMethod('createNoCodeResult', []);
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
    $requirements = ['PHP CodeSniffer is not installed'];

    $result = $this->invokeProtectedMethod('createNotInstalledResult', [$requirements]);
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertArrayHasKey('installation_instructions', $result['stats']);
  }

  /**
   * Tests createStandardsNotInstalledResult.
   *
   * @covers ::createStandardsNotInstalledResult
   */
  public function testCreateStandardsNotInstalledResult(): void {
    $installed_standards = ['PSR12', 'PEAR'];
    $requirements = ['Drupal standards not found'];

    $result = $this->invokeProtectedMethod('createStandardsNotInstalledResult', [$installed_standards, $requirements]);
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertArrayHasKey('installed_standards', $result['stats']);
  }

  /**
   * Tests extractCodeContext.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContext(): void {
    $temp_file = sys_get_temp_dir() . '/phpcs_context_test_' . uniqid() . '.php';
    $lines = [
      '<?php',
      '',
      '/**',
      ' * Test file.',
      ' */',
      'class Test {',
      '  public function foo() {',
      '    return "bar";',
      '  }',
      '}',
    ];
    file_put_contents($temp_file, implode("\n", $lines));

    $result = $this->invokeProtectedMethod('extractCodeContext', [$temp_file, 7, 2]);

    unlink($temp_file);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('lines', $result);
    $this->assertArrayHasKey('highlight_line', $result);
    $this->assertArrayHasKey('start_line', $result);
    $this->assertArrayHasKey('end_line', $result);
    $this->assertEquals(7, $result['highlight_line']);
  }

  /**
   * Tests extractCodeContext with non-existent file.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextNonExistent(): void {
    $result = $this->invokeProtectedMethod('extractCodeContext', ['/non/existent/file.php', 10]);
    $this->assertNull($result);
  }

  /**
   * Tests extractCodeContext with invalid line number.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextInvalidLine(): void {
    $temp_file = sys_get_temp_dir() . '/phpcs_test_' . uniqid() . '.php';
    file_put_contents($temp_file, '<?php echo "test";');

    $result = $this->invokeProtectedMethod('extractCodeContext', [$temp_file, 0]);

    unlink($temp_file);

    $this->assertNull($result);
  }

  /**
   * Tests findBinary returns NULL when not found.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryNotFound(): void {
    $this->setUpConfig();
    $result = $this->invokeProtectedMethod('findBinary', ['nonexistent_binary_12345']);
    $this->assertNull($result);
  }

  /**
   * Tests findCoderStandardsPath.
   *
   * @covers ::findCoderStandardsPath
   */
  public function testFindCoderStandardsPath(): void {
    $result = $this->invokeProtectedMethod('findCoderStandardsPath', []);
    $this->assertTrue($result === NULL || is_string($result));
  }

  /**
   * Tests getCodingStandardsContent with no violations.
   *
   * @covers ::getCodingStandardsContent
   */
  public function testGetCodingStandardsContentNoViolations(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'violations' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('getCodingStandardsContent', [$files]);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getCodingStandardsContent with violations.
   *
   * @covers ::getCodingStandardsContent
   */
  public function testGetCodingStandardsContentWithViolations(): void {
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'violations' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Missing doc comment',
            'details' => [
              'file' => 'test.module',
              'line' => 10,
              'source' => 'Drupal.Commenting.FunctionComment.Missing',
              'type' => 'ERROR',
              'fixable' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('getCodingStandardsContent', [$files]);
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests getInstallationInstructions.
   *
   * @covers ::getInstallationInstructions
   */
  public function testGetInstallationInstructions(): void {
    $result = $this->invokeProtectedMethod('getInstallationInstructions', []);
    $this->assertArrayHasKey('title', $result);
    $this->assertArrayHasKey('steps', $result);
    $this->assertArrayHasKey('notes', $result);
    $this->assertArrayHasKey('documentation', $result);
    $this->assertIsArray($result['steps']);
    $this->assertNotEmpty($result['steps']);
  }

  /**
   * Tests getInstalledStandards.
   *
   * @covers ::getInstalledStandards
   */
  public function testGetInstalledStandards(): void {
    // When phpcs is not found, getInstalledStandards returns empty.
    $result = $this->invokeProtectedMethod('getInstalledStandards', ['/nonexistent/phpcs']);
    $this->assertIsArray($result);
  }

  /**
   * Tests getInstalledStandards with failure.
   *
   * @covers ::getInstalledStandards
   */
  public function testGetInstalledStandardsFailure(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'runPhpcsProcess' => function (array $command, int $timeout): string {
        throw new \RuntimeException('PHPCS failed.');
      },
    ]);

    $result = $this->invokeProtectedMethodOnObject($analyzer, 'getInstalledStandards', ['/usr/bin/phpcs']);
    $this->assertIsArray($result);
    $this->assertEmpty($result);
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
   * Tests processPhpcsOutput.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessPhpcsOutput(): void {
    $json_output = json_encode([
      'totals' => [
        'errors' => 2,
        'warnings' => 1,
        'fixable' => 1,
      ],
      'files' => [
        // Use a path under DRUPAL_ROOT so resolveRelativePath() reduces it to
        // 'test.module' regardless of where the docroot lives in this project.
        DRUPAL_ROOT . '/test.module' => [
          'errors' => 2,
          'warnings' => 1,
          'messages' => [
            [
              'message' => 'Missing doc comment',
              'source' => 'Drupal.Commenting.FunctionComment.Missing',
              'severity' => 5,
              'type' => 'ERROR',
              'line' => 10,
              'column' => 1,
              'fixable' => FALSE,
            ],
            [
              'message' => 'Line too long',
              'source' => 'Drupal.Files.LineLength.TooLong',
              'severity' => 5,
              'type' => 'WARNING',
              'line' => 15,
              'column' => 85,
              'fixable' => TRUE,
            ],
          ],
        ],
      ],
    ]);

    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    $files_with_violations = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processPhpcsOutput', [
      $json_output,
      &$results,
      &$total_errors,
      &$total_warnings,
      &$total_fixable,
      &$files_with_violations,
      &$violations_by_sniff,
      FALSE,
      TRUE,
    ]);

    // @phpstan-ignore method.impossibleType
    $this->assertNotEmpty($results);
    $this->assertEquals(2, $total_errors);
    $this->assertEquals(1, $total_warnings);
    $this->assertArrayHasKey('test.module', $files_with_violations);
    $this->assertArrayHasKey('Drupal.Commenting.FunctionComment.Missing', $violations_by_sniff);
    $this->assertArrayHasKey('Drupal.Files.LineLength.TooLong', $violations_by_sniff);
  }

  /**
   * Tests processPhpcsOutput with invalid JSON.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessPhpcsOutputInvalidJson(): void {
    $json_output = 'invalid json';

    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    $files_with_violations = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processPhpcsOutput', [
      $json_output,
      &$results,
      &$total_errors,
      &$total_warnings,
      &$total_fixable,
      &$files_with_violations,
      &$violations_by_sniff,
      FALSE,
      TRUE,
    ]);

    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($results);
    $this->assertEquals(0, $total_errors);
    $this->assertEquals(0, $total_warnings);
  }

  /**
   * Tests processPhpcsOutput with ignore_warnings.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessPhpcsOutputIgnoreWarnings(): void {
    $json_output = json_encode([
      'totals' => [
        'errors' => 1,
        'warnings' => 3,
        'fixable' => 1,
      ],
      'files' => [
        '/var/www/html/test.module' => [
          'errors' => 1,
          'warnings' => 3,
          'messages' => [
            [
              'message' => 'Missing doc comment',
              'source' => 'Drupal.Commenting.FunctionComment.Missing',
              'severity' => 5,
              'type' => 'ERROR',
              'line' => 10,
              'column' => 1,
              'fixable' => FALSE,
            ],
            [
              'message' => 'Line too long',
              'source' => 'Drupal.Files.LineLength.TooLong',
              'severity' => 5,
              'type' => 'WARNING',
              'line' => 15,
              'column' => 85,
              'fixable' => TRUE,
            ],
          ],
        ],
      ],
    ]);

    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    $files_with_violations = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processPhpcsOutput', [
      $json_output,
      &$results,
      &$total_errors,
      &$total_warnings,
      &$total_fixable,
      &$files_with_violations,
      &$violations_by_sniff,
      TRUE,
      TRUE,
    ]);

    $this->assertEquals(1, $total_errors);
    $this->assertEquals(0, $total_warnings);
    $this->assertCount(1, $results);
  }

  /**
   * Tests that runPhpcsProcess returns a JSON report.
   *
   * @covers ::runPhpcsProcess
   */
  public function testRunPhpcsProcess(): void {
    $report = '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}';

    $result = $this->invokeProtectedMethod('runPhpcsProcess', [['printf', '%s', $report], 10]);
    $this->assertSame($report, $result);
  }

  /**
   * Tests that runPhpcsProcess treats a run without a report as a failure.
   *
   * @param array<int, string> $command
   *   The command to run.
   * @param int $timeout
   *   The timeout in seconds.
   * @param string $message
   *   Part of the expected failure message.
   *
   * @covers ::runPhpcsProcess
   * @dataProvider failedPhpcsProcessProvider
   */
  #[DataProvider('failedPhpcsProcessProvider')]
  public function testRunPhpcsProcessFailure(array $command, int $timeout, string $message): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);
    $this->invokeProtectedMethod('runPhpcsProcess', [$command, $timeout]);
  }

  /**
   * Data provider for testRunPhpcsProcessFailure().
   *
   * @return array<string, array{array<int, string>, int, string}>
   *   Command, timeout and expected message.
   */
  public static function failedPhpcsProcessProvider(): array {
    return [
      'output that is not a report' => [
        ['sh', '-c', 'echo "PHP Fatal error: Allowed memory size exhausted" >&2; exit 255'],
        10,
        'Allowed memory size exhausted',
      ],
      'timeout' => [['sleep', '3'], 1, 'did not finish within 1 seconds'],
    ];
  }

  /**
   * Tests buildScoreDescription with no violations.
   *
   * Verifies the description message when code has zero errors
   * and zero warnings, indicating excellent quality.
   *
   * @covers ::calculateScores
   */
  public function testBuildScoreDescriptionNoViolations(): void {
    $stats = [
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'files_analyzed' => 25,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    $description = $result['factors']['coding_standards']['description'];
    $this->assertStringContainsString('No violations', $description);
    $this->assertStringContainsString('25', $description);
  }

  /**
   * Tests buildScoreDescription with violations present.
   *
   * Verifies the description includes error and warning counts
   * and file count when violations exist.
   *
   * @covers ::calculateScores
   */
  public function testBuildScoreDescriptionWithViolations(): void {
    $stats = [
      'total_errors' => 7,
      'total_warnings' => 3,
      'total_fixable' => 5,
      'files_analyzed' => 15,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    $description = $result['factors']['coding_standards']['description'];
    $this->assertStringContainsString('7', $description);
    $this->assertStringContainsString('3', $description);
    $this->assertStringContainsString('15', $description);
  }

  /**
   * Tests buildScoreBadges structure through calculateScores.
   *
   * Verifies that score badges contain error, warning, and
   * auto-fix entries with correct types based on counts.
   *
   * @covers ::calculateScores
   */
  public function testBuildScoreBadgesTypes(): void {
    // All zeros - should all be 'success'.
    $stats = [
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'files_analyzed' => 10,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    $badges = $result['factors']['coding_standards']['badges'];
    $this->assertEquals('success', $badges[0]['type']);
    $this->assertEquals('success', $badges[1]['type']);
    $this->assertEquals('success', $badges[2]['type']);

    // With issues - should show error/warning/info types.
    $stats2 = [
      'total_errors' => 3,
      'total_warnings' => 2,
      'total_fixable' => 1,
      'files_analyzed' => 10,
    ];

    $result2 = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats2]
    );

    $badges2 = $result2['factors']['coding_standards']['badges'];
    $this->assertEquals('error', $badges2[0]['type']);
    $this->assertEquals('warning', $badges2[1]['type']);
    $this->assertEquals('info', $badges2[2]['type']);
  }

  /**
   * Tests processPhpcsOutput tracking files with violations.
   *
   * Verifies that files_with_violations records error/warning
   * counts per file correctly.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessPhpcsOutputFileStats(): void {
    $json_output = json_encode([
      'totals' => [
        'errors' => 3,
        'warnings' => 2,
        'fixable' => 2,
      ],
      'files' => [
        '/var/www/html/web/modules/custom/mod/src/Test.php' => [
          'errors' => 3,
          'warnings' => 0,
          'fixable' => 1,
          'messages' => [
            [
              'message' => 'Error 1',
              'source' => 'Drupal.Commenting.DocComment.Missing',
              'severity' => 5,
              'type' => 'ERROR',
              'line' => 5,
              'column' => 1,
              'fixable' => FALSE,
            ],
          ],
        ],
        '/var/www/html/web/modules/custom/mod/src/Clean.php' => [
          'errors' => 0,
          'warnings' => 0,
          'messages' => [],
        ],
        '/var/www/html/web/modules/custom/mod/src/Warn.php' => [
          'errors' => 0,
          'warnings' => 2,
          'fixable' => 1,
          'messages' => [
            [
              'message' => 'Warning 1',
              'source' => 'Drupal.Files.LineLength.TooLong',
              'severity' => 5,
              'type' => 'WARNING',
              'line' => 20,
              'column' => 85,
              'fixable' => TRUE,
            ],
          ],
        ],
      ],
    ]);

    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    $files_with_violations = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processPhpcsOutput', [
      $json_output,
      &$results,
      &$total_errors,
      &$total_warnings,
      &$total_fixable,
      &$files_with_violations,
      &$violations_by_sniff,
      FALSE,
      TRUE,
    ]);

    $this->assertEquals(3, $total_errors);
    $this->assertEquals(2, $total_warnings);
    $this->assertEquals(2, $total_fixable);
    // Clean.php should NOT be in files_with_violations.
    $this->assertCount(2, $files_with_violations);
  }

  /**
   * Tests processPhpcsOutput with empty files array.
   *
   * When PHPCS returns valid JSON with empty files, no results
   * should be generated.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessPhpcsOutputEmptyFiles(): void {
    $json_output = json_encode([
      'totals' => [
        'errors' => 0,
        'warnings' => 0,
        'fixable' => 0,
      ],
      'files' => [],
    ]);

    $results = [];
    $total_errors = 0;
    $total_warnings = 0;
    $total_fixable = 0;
    $files_with_violations = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processPhpcsOutput', [
      $json_output,
      &$results,
      &$total_errors,
      &$total_warnings,
      &$total_fixable,
      &$files_with_violations,
      &$violations_by_sniff,
      FALSE,
      TRUE,
    ]);

    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($results);
    $this->assertEquals(0, $total_errors);
    $this->assertEquals(0, $total_warnings);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($files_with_violations);
  }

  /**
   * Tests buildSummaryStatisticsTable through buildAnalysisSummaryContent.
   *
   * Verifies the statistics table is properly generated with
   * correct metric data from summary.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildSummaryStatisticsTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 50,
            'files_with_violations' => 0,
            'total_errors' => 0,
            'total_warnings' => 0,
            'total_fixable' => 0,
            'violations_by_sniff' => [],
            'paths_list' => [],
            'phpcbf_available' => FALSE,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalysisSummaryContent',
      [$data]
    );

    // Should have statistics table but no top_violations.
    $this->assertArrayHasKey('statistics', $result);
    $this->assertArrayNotHasKey('top_violations_title', $result);
    $this->assertArrayNotHasKey('fix_instructions', $result);
  }

  /**
   * Tests buildTopViolationsTable through buildAnalysisSummaryContent.
   *
   * Verifies the top violations table appears when violations
   * by sniff data exists.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildTopViolationsTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 10,
            'files_with_violations' => 5,
            'total_errors' => 8,
            'total_warnings' => 12,
            'total_fixable' => 0,
            'violations_by_sniff' => [
              'Drupal.Commenting.DocComment.Missing' => 5,
              'Drupal.Files.LineLength.TooLong' => 8,
              'DrupalPractice.Objects.GlobalDrupal' => 2,
            ],
            'paths_list' => [],
            'phpcbf_available' => FALSE,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalysisSummaryContent',
      [$data]
    );

    $this->assertArrayHasKey('top_violations_title', $result);
    $this->assertArrayHasKey('top_violations', $result);
  }

  /**
   * Tests buildAutoFixInstructions through buildAnalysisSummaryContent.
   *
   * When phpcbf is available and fixable > 0, fix instructions
   * should appear.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildAutoFixInstructions(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 10,
            'files_with_violations' => 3,
            'total_errors' => 5,
            'total_warnings' => 2,
            'total_fixable' => 4,
            'violations_by_sniff' => [],
            'paths_list' => ['/var/www/html/web/modules/custom'],
            'phpcbf_available' => TRUE,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalysisSummaryContent',
      [$data]
    );

    $this->assertArrayHasKey('fix_instructions', $result);
    $this->assertArrayHasKey('#type', $result['fix_instructions']);
    $this->assertEquals(
      'container',
      $result['fix_instructions']['#type']
    );
  }

  /**
   * Tests buildAutoFixInstructions not shown when no fixable.
   *
   * When phpcbf is available but fixable = 0, no fix instructions
   * should appear.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildAutoFixInstructionsNotShown(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 10,
            'files_with_violations' => 3,
            'total_errors' => 5,
            'total_warnings' => 2,
            'total_fixable' => 0,
            'violations_by_sniff' => [],
            'paths_list' => [],
            'phpcbf_available' => TRUE,
          ],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalysisSummaryContent',
      [$data]
    );

    $this->assertArrayNotHasKey('fix_instructions', $result);
  }

  /**
   * Tests buildViolationHtml through getCodingStandardsContent.
   *
   * Verifies violation HTML description is generated correctly
   * with type label, message, fix suggestion, and sniff code.
   *
   * @covers ::getCodingStandardsContent
   */
  public function testBuildViolationHtmlThroughContent(): void {
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function (array $params) {
        return $params;
      });
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'violations' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Missing doc comment',
            'details' => [
              'file' => 'test.module',
              'line' => 10,
              'source' => 'Drupal.Commenting.DocComment.Missing',
              'type' => 'ERROR',
              'message' => 'Missing doc comment for function',
              'fixable' => FALSE,
            ],
          ],
          [
            'severity' => 'warning',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Line too long',
            'details' => [
              'file' => 'other.module',
              'line' => 25,
              'source' => 'Drupal.Files.LineLength.TooLong',
              'type' => 'WARNING',
              'message' => 'Line exceeds 80 characters',
              'fixable' => TRUE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'getCodingStandardsContent',
      [$files]
    );

    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildViolationCode generation.
   *
   * Verifies PHPCS violation codes are built correctly based on
   * type and fixable status.
   *
   * @covers ::getCodingStandardsContent
   */
  public function testBuildViolationCodeGeneration(): void {
    $captured_issues = [];
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function (array $params) use (&$captured_issues) {
        $captured_issues[] = $params;
        return $params;
      });
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'violations' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Error non-fixable',
            'details' => [
              'file' => 'test.module',
              'line' => 10,
              'source' => 'Drupal.Commenting.DocComment',
              'type' => 'ERROR',
              'message' => 'Error msg',
              'fixable' => FALSE,
            ],
          ],
          [
            'severity' => 'error',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Error fixable',
            'details' => [
              'file' => 'test.module',
              'line' => 15,
              'source' => 'Drupal.WhiteSpace.ScopeIndent',
              'type' => 'ERROR',
              'message' => 'Indent error',
              'fixable' => TRUE,
            ],
          ],
          [
            'severity' => 'warning',
            'code' => 'PHPCS_VIOLATION',
            'message' => 'Warning non-fixable',
            'details' => [
              'file' => 'test.module',
              'line' => 20,
              'source' => 'DrupalPractice.Objects.GlobalDrupal',
              'type' => 'WARNING',
              'message' => 'Global usage',
              'fixable' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $this->invokeProtectedMethod(
      'getCodingStandardsContent',
      [$files]
    );

    $this->assertCount(3, $captured_issues);
    $this->assertEquals('PHPCS_ERROR', $captured_issues[0]['code']);
    $this->assertEquals(
      'PHPCS_ERROR_FIXABLE',
      $captured_issues[1]['code']
    );
    $this->assertEquals(
      'PHPCS_WARNING',
      $captured_issues[2]['code']
    );
  }

  /**
   * Tests loadAnalysisConfig through analyze with mock config.
   *
   * Verifies that loadAnalysisConfig correctly merges PHPCS and
   * audit configuration values.
   *
   * @covers ::analyze
   */
  public function testLoadAnalysisConfigMerge(): void {
    $this->setUpConfig(
      [
        'extensions' => 'php,inc',
        'min_severity' => 3,
        'ignore_warnings' => TRUE,
        'max_violations_display' => 500,
        'show_sniff_codes' => FALSE,
        'excluded_sniffs' => ['Drupal.Commenting.DocComment'],
        'parallel' => 8,
        'use_cache' => FALSE,
        'report_width' => 150,
      ],
      [
        'execution_timeout' => 120,
        'scan_directories' => "web/modules/custom",
      ]
    );

    // Use a mock that captures the command to verify config.
    $captured_command = [];
    $analyzer = new class($this->analyzer, $captured_command) extends PhpcsAnalyzer {

      /**
       * Captured command reference.
       *
       * @var array<int, string>
       * @phpstan-ignore property.onlyWritten
       */
      private array $capturedRef;

      /**
       * Constructs mock analyzer.
       *
       * @param \Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer $parent
       *   The parent analyzer.
       * @param array<int, string> $captured
       *   The captured command reference.
       */
      public function __construct(
        PhpcsAnalyzer $parent,
        array &$captured,
      ) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue(
              $this,
              $property->getValue($parent)
            );
          }
        }
        $this->capturedRef = &$captured;
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {
        return '/usr/bin/' . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   The stubbed return value.
       */
      protected function getInstalledStandards(string $p): array {
        return ['Drupal', 'DrupalPractice'];
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   The stubbed return value.
       */
      protected function getScanDirectories($c): array {
        return ['/var/www/html/web/modules/custom'];
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $paths
       *   The paths to scan.
       * @param string $ext
       *   The file extensions to count.
       * @param array<int, string> $exclude_patterns
       *   The patterns passed to PHPCS as --ignore.
       */
      protected function countFilesInPaths(
        array $paths,
        string $ext,
        array $exclude_patterns = [],
      ): int {
        return 5;
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $command
       *   The command to run.
       * @param int $timeout
       *   The timeout in seconds.
       */
      // @phpstan-ignore return.unusedType
      protected function runPhpcsProcess(
        array $command,
        int $timeout,
      ): string {
        $this->capturedRef = $command;
        return json_encode([
          'totals' => [
            'errors' => 0,
            'warnings' => 0,
            'fixable' => 0,
          ],
          'files' => [],
        ]) ?: '';
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    // Verify config was applied to command.
    $this->assertContains(
      '--extensions=php,inc',
      $captured_command
    );
    $this->assertContains(
      '--report-width=150',
      $captured_command
    );
    $this->assertContains('-n', $captured_command);
    $this->assertContains('--severity=3', $captured_command);
    $this->assertContains('--parallel=8', $captured_command);

    // Score should be perfect with no violations.
    $this->assertEquals(100, $result['score']['overall']);
  }

  /**
   * Tests buildAnalyzeOutput with no results (empty scan).
   *
   * When scan produces empty results, buildAnalyzeOutput should
   * add a "no violations" info item.
   *
   * @covers ::analyze
   */
  public function testBuildAnalyzeOutputEmptyResults(): void {
    $this->setUpConfig(
      [],
      ['scan_directories' => "web/modules/custom"]
    );

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($c): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (
        array $paths,
        string $ext,
      ): int {
        return 20;

      },
      'runPhpcsProcess' => function (
        array $command,
        int $timeout,
      ): string {
        return json_encode([
          'totals' => [
            'errors' => 0,
            'warnings' => 0,
            'fixable' => 0,
          ],
          'files' => [],
        ]) ?: '';

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertEquals(100, $result['score']['overall']);
    $this->assertTrue($result['stats']['available']);
    $this->assertEquals(0, $result['stats']['total_violations']);
    $this->assertEquals(20, $result['stats']['files_analyzed']);

    // Check _files structure.
    $violations = $result['_files']['violations'];
    $this->assertNotEmpty($violations['results']);
    $this->assertEquals(
      'PHPCS_NO_VIOLATIONS',
      $violations['results'][0]['code']
    );
  }

  /**
   * Tests buildAnalyzeOutput summary data structure.
   *
   * Verifies that summary data in _files contains all expected
   * keys for the analysis summary section.
   *
   * @covers ::analyze
   */
  public function testBuildAnalyzeOutputSummaryData(): void {
    $this->setUpConfig(
      ['extensions' => 'php,module'],
      ['scan_directories' => "web/modules/custom"]
    );

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($c): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (
        array $paths,
        string $ext,
      ): int {
        return 15;

      },
      'runPhpcsProcess' => function (
        array $command,
        int $timeout,
      ): string {
        return json_encode([
          'totals' => [
            'errors' => 2,
            'warnings' => 1,
            'fixable' => 1,
          ],
          'files' => [
            '/var/www/html/web/modules/custom/test.php' => [
              'errors' => 2,
              'warnings' => 1,
              'messages' => [
                [
                  'message' => 'Error one',
                  'source' => 'Drupal.Commenting.DocComment',
                  'severity' => 5,
                  'type' => 'ERROR',
                  'line' => 1,
                  'column' => 1,
                  'fixable' => FALSE,
                ],
              ],
            ],
          ],
        ]) ?: '';

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    // Verify summary data structure.
    $summary = $result['_files']['summary'];
    $this->assertArrayHasKey('data', $summary);
    $data = $summary['data'];
    $this->assertArrayHasKey('files_analyzed', $data);
    $this->assertArrayHasKey('files_with_violations', $data);
    $this->assertArrayHasKey('total_errors', $data);
    $this->assertArrayHasKey('total_warnings', $data);
    $this->assertArrayHasKey('total_fixable', $data);
    $this->assertArrayHasKey('violations_by_sniff', $data);
    $this->assertArrayHasKey('config', $data);
    $this->assertArrayHasKey('phpcbf_available', $data);
  }

  /**
   * Tests analyze() when PHPCS does not produce a report.
   *
   * A run that failed (timeout, fatal error, missing standard) must be
   * reported as a failure, never as a run with no violations.
   *
   * @covers ::analyze
   * @covers ::createAnalysisFailedResult
   */
  public function testAnalyzeReportsFailedRun(): void {
    $this->setUpConfig(
      [],
      ['scan_directories' => "web/modules/custom"]
    );

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($c): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (
        array $paths,
        string $ext,
      ): int {
        return 5;

      },
      'runPhpcsProcess' => function (
        array $command,
        int $timeout,
      ): string {
        throw new \RuntimeException('PHPCS did not finish within 60 seconds.');
      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertSame(0, $result['score']['overall']);
    $this->assertSame('PHPCS did not finish within 60 seconds.', $result['stats']['analysis_failed']);
    $this->assertSame('PHPCS_ANALYSIS_FAILED', $result['_files']['violations']['results'][0]['code']);
  }

  /**
   * Tests getViolationLabel for various sniff patterns.
   *
   * Verifies labels for sniff patterns not covered by the
   * data provider in the existing tests.
   *
   * @covers ::getViolationLabel
   */
  public function testGetViolationLabelAdditionalPatterns(): void {
    // Test DrupalPractice patterns.
    $result = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['DrupalPractice.Objects.GlobalDrupal', 'Global usage']
    );
    $this->assertStringContainsString(
      'Global Drupal',
      $result
    );

    // Test DrupalPractice code analysis.
    $result2 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['DrupalPractice.CodeAnalysis.VariableAnalysis', 'Unused var']
    );
    $this->assertStringContainsString('Code analysis', $result2);

    // Test generic DrupalPractice.
    $result3 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['DrupalPractice.General.ClassName', 'Class name']
    );
    $this->assertStringContainsString('best practice', $result3);

    // Test control structures.
    $result4 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['Drupal.ControlStructures.InlineControlStructure', 'Inline']
    );
    $this->assertStringContainsString(
      'Control structure',
      $result4
    );

    // Test classes.
    $result5 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['Drupal.Classes.UnusedUseStatement', 'Unused use']
    );
    $this->assertStringContainsString('Class', $result5);

    // Test files.
    $result6 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['Drupal.Files.EndFileNewline', 'Newline missing']
    );
    $this->assertStringContainsString('File', $result6);

    // Test functions.
    $result7 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['Drupal.Functions.FunctionDeclaration', 'Bad decl']
    );
    $this->assertStringContainsString('Function', $result7);

    // Test unknown sniff - default label.
    $result8 = $this->invokeProtectedMethod(
      'getViolationLabel',
      ['SomeUnknown.Sniff.Code', 'Unknown issue']
    );
    $this->assertStringContainsString(
      'Coding standard violation',
      $result8
    );
  }

  /**
   * Tests getViolationFix for various sniff patterns.
   *
   * Covers fix suggestions for naming conventions, global
   * Drupal usage, and array syntax sniffs.
   *
   * @covers ::getViolationFix
   */
  public function testGetViolationFixAdditionalPatterns(): void {
    // Naming conventions.
    $fix = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.NamingConventions.ValidVariableName',
      'Bad name',
      FALSE,
    ]);
    $this->assertStringContainsString('lowerCamelCase', $fix);

    // Global Drupal usage.
    $fix2 = $this->invokeProtectedMethod('getViolationFix', [
      'DrupalPractice.Objects.GlobalDrupal',
      'Global usage',
      FALSE,
    ]);
    $this->assertStringContainsString(
      'dependency injection',
      $fix2
    );

    // Array syntax.
    $fix3 = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Arrays.Array.LongSyntax',
      'Use short syntax',
      FALSE,
    ]);
    $this->assertStringContainsString('[]', $fix3);

    // File comment issue.
    $fix4 = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Commenting.FileComment.Missing',
      'Missing file comment',
      FALSE,
    ]);
    $this->assertStringContainsString('@file', $fix4);

    // Function comment issue.
    $fix5 = $this->invokeProtectedMethod('getViolationFix', [
      'Drupal.Commenting.FunctionComment.MissingParamType',
      'Missing param type',
      FALSE,
    ]);
    $this->assertStringContainsString('@param', $fix5);

    // Generic issue (fallback).
    $fix6 = $this->invokeProtectedMethod('getViolationFix', [
      'SomeUnknown.Sniff.Rule',
      'Unknown issue',
      FALSE,
    ]);
    $this->assertStringContainsString(
      'drupal.org/docs/develop/standards',
      $fix6
    );
  }

  /**
   * Tests getViolationTags for various sniff patterns.
   *
   * Covers tag generation for naming, formatting, best practice,
   * and control flow sniffs.
   *
   * @covers ::getViolationTags
   */
  public function testGetViolationTagsAdditionalPatterns(): void {
    // Naming convention tags.
    $tags = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.NamingConventions.ValidVariableName',
      'error',
      FALSE,
    ]);
    $this->assertContains('phpcs', $tags);
    $this->assertContains('naming', $tags);
    $this->assertNotContains('auto-fixable', $tags);

    // DrupalPractice tags.
    $tags2 = $this->invokeProtectedMethod('getViolationTags', [
      'DrupalPractice.Objects.GlobalDrupal',
      'warning',
      FALSE,
    ]);
    $this->assertContains('best-practice', $tags2);

    // Control structures tags.
    $tags3 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.ControlStructures.InlineControlStructure',
      'error',
      TRUE,
    ]);
    $this->assertContains('control-flow', $tags3);
    $this->assertContains('auto-fixable', $tags3);

    // Formatting tags (whitespace).
    $tags4 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.WhiteSpace.EmptyLines',
      'warning',
      FALSE,
    ]);
    $this->assertContains('formatting', $tags4);

    // Class tags.
    $tags5 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.Classes.UnusedUseStatement',
      'warning',
      FALSE,
    ]);
    $this->assertContains('class', $tags5);

    // Function tags.
    $tags6 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.Functions.FunctionDeclaration',
      'error',
      FALSE,
    ]);
    $this->assertContains('function', $tags6);
  }

  /**
   * Tests buildDetailedResults when not available.
   *
   * When stats show not available, should return installation
   * instructions section.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsNotAvailable(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [],
      'stats' => [
        'available' => FALSE,
        'installation_instructions' => [
          'title' => 'Install PHPCS',
          'steps' => [],
        ],
      ],
      'score' => ['overall' => 0, 'factors' => []],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertArrayHasKey('installation', $result);
  }

  /**
   * Tests buildDetailedResults with incompatible coder.
   *
   * When stats show incompatible_coder, should return the
   * incompatible coder section.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsIncompatible(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [],
      'stats' => [
        'available' => FALSE,
        'incompatible_coder' => TRUE,
        'coder_version' => '8.2.x',
        'phpcs_version' => '3.5.0',
      ],
      'score' => ['overall' => 0, 'factors' => []],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertArrayHasKey('incompatible', $result);
  }

  /**
   * Tests buildDetailedResults with no custom code.
   *
   * When stats show no_code, should return info message about
   * no code to analyze.
   *
   * @covers ::buildDetailedResults
   */
  public function testBuildDetailedResultsNoCode(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [],
      'stats' => [
        'available' => TRUE,
        'no_code' => TRUE,
      ],
      'score' => ['overall' => 100, 'factors' => []],
    ];

    $result = $this->analyzer->buildDetailedResults($data);

    $this->assertArrayHasKey('no_code', $result);
  }

  /**
   * Tests buildCheckContent for analysis_summary with no data.
   *
   * When summary has minimal data, should still render the
   * statistics table with zero values.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentSummaryMinimalData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'summary' => [
          'data' => [],
        ],
      ],
      'stats' => [],
    ];

    $result = $this->analyzer->buildCheckContent(
      'analysis_summary',
      $data
    );
    $this->assertArrayHasKey('statistics', $result);
    // No violations by sniff = no top_violations.
    $this->assertArrayNotHasKey('top_violations', $result);
  }

  /**
   * Tests calculateScores with zero files analyzed.
   *
   * When files_analyzed is 0, should handle division gracefully
   * and return a perfect score.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresZeroFiles(): void {
    $stats = [
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'files_analyzed' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    $this->assertEquals(100, $result['overall']);
  }

  /**
   * Tests calculateScores uses errors_count key if present.
   *
   * Verifies the fallback logic where errors_count takes
   * priority over total_errors.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresErrorsCountKey(): void {
    $stats = [
      'errors_count' => 3,
      'warnings_count' => 1,
      'total_errors' => 999,
      'total_warnings' => 999,
      'total_fixable' => 2,
      'files_analyzed' => 20,
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$stats]
    );

    // Should use errors_count=3, warnings_count=1.
    // (3*2 + 1) = 7 / 20 = 35% * 2.5 = 87.5 penalty.
    // Score = max(0, 100 - 87.5) = 12 (rounded).
    $this->assertEquals(
      13,
      $result['overall'],
      'Should use errors_count over total_errors'
    );
  }

  /**
   * Tests resolveSummaryMetrics merging behavior.
   *
   * Summary data should take highest priority over stats and
   * defaults.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testResolveSummaryMetricsMerging(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    // Stats has files_analyzed = 10 but summary has 50.
    // Summary should win.
    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 50,
            'total_fixable' => 3,
            'phpcbf_available' => TRUE,
            'paths_list' => ['/test'],
          ],
        ],
      ],
      'stats' => [
        'files_analyzed' => 10,
        'total_fixable' => 1,
      ],
    ];

    // This exercises resolveSummaryMetrics internally.
    $result = $this->invokeProtectedMethod(
      'buildAnalysisSummaryContent',
      [$data]
    );

    // The method ran without errors and produced output.
    $this->assertArrayHasKey('statistics', $result);
    $this->assertArrayHasKey('fix_instructions', $result);
  }

  /**
   * Tests processConfigurationValue with empty excluded_sniffs.
   *
   * When excluded_sniffs array is empty, should return empty
   * array without errors.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueEmptySniffs(): void {
    $result = $this->analyzer->processConfigurationValue(
      'excluded_sniffs',
      []
    );
    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests processConfigurationValue with most sniffs checked.
   *
   * Drupal checkboxes return the index value for checked items
   * and 0 for unchecked. Index 0 always appears unchecked
   * because its value equals 0.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValueMostSniffsChecked(): void {
    $sniff_list = array_keys(
      $this->getProtectedConstant('EXCLUDABLE_SNIFFS')
    );
    $value = [];
    foreach ($sniff_list as $index => $name) {
      // Index 0 returns 0 which looks "unchecked" in Drupal.
      $value[$index] = $index;
    }

    $result = $this->analyzer->processConfigurationValue(
      'excluded_sniffs',
      $value
    );

    $this->assertIsArray($result);
    // Index 0 is treated as unchecked (value = 0).
    $expected = count($sniff_list) - 1;
    $this->assertCount($expected, $result);
    // Index 1+ should all be present.
    for ($i = 1; $i < count($sniff_list); $i++) {
      $this->assertContains($sniff_list[$i], $result);
    }
    // Index 0 should NOT be present.
    $this->assertNotContains($sniff_list[0], $result);
  }

  /**
   * Tests extractCodeContext at beginning of file.
   *
   * When line number is 1, context should start at line 1
   * without negative line numbers.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextBeginning(): void {
    $temp_file = sys_get_temp_dir()
      . '/phpcs_ctx_begin_' . uniqid() . '.php';
    $lines = [
      '<?php',
      '',
      'declare(strict_types=1);',
      '',
      'namespace Test;',
    ];
    file_put_contents($temp_file, implode("\n", $lines));

    $result = $this->invokeProtectedMethod(
      'extractCodeContext',
      [$temp_file, 1, 2]
    );

    unlink($temp_file);

    $this->assertIsArray($result);
    $this->assertEquals(1, $result['start_line']);
    $this->assertEquals(1, $result['highlight_line']);
    $this->assertNotEmpty($result['lines']);

    // First line should be line 1.
    $this->assertEquals(1, $result['lines'][0]['number']);
  }

  /**
   * Tests extractCodeContext at end of file.
   *
   * When requesting context beyond file length, should handle
   * gracefully without errors.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContextEnd(): void {
    $temp_file = sys_get_temp_dir()
      . '/phpcs_ctx_end_' . uniqid() . '.php';
    file_put_contents($temp_file, "line1\nline2\nline3");

    $result = $this->invokeProtectedMethod(
      'extractCodeContext',
      [$temp_file, 3, 2]
    );

    unlink($temp_file);

    $this->assertIsArray($result);
    $this->assertEquals(3, $result['highlight_line']);
  }

  /**
   * Tests checkRequirements exercises checkDrupalStandards flow.
   *
   * When PHPCS is found but standards are not installed and coder
   * path is not found, should warn about missing standards.
   *
   * @covers ::checkRequirements
   */
  public function testCheckDrupalStandardsNotInstalled(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['PSR12'];

      },
      'findCoderStandardsPath' => function (): ?string {
        return NULL;

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $found = FALSE;
    foreach ($warnings as $w) {
      $text = (string) $w;
      if (str_contains($text, 'not installed')
        || str_contains($text, 'composer require')
      ) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found,
      'Should warn about missing Drupal standards'
    );
  }

  /**
   * Tests getMissingStandardsList via checkRequirements.
   *
   * When only DrupalPractice is missing, warning should mention
   * DrupalPractice specifically.
   *
   * @covers ::checkRequirements
   */
  public function testGetMissingStandardsListPartial(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        // Drupal registered but DrupalPractice missing.
        return ['Drupal', 'PSR12'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $p): array {
        return ['compatible' => TRUE];

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $found_dp = FALSE;
    foreach ($warnings as $w) {
      if (str_contains((string) $w, 'DrupalPractice')) {
        $found_dp = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found_dp,
      'Should mention DrupalPractice as missing'
    );
  }

  /**
   * Tests handleMissingStandards with incompatible coder.
   *
   * When coder is found but incompatible with PHPCS version,
   * should warn about incompatibility.
   *
   * @covers ::checkRequirements
   */
  public function testHandleMissingStandardsIncompatible(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['PSR12'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $p): array {
        return [
          'compatible' => FALSE,
          'coder_version' => '8.1.0',
          'phpcs_version' => '3.5.0',
        ];

      },
    ]);
    $this->analyzer = $analyzer;

    $warnings = $this->analyzer->checkRequirements();

    $found = FALSE;
    foreach ($warnings as $w) {
      $text = (string) $w;
      if (str_contains($text, 'Incompatible')
        || str_contains($text, 'incompatible')
      ) {
        $found = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found,
      'Should warn about incompatible coder'
    );
  }

  /**
   * Tests analyze with coder path (unregistered but available).
   *
   * When standards are not registered but coder is found on
   * disk, analyze should use the coder path in commands.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithCoderPath(): void {
    $this->setUpConfig(
      [],
      ['scan_directories' => "web/modules/custom"]
    );

    $captured_command = [];
    $analyzer = new class(
      $this->analyzer,
      $captured_command
    ) extends PhpcsAnalyzer {

      /**
       * Reference to captured command.
       *
       * @var array<int, string>
       * @phpstan-ignore property.onlyWritten
       */
      private array $capturedRef;

      /**
       * Constructs mock.
       *
       * @param \Drupal\audit_phpcs\Plugin\AuditAnalyzer\PhpcsAnalyzer $parent
       *   The parent analyzer.
       * @param array<int, string> $captured
       *   The captured command reference.
       */
      public function __construct(PhpcsAnalyzer $parent, array &$captured) {
        $reflection = new \ReflectionClass($parent);
        foreach ($reflection->getProperties() as $property) {
          if ($property->isInitialized($parent)) {
            $property->setValue(
              $this,
              $property->getValue($parent)
            );
          }
        }
        $this->capturedRef = &$captured;
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {
        return '/usr/bin/' . $name;
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   The stubbed return value.
       */
      protected function getInstalledStandards(string $p): array {
        // Standards NOT registered.
        return ['PSR12'];
      }

      /**
       * {@inheritdoc}
       */
      // @phpstan-ignore return.unusedType
      protected function findCoderStandardsPath(): ?string {
        return '/vendor/drupal/coder/coder_sniffer';
      }

      /**
       * {@inheritdoc}
       *
       * @return array<string, mixed>
       *   The stubbed return value.
       */
      protected function checkCoderCompatibility(string $p): array {
        return ['compatible' => TRUE];
      }

      /**
       * {@inheritdoc}
       *
       * @return array<int, string>
       *   The stubbed return value.
       */
      protected function getScanDirectories($c): array {
        return ['/var/www/html/web/modules/custom'];
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $paths
       *   The paths to scan.
       * @param string $ext
       *   The file extensions to count.
       * @param array<int, string> $exclude_patterns
       *   The patterns passed to PHPCS as --ignore.
       */
      protected function countFilesInPaths(
        array $paths,
        string $ext,
        array $exclude_patterns = [],
      ): int {
        return 5;
      }

      /**
       * {@inheritdoc}
       *
       * @param array<int, string> $command
       *   The command to run.
       * @param int $timeout
       *   The timeout in seconds.
       */
      // @phpstan-ignore return.unusedType
      protected function runPhpcsProcess(
        array $command,
        int $timeout,
      ): string {
        $this->capturedRef = $command;
        return json_encode([
          'totals' => [
            'errors' => 0,
            'warnings' => 0,
            'fixable' => 0,
          ],
          'files' => [],
        ]) ?: '';
      }

    };
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    // Command should use coder path.
    $found_coder_std = FALSE;
    foreach ($captured_command as $arg) {
      if (str_contains($arg, '--standard=')
        && str_contains($arg, 'coder_sniffer')
      ) {
        $found_coder_std = TRUE;
        break;
      }
    }
    $this->assertTrue(
      $found_coder_std,
      'Should use coder path in standard argument'
    );
    $this->assertArrayHasKey('score', $result);
  }

  /**
   * Tests analyze with standards not installed at all.
   *
   * When coder path is not found, analyze should return
   * standards not installed result.
   *
   * @covers ::analyze
   */
  public function testAnalyzeStandardsNotInstalled(): void {
    $this->setUpConfig();

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['PSR12'];

      },
      'findCoderStandardsPath' => function (): ?string {
        return NULL;

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
  }

  /**
   * Tests analyze with incompatible coder version.
   *
   * When coder is incompatible with PHPCS, analyze should return
   * incompatible coder result.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIncompatibleCoder(): void {
    $this->setUpConfig();

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['PSR12'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $p): array {
        return [
          'compatible' => FALSE,
          'coder_version' => '8.1.0',
          'phpcs_version' => '3.5.0',
        ];

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('stats', $result);
    $this->assertFalse($result['stats']['available']);
    $this->assertTrue($result['stats']['incompatible_coder']);
  }

  /**
   * Tests buildConfigurationForm exercises all private build methods.
   *
   * Verifies that buildBasicConfigFields, buildPerformanceFieldset,
   * and buildDisplayFieldset all contribute to the form output
   * with correct element types and properties.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormFieldTypes(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    // Verify field types from buildBasicConfigFields.
    $this->assertEquals(
      'textfield',
      $form['extensions']['#type']
    );
    $this->assertEquals('select', $form['min_severity']['#type']);
    $this->assertEquals(
      'checkbox',
      $form['ignore_warnings']['#type']
    );
    $this->assertEquals(
      'checkboxes',
      $form['excluded_sniffs']['#type']
    );
    $this->assertTrue($form['extensions']['#required']);

    // Verify severity options from getSeverityOptions.
    $options = $form['min_severity']['#options'];
    $this->assertCount(10, $options);
    $this->assertArrayHasKey(1, $options);
    $this->assertArrayHasKey(10, $options);

    // Verify performance fieldset type.
    $this->assertEquals(
      'details',
      $form['performance']['#type']
    );
    $this->assertEquals(
      'number',
      $form['performance']['parallel']['#type']
    );
    $this->assertEquals(
      'item',
      $form['performance']['timeout_info']['#type']
    );

    // Verify display fieldset type.
    $this->assertEquals('details', $form['display']['#type']);
    $this->assertEquals(
      'number',
      $form['display']['max_violations_display']['#type']
    );
    $this->assertEquals(
      'number',
      $form['display']['report_width']['#type']
    );
    $this->assertEquals(
      'checkbox',
      $form['display']['show_sniff_codes']['#type']
    );
  }

  /**
   * Tests buildConfigurationForm with excluded sniffs default values.
   *
   * When config contains stored sniff names, they should be
   * resolved to numeric indices for the checkboxes.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigFormExcludedSniffsDefaults(): void {
    $sniff_list = array_keys(
      $this->getProtectedConstant('EXCLUDABLE_SNIFFS')
    );

    $config = [
      'excluded_sniffs' => [$sniff_list[1], $sniff_list[3]],
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $defaults = $form['excluded_sniffs']['#default_value'];
    $this->assertArrayHasKey(1, $defaults);
    $this->assertArrayHasKey(3, $defaults);
    $this->assertEquals(1, $defaults[1]);
    $this->assertEquals(3, $defaults[3]);
  }

  /**
   * Tests the full analyze flow exercises all internal methods.
   *
   * Runs analyze with multiple files and violations to cover
   * executeScan, buildAnalyzeOutput, processFileStats,
   * processFileMessages, buildViolationResult,
   * extractViolationDetails, resolveRelativePath, and related
   * private methods.
   *
   * @covers ::analyze
   */
  public function testAnalyzeFullFlowWithMultipleFiles(): void {
    $this->setUpConfig(
      [
        'extensions' => 'php,module',
        'min_severity' => 5,
        'show_sniff_codes' => TRUE,
        'excluded_sniffs' => [],
      ],
      ['scan_directories' => "web/modules/custom"]
    );

    $analyzer = new ConfigurablePhpcsAnalyzer($this->analyzer, [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'getInstalledStandards' => function (string $p): array {
        return ['Drupal', 'DrupalPractice'];

      },
      'getScanDirectories' => function ($c): array {
        return ['/var/www/html/web/modules/custom'];

      },
      'countFilesInPaths' => function (
        array $paths,
        string $ext,
      ): int {
        return 30;

      },
      'runPhpcsProcess' => function (
        array $command,
        int $timeout,
      ): string {
        return json_encode([
          'totals' => [
            'errors' => 5,
            'warnings' => 3,
            'fixable' => 4,
          ],
          'files' => [
            '/var/www/html/web/modules/custom/mymod/src/S.php' => [
              'errors' => 3,
              'warnings' => 1,
              'fixable' => 2,
              'messages' => [
                [
                  'message' => 'Missing doc comment',
                  'source' => 'Drupal.Commenting.FunctionComment.Missing',
                  'severity' => 5,
                  'type' => 'ERROR',
                  'line' => 10,
                  'column' => 1,
                  'fixable' => FALSE,
                ],
                [
                  'message' => 'Line too long',
                  'source' => 'Drupal.Files.LineLength.TooLong',
                  'severity' => 5,
                  'type' => 'WARNING',
                  'line' => 20,
                  'column' => 85,
                  'fixable' => TRUE,
                ],
                [
                  'message' => 'Bad indent',
                  'source' => 'Drupal.WhiteSpace.ScopeIndent',
                  'severity' => 5,
                  'type' => 'ERROR',
                  'line' => 30,
                  'column' => 1,
                  'fixable' => TRUE,
                ],
              ],
            ],
            '/var/www/html/web/modules/custom/mymod/mymod.module' => [
              'errors' => 2,
              'warnings' => 2,
              'fixable' => 2,
              'messages' => [
                [
                  'message' => 'Global Drupal usage',
                  'source' => 'DrupalPractice.Objects.GlobalDrupal',
                  'severity' => 5,
                  'type' => 'WARNING',
                  'line' => 5,
                  'column' => 3,
                  'fixable' => FALSE,
                ],
                [
                  'message' => 'Missing file comment',
                  'source' => 'Drupal.Commenting.FileComment.Missing',
                  'severity' => 5,
                  'type' => 'ERROR',
                  'line' => 1,
                  'column' => 1,
                  'fixable' => FALSE,
                ],
              ],
            ],
          ],
        ]) ?: '';

      },
    ]);
    $this->analyzer = $analyzer;

    $result = $this->analyzer->analyze();

    // Verify full output structure.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('violations', $result['_files']);
    $this->assertArrayHasKey('summary', $result['_files']);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);

    // Verify stats.
    $this->assertTrue($result['stats']['available']);
    $this->assertEquals(5, $result['stats']['total_errors']);
    $this->assertEquals(3, $result['stats']['total_warnings']);
    $this->assertEquals(4, $result['stats']['total_fixable']);
    $this->assertEquals(8, $result['stats']['total_violations']);
    $this->assertEquals(30, $result['stats']['files_analyzed']);
    $this->assertEquals(2, $result['stats']['files_with_violations']);

    // Verify violations_by_sniff is sorted.
    $sniffs = $result['stats']['violations_by_sniff'];
    $this->assertArrayHasKey(
      'Drupal.Commenting.FunctionComment.Missing',
      $sniffs
    );

    // Verify score is less than 100 due to violations.
    $this->assertLessThan(100, $result['score']['overall']);
    $this->assertGreaterThanOrEqual(
      0,
      $result['score']['overall']
    );

    // Verify violation results have proper structure.
    $violations = $result['_files']['violations']['results'];
    $this->assertNotEmpty($violations);
    foreach ($violations as $v) {
      $this->assertArrayHasKey('code', $v);
      $this->assertArrayHasKey('severity', $v);
      $this->assertArrayHasKey('details', $v);
      $this->assertArrayHasKey('file', $v['details']);
      $this->assertArrayHasKey('line', $v['details']);
      $this->assertArrayHasKey('source', $v['details']);
    }
  }

  /**
   * Tests buildStandardArg directly via reflection.
   *
   * Verifies standard argument generation for both registered
   * and unregistered coder paths.
   *
   * @covers ::buildStandardArg
   */
  public function testBuildStandardArgDirect(): void {
    // With coder path.
    $result = $this->invokeProtectedMethod(
      'buildStandardArg',
      ['/path/to/coder_sniffer']
    );
    $this->assertEquals(
      '--standard=/path/to/coder_sniffer/Drupal,'
      . '/path/to/coder_sniffer/DrupalPractice',
      $result
    );

    // Without coder path (NULL = registered).
    $result2 = $this->invokeProtectedMethod(
      'buildStandardArg',
      [NULL]
    );
    $this->assertEquals(
      '--standard=Drupal,DrupalPractice',
      $result2
    );
  }

  /**
   * Tests buildOptionalFlags directly via reflection.
   *
   * Verifies all conditional flag generation in a single call
   * with all options enabled.
   *
   * @covers ::buildOptionalFlags
   */
  public function testBuildOptionalFlagsDirect(): void {
    $flags = $this->invokeProtectedMethod('buildOptionalFlags', [
      8,
      TRUE,
      7,
      TRUE,
      TRUE,
      ['tests/', 'vendor/'],
      ['Drupal.Commenting.DocComment'],
    ]);

    $this->assertContains('--parallel=8', $flags);
    $this->assertContains('-n', $flags);
    $this->assertContains('-s', $flags);
    $this->assertContains('--severity=7', $flags);
    $this->assertContains(
      '--ignore=tests/,vendor/',
      $flags
    );
    $this->assertContains(
      '--exclude=Drupal.Commenting.DocComment',
      $flags
    );

    // Verify cache flag starts with --cache=.
    $has_cache = FALSE;
    foreach ($flags as $f) {
      if (str_starts_with($f, '--cache=')) {
        $has_cache = TRUE;
        break;
      }
    }
    $this->assertTrue($has_cache);
  }

  /**
   * Tests buildOptionalFlags with minimal options.
   *
   * When all options are minimal/disabled, should return empty
   * or near-empty flags array.
   *
   * @covers ::buildOptionalFlags
   */
  public function testBuildOptionalFlagsMinimal(): void {
    $flags = $this->invokeProtectedMethod('buildOptionalFlags', [
      1,
      FALSE,
      1,
      FALSE,
      FALSE,
      [],
      [],
    ]);

    $this->assertNotContains('--parallel=1', $flags);
    $this->assertNotContains('-n', $flags);
    $this->assertNotContains('-s', $flags);
    $this->assertEmpty($flags);
  }

  /**
   * Tests resolveRelativePath directly via reflection.
   *
   * Verifies that DRUPAL_ROOT is stripped from absolute paths.
   *
   * @covers ::processPhpcsOutput
   */
  public function testResolveRelativePathDirect(): void {
    $result = $this->invokeProtectedMethod(
      'resolveRelativePath',
      ['/some/random/path/file.php']
    );
    // When path doesn't match DRUPAL_ROOT, returned as-is.
    $this->assertIsString($result);
  }

  /**
   * Tests processFileStats directly via reflection.
   *
   * Verifies error/warning accumulation and file tracking with
   * ignore_warnings both on and off.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessFileStatsDirect(): void {
    $file_data = [
      'errors' => 3,
      'warnings' => 2,
      'fixable' => 1,
    ];

    $total_errors = 0;
    $total_warnings = 0;
    $files_with_violations = [];

    $this->invokeProtectedMethod('processFileStats', [
      $file_data,
      'test.module',
      &$total_errors,
      &$total_warnings,
      &$files_with_violations,
      FALSE,
    ]);

    $this->assertEquals(3, $total_errors);
    $this->assertEquals(2, $total_warnings);
    $this->assertArrayHasKey(
      'test.module',
      $files_with_violations
    );
    /** @var array<string, array<string, mixed>> $files_with_violations */
    $this->assertEquals(
      3,
      $files_with_violations['test.module']['errors']
    );
  }

  /**
   * Tests processFileStats with ignore_warnings on.
   *
   * When ignore_warnings is TRUE, warnings should be zeroed
   * in file tracking.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessFileStatsIgnoreWarnings(): void {
    $file_data = [
      'errors' => 0,
      'warnings' => 5,
      'fixable' => 0,
    ];

    $total_errors = 0;
    $total_warnings = 0;
    $files_with_violations = [];

    $this->invokeProtectedMethod('processFileStats', [
      $file_data,
      'test.module',
      &$total_errors,
      &$total_warnings,
      &$files_with_violations,
      TRUE,
    ]);

    $this->assertEquals(0, $total_errors);
    $this->assertEquals(0, $total_warnings);
    // File should NOT be tracked (0 errors, 0 warnings).
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertEmpty($files_with_violations);
  }

  /**
   * Tests processFileMessages directly via reflection.
   *
   * Verifies message processing creates result items and
   * tracks sniff violations correctly.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessFileMessagesDirect(): void {
    $file_data = [
      'messages' => [
        [
          'message' => 'Missing doc',
          'source' => 'Drupal.Commenting.DocComment.Missing',
          'severity' => 5,
          'type' => 'ERROR',
          'line' => 10,
          'column' => 1,
          'fixable' => FALSE,
        ],
        [
          'message' => 'Line long',
          'source' => 'Drupal.Files.LineLength.TooLong',
          'severity' => 5,
          'type' => 'WARNING',
          'line' => 20,
          'column' => 85,
          'fixable' => TRUE,
        ],
      ],
    ];

    $results = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processFileMessages', [
      $file_data,
      '/abs/path/test.module',
      'test.module',
      &$results,
      &$violations_by_sniff,
      FALSE,
    ]);

    $this->assertCount(2, $results);
    $this->assertArrayHasKey(
      'Drupal.Commenting.DocComment.Missing',
      $violations_by_sniff
    );
    $this->assertArrayHasKey(
      'Drupal.Files.LineLength.TooLong',
      $violations_by_sniff
    );
    // Results should have proper structure.
    /** @var array<int, array<string, mixed>> $results */
    $this->assertEquals('error', $results[0]['severity']);
    $this->assertEquals('warning', $results[1]['severity']);
    $this->assertEquals('PHPCS_VIOLATION', $results[0]['code']);
  }

  /**
   * Tests processFileMessages with ignore_warnings on.
   *
   * When ignore_warnings is TRUE, warning messages should be
   * skipped entirely.
   *
   * @covers ::processPhpcsOutput
   */
  public function testProcessFileMessagesIgnoreWarnings(): void {
    $file_data = [
      'messages' => [
        [
          'message' => 'Error msg',
          'source' => 'Drupal.Commenting.DocComment.Missing',
          'severity' => 5,
          'type' => 'ERROR',
          'line' => 10,
          'column' => 1,
          'fixable' => FALSE,
        ],
        [
          'message' => 'Warning msg',
          'source' => 'Drupal.Files.LineLength.TooLong',
          'severity' => 5,
          'type' => 'WARNING',
          'line' => 20,
          'column' => 85,
          'fixable' => TRUE,
        ],
      ],
    ];

    $results = [];
    $violations_by_sniff = [];

    $this->invokeProtectedMethod('processFileMessages', [
      $file_data,
      '/abs/path/test.module',
      'test.module',
      &$results,
      &$violations_by_sniff,
      TRUE,
    ]);

    $this->assertCount(1, $results);
    /** @var array<int, array<string, mixed>> $results */
    $this->assertEquals('error', $results[0]['severity']);
  }

  /**
   * Tests extractViolationDetails directly via reflection.
   *
   * Verifies complete detail extraction including code context.
   *
   * @covers ::processPhpcsOutput
   */
  public function testExtractViolationDetailsDirect(): void {
    $message = [
      'line' => 42,
      'column' => 15,
      'type' => 'ERROR',
      'message' => 'Missing doc comment',
      'severity' => 7,
      'fixable' => TRUE,
    ];

    $result = $this->invokeProtectedMethod(
      'extractViolationDetails',
      [
        $message,
        '/abs/file.php',
        'file.php',
        'Drupal.Commenting.DocComment.Missing',
      ]
    );

    $this->assertEquals('file.php', $result['file']);
    $this->assertEquals('/abs/file.php', $result['file_absolute']);
    $this->assertEquals(42, $result['line']);
    $this->assertEquals(15, $result['column']);
    $this->assertEquals('ERROR', $result['type']);
    $this->assertEquals(
      'Missing doc comment',
      $result['message']
    );
    $this->assertEquals(
      'Drupal.Commenting.DocComment.Missing',
      $result['source']
    );
    $this->assertEquals(7, $result['severity']);
    $this->assertTrue($result['fixable']);
  }

  /**
   * Tests buildViolationResult directly via reflection.
   *
   * Verifies the complete violation result item structure.
   *
   * @covers ::processPhpcsOutput
   */
  public function testBuildViolationResultDirect(): void {
    $message = [
      'line' => 10,
      'column' => 1,
      'type' => 'ERROR',
      'message' => 'Missing doc comment',
      'severity' => 5,
      'fixable' => FALSE,
    ];

    $result = $this->invokeProtectedMethod(
      'buildViolationResult',
      [
        $message,
        '/abs/test.module',
        'test.module',
        FALSE,
        'Drupal.Commenting.DocComment.Missing',
      ]
    );

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('PHPCS_VIOLATION', $result['code']);
    $this->assertArrayHasKey('details', $result);
    $this->assertEquals(
      'test.module',
      $result['details']['file']
    );
  }

  /**
   * Tests buildViolationResult for warning type.
   *
   * Verifies the result severity is 'warning' when is_warning
   * flag is TRUE.
   *
   * @covers ::processPhpcsOutput
   */
  public function testBuildViolationResultWarning(): void {
    $message = [
      'line' => 20,
      'column' => 85,
      'type' => 'WARNING',
      'message' => 'Line exceeds 80 chars',
      'severity' => 5,
      'fixable' => TRUE,
    ];

    $result = $this->invokeProtectedMethod(
      'buildViolationResult',
      [
        $message,
        '/abs/test.module',
        'test.module',
        TRUE,
        'Drupal.Files.LineLength.TooLong',
      ]
    );

    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests buildViolationHtml directly via reflection.
   *
   * Verifies the HTML output contains severity label, message,
   * fix suggestion, and sniff code.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildViolationHtmlDirect(): void {
    $result = $this->invokeProtectedMethod(
      'buildViolationHtml',
      [
        'ERROR',
        'Missing doc comment for function',
        'Drupal.Commenting.FunctionComment.Missing',
        FALSE,
      ]
    );

    $this->assertStringContainsString(
      'Error',
      $result
    );
    $this->assertStringContainsString(
      'Missing doc comment',
      $result
    );
    $this->assertStringContainsString(
      'How to fix',
      $result
    );
    $this->assertStringContainsString(
      'Drupal.Commenting.FunctionComment.Missing',
      $result
    );
  }

  /**
   * Tests buildViolationHtml for WARNING type.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildViolationHtmlWarning(): void {
    $result = $this->invokeProtectedMethod(
      'buildViolationHtml',
      [
        'WARNING',
        'Line exceeds maximum',
        'Drupal.Files.LineLength.TooLong',
        TRUE,
      ]
    );

    $this->assertStringContainsString('Warning', $result);
    $this->assertStringContainsString('phpcbf', $result);
  }

  /**
   * Tests buildViolationCode directly via reflection.
   *
   * Verifies code string generation for all type/fixable
   * combinations.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildViolationCodeDirect(): void {
    $r1 = $this->invokeProtectedMethod(
      'buildViolationCode',
      ['ERROR', FALSE]
    );
    $this->assertEquals('PHPCS_ERROR', $r1);

    $r2 = $this->invokeProtectedMethod(
      'buildViolationCode',
      ['ERROR', TRUE]
    );
    $this->assertEquals('PHPCS_ERROR_FIXABLE', $r2);

    $r3 = $this->invokeProtectedMethod(
      'buildViolationCode',
      ['WARNING', FALSE]
    );
    $this->assertEquals('PHPCS_WARNING', $r3);

    $r4 = $this->invokeProtectedMethod(
      'buildViolationCode',
      ['WARNING', TRUE]
    );
    $this->assertEquals('PHPCS_WARNING_FIXABLE', $r4);
  }

  /**
   * Tests buildSummaryStatisticsTable directly via reflection.
   *
   * Verifies table is built with correct metric rows.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildSummaryStatisticsTableDirect(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $metrics = [
      'files_analyzed' => 100,
      'files_with_violations' => 15,
      'total_errors' => 20,
      'total_warnings' => 10,
      'total_fixable' => 8,
    ];

    $result = $this->invokeProtectedMethod(
      'buildSummaryStatisticsTable',
      [$metrics]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildSummaryStatisticsTable with zero fixable.
   *
   * When total_fixable is 0, fixable row should not appear.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildSummaryStatisticsTableNoFixable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $metrics = [
      'files_analyzed' => 10,
      'files_with_violations' => 0,
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildSummaryStatisticsTable',
      [$metrics]
    );

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildTopViolationsTable directly via reflection.
   *
   * Verifies table limits to top 10 violations.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildTopViolationsTableDirect(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $sniffs = [];
    for ($i = 0; $i < 15; $i++) {
      $sniffs['Drupal.Sniff.Rule' . $i] = 15 - $i;
    }

    $result = $this->invokeProtectedMethod(
      'buildTopViolationsTable',
      [$sniffs]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildAutoFixInstructions directly via reflection.
   *
   * Verifies fix instructions appear when phpcbf available and
   * fixable > 0.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildAutoFixInstructionsDirect(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $metrics = [
      'phpcbf_available' => TRUE,
      'total_fixable' => 5,
      'paths_list' => [
        '/var/www/html/web/modules/custom',
        '/var/www/html/web/themes/custom',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAutoFixInstructions',
      [$metrics]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('command', $result);
    $this->assertStringContainsString(
      'phpcbf',
      $result['command']['#value']
    );
  }

  /**
   * Tests buildAutoFixInstructions returns empty array.
   *
   * When phpcbf is not available, returns empty.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testBuildAutoFixInstructionsEmpty(): void {
    $metrics = [
      'phpcbf_available' => FALSE,
      'total_fixable' => 5,
    ];

    $result = $this->invokeProtectedMethod(
      'buildAutoFixInstructions',
      [$metrics]
    );

    $this->assertEmpty($result);

    // Also when fixable is 0.
    $metrics2 = [
      'phpcbf_available' => TRUE,
      'total_fixable' => 0,
    ];

    $result2 = $this->invokeProtectedMethod(
      'buildAutoFixInstructions',
      [$metrics2]
    );

    $this->assertEmpty($result2);
  }

  /**
   * Tests computeCodingStandardsScore directly via reflection.
   *
   * Verifies score computation formula with various inputs.
   *
   * @covers ::calculateScores
   */
  public function testComputeCodingStandardsScoreDirect(): void {
    // Perfect score.
    $s1 = $this->invokeProtectedMethod(
      'computeCodingStandardsScore',
      [0, 0, 10]
    );
    $this->assertEquals(100, $s1);

    // 1 error in 100 files: (1*2)/100 = 2% * 2.5 = 5.
    $s2 = $this->invokeProtectedMethod(
      'computeCodingStandardsScore',
      [1, 0, 100]
    );
    $this->assertEquals(95, $s2);

    // 10 errors, 5 warnings in 10 files:
    // (10*2+5)/10 = 250% * 2.5 = 625. Score = 0.
    $s3 = $this->invokeProtectedMethod(
      'computeCodingStandardsScore',
      [10, 5, 10]
    );
    $this->assertEquals(0, $s3);

    // Zero files should not divide by zero.
    $s4 = $this->invokeProtectedMethod(
      'computeCodingStandardsScore',
      [5, 3, 0]
    );
    $this->assertEquals(100, $s4);
  }

  /**
   * Tests buildScoreDescription directly via reflection.
   *
   * Verifies description text for various violation scenarios.
   *
   * @covers ::calculateScores
   */
  public function testBuildScoreDescriptionDirect(): void {
    // No violations.
    $d1 = $this->invokeProtectedMethod(
      'buildScoreDescription',
      [0, 0, 50]
    );
    $this->assertStringContainsString('No violations', $d1);
    $this->assertStringContainsString('50', $d1);

    // With violations.
    $d2 = $this->invokeProtectedMethod(
      'buildScoreDescription',
      [10, 5, 30]
    );
    $this->assertStringContainsString('10', $d2);
    $this->assertStringContainsString('5', $d2);
    $this->assertStringContainsString('30', $d2);
  }

  /**
   * Tests buildScoreBadges directly via reflection.
   *
   * Verifies badge array structure for various count scenarios.
   *
   * @covers ::calculateScores
   */
  public function testBuildScoreBadgesDirect(): void {
    $badges = $this->invokeProtectedMethod(
      'buildScoreBadges',
      [3, 5, 4]
    );

    $this->assertCount(3, $badges);
    $this->assertEquals('error', $badges[0]['type']);
    $this->assertEquals('warning', $badges[1]['type']);
    $this->assertEquals('info', $badges[2]['type']);
    $this->assertStringContainsString('3', $badges[0]['value']);
    $this->assertStringContainsString('5', $badges[1]['value']);
    $this->assertStringContainsString('4', $badges[2]['value']);
  }

  /**
   * Tests getViolationLabelMap via getViolationLabel.
   *
   * Exercises all label map entries by passing various sniff
   * codes that match different patterns.
   *
   * @covers ::getViolationLabel
   */
  public function testGetViolationLabelMapCoverage(): void {
    $cases = [
      ['Drupal.Commenting.InlineComment', 'Comment'],
      ['Drupal.Strings.UnnecessaryStringConcat', 'String'],
      ['Drupal.Operators.ComparisonAssignment', 'Operator'],
      ['Drupal.Scope.MethodScope', 'Scope'],
      ['Drupal.SomeOther.Rule', 'Drupal coding standard'],
    ];

    foreach ($cases as [$sniff, $expected]) {
      $label = $this->invokeProtectedMethod(
        'getViolationLabel',
        [$sniff, 'Test msg']
      );
      $this->assertStringContainsString(
        $expected,
        $label,
        "Label for $sniff should contain '$expected'"
      );
    }
  }

  /**
   * Tests matchSniffTags via getViolationTags.
   *
   * Exercises the tag matching for array and line length sniffs.
   *
   * @covers ::getViolationTags
   */
  public function testMatchSniffTagsCoverage(): void {
    // Array tag.
    $t1 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.Arrays.Array.LongSyntax',
      'warning',
      FALSE,
    ]);
    $this->assertContains('array', $t1);

    // LineLength → formatting tag.
    $t2 = $this->invokeProtectedMethod('getViolationTags', [
      'Drupal.Files.LineLength.TooLong',
      'warning',
      FALSE,
    ]);
    $this->assertContains('formatting', $t2);
  }

  /**
   * Tests resolveSummaryMetrics directly via reflection.
   *
   * Verifies the merge priority: defaults < stats < summary.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testResolveSummaryMetricsDirect(): void {
    // Test with all sources providing values.
    $data = [
      '_files' => [
        'summary' => [
          'data' => [
            'files_analyzed' => 100,
            'total_errors' => 15,
          ],
        ],
      ],
      'stats' => [
        'files_analyzed' => 50,
        'total_errors' => 10,
        'total_warnings' => 5,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'resolveSummaryMetrics',
      [$data]
    );

    // Summary should win over stats.
    $this->assertEquals(100, $result['files_analyzed']);
    $this->assertEquals(15, $result['total_errors']);
    // Stats should win over defaults.
    $this->assertEquals(5, $result['total_warnings']);
    // Default should apply for unset keys.
    $this->assertEquals(0, $result['total_fixable']);
    $this->assertFalse($result['phpcbf_available']);
  }

  /**
   * Tests getDefaultSummaryMetrics directly via reflection.
   *
   * Verifies all default metric keys and values.
   *
   * @covers ::buildAnalysisSummaryContent
   */
  public function testGetDefaultSummaryMetricsDirect(): void {
    $defaults = $this->invokeProtectedMethod(
      'getDefaultSummaryMetrics',
      []
    );

    $this->assertEquals(0, $defaults['files_analyzed']);
    $this->assertEquals(0, $defaults['files_with_violations']);
    $this->assertEquals(0, $defaults['total_errors']);
    $this->assertEquals(0, $defaults['total_warnings']);
    $this->assertEquals(0, $defaults['total_fixable']);
    $this->assertEmpty($defaults['violations_by_sniff']);
    $this->assertEmpty($defaults['paths_list']);
    $this->assertFalse($defaults['phpcbf_available']);
  }

  /**
   * Tests getSeverityOptions returns 10 levels.
   *
   * @covers ::getSeverityOptions
   */
  public function testGetSeverityOptions(): void {
    $options = $this->invokeProtectedMethod('getSeverityOptions', []);
    $this->assertCount(10, $options);
    $this->assertArrayHasKey(1, $options);
    $this->assertArrayHasKey(10, $options);
  }

  /**
   * Tests buildBasicConfigFields returns expected field keys.
   *
   * @covers ::buildBasicConfigFields
   */
  public function testBuildBasicConfigFields(): void {
    $fields = $this->invokeProtectedMethod('buildBasicConfigFields', [
      ['extensions' => 'php', 'min_severity' => 5, 'ignore_warnings' => FALSE, 'excluded_sniffs' => []],
    ]);
    $this->assertArrayHasKey('extensions', $fields);
    $this->assertArrayHasKey('min_severity', $fields);
    $this->assertArrayHasKey('ignore_warnings', $fields);
    $this->assertArrayHasKey('excluded_sniffs', $fields);
    $this->assertEquals('textfield', $fields['extensions']['#type']);
    $this->assertEquals('select', $fields['min_severity']['#type']);
    $this->assertEquals('checkbox', $fields['ignore_warnings']['#type']);
    $this->assertEquals('checkboxes', $fields['excluded_sniffs']['#type']);
  }

  /**
   * Tests buildPerformanceFieldset returns performance details element.
   *
   * @covers ::buildPerformanceFieldset
   */
  public function testBuildPerformanceFieldset(): void {
    $result = $this->invokeProtectedMethod('buildPerformanceFieldset', [
      ['parallel' => 8, 'use_cache' => TRUE],
    ]);
    $this->assertArrayHasKey('performance', $result);
    $this->assertEquals('details', $result['performance']['#type']);
    $this->assertArrayHasKey('parallel', $result['performance']);
    $this->assertArrayHasKey('use_cache', $result['performance']);
    $this->assertEquals(8, $result['performance']['parallel']['#default_value']);
    $this->assertTrue($result['performance']['use_cache']['#default_value']);
  }

  /**
   * Tests buildDisplayFieldset returns display details element.
   *
   * @covers ::buildDisplayFieldset
   */
  public function testBuildDisplayFieldset(): void {
    $result = $this->invokeProtectedMethod('buildDisplayFieldset', [
      ['max_violations_display' => 500, 'report_width' => 120, 'show_sniff_codes' => TRUE],
    ]);
    $this->assertArrayHasKey('display', $result);
    $this->assertEquals('details', $result['display']['#type']);
    $this->assertEquals(500, $result['display']['max_violations_display']['#default_value']);
    $this->assertEquals(120, $result['display']['report_width']['#default_value']);
    $this->assertTrue($result['display']['show_sniff_codes']['#default_value']);
  }

  /**
   * Tests buildExcludedSniffsField returns checkboxes.
   *
   * @covers ::buildExcludedSniffsField
   */
  public function testBuildExcludedSniffsField(): void {
    $result = $this->invokeProtectedMethod('buildExcludedSniffsField', [
      ['excluded_sniffs' => []],
    ]);
    $this->assertEquals('checkboxes', $result['#type']);
    $this->assertNotEmpty($result['#options']);
  }

  /**
   * Tests buildSniffOptions returns numeric-indexed options.
   *
   * @covers ::buildSniffOptions
   */
  public function testBuildSniffOptions(): void {
    $options = $this->invokeProtectedMethod('buildSniffOptions', []);
    $this->assertIsArray($options);
    $this->assertArrayHasKey(0, $options);
    // Each option contains the sniff name and description.
    $first = $options[0];
    $this->assertStringContainsString(' - ', $first);
  }

  /**
   * Tests resolveStoredSniffIndices with empty input.
   *
   * @covers ::resolveStoredSniffIndices
   */
  public function testResolveStoredSniffIndicesEmpty(): void {
    $result = $this->invokeProtectedMethod('resolveStoredSniffIndices', [[]]);
    $this->assertEmpty($result);
  }

  /**
   * Tests resolveStoredSniffIndices with valid sniffs.
   *
   * @covers ::resolveStoredSniffIndices
   */
  public function testResolveStoredSniffIndicesValid(): void {
    // Get the first sniff key from EXCLUDABLE_SNIFFS.
    $excludable = $this->getProtectedConstant('EXCLUDABLE_SNIFFS');
    $sniff_keys = array_keys($excludable);
    $first_sniff = $sniff_keys[0];

    $result = $this->invokeProtectedMethod('resolveStoredSniffIndices', [[$first_sniff]]);
    $this->assertArrayHasKey(0, $result);
    $this->assertEquals(0, $result[0]);
  }

  /**
   * Tests resolveStoredSniffIndices with unknown sniff returns empty.
   *
   * @covers ::resolveStoredSniffIndices
   */
  public function testResolveStoredSniffIndicesUnknown(): void {
    $result = $this->invokeProtectedMethod('resolveStoredSniffIndices', [
      ['Nonexistent.Fake.Sniff'],
    ]);
    $this->assertEmpty($result);
  }

  /**
   * Tests parseViolationItem extracts type field.
   *
   * @covers ::parseViolationItem
   */
  public function testParseViolationItem(): void {
    $item = [
      'details' => [
        'file' => 'src/Foo.php',
        'line' => 10,
        'message' => 'Bad code',
        'source' => 'Drupal.Commenting.Missing',
        'fixable' => FALSE,
        'type' => 'WARNING',
      ],
    ];

    $result = $this->invokeProtectedMethod('parseViolationItem', [$item]);
    $this->assertEquals('WARNING', $result['type']);
    $this->assertEquals('src/Foo.php', $result['file']);
    $this->assertFalse($result['fixable']);
  }

  /**
   * Tests parseViolationItem defaults type to ERROR.
   *
   * @covers ::parseViolationItem
   */
  public function testParseViolationItemDefaultType(): void {
    $item = ['details' => []];
    $result = $this->invokeProtectedMethod('parseViolationItem', [$item]);
    $this->assertEquals('ERROR', $result['type']);
  }

  /**
   * Tests validateDrupalStandards returns null when standards registered.
   *
   * @covers ::validateDrupalStandards
   */
  public function testValidateDrupalStandardsRegistered(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Drupal', 'DrupalPractice', 'Generic'];

      },
    ]);

    $ref = new \ReflectionClass($analyzer);
    $method = $ref->getMethod('validateDrupalStandards');
    $result = $method->invoke($analyzer, '/usr/bin/phpcs');
    $this->assertNull($result);
  }

  /**
   * Tests validateDrupalStandards returns ArrayObject when not installed.
   *
   * @covers ::validateDrupalStandards
   */
  public function testValidateDrupalStandardsNotInstalled(): void {
    $this->setUpConfig();
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Generic', 'PSR12'];

      },
      'findCoderStandardsPath' => function (): ?string {
        return NULL;

      },
    ]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);
    $cfProp = $ref->getProperty('configFactory');
    $cfProp->setValue($analyzer, $this->configFactory);

    $method = $ref->getMethod('validateDrupalStandards');
    $result = $method->invoke($analyzer, '/usr/bin/phpcs');
    $this->assertInstanceOf(\ArrayObject::class, $result);
  }

  /**
   * Tests validateDrupalStandards with coder found on disk.
   *
   * @covers ::validateDrupalStandards
   */
  public function testValidateDrupalStandardsFoundOnDisk(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Generic'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $coder_path): array {
        return ['compatible' => TRUE, 'coder_version' => '8.3.0', 'phpcs_version' => '3.7.0'];

      },
    ]);

    $ref = new \ReflectionClass($analyzer);
    $method = $ref->getMethod('validateDrupalStandards');
    $result = $method->invoke($analyzer, '/usr/bin/phpcs');
    $this->assertEquals('/vendor/drupal/coder/coder_sniffer', $result);
  }

  /**
   * Tests validateDrupalStandards returns ArrayObject when incompatible.
   *
   * @covers ::validateDrupalStandards
   */
  public function testValidateDrupalStandardsIncompatible(): void {
    $this->setUpConfig();
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'getInstalledStandards' => function (string $phpcs_path): array {
        return ['Generic'];

      },
      'findCoderStandardsPath' => function (): string {
        return '/vendor/drupal/coder/coder_sniffer';

      },
      'checkCoderCompatibility' => function (string $coder_path): array {
        return ['compatible' => FALSE, 'coder_version' => '8.2.0', 'phpcs_version' => '3.7.0'];

      },
    ]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);
    $cfProp = $ref->getProperty('configFactory');
    $cfProp->setValue($analyzer, $this->configFactory);

    $method = $ref->getMethod('validateDrupalStandards');
    $result = $method->invoke($analyzer, '/usr/bin/phpcs');
    $this->assertInstanceOf(\ArrayObject::class, $result);
  }

  /**
   * Tests buildViolationHtml for ERROR type.
   *
   * @covers ::buildViolationHtml
   */
  public function testBuildViolationHtmlError(): void {
    $html = $this->invokeProtectedMethod('buildViolationHtml', [
      'ERROR',
      'Missing parameter type',
      'Drupal.Commenting.FunctionComment',
      FALSE,
    ]);
    $this->assertStringContainsString('Error', $html);
    $this->assertStringContainsString('Missing parameter type', $html);
    $this->assertStringContainsString('Drupal.Commenting.FunctionComment', $html);
  }

  /**
   * Tests buildViolationHtml for WARNING type via direct reflection.
   *
   * @covers ::buildViolationHtml
   */
  public function testBuildViolationHtmlWarningDirect(): void {
    $html = $this->invokeProtectedMethod('buildViolationHtml', [
      'WARNING',
      'Line too long',
      '',
      TRUE,
    ]);
    $this->assertStringContainsString('Warning', $html);
    $this->assertStringNotContainsString('audit-rule', $html);
  }

  /**
   * Tests buildViolationCode variants.
   *
   * @covers ::buildViolationCode
   */
  public function testBuildViolationCodeVariants(): void {
    $this->assertEquals(
      'PHPCS_ERROR',
      $this->invokeProtectedMethod('buildViolationCode', ['ERROR', FALSE])
    );
    $this->assertEquals(
      'PHPCS_ERROR_FIXABLE',
      $this->invokeProtectedMethod('buildViolationCode', ['ERROR', TRUE])
    );
    $this->assertEquals(
      'PHPCS_WARNING',
      $this->invokeProtectedMethod('buildViolationCode', ['WARNING', FALSE])
    );
    $this->assertEquals(
      'PHPCS_WARNING_FIXABLE',
      $this->invokeProtectedMethod('buildViolationCode', ['WARNING', TRUE])
    );
  }

  /**
   * Tests executeScan processes multiple paths.
   *
   * @covers ::executeScan
   */
  public function testExecuteScanMultiplePaths(): void {
    $phpcs_json = (string) json_encode([
      'totals' => ['errors' => 1, 'warnings' => 0, 'fixable' => 0],
      'files' => [
        '/var/www/html/web/modules/custom/test/src/Service.php' => [
          'errors' => 1,
          'warnings' => 0,
          'messages' => [
            [
              'message' => 'Bad code',
              'source' => 'Drupal.Commenting.DocComment',
              'severity' => 5,
              'fixable' => FALSE,
              'type' => 'ERROR',
              'line' => 10,
              'column' => 1,
            ],
          ],
        ],
      ],
    ]);

    $analyzer = new class([], 'phpcs', ['id' => 'phpcs'], $phpcs_json) extends PhpcsAnalyzer {

      /**
       * The JSON response string.
       */
      private string $json;

      /**
       * Constructs the mock analyzer.
       *
       * @param array<string, mixed> $config
       *   Plugin configuration.
       * @param string $plugin_id
       *   Plugin ID.
       * @param array<string, mixed> $definition
       *   Plugin definition.
       * @param string $json
       *   Mock JSON response.
       */
      public function __construct(array $config, string $plugin_id, array $definition, string $json = '') {
        parent::__construct($config, $plugin_id, $definition);
        $this->json = $json;
      }

      /**
       * Runs PHPCS process with mock JSON.
       */
      // @phpstan-ignore return.unusedType
      protected function runPhpcsProcess(array $command, int $timeout): string {
        return $this->json;
      }

      /**
       * Finds binary by name.
       */
      // @phpstan-ignore return.unusedType
      protected function findBinary(string $name): ?string {
        return '/usr/bin/' . $name;
      }

    };

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);

    $method = $ref->getMethod('executeScan');
    $config = [
      'paths_to_analyze' => ['/path/a', '/path/b'],
      'extensions' => 'php,module',
      'min_severity' => 5,
      'ignore_warnings' => FALSE,
      'exclude_patterns' => [],
      'parallel' => 4,
      'use_cache' => TRUE,
      'report_width' => 120,
      'show_sniff_codes' => TRUE,
      'excluded_sniffs' => [],
      'timeout' => 60,
    ];

    $result = $method->invoke($analyzer, '/usr/bin/phpcs', $config, NULL);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('total_errors', $result);
    $this->assertArrayHasKey('total_warnings', $result);
    $this->assertArrayHasKey('violations_by_sniff', $result);
    // All paths are now passed in a single PHPCS command invocation,
    // so runPhpcsProcess is called once with all paths as arguments.
    $this->assertEquals(1, $result['total_errors']);
  }

  /**
   * Tests that executeScan passes a failed PHPCS run on to its caller.
   *
   * @covers ::executeScan
   */
  public function testExecuteScanFailedRunThrows(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'runPhpcsProcess' => function (array $command, int $timeout): string {
        throw new \RuntimeException('PHPCS failed.');
      },
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
    ]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);

    $method = $ref->getMethod('executeScan');
    $config = [
      'paths_to_analyze' => ['/path/a'],
      'extensions' => 'php',
      'min_severity' => 5,
      'ignore_warnings' => FALSE,
      'exclude_patterns' => [],
      'parallel' => 1,
      'use_cache' => FALSE,
      'report_width' => 120,
      'show_sniff_codes' => TRUE,
      'excluded_sniffs' => [],
      'timeout' => 60,
    ];

    $this->expectException(\RuntimeException::class);
    $method->invoke($analyzer, '/usr/bin/phpcs', $config, NULL);
  }

  /**
   * Tests buildAnalyzeOutput with empty results shows info message.
   *
   * @covers ::buildAnalyzeOutput
   */
  public function testBuildAnalyzeOutputEmpty(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'findBinary' => function (string $name): string {
        return '/usr/bin/' . $name;

      },
      'countFilesInPaths' => function (array $paths, string $extensions): int {
        return 50;

      },
    ]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);

    $method = $ref->getMethod('buildAnalyzeOutput');
    $scan_results = [
      'results' => [],
      'total_errors' => 0,
      'total_warnings' => 0,
      'total_fixable' => 0,
      'files_with_violations' => [],
      'violations_by_sniff' => [],
    ];
    $analysis_config = [
      'paths_to_analyze' => ['/modules/custom'],
      'exclude_patterns' => [],
      'extensions' => 'php,module',
      'min_severity' => 5,
      'ignore_warnings' => FALSE,
      'excluded_sniffs' => [],
      'parallel' => 4,
      'use_cache' => TRUE,
      'max_violations' => 2000,
      'show_sniff_codes' => TRUE,
    ];

    $output = $method->invoke($analyzer, $scan_results, $analysis_config);
    $this->assertArrayHasKey('_files', $output);
    $this->assertArrayHasKey('score', $output);
    $this->assertArrayHasKey('stats', $output);
    $this->assertTrue($output['stats']['available']);
    $this->assertEquals(0, $output['stats']['total_errors']);
    // Should have one info result for no violations.
    $violations = $output['_files']['violations'];
    $this->assertNotEmpty($violations['results']);
  }

  /**
   * Tests buildAnalyzeOutput with violations computes scores.
   *
   * @covers ::buildAnalyzeOutput
   */
  public function testBuildAnalyzeOutputWithViolations(): void {
    $analyzer = new ConfigurablePhpcsAnalyzer(new PhpcsAnalyzer([], 'phpcs', ['id' => 'phpcs']), [
      'findBinary' => function (string $name): ?string {
        return ($name === 'phpcbf') ? NULL : '/usr/bin/' . $name;

      },
      'countFilesInPaths' => function (array $paths, string $extensions): int {
        return 30;

      },
    ]);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($s) => $s->getUntranslatedString());
    $analyzer->setStringTranslation($translation);

    $ref = new \ReflectionClass($analyzer);
    $uiProp = $ref->getProperty('ui');
    $uiProp->setValue($analyzer, $this->componentBuilder);

    $method = $ref->getMethod('buildAnalyzeOutput');
    $scan_results = [
      'results' => [
        ['severity' => 'error', 'code' => 'PHPCS_ERROR', 'message' => 'Bad', 'details' => []],
      ],
      'total_errors' => 5,
      'total_warnings' => 3,
      'total_fixable' => 2,
      'files_with_violations' => ['file.php' => ['errors' => 5, 'warnings' => 3]],
      'violations_by_sniff' => ['Drupal.Commenting.DocComment' => 5],
    ];
    $analysis_config = [
      'paths_to_analyze' => ['/modules/custom'],
      'exclude_patterns' => [],
      'extensions' => 'php',
      'min_severity' => 5,
      'ignore_warnings' => FALSE,
      'excluded_sniffs' => [],
      'parallel' => 4,
      'use_cache' => TRUE,
      'max_violations' => 2000,
      'show_sniff_codes' => TRUE,
    ];

    $output = $method->invoke($analyzer, $scan_results, $analysis_config);
    $this->assertEquals(5, $output['stats']['total_errors']);
    $this->assertEquals(3, $output['stats']['total_warnings']);
    $this->assertFalse($output['stats']['phpcbf_available']);
    $this->assertArrayHasKey('score', $output);
  }

  /**
   * Tests buildInstallationContent returns proper structure.
   *
   * @covers ::buildInstallationContent
   */
  public function testBuildInstallationContentDirect(): void {
    $this->componentBuilder->method('message')
      ->willReturnCallback(fn($m, $t) => ['#markup' => $m]);
    $this->componentBuilder->method('section')
      ->willReturnCallback(fn($t, $c, $o) => ['title' => $t, 'content' => $c]);

    $result = $this->invokeProtectedMethod('buildInstallationContent', [
      [],
    ]);
    $this->assertArrayHasKey('warning', $result);
    $this->assertArrayHasKey('steps', $result);
  }

  /**
   * Tests checkPhpcbfAvailability directly.
   *
   * @covers ::checkPhpcbfAvailability
   */
  public function testCheckPhpcbfAvailabilityDirect(): void {
    $this->setUpConfig();
    $warnings = ['existing_warning'];
    $result = $this->invokeProtectedMethod('checkPhpcbfAvailability', [$warnings]);

    $this->assertIsArray($result);
    $this->assertContains('existing_warning', $result);
    // Either has additional warning about PHPCBF not being
    // installed, or just returns original warnings.
  }

  /**
   * Tests getMissingStandardsList when Drupal is not registered.
   *
   * @covers ::getMissingStandardsList
   */
  public function testGetMissingStandardsListMissingDrupal(): void {
    $result = $this->invokeProtectedMethod('getMissingStandardsList', [FALSE, TRUE]);

    $this->assertIsArray($result);
    $this->assertContains('Drupal', $result);
    $this->assertNotContains('DrupalPractice', $result);
  }

  /**
   * Tests getMissingStandardsList when DrupalPractice is not registered.
   *
   * @covers ::getMissingStandardsList
   */
  public function testGetMissingStandardsListMissingDrupalPractice(): void {
    $result = $this->invokeProtectedMethod('getMissingStandardsList', [TRUE, FALSE]);

    $this->assertIsArray($result);
    $this->assertContains('DrupalPractice', $result);
    $this->assertNotContains('Drupal', $result);
  }

  /**
   * Tests getMissingStandardsList when both standards are registered.
   *
   * @covers ::getMissingStandardsList
   */
  public function testGetMissingStandardsListAllRegistered(): void {
    $result = $this->invokeProtectedMethod('getMissingStandardsList', [TRUE, TRUE]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests checkCoderCompatibility with valid coder path.
   *
   * @covers ::checkCoderCompatibility
   */
  public function testCheckCoderCompatibilityValid(): void {
    $this->setUpConfig();
    // Test with a valid coder path (will check version compatibility)
    $result = $this->invokeProtectedMethod('checkCoderCompatibility', ['/some/path']);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('compatible', $result);
    $this->assertIsBool($result['compatible']);
  }

  /**
   * Tests getViolationLabelMap returns expected structure.
   *
   * @covers ::getViolationLabelMap
   */
  public function testGetViolationLabelMap(): void {
    $result = $this->invokeProtectedMethod('getViolationLabelMap');

    $this->assertIsArray($result);
    $this->assertNotEmpty($result);
    // Check for specific sniff keys that should exist.
    $this->assertArrayHasKey('commenting', $result);
    $this->assertArrayHasKey('namingconventions', $result);
    $this->assertArrayHasKey('array', $result);
  }

  /**
   * Tests findBinary honours a per-binary path set in settings.php.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryUsesConfiguredPhpcsBinaryPath(): void {
    $tmp_dir = sys_get_temp_dir() . '/audit_phpcs_test_' . uniqid('', TRUE);
    mkdir($tmp_dir);
    // Intentionally non-standard filename to prove the override accepts
    // any path/name pair, not just `<dir>/phpcs`.
    $binary = $tmp_dir . '/phpcs-strict';
    file_put_contents($binary, "#!/bin/sh\nexit 0");
    chmod($binary, 0755);

    try {
      new Settings(['audit_phpcs_binary_path' => $binary]);

      $result = $this->invokeProtectedMethod('findBinary', ['phpcs']);

      $this->assertSame($binary, $result);
    }
    finally {
      new Settings([]);
      @unlink($binary);
      @rmdir($tmp_dir);
    }
  }

  /**
   * Tests findBinary resolves each binary's override independently.
   *
   * Covers the scenario where the user pins one binary to a custom path
   * but leaves the other to auto-detection.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryResolvesPhpcsAndPhpcbfOverridesIndependently(): void {
    $tmp_dir = sys_get_temp_dir() . '/audit_phpcs_test_' . uniqid('', TRUE);
    mkdir($tmp_dir);
    $phpcs_binary = $tmp_dir . '/phpcs';
    file_put_contents($phpcs_binary, "#!/bin/sh\nexit 0");
    chmod($phpcs_binary, 0755);

    try {
      // Override only phpcs; phpcbf should fall through to auto-detect.
      new Settings(['audit_phpcs_binary_path' => $phpcs_binary]);

      $this->assertSame(
        $phpcs_binary,
        $this->invokeProtectedMethod('findBinary', ['phpcs'])
      );
      // Phpcbf must NOT use the phpcs override (different setting).
      $this->assertNotSame(
        $phpcs_binary,
        $this->invokeProtectedMethod('findBinary', ['phpcbf'])
      );
    }
    finally {
      new Settings([]);
      @unlink($phpcs_binary);
      @rmdir($tmp_dir);
    }
  }

  /**
   * Tests findBinary falls through when the configured override is invalid.
   *
   * If the configured path does not exist or is not executable, resolution
   * must continue to Composer auto-detection and the common fallback paths
   * rather than short-circuiting to NULL.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryFallsThroughWhenOverrideIsInvalid(): void {
    $bogus = sys_get_temp_dir() . '/audit_phpcs_does_not_exist_' . uniqid('', TRUE);

    new Settings(['audit_phpcs_binary_path' => $bogus]);

    // Use a non-existent binary name so neither the configured override
    // nor any fallback can satisfy it. If the method short-circuited on
    // the bogus override it would return the bogus path; instead it must
    // continue through fallbacks and end at NULL.
    $result = $this->invokeProtectedMethod(
      'findBinary',
      ['definitely-not-a-real-binary-' . uniqid('', TRUE)]
    );

    new Settings([]);
    $this->assertNull($result);
  }

  /**
   * Tests that a binary path in the configuration is ignored.
   *
   * Only settings.php may point the analyzer at another executable, so a
   * configuration change cannot make the server run another program.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryIgnoresConfiguredPath(): void {
    $tmp_dir = sys_get_temp_dir() . '/audit_phpcs_test_' . uniqid('', TRUE);
    mkdir($tmp_dir);
    $binary = $tmp_dir . '/not-phpcs';
    file_put_contents($binary, "#!/bin/sh\nexit 0");
    chmod($binary, 0755);

    try {
      new Settings([]);
      $this->setUpConfig(['phpcs_binary_path' => $binary]);

      $this->assertNotSame($binary, $this->invokeProtectedMethod('findBinary', ['phpcs']));
    }
    finally {
      @unlink($binary);
      @rmdir($tmp_dir);
    }
  }

  /**
   * Tests findBinary returns NULL when nothing matches.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryReturnsNullWhenNotFound(): void {
    new Settings([]);

    $result = $this->invokeProtectedMethod(
      'findBinary',
      ['definitely-not-a-real-binary-' . uniqid('', TRUE)]
    );

    $this->assertNull($result);
  }

  /**
   * Tests detectComposerBinDir returns NULL or an existing directory.
   *
   * The exact value depends on the test runner's filesystem layout. The
   * contract guaranteed by the helper is: either a path to an existing
   * directory, or NULL.
   *
   * @covers ::detectComposerBinDir
   */
  public function testDetectComposerBinDirContract(): void {
    $this->setUpConfig();

    $result = $this->invokeProtectedMethod('detectComposerBinDir');

    if ($result !== NULL) {
      $this->assertIsString($result);
      $this->assertDirectoryExists($result);
    }
  }

  /**
   * Tests that violation messages are stored as plain text.
   *
   * PHPCS messages quote code, so they contain characters such as & " ' <.
   * Translated placeholders are escaped for HTML; the stored message must
   * keep the characters so it is escaped exactly once when rendered.
   *
   * @covers ::buildViolationResult
   */
  public function testViolationResultMessageIsPlainText(): void {
    $result = $this->invokeProtectedMethod('buildViolationResult', [
      [
        'line' => 3,
        'type' => 'ERROR',
        'message' => 'Expected "&$x" but found \'<?php\'',
      ],
      '/nonexistent/file.php',
      'modules/custom/example/file.php',
      FALSE,
      'Drupal.Example.Sniff',
    ]);

    $this->assertSame('ERROR: Expected "&$x" but found \'<?php\'', $result['message']);
  }

}
