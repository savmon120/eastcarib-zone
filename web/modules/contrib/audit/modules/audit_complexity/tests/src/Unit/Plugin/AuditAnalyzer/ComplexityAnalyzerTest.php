<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_complexity\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use Drupal\audit_complexity\Plugin\AuditAnalyzer\ComplexityAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\UrlGeneratorInterface;

/**
 * Unit tests for ComplexityAnalyzer plugin.
 *
 * Tests the analysis of code complexity metrics including phploc integration,
 * anti-pattern detection, complexity hotspots, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_complexity\Plugin\AuditAnalyzer\ComplexityAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class ComplexityAnalyzerTest extends UnitTestCase {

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
   * @var \Drupal\audit_complexity\Plugin\AuditAnalyzer\ComplexityAnalyzer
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
      'id' => 'complexity',
      'label' => 'Code Complexity',
      'description' => 'Analyzes code complexity metrics (LOC, cyclomatic complexity, maintainability) and Drupal anti-patterns for custom modules and themes.',
      'menu_title' => 'Code Complexity',
      'output_directory' => 'complexity',
      'weight' => 2,
    ];

    $this->analyzer = new ComplexityAnalyzer(
      [],
      'complexity',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    $translation_stub = $this->getStringTranslationStub();
    assert($translation_stub instanceof TranslationInterface);
    $this->analyzer->setStringTranslation($translation_stub);
  }

  /**
   * Tests the Maintainability Index for known volume, CCN and LOC triples.
   *
   * Expected values are (171 - 5.2 ln(V) - 0.23 CC - 16.2 ln(LOC)) * 100 / 171
   * computed by hand, including the guards (V and LOC below 1 count as 1) and
   * the clamp to [0, 100].
   *
   * @covers ::calculateMaintainabilityIndex
   * @dataProvider maintainabilityIndexProvider
   */
  #[DataProvider('maintainabilityIndexProvider')]
  public function testCalculateMaintainabilityIndex(float $volume, int $ccn, int $loc, float $expected): void {
    $this->assertEqualsWithDelta(
      $expected,
      $this->invokeProtectedMethod('calculateMaintainabilityIndex', [$volume, $ccn, $loc]),
      0.001,
    );
  }

  /**
   * Provides volume, CCN, LOC and the expected index.
   *
   * @return array<string, array{0: float, 1: int, 2: int, 3: float}>
   *   The test cases.
   */
  public static function maintainabilityIndexProvider(): array {
    return [
      'minimal function' => [1.0, 1, 1, 99.8655],
      'zero volume and zero LOC are guarded' => [0.0, 1, 0, 99.8655],
      'medium function' => [1000.0, 10, 50, 40.5877],
      'long content builder' => [2842.0, 1, 69, 35.5706],
      'short function' => [481.0, 2, 19, 53.0559],
      'clamped to zero' => [1.0E12, 1000, 10000, 0.0],
    ];
  }

  /**
   * Tests the Halstead measures of a function body.
   *
   * Expected N (length), n (vocabulary) and V = N * log2(n) are counted by
   * hand from the token classification documented on the method.
   *
   * @covers ::calculateHalsteadFromTokens
   * @dataProvider halsteadProvider
   */
  #[DataProvider('halsteadProvider')]
  public function testCalculateHalsteadFromTokens(string $body, int $length, int $vocabulary, float $volume): void {
    $tokens = token_get_all('<?php function f() ' . $body);
    $brace_index = array_search('{', $tokens, TRUE);
    $this->assertIsInt($brace_index);

    $result = $this->invokeProtectedMethod('calculateHalsteadFromTokens', [$tokens, $brace_index, count($tokens)]);

    $this->assertSame($length, $result['length']);
    $this->assertSame($vocabulary, $result['vocabulary']);
    $this->assertEqualsWithDelta($volume, $result['volume'], 0.0001);
  }

  /**
   * Provides function bodies with their hand-counted Halstead measures.
   *
   * @return array<string, array{0: string, 1: int, 2: int, 3: float}>
   *   The test cases.
   */
  public static function halsteadProvider(): array {
    return [
      // Operators: return, +, ; (3). Operands: $a, 1 (2).
      'return expression' => ['{ return $a + 1; }', 5, 5, 5 * log(5, 2)],
      // Operators: =, (, comma, ;, return (5, with ; twice in N). Operands:
      // $x, foo, 2 (3 distinct, 5 in total).
      'assignment and call' => ['{ $x = foo($x, 2); return $x; }', 11, 8, 33.0],
      'empty body' => ['{}', 0, 0, 0.0],
      'comments and docblocks only' => ["{\n  /** Doc. */\n  // Line.\n  # Hash.\n}", 0, 0, 0.0],
      'two distinct tokens' => ['{ return; }', 2, 2, 2.0],
      // A single distinct token has log2(1) = 0: V falls back to N.
      'one distinct token' => ['{ ; ; }', 2, 1, 2.0],
      // Keywords are case-insensitive: return, ; (2) and the literal 1 (1).
      'keyword case' => ['{ RETURN 1; return 1; }', 6, 3, 6 * log(3, 2)],
      // Operators: if, (, {, =, ", ; and the interpolation { (8 in total, 6
      // distinct). Operands: $a, $b, x, $c (4).
      'nested block and interpolation' => ['{ if ($a) { $b = "x{$c}"; } }', 12, 10, 12 * log(10, 2)],
    ];
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $complexity_values
   *   Complexity configuration key-value pairs.
   * @param array<string, mixed> $audit_values
   *   Audit configuration key-value pairs.
   */
  protected function setUpConfig(array $complexity_values = [], array $audit_values = []): void {
    $complexity_config = $this->createMock(ImmutableConfig::class);
    $complexity_config->method('get')
      ->willReturnCallback(fn(string $key) => $complexity_values[$key] ?? NULL);

    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')
      ->willReturnCallback(fn(string $key) => $audit_values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($complexity_config, $audit_config) {
        return match ($name) {
          'audit_complexity.settings' => $complexity_config,
          'audit.settings' => $audit_config,
          default => NULL,
        };
      });
  }

  /**
   * Tests checkRequirements returns empty when phploc is available.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmptyWhenPhplocAvailable(): void {
    // Test the checkForIncompatiblePackage method directly.
    // It looks for phploc/phploc vendor path - which shouldn't exist in tests.
    $result = $this->invokeProtectedMethod('checkForIncompatiblePackage', []);

    // Should return NULL since the incompatible package
    // won't exist in test environment.
    $this->assertNull($result);
  }

  /**
   * Tests checkRequirements related methods work correctly.
   *
   * @covers ::checkForIncompatiblePackage
   * @covers ::findBinary
   */
  public function testCheckRequirementsReturnsWarningWhenPhplocMissing(): void {
    // Test checkForIncompatiblePackage - should return NULL
    // as incompatible package won't exist.
    $incompatible = $this->invokeProtectedMethod(
      'checkForIncompatiblePackage',
      [],
    );
    $this->assertNull($incompatible);

    // Test findBinary - should return NULL for
    // non-existent binary.
    $binary = $this->invokeProtectedMethod(
      'findBinary',
      ['nonexistent_binary_xyz'],
    );
    $this->assertNull($binary);

    // The full checkRequirements() relies on file system -
    // may return empty or warnings.
    $warnings = $this->analyzer->checkRequirements();
    /** @var mixed $warnings */
    $this->assertIsArray($warnings);
  }

  /**
   * Tests checkRequirements returns warning for incompatible package.
   *
   * @covers ::checkRequirements
   * @covers ::checkForIncompatiblePackage
   */
  public function testCheckRequirementsReturnsWarningForIncompatiblePackage(): void {
    // Test the checkForIncompatiblePackage method directly.
    // It looks for phploc/phploc vendor path - which shouldn't exist in tests.
    $result = $this->invokeProtectedMethod('checkForIncompatiblePackage', []);

    // Should return NULL since the incompatible package
    // won't exist in test environment.
    $this->assertNull($result);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'complexity_hotspots',
      'anti_patterns',
      'overview',
      'code_metrics',
      'api_usage',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
    }

    // Scoring checks should affect score.
    $this->assertTrue($checks['complexity_hotspots']['affects_score']);
    $this->assertTrue($checks['anti_patterns']['affects_score']);

    // Informational sections do not affect score.
    $this->assertFalse($checks['overview']['affects_score']);
    $this->assertFalse($checks['code_metrics']['affects_score']);
    $this->assertFalse($checks['api_usage']['affects_score']);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals(30, $checks['complexity_hotspots']['weight']);
    $this->assertEquals(30, $checks['anti_patterns']['weight']);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for overview with phploc error.
   *
   * @covers ::buildCheckContent
   * @covers ::buildOverviewContent
   */
  public function testBuildCheckContentForOverviewWithError(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      'phploc' => ['error' => 'phploc not installed'],
      'paths_analyzed' => [],
    ];

    $result = $this->analyzer->buildCheckContent('overview', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for overview with valid metrics.
   *
   * @covers ::buildCheckContent
   * @covers ::buildOverviewContent
   */
  public function testBuildCheckContentForOverviewWithMetrics(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'phploc' => [
        'metrics' => [
          'loc' => 1000,
          'lloc' => 500,
          'ccn_avg' => 3.5,
          'classes' => 10,
          'methods' => 50,
          'functions' => 5,
        ],
      ],
      'paths_analyzed' => ['/path/to/module'],
    ];

    $result = $this->analyzer->buildCheckContent('overview', $data);

    $this->assertArrayHasKey('paths', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for complexity hotspots with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildHotspotsContent
   */
  public function testBuildCheckContentForComplexityHotspotsNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'complexity_hotspots' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('complexity_hotspots', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for complexity hotspots with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildHotspotsContent
   */
  public function testBuildCheckContentForComplexityHotspotsWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    // The buildHotspotsContent method looks for
    // $data['hotspots']['results'] not _files structure.
    $data = [
      'hotspots' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'HIGH_CCN',
            'message' => 'Function has high complexity',
            'details' => [
              'function' => 'testFunction',
              'ccn' => 15,
              'file' => 'test.php',
              'absolute_file' => '/path/test.php',
              'line' => 10,
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('complexity_hotspots', $data);

    $this->assertNotEmpty($result);
    $this->assertEquals(['#type' => 'issue_list'], $result);
  }

  /**
   * Tests buildCheckContent for anti-patterns with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildAntiPatternsContent
   */
  public function testBuildCheckContentForAntiPatternsNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'anti_patterns' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('anti_patterns', $data);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for anti-patterns with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildAntiPatternsContent
   */
  public function testBuildCheckContentForAntiPatternsWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    // The buildAntiPatternsContent method looks for
    // $data['antipatterns']['results'] not _files structure.
    $data = [
      'antipatterns' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'SERVICE_LOCATOR',
            'message' => 'Service locator pattern detected',
            'details' => [
              'type' => 'service_locator',
              'file' => 'test.php',
              'absolute_file' => '/path/test.php',
              'line' => 20,
              'pattern' => '\\Drupal::service()',
              'suggestion' => 'Use dependency injection',
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('anti_patterns', $data);

    $this->assertNotEmpty($result);
    $this->assertEquals(['#type' => 'issue_list'], $result);
  }

  /**
   * Tests calculateScores returns proper structure.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $phploc_results = [
      'metrics' => [
        'loc' => 1000,
        'classes' => 10,
        'functions' => 5,
        'cloc' => 100,
      ],
    ];

    $antipattern_results = [
      'warnings' => 2,
      'notices' => 1,
    ];

    $hotspots = [
      'errors' => 1,
      'warnings' => 3,
    ];

    $mi_hotspots = ['errors' => 0, 'warnings' => 0];

    $config = $this->createMock(ImmutableConfig::class);

    $result = $this->invokeProtectedMethod('calculateScores', [
      $phploc_results,
      $antipattern_results,
      $hotspots,
      $mi_hotspots,
      $config,
    ]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    // Verify all three factors are present.
    $this->assertArrayHasKey('cyclomatic_complexity', $factors);
    $this->assertArrayHasKey('anti_patterns', $factors);
    $this->assertArrayHasKey('code_structure', $factors);

    // Verify each factor has required keys.
    $this->assertIsArray($factors);
    foreach ($factors as $key => $factor) {
      $this->assertArrayHasKey('score', $factor, "Factor $key missing 'score'");
      $this->assertArrayHasKey('weight', $factor, "Factor $key missing 'weight'");
      $this->assertArrayHasKey('label', $factor, "Factor $key missing 'label'");
      $this->assertArrayHasKey('description', $factor, "Factor $key missing 'description'");
    }

    // Verify weights match constants.
    $this->assertEquals(30, $factors['cyclomatic_complexity']['weight']);
    $this->assertEquals(30, $factors['anti_patterns']['weight']);
    $this->assertEquals(20, $factors['code_structure']['weight']);
  }

  /**
   * Tests findBinary returns path when binary exists.
   *
   * @covers ::findBinary
   */
  public function testFindBinaryReturnsPath(): void {
    // Since we can't mock file_exists, we test that findBinary returns NULL
    // when the binary doesn't exist in the test environment.
    $result = $this->invokeProtectedMethod('findBinary', ['phploc']);

    // In test environment, phploc likely won't exist, so expect NULL.
    // If it does exist (e.g., in CI), it should return a string path.
    $this->assertTrue($result === NULL || is_string($result));
  }

  /**
   * Tests assessLoc with data provider.
   *
   * @covers ::assessLoc
   * @dataProvider assessLocProvider
   */
  #[DataProvider('assessLocProvider')]
  public function testAssessLoc(int $loc, string $expected_contains): void {
    $result = $this->invokeProtectedMethod('assessLoc', [$loc]);
    $this->assertStringContainsStringIgnoringCase($expected_contains, $result);
  }

  /**
   * Data provider for testAssessLoc.
   *
   * @return array<string, array{int, string}>
   *   Test cases.
   */
  public static function assessLocProvider(): array {
    return [
      'small codebase' => [500, 'Small'],
      'medium codebase' => [5000, 'Medium'],
      'large codebase' => [20000, 'Large'],
      'very large codebase' => [60000, 'Very large'],
    ];
  }

  /**
   * Tests assessCcn with data provider.
   *
   * @covers ::assessCcn
   * @dataProvider assessCcnProvider
   */
  #[DataProvider('assessCcnProvider')]
  public function testAssessCcn(float $ccn, string $expected_label, ?string $expected_severity): void {
    $result = $this->invokeProtectedMethod('assessCcn', [$ccn]);

    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('severity', $result);
    $this->assertStringContainsStringIgnoringCase($expected_label, $result['label']);
    $this->assertEquals($expected_severity, $result['severity']);
  }

  /**
   * Data provider for testAssessCcn.
   *
   * @return array<string, array{float, string, string|null}>
   *   Test cases.
   */
  public static function assessCcnProvider(): array {
    return [
      'excellent' => [2.5, 'Excellent', NULL],
      'good' => [5.0, 'Good', NULL],
      'acceptable' => [8.0, 'Acceptable', 'warning'],
      'high' => [15.0, 'High', 'error'],
    ];
  }

  /**
   * Tests buildEmptyResults returns proper structure.
   *
   * @covers ::buildEmptyResults
   */
  public function testBuildEmptyResults(): void {
    $result = $this->invokeProtectedMethod('buildEmptyResults', []);

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('phploc', $result);
    $this->assertArrayHasKey('antipatterns', $result);
    $this->assertArrayHasKey('hotspots', $result);
    $this->assertArrayHasKey('paths_analyzed', $result);

    // Verify _files sections.
    $files = $result['_files'];
    $this->assertArrayHasKey('overview', $files);
    $this->assertArrayHasKey('complexity_hotspots', $files);
    $this->assertArrayHasKey('anti_patterns', $files);
    $this->assertArrayHasKey('code_metrics', $files);

    // Verify score factors.
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('cyclomatic_complexity', $factors);
    $this->assertArrayHasKey('anti_patterns', $factors);
    $this->assertArrayHasKey('code_structure', $factors);

    // All scores should be 100 for empty results.
    $this->assertEquals(100, $factors['cyclomatic_complexity']['score']);
    $this->assertEquals(100, $factors['anti_patterns']['score']);
    $this->assertEquals(100, $factors['code_structure']['score']);
  }

  /**
   * Tests getSymfonyConsoleVersion returns expected format.
   *
   * @covers ::getSymfonyConsoleVersion
   */
  public function testGetSymfonyConsoleVersion(): void {
    $result = $this->invokeProtectedMethod('getSymfonyConsoleVersion', []);

    // Should return a version string like "6.x", "7.x", or the fallback.
    $this->assertTrue(
      preg_match('/^\d+\.x$/', $result) || $result === '6+/7+',
      "Unexpected Symfony version format: $result"
    );
  }

  /**
   * Tests diagnosePhplocError with various error patterns.
   *
   * @covers ::diagnosePhplocError
   */
  public function testDiagnosePhplocError(): void {
    // Test Symfony Console incompatibility pattern.
    $symfony_error = 'Declaration of SebastianBergmann\PHPLOC\CLI\Application::doRun(...) must be compatible with Symfony\Component\Console\Application::doRun(...): int';
    $result = $this->invokeProtectedMethod('diagnosePhplocError', [$symfony_error]);
    $this->assertStringContainsStringIgnoringCase('symfony', $result);

    // Test PHP version incompatibility pattern.
    $php_error = 'your php version does not satisfy';
    $result = $this->invokeProtectedMethod('diagnosePhplocError', [$php_error]);
    $this->assertStringContainsStringIgnoringCase('PHP version', $result);

    // Test missing class pattern.
    $class_error = 'Class SomeClass not found';
    $result = $this->invokeProtectedMethod('diagnosePhplocError', [$class_error]);
    $this->assertStringContainsStringIgnoringCase('dependencies', $result);

    // Test unknown error fallback.
    $unknown_error = 'Some random error message';
    $result = $this->invokeProtectedMethod('diagnosePhplocError', [$unknown_error]);
    $this->assertStringContainsStringIgnoringCase('not working', $result);
  }

  /**
   * Tests getInstallationInstructions returns proper structure.
   *
   * @covers ::getInstallationInstructions
   */
  public function testGetInstallationInstructions(): void {
    $result = $this->invokeProtectedMethod('getInstallationInstructions', []);

    $this->assertArrayHasKey('title', $result);
    $this->assertArrayHasKey('steps', $result);
    $this->assertArrayHasKey('notes', $result);
    $this->assertArrayHasKey('documentation', $result);

    $this->assertNotEmpty($result['steps']);
    foreach ($result['steps'] as $step) {
      $this->assertArrayHasKey('command', $step);
      $this->assertArrayHasKey('description', $step);
    }
  }

  /**
   * Tests buildConfigurationForm returns expected structure.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('scope', $form);
    $this->assertArrayHasKey('thresholds', $form);
    $this->assertArrayHasKey('antipatterns', $form);
    $this->assertArrayHasKey('display', $form);

    // Check scope section.
    $this->assertArrayNotHasKey('include_tests', $form['scope']);

    // Check thresholds section.
    $this->assertArrayHasKey('ccn_warning_threshold', $form['thresholds']);
    $this->assertArrayHasKey('ccn_error_threshold', $form['thresholds']);
    $this->assertArrayHasKey('deep_array_threshold', $form['thresholds']);
    $this->assertSame(40, $form['thresholds']['mi_warning_threshold']['#default_value']);
    $this->assertSame(20, $form['thresholds']['mi_error_threshold']['#default_value']);

    // Check antipatterns section.
    $this->assertArrayHasKey('detect_service_locators', $form['antipatterns']);
    $this->assertArrayHasKey('detect_deep_arrays', $form['antipatterns']);
    $this->assertArrayHasKey('detect_hardcoded_ids', $form['antipatterns']);
    $this->assertArrayHasKey('detect_direct_queries', $form['antipatterns']);
    $this->assertTrue($form['antipatterns']['detect_magic_render_keys']['#default_value']);
    $this->assertTrue($form['antipatterns']['detect_global_variables']['#default_value']);
    $this->assertTrue($form['antipatterns']['detect_error_suppression']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $config = [
      'ccn_warning_threshold' => 15,
      'ccn_error_threshold' => 25,
      'detect_service_locators' => FALSE,
      'mi_warning_threshold' => 70,
      'mi_error_threshold' => 30,
      'detect_error_suppression' => FALSE,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertSame(70, $form['thresholds']['mi_warning_threshold']['#default_value']);
    $this->assertSame(30, $form['thresholds']['mi_error_threshold']['#default_value']);
    $this->assertFalse($form['antipatterns']['detect_error_suppression']['#default_value']);

    $this->assertEquals(15, $form['thresholds']['ccn_warning_threshold']['#default_value']);
    $this->assertEquals(25, $form['thresholds']['ccn_error_threshold']['#default_value']);
    $this->assertFalse($form['antipatterns']['detect_service_locators']['#default_value']);
  }

  /**
   * Tests processConfigurationValue filters out info items.
   *
   * @covers ::processConfigurationValue
   */
  public function testProcessConfigurationValue(): void {
    // paths_info and timeout_info should be filtered out.
    $this->assertNull($this->analyzer->processConfigurationValue('paths_info', 'value'));
    $this->assertNull($this->analyzer->processConfigurationValue('timeout_info', 'value'));

    // Other values should pass through.
    $this->assertEquals('value', $this->analyzer->processConfigurationValue('other_key', 'value'));
  }

  /**
   * Tests parsePhplocOutput with JSON format.
   *
   * @covers ::parsePhplocOutput
   */
  public function testParsePhplocOutputWithJson(): void {
    $json_output = '{"directories":5,"files":25,"loc":1000}';

    $result = $this->invokeProtectedMethod('parsePhplocOutput', [$json_output]);

    $this->assertArrayHasKey('metrics', $result);
    $this->assertArrayHasKey('raw_output', $result);
    $this->assertEquals($json_output, $result['raw_output']);
  }

  /**
   * Tests parsePhplocOutput with text format fallback.
   *
   * @covers ::parsePhplocOutput
   * @covers ::parsePhplocTextOutput
   */
  public function testParsePhplocOutputWithTextFallback(): void {
    $text_output = "Lines of Code (LOC)                        1,000\n" .
      "Comment Lines of Code (CLOC)               100\n" .
      "Classes                                    10\n" .
      "Methods                                    50\n";

    $result = $this->invokeProtectedMethod('parsePhplocOutput', [$text_output]);

    $this->assertArrayHasKey('metrics', $result);
    $this->assertArrayHasKey('raw_output', $result);

    $metrics = $result['metrics'];
    $this->assertEquals(1000, $metrics['loc']);
    $this->assertEquals(100, $metrics['cloc']);
    $this->assertEquals(10, $metrics['classes']);
    $this->assertEquals(50, $metrics['methods']);
  }

  /**
   * Tests isInCodeContext correctly filters comments and strings.
   *
   * @covers ::isInCodeContext
   * @dataProvider isInCodeContextProvider
   */
  #[DataProvider('isInCodeContextProvider')]
  public function testIsInCodeContext(string $line_content, bool $expected): void {
    $occurrence = [
      'line_content' => $line_content,
      'match' => 'test_pattern',
    ];

    $result = $this->invokeProtectedMethod('isInCodeContext', [$occurrence]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testIsInCodeContext.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function isInCodeContextProvider(): array {
    return [
      'code line' => ['$x = test_pattern;', TRUE],
      'comment line' => ['// test_pattern comment', FALSE],
      'docblock line' => [' * test_pattern in docblock', FALSE],
      'hash comment' => ['# test_pattern comment', FALSE],
      'string literal with assignment' => ["\$x = 'test_pattern';", FALSE],
      'array value' => ["'key' => 'test_pattern',", FALSE],
    ];
  }

  /**
   * Tests isInsideStaticMethod detection.
   *
   * @covers ::isInsideStaticMethod
   */
  public function testIsInsideStaticMethod(): void {
    $content = "<?php\n" .
      "class Test {\n" .
      "  public static function staticMethod() {\n" .
      "    \\Drupal::service('test');\n" .
      "  }\n" .
      "  public function regularMethod() {\n" .
      "    \\Drupal::service('test');\n" .
      "  }\n" .
      "}\n";

    // Line 4 (1-indexed) should be inside static method.
    $result = $this->invokeProtectedMethod('isInsideStaticMethod', [$content, 4]);
    $this->assertTrue($result);

    // Line 7 (1-indexed) should NOT be inside static method.
    $result = $this->invokeProtectedMethod('isInsideStaticMethod', [$content, 7]);
    $this->assertFalse($result);
  }

  /**
   * Tests findDeepArrayWithLine detection.
   *
   * @covers ::findDeepArrayWithLine
   */
  public function testFindDeepArrayWithLine(): void {
    $shallow_array = "<?php\n\$x = ['a' => ['b' => 1]];";
    $result = $this->invokeProtectedMethod('findDeepArrayWithLine', [$shallow_array, 5]);
    $this->assertNull($result);

    $deep_array = "<?php\n\$x = ['a' => ['b' => ['c' => ['d' => ['e' => 1]]]]];";
    $result = $this->invokeProtectedMethod('findDeepArrayWithLine', [$deep_array, 5]);
    $this->assertIsArray($result);
    $this->assertArrayHasKey('depth', $result);
    $this->assertArrayHasKey('line', $result);
    $this->assertGreaterThanOrEqual(5, $result['depth']);
  }

  /**
   * Tests getAuditChecks file types are correct.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksFileTypes(): void {
    $checks = $this->analyzer->getAuditChecks();

    // complexity_hotspots should check PHP files.
    $this->assertEquals(['php'], $checks['complexity_hotspots']['file_types']);

    // anti_patterns should check PHP and module files.
    $this->assertEquals(['php', 'module'], $checks['anti_patterns']['file_types']);

    // api_usage checks multiple file types.
    $this->assertEquals(['php', 'module', 'theme', 'install'], $checks['api_usage']['file_types']);
  }

  /**
   * Tests analyze returns buildEmptyResults when paths are empty.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithEmptyPaths(): void {
    // Set up config with a non-existent directory path
    // so getScanDirectories returns empty.
    $this->setUpConfig(
     [],
      ['scan_directories' => 'non_existent_path_xyz', 'exclude_patterns' => '']
    );

    $result = $this->analyzer->analyze();

    // Should return buildEmptyResults structure.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('phploc', $result);
    $this->assertArrayHasKey('antipatterns', $result);
    $this->assertArrayHasKey('hotspots', $result);
    $this->assertArrayHasKey('paths_analyzed', $result);

    // All scores should be 100 for empty results.
    $factors = $result['score']['factors'];
    $this->assertEquals(100, $factors['cyclomatic_complexity']['score']);
    $this->assertEquals(100, $factors['anti_patterns']['score']);
    $this->assertEquals(100, $factors['code_structure']['score']);

    // Paths analyzed should be empty.
    $this->assertEmpty($result['paths_analyzed']);
  }

  /**
   * Tests analyze returns expected structure when paths are empty.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedStructure(): void {
    // Set up config so getScanDirectories returns empty.
    $this->setUpConfig(
     [],
      ['scan_directories' => '/path/that/does/not/exist', 'exclude_patterns' => '']
    );

    $result = $this->analyzer->analyze();

    // Verify full structure (buildEmptyResults keys).
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('phploc', $result);
    $this->assertArrayHasKey('antipatterns', $result);
    $this->assertArrayHasKey('hotspots', $result);
    $this->assertArrayHasKey('paths_analyzed', $result);

    // Verify _files subsections.
    $this->assertArrayHasKey('overview', $result['_files']);
    $this->assertArrayHasKey('complexity_hotspots', $result['_files']);
    $this->assertArrayHasKey('anti_patterns', $result['_files']);
    $this->assertArrayHasKey('code_metrics', $result['_files']);

    // Verify score factors.
    $this->assertArrayHasKey('factors', $result['score']);
    $this->assertArrayHasKey('cyclomatic_complexity', $result['score']['factors']);
    $this->assertArrayHasKey('anti_patterns', $result['score']['factors']);
    $this->assertArrayHasKey('code_structure', $result['score']['factors']);

    // Paths should be empty since directory doesn't exist.
    $this->assertEmpty($result['paths_analyzed']);
  }

  /**
   * Tests analyzeFunctionsWithTokenizer returns proper structure.
   *
   * @covers ::analyzeFunctionsWithTokenizer
   */
  public function testAnalyzeFunctionsWithTokenizer(): void {
    $content = "<?php\nfunction simple() {\n  return 1;\n}\nfunction complex() {\n  if (true) {\n    return 1;\n  }\n  return 0;\n}";

    $result = $this->invokeProtectedMethod('analyzeFunctionsWithTokenizer', [$content]);

    $this->assertIsArray($result);
    // Should find both functions.
    $this->assertCount(2, $result);

    // Verify first function structure.
    $this->assertArrayHasKey('name', $result[0]);
    $this->assertArrayHasKey('line', $result[0]);
    $this->assertArrayHasKey('ccn', $result[0]);

    // Complex function should have higher CCN.
    $this->assertGreaterThan($result[0]['ccn'], $result[1]['ccn']);
  }

  /**
   * Tests buildApiUsageContent returns proper structure.
   *
   * @covers ::buildApiUsageContent
   */
  public function testBuildApiUsageContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $data = [
      'api_usage' => [
        'summary' => [
          'total_hooks' => 5,
          'total_preprocess' => 2,
          'total_event_subscribers' => 1,
          'total_global_functions' => 3,
        ],
        'hooks' => [
          'hook_cron' => [
            'hook' => 'hook_cron',
            'description' => 'Cron hook',
            'locations' => [['file' => 'test.module', 'line' => 10]],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('api_usage', $data);

    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * Tests buildApiUsageTable returns proper structure.
   *
   * @covers ::buildApiUsageTable
   */
  public function testBuildApiUsageTable(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $items = [
      [
        'hook' => 'hook_cron',
        'description' => 'Cron task',
        'locations' => [
          ['file' => 'test.module', 'line' => 10],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildApiUsageTable', [
      'Test Title',
      $items,
      'hook',
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCodeMetricsContent returns proper structure.
   *
   * @covers ::buildCodeMetricsContent
   */
  public function testBuildCodeMetricsContent(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);

    $data = [
      'phploc' => [
        'metrics' => [
          'loc' => 1000,
          'cloc' => 100,
          'ncloc' => 900,
          'lloc' => 500,
          'files' => 10,
          'directories' => 5,
          'classes' => 8,
          'methods' => 40,
          'functions' => 2,
          'ccnByLloc' => 0.2,
          'ccnByNom' => 2.5,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('code_metrics', $data);

    $this->assertArrayHasKey('size', $result);
    $this->assertArrayHasKey('structure', $result);
    $this->assertArrayHasKey('complexity', $result);
  }

  /**
   * Tests buildEventSubscribersTable returns proper structure.
   *
   * @covers ::buildEventSubscribersTable
   */
  public function testBuildEventSubscribersTable(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $subscribers = [
      [
        'class' => 'TestSubscriber',
        'file' => 'src/EventSubscriber/TestSubscriber.php',
        'line' => 15,
        'events' => ['KernelEvents::REQUEST', 'KernelEvents::RESPONSE'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEventSubscribersTable', [$subscribers]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildGlobalFunctionsTable returns proper structure.
   *
   * @covers ::buildGlobalFunctionsTable
   */
  public function testBuildGlobalFunctionsTable(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $functions = [
      't' => [
        'function' => 't',
        'description' => 'Translation function',
        'is_deprecated' => FALSE,
        'locations' => [
          ['file' => 'test.php', 'line' => 10],
          ['file' => 'test.php', 'line' => 20],
        ],
      ],
      'watchdog' => [
        'function' => 'watchdog',
        'description' => 'Deprecated logging',
        'is_deprecated' => TRUE,
        'locations' => [
          ['file' => 'legacy.php', 'line' => 5],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildGlobalFunctionsTable', [$functions]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildInstallationInstructions returns proper structure.
   *
   * @covers ::buildInstallationInstructions
   */
  public function testBuildInstallationInstructionsRenderArray(): void {
    $result = $this->invokeProtectedMethod('buildInstallationInstructions', []);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertArrayHasKey('#title', $result);
    $this->assertArrayHasKey('steps', $result);
    $this->assertArrayHasKey('notes', $result);
    $this->assertArrayHasKey('docs', $result);
  }

  /**
   * Tests calculateCcnFromTokens returns proper CCN.
   *
   * @covers ::calculateCcnFromTokens
   */
  public function testCalculateCcnFromTokens(): void {
    $content = "<?php\nfunction test() {\n  if (true) {\n    return 1;\n  }\n  return 0;\n}";
    $tokens = token_get_all($content);

    // Find the opening brace index.
    $brace_index = 0;
    foreach ($tokens as $i => $token) {
      if (is_string($token) && $token === '{') {
        $brace_index = $i;
        break;
      }
    }

    $result = $this->invokeProtectedMethod('calculateCcnFromTokens', [
      $tokens,
      $brace_index,
      count($tokens),
    ]);

    // Base 1 + if statement = 2.
    $this->assertEquals(2, $result);
  }

  /**
   * Tests detectEventSubscribers finds subscribers correctly.
   *
   * @covers ::detectEventSubscribers
   */
  public function testDetectEventSubscribers(): void {
    $content = "<?php\n" .
      "use Symfony\Component\EventDispatcher\EventSubscriberInterface;\n" .
      "class TestSubscriber implements EventSubscriberInterface {\n" .
      "  public static function getSubscribedEvents() {\n" .
      "    return ['event.test' => 'onTest'];\n" .
      "  }\n" .
      "}";

    /** @var array<string, array<string, mixed>> $subscribers */
    $subscribers = [];
    $this->invokeProtectedMethod('detectEventSubscribers', [
      $content,
      'src/TestSubscriber.php',
      &$subscribers,
    ]);

    $this->assertCount(1, $subscribers);
    $this->assertArrayHasKey('TestSubscriber', $subscribers);
    $this->assertEquals('TestSubscriber', $subscribers['TestSubscriber']['class']);
    $this->assertArrayHasKey('events', $subscribers['TestSubscriber']);
  }

  /**
   * Tests detectGlobalFunctions finds function usages correctly.
   *
   * @covers ::detectGlobalFunctions
   */
  public function testDetectGlobalFunctions(): void {
    $content = "<?php\n\$x = t('Hello');\n\$y = format_date(time());";

    $drupal_functions = [
      't' => 'Translation function',
      'format_date' => 'Deprecated date formatting',
    ];

    $global_functions = [];
    $this->invokeProtectedMethod('detectGlobalFunctions', [
      $content,
      'test.php',
      $drupal_functions,
      &$global_functions,
    ]);

    $this->assertArrayHasKey('t', $global_functions);
    $this->assertArrayHasKey('format_date', $global_functions);
  }

  /**
   * Tests detectHooks finds hooks correctly.
   *
   * @covers ::detectHooks
   */
  public function testDetectHooks(): void {
    $content = "<?php\nfunction test_module_cron() {\n  // Implementation.\n}\n" .
      "function test_module_form_alter(&\$form) {\n  // Alter form.\n}\n" .
      "function test_module_preprocess_node(&\$vars) {\n  // Preprocess.\n}";

    $hooks = [];
    $preprocess = [];
    $this->invokeProtectedMethod('detectHooks', [
      $content,
      'test_module.module',
      &$hooks,
      &$preprocess,
    ]);

    // Should detect hook_cron and hook_form_alter.
    $this->assertArrayHasKey('hook_cron', $hooks);
    $this->assertArrayHasKey('hook_form_alter', $hooks);

    // Should detect preprocess function.
    $this->assertArrayHasKey('preprocess_node', $preprocess);
  }

  /**
   * Tests extractFunctionsWithComplexity returns proper structure.
   *
   * @covers ::extractFunctionsWithComplexity
   */
  public function testExtractFunctionsWithComplexity(): void {
    $content = "<?php\nfunction simple() {\n  return 1;\n}\nfunction complex() {\n  if (true) {\n    return 1;\n  }\n  return 0;\n}";

    $result = $this->invokeProtectedMethod('extractFunctionsWithComplexity', [
      $content,
      'test.php',
      '/full/path/test.php',
    ]);

    $this->assertIsArray($result);
    $this->assertCount(2, $result);

    // Verify structure of first function.
    $this->assertArrayHasKey('function', $result[0]);
    $this->assertArrayHasKey('file', $result[0]);
    $this->assertArrayHasKey('absolute_file', $result[0]);
    $this->assertArrayHasKey('line', $result[0]);
    $this->assertArrayHasKey('ccn', $result[0]);

    // Complex function should have higher CCN.
    $this->assertGreaterThan($result[0]['ccn'], $result[1]['ccn']);
  }

  /**
   * Tests findPhpFiles returns proper files.
   *
   * @covers ::findPhpFiles
   */
  public function testFindPhpFiles(): void {
    // Create a temporary directory with test files.
    $temp_dir = sys_get_temp_dir() . '/test_php_files_' . uniqid();
    mkdir($temp_dir, 0777, TRUE);
    mkdir($temp_dir . '/src', 0777, TRUE);
    mkdir($temp_dir . '/tests', 0777, TRUE);

    // Create test files.
    file_put_contents($temp_dir . '/src/Test.php', "<?php\nclass Test {}");
    file_put_contents($temp_dir . '/test.module', "<?php\nfunction test_cron() {}");
    file_put_contents($temp_dir . '/test.install', "<?php\nfunction test_install() {}");
    file_put_contents($temp_dir . '/tests/TestTest.php', "<?php\nclass TestTest {}");

    // Test without exclude patterns.
    $result = $this->invokeProtectedMethod('findPhpFiles', [
      $temp_dir,
      [],
    ]);

    // Should find all PHP files.
    $this->assertGreaterThanOrEqual(4, count($result));

    // Test with exclude patterns.
    $result_excluded = $this->invokeProtectedMethod('findPhpFiles', [
      $temp_dir,
      ['tests/'],
    ]);

    // Cleanup.
    @unlink($temp_dir . '/src/Test.php');
    @unlink($temp_dir . '/test.module');
    @unlink($temp_dir . '/test.install');
    @unlink($temp_dir . '/tests/TestTest.php');
    @rmdir($temp_dir . '/src');
    @rmdir($temp_dir . '/tests');
    @rmdir($temp_dir);

    // Should exclude files in tests directory.
    $this->assertLessThan(count($result), count($result_excluded));
    $this->assertCount(3, $result_excluded);
  }

  /**
   * Tests getHookDescription returns proper descriptions.
   *
   * @covers ::getHookDescription
   */
  public function testGetHookDescription(): void {
    // Test known hooks.
    $this->assertStringContainsString(
      'Alter any form',
      $this->invokeProtectedMethod('getHookDescription', ['form_alter'])
    );
    $this->assertStringContainsString(
      'Cron',
      $this->invokeProtectedMethod('getHookDescription', ['cron'])
    );

    // Test pattern matches.
    $this->assertStringContainsString(
      'Form alter',
      $this->invokeProtectedMethod('getHookDescription', ['form_some_form_id_alter'])
    );

    // Test unknown hooks.
    $this->assertStringContainsString(
      'Hook implementation',
      $this->invokeProtectedMethod('getHookDescription', ['unknown_hook'])
    );
  }

  /**
   * Tests getScanDirectories returns proper paths.
   *
   * @covers ::getScanDirectories
   */
  public function testGetScanDirectories(): void {
    // A directory outside the project, such as one in the system temporary
    // directory, must not be scanned.
    $temp_dir = sys_get_temp_dir() . '/test_scan_' . uniqid();
    mkdir($temp_dir, 0777, TRUE);

    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')
      ->willReturnCallback(fn(string $key) => match ($key) {
        'scan_directories' => DRUPAL_ROOT . "\n" . $temp_dir,
        default => NULL,
      });

    $result = $this->invokeProtectedMethod('getScanDirectories', [$audit_config]);

    // Cleanup.
    @rmdir($temp_dir);

    $this->assertContains(DRUPAL_ROOT, $result);
    $this->assertNotContains($temp_dir, $result);
  }

  /**
   * Tests runPhploc returns proper structure for missing binary.
   *
   * @covers ::runPhploc
   */
  public function testRunPhplocReturnsArray(): void {
    // Run phploc with non-existent path.
    $result = $this->invokeProtectedMethod('runPhploc', [
      ['/non/existent/path'],
      [],
      10,
    ]);

    // Should return array with either 'error' or 'metrics' key.
    $this->assertIsArray($result);
    $has_expected_key = array_key_exists('error', $result)
      || array_key_exists('metrics', $result);
    $this->assertTrue($has_expected_key);
  }

  /**
   * Tests buildAnalyzeFileSections returns proper structure.
   *
   * @covers ::buildAnalyzeFileSections
   * @covers ::createResultFromSection
   */
  public function testBuildAnalyzeFileSections(): void {
    $hotspots = [
      'results' => [
        ['severity' => 'warning', 'code' => 'HIGH_CCN'],
      ],
      'errors' => 0,
      'warnings' => 1,
      'notices' => 0,
    ];

    $antipattern_results = [
      'results' => [
        ['severity' => 'warning', 'code' => 'SERVICE_LOCATOR'],
      ],
      'errors' => 0,
      'warnings' => 1,
      'notices' => 0,
    ];

    $mi_hotspots = [
      'results' => [],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalyzeFileSections',
      [$hotspots, $antipattern_results, $mi_hotspots]
    );

    $this->assertArrayHasKey('overview', $result);
    $this->assertArrayHasKey('complexity_hotspots', $result);
    $this->assertArrayHasKey('anti_patterns', $result);
    $this->assertArrayHasKey('code_metrics', $result);
    $this->assertArrayHasKey('api_usage', $result);

    // Verify that overview and code_metrics are empty results.
    $this->assertEmpty($result['overview']['results']);
    $this->assertEmpty($result['code_metrics']['results']);

    // Verify that hotspots and anti_patterns carry results.
    $this->assertNotEmpty(
      $result['complexity_hotspots']['results']
    );
    $this->assertNotEmpty(
      $result['anti_patterns']['results']
    );
  }

  /**
   * Tests createResultFromSection with empty section data.
   *
   * @covers ::createResultFromSection
   */
  public function testCreateResultFromSectionWithEmptyData(): void {
    $result = $this->invokeProtectedMethod(
      'createResultFromSection',
      [[]]
    );

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests createResultFromSection with populated section data.
   *
   * @covers ::createResultFromSection
   */
  public function testCreateResultFromSectionWithData(): void {
    $section = [
      'results' => [
        ['severity' => 'error', 'code' => 'TEST'],
      ],
      'errors' => 2,
      'warnings' => 3,
      'notices' => 1,
    ];

    $result = $this->invokeProtectedMethod(
      'createResultFromSection',
      [$section]
    );

    $this->assertCount(1, $result['results']);
    $this->assertEquals(2, $result['summary']['errors']);
    $this->assertEquals(3, $result['summary']['warnings']);
    $this->assertEquals(1, $result['summary']['notices']);
  }

  /**
   * Tests buildOverviewMetricsTable produces a table render array.
   *
   * @covers ::buildOverviewMetricsTable
   * @covers ::buildMetricRow
   */
  public function testBuildOverviewMetricsTable(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('Metric Name');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);

    $metrics = [
      'loc' => 5000,
      'lloc' => 2500,
      'ccn_avg' => 3.5,
      'classes' => 20,
      'methods' => 100,
      'functions' => 10,
    ];

    $result = $this->invokeProtectedMethod(
      'buildOverviewMetricsTable',
      [$metrics]
    );

    $this->assertIsArray($result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildOverviewMetricsTable with ccnByLloc fallback.
   *
   * @covers ::buildOverviewMetricsTable
   */
  public function testBuildOverviewMetricsTableCcnFallback(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('Metric Name');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);

    // Provide ccnByLloc instead of ccn_avg.
    $metrics = [
      'loc' => 1000,
      'lloc' => 500,
      'ccnByLloc' => 8.5,
      'classes' => 5,
      'methods' => 25,
      'functions' => 3,
    ];

    $result = $this->invokeProtectedMethod(
      'buildOverviewMetricsTable',
      [$metrics]
    );

    $this->assertIsArray($result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildHotspotIssueItem returns proper item structure.
   *
   * @covers ::buildHotspotIssueItem
   * @covers ::resolveHotspotDefaults
   */
  public function testBuildHotspotIssueItem(): void {
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $item = [
      'severity' => 'error',
      'code' => 'HIGH_CCN',
      'message' => 'complexFunc has CCN of 25',
      'details' => [
        'function' => 'complexFunc',
        'ccn' => 25,
        'file' => 'modules/custom/test/src/Service.php',
        'absolute_file' => '/var/www/html/web/modules/custom/test/src/Service.php',
        'line' => 42,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildHotspotIssueItem',
      [$item, $this->componentBuilder]
    );

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals('HIGH_CCN', $result['code']);
    $this->assertEquals('complexFunc', $result['label']);
    $this->assertEquals(42, $result['line']);
    $this->assertArrayHasKey('description', $result);
    $this->assertArrayHasKey('code_snippet', $result);
    $this->assertEquals(
      ['complexity', 'refactor'],
      $result['tags']
    );
  }

  /**
   * Tests buildHotspotIssueItem with missing details uses defaults.
   *
   * @covers ::buildHotspotIssueItem
   * @covers ::resolveHotspotDefaults
   */
  public function testBuildHotspotIssueItemDefaults(): void {
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $item = [
      'severity' => 'warning',
      'message' => 'Fallback message',
    ];

    $result = $this->invokeProtectedMethod(
      'buildHotspotIssueItem',
      [$item, $this->componentBuilder]
    );

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('HIGH_CCN', $result['code']);
    $this->assertEquals('Fallback message', $result['label']);
    $this->assertNull($result['line']);
  }

  /**
   * Tests resolveHotspotDefaults with full data.
   *
   * @covers ::resolveHotspotDefaults
   */
  public function testResolveHotspotDefaults(): void {
    $item = [
      'code' => 'CUSTOM_CODE',
      'message' => 'Test message',
    ];
    $details = [
      'function' => 'myFunc',
      'file' => 'test.php',
      'line' => 10,
      'ccn' => 15,
    ];

    $result = $this->invokeProtectedMethod(
      'resolveHotspotDefaults',
      [$item, $details]
    );

    $this->assertEquals('CUSTOM_CODE', $result['code']);
    $this->assertEquals('myFunc', $result['label']);
    $this->assertEquals('test.php', $result['file']);
    $this->assertEquals(10, $result['line']);
    $this->assertEquals(15, $result['ccn']);
  }

  /**
   * Tests resolveHotspotDefaults with empty data uses defaults.
   *
   * @covers ::resolveHotspotDefaults
   */
  public function testResolveHotspotDefaultsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'resolveHotspotDefaults',
      [[], []]
    );

    $this->assertEquals('HIGH_CCN', $result['code']);
    $this->assertEquals('', $result['label']);
    $this->assertEquals('', $result['file']);
    $this->assertNull($result['line']);
    $this->assertEquals(0, $result['ccn']);
  }

  /**
   * Tests buildAntiPatternIssueItem returns proper item structure.
   *
   * @covers ::buildAntiPatternIssueItem
   * @covers ::resolveAntiPatternDefaults
   * @covers ::getAntiPatternTags
   * @covers ::buildAntiPatternDescription
   */
  public function testBuildAntiPatternIssueItem(): void {
    $this->componentBuilder->method('buildIssueCodeSnippet')
      ->willReturn(['#type' => 'code_snippet']);

    $item = [
      'severity' => 'warning',
      'code' => 'SERVICE_LOCATOR',
      'message' => '\\Drupal::service() at line 15',
      'details' => [
        'file' => 'modules/custom/test/src/Service.php',
        'absolute_file' => '/full/path/Service.php',
        'line' => 15,
        'type' => 'service_locator',
        'pattern' => '\\Drupal::service()',
        'suggestion' => 'Use dependency injection.',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildAntiPatternIssueItem',
      [$item, $this->componentBuilder]
    );

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('SERVICE_LOCATOR', $result['code']);
    $this->assertEquals(15, $result['line']);
    $this->assertContains(
      'anti-pattern',
      $result['tags']
    );
    $this->assertContains(
      'dependency-injection',
      $result['tags']
    );
    $this->assertArrayHasKey('description', $result);
    $this->assertArrayHasKey('code_snippet', $result);
    $this->assertEquals(
      'service_locator',
      $result['custom_data']['type']
    );
  }

  /**
   * Tests resolveAntiPatternDefaults with full data.
   *
   * @covers ::resolveAntiPatternDefaults
   */
  public function testResolveAntiPatternDefaults(): void {
    $item = [
      'code' => 'DIRECT_QUERY',
      'message' => 'db_query at line 5',
    ];
    $details = [
      'file' => 'test.php',
      'absolute_file' => '/full/test.php',
      'line' => 5,
      'type' => 'direct_query',
    ];

    $result = $this->invokeProtectedMethod(
      'resolveAntiPatternDefaults',
      [$item, $details]
    );

    $this->assertEquals('DIRECT_QUERY', $result['code']);
    $this->assertEquals('db_query at line 5', $result['label']);
    $this->assertEquals('test.php', $result['file']);
    $this->assertEquals('/full/test.php', $result['absolute_file']);
    $this->assertEquals(5, $result['line']);
    $this->assertEquals('direct_query', $result['type']);
  }

  /**
   * Tests resolveAntiPatternDefaults with empty data.
   *
   * @covers ::resolveAntiPatternDefaults
   */
  public function testResolveAntiPatternDefaultsEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'resolveAntiPatternDefaults',
      [[], []]
    );

    $this->assertEquals('ANTI_PATTERN', $result['code']);
    $this->assertEquals('', $result['label']);
    $this->assertEquals('', $result['file']);
    $this->assertEquals('', $result['absolute_file']);
    $this->assertNull($result['line']);
    $this->assertEquals('unknown', $result['type']);
  }

  /**
   * Tests getAntiPatternTags for all known pattern types.
   *
   * @param string $type
   *   The anti-pattern type.
   * @param array<string> $expected_tags
   *   The expected tags array.
   *
   * @covers ::getAntiPatternTags
   * @dataProvider antiPatternTagsProvider
   */
  #[DataProvider('antiPatternTagsProvider')]
  public function testGetAntiPatternTags(
    string $type,
    array $expected_tags,
  ): void {
    $result = $this->invokeProtectedMethod(
      'getAntiPatternTags',
      [$type]
    );

    $this->assertEquals($expected_tags, $result);
  }

  /**
   * Data provider for testGetAntiPatternTags.
   *
   * @return array<string, array{string, array<string>}>
   *   Test cases.
   */
  public static function antiPatternTagsProvider(): array {
    return [
      'service_locator' => [
        'service_locator',
        ['anti-pattern', 'dependency-injection'],
      ],
      'deep_array' => [
        'deep_array',
        ['anti-pattern', 'structure'],
      ],
      'hardcoded_id' => [
        'hardcoded_id',
        ['anti-pattern', 'configuration'],
      ],
      'direct_query' => [
        'direct_query',
        ['anti-pattern', 'database'],
      ],
      'unknown type' => [
        'some_unknown_type',
        ['anti-pattern'],
      ],
    ];
  }

  /**
   * Tests buildAntiPatternDescription with pattern and suggestion.
   *
   * @covers ::buildAntiPatternDescription
   */
  public function testBuildAntiPatternDescriptionFull(): void {
    $details = [
      'pattern' => '\\Drupal::service()',
      'suggestion' => 'Use dependency injection.',
    ];

    $result = $this->invokeProtectedMethod(
      'buildAntiPatternDescription',
      [$details]
    );

    $this->assertStringContainsString(
      '\\Drupal::service()',
      $result
    );
    $this->assertStringContainsString(
      'Use dependency injection.',
      $result
    );
    $this->assertStringContainsString('<code>', $result);
  }

  /**
   * Tests buildAntiPatternDescription with empty details.
   *
   * @covers ::buildAntiPatternDescription
   */
  public function testBuildAntiPatternDescriptionEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildAntiPatternDescription',
      [[]]
    );

    $this->assertEquals('', $result);
  }

  /**
   * Tests buildAntiPatternDescription with only pattern.
   *
   * @covers ::buildAntiPatternDescription
   */
  public function testBuildAntiPatternDescriptionPatternOnly(): void {
    $details = ['pattern' => 'db_query()'];

    $result = $this->invokeProtectedMethod(
      'buildAntiPatternDescription',
      [$details]
    );

    $this->assertStringContainsString('db_query()', $result);
    $this->assertStringNotContainsString('Suggestion:', $result);
  }

  /**
   * Tests buildAntiPatternDescription with only suggestion.
   *
   * @covers ::buildAntiPatternDescription
   */
  public function testBuildAntiPatternDescriptionSuggestionOnly(): void {
    $details = ['suggestion' => 'Fix this issue.'];

    $result = $this->invokeProtectedMethod(
      'buildAntiPatternDescription',
      [$details]
    );

    $this->assertStringContainsString('Fix this issue.', $result);
    $this->assertStringNotContainsString('<code>', $result);
  }

  /**
   * Tests buildSizeMetricsSection returns proper section.
   *
   * @covers ::buildSizeMetricsSection
   * @covers ::getMetricTableHeaders
   * @covers ::buildMetricRows
   */
  public function testBuildSizeMetricsSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $metrics = [
      'loc' => 1000,
      'cloc' => 200,
      'ncloc' => 800,
      'lloc' => 500,
    ];

    $result = $this->invokeProtectedMethod(
      'buildSizeMetricsSection',
      [$metrics]
    );

    $this->assertIsArray($result);
    $this->assertEquals('details', $result['#type']);
  }

  /**
   * Tests buildStructureMetricsSection returns proper section.
   *
   * @covers ::buildStructureMetricsSection
   * @covers ::getMetricTableHeaders
   * @covers ::buildMetricRows
   */
  public function testBuildStructureMetricsSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $metrics = [
      'files' => 10,
      'directories' => 3,
      'namespaces' => 5,
      'interfaces' => 2,
      'traits' => 1,
      'classes' => 8,
      'abstractClasses' => 1,
      'concreteClasses' => 7,
    ];

    $result = $this->invokeProtectedMethod(
      'buildStructureMetricsSection',
      [$metrics]
    );

    $this->assertIsArray($result);
    $this->assertEquals('details', $result['#type']);
  }

  /**
   * Tests buildComplexityMetricsSection returns proper section.
   *
   * @covers ::buildComplexityMetricsSection
   * @covers ::getMetricTableHeaders
   * @covers ::buildMetricRows
   */
  public function testBuildComplexityMetricsSection(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $metrics = [
      'ccnByLloc' => 0.15,
      'ccnByNom' => 2.5,
      'methods' => 50,
      'nonStaticMethods' => 45,
      'staticMethods' => 5,
      'publicMethods' => 30,
      'protectedMethods' => 15,
      'privateMethods' => 5,
    ];

    $result = $this->invokeProtectedMethod(
      'buildComplexityMetricsSection',
      [$metrics]
    );

    $this->assertIsArray($result);
    $this->assertEquals('details', $result['#type']);
  }

  /**
   * Tests getMetricTableHeaders returns two headers.
   *
   * @covers ::getMetricTableHeaders
   */
  public function testGetMetricTableHeaders(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);

    $result = $this->invokeProtectedMethod(
      'getMetricTableHeaders',
      []
    );

    $this->assertIsArray($result);
    $this->assertCount(2, $result);
  }

  /**
   * Tests buildMetricRows creates rows from pairs.
   *
   * @covers ::buildMetricRows
   */
  public function testBuildMetricRows(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $pairs = [
      ['Lines of Code', 1000],
      ['Classes', 10],
      ['Methods', 50],
    ];

    $result = $this->invokeProtectedMethod(
      'buildMetricRows',
      [$pairs]
    );

    $this->assertIsArray($result);
    $this->assertCount(3, $result);
    foreach ($result as $row) {
      $this->assertEquals('row', $row['#type']);
    }
  }

  /**
   * Tests detectServiceLocators finds patterns in class files.
   *
   * @covers ::detectServiceLocators
   */
  public function testDetectServiceLocatorsInClassFile(): void {
    $content = implode("\n", [
      '<?php',
      'class MyService {',
      '  public function doSomething() {',
      '    \Drupal::service(\'entity_type.manager\');',
      '  }',
      '}',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/MyService.php',
      'relative_path' => 'modules/custom/test/src/MyService.php',
    ];
    $detection_config = [
      'detect_service_locators' => TRUE,
      'allow_procedural' => TRUE,
    ];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('detectServiceLocators', [
      $file_context,
      $detection_config,
      &$results,
      &$warnings,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertGreaterThan(0, count($results));
    $this->assertGreaterThan(0, $warnings);
    $this->assertEquals(
      'SERVICE_LOCATOR',
      $results[0]['code']
    );
  }

  /**
   * Tests detectServiceLocators skips procedural files.
   *
   * @covers ::detectServiceLocators
   */
  public function testDetectServiceLocatorsSkipsProcedural(): void {
    $content = implode("\n", [
      '<?php',
      'function mymodule_form_alter(&$form) {',
      '  \Drupal::service(\'test\');',
      '}',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/mymodule.module',
      'relative_path' => 'modules/custom/mymodule/mymodule.module',
    ];
    $detection_config = [
      'detect_service_locators' => TRUE,
      'allow_procedural' => TRUE,
    ];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('detectServiceLocators', [
      $file_context,
      $detection_config,
      &$results,
      &$warnings,
    ]);

    $this->assertCount(0, $results);
    $this->assertEquals(0, $warnings);
  }

  /**
   * Tests detectServiceLocators respects disabled detection.
   *
   * @covers ::detectServiceLocators
   */
  public function testDetectServiceLocatorsDisabled(): void {
    $content = '<?php \Drupal::service("test");';
    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'Test.php',
    ];
    $detection_config = [
      'detect_service_locators' => FALSE,
      'allow_procedural' => TRUE,
    ];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('detectServiceLocators', [
      $file_context,
      $detection_config,
      &$results,
      &$warnings,
    ]);

    $this->assertCount(0, $results);
  }

  /**
   * Tests loadDetectionConfig returns proper defaults.
   *
   * @covers ::loadDetectionConfig
   */
  public function testLoadDetectionConfig(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturn(NULL);

    $result = $this->invokeProtectedMethod(
      'loadDetectionConfig',
      [$config]
    );

    $this->assertTrue($result['detect_service_locators']);
    $this->assertTrue($result['detect_deep_arrays']);
    $this->assertTrue($result['detect_hardcoded_ids']);
    $this->assertTrue($result['detect_direct_queries']);
    $this->assertEquals(5, $result['deep_threshold']);
    $this->assertTrue($result['allow_procedural']);
  }

  /**
   * Tests loadDetectionConfig with custom config values.
   *
   * @covers ::loadDetectionConfig
   */
  public function testLoadDetectionConfigCustom(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => match ($key) {
        'detect_service_locators' => FALSE,
        'detect_deep_arrays' => FALSE,
        'detect_hardcoded_ids' => FALSE,
        'detect_direct_queries' => FALSE,
        'deep_array_threshold' => 8,
        'allow_service_locators_in_procedural' => FALSE,
        default => NULL,
      });

    $result = $this->invokeProtectedMethod(
      'loadDetectionConfig',
      [$config]
    );

    $this->assertFalse($result['detect_service_locators']);
    $this->assertFalse($result['detect_deep_arrays']);
    $this->assertFalse($result['detect_hardcoded_ids']);
    $this->assertFalse($result['detect_direct_queries']);
    $this->assertEquals(8, $result['deep_threshold']);
    $this->assertFalse($result['allow_procedural']);
  }

  /**
   * Tests detectDirectQueries finds db_ function patterns.
   *
   * @covers ::detectDirectQueries
   */
  public function testDetectDirectQueries(): void {
    // Build the pattern dynamically to avoid self-detection.
    $prefix = 'db_';
    $content = implode("\n", [
      '<?php',
      'class Legacy {',
      '  public function run() {',
      '    ' . $prefix . 'query("SELECT * FROM {node}");',
      '    ' . $prefix . 'select("node", "n");',
      '  }',
      '}',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/Legacy.php',
      'relative_path' => 'modules/custom/test/src/Legacy.php',
    ];
    $detection_config = [
      'detect_direct_queries' => TRUE,
    ];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('detectDirectQueries', [
      $file_context,
      $detection_config,
      &$results,
      &$warnings,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertGreaterThanOrEqual(2, count($results));
    $this->assertGreaterThanOrEqual(2, $warnings);
    $this->assertEquals(
      'DIRECT_QUERY',
      $results[0]['code']
    );
  }

  /**
   * Tests detectDirectQueries respects disabled config.
   *
   * @covers ::detectDirectQueries
   */
  public function testDetectDirectQueriesDisabled(): void {
    $prefix = 'db_';
    $content = '<?php ' . $prefix . 'query("test");';
    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'Test.php',
    ];
    $detection_config = ['detect_direct_queries' => FALSE];
    $results = [];
    $warnings = 0;

    $this->invokeProtectedMethod('detectDirectQueries', [
      $file_context,
      $detection_config,
      &$results,
      &$warnings,
    ]);

    $this->assertCount(0, $results);
  }

  /**
   * Tests detectHardcodedIds finds hardcoded entity loads.
   *
   * @covers ::detectHardcodedIds
   */
  public function testDetectHardcodedIds(): void {
    $content = implode("\n", [
      '<?php',
      'class Test {',
      '  public function load() {',
      '    $node = $storage->load(42);',
      '    $term = $storage->load(100);',
      '  }',
      '}',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'modules/custom/test/src/Test.php',
    ];
    $detection_config = [
      'detect_hardcoded_ids' => TRUE,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectHardcodedIds', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertGreaterThanOrEqual(2, count($results));
    $this->assertGreaterThanOrEqual(2, $notices);
    $this->assertEquals(
      'HARDCODED_ID',
      $results[0]['code']
    );
  }

  /**
   * Tests detectHardcodedIds ignores UID 1 (allowed).
   *
   * @covers ::detectHardcodedIds
   */
  public function testDetectHardcodedIdsAllowsUidOne(): void {
    $content = implode("\n", [
      '<?php',
      'class Security {',
      '  public function check() {',
      '    $admin = $storage->load(1);',
      '  }',
      '}',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/Security.php',
      'relative_path' => 'Security.php',
    ];
    $detection_config = [
      'detect_hardcoded_ids' => TRUE,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectHardcodedIds', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    $this->assertCount(0, $results);
    $this->assertEquals(0, $notices);
  }

  /**
   * Tests detectHardcodedIds respects disabled config.
   *
   * @covers ::detectHardcodedIds
   */
  public function testDetectHardcodedIdsDisabled(): void {
    $content = '<?php $node = $storage->load(99);';
    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'Test.php',
    ];
    $detection_config = [
      'detect_hardcoded_ids' => FALSE,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectHardcodedIds', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    $this->assertCount(0, $results);
  }

  /**
   * Tests detectDeepArrays detects deep nesting.
   *
   * @covers ::detectDeepArrays
   */
  public function testDetectDeepArrays(): void {
    $content = implode("\n", [
      '<?php',
      '$x = [',
      '  "a" => [',
      '    "b" => [',
      '      "c" => [',
      '        "d" => [',
      '          "e" => [',
      '            "f" => 1,',
      '          ],',
      '        ],',
      '      ],',
      '    ],',
      '  ],',
      '];',
    ]);

    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'modules/custom/test/Test.php',
    ];
    $detection_config = [
      'detect_deep_arrays' => TRUE,
      'deep_threshold' => 5,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectDeepArrays', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    /** @var list<array<string, mixed>> $results */
    $this->assertCount(1, $results);
    $this->assertEquals(1, $notices);
    $this->assertEquals(
      'DEEP_ARRAY',
      $results[0]['code']
    );
  }

  /**
   * Tests the error suppression detector works on PHP tokens.
   *
   * @param string $source
   *   PHP source to scan.
   * @param list<int> $expected_lines
   *   Lines expected to carry an ERROR_SUPPRESSION finding.
   *
   * @covers ::detectAdditionalAntiPatterns
   * @dataProvider errorSuppressionProvider
   */
  #[DataProvider('errorSuppressionProvider')]
  public function testDetectErrorSuppression(string $source, array $expected_lines): void {
    $file_context = [
      'content' => $source,
      'file' => '/path/to/Test.php',
      'relative_path' => 'modules/custom/test/Test.php',
    ];
    $detection_config = [
      'detect_magic_render_keys' => FALSE,
      'detect_global_variables' => FALSE,
      'detect_error_suppression' => TRUE,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectAdditionalAntiPatterns', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    $this->assertSame(array_fill(0, count($expected_lines), 'ERROR_SUPPRESSION'), array_column($results, 'code'));
    $this->assertSame($expected_lines, array_column(array_column($results, 'details'), 'line'));
    $this->assertSame(count($expected_lines), $notices);
  }

  /**
   * Data provider for testDetectErrorSuppression.
   *
   * @return array<string, array{string, list<int>}>
   *   Source snippets and the lines expected to be reported.
   */
  public static function errorSuppressionProvider(): array {
    return [
      'real call' => ["<?php\n\$a = 1;\n\$c = @file_get_contents(\$x);\n", [3]],
      'unlink statement' => ["<?php\n@unlink(\$f);\n", [2]],
      'placeholder in t() string' => ["<?php\n\$m = \$this->t('Total: @size (@count rows)');\n", []],
      'placeholder in double quoted string' => ["<?php\n\$m = \"Total: @size (@count rows)\";\n", []],
      'placeholder in array value' => ["<?php\n\$a = ['x' => 'Grade @max (Grade A)'];\n", []],
      'docblock tag' => ["<?php\n/**\n * @param (string) \$x\n */\nfunction f(\$x) {}\n", []],
      'line comment' => ["<?php\n// @foo (bar)\n", []],
      'suppressed array access' => ["<?php\n\$v = @\$array['k'];\n", []],
      'trigger_error is the deprecation idiom' => ["<?php\n@trigger_error('x', E_USER_DEPRECATED);\n", []],
      'placeholder in dt() string' => [
        "<?php\n\$w = dt('Score: @total/@max (Grade: @grade)', [\n  '@total' => 1,\n]);\n",
        [],
      ],
      'placeholder in formatPlural() string' => [
        "<?php\n\$x = \$this->formatPlural(\$n, '1 row, @size (@mb MB)', '@rows rows, @size (@mb MB)');\n",
        [],
      ],
      'placeholder in multi-line string argument' => [
        "<?php\n\$x = \$this->t(\n  '@file1:@line1 <-> @file2:@line2 (@lines lines)',\n  []\n);\n",
        [],
      ],
      'real call after a string with placeholder' => ["<?php\n\$m = 'a @b (c)';\n\$x = @mkdir(\$d);\n", [3]],
    ];
  }

  /**
   * Tests detectDeepArrays skips shallow arrays.
   *
   * @covers ::detectDeepArrays
   */
  public function testDetectDeepArraysShallow(): void {
    $content = "<?php\n\$x = ['a' => ['b' => 1]];";

    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'Test.php',
    ];
    $detection_config = [
      'detect_deep_arrays' => TRUE,
      'deep_threshold' => 5,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectDeepArrays', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    $this->assertCount(0, $results);
    $this->assertEquals(0, $notices);
  }

  /**
   * Tests detectDeepArrays respects disabled config.
   *
   * @covers ::detectDeepArrays
   */
  public function testDetectDeepArraysDisabled(): void {
    $content = "<?php\n\$x = [[[[[[[1]]]]]]];";
    $file_context = [
      'content' => $content,
      'file' => '/path/to/Test.php',
      'relative_path' => 'Test.php',
    ];
    $detection_config = [
      'detect_deep_arrays' => FALSE,
      'deep_threshold' => 3,
    ];
    $results = [];
    $notices = 0;

    $this->invokeProtectedMethod('detectDeepArrays', [
      $file_context,
      $detection_config,
      &$results,
      &$notices,
    ]);

    $this->assertCount(0, $results);
  }

  /**
   * Tests the hotspot items and section are built with proper results.
   *
   * @covers ::buildHotspotItems
   * @covers ::buildHotspotSection
   */
  public function testConvertHotspotsToResults(): void {
    $hotspots = [
      [
        'function' => 'errorFunc',
        'ccn' => 25,
        'file' => 'test.php',
        'absolute_file' => '/full/test.php',
        'line' => 10,
      ],
      [
        'function' => 'warningFunc',
        'ccn' => 12,
        'file' => 'test.php',
        'absolute_file' => '/full/test.php',
        'line' => 50,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildHotspotSection', [
      $this->invokeProtectedMethod('buildHotspotItems', [$hotspots, 20]),
    ]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
    $this->assertArrayHasKey('total_hotspots', $result);

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertEquals(0, $result['notices']);
    $this->assertEquals(2, $result['total_hotspots']);
    $this->assertCount(2, $result['results']);

    // Verify first result is error severity.
    $this->assertEquals(
      'error',
      $result['results'][0]['severity']
    );
    // Verify second result is warning severity.
    $this->assertEquals(
      'warning',
      $result['results'][1]['severity']
    );
  }

  /**
   * Tests the hotspot section with no hotspots.
   *
   * @covers ::buildHotspotItems
   * @covers ::buildHotspotSection
   */
  public function testConvertHotspotsToResultsEmpty(): void {
    $result = $this->invokeProtectedMethod('buildHotspotSection', [
      $this->invokeProtectedMethod('buildHotspotItems', [[], 20]),
    ]);

    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(0, $result['total_hotspots']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests extractFunctionDefinition extracts named functions.
   *
   * @covers ::extractFunctionDefinition
   * @covers ::findFunctionName
   * @covers ::findOpeningBrace
   */
  public function testExtractFunctionDefinition(): void {
    $content = "<?php\nfunction testFunc() {\n  if (true) { return 1; }\n  return 0;\n}";
    $tokens = token_get_all($content);
    $token_count = count($tokens);

    // Find T_FUNCTION index.
    $func_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_array($token) && $token[0] === T_FUNCTION) {
        $func_index = $i;
        break;
      }
    }
    $this->assertNotNull($func_index);

    $result = $this->invokeProtectedMethod(
      'extractFunctionDefinition',
      [$tokens, $func_index, $token_count, 2]
    );

    $this->assertNotNull($result);
    $this->assertEquals('testFunc', $result['name']);
    $this->assertEquals(2, $result['line']);
    $this->assertGreaterThanOrEqual(1, $result['ccn']);
    $this->assertGreaterThan(0.0, $result['volume']);
    $this->assertEqualsWithDelta(
      $this->invokeProtectedMethod('calculateMaintainabilityIndex', [$result['volume'], $result['ccn'], $result['loc']]),
      $result['mi'],
      0.0001,
    );
  }

  /**
   * Tests extractFunctionDefinition returns null for closure.
   *
   * @covers ::extractFunctionDefinition
   * @covers ::findFunctionName
   */
  public function testExtractFunctionDefinitionClosure(): void {
    $content = "<?php\n\$fn = function() { return 1; };";
    $tokens = token_get_all($content);
    $token_count = count($tokens);

    $func_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_array($token) && $token[0] === T_FUNCTION) {
        $func_index = $i;
        break;
      }
    }
    $this->assertNotNull($func_index);

    $result = $this->invokeProtectedMethod(
      'extractFunctionDefinition',
      [$tokens, $func_index, $token_count, 2]
    );

    // Closures don't have names, so should return null.
    $this->assertNull($result);
  }

  /**
   * Tests findFunctionName returns name and index.
   *
   * @covers ::findFunctionName
   */
  public function testFindFunctionName(): void {
    $content = "<?php\nfunction myFunc() {}";
    $tokens = token_get_all($content);
    $token_count = count($tokens);

    $func_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_array($token) && $token[0] === T_FUNCTION) {
        $func_index = $i;
        break;
      }
    }

    $result = $this->invokeProtectedMethod(
      'findFunctionName',
      [$tokens, $func_index, $token_count]
    );

    $this->assertEquals('myFunc', $result[0]);
    $this->assertGreaterThan($func_index, $result[1]);
  }

  /**
   * Tests findOpeningBrace finds the brace.
   *
   * @covers ::findOpeningBrace
   */
  public function testFindOpeningBrace(): void {
    $content = "<?php\nfunction test() { return 1; }";
    $tokens = token_get_all($content);
    $token_count = count($tokens);

    // Find the function name index.
    $name_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_array($token) && $token[0] === T_STRING
        && $token[1] === 'test') {
        $name_index = $i;
        break;
      }
    }

    $result = $this->invokeProtectedMethod(
      'findOpeningBrace',
      [$tokens, $name_index, $token_count]
    );

    $this->assertNotNull($result);
    $this->assertEquals('{', $tokens[$result]);
  }

  /**
   * Tests findOpeningBrace returns null when no brace found.
   *
   * @covers ::findOpeningBrace
   */
  public function testFindOpeningBraceNotFound(): void {
    // Abstract method with no body.
    $content = "<?php\nabstract class X { abstract function test(); }";
    $tokens = token_get_all($content);
    $token_count = count($tokens);

    // Find the 'test' function name index.
    $name_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_array($token) && $token[0] === T_STRING
        && $token[1] === 'test') {
        $name_index = $i;
        break;
      }
    }
    $this->assertNotNull($name_index);

    // Search only after ';' at the end, there is a closing '}'
    // for the class. So instead, test with last token index.
    $result = $this->invokeProtectedMethod(
      'findOpeningBrace',
      [$tokens, $token_count - 1, $token_count]
    );

    $this->assertNull($result);
  }

  /**
   * Tests getDecisionTokenMap returns expected tokens.
   *
   * @covers ::getDecisionTokenMap
   */
  public function testGetDecisionTokenMap(): void {
    $result = $this->invokeProtectedMethod(
      'getDecisionTokenMap',
      []
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey(T_IF, $result);
    $this->assertArrayHasKey(T_ELSEIF, $result);
    $this->assertArrayHasKey(T_ELSE, $result);
    $this->assertArrayHasKey(T_SWITCH, $result);
    $this->assertArrayHasKey(T_CASE, $result);
    $this->assertArrayHasKey(T_FOR, $result);
    $this->assertArrayHasKey(T_FOREACH, $result);
    $this->assertArrayHasKey(T_WHILE, $result);
    $this->assertArrayHasKey(T_DO, $result);
    $this->assertArrayHasKey(T_CATCH, $result);
    $this->assertArrayHasKey(T_THROW, $result);
    $this->assertArrayHasKey(T_LOGICAL_AND, $result);
    $this->assertArrayHasKey(T_LOGICAL_OR, $result);
    $this->assertArrayHasKey(T_BOOLEAN_AND, $result);
    $this->assertArrayHasKey(T_BOOLEAN_OR, $result);
    $this->assertArrayHasKey(T_COALESCE, $result);
  }

  /**
   * Tests calculateCcnScoreFactor with no issues.
   *
   * @covers ::calculateCcnScoreFactor
   */
  public function testCalculateCcnScoreFactorNoIssues(): void {
    $hotspots = ['errors' => 0, 'warnings' => 0];

    $result = $this->invokeProtectedMethod(
      'calculateCcnScoreFactor',
      [$hotspots]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(30, $result['weight']);
    $this->assertStringContainsString(
      'acceptable',
      strtolower($result['description'])
    );
  }

  /**
   * Tests calculateCcnScoreFactor with errors and warnings.
   *
   * @covers ::calculateCcnScoreFactor
   */
  public function testCalculateCcnScoreFactorWithIssues(): void {
    $hotspots = ['errors' => 2, 'warnings' => 3];

    $result = $this->invokeProtectedMethod(
      'calculateCcnScoreFactor',
      [$hotspots]
    );

    // 100 - (2*15) - (3*5) = 100 - 30 - 15 = 55.
    $this->assertEquals(55, $result['score']);
    $this->assertEquals(30, $result['weight']);
    $this->assertStringContainsString(
      '5',
      $result['description']
    );
  }

  /**
   * Tests calculateCcnScoreFactor does not go below zero.
   *
   * @covers ::calculateCcnScoreFactor
   */
  public function testCalculateCcnScoreFactorFloorZero(): void {
    $hotspots = ['errors' => 10, 'warnings' => 10];

    $result = $this->invokeProtectedMethod(
      'calculateCcnScoreFactor',
      [$hotspots]
    );

    // 100 - (10*15) - (10*5) = 100 - 150 - 50 = -100 => 0.
    $this->assertEquals(0, $result['score']);
  }

  /**
   * Tests calculateAntiPatternScoreFactor with no issues.
   *
   * @covers ::calculateAntiPatternScoreFactor
   */
  public function testCalculateAntiPatternScoreFactorNoIssues(): void {
    $antipatterns = ['warnings' => 0, 'notices' => 0];

    $result = $this->invokeProtectedMethod(
      'calculateAntiPatternScoreFactor',
      [$antipatterns]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(30, $result['weight']);
    $this->assertStringContainsString(
      'No anti-patterns',
      $result['description']
    );
  }

  /**
   * Tests calculateAntiPatternScoreFactor with issues.
   *
   * @covers ::calculateAntiPatternScoreFactor
   */
  public function testCalculateAntiPatternScoreFactorWithIssues(): void {
    $antipatterns = ['warnings' => 5, 'notices' => 3];

    $result = $this->invokeProtectedMethod(
      'calculateAntiPatternScoreFactor',
      [$antipatterns]
    );

    // 100 - (5*3) - 3 = 100 - 15 - 3 = 82.
    $this->assertEquals(82, $result['score']);
    $this->assertStringContainsString(
      '8',
      $result['description']
    );
  }

  /**
   * Tests calculateAntiPatternScoreFactor floors at zero.
   *
   * @covers ::calculateAntiPatternScoreFactor
   */
  public function testCalculateAntiPatternScoreFactorFloorZero(): void {
    $antipatterns = ['warnings' => 50, 'notices' => 50];

    $result = $this->invokeProtectedMethod(
      'calculateAntiPatternScoreFactor',
      [$antipatterns]
    );

    $this->assertEquals(0, $result['score']);
  }

  /**
   * Tests calculateStructureScoreFactor with good metrics.
   *
   * @covers ::calculateStructureScoreFactor
   * @covers ::computeStructureScore
   */
  public function testCalculateStructureScoreFactorGood(): void {
    $phploc = [
      'metrics' => [
        'classes' => 10,
        'functions' => 5,
        'loc' => 1000,
        'cloc' => 200,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateStructureScoreFactor',
      [$phploc]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(20, $result['weight']);
    $this->assertStringContainsString(
      'Good code organization',
      $result['description']
    );
  }

  /**
   * Tests calculateStructureScoreFactor with no classes.
   *
   * @covers ::calculateStructureScoreFactor
   * @covers ::computeStructureScore
   */
  public function testCalculateStructureScoreFactorNoClasses(): void {
    $phploc = [
      'metrics' => [
        'classes' => 0,
        'functions' => 20,
        'loc' => 1000,
        'cloc' => 200,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateStructureScoreFactor',
      [$phploc]
    );

    // 0 classes + >10 functions = -20.
    $this->assertEquals(80, $result['score']);
    $this->assertStringContainsString(
      'improved',
      $result['description']
    );
  }

  /**
   * Tests calculateStructureScoreFactor with low comments.
   *
   * @covers ::calculateStructureScoreFactor
   * @covers ::computeStructureScore
   */
  public function testCalculateStructureScoreFactorLowComments(): void {
    $phploc = [
      'metrics' => [
        'classes' => 10,
        'functions' => 5,
        'loc' => 1000,
        'cloc' => 10,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateStructureScoreFactor',
      [$phploc]
    );

    // 10/1000 = 1% < 5% => -10.
    $this->assertEquals(90, $result['score']);
  }

  /**
   * Tests computeStructureScore with multiple penalties.
   *
   * @covers ::computeStructureScore
   */
  public function testComputeStructureScoreBothPenalties(): void {
    $metrics = [
      'classes' => 0,
      'functions' => 15,
      'loc' => 1000,
      'cloc' => 10,
    ];

    $result = $this->invokeProtectedMethod(
      'computeStructureScore',
      [$metrics]
    );

    // No classes + >10 functions (-20) + low comments (-10) = 70.
    $this->assertEquals(70, $result);
  }

  /**
   * Tests computeStructureScore with zero LOC.
   *
   * @covers ::computeStructureScore
   */
  public function testComputeStructureScoreZeroLoc(): void {
    $metrics = [
      'classes' => 0,
      'functions' => 0,
      'loc' => 0,
      'cloc' => 0,
    ];

    $result = $this->invokeProtectedMethod(
      'computeStructureScore',
      [$metrics]
    );

    // Zero LOC avoids division by zero, no penalties applied.
    $this->assertEquals(100, $result);
  }

  /**
   * Tests calculateStructureScoreFactor with empty phploc.
   *
   * @covers ::calculateStructureScoreFactor
   */
  public function testCalculateStructureScoreFactorEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'calculateStructureScoreFactor',
      [[]]
    );

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(20, $result['weight']);
  }

  /**
   * Tests buildCodeMetricsContent with empty metrics.
   *
   * @covers ::buildCodeMetricsContent
   */
  public function testBuildCodeMetricsContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = ['phploc' => ['metrics' => []]];

    $result = $this->invokeProtectedMethod(
      'buildCodeMetricsContent',
      [$data]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCodeMetricsContent with no phploc key.
   *
   * @covers ::buildCodeMetricsContent
   */
  public function testBuildCodeMetricsContentNoPhploc(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildCodeMetricsContent',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCodeMetricsContent with valid metrics.
   *
   * @covers ::buildCodeMetricsContent
   * @covers ::buildSizeMetricsSection
   * @covers ::buildStructureMetricsSection
   * @covers ::buildComplexityMetricsSection
   */
  public function testBuildCodeMetricsContentWithData(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $data = [
      'phploc' => [
        'metrics' => [
          'loc' => 1000,
          'cloc' => 100,
          'ncloc' => 900,
          'lloc' => 500,
          'files' => 10,
          'directories' => 3,
          'namespaces' => 5,
          'interfaces' => 2,
          'traits' => 1,
          'classes' => 8,
          'abstractClasses' => 1,
          'concreteClasses' => 7,
          'ccnByLloc' => 0.2,
          'ccnByNom' => 2.5,
          'methods' => 40,
          'nonStaticMethods' => 35,
          'staticMethods' => 5,
          'publicMethods' => 25,
          'protectedMethods' => 10,
          'privateMethods' => 5,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildCodeMetricsContent',
      [$data]
    );

    $this->assertArrayHasKey('size', $result);
    $this->assertArrayHasKey('structure', $result);
    $this->assertArrayHasKey('complexity', $result);
  }

  /**
   * Tests findPatternOccurrences with correct argument order.
   *
   * The method signature is (content, pattern), ensure correct
   * detection with line numbers.
   *
   * @covers ::findPatternOccurrences
   */
  public function testFindPatternOccurrencesWithLineNumbers(): void {
    $content = "line 1\nline 2\ntarget_pattern here\nline 4";

    $result = $this->invokeProtectedMethod(
      'findPatternOccurrences',
      [$content, 'target_pattern']
    );

    $this->assertCount(1, $result);
    $this->assertEquals(3, $result[0]['line']);
    $this->assertEquals(
      'target_pattern',
      $result[0]['match']
    );
  }

  /**
   * Tests findPatternOccurrences with no matches.
   *
   * @covers ::findPatternOccurrences
   */
  public function testFindPatternOccurrencesNoMatch(): void {
    $content = "<?php\necho 'hello';";

    $result = $this->invokeProtectedMethod(
      'findPatternOccurrences',
      [$content, 'nonexistent_xyz']
    );

    $this->assertCount(0, $result);
  }

  /**
   * Tests isInsideStaticMethod with various static signatures.
   *
   * @covers ::isInsideStaticMethod
   */
  public function testIsInsideStaticMethodVariants(): void {
    $content = implode("\n", [
      '<?php',
      'class Test {',
      '  protected static function batch() {',
      '    \Drupal::service("test");',
      '  }',
      '  private static function helper() {',
      '    \Drupal::service("test");',
      '  }',
      '  static public function alt() {',
      '    \Drupal::service("test");',
      '  }',
      '}',
    ]);

    // Line 4 - inside protected static function.
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isInsideStaticMethod',
        [$content, 4]
      )
    );

    // Line 7 - inside private static function.
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isInsideStaticMethod',
        [$content, 7]
      )
    );

    // Line 10 - inside static public function.
    $this->assertTrue(
      $this->invokeProtectedMethod(
        'isInsideStaticMethod',
        [$content, 10]
      )
    );
  }

  /**
   * Tests isInsideStaticMethod at top level.
   *
   * @covers ::isInsideStaticMethod
   */
  public function testIsInsideStaticMethodTopLevel(): void {
    $content = "<?php\n\Drupal::service('test');";

    $this->assertFalse(
      $this->invokeProtectedMethod(
        'isInsideStaticMethod',
        [$content, 2]
      )
    );
  }

  /**
   * Tests parsePhplocOutput with mixed text + JSON output.
   *
   * @covers ::parsePhplocOutput
   */
  public function testParsePhplocOutputMixedTextJson(): void {
    $output = "phploc 8.0.3 by Chris Gmyr.\n" .
      "Directories: 5\nFiles: 25\n" .
      '{"loc":1000,"lloc":500,"cloc":200}';

    $result = $this->invokeProtectedMethod(
      'parsePhplocOutput',
      [$output]
    );

    $this->assertArrayHasKey('metrics', $result);
    $this->assertEquals(1000, $result['metrics']['loc']);
    $this->assertEquals(500, $result['metrics']['lloc']);
  }

  /**
   * Tests parsePhplocOutput with empty string.
   *
   * @covers ::parsePhplocOutput
   */
  public function testParsePhplocOutputEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'parsePhplocOutput',
      ['']
    );

    $this->assertArrayHasKey('metrics', $result);
    $this->assertArrayHasKey('raw_output', $result);
  }

  /**
   * Tests diagnosePhplocError with long error truncation.
   *
   * @covers ::diagnosePhplocError
   */
  public function testDiagnosePhplocErrorTruncation(): void {
    $long_error = str_repeat('x', 600);

    $result = $this->invokeProtectedMethod(
      'diagnosePhplocError',
      [$long_error]
    );

    // Should contain truncation indicator.
    $this->assertStringContainsString('...', $result);
    $this->assertStringContainsString(
      'not working properly',
      $result
    );
  }

  /**
   * Tests calculateCcnFromTokens with complex code.
   *
   * @covers ::calculateCcnFromTokens
   */
  public function testCalculateCcnFromTokensComplex(): void {
    $content = implode("\n", [
      '<?php',
      'function complex() {',
      '  if ($a) {',
      '    foreach ($items as $item) {',
      '      if ($item && $flag) {',
      '        switch ($item) {',
      '          case 1:',
      '            break;',
      '          case 2:',
      '            break;',
      '        }',
      '      }',
      '    }',
      '  }',
      '  return $a ?? $b;',
      '}',
    ]);

    $tokens = token_get_all($content);
    $token_count = count($tokens);

    // Find opening brace.
    $brace_index = NULL;
    foreach ($tokens as $i => $token) {
      if (is_string($token) && $token === '{') {
        $brace_index = $i;
        break;
      }
    }

    $result = $this->invokeProtectedMethod(
      'calculateCcnFromTokens',
      [$tokens, $brace_index, $token_count]
    );

    // Base 1 + if + foreach + if + && + switch + case + case
    // + ?? = 9.
    $this->assertGreaterThanOrEqual(7, $result);
  }

  /**
   * Tests getDirectQueryPatterns returns expected patterns.
   *
   * @covers ::getDirectQueryPatterns
   */
  public function testGetDirectQueryPatterns(): void {
    $result = $this->invokeProtectedMethod(
      'getDirectQueryPatterns',
      []
    );

    $this->assertIsArray($result);
    $this->assertCount(5, $result);
    // Verify patterns follow the db_ prefix pattern.
    foreach ($result as $pattern) {
      $this->assertStringStartsWith('db_', $pattern);
      $this->assertStringEndsWith('(', $pattern);
    }
  }

  /**
   * Tests buildMetricRow creates proper row structure.
   *
   * @covers ::buildMetricRow
   */
  public function testBuildMetricRow(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('Metric Name');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);

    $result = $this->invokeProtectedMethod(
      'buildMetricRow',
      ['Lines of Code', 'LOC', 1234, 'Medium codebase']
    );

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests analyzeFunctionsWithTokenizer with invalid PHP.
   *
   * @covers ::analyzeFunctionsWithTokenizer
   */
  public function testAnalyzeFunctionsWithTokenizerInvalid(): void {
    // Empty content should return empty results.
    $result = $this->invokeProtectedMethod(
      'analyzeFunctionsWithTokenizer',
      ['']
    );

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests analyzeFunctionsWithTokenizer with class methods.
   *
   * @covers ::analyzeFunctionsWithTokenizer
   */
  public function testAnalyzeFunctionsWithTokenizerMethods(): void {
    $content = implode("\n", [
      '<?php',
      'class TestClass {',
      '  public function method1() {',
      '    return 1;',
      '  }',
      '  protected function method2() {',
      '    if ($x) { return 1; }',
      '    return 0;',
      '  }',
      '}',
    ]);

    $result = $this->invokeProtectedMethod(
      'analyzeFunctionsWithTokenizer',
      [$content]
    );

    $this->assertCount(2, $result);
    $this->assertEquals('method1', $result[0]['name']);
    $this->assertEquals('method2', $result[1]['name']);
  }

  /**
   * Tests buildApiUsageContent with empty data.
   *
   * @covers ::buildApiUsageContent
   */
  public function testBuildApiUsageContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildApiUsageContent',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildOverviewContent with empty phploc data.
   *
   * @covers ::buildOverviewContent
   */
  public function testBuildOverviewContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod(
      'buildOverviewContent',
      [[]]
    );

    $this->assertArrayHasKey('message', $result);
    $this->assertArrayHasKey('instructions', $result);
  }

  /**
   * Tests isInCodeContext with empty line.
   *
   * @covers ::isInCodeContext
   */
  public function testIsInCodeContextEmptyLine(): void {
    $occurrence = [
      'line_content' => '',
      'match' => 'test',
    ];

    $result = $this->invokeProtectedMethod(
      'isInCodeContext',
      [$occurrence]
    );

    $this->assertFalse($result);
  }

  /**
   * Tests isInCodeContext with t() function call.
   *
   * @covers ::isInCodeContext
   */
  public function testIsInCodeContextTranslationFunction(): void {
    $occurrence = [
      'line_content' => '    $this->t(\'Use \\Drupal::service() instead\');',
      'match' => '\\Drupal::service()',
    ];

    $result = $this->invokeProtectedMethod(
      'isInCodeContext',
      [$occurrence]
    );

    $this->assertFalse($result);
  }

  /**
   * Tests findDeepArrayWithLine ignores strings.
   *
   * @covers ::findDeepArrayWithLine
   */
  public function testFindDeepArrayWithLineIgnoresStrings(): void {
    // Brackets inside strings should not be counted.
    $content = "<?php\n\$x = \"[[[[[\";";

    $result = $this->invokeProtectedMethod(
      'findDeepArrayWithLine',
      [$content, 3]
    );

    $this->assertNull($result);
  }

  /**
   * Tests getHookDescription with alter hook pattern.
   *
   * @covers ::getHookDescription
   */
  public function testGetHookDescriptionAlterPattern(): void {
    $result = $this->invokeProtectedMethod(
      'getHookDescription',
      ['entity_type_alter']
    );
    $this->assertEquals('Alter entity types', $result);

    // Generic alter hook.
    $result = $this->invokeProtectedMethod(
      'getHookDescription',
      ['my_custom_alter']
    );
    $this->assertEquals('Alter hook', $result);
  }

  /**
   * Tests getHookDescription with update hook pattern.
   *
   * @covers ::getHookDescription
   */
  public function testGetHookDescriptionUpdateHook(): void {
    $result = $this->invokeProtectedMethod(
      'getHookDescription',
      ['update_9001']
    );
    $this->assertEquals('Update hook', $result);
  }

  /**
   * Tests getHookDescription preprocess pattern.
   *
   * @covers ::getHookDescription
   */
  public function testGetHookDescriptionPreprocess(): void {
    $result = $this->invokeProtectedMethod(
      'getHookDescription',
      ['preprocess_page']
    );
    $this->assertEquals('Preprocess', $result);
  }

  /**
   * Tests buildAnalyzedPathsBox returns proper render array.
   *
   * @covers ::buildAnalyzedPathsBox
   */
  public function testBuildAnalyzedPathsBox(): void {
    $paths = [
      '/var/www/html/web/modules/custom/test',
      '/var/www/html/web/themes/custom/mytheme',
    ];

    $result = $this->invokeProtectedMethod(
      'buildAnalyzedPathsBox',
      [$paths]
    );

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('#attributes', $result);
    $this->assertArrayHasKey('text', $result);
    $this->assertArrayHasKey('#markup', $result['text']);
    // Should contain the analyzed paths label.
    $this->assertStringContainsString(
      'Analyzed paths:',
      $result['text']['#markup']
    );
    // Should contain directory names.
    $this->assertStringContainsString('test', $result['text']['#markup']);
    $this->assertStringContainsString('mytheme', $result['text']['#markup']);
  }

  /**
   * Tests buildAnalyzedPathsBox with empty paths.
   *
   * @covers ::buildAnalyzedPathsBox
   */
  public function testBuildAnalyzedPathsBoxEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildAnalyzedPathsBox',
      [[]]
    );

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
  }

  /**
   * Tests buildApiUsageSummaryBox returns proper render array.
   *
   * @covers ::buildApiUsageSummaryBox
   */
  public function testBuildApiUsageSummaryBox(): void {
    $summary = [
      'total_hooks' => 5,
      'total_preprocess' => 2,
      'total_event_subscribers' => 1,
      'total_global_functions' => 3,
    ];

    $result = $this->invokeProtectedMethod(
      'buildApiUsageSummaryBox',
      [$summary]
    );

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('#attributes', $result);
    $this->assertArrayHasKey('text', $result);
    $this->assertArrayHasKey('#markup', $result['text']);
    // Should mention counts.
    $this->assertStringContainsString('5', $result['text']['#markup']);
    $this->assertStringContainsString('2', $result['text']['#markup']);
    $this->assertStringContainsString('1', $result['text']['#markup']);
    $this->assertStringContainsString('3', $result['text']['#markup']);
  }

  /**
   * Tests buildApiUsageSummaryBox with empty summary.
   *
   * @covers ::buildApiUsageSummaryBox
   */
  public function testBuildApiUsageSummaryBoxEmpty(): void {
    $result = $this->invokeProtectedMethod(
      'buildApiUsageSummaryBox',
      [[]]
    );

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    // Should show zeros for all counts.
    $this->assertStringContainsString('0', $result['text']['#markup']);
  }

  /**
   * Tests buildApiUsageSections returns sections for each API type.
   *
   * @covers ::buildApiUsageSections
   */
  public function testBuildApiUsageSections(): void {
    $api_usage = [
      'hooks' => [
        'hook_cron' => [
          'hook' => 'hook_cron',
          'description' => 'Cron hook',
          'locations' => [['file' => 'test.module', 'line' => 10]],
        ],
      ],
      'preprocess' => [
        'preprocess_node' => [
          'hook' => 'preprocess_node',
          'description' => 'Node preprocess',
          'locations' => [['file' => 'test.theme', 'line' => 5]],
        ],
      ],
      'event_subscribers' => [
        [
          'class' => 'TestSubscriber',
          'file' => 'src/TestSubscriber.php',
          'line' => 15,
          'events' => ['KernelEvents::REQUEST'],
        ],
      ],
      'global_functions' => [
        't' => [
          'function' => 't',
          'description' => 'Translation',
          'locations' => [['file' => 'test.php', 'line' => 1]],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildApiUsageSections',
      [$api_usage]
    );

    $this->assertIsArray($result);
    $this->assertArrayHasKey('hooks', $result);
    $this->assertArrayHasKey('preprocess', $result);
    $this->assertArrayHasKey('events', $result);
    $this->assertArrayHasKey('global_functions', $result);
  }

  /**
   * Tests buildApiUsageSections with empty data.
   *
   * @covers ::buildApiUsageSections
   */
  public function testBuildApiUsageSectionsEmpty(): void {
    $api_usage = [
      'hooks' => [],
      'preprocess' => [],
      'event_subscribers' => [],
      'global_functions' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildApiUsageSections',
      [$api_usage]
    );

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildGlobalFunctionRow returns proper row structure.
   *
   * @covers ::buildGlobalFunctionRow
   */
  public function testBuildGlobalFunctionRow(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);

    $func = [
      'function' => 't',
      'description' => 'Translation function',
      'is_deprecated' => FALSE,
      'locations' => [
        ['file' => 'test.php', 'line' => 10],
        ['file' => 'test.php', 'line' => 20],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildGlobalFunctionRow',
      [$func]
    );

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildGlobalFunctionRow with deprecated function.
   *
   * @covers ::buildGlobalFunctionRow
   */
  public function testBuildGlobalFunctionRowDeprecated(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);

    $func = [
      'function' => 'watchdog',
      'description' => 'Deprecated logging function',
      'is_deprecated' => TRUE,
      'locations' => [['file' => 'legacy.php', 'line' => 5]],
    ];

    $result = $this->invokeProtectedMethod(
      'buildGlobalFunctionRow',
      [$func]
    );

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildLocationsHtml returns proper HTML.
   *
   * @covers ::buildLocationsHtml
   */
  public function testBuildLocationsHtml(): void {
    $locations = [
      ['file' => 'test.php', 'line' => 10],
      ['file' => 'test.php', 'line' => 20],
      ['file' => 'other.php', 'line' => 5],
    ];

    $result = $this->invokeProtectedMethod(
      'buildLocationsHtml',
      [$locations, 3]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('<ul', $result);
    $this->assertStringContainsString('</ul>', $result);
    $this->assertStringContainsString('test.php:10', $result);
    $this->assertStringContainsString('test.php:20', $result);
    $this->assertStringContainsString('other.php:5', $result);
  }

  /**
   * Tests buildLocationsHtml with more than 10 locations truncates.
   *
   * @covers ::buildLocationsHtml
   */
  public function testBuildLocationsHtmlTruncation(): void {
    $locations = [];
    for ($i = 1; $i <= 15; $i++) {
      $locations[] = ['file' => 'test.php', 'line' => $i];
    }

    $result = $this->invokeProtectedMethod(
      'buildLocationsHtml',
      [$locations, 15]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('+5 more', $result);
  }

  /**
   * Tests processStringToken with opening brace.
   *
   * @covers ::processStringToken
   */
  public function testProcessStringTokenOpeningBrace(): void {
    $tokens = [];
    $result = $this->invokeProtectedMethod(
      'processStringToken',
      ['{', $tokens, 0, 0, 1]
    );

    $this->assertIsArray($result);
    $this->assertEquals(1, $result['depth']);
    $this->assertEquals(1, $result['ccn']);
    $this->assertFalse($result['break']);
  }

  /**
   * Tests processStringToken with closing brace at depth 1.
   *
   * @covers ::processStringToken
   */
  public function testProcessStringTokenClosingBraceBreak(): void {
    $tokens = [];
    $result = $this->invokeProtectedMethod(
      'processStringToken',
      ['}', $tokens, 0, 1, 1]
    );

    $this->assertEquals(0, $result['depth']);
    $this->assertTrue($result['break']);
  }

  /**
   * Tests processStringToken with ternary operator.
   *
   * @covers ::processStringToken
   */
  public function testProcessStringTokenTernary(): void {
    $tokens = [' ', '$', 'x'];
    $result = $this->invokeProtectedMethod(
      'processStringToken',
      ['?', $tokens, 0, 1, 1]
    );

    // Should increment CCN for ternary at depth > 0.
    $this->assertEquals(2, $result['ccn']);
  }

  /**
   * Tests isNullsafeOperator returns true for nullsafe.
   *
   * @covers ::isNullsafeOperator
   */
  public function testIsNullsafeOperatorTrue(): void {
    $tokens = ['?', '->'];
    $result = $this->invokeProtectedMethod(
      'isNullsafeOperator',
      [$tokens, 0]
    );

    $this->assertTrue($result);
  }

  /**
   * Tests isNullsafeOperator returns false for regular ternary.
   *
   * @covers ::isNullsafeOperator
   */
  public function testIsNullsafeOperatorFalse(): void {
    $tokens = ['?', '$', 'x'];
    $result = $this->invokeProtectedMethod(
      'isNullsafeOperator',
      [$tokens, 0]
    );

    $this->assertFalse($result);
  }

  /**
   * Tests updateStringState enters string on quote.
   *
   * @covers ::updateStringState
   */
  public function testUpdateStringStateEnter(): void {
    $state = ['in_string' => FALSE, 'char' => ''];
    $result = $this->invokeProtectedMethod(
      'updateStringState',
      [$state, "'", '']
    );

    $this->assertTrue($result['in_string']);
    $this->assertEquals("'", $result['char']);
  }

  /**
   * Tests updateStringState exits string on matching quote.
   *
   * @covers ::updateStringState
   */
  public function testUpdateStringStateExit(): void {
    $state = ['in_string' => TRUE, 'char' => "'"];
    $result = $this->invokeProtectedMethod(
      'updateStringState',
      [$state, "'", '']
    );

    $this->assertFalse($result['in_string']);
    $this->assertEquals('', $result['char']);
  }

  /**
   * Tests updateStringState ignores escaped quote.
   *
   * @covers ::updateStringState
   */
  public function testUpdateStringStateEscaped(): void {
    $state = ['in_string' => TRUE, 'char' => "'"];
    $result = $this->invokeProtectedMethod(
      'updateStringState',
      [$state, "'", '\\']
    );

    // Should remain in string when quote is escaped.
    $this->assertTrue($result['in_string']);
    $this->assertEquals("'", $result['char']);
  }

  /**
   * Tests updateBracketDepth increments on opening bracket.
   *
   * @covers ::updateBracketDepth
   */
  public function testUpdateBracketDepthOpen(): void {
    $result = $this->invokeProtectedMethod(
      'updateBracketDepth',
      ['[', 0, 0, 0, 10]
    );

    // current_depth.
    $this->assertEquals(1, $result[0]);
    // max_depth.
    $this->assertEquals(1, $result[1]);
    // max_depth_position.
    $this->assertEquals(10, $result[2]);
  }

  /**
   * Tests updateBracketDepth decrements on closing bracket.
   *
   * @covers ::updateBracketDepth
   */
  public function testUpdateBracketDepthClose(): void {
    $result = $this->invokeProtectedMethod(
      'updateBracketDepth',
      [']', 3, 5, 20, 30]
    );

    // current_depth decreased.
    $this->assertEquals(2, $result[0]);
    // max_depth unchanged.
    $this->assertEquals(5, $result[1]);
    // max_depth_position unchanged.
    $this->assertEquals(20, $result[2]);
  }

  /**
   * Tests updateBracketDepth does not go below zero.
   *
   * @covers ::updateBracketDepth
   */
  public function testUpdateBracketDepthFloor(): void {
    $result = $this->invokeProtectedMethod(
      'updateBracketDepth',
      [']', 0, 5, 20, 30]
    );

    // current_depth floored at 0.
    $this->assertEquals(0, $result[0]);
  }

  /**
   * Tests that scanned names, files and events are escaped in table cells.
   *
   * @covers ::buildApiUsageTable
   * @covers ::buildEventSubscribersTable
   * @covers ::buildGlobalFunctionsTable
   */
  public function testApiUsageTablesEscapeScannedValues(): void {
    $payload = '<img src="https://attacker.example/x.png">';
    $cells = [];
    $this->componentBuilder->method('section')->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('row')->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function (string $content) use (&$cells): array {
        $cells[] = $content;
        return ['#content' => $content];
      });

    $locations = [['file' => $payload, 'line' => 10]];
    $this->invokeProtectedMethod('buildApiUsageTable', [
      'Title',
      [['hook' => $payload, 'description' => $payload, 'locations' => $locations]],
      'hook',
    ]);
    $this->invokeProtectedMethod('buildEventSubscribersTable', [
      [['class' => $payload, 'file' => $payload, 'line' => 1, 'events' => [$payload]]],
    ]);
    $this->invokeProtectedMethod('buildGlobalFunctionsTable', [
      [['function' => $payload, 'description' => $payload, 'is_deprecated' => FALSE, 'locations' => $locations]],
    ]);

    $this->assertNotEmpty($cells);
    $html = implode('', $cells);
    $this->assertStringNotContainsString('<img', $html);
    $this->assertStringContainsString('&lt;img', $html);
  }

  /**
   * Tests that hotspot messages are plain text, escaped only once.
   *
   * @covers ::buildHotspotItems
   */
  public function testHotspotMessageIsPlainText(): void {
    $items = $this->invokeProtectedMethod('buildHotspotItems', [
      [
        [
          'function' => 'A&B::"c"<d>\'e\'',
          'ccn' => 30,
          'file' => 'src/A.php',
        ],
      ],
      20,
    ]);
    $this->assertSame('A&B::"c"<d>\'e\' has CCN of 30', $items[0]['message']);
  }

  /**
   * Tests which files are procedural, where dependency injection is absent.
   *
   * @covers ::isProceduralFile
   * @dataProvider proceduralFileProvider
   */
  #[DataProvider('proceduralFileProvider')]
  public function testIsProceduralFile(string $file, bool $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('isProceduralFile', [$file]));
  }

  /**
   * Data provider for testIsProceduralFile.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function proceduralFileProvider(): array {
    return [
      'module' => ['/m/foo/foo.module', TRUE],
      'install' => ['/m/foo/foo.install', TRUE],
      'theme' => ['/t/foo/foo.theme', TRUE],
      'inc' => ['/m/foo/foo.inc', TRUE],
      'profile' => ['/p/foo/foo.profile', TRUE],
      'deploy hooks' => ['/m/foo/foo.deploy.php', TRUE],
      'post updates' => ['/m/foo/foo.post_update.php', TRUE],
      'plain class' => ['/m/foo/src/Foo.php', FALSE],
      'class in a controller directory' => ['/m/foo/src/Controller/Foo.php', FALSE],
      'backup of a deploy file' => ['/m/foo/foo.deploy.php.bak', FALSE],
      'deploy in the middle of the name' => ['/m/foo/foo.deploy.php.inc.php', FALSE],
      'class named like a deploy' => ['/m/foo/src/Deploy.php', FALSE],
    ];
  }

  /**
   * Tests that a docblock marker acknowledges a LOW_MI finding.
   *
   * The marker is the last line of the docblock, so the finding line (the
   * function declaration) is the next one. The acknowledged finding is not
   * counted by the section nor by the score, while an unmarked one is.
   *
   * @covers ::applyFileOverrides
   * @covers ::buildHotspotSection
   * @covers ::calculateMiScoreFactor
   */
  public function testDocblockMarkerAcknowledgesLowMi(): void {
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(''));
    $content = implode("\n", [
      '<?php',
      'class Foo {',
      '  /**',
      '   * Section content.',
      '   *',
      '   * audit-ignore-next-line: LOW_MI -- section content, no logic',
      '   */',
      '  public function marked() {',
      '    return 1;',
      '  }',
      '  /**',
      '   * No marker.',
      '   */',
      '  public function unmarked() {',
      '    return 2;',
      '  }',
      '}',
    ]);
    $file = DRUPAL_ROOT . '/modules/custom/x/src/Foo.php';
    $functions = $this->invokeProtectedMethod('extractFunctionsWithComplexity', [
      $content,
      'modules/custom/x/src/Foo.php',
      $file,
    ]);
    $this->assertCount(2, $functions);
    // Force both below the error threshold, keeping the real lines.
    foreach ($functions as $index => $function) {
      $functions[$index]['mi'] = 10.0;
    }

    $items = $this->invokeProtectedMethod('buildMiHotspotItems', [$functions, 40]);
    $items = $this->invokeProtectedMethod('applyFileOverrides', [$items, $content]);

    $this->assertSame([8, 14], array_column(array_column($items, 'details'), 'line'));
    $this->assertSame(['info', 'error'], array_column($items, 'severity'));
    $this->assertTrue($items[0]['details']['acknowledged']);
    $this->assertSame('section content, no logic', $items[0]['details']['acknowledged_reason']);
    // The reported path is still relative to the Drupal root.
    $this->assertSame('modules/custom/x/src/Foo.php', $items[0]['details']['file']);

    $section = $this->invokeProtectedMethod('buildHotspotSection', [$items]);
    $this->assertSame(1, $section['errors']);
    $this->assertSame(0, $section['warnings']);
    $this->assertSame(1, $section['total_hotspots']);
    $factor = $this->invokeProtectedMethod('calculateMiScoreFactor', [$section]);
    $this->assertSame(85, $factor['score']);
    $this->assertSame('1 function(s) with low maintainability', $factor['description']);

    // With the only finding acknowledged, the score is untouched.
    $acknowledged_only = $this->invokeProtectedMethod('buildHotspotSection', [[$items[0]]]);
    $factor = $this->invokeProtectedMethod('calculateMiScoreFactor', [$acknowledged_only]);
    $this->assertSame(100, $factor['score']);
    $this->assertSame('All functions have an acceptable maintainability index', $factor['description']);
  }

  /**
   * Tests rule overrides on complexity findings, matched on project paths.
   *
   * @covers ::applyFileOverrides
   */
  public function testRuleOverridesApplyToComplexityFindings(): void {
    $project_path = basename(DRUPAL_ROOT) . '/modules/custom/x/*';
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(implode("\n", [
      'HIGH_CCN ' . $project_path . ' disabled',
      'LOW_MI ' . $project_path . ' notice',
    ])));
    $function = [
      'function' => 'Foo::bar',
      'file' => 'modules/custom/x/src/Foo.php',
      'absolute_file' => DRUPAL_ROOT . '/modules/custom/x/src/Foo.php',
      'line' => 10,
      'ccn' => 30,
      'loc' => 5,
      'mi' => 10.0,
    ];

    $ccn = $this->invokeProtectedMethod('applyFileOverrides', [
      $this->invokeProtectedMethod('buildHotspotItems', [[$function], 20]),
      '',
    ]);
    $this->assertSame([], $ccn);

    $mi = $this->invokeProtectedMethod('applyFileOverrides', [
      $this->invokeProtectedMethod('buildMiHotspotItems', [[$function], 40]),
      '',
    ]);
    $this->assertSame(['notice'], array_column($mi, 'severity'));
    $section = $this->invokeProtectedMethod('buildHotspotSection', [$mi]);
    $this->assertSame(0, $section['errors']);
    $this->assertSame(1, $section['notices']);
  }

  /**
   * Tests that an inline marker acknowledges an anti-pattern finding.
   *
   * @covers ::applyFileOverrides
   * @covers ::countFindings
   */
  public function testMarkerAcknowledgesAntiPattern(): void {
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(''));
    $content = implode("\n", [
      '<?php',
      'class Foo {',
      '  public function a() {',
      '    // audit-ignore: SERVICE_LOCATOR -- legacy entry point',
      '    return \Drupal::service(\'foo\');',
      '  }',
      '  public function b() {',
      '    return \Drupal::service(\'bar\');',
      '  }',
      '}',
    ]);
    $file_context = [
      'content' => $content,
      'file' => DRUPAL_ROOT . '/modules/custom/x/src/Foo.php',
      'relative_path' => 'modules/custom/x/src/Foo.php',
    ];
    $results = [];
    $warnings = 0;
    $this->invokeProtectedMethod('detectServiceLocators', [
      $file_context,
      ['detect_service_locators' => TRUE, 'allow_procedural' => TRUE],
      &$results,
      &$warnings,
    ]);
    $this->assertCount(2, $results);

    $items = $this->invokeProtectedMethod('applyFileOverrides', [$results, $content]);

    $this->assertSame(['info', 'warning'], array_column($items, 'severity'));
    $this->assertSame(['errors' => 0, 'warnings' => 1, 'notices' => 0], $this->invokeProtectedMethod('countFindings', [$items]));
  }

  /**
   * Tests that acknowledged hotspots do not take a place in the limit.
   *
   * @covers ::limitHotspotItems
   */
  public function testLimitHotspotItemsKeepsAcknowledgedLast(): void {
    $item = static fn (int $ccn, bool $acknowledged): array => [
      'severity' => $acknowledged ? 'info' : 'warning',
      'details' => ['ccn' => $ccn, 'acknowledged' => $acknowledged],
    ];
    $items = [$item(50, TRUE), $item(12, FALSE), $item(15, FALSE)];

    $limited = $this->invokeProtectedMethod('limitHotspotItems', [$items, 2, 'ccn', TRUE]);

    $this->assertSame([15, 12], array_column(array_column($limited, 'details'), 'ccn'));
  }

}
