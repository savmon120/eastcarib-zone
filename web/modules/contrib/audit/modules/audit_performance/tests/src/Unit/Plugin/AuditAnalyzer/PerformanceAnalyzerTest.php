<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_performance\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\StaticAnalysis\RuleOverrides;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Twig\Environment;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_performance\Plugin\AuditAnalyzer\PerformanceAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Unit tests for PerformanceAnalyzer plugin.
 *
 * Tests the analysis of performance configuration including cache settings,
 * production settings, CSS/JS aggregation, debug code detection, and
 * performance anti-patterns in custom code.
 *
 * @coversDefaultClass \Drupal\audit_performance\Plugin\AuditAnalyzer\PerformanceAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class PerformanceAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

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
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_performance\Plugin\AuditAnalyzer\PerformanceAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'performance',
      'label' => 'Performance Audit',
      'description' => 'Analyzes cache configuration, CSS/JS aggregation, cache modules, production settings, and detects debug code and cache issues in custom code.',
      'menu_title' => 'Performance',
      'output_directory' => 'performance',
      'weight' => 4,
    ];

    $this->analyzer = new PerformanceAnalyzer(
      [],
      'performance',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('appRoot', '/var/www/html/web');

    // Set up string translation.
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(function ($string) {
        return $string->getUntranslatedString();
      });
    $this->analyzer->setStringTranslation($translation);

    // No audit.settings:rule_overrides unless a test sets them.
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString(''));
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $auditSettings
   *   Audit settings configuration values.
   * @param array<string, mixed> $performanceSettings
   *   Performance settings configuration values.
   * @param array<string, mixed> $systemPerformance
   *   System performance configuration values.
   * @param array<string, mixed> $systemLogging
   *   System logging configuration values.
   * @param array<string, mixed> $auditModulesSettings
   *   Audit modules settings configuration values.
   */
  protected function setupConfigFactory(
    array $auditSettings = [],
    array $performanceSettings = [],
    array $systemPerformance = [],
    array $systemLogging = [],
    array $auditModulesSettings = [],
  ): void {
    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($auditSettings, $performanceSettings, $systemPerformance, $systemLogging, $auditModulesSettings) {
        $config = $this->createMock(ImmutableConfig::class);
        $values = match ($name) {
          'audit.settings' => $auditSettings,
          'audit_performance.settings' => $performanceSettings,
          'system.performance' => $systemPerformance,
          'system.logging' => $systemLogging,
          'audit_modules.settings' => $auditModulesSettings,
          default => [],
        };

        $config->method('get')
          ->willReturnCallback(function (string $key) use ($values) {
            return $values[$key] ?? NULL;
          });

        return $config;
      });
  }

  /**
   * Tests analyze with optimal configuration (all settings correct).
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithOptimalConfiguration(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom\nweb/themes/custom",
        'exclude_patterns' => '',
        'user_type' => 'mixed',
      ],
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'css.preprocess' => TRUE,
        'js.preprocess' => TRUE,
        'cache.page.max_age' => 21600,
        'css.compress' => TRUE,
        'js.compress' => TRUE,
        'fast_404' => ['enabled' => TRUE],
      ],
      systemLogging: [
        'error_level' => 'hide',
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        // All cache modules for mixed user type.
        return in_array($module, [
          'page_cache',
          'dynamic_page_cache',
          'big_pipe',
          'big_pipe_sessionless',
        ], TRUE);
      });

    $this->moduleHandler->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    // Set Twig to NULL to simulate production environment.
    $this->setProtectedProperty('twig', NULL);

    $result = $this->analyzer->analyze();

    // Verify result structure.
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('user_type', $result);

    // Verify all expected sections are present.
    $this->assertArrayHasKey('production_settings', $result['_files']);
    $this->assertArrayHasKey('cache_modules', $result['_files']);
    $this->assertArrayHasKey('configuration', $result['_files']);
    $this->assertArrayHasKey('code_analysis', $result['_files']);
    $this->assertArrayHasKey('performance_patterns', $result['_files']);

    // Verify score structure.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('production_settings', $factors);
    $this->assertArrayHasKey('system_config', $factors);
    $this->assertArrayHasKey('cache_modules', $factors);
    $this->assertArrayHasKey('code_issues', $factors);
    $this->assertArrayHasKey('performance_patterns', $factors);

    // All scores should be high (100 or close) for optimal configuration.
    $this->assertEquals(100, $factors['production_settings']['score']);
    $this->assertEquals(100, $factors['system_config']['score']);
    $this->assertEquals(100, $factors['cache_modules']['score']);
  }

  /**
   * Tests analyze with debug mode enabled (production unsafe settings).
   *
   * @covers ::analyze
   * @covers ::analyzeProductionSettings
   */
  public function testAnalyzeWithDebugModeEnabled(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => '',
        'user_type' => 'mixed',
      ],
      performanceSettings: [],
      systemPerformance: [
        'css.preprocess' => TRUE,
        'js.preprocess' => TRUE,
        'cache.page.max_age' => 21600,
        'fast_404' => ['enabled' => TRUE],
      ],
      systemLogging: [
      // Debug mode - shows all with backtrace.
        'error_level' => 'verbose',
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        // Simulate dev modules enabled.
        return in_array($module, ['page_cache', 'dynamic_page_cache', 'big_pipe', 'devel', 'kint'], TRUE);
      });

    $this->moduleHandler->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    // Create a mock Twig environment with debug enabled.
    $twigMock = $this->createMock(Environment::class);
    $twigMock->method('isDebug')
      ->willReturn(TRUE);
    $twigMock->method('isAutoReload')
      ->willReturn(TRUE);
    $this->setProtectedProperty('twig', $twigMock);

    $result = $this->analyzer->analyze();

    // Verify debug issues are detected.
    $prodSettings = $result['_files']['production_settings'];
    $this->assertGreaterThan(0, $prodSettings['summary']['errors']);
    $this->assertGreaterThan(0, $prodSettings['summary']['warnings']);

    // Score should be lower due to debug settings.
    $this->assertLessThan(100, $result['score']['factors']['production_settings']['score']);

    // Verify specific issues are detected.
    $codes = array_column($prodSettings['results'], 'code');
    $this->assertContains('ERROR_DISPLAY_VISIBLE', $codes);
    $this->assertContains('TWIG_DEBUG_ENABLED', $codes);
    $this->assertContains('TWIG_AUTO_RELOAD_ENABLED', $codes);
    $this->assertContains('DEVEL_MODULE_ENABLED', $codes);
    $this->assertContains('KINT_MODULE_ENABLED', $codes);
  }

  /**
   * Tests analyze with CSS/JS aggregation disabled.
   *
   * @covers ::analyze
   * @covers ::analyzeSystemConfiguration
   */
  public function testAnalyzeWithAggregationDisabled(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => '',
        'user_type' => 'anonymous',
      ],
      performanceSettings: [],
      systemPerformance: [
      // Disabled.
        'css.preprocess' => FALSE,
      // Disabled.
        'js.preprocess' => FALSE,
        'cache.page.max_age' => 21600,
        'fast_404' => ['enabled' => TRUE],
      ],
      systemLogging: [
        'error_level' => 'hide',
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['page_cache', 'dynamic_page_cache', 'big_pipe', 'big_pipe_sessionless'], TRUE);
      });

    $this->moduleHandler->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    $this->setProtectedProperty('twig', NULL);

    $result = $this->analyzer->analyze();

    // Verify aggregation issues detected.
    $configResults = $result['_files']['configuration'];
    // CSS and JS both disabled.
    $this->assertEquals(2, $configResults['summary']['errors']);

    // Verify specific error codes.
    $codes = array_column($configResults['results'], 'code');
    $this->assertContains('CSS_AGGREGATION_DISABLED', $codes);
    $this->assertContains('JS_AGGREGATION_DISABLED', $codes);

    // Score should be penalized.
    $this->assertLessThan(100, $result['score']['factors']['system_config']['score']);
  }

  /**
   * Tests analyze with page cache disabled.
   *
   * @covers ::analyze
   * @covers ::checkPageCacheMaxAge
   */
  public function testAnalyzeWithPageCacheDisabled(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => '',
        'user_type' => 'registered',
      ],
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'css.preprocess' => TRUE,
        'js.preprocess' => TRUE,
      // Page cache disabled.
        'cache.page.max_age' => 0,
        'fast_404' => ['enabled' => TRUE],
      ],
      systemLogging: [
        'error_level' => 'hide',
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['dynamic_page_cache', 'big_pipe'], TRUE);
      });

    $this->moduleHandler->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    $this->setProtectedProperty('twig', NULL);

    $result = $this->analyzer->analyze();

    // Verify page cache issue detected.
    $configResults = $result['_files']['configuration'];
    $codes = array_column($configResults['results'], 'code');
    $this->assertContains('PAGE_CACHE_DISABLED', $codes);

    // Score should be penalized
    // (PAGE_CACHE_DISABLED = 1 error * 33 = 67 remaining).
    $this->assertEquals(67, $result['score']['factors']['system_config']['score']);
  }

  /**
   * Runs analyze() with the given cache setup and returns the result.
   *
   * @param string $userType
   *   The audit user type.
   * @param string $notNeeded
   *   The audit.settings:not_needed_modules value.
   * @param array<int, string> $installed
   *   The installed modules.
   *
   * @return array<string, mixed>
   *   The analyze() result.
   */
  protected function analyzeCacheSetup(string $userType, string $notNeeded, array $installed): array {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => '',
        'user_type' => $userType,
        'not_needed_modules' => $notNeeded,
      ],
      systemPerformance: [
        'css.preprocess' => TRUE,
        'js.preprocess' => TRUE,
        'cache.page.max_age' => 21600,
        'fast_404' => ['enabled' => TRUE],
      ],
      systemLogging: [
        'error_level' => 'hide',
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn (string $module): bool => in_array($module, $installed, TRUE));

    $this->moduleHandler->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    $this->setProtectedProperty('twig', NULL);

    return $this->analyzer->analyze();
  }

  /**
   * Returns the CACHE_MODULE_MISSING item of a module, if any.
   *
   * @param array<string, mixed> $result
   *   The analyze() result.
   * @param string $module
   *   The module machine name.
   *
   * @return array<string, mixed>|null
   *   The item, or NULL.
   */
  protected function findMissingCacheItem(array $result, string $module): ?array {
    foreach ($result['_files']['cache_modules']['results'] as $item) {
      if ($item['code'] === 'CACHE_MODULE_MISSING' && $item['details']['module'] === $module) {
        return $item;
      }
    }
    return NULL;
  }

  /**
   * Tests that a not-needed BigPipe Sessionless is acknowledged, not penalized.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheModules
   */
  public function testAnalyzeCacheModulesNotNeededBigPipeSessionless(): void {
    $result = $this->analyzeCacheSetup(
      'anonymous',
      'big_pipe_sessionless',
      ['page_cache', 'dynamic_page_cache', 'big_pipe'],
    );

    $item = $this->findMissingCacheItem($result, 'big_pipe_sessionless');
    $this->assertNotNull($item);
    $this->assertSame('info', $item['severity']);
    $this->assertTrue($item['details']['acknowledged']);
    $this->assertStringEndsWith('(acknowledged: declared as not needed in the audit settings)', $item['message']);

    $stats = $result['_files']['cache_modules']['stats'];
    $this->assertSame(0, $stats['required_missing']);
    // Anonymous lists 4 modules; the not-needed one leaves the denominator.
    $this->assertSame(3, $stats['total_modules']);
    $this->assertSame(0, $result['_files']['cache_modules']['summary']['warnings']);
    $this->assertEquals(100, $result['score']['factors']['cache_modules']['score']);
  }

  /**
   * Tests the negative twin: the same module missing but not listed.
   *
   * @covers ::analyzeCacheModules
   */
  public function testAnalyzeCacheModulesBigPipeSessionlessMissingNotListed(): void {
    $result = $this->analyzeCacheSetup('anonymous', '', ['page_cache', 'dynamic_page_cache', 'big_pipe']);

    $item = $this->findMissingCacheItem($result, 'big_pipe_sessionless');
    $this->assertNotNull($item);
    $this->assertSame('warning', $item['severity']);
    $this->assertArrayNotHasKey('acknowledged', $item['details']);
    $this->assertSame(4, $result['_files']['cache_modules']['stats']['total_modules']);
    $this->assertLessThan(100, $result['score']['factors']['cache_modules']['score']);
  }

  /**
   * Tests that a not-needed required module raises no error.
   *
   * @covers ::analyzeCacheModules
   */
  public function testAnalyzeCacheModulesNotNeededBigPipeRegistered(): void {
    $result = $this->analyzeCacheSetup('registered', 'big_pipe', ['dynamic_page_cache']);

    $item = $this->findMissingCacheItem($result, 'big_pipe');
    $this->assertNotNull($item);
    $this->assertSame('info', $item['severity']);
    $this->assertTrue($item['details']['acknowledged']);
    $severities = array_column(array_filter(
      $result['_files']['cache_modules']['results'],
      static fn (array $row): bool => $row['code'] === 'CACHE_MODULE_MISSING',
    ), 'severity');
    $this->assertNotContains('error', $severities);
    $stats = $result['_files']['cache_modules']['stats'];
    $this->assertSame(0, $stats['required_missing']);
    $this->assertSame(1, $stats['total_modules']);
    $this->assertEquals(100, $result['score']['factors']['cache_modules']['score']);
  }

  /**
   * Tests the negative twin: a required module missing and not listed.
   *
   * @covers ::analyzeCacheModules
   */
  public function testAnalyzeCacheModulesBigPipeRegisteredMissingNotListed(): void {
    $result = $this->analyzeCacheSetup('registered', '', ['dynamic_page_cache']);

    $item = $this->findMissingCacheItem($result, 'big_pipe');
    $this->assertNotNull($item);
    $this->assertSame('error', $item['severity']);
    $this->assertSame(1, $result['_files']['cache_modules']['stats']['required_missing']);
    $this->assertLessThan(100, $result['score']['factors']['cache_modules']['score']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    // Verify all expected check sections are present.
    $expectedScoringChecks = [
      'production_issues',
      'configuration_issues',
      'cache_modules_issues',
      'code_issues',
      'performance_patterns',
    ];

    $expectedInfoChecks = [
      'production_status',
      'configuration_status',
      'cache_modules_status',
    ];

    foreach (array_merge($expectedScoringChecks, $expectedInfoChecks) as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
    }

    // Verify scoring checks affect score.
    foreach ($expectedScoringChecks as $key) {
      $this->assertTrue($checks[$key]['affects_score'], "Check $key should affect score");
      $this->assertArrayHasKey('score_factor_key', $checks[$key]);
      $this->assertArrayHasKey('weight', $checks[$key]);
    }

    // Verify informational checks do not affect score.
    foreach ($expectedInfoChecks as $key) {
      $this->assertFalse($checks[$key]['affects_score'], "Check $key should not affect score");
    }
  }

  /**
   * Tests that the "Note:" label is translated apart from the sentences.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksNoteLabelOutsideSentences(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertSame("Debug functions and cache anti-patterns found in custom PHP and Twig code. <strong>Note:</strong> Cache-related findings are heuristic recommendations. Drupal's cache metadata bubbles up from child elements, so a sub-element without explicit #cache may inherit it from a parent render array.", (string) $checks['code_issues']['description']);
    $this->assertStringStartsWith('N+1 queries, entity saves in loops, S3/remote file issues, queries in hooks, deprecated D7 functions, and missing access checks. <strong>Note:</strong> These results', (string) $checks['performance_patterns']['description']);
  }

  /**
   * Tests getAuditChecks weights match SCORE_WEIGHTS constant.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    // Verify weights match the SCORE_WEIGHTS constant.
    $this->assertEquals(20, $checks['production_issues']['weight']);
    $this->assertEquals(25, $checks['configuration_issues']['weight']);
    $this->assertEquals(15, $checks['cache_modules_issues']['weight']);
    $this->assertEquals(20, $checks['code_issues']['weight']);
    $this->assertEquals(20, $checks['performance_patterns']['weight']);

    // Total weight should be 100.
    $totalWeight = $checks['production_issues']['weight']
      + $checks['configuration_issues']['weight']
      + $checks['cache_modules_issues']['weight']
      + $checks['code_issues']['weight']
      + $checks['performance_patterns']['weight'];
    $this->assertEquals(100, $totalWeight);
  }

  /**
   * Tests buildCheckContent for production_issues with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildProductionIssues
   */
  public function testBuildCheckContentProductionIssuesNoIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'production_settings' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'ERROR_DISPLAY_HIDDEN',
              'message' => 'Error messages are hidden',
              'details' => ['is_production_safe' => TRUE],
            ],
            [
              'severity' => 'info',
              'code' => 'TWIG_DEBUG_DISABLED',
              'message' => 'Twig debug is disabled',
              'details' => ['is_production_safe' => TRUE],
            ],
          ],
        ],
      ],
      'user_type' => 'mixed',
    ];

    $result = $this->analyzer->buildCheckContent('production_issues', $data);

    // Should return success message when no issues.
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCheckContent for production_issues with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildProductionIssues
   */
  public function testBuildCheckContentProductionIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $data = [
      '_files' => [
        'production_settings' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'ERROR_DISPLAY_VISIBLE',
              'message' => 'Error messages are visible',
              'details' => [
                'setting' => 'system.logging.error_level',
                'value' => 'all',
                'is_production_safe' => FALSE,
              ],
            ],
            [
              'severity' => 'warning',
              'code' => 'DEVEL_MODULE_ENABLED',
              'message' => 'Devel module is enabled',
              'details' => [
                'module' => 'devel',
                'is_production_safe' => FALSE,
              ],
            ],
          ],
        ],
      ],
      'user_type' => 'mixed',
    ];

    $result = $this->analyzer->buildCheckContent('production_issues', $data);

    // Should return issue list when issues exist.
    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Characterization pin: render arrays of the issue lists.
   *
   * @covers ::buildProductionIssues
   * @covers ::buildConfigurationIssues
   */
  public function testProductionAndConfigurationIssueListsPinRenderArrays(): void {
    $this->componentBuilder->method('message')
      ->willReturnCallback(static fn(string $text, string $type): array => ['message' => [$text, $type]]);
    $this->componentBuilder->method('issue')
      ->willReturnCallback(static fn(array $options): array => ['issue' => $options]);
    $this->componentBuilder->method('issueList')
      ->willReturnCallback(static fn(array $issues, string $empty, array $filters): array => [
        'issues' => $issues,
        'empty' => $empty,
        'filters' => $filters,
      ]);
    $results = [
      ['severity' => 'info', 'code' => 'FINE', 'message' => 'Fine', 'details' => []],
      [
        'severity' => 'error',
        'code' => 'ERROR_DISPLAY_VISIBLE',
        'message' => 'Error messages are visible',
        'details' => ['setting' => 'system.logging.error_level', 'value' => 'all'],
      ],
      [
        'severity' => 'warning',
        'code' => 'DEVEL_MODULE_ENABLED',
        'message' => 'Devel is enabled',
        'details' => ['module' => 'devel'],
      ],
      ['severity' => 'notice', 'code' => 'NOTE', 'message' => 'Note', 'details' => []],
    ];
    $fine = [$results[0], $results[3], ['code' => 'NO_SEVERITY']];

    $captured = [
      'production' => $this->invokeProtectedMethod('buildProductionIssues', [['production_settings' => ['results' => $results]]]),
      'production_empty' => $this->invokeProtectedMethod('buildProductionIssues', [['production_settings' => ['results' => $fine]]]),
      'production_missing' => $this->invokeProtectedMethod('buildProductionIssues', [[]]),
      'configuration' => $this->invokeProtectedMethod('buildConfigurationIssues', [['configuration' => ['results' => $results]]]),
      'configuration_empty' => $this->invokeProtectedMethod('buildConfigurationIssues', [['configuration' => ['results' => $fine]]]),
      'cache_modules' => $this->invokeProtectedMethod('buildCacheModulesIssues', [['cache_modules' => ['results' => $results]]]),
      'cache_modules_empty' => $this->invokeProtectedMethod('buildCacheModulesIssues', [['cache_modules' => ['results' => $fine]]]),
    ];

    $category_filter = ['category' => ['label' => 'Category', 'attribute' => 'data-category']];
    $list = static fn(array $issues): array => [
      'list' => ['issues' => $issues, 'empty' => 'No issues match the selected filters.', 'filters' => $category_filter],
    ];
    $success = static fn(string $text): array => ['message' => ['message' => [$text, 'success']]];
    $production_ok = $success('All production settings are correctly configured. Error display is hidden, Twig debug is disabled, and no development modules are active.');
    $this->assertSame([
      'production' => $list([
        [
          'issue' => [
            'severity' => 'error',
            'code' => 'ERROR_DISPLAY_VISIBLE',
            'label' => 'Error Display Visible',
            'file' => 'system.logging.error_level',
            'description' => 'Error messages are visible',
            'tags' => ['logging', 'production'],
            'custom_data' => ['category' => 'logging', 'setting' => 'system.logging.error_level'],
          ],
        ],
        [
          'issue' => [
            'severity' => 'warning',
            'code' => 'DEVEL_MODULE_ENABLED',
            'label' => 'Devel Module Active',
            'file' => 'devel',
            'description' => 'Devel is enabled',
            'tags' => ['modules', 'production'],
            'custom_data' => ['category' => 'modules', 'setting' => ''],
          ],
        ],
      ]),
      'production_empty' => $production_ok,
      'production_missing' => $production_ok,
      'configuration' => $list([
        [
          'issue' => [
            'severity' => 'error',
            'code' => 'ERROR_DISPLAY_VISIBLE',
            'label' => 'Error Display Visible',
            'file' => 'system.logging.error_level',
            'description' => 'Error messages are visible',
            'tags' => ['config', 'performance'],
            'custom_data' => ['category' => 'config', 'setting' => 'system.logging.error_level'],
          ],
        ],
        [
          'issue' => [
            'severity' => 'warning',
            'code' => 'DEVEL_MODULE_ENABLED',
            'label' => 'Devel Module Active',
            'file' => '',
            'description' => 'Devel is enabled',
            'tags' => ['config', 'performance'],
            'custom_data' => ['category' => 'config', 'setting' => ''],
          ],
        ],
      ]),
      'configuration_empty' => $success('All performance configuration settings are correctly configured.'),
      'cache_modules' => [
        'list' => [
          'issues' => [
            [
              'issue' => [
                'severity' => 'error',
                'code' => 'ERROR_DISPLAY_VISIBLE',
                'label' => '',
                'file' => '',
                'description' => 'Error messages are visible',
                'tags' => ['recommended', 'cache'],
                'custom_data' => ['priority' => 'recommended', 'module' => ''],
              ],
            ],
            [
              'issue' => [
                'severity' => 'warning',
                'code' => 'DEVEL_MODULE_ENABLED',
                'label' => 'devel',
                'file' => 'devel',
                'description' => 'Devel is enabled',
                'tags' => ['recommended', 'cache'],
                'custom_data' => ['priority' => 'recommended', 'module' => 'devel'],
              ],
            ],
          ],
          'empty' => 'No issues match the selected filters.',
          'filters' => ['priority' => ['label' => 'Priority', 'attribute' => 'data-priority']],
        ],
      ],
      'cache_modules_empty' => $success('All required and recommended cache modules are installed.'),
    ], $captured);
  }

  /**
   * Tests buildCheckContent for configuration_issues section.
   *
   * @covers ::buildCheckContent
   * @covers ::buildConfigurationIssues
   */
  public function testBuildCheckContentConfigurationIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'configuration' => [
          'results' => [
            [
              'severity' => 'info',
              'code' => 'CSS_AGGREGATION_ENABLED',
              'message' => 'CSS aggregation is enabled',
              'details' => ['setting' => 'css.preprocess', 'value' => TRUE],
            ],
            [
              'severity' => 'info',
              'code' => 'JS_AGGREGATION_ENABLED',
              'message' => 'JS aggregation is enabled',
              'details' => ['setting' => 'js.preprocess', 'value' => TRUE],
            ],
            [
              'severity' => 'info',
              'code' => 'PAGE_CACHE_OK',
              'message' => 'Page cache is properly configured',
              'details' => ['setting' => 'cache.page.max_age', 'value' => 21600],
            ],
          ],
        ],
      ],
      'user_type' => 'mixed',
    ];

    $result = $this->analyzer->buildCheckContent('configuration_issues', $data);

    // Should return success message when no issues.
    $this->assertArrayHasKey('message', $result);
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
   * Tests formatDuration helper method.
   *
   * @covers ::formatDuration
   * @dataProvider formatDurationProvider
   */
  #[DataProvider('formatDurationProvider')]
  public function testFormatDuration(int $seconds, string $expected): void {
    $result = $this->invokeProtectedMethod('formatDuration', [$seconds]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testFormatDuration.
   *
   * @return array<string, array{int, string}>
   *   Test cases.
   */
  public static function formatDurationProvider(): array {
    return [
      'seconds' => [30, '30 seconds'],
      'one minute' => [60, '1 minutes'],
      'five minutes' => [300, '5 minutes'],
      'one hour' => [3600, '1 hour(s)'],
      'two hours' => [7200, '2 hour(s)'],
      'one day' => [86400, '24 hours'],
      'two days' => [172800, '48 hours'],
    ];
  }

  /**
   * Tests parseDirectories helper method.
   *
   * @covers ::parseDirectories
   */
  public function testParseDirectories(): void {
    $result = $this->invokeProtectedMethod('parseDirectories', ["web/modules/custom\nweb/themes/custom"]);
    $this->assertEquals(['web/modules/custom', 'web/themes/custom'], $result);
  }

  /**
   * Tests parseDirectories with empty string.
   *
   * @covers ::parseDirectories
   */
  public function testParseDirectoriesEmpty(): void {
    $result = $this->invokeProtectedMethod('parseDirectories', ['']);
    $this->assertEquals([], $result);
  }

  /**
   * Tests getUserType reads the user type from audit.settings.
   *
   * @covers ::getUserType
   */
  public function testGetUserType(): void {
    $this->setupConfigFactory(
      auditSettings: ['user_type' => 'anonymous'],
    );

    $result = $this->invokeProtectedMethod('getUserType', []);
    $this->assertSame('anonymous', $result);
  }

  /**
   * Tests getUserType ignores a stale user_type in audit_modules.settings.
   *
   * @covers ::getUserType
   */
  public function testGetUserTypeIgnoresAuditModulesSettings(): void {
    $this->setupConfigFactory(
      auditModulesSettings: ['user_type' => 'anonymous'],
    );

    $result = $this->invokeProtectedMethod('getUserType', []);
    $this->assertSame('mixed', $result);
  }

  /**
   * Tests getRecommendedCacheMaxAge with custom value.
   *
   * @covers ::getRecommendedCacheMaxAge
   */
  public function testGetRecommendedCacheMaxAge(): void {
    $this->setupConfigFactory(
      performanceSettings: ['recommended_cache_max_age' => 3600],
    );

    $result = $this->invokeProtectedMethod('getRecommendedCacheMaxAge', []);
    $this->assertEquals(3600, $result);
  }

  /**
   * Tests getRecommendedCacheMaxAge returns default when not configured.
   *
   * @covers ::getRecommendedCacheMaxAge
   */
  public function testGetRecommendedCacheMaxAgeDefault(): void {
    $this->setupConfigFactory(
      performanceSettings: [],
    );

    $result = $this->invokeProtectedMethod('getRecommendedCacheMaxAge', []);
    // Default value.
    $this->assertEquals(21600, $result);
  }

  /**
   * Tests isS3Enabled when S3 modules are not installed.
   *
   * @covers ::isS3Enabled
   */
  public function testIsS3EnabledFalse(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('isS3Enabled', []);
    $this->assertFalse($result);
  }

  /**
   * Tests isS3Enabled when S3 module is installed.
   *
   * @covers ::isS3Enabled
   */
  public function testIsS3EnabledTrue(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return $module === 's3fs';
      });

    $result = $this->invokeProtectedMethod('isS3Enabled', []);
    $this->assertTrue($result);
  }

  /**
   * Tests calculateProductionSettingsScore with errors and warnings.
   *
   * @covers ::calculateProductionSettingsScore
   */
  public function testCalculateProductionSettingsScore(): void {
    $results = [
      'summary' => [
        'errors' => 2,
        'warnings' => 3,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateProductionSettingsScore', [$results]);

    // Score = 100 - (2 * 25) - (3 * 10) = 100 - 50 - 30 = 20.
    $this->assertEquals(20, $result['score']);
    $this->assertEquals(20, $result['weight']);
    $this->assertEquals('Production Settings', $result['label']);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests calculateSystemConfigScore.
   *
   * @covers ::calculateSystemConfigScore
   */
  public function testCalculateSystemConfigScore(): void {
    $results = [
      'summary' => [
        'errors' => 1,
        'warnings' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateSystemConfigScore', [$results]);

    // Score = 100 - (1 * 33) - (2 * 15) = 100 - 33 - 30 = 37.
    $this->assertEquals(37, $result['score']);
    $this->assertEquals(25, $result['weight']);
    $this->assertEquals('System Configuration', $result['label']);
  }

  /**
   * Tests calculateCacheModulesScore.
   *
   * @covers ::calculateCacheModulesScore
   */
  public function testCalculateCacheModulesScore(): void {
    $results = [
      'stats' => [
        'required_count' => 3,
        'required_missing' => 1,
        'installed_count' => 2,
        'total_modules' => 4,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateCacheModulesScore', [$results]);

    // Base: 2/3 * 80 = 53.33
    // Bonus: (2-2)/(4-3) * 20 = 0
    // Total: 53 (rounded).
    $this->assertEquals(53, $result['score']);
    $this->assertEquals(15, $result['weight']);
    $this->assertEquals('Cache Modules', $result['label']);
  }

  /**
   * Tests calculateCodeIssuesScore.
   *
   * @covers ::calculateCodeIssuesScore
   */
  public function testCalculateCodeIssuesScore(): void {
    $results = [
      'summary' => [
        'errors' => 2,
        'warnings' => 5,
      ],
      'stats' => [
        'files_scanned' => 100,
        'debug_issues' => 3,
        'cache_issues' => 4,
        'issues_found' => 7,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateCodeIssuesScore', [$results]);

    // Score = 100 - (2 * 10) - (5 * 3) = 100 - 20 - 15 = 65.
    $this->assertEquals(65, $result['score']);
    $this->assertEquals(20, $result['weight']);
    $this->assertEquals('Code Analysis', $result['label']);
  }

  /**
   * Tests calculatePerformancePatternsScore.
   *
   * @covers ::calculatePerformancePatternsScore
   */
  public function testCalculatePerformancePatternsScore(): void {
    $results = [
      'summary' => [
        'errors' => 1,
        'warnings' => 3,
      ],
      'stats' => [
        'files_scanned' => 50,
        'issues_found' => 4,
        'categories' => [
          'n1_queries' => 2,
          'deprecated' => 2,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculatePerformancePatternsScore', [$results]);

    // Score = 100 - (1 * 15) - (3 * 5) = 100 - 15 - 15 = 70.
    $this->assertEquals(70, $result['score']);
    $this->assertEquals(20, $result['weight']);
    $this->assertEquals('Performance Anti-Patterns', $result['label']);
  }

  /**
   * Tests getPerformanceCategoryLabel.
   *
   * @covers ::getPerformanceCategoryLabel
   * @dataProvider performanceCategoryProvider
   */
  #[DataProvider('performanceCategoryProvider')]
  public function testGetPerformanceCategoryLabel(string $category, string $expected): void {
    $result = $this->invokeProtectedMethod('getPerformanceCategoryLabel', [$category]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetPerformanceCategoryLabel.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function performanceCategoryProvider(): array {
    return [
      'n1_queries' => ['n1_queries', 'N+1'],
      'queries' => ['queries', 'queries'],
      'security' => ['security', 'security'],
      's3_files' => ['s3_files', 'S3/files'],
      'performance' => ['performance', 'perf'],
      'hooks' => ['hooks', 'hooks'],
      'deprecated' => ['deprecated', 'deprecated'],
      'views' => ['views', 'views'],
      'unknown' => ['unknown_category', 'unknown_category'],
    ];
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('recommended_cache_max_age', $form);
    $this->assertEquals('number', $form['recommended_cache_max_age']['#type']);
    $this->assertEquals(21600, $form['recommended_cache_max_age']['#default_value']);

    // The opt-out lives in audit.settings:not_needed_modules now.
    $this->assertSame(['recommended_cache_max_age'], array_keys($form));
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormWithConfig(): void {
    $config = [
      'recommended_cache_max_age' => 3600,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(3600, $form['recommended_cache_max_age']['#default_value']);
  }

  /**
   * Tests isInsideLoop helper method.
   *
   * @covers ::isInsideLoop
   */
  public function testIsInsideLoop(): void {
    $lines = [
      'foreach ($items as $item) {',
    // Line 2 - inside loop.
      '  $result = $item->load();',
      '}',
    ];

    $result = $this->invokeProtectedMethod('isInsideLoop', [$lines, 2]);
    $this->assertTrue($result);
  }

  /**
   * Tests isInsideLoop returns false when not in loop.
   *
   * @covers ::isInsideLoop
   */
  public function testIsInsideLoopReturnsFalse(): void {
    $lines = [
    // Line 1 - not in loop.
      '$item = $storage->load(1);',
      'foreach ($items as $item) {',
      '  $result = $item->process();',
      '}',
    ];

    $result = $this->invokeProtectedMethod('isInsideLoop', [$lines, 1]);
    $this->assertFalse($result);
  }

  /**
   * Tests referencedEntities() in loops over field definitions and entities.
   *
   * @param list<string> $lines
   *   The code lines; the referencedEntities() call is on the last but one.
   * @param bool $expected
   *   Whether N1_REFERENCED_ENTITIES is reported.
   *
   * @covers ::isContextualPerfIssue
   * @covers ::findEnclosingLoops
   * @dataProvider providerReferencedEntitiesLoops
   */
  #[DataProvider('providerReferencedEntitiesLoops')]
  public function testReferencedEntitiesInLoops(array $lines, bool $expected): void {
    $pattern_info = ['requires_loop_context' => TRUE, 'skip_field_definition_loop' => TRUE];

    $result = $this->invokeProtectedMethod('isContextualPerfIssue', [$pattern_info, $lines, count($lines) - 1]);

    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testReferencedEntitiesInLoops().
   *
   * @return array<string, array{0: list<string>, 1: bool}>
   *   Lines and whether the call is reported.
   */
  public static function providerReferencedEntitiesLoops(): array {
    $call = '  $terms = $entity->get($name)->referencedEntities();';
    return [
      'loop over entities' => [['foreach ($nodes as $entity) {', $call, '}'], TRUE],
      'loop over field definitions' => [
        ['foreach ($entity->getFieldDefinitions() as $name => $definition) {', $call, '}'],
        FALSE,
      ],
      'loop over a field definitions variable' => [
        ['foreach ($field_definitions as $name => $definition) {', $call, '}'],
        FALSE,
      ],
      'field definitions loop inside a loop over entities' => [
        ['foreach ($nodes as $entity) {', '  foreach ($entity->getFields() as $name => $field) {', '  ' . $call, '  }}'],
        TRUE,
      ],
      'loop closed before the call inside an outer loop' => [
        ['foreach ($nodes as $entity) {', '  foreach ($ids as $id) {', '  }', $call, '}'],
        TRUE,
      ],
    ];
  }

  /**
   * Tests isInsideLoop with code on the line that starts a loop.
   *
   * @param list<string> $lines
   *   The code lines.
   * @param int $target_line
   *   The 1-based line to check.
   * @param bool $expected
   *   Whether the line is expected to run inside a loop.
   *
   * @covers ::isInsideLoop
   * @dataProvider providerIsInsideLoopIterableExpression
   */
  #[DataProvider('providerIsInsideLoopIterableExpression')]
  public function testIsInsideLoopIterableExpression(array $lines, int $target_line, bool $expected): void {
    $this->assertSame($expected, $this->invokeProtectedMethod('isInsideLoop', [$lines, $target_line]));
  }

  /**
   * Data provider for testIsInsideLoopIterableExpression().
   *
   * @return array<string, array{0: list<string>, 1: int, 2: bool}>
   *   Lines, target line and expected result.
   */
  public static function providerIsInsideLoopIterableExpression(): array {
    return [
      'iterable expression runs once' => [
        ['foreach ($storage->loadMultiple() as $pattern) {', '  $id = $pattern->id();', '}'],
        1,
        FALSE,
      ],
      'call in the loop body' => [
        ['foreach ($ids as $id) {', '  $items = $storage->loadMultiple([$id]);', '}'],
        2,
        TRUE,
      ],
      'iterable of a loop nested in another loop' => [
        ['foreach ($items as $item) {', '  foreach ($item->referencedEntities() as $ref) {', '  }', '}'],
        2,
        TRUE,
      ],
      'after the loop' => [
        ['foreach ($items as $item) {', '}', '$refs = $entity->referencedEntities();'],
        3,
        FALSE,
      ],
    ];
  }

  /**
   * Tests extractCodeContext helper method.
   *
   * @covers ::extractCodeContext
   */
  public function testExtractCodeContext(): void {
    $lines = [
      'line 1',
      'line 2',
    // Target line (3).
      'line 3',
      'line 4',
      'line 5',
    ];

    $result = $this->invokeProtectedMethod('extractCodeContext', [$lines, 3, 1]);

    $this->assertArrayHasKey('lines', $result);
    $this->assertArrayHasKey('highlight_line', $result);
    $this->assertEquals(3, $result['highlight_line']);
    // 1 before, target, 1 after.
    $this->assertCount(3, $result['lines']);
  }

  /**
   * Tests analyzeCodeIssues method.
   *
   * @covers ::analyzeCodeIssues
   */
  public function testAnalyzeCodeIssues(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => "tests",
      ],
    );

    $this->moduleHandler->expects($this->once())->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    $result = $this->invokeProtectedMethod('analyzeCodeIssues', []);

    // Verify result structure from createResult().
    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('files_scanned', $result['stats']);
  }

  /**
   * Tests analyzePerformancePatterns method.
   *
   * @covers ::analyzePerformancePatterns
   */
  public function testAnalyzePerformancePatterns(): void {
    $this->setupConfigFactory(
      auditSettings: [
        'scan_directories' => "web/modules/custom",
        'exclude_patterns' => "",
      ],
    );

    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->moduleHandler->expects($this->once())->method('getModule')
      ->with('audit')
      ->willReturnCallback(function () {
        $extension = $this->createMock(Extension::class);
        $extension->method('getPath')
          ->willReturn('modules/custom/audit');
        return $extension;
      });

    $result = $this->invokeProtectedMethod('analyzePerformancePatterns', []);

    // Verify result structure from createResult().
    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('files_scanned', $result['stats']);
    $this->assertArrayHasKey('categories', $result['stats']);
  }

  /**
   * Tests buildCacheModulesIssues method.
   *
   * @covers ::buildCacheModulesIssues
   */
  public function testBuildCacheModulesIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $files = [
      'cache_modules' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'CACHE_MODULE_INSTALLED',
            'message' => 'Page Cache is installed',
            'details' => ['module' => 'page_cache', 'installed' => TRUE],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCacheModulesIssues', [$files]);

    // Should return array with message when no issues.
    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCacheModulesStatus method.
   *
   * @covers ::buildCacheModulesStatus
   */
  public function testBuildCacheModulesStatus(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#label' => 'Header']);
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">Installed</span>');
    $this->componentBuilder->method('icon')
      ->willReturn('✓');
    $this->componentBuilder->method('itemName')
      ->willReturn('<strong>Page Cache</strong>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#content' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#cells' => []]);

    $files = [
      'cache_modules' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'CACHE_MODULE_INSTALLED',
            'message' => 'Page Cache is installed',
            'details' => [
              'module' => 'page_cache',
              'label' => 'Page Cache',
              'description' => 'Caches pages',
              'installed' => TRUE,
              'required' => TRUE,
            ],
          ],
        ],
        'stats' => [
          'user_type' => 'anonymous',
          'installed_count' => 1,
          'total_modules' => 3,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCacheModulesStatus', [$files, 'anonymous']);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCodeIssues method.
   *
   * @covers ::buildCodeIssues
   */
  public function testBuildCodeIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#theme' => 'audit_issue_list']);

    $files = [
      'code_analysis' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'NO_CODE_ISSUES',
            'message' => 'No issues found',
            'details' => [],
          ],
        ],
        'stats' => [
          'files_scanned' => 10,
          'directories' => ['web/modules/custom'],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCodeIssues', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildCodeSnippet method.
   *
   * @covers ::buildCodeSnippet
   */
  public function testBuildCodeSnippet(): void {
    $this->componentBuilder->method('code')
      ->willReturn(['#theme' => 'audit_code']);

    $code_context = [
      'lines' => [
        ['number' => 1, 'content' => 'line 1', 'is_highlight' => FALSE],
        ['number' => 2, 'content' => 'line 2', 'is_highlight' => TRUE],
      ],
      'highlight_line' => 2,
    ];

    $result = $this->invokeProtectedMethod('buildCodeSnippet', [$code_context]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#theme', $result);
  }

  /**
   * Tests buildCodeSnippet returns null for empty context.
   *
   * @covers ::buildCodeSnippet
   */
  public function testBuildCodeSnippetEmpty(): void {
    $result = $this->invokeProtectedMethod('buildCodeSnippet', [[]]);

    $this->assertNull($result);
  }

  /**
   * Tests buildConfigurationStatus method.
   *
   * @covers ::buildConfigurationStatus
   */
  public function testBuildConfigurationStatus(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#theme' => 'audit_table']);
    $this->componentBuilder->method('row')
      ->willReturn(['#cells' => []]);
    $this->componentBuilder->method('cell')
      ->willReturn(['#content' => 'value']);
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $files = [
      'configuration' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'CSS_AGGREGATION_ENABLED',
            'message' => 'CSS aggregation enabled',
            'details' => ['setting' => 'css.preprocess', 'value' => TRUE],
          ],
          [
            'severity' => 'info',
            'code' => 'JS_AGGREGATION_ENABLED',
            'message' => 'JS aggregation enabled',
            'details' => ['setting' => 'js.preprocess', 'value' => TRUE],
          ],
          [
            'severity' => 'info',
            'code' => 'PAGE_CACHE_OK',
            'message' => 'Page cache OK',
            'details' => ['setting' => 'cache.page.max_age', 'value' => 21600, 'recommended' => 21600, 'level' => 'ok'],
          ],
          [
            'severity' => 'info',
            'code' => 'FAST_404_ENABLED',
            'message' => 'Fast 404 enabled',
            'details' => ['setting' => 'fast_404', 'enabled' => TRUE],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildConfigurationStatus', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('table', $result);
    $this->assertArrayHasKey('thresholds', $result);
  }

  /**
   * Tests buildPerformancePatternIssues method.
   *
   * @covers ::buildPerformancePatternIssues
   */
  public function testBuildPerformancePatternIssues(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('issueList')
      ->willReturn(['#theme' => 'audit_issue_list']);

    $files = [
      'performance_patterns' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'NO_PERF_ISSUES',
            'message' => 'No performance issues',
            'details' => [],
          ],
        ],
        'stats' => [
          'files_scanned' => 10,
          'directories' => ['web/modules/custom'],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildPerformancePatternIssues', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildProductionStatus method.
   *
   * @covers ::buildProductionStatus
   */
  public function testBuildProductionStatus(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#theme' => 'audit_table']);
    $this->componentBuilder->method('row')
      ->willReturn(['#cells' => []]);
    $this->componentBuilder->method('cell')
      ->willReturn(['#content' => 'value']);
    $this->componentBuilder->method('icon')
      ->willReturn('✓');
    $this->componentBuilder->method('badge')
      ->willReturn('<span class="badge">OK</span>');

    $files = [
      'production_settings' => [
        'results' => [
          [
            'severity' => 'info',
            'code' => 'ERROR_DISPLAY_HIDDEN',
            'message' => 'Error display hidden',
            'details' => ['setting' => 'system.logging.error_level', 'value' => 'hide'],
          ],
          [
            'severity' => 'info',
            'code' => 'TWIG_DEBUG_DISABLED',
            'message' => 'Twig debug disabled',
            'details' => ['setting' => 'twig.config.debug', 'value' => FALSE],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildProductionStatus', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests calculateScores method.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $production_results = [
      'summary' => ['errors' => 0, 'warnings' => 0],
    ];
    $cache_modules_results = [
      'stats' => [
        'required_count' => 3,
        'required_missing' => 0,
        'installed_count' => 3,
        'total_modules' => 4,
      ],
    ];
    $config_results = [
      'summary' => ['errors' => 0, 'warnings' => 0],
    ];
    $code_results = [
      'summary' => ['errors' => 0, 'warnings' => 0],
      'stats' => ['files_scanned' => 10, 'debug_issues' => 0, 'cache_issues' => 0, 'issues_found' => 0],
    ];
    $perf_patterns_results = [
      'summary' => ['errors' => 0, 'warnings' => 0],
      'stats' => ['files_scanned' => 10, 'issues_found' => 0, 'categories' => []],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $production_results,
      $cache_modules_results,
      $config_results,
      $code_results,
      $perf_patterns_results,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('factors', $result);
    $this->assertArrayHasKey('production_settings', $result['factors']);
    $this->assertArrayHasKey('system_config', $result['factors']);
    $this->assertArrayHasKey('cache_modules', $result['factors']);
    $this->assertArrayHasKey('code_issues', $result['factors']);
    $this->assertArrayHasKey('performance_patterns', $result['factors']);

    // All scores should be 100 for optimal configuration.
    $this->assertEquals(100, $result['factors']['production_settings']['score']);
    $this->assertEquals(100, $result['factors']['system_config']['score']);
  }

  /**
   * Tests findFiles method.
   *
   * @covers ::findFiles
   */
  public function testFindFiles(): void {
    // Create a temporary directory with test files.
    $temp_dir = sys_get_temp_dir() . '/test_find_files_' . uniqid();
    mkdir($temp_dir);
    file_put_contents($temp_dir . '/test.php', '<?php echo "test";');
    file_put_contents($temp_dir . '/test2.php', '<?php echo "test2";');

    $result = $this->invokeProtectedMethod('findFiles', [$temp_dir, '*.php', []]);

    $this->assertIsArray($result);
    $this->assertCount(2, $result);

    // Cleanup.
    unlink($temp_dir . '/test.php');
    unlink($temp_dir . '/test2.php');
    rmdir($temp_dir);
  }

  /**
   * Tests findFiles with exclude patterns.
   *
   * @covers ::findFiles
   */
  public function testFindFilesWithExcludes(): void {
    $temp_dir = sys_get_temp_dir() . '/test_find_files_ex_' . uniqid();
    mkdir($temp_dir);
    mkdir($temp_dir . '/tests');
    file_put_contents($temp_dir . '/test.php', '<?php echo "test";');
    file_put_contents($temp_dir . '/tests/test.php', '<?php echo "excluded";');

    $result = $this->invokeProtectedMethod('findFiles', [$temp_dir, '*.php', ['tests']]);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);

    // Cleanup.
    unlink($temp_dir . '/test.php');
    unlink($temp_dir . '/tests/test.php');
    rmdir($temp_dir . '/tests');
    rmdir($temp_dir);
  }

  /**
   * Tests findResultByCode method.
   *
   * @covers ::findResultByCode
   */
  public function testFindResultByCode(): void {
    $results = [
      [
        'severity' => 'info',
        'code' => 'ERROR_DISPLAY_HIDDEN',
        'message' => 'Error display hidden',
      ],
      [
        'severity' => 'error',
        'code' => 'TWIG_DEBUG_ENABLED',
        'message' => 'Twig debug enabled',
      ],
    ];

    $result = $this->invokeProtectedMethod('findResultByCode', [$results, ['TWIG_DEBUG_ENABLED']]);

    $this->assertIsArray($result);
    $this->assertEquals('TWIG_DEBUG_ENABLED', $result['code']);
    $this->assertEquals('error', $result['severity']);
  }

  /**
   * Tests findResultByCode returns empty when not found.
   *
   * @covers ::findResultByCode
   */
  public function testFindResultByCodeNotFound(): void {
    $results = [
      [
        'severity' => 'info',
        'code' => 'ERROR_DISPLAY_HIDDEN',
        'message' => 'Error display hidden',
      ],
    ];

    $result = $this->invokeProtectedMethod('findResultByCode', [$results, ['NONEXISTENT_CODE']]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests getCodeCategory method.
   *
   * @covers ::getCodeCategory
   * @dataProvider codeCategoryProvider
   */
  #[DataProvider('codeCategoryProvider')]
  public function testGetCodeCategory(string $code, string $expected): void {
    $result = $this->invokeProtectedMethod('getCodeCategory', [$code]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetCodeCategory.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function codeCategoryProvider(): array {
    return [
      'debug dpm' => ['DEBUG_DPM', 'debug'],
      'debug kint' => ['DEBUG_KINT', 'debug'],
      'debug var_dump' => ['DEBUG_VAR_DUMP', 'debug'],
      'twig dump' => ['TWIG_DEBUG_DUMP', 'debug'],
      'cache max age' => ['CACHE_MAX_AGE_ZERO', 'cache'],
      'cache tag' => ['GENERIC_NODE_LIST_TAG', 'cache'],
      'kill switch' => ['PAGE_CACHE_KILL_SWITCH', 'cache'],
    ];
  }

  /**
   * Tests getCodeIssueLabel method.
   *
   * @covers ::getCodeIssueLabel
   * @dataProvider codeIssueLabelProvider
   */
  #[DataProvider('codeIssueLabelProvider')]
  public function testGetCodeIssueLabel(string $code, string $expected): void {
    $result = $this->invokeProtectedMethod('getCodeIssueLabel', [$code]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetCodeIssueLabel.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function codeIssueLabelProvider(): array {
    return [
      'dpm' => ['DEBUG_DPM', 'dpm()'],
      'dsm' => ['DEBUG_DSM', 'dsm()'],
      'kint' => ['DEBUG_KINT', 'kint()'],
      'dd' => ['DEBUG_DD', 'dd()'],
      'var_dump' => ['DEBUG_VAR_DUMP', 'var_dump()'],
      'cache zero' => ['CACHE_MAX_AGE_ZERO', 'Cache max-age 0'],
      'kill switch' => ['PAGE_CACHE_KILL_SWITCH', 'Kill switch triggered'],
      'node list tag' => ['GENERIC_NODE_LIST_TAG', 'Generic node_list tag'],
    ];
  }

  /**
   * Tests getIssueLabel method.
   *
   * @param string $code
   *   The issue code.
   * @param array<string, mixed> $details
   *   Issue details keyed by field name.
   * @param string $expected
   *   The expected label string.
   *
   * @covers ::getIssueLabel
   * @dataProvider issueLabelProvider
   */
  #[DataProvider('issueLabelProvider')]
  public function testGetIssueLabel(string $code, array $details, string $expected): void {
    $result = $this->invokeProtectedMethod('getIssueLabel', [$code, $details]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetIssueLabel.
   *
   * @return array<string, array{string, array<string, mixed>, string}>
   *   Test cases.
   */
  public static function issueLabelProvider(): array {
    return [
      'error display' => ['ERROR_DISPLAY_VISIBLE', [], 'Error Display Visible'],
      'twig debug' => ['TWIG_DEBUG_ENABLED', [], 'Twig Debug Enabled'],
      'devel module' => ['DEVEL_MODULE_ENABLED', [], 'Devel Module Active'],
      'css aggregation' => ['CSS_AGGREGATION_DISABLED', [], 'CSS Aggregation Disabled'],
      'page cache' => ['PAGE_CACHE_DISABLED', [], 'Browser and Proxy Caching Disabled'],
      'module with label' => ['CACHE_MODULE_MISSING', ['label' => 'Page Cache'], 'Page Cache'],
    ];
  }

  /**
   * Tests getPerfPatternLabel method.
   *
   * @covers ::getPerfPatternLabel
   * @dataProvider perfPatternLabelProvider
   */
  #[DataProvider('perfPatternLabelProvider')]
  public function testGetPerfPatternLabel(string $code, string $expected): void {
    $result = $this->invokeProtectedMethod('getPerfPatternLabel', [$code]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetPerfPatternLabel.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function perfPatternLabelProvider(): array {
    return [
      'n1 entity load' => ['N1_ENTITY_LOAD', 'N+1 Entity Load'],
      'n1 referenced' => ['N1_REFERENCED_ENTITIES', 'N+1 Referenced Entities'],
      'save in loop' => ['SAVE_IN_LOOP', 'Save in Loop'],
      'query no range' => ['QUERY_NO_RANGE', 'Query Without Range'],
      'missing access' => ['MISSING_ACCESS_CHECK', 'Missing Access Check'],
      'deprecated node' => ['DEPRECATED_NODE_LOAD', 'node_load() Deprecated'],
      'views no cache' => ['VIEWS_NO_CACHE', 'Views No Cache'],
      'unknown' => ['UNKNOWN_CODE', 'UNKNOWN_CODE'],
    ];
  }

  /**
   * Tests getPerformanceCategory method.
   *
   * @covers ::getPerformanceCategory
   * @dataProvider performanceCategoryCodeProvider
   */
  #[DataProvider('performanceCategoryCodeProvider')]
  public function testGetPerformanceCategory(string $code, string $expected): void {
    $result = $this->invokeProtectedMethod('getPerformanceCategory', [$code]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetPerformanceCategory.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function performanceCategoryCodeProvider(): array {
    return [
      'n1 load' => ['N1_ENTITY_LOAD', 'n1_queries'],
      'n1 referenced' => ['N1_REFERENCED_ENTITIES', 'n1_queries'],
      'save loop' => ['SAVE_IN_LOOP', 'n1_queries'],
      'query range' => ['QUERY_NO_RANGE', 'queries'],
      'db select' => ['DB_SELECT_NO_LIMIT', 'queries'],
      'missing access' => ['MISSING_ACCESS_CHECK', 'security'],
      'load by props' => ['LOAD_BY_PROPERTIES', 'security'],
      's3 getimagesize' => ['GETIMAGESIZE_REMOTE', 's3_files'],
      'realpath' => ['REALPATH_USAGE', 's3_files'],
      'static service' => ['STATIC_SERVICE_IN_LOOP', 'performance'],
      'preprocess' => ['QUERY_IN_PREPROCESS', 'queries'],
      'deprecated node' => ['DEPRECATED_NODE_LOAD', 'deprecated'],
      'views cache' => ['VIEWS_NO_CACHE', 'views'],
      'other' => ['OTHER_CODE', 'other'],
    ];
  }

  /**
   * Tests hasQueryInFunctionBody method.
   *
   * @covers ::hasQueryInFunctionBody
   */
  public function testHasQueryInFunctionBody(): void {
    $lines = [
      'function my_preprocess_node(&$variables) {',
      '  $query = \Drupal::entityQuery("node");',
      '  $variables["nids"] = $query->execute();',
      '}',
    ];

    $result = $this->invokeProtectedMethod('hasQueryInFunctionBody', [$lines, 1]);
    $this->assertTrue($result);
  }

  /**
   * Tests hasQueryInFunctionBody returns false without query.
   *
   * @covers ::hasQueryInFunctionBody
   */
  public function testHasQueryInFunctionBodyNoQuery(): void {
    $lines = [
      'function my_preprocess_node(&$variables) {',
      '  $variables["title"] = "Hello";',
      '}',
    ];

    $result = $this->invokeProtectedMethod('hasQueryInFunctionBody', [$lines, 1]);
    $this->assertFalse($result);
  }

  /**
   * Tests isFast404Enabled method when enabled.
   *
   * @covers ::isFast404Enabled
   */
  public function testIsFast404EnabledTrue(): void {
    $this->setupConfigFactory(
      systemPerformance: [
        'fast_404' => ['enabled' => TRUE],
      ],
    );

    $result = $this->invokeProtectedMethod('isFast404Enabled', []);
    $this->assertTrue($result);
  }

  /**
   * Tests isFast404Enabled method when disabled.
   *
   * @covers ::isFast404Enabled
   */
  public function testIsFast404EnabledFalse(): void {
    $this->setupConfigFactory(
      systemPerformance: [
        'fast_404' => ['enabled' => FALSE],
      ],
    );

    $result = $this->invokeProtectedMethod('isFast404Enabled', []);
    $this->assertFalse($result);
  }

  /**
   * Tests lacksAccessCheckInContext method.
   *
   * @covers ::lacksAccessCheckInContext
   */
  public function testLacksAccessCheckInContext(): void {
    $lines = [
    // Line 1.
      '$query = \Drupal::entityQuery("node")',
      // Line 2.
      '  ->condition("status", 1)',
      // Line 3 - no accessCheck.
      '  ->execute();',
    ];

    $result = $this->invokeProtectedMethod('lacksAccessCheckInContext', [$lines, 1]);
    $this->assertTrue($result);
  }

  /**
   * Tests lacksAccessCheckInContext returns false when accessCheck present.
   *
   * @covers ::lacksAccessCheckInContext
   */
  public function testLacksAccessCheckInContextFalse(): void {
    $lines = [
    // Line 1.
      '$query = \Drupal::entityQuery("node")',
      // Line 2.
      '  ->accessCheck(TRUE)',
      // Line 3.
      '  ->execute();',
    ];

    $result = $this->invokeProtectedMethod('lacksAccessCheckInContext', [$lines, 1]);
    $this->assertFalse($result);
  }

  /**
   * Tests lacksPaginationInContext method.
   *
   * @covers ::lacksPaginationInContext
   */
  public function testLacksPaginationInContext(): void {
    $lines = [
    // Line 1.
      '$query = \Drupal::entityQuery("node")',
      // Line 2.
      '  ->condition("status", 1)',
      // Line 3 - no range.
      '  ->execute();',
    ];

    $result = $this->invokeProtectedMethod('lacksPaginationInContext', [$lines, 1]);
    $this->assertTrue($result);
  }

  /**
   * Tests lacksPaginationInContext returns false when range present.
   *
   * @covers ::lacksPaginationInContext
   */
  public function testLacksPaginationInContextFalse(): void {
    $lines = [
    // Line 1.
      '$query = \Drupal::entityQuery("node")',
      // Line 2.
      '  ->range(0, 10)',
      // Line 3.
      '  ->execute();',
    ];

    $result = $this->invokeProtectedMethod('lacksPaginationInContext', [$lines, 1]);
    $this->assertFalse($result);
  }

  /**
   * Tests lacksPaginationInContext returns false when no execute.
   *
   * @covers ::lacksPaginationInContext
   */
  public function testLacksPaginationInContextNoExecute(): void {
    $lines = [
    // Line 1 - just a definition.
      '  ->range(0, 10)',
    ];

    $result = $this->invokeProtectedMethod('lacksPaginationInContext', [$lines, 1]);
    $this->assertFalse($result);
  }

  /**
   * Tests checkErrorDisplaySettings when errors are hidden.
   *
   * @covers ::checkErrorDisplaySettings
   */
  public function testCheckErrorDisplaySettingsHidden(): void {
    $this->setupConfigFactory(
      systemLogging: ['error_level' => 'hide'],
    );

    $result = $this->invokeProtectedMethod(
      'checkErrorDisplaySettings',
      []
    );

    $this->assertArrayHasKey('result', $result);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals('hide', $result['error_level']);
    $this->assertEquals('info', $result['result']['severity']);
    $this->assertEquals('ERROR_DISPLAY_HIDDEN', $result['result']['code']);
    $this->assertTrue($result['result']['details']['is_production_safe']);
  }

  /**
   * Tests checkErrorDisplaySettings when errors are visible (verbose).
   *
   * @covers ::checkErrorDisplaySettings
   */
  public function testCheckErrorDisplaySettingsVisible(): void {
    $this->setupConfigFactory(
      systemLogging: ['error_level' => 'verbose'],
    );

    $result = $this->invokeProtectedMethod(
      'checkErrorDisplaySettings',
      []
    );

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals('verbose', $result['error_level']);
    $this->assertEquals('error', $result['result']['severity']);
    $this->assertEquals(
      'ERROR_DISPLAY_VISIBLE',
      $result['result']['code']
    );
    $this->assertFalse(
      $result['result']['details']['is_production_safe']
    );
  }

  /**
   * Tests checkErrorDisplaySettings with 'all' error level.
   *
   * @covers ::checkErrorDisplaySettings
   */
  public function testCheckErrorDisplaySettingsAll(): void {
    $this->setupConfigFactory(
      systemLogging: ['error_level' => 'all'],
    );

    $result = $this->invokeProtectedMethod(
      'checkErrorDisplaySettings',
      []
    );

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals('all', $result['error_level']);
    $this->assertEquals(
      'ERROR_DISPLAY_VISIBLE',
      $result['result']['code']
    );
  }

  /**
   * Tests checkErrorDisplaySettings with 'some' error level.
   *
   * @covers ::checkErrorDisplaySettings
   */
  public function testCheckErrorDisplaySettingsSome(): void {
    $this->setupConfigFactory(
      systemLogging: ['error_level' => 'some'],
    );

    $result = $this->invokeProtectedMethod(
      'checkErrorDisplaySettings',
      []
    );

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals('some', $result['error_level']);
  }

  /**
   * Tests checkErrorDisplaySettings with null (defaults to hide).
   *
   * @covers ::checkErrorDisplaySettings
   */
  public function testCheckErrorDisplaySettingsNull(): void {
    $this->setupConfigFactory(
      systemLogging: [],
    );

    $result = $this->invokeProtectedMethod(
      'checkErrorDisplaySettings',
      []
    );

    $this->assertEquals(0, $result['errors']);
    $this->assertEquals('hide', $result['error_level']);
    $this->assertEquals(
      'ERROR_DISPLAY_HIDDEN',
      $result['result']['code']
    );
  }

  /**
   * Tests checkTwigSettings when Twig debug and auto_reload are disabled.
   *
   * @covers ::checkTwigSettings
   */
  public function testCheckTwigSettingsAllDisabled(): void {
    $this->setProtectedProperty('twig', NULL);

    $result = $this->invokeProtectedMethod('checkTwigSettings', []);

    $this->assertCount(2, $result['results']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertFalse($result['twig_debug']);
    $this->assertFalse($result['twig_auto_reload']);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('TWIG_DEBUG_DISABLED', $codes);
    $this->assertContains('TWIG_AUTO_RELOAD_DISABLED', $codes);
  }

  /**
   * Tests checkTwigSettings when Twig debug is enabled.
   *
   * @covers ::checkTwigSettings
   */
  public function testCheckTwigSettingsDebugEnabled(): void {
    $this->setupConfigFactory();
    $twigMock = $this->createMock(Environment::class);
    $twigMock->method('isDebug')->willReturn(TRUE);
    $twigMock->method('isAutoReload')->willReturn(FALSE);
    $this->setProtectedProperty('twig', $twigMock);

    $result = $this->invokeProtectedMethod('checkTwigSettings', []);

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertTrue($result['twig_debug']);
    $this->assertFalse($result['twig_auto_reload']);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('TWIG_DEBUG_ENABLED', $codes);
    $this->assertContains('TWIG_AUTO_RELOAD_DISABLED', $codes);
  }

  /**
   * Tests checkTwigSettings when auto_reload is enabled.
   *
   * @covers ::checkTwigSettings
   */
  public function testCheckTwigSettingsAutoReloadEnabled(): void {
    $this->setupConfigFactory();
    $twigMock = $this->createMock(Environment::class);
    $twigMock->method('isDebug')->willReturn(FALSE);
    $twigMock->method('isAutoReload')->willReturn(TRUE);
    $this->setProtectedProperty('twig', $twigMock);

    $result = $this->invokeProtectedMethod('checkTwigSettings', []);

    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertFalse($result['twig_debug']);
    $this->assertTrue($result['twig_auto_reload']);

    $codes = array_column($result['results'], 'code');
    $this->assertContains('TWIG_DEBUG_DISABLED', $codes);
    $this->assertContains('TWIG_AUTO_RELOAD_ENABLED', $codes);
  }

  /**
   * Tests checkTwigSettings when both debug and auto_reload enabled.
   *
   * @covers ::checkTwigSettings
   */
  public function testCheckTwigSettingsBothEnabled(): void {
    $this->setupConfigFactory();
    $twigMock = $this->createMock(Environment::class);
    $twigMock->method('isDebug')->willReturn(TRUE);
    $twigMock->method('isAutoReload')->willReturn(TRUE);
    $this->setProtectedProperty('twig', $twigMock);

    $result = $this->invokeProtectedMethod('checkTwigSettings', []);

    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertTrue($result['twig_debug']);
    $this->assertTrue($result['twig_auto_reload']);
  }

  /**
   * Tests checkTwigSettings when Twig throws exception.
   *
   * @covers ::checkTwigSettings
   */
  public function testCheckTwigSettingsException(): void {
    $twigMock = $this->createMock(Environment::class);
    $twigMock->method('isDebug')
      ->willThrowException(new \Exception('Service unavailable'));
    $this->setProtectedProperty('twig', $twigMock);

    $result = $this->invokeProtectedMethod('checkTwigSettings', []);

    // Should fall through to defaults (false/false).
    $this->assertFalse($result['twig_debug']);
    $this->assertFalse($result['twig_auto_reload']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
  }

  /**
   * Tests checkDevModules when no dev modules are installed.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesNoneInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $this->assertEmpty($result['results']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
  }

  /**
   * Tests checkDevModules when devel module is installed.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesDevelEnabled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn($m) => $m === 'devel');

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $this->assertCount(1, $result['results']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertEquals(
      'DEVEL_MODULE_ENABLED',
      $result['results'][0]['code']
    );
  }

  /**
   * Tests that dev modules listed in allowed_modules are acknowledged.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesAllowed(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn($m) => in_array($m, ['devel', 'kint'], TRUE));
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')->willReturnCallback(fn($k) => $k === 'allowed_modules' ? 'devel' : NULL);
    $this->configFactory->method('get')->willReturnCallback(fn($n) => $n === 'audit.settings' ? $audit_config : $this->createMock(ImmutableConfig::class));

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $by_code = array_column($result['results'], NULL, 'code');
    $this->assertSame('info', $by_code['DEVEL_MODULE_ENABLED']['severity']);
    $this->assertTrue($by_code['DEVEL_MODULE_ENABLED']['details']['acknowledged']);
    $this->assertSame('warning', $by_code['KINT_MODULE_ENABLED']['severity']);
    $this->assertSame(1, $result['warnings']);
  }

  /**
   * Tests checkDevModules when kint module is installed.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesKintEnabled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn($m) => $m === 'kint');

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $this->assertCount(1, $result['results']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
    $this->assertEquals(
      'KINT_MODULE_ENABLED',
      $result['results'][0]['code']
    );
  }

  /**
   * Tests checkDevModules when webprofiler module is installed.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesWebprofilerEnabled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(fn($m) => $m === 'webprofiler');

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $this->assertCount(1, $result['results']);
    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
    $this->assertEquals(
      'WEBPROFILER_MODULE_ENABLED',
      $result['results'][0]['code']
    );
  }

  /**
   * Tests checkDevModules when all dev modules are installed.
   *
   * @covers ::checkDevModules
   */
  public function testCheckDevModulesAllEnabled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(
        fn($m) => in_array(
          $m,
          ['devel', 'kint', 'webprofiler'],
          TRUE
        )
      );

    $result = $this->invokeProtectedMethod('checkDevModules', []);

    $this->assertCount(3, $result['results']);
    // Webprofiler = 1 error.
    $this->assertEquals(1, $result['errors']);
    // Devel + kint = 2 warnings.
    $this->assertEquals(2, $result['warnings']);
  }

  /**
   * Tests analyzeSingleCacheModule when module is installed.
   *
   * @covers ::analyzeSingleCacheModule
   */
  public function testAnalyzeSingleCacheModuleInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('page_cache')
      ->willReturn(TRUE);

    $results = [];
    $counters = $this->invokeProtectedMethod(
      'analyzeSingleCacheModule',
      [
        'page_cache',
        [
          'label' => 'Internal Page Cache',
          'description' => 'Caches pages for anonymous users',
          'required' => TRUE,
        ],
        &$results,
      ]
    );

    $this->assertEquals(1, $counters['installed']);
    $this->assertEquals(1, $counters['required']);
    $this->assertEquals(0, $counters['required_missing']);
    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertCount(1, $results);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('info', $results[0]['severity']);
    $this->assertEquals(
      'CACHE_MODULE_INSTALLED',
      $results[0]['code']
    );
  }

  /**
   * Tests analyzeSingleCacheModule when required module is missing.
   *
   * @covers ::analyzeSingleCacheModule
   */
  public function testAnalyzeSingleCacheModuleRequiredMissing(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('page_cache')
      ->willReturn(FALSE);

    $results = [];
    $counters = $this->invokeProtectedMethod(
      'analyzeSingleCacheModule',
      [
        'page_cache',
        [
          'label' => 'Internal Page Cache',
          'description' => 'Caches pages',
          'required' => TRUE,
        ],
        &$results,
      ]
    );

    $this->assertEquals(0, $counters['installed']);
    $this->assertEquals(1, $counters['required']);
    $this->assertEquals(1, $counters['required_missing']);
    $this->assertEquals(1, $counters['errors']);
    $this->assertEquals(0, $counters['warnings']);
    $this->assertCount(1, $results);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('error', $results[0]['severity']);
    $this->assertEquals(
      'CACHE_MODULE_MISSING',
      $results[0]['code']
    );
  }

  /**
   * Tests analyzeSingleCacheModule when optional module is missing.
   *
   * @covers ::analyzeSingleCacheModule
   */
  public function testAnalyzeSingleCacheModuleOptionalMissing(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('big_pipe_sessionless')
      ->willReturn(FALSE);

    $results = [];
    $counters = $this->invokeProtectedMethod(
      'analyzeSingleCacheModule',
      [
        'big_pipe_sessionless',
        [
          'label' => 'BigPipe Sessionless',
          'description' => 'BigPipe for anonymous users',
          'required' => FALSE,
        ],
        &$results,
      ]
    );

    $this->assertEquals(0, $counters['installed']);
    $this->assertEquals(0, $counters['required']);
    $this->assertEquals(0, $counters['required_missing']);
    $this->assertEquals(0, $counters['errors']);
    $this->assertEquals(1, $counters['warnings']);
    $this->assertCount(1, $results);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('warning', $results[0]['severity']);
  }

  /**
   * Tests checkCssAggregation when disabled.
   *
   * @covers ::checkCssAggregation
   */
  public function testCheckCssAggregationDisabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['css.preprocess' => FALSE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkCssAggregation',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'CSS_AGGREGATION_DISABLED',
      $results[0]['code']
    );
    $this->assertEquals('error', $results[0]['severity']);
  }

  /**
   * Tests that aggregation disabled only in this environment can be accepted.
   *
   * @covers ::checkCssAggregation
   * @covers ::addOrAcceptOverride
   */
  public function testCssAggregationEnvironmentOverride(): void {
    $performance = $this->createMock(ImmutableConfig::class);
    $performance->method('get')->with('css.preprocess')->willReturn(FALSE);
    $performance->method('hasOverrides')->with('css.preprocess')->willReturn(TRUE);
    $performance->method('getOriginal')->with('css.preprocess', FALSE)->willReturn(TRUE);
    $performance->method('getName')->willReturn('system.performance');
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit.settings' => ['accept_environment_overrides' => TRUE],
    ]));

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod('checkCssAggregation', [$performance, &$results, &$errors]);

    $this->assertSame(0, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertSame('info', $results[0]['severity']);
    $this->assertTrue($results[0]['details']['acknowledged']);
  }

  /**
   * Tests checkCssAggregation when enabled.
   *
   * @covers ::checkCssAggregation
   */
  public function testCheckCssAggregationEnabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['css.preprocess' => TRUE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkCssAggregation',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(0, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'CSS_AGGREGATION_ENABLED',
      $results[0]['code']
    );
    $this->assertEquals('info', $results[0]['severity']);
  }

  /**
   * Tests checkJsAggregation when disabled.
   *
   * @covers ::checkJsAggregation
   */
  public function testCheckJsAggregationDisabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['js.preprocess' => FALSE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkJsAggregation',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'JS_AGGREGATION_DISABLED',
      $results[0]['code']
    );
  }

  /**
   * Tests checkJsAggregation when enabled.
   *
   * @covers ::checkJsAggregation
   */
  public function testCheckJsAggregationEnabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['js.preprocess' => TRUE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkJsAggregation',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(0, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'JS_AGGREGATION_ENABLED',
      $results[0]['code']
    );
  }

  /**
   * Tests checkGzipCompression when disabled.
   *
   * @covers ::checkGzipCompression
   */
  public function testCheckGzipCompressionDisabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['css.compress' => FALSE, 'js.compress' => TRUE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $notices = 0;
    $this->invokeProtectedMethod(
      'checkGzipCompression',
      [$config, &$results, &$notices]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $notices);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('GZIP_DISABLED', $results[0]['code']);
    $this->assertEquals('notice', $results[0]['severity']);
  }

  /**
   * Tests checkGzipCompression when enabled.
   *
   * @covers ::checkGzipCompression
   */
  public function testCheckGzipCompressionEnabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['css.compress' => TRUE, 'js.compress' => TRUE],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $notices = 0;
    $this->invokeProtectedMethod(
      'checkGzipCompression',
      [$config, &$results, &$notices]
    );

    $this->assertCount(0, $results);
    $this->assertEquals(0, $notices);
  }

  /**
   * Tests checkFast404Configuration when enabled.
   *
   * @covers ::checkFast404Configuration
   */
  public function testCheckFast404ConfigurationEnabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['fast_404' => ['enabled' => TRUE]],
    );

    $results = [];
    $warnings = 0;
    $this->invokeProtectedMethod(
      'checkFast404Configuration',
      [&$results, &$warnings]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(0, $warnings);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('FAST_404_ENABLED', $results[0]['code']);
    $this->assertEquals('info', $results[0]['severity']);
  }

  /**
   * Tests checkFast404Configuration when disabled.
   *
   * @covers ::checkFast404Configuration
   */
  public function testCheckFast404ConfigurationDisabled(): void {
    $this->setupConfigFactory(
      systemPerformance: ['fast_404' => ['enabled' => FALSE]],
    );

    $results = [];
    $warnings = 0;
    $this->invokeProtectedMethod(
      'checkFast404Configuration',
      [&$results, &$warnings]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $warnings);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('FAST_404_DISABLED', $results[0]['code']);
    $this->assertEquals('warning', $results[0]['severity']);
  }

  /**
   * Tests scanDirectoryForIssues with PHP files containing debug code.
   *
   * @covers ::scanDirectoryForIssues
   * @covers ::scanFileForPatterns
   */
  public function testScanDirectoryForIssuesDetectsDebugCode(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_debug_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $phpContent = '<?php
function my_function() {
  dpm($variable);
  var_dump($data);
}';
    file_put_contents($tempDir . '/test_debug.php', $phpContent);

    $projectRoot = sys_get_temp_dir();

    $result = $this->invokeProtectedMethod(
      'scanDirectoryForIssues',
      [$tempDir, $projectRoot, []]
    );

    $this->assertGreaterThanOrEqual(1, $result['files_scanned']);
    $this->assertNotEmpty($result['issues']);

    $codes = array_column($result['issues'], 'code');
    $this->assertContains('DEBUG_DPM', $codes);
    $this->assertContains('DEBUG_VAR_DUMP', $codes);

    // Cleanup.
    unlink($tempDir . '/test_debug.php');
    rmdir($tempDir);
  }

  /**
   * Tests scanDirectoryForIssues with Twig files.
   *
   * @covers ::scanDirectoryForIssues
   */
  public function testScanDirectoryForIssuesDetectsTwigDebug(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_twig_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $twigContent = '<div>{{ dump(content) }}</div>';
    file_put_contents(
      $tempDir . '/test_template.html.twig',
      $twigContent
    );

    $projectRoot = sys_get_temp_dir();

    $result = $this->invokeProtectedMethod(
      'scanDirectoryForIssues',
      [$tempDir, $projectRoot, []]
    );

    $this->assertGreaterThanOrEqual(1, $result['files_scanned']);
    $codes = array_column($result['issues'], 'code');
    $this->assertContains('TWIG_DEBUG_DUMP', $codes);

    // Cleanup.
    unlink($tempDir . '/test_template.html.twig');
    rmdir($tempDir);
  }

  /**
   * Tests scanFileForPatterns returns empty for unreadable files.
   *
   * @covers ::scanFileForPatterns
   */
  public function testScanFileForPatternsUnreadableFile(): void {
    $result = $this->invokeProtectedMethod(
      'scanFileForPatterns',
      ['/nonexistent/file.php', '/tmp', []]
    );

    $this->assertEmpty($result);
  }

  /**
   * Characterization pin: pattern flags, ordering and issue shape.
   *
   * @covers ::scanFileForPatterns
   */
  public function testScanFileForPatternsPinsFlagsAndIssueShape(): void {
    $file = sys_get_temp_dir() . '/audit_pin_' . uniqid() . '.php';
    file_put_contents($file, implode("\n", [
      '<?php',
      'class Pin {',
      '  function a() {',
      '    dpm($x);',
      '    dpm($y);',
      '  }',
      '  function b() {',
      '    $c = [\'contexts\' => [\'user\']];',
      '    dpm($z);',
      '  }',
      '  // TODO later dpm($w);',
      '  // audit-ignore: PIN_PLAIN -- fine here',
      '  function c() { dpm($v); }',
      '}',
    ]));
    $set = static fn(string $category, array $patterns): array => ['patterns' => $patterns, 'category' => $category];
    $pattern_sets = [
      $set('cache', [
        'max_age_zero' => ['pattern' => '/dpm\(/', 'severity' => 'error', 'code' => 'PIN_PLAIN'],
        'kill_switch' => [
          'pattern' => '/dpm\(/',
          'severity' => 'warning',
          'code' => 'PIN_CTX',
          'requires_no_cache_context_in_method' => TRUE,
        ],
        'cache_disable_assignment' => [
          'pattern' => '/dpm\(/',
          'severity' => 'notice',
          'code' => 'PIN_CLASS',
          'requires_no_cache_in_class' => TRUE,
        ],
      ]),
      $set('debug', [
        'max_age_zero' => [
          'pattern' => '/TODO/',
          'severity' => 'notice',
          'code' => 'PIN_COMMENT',
          'matches_comments' => TRUE,
        ],
        'kill_switch' => ['pattern' => '/nomatch/', 'severity' => 'error', 'code' => 'PIN_NONE'],
      ]),
    ];

    $issues = $this->invokeProtectedMethod('scanFileForPatterns', [$file, sys_get_temp_dir(), $pattern_sets]);
    unlink($file);

    $summary = array_map(
      static fn(array $issue): string => implode(':', [
        $issue['pattern_id'], $issue['line'], $issue['severity'], $issue['code'], $issue['category'],
      ]) . (isset($issue['acknowledged']) ? ':' . $issue['acknowledged'] : ''),
      $issues,
    );
    $this->assertSame([
      'max_age_zero:4:error:PIN_PLAIN:cache',
      'max_age_zero:5:error:PIN_PLAIN:cache',
      'max_age_zero:9:error:PIN_PLAIN:cache',
      'max_age_zero:13:error:PIN_PLAIN:cache:fine here',
      'kill_switch:13:warning:PIN_CTX:cache',
      'cache_disable_assignment:4:notice:PIN_CLASS:cache',
      'cache_disable_assignment:5:notice:PIN_CLASS:cache',
      'cache_disable_assignment:9:notice:PIN_CLASS:cache',
      'cache_disable_assignment:13:notice:PIN_CLASS:cache',
      'max_age_zero:11:notice:PIN_COMMENT:debug',
    ], $summary);
    $this->assertSame([
      'file' => str_replace(sys_get_temp_dir() . '/', '', $file),
      'line' => 4,
      'pattern_id' => 'max_age_zero',
      'severity' => 'error',
      'code' => 'PIN_PLAIN',
      'message' => 'Cache max-age set to 0 disables caching completely',
      'recommendation' => 'Use lazy_builder for dynamic parts instead of disabling cache entirely',
      'code_context' => [
        'lines' => [
          ['number' => 2, 'content' => 'class Pin {', 'is_highlight' => FALSE],
          ['number' => 3, 'content' => '  function a() {', 'is_highlight' => FALSE],
          ['number' => 4, 'content' => '    dpm($x);', 'is_highlight' => TRUE],
          ['number' => 5, 'content' => '    dpm($y);', 'is_highlight' => FALSE],
          ['number' => 6, 'content' => '  }', 'is_highlight' => FALSE],
        ],
        'highlight_line' => 4,
      ],
      'category' => 'cache',
    ], $issues[0]);
  }

  /**
   * Tests scanFileForPatterns detects cache patterns in PHP.
   *
   * @covers ::scanFileForPatterns
   */
  public function testScanFileForPatternsCacheIssues(): void {
    $tempDir = sys_get_temp_dir() . '/test_cache_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $content = '<?php
$build = [\'#cache\' => [\'max-age\' => 0]];
';
    $file = $tempDir . '/cache_test.php';
    file_put_contents($file, $content);

    $patternSets = [
      [
        'patterns' => [
          'max_age_zero' => [
            'pattern' => '/[\'"]#cache[\'"]\s*=>\s*\[\s*[\'"]max-age[\'"]\s*=>\s*0\s*[,\]]/',
            'severity' => 'error',
            'code' => 'CACHE_MAX_AGE_ZERO',
            'message' => 'Cache max-age set to 0',
            'recommendation' => 'Use lazy_builder',
          ],
        ],
        'category' => 'cache',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'scanFileForPatterns',
      [$file, sys_get_temp_dir(), $patternSets]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals('CACHE_MAX_AGE_ZERO', $result[0]['code']);
    $this->assertEquals('cache', $result[0]['category']);
    $this->assertArrayHasKey('code_context', $result[0]);

    // Cleanup.
    unlink($file);
    rmdir($tempDir);
  }

  /**
   * Tests scanDirectoriesForPerfPatterns with non-existent directory.
   *
   * @covers ::scanDirectoriesForPerfPatterns
   */
  public function testScanDirectoriesForPerfPatternsNonexistentDir(): void {
    $result = $this->invokeProtectedMethod(
      'scanDirectoriesForPerfPatterns',
      [
        ['/nonexistent/path/modules'],
        '/nonexistent/path',
        [],
        FALSE,
      ]
    );

    $this->assertEquals(0, $result['files_scanned']);
    $this->assertEquals(0, $result['yml_files_scanned']);
    $this->assertEmpty($result['issues']);
  }

  /**
   * Tests scanDirectoriesForPerfPatterns with real files.
   *
   * @covers ::scanDirectoriesForPerfPatterns
   * @covers ::scanCodeFileForPerfPatterns
   */
  public function testScanDirectoriesForPerfPatternsDetectsIssues(): void {
    $tempRoot = sys_get_temp_dir() . '/test_perf_' . uniqid();
    $tempDir = $tempRoot . '/modules';
    mkdir($tempDir, 0777, TRUE);

    $content = '<?php
function example() {
  $result = node_load(1);
}';
    file_put_contents($tempDir . '/example.php', $content);

    $result = $this->invokeProtectedMethod(
      'scanDirectoriesForPerfPatterns',
      [
        ['modules'],
        $tempRoot,
        [],
        FALSE,
      ]
    );

    $this->assertGreaterThanOrEqual(1, $result['files_scanned']);
    $codes = array_column($result['issues'], 'code');
    $this->assertContains('DEPRECATED_NODE_LOAD', $codes);

    // Cleanup.
    unlink($tempDir . '/example.php');
    rmdir($tempDir);
    rmdir($tempRoot);
  }

  /**
   * Tests that LOAD_MULTIPLE_ALL skips config entity storages.
   *
   * @param string $code
   *   The PHP code, without the open tag.
   * @param array<int, int> $expected
   *   The lines where LOAD_MULTIPLE_ALL must be reported.
   *
   * @covers ::scanCodeFileForPerfPatterns
   * @covers ::isConfigEntityStorageCall
   * @dataProvider loadMultipleAllProvider
   */
  #[DataProvider('loadMultipleAllProvider')]
  public function testLoadMultipleAllSkipsConfigEntities(string $code, array $expected): void {
    $config_type = $this->createMock(ConfigEntityTypeInterface::class);
    $content_type = $this->createMock(ContentEntityTypeInterface::class);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getDefinition')->willReturnCallback(
      static fn(string $id): mixed => match ($id) {
        'image_style', 'user_role', 'search_api_index' => $config_type,
        'node' => $content_type,
        default => NULL,
      },
    );
    $this->setProtectedProperty('entityTypeManager', $entity_type_manager);
    $file = sys_get_temp_dir() . '/audit_load_multiple_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . $code . "\n");

    $issues = $this->invokeProtectedMethod('scanCodeFileForPerfPatterns', [$file, sys_get_temp_dir(), FALSE]);
    unlink($file);

    $lines = array_column(array_filter($issues, static fn(array $issue): bool => $issue['code'] === 'LOAD_MULTIPLE_ALL'), 'line');
    $this->assertSame($expected, array_values($lines));
  }

  /**
   * Data provider for testLoadMultipleAllSkipsConfigEntities().
   *
   * @return array<string, array{string, array<int, int>}>
   *   The code and the reported lines.
   */
  public static function loadMultipleAllProvider(): array {
    $etm = '$this->entityTypeManager';
    return [
      'config, chained' => ["\$styles = {$etm}->getStorage('image_style')->loadMultiple();", []],
      'content, chained' => ["\$nodes = {$etm}->getStorage('node')->loadMultiple();", [2]],
      'config, chained over lines' => ["\$roles = {$etm}\n  ->getStorage('user_role')\n  ->loadMultiple();", []],
      'config, variable' => ["\$s = {$etm}->getStorage('search_api_index');\n\$indexes = \$s->loadMultiple();", []],
      'content, variable' => ["\$s = {$etm}->getStorage('node');\n\$nodes = \$s->loadMultiple();", [3]],
      'config, injected property' => [
        "\$this->roleStorage = \$entity_type_manager->getStorage('user_role');\n\$roles = \$this->roleStorage->loadMultiple();", [],
      ],
      'variable reassigned to content' => [
        "\$s = {$etm}->getStorage('image_style');\n\$s = {$etm}->getStorage('node');\n\$all = \$s->loadMultiple();", [4],
      ],
      'config chain on the previous line' => [
        "\$a = {$etm}->getStorage('image_style')->loadMultiple();\n\$b = \$nodes->loadMultiple();", [3],
      ],
      'dynamic entity type' => ["\$all = {$etm}->getStorage(\$type)->loadMultiple();", [2]],
      'unknown entity type' => ["\$all = {$etm}->getStorage('foo')->loadMultiple();", [2]],
      'unresolved variable' => ["\$all = \$storage->loadMultiple();", [2]],
      'id list' => ["\$nodes = {$etm}->getStorage('node')->loadMultiple(\$ids);", []],
    ];
  }

  /**
   * Tests which unpaginated queries QUERY_NO_RANGE and DB_SELECT_NO_LIMIT skip.
   *
   * @param string $code
   *   The PHP code, without the open tag.
   * @param array<int, int> $expected
   *   The lines where a missing range must be reported.
   *
   * @covers ::lacksPaginationInContext
   * @covers ::isQueryBoundedById
   * @dataProvider unpaginatedQueryProvider
   */
  #[DataProvider('unpaginatedQueryProvider')]
  public function testUnpaginatedQueries(string $code, array $expected): void {
    $node = $this->createMock(ContentEntityTypeInterface::class);
    $node->method('getKey')->willReturnMap([['id', 'nid'], ['uuid', 'uuid']]);
    $node->method('getBaseTable')->willReturn('node');
    $node->method('getDataTable')->willReturn('node_field_data');
    $term = $this->createMock(ContentEntityTypeInterface::class);
    $term->method('getKey')->willReturnMap([['id', 'tid'], ['uuid', 'uuid']]);
    $term->method('getBaseTable')->willReturn('taxonomy_term_data');
    $term->method('getDataTable')->willReturn('taxonomy_term_field_data');
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $definitions = ['node' => $node, 'taxonomy_term' => $term];
    $entity_type_manager->method('getDefinition')->willReturnCallback(static fn(string $id): mixed => $definitions[$id] ?? NULL);
    $entity_type_manager->method('getDefinitions')->willReturn($definitions);
    $this->setProtectedProperty('entityTypeManager', $entity_type_manager);
    $file = sys_get_temp_dir() . '/audit_query_range_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . $code . "\n");

    $issues = $this->invokeProtectedMethod('scanCodeFileForPerfPatterns', [$file, sys_get_temp_dir(), FALSE]);
    unlink($file);

    $codes = ['QUERY_NO_RANGE', 'DB_SELECT_NO_LIMIT'];
    $lines = array_column(array_filter($issues, static fn(array $issue): bool => in_array($issue['code'], $codes, TRUE)), 'line');
    $this->assertSame($expected, array_values($lines));
  }

  /**
   * Data provider for testUnpaginatedQueries().
   *
   * @return array<string, array{string, array<int, int>}>
   *   The code and the reported lines.
   */
  public static function unpaginatedQueryProvider(): array {
    $node_query = '$ids = \\Drupal::entityQuery(\'node\')->accessCheck(TRUE)';
    $db = '$r = \\Drupal::database()->select(\'node_field_data\', \'n\')->fields(\'n\', [\'title\'])';
    return [
      'bundle condition' => ["{$node_query}->condition('type', 'page')->execute();", [2]],
      'author is not the node id' => ["{$node_query}->condition('uid', \$uid)->execute();", [2]],
      'vocabulary is not the term id' => [
        "\$ids = \\Drupal::entityQuery('taxonomy_term')->condition('vid', 'tags')->accessCheck(TRUE)->execute();", [2],
      ],
      'id with a range operator' => ["{$node_query}->condition('nid', \$nid, '>')->execute();", [2]],
      'database select by author' => ["{$db}->condition('n.uid', \$uid)->execute()->fetchCol();", [2]],
      'first row of an unbounded select' => ["{$db}->execute()->fetchField();", [2]],
      'id of a table that is not an entity' => [
        "\$r = \\Drupal::database()->select('my_log', 'l')->fields('l')->condition('l.id', \$id)->execute();", [2],
      ],
      'range of the next query' => ["{$node_query}->execute();\n\$q = \$storage->getQuery()->range(0, 10);", [2]],
      'with range' => ["{$node_query}->range(0, 50)->execute();", []],
      'entity count' => ["\$n = \\Drupal::entityQuery('node')->accessCheck(TRUE)->count()->execute();", []],
      'database count' => ["{$db}->countQuery()->execute()->fetchField();", []],
      'node id' => ["{$node_query}->condition('nid', \$nid)->execute();", []],
      'uuid' => ["{$node_query}->condition('uuid', \$uuid, '=')->execute();", []],
      'list of ids from a storage' => [
        "\$ids = \$this->entityTypeManager->getStorage('node')->getQuery()->condition('nid', \$ids, 'IN')->accessCheck(TRUE)->execute();", [],
      ],
      'term id through a storage variable' => [
        "\$s = \$etm->getStorage('taxonomy_term');\n\$ids = \$s->getQuery()->condition('tid', \$tid)->accessCheck(TRUE)->execute();", [],
      ],
      'database select by node id' => ["{$db}->condition('n.nid', \$nid)->execute()->fetchField();", []],
    ];
  }

  /**
   * Tests that SAVE_IN_LOOP skips configuration object saves.
   *
   * @param array<int, string> $code
   *   The PHP code lines, without the open tag.
   * @param array<int, int> $expected
   *   The lines where SAVE_IN_LOOP must be reported.
   *
   * @covers ::scanCodeFileForPerfPatterns
   * @covers ::isConfigObjectSave
   * @dataProvider saveInLoopProvider
   */
  #[DataProvider('saveInLoopProvider')]
  public function testSaveInLoopSkipsConfigObjects(array $code, array $expected): void {
    $file = sys_get_temp_dir() . '/audit_save_loop_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . implode("\n", $code) . "\n");

    $issues = $this->invokeProtectedMethod('scanCodeFileForPerfPatterns', [$file, sys_get_temp_dir(), FALSE]);
    unlink($file);

    $lines = array_column(array_filter($issues, static fn(array $issue): bool => $issue['code'] === 'SAVE_IN_LOOP'), 'line');
    $this->assertSame($expected, array_values($lines));
  }

  /**
   * Data provider for testSaveInLoopSkipsConfigObjects().
   *
   * @return array<string, array{array<int, string>, array<int, int>}>
   *   The code lines and the reported lines.
   */
  public static function saveInLoopProvider(): array {
    return [
      'config, chained' => [[
        'foreach ($names as $name) {',
        '  $this->configFactory->getEditable($name)->set(\'langcode\', $langcode)->save();',
        '}',
      ], [],
      ],
      'config, chained over lines' => [[
        'foreach ($names as $name) {',
        '  \Drupal::configFactory()->getEditable($name)',
        '    ->set(\'langcode\', $langcode)',
        '    ->save();',
        '}',
      ], [],
      ],
      'config, variable' => [[
        'foreach ($names as $name) {',
        '  $config = $this->configFactory->getEditable($name);',
        '  $config->set(\'langcode\', $langcode);',
        '  $config->save();',
        '}',
      ], [],
      ],
      'config form' => [[
        'foreach ($values as $key => $value) {',
        '  $this->config(\'mymodule.settings\')->set($key, $value)->save();',
        '}',
      ], [],
      ],
      'entity' => [[
        'foreach ($nodes as $node) {',
        '  $node->set(\'status\', 1);',
        '  $node->save();',
        '}',
      ], [4],
      ],
      'variable reassigned to an entity' => [[
        '$config = $this->configFactory->getEditable(\'mymodule.settings\');',
        'foreach ($items as $item) {',
        '  $config = $storage->create([\'title\' => $item]);',
        '  $config->save();',
        '}',
      ], [5],
      ],
      'entity chained after a config line' => [[
        'foreach ($items as $item) {',
        '  $this->configFactory->getEditable($item)->delete();',
        '  $storage->create([\'title\' => $item])->save();',
        '}',
      ], [4],
      ],
      'entity outside a loop' => [['$node->save();'], []],
    ];
  }

  /**
   * Tests that STATIC_SERVICE_IN_LOOP skips service IDs that change per loop.
   *
   * @param array<int, string> $code
   *   The PHP code lines, without the open tag.
   * @param array<int, int> $expected
   *   The lines where STATIC_SERVICE_IN_LOOP must be reported.
   *
   * @covers ::scanCodeFileForPerfPatterns
   * @covers ::hasLoopDependentServiceArgument
   * @dataProvider staticServiceInLoopProvider
   */
  #[DataProvider('staticServiceInLoopProvider')]
  public function testStaticServiceInLoop(array $code, array $expected): void {
    $file = sys_get_temp_dir() . '/audit_service_loop_' . uniqid() . '.module';
    file_put_contents($file, "<?php\n" . implode("\n", $code) . "\n");

    $issues = $this->invokeProtectedMethod('scanCodeFileForPerfPatterns', [$file, sys_get_temp_dir(), FALSE]);
    unlink($file);

    $lines = array_column(array_filter($issues, static fn(array $issue): bool => $issue['code'] === 'STATIC_SERVICE_IN_LOOP'), 'line');
    $this->assertSame($expected, array_values($lines));
  }

  /**
   * Data provider for testStaticServiceInLoop().
   *
   * @return array<string, array{array<int, string>, array<int, int>}>
   *   The code lines and the reported lines.
   */
  public static function staticServiceInLoopProvider(): array {
    return [
      'id built from the loop key' => [[
        'foreach ($component_list as $type => $name_list) {',
        '  $manager = \Drupal::service(\'extension.list.\' . $type);',
        '}',
      ], [],
      ],
      'id from the loop value' => [[
        'foreach ($service_ids as $service_id) {',
        '  \Drupal::service($service_id)->reset();',
        '}',
      ], [],
      ],
      'cache bin assigned in the loop' => [[
        'foreach ($items as $item) {',
        '  $bin = $item[\'bin\'];',
        '  \Drupal::cache($bin)->delete($item[\'cid\']);',
        '}',
      ], [],
      ],
      'literal id' => [[
        'foreach ($items as $item) {',
        '  $date = \Drupal::service(\'date.formatter\')->format($item);',
        '}',
      ], [3],
      ],
      'id defined before the loop' => [[
        '$service_id = \'date.formatter\';',
        'foreach ($items as $item) {',
        '  $date = \Drupal::service($service_id)->format($item);',
        '}',
      ], [4],
      ],
      'wrapper without argument' => [[
        'foreach ($items as $item) {',
        '  $user = \Drupal::currentUser();',
        '}',
      ], [3],
      ],
      'outer loop variable in an inner loop' => [[
        'foreach ($types as $type) {',
        '  foreach ($items as $item) {',
        '    \Drupal::service(\'plugin.manager.\' . $type)->clearCachedDefinitions();',
        '  }',
        '}',
      ], [4],
      ],
    ];
  }

  /**
   * Tests that LOAD_BY_PROPERTIES depends on the site's query access rules.
   *
   * @param array<string, mixed> $site
   *   The site setup: 'node_grants' (bool), 'handlers' (handler class by
   *   entity type ID) and 'listeners' (event names with subscribers).
   * @param string $storage
   *   The code that gets the storage, e.g. "getStorage('node')".
   * @param bool $expected
   *   Whether LOAD_BY_PROPERTIES must be reported.
   *
   * @covers ::storageCallHasQueryAccess
   * @covers ::getQueryAccessEntityTypes
   * @covers ::hasActiveQueryAccessHandler
   * @dataProvider loadByPropertiesQueryAccessProvider
   */
  #[DataProvider('loadByPropertiesQueryAccessProvider')]
  public function testLoadByPropertiesQueryAccess(array $site, string $storage, bool $expected): void {
    $definitions = [];
    foreach (['node', 'taxonomy_term', 'commerce_product'] as $id) {
      $handler = $site['handlers'][$id] ?? 'Drupal\entity\QueryAccess\EventOnlyQueryAccessHandler';
      $definition = $this->createMock(EntityTypeInterface::class);
      $definition->method('id')->willReturn($id);
      $definition->method('hasHandlerClass')->willReturn(TRUE);
      $definition->method('getHandlerClass')->willReturn($handler);
      $definitions[$id] = $definition;
    }
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getDefinitions')->willReturn($definitions);
    $this->setProtectedProperty('entityTypeManager', $entity_type_manager);
    $this->moduleHandler->method('hasImplementations')->willReturnCallback(
      static fn(string $hook): bool => $hook === 'query_node_access_alter' || ($hook === 'node_grants' && $site['node_grants']),
    );
    $dispatcher = $this->createMock(EventDispatcherInterface::class);
    $dispatcher->method('hasListeners')->willReturnCallback(
      static fn(string $event): bool => in_array($event, $site['listeners'], TRUE),
    );
    $this->setProtectedProperty('eventDispatcher', $dispatcher);
    $file = sys_get_temp_dir() . '/audit_load_by_properties_' . uniqid() . '.php';
    $code = [
      'class TermController extends ControllerBase {',
      '  public function view($name) {',
      '    $items = $this->entityTypeManager()->' . $storage . '->loadByProperties([\'name\' => $name]);',
      '  }',
      '}',
    ];
    file_put_contents($file, "<?php\n" . implode("\n", $code) . "\n");

    $issues = $this->invokeProtectedMethod('scanCodeFileForPerfPatterns', [$file, sys_get_temp_dir(), FALSE]);
    unlink($file);

    $this->assertSame($expected, in_array('LOAD_BY_PROPERTIES', array_column($issues, 'code'), TRUE));
  }

  /**
   * Data provider for testLoadByPropertiesQueryAccess().
   *
   * @return array<string, array{array<string, mixed>, string, bool}>
   *   The site setup, the storage code and whether the issue is reported.
   */
  public static function loadByPropertiesQueryAccessProvider(): array {
    $none = ['node_grants' => FALSE, 'handlers' => [], 'listeners' => []];
    $grants = ['node_grants' => TRUE] + $none;
    $product_handler = ['handlers' => ['commerce_product' => 'Drupal\entity\QueryAccess\QueryAccessHandler']] + $none;
    $term_listener = ['listeners' => ['entity.query_access.taxonomy_term']] + $none;
    return [
      'no query access, node' => [$none, "getStorage('node')", FALSE],
      'no query access, unresolved storage' => [$none, 'getStorage($type)', FALSE],
      'node grants, node' => [$grants, "getStorage('node')", TRUE],
      'node grants, term' => [$grants, "getStorage('taxonomy_term')", FALSE],
      'node grants, unresolved storage' => [$grants, 'getStorage($type)', TRUE],
      'query access handler, product' => [$product_handler, "getStorage('commerce_product')", TRUE],
      'event-only handler with a subscriber, term' => [$term_listener, "getStorage('taxonomy_term')", TRUE],
      'event-only handler without subscribers, product' => [$term_listener, "getStorage('commerce_product')", FALSE],
    ];
  }

  /**
   * Tests when MARKUP_WITHOUT_CACHE is reported.
   *
   * @param array<int, string> $code
   *   The PHP code lines, without the open tag.
   * @param bool $expected
   *   Whether MARKUP_WITHOUT_CACHE must be reported.
   *
   * @covers ::scanFileForPatterns
   * @covers ::hasCacheMetadataInClass
   * @dataProvider markupWithoutCacheProvider
   */
  #[DataProvider('markupWithoutCacheProvider')]
  public function testMarkupWithoutCache(array $code, bool $expected): void {
    $patterns = (new \ReflectionClassConstant(PerformanceAnalyzer::class, 'CACHE_PROBLEM_PATTERNS'))->getValue();
    $file = sys_get_temp_dir() . '/audit_markup_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . implode("\n", $code) . "\n");

    $issues = $this->invokeProtectedMethod('scanFileForPatterns', [
      $file,
      sys_get_temp_dir(),
      [['patterns' => ['markup_only' => $patterns['markup_only']], 'category' => 'cache']],
    ]);
    unlink($file);

    $this->assertSame($expected, in_array('MARKUP_WITHOUT_CACHE', array_column($issues, 'code'), TRUE));
  }

  /**
   * Data provider for testMarkupWithoutCache().
   *
   * @return array<string, array{array<int, string>, bool}>
   *   The code lines and whether the issue is reported.
   */
  public static function markupWithoutCacheProvider(): array {
    $return = '    return [\'#markup\' => $this->summary($node)];';
    $controller = static fn(array $body): array => array_merge(
      ['class NodeSummaryController extends ControllerBase {', '  public function view($node) {'],
      $body,
      ['  }', '}'],
    );
    $return = $return;
    return [
      'dynamic markup in a controller' => [$controller([$return]), TRUE],
      'cache elsewhere in a comment' => [
        $controller(['    // Add \'#cache\' => [] later.', $return]), TRUE,
      ],
      'string literal' => [$controller(['    return [\'#markup\' => \'<hr>\'];']), FALSE],
      'translated literal' => [$controller(['    return [\'#markup\' => $this->t(\'No results.\')];']), FALSE],
      'cache in the class' => [
        $controller(['    $build[\'#cache\'][\'tags\'] = $node->getCacheTags();', $return]),
        FALSE,
      ],
      'cacheable metadata' => [
        $controller(['    CacheableMetadata::createFromObject($node)->applyTo($build);', $return]),
        FALSE,
      ],
      'cacheable dependency' => [
        $controller(['    $this->renderer->addCacheableDependency($build, $node);', $return]),
        FALSE,
      ],
      'markup value object' => [[
        'final class Badge implements MarkupInterface, RenderableInterface {',
        '  public function toRenderable(): array {',
        '    return [\'#markup\' => $this];',
        '  }',
        '}',
      ], FALSE,
      ],
    ];
  }

  /**
   * Tests that max-age 0 is a notice in controllers of admin routes only.
   *
   * @param array<int, array{string, string, bool}> $routes
   *   Routes as [default key, handler, is admin].
   * @param string $class
   *   The class declaration line of the scanned file.
   * @param string $expected
   *   The expected severity of CACHE_MAX_AGE_ZERO.
   *
   * @covers ::scanFileForPatterns
   * @covers ::isAdminRouteController
   * @covers ::getAdminControllers
   * @dataProvider maxAgeZeroOnAdminRoutesProvider
   */
  #[DataProvider('maxAgeZeroOnAdminRoutesProvider')]
  public function testMaxAgeZeroOnAdminRoutes(array $routes, string $class, string $expected): void {
    $route_objects = [];
    foreach ($routes as $index => [$key, $handler, $is_admin]) {
      $route_objects['route_' . $index] = new Route('/path' . $index, [$key => $handler], [], ['_admin_route' => $is_admin]);
    }
    $route_provider = $this->createMock(RouteProviderInterface::class);
    $route_provider->method('getAllRoutes')->willReturn(new \ArrayIterator($route_objects));
    $admin_context = $this->createMock(AdminContext::class);
    $admin_context->method('isAdminRoute')->willReturnCallback(static fn(Route $route): bool => (bool) $route->getOption('_admin_route'));
    $this->setProtectedProperty('routeProvider', $route_provider);
    $this->setProtectedProperty('adminContext', $admin_context);
    $patterns = (new \ReflectionClassConstant(PerformanceAnalyzer::class, 'CACHE_PROBLEM_PATTERNS'))->getValue();
    $file = sys_get_temp_dir() . '/audit_admin_route_' . uniqid() . '.php';
    file_put_contents($file, "<?php\n" . implode("\n", [
      'namespace Drupal\mymodule\Controller;',
      $class . ' {',
      '  public function report(): array {',
      '    return [\'#theme\' => \'table\', \'#cache\' => [\'max-age\' => 0]];',
      '  }',
      '}',
    ]) . "\n");

    $issues = $this->invokeProtectedMethod('scanFileForPatterns', [
      $file,
      sys_get_temp_dir(),
      [['patterns' => ['max_age_zero' => $patterns['max_age_zero']], 'category' => 'cache']],
    ]);
    unlink($file);

    $this->assertCount(1, $issues);
    $this->assertSame($expected, $issues[0]['severity']);
    $this->assertSame($expected === 'notice', str_contains($issues[0]['message'], 'administration route'));
  }

  /**
   * Data provider for testMaxAgeZeroOnAdminRoutes().
   *
   * @return array<string, array{array<int, array{string, string, bool}>, string, string}>
   *   The routes, the class declaration and the expected severity.
   */
  public static function maxAgeZeroOnAdminRoutesProvider(): array {
    $controller = '\Drupal\mymodule\Controller\ReportController::report';
    return [
      'only admin routes' => [
        [['_controller', $controller, TRUE], ['_controller', $controller . 'Csv', TRUE]],
        'class ReportController extends ControllerBase',
        'notice',
      ],
      'admin and public routes' => [
        [['_controller', $controller, TRUE], ['_controller', $controller, FALSE]],
        'class ReportController extends ControllerBase',
        'error',
      ],
      'only public routes' => [[['_controller', $controller, FALSE]], 'class ReportController', 'error'],
      'no route for the class' => [[['_controller', $controller, TRUE]], 'class StatsBlock extends BlockBase', 'error'],
      'admin form' => [
        [['_form', 'Drupal\mymodule\Controller\ReportFilterForm', TRUE]],
        'class ReportFilterForm extends FormBase',
        'notice',
      ],
      'service controller' => [[['_controller', 'mymodule.report:report', TRUE]], 'class ReportController', 'error'],
    ];
  }

  /**
   * Tests scanCodeFileForPerfPatterns for unreadable file.
   *
   * @covers ::scanCodeFileForPerfPatterns
   */
  public function testScanCodeFileForPerfPatternsUnreadable(): void {
    $result = $this->invokeProtectedMethod(
      'scanCodeFileForPerfPatterns',
      ['/nonexistent/file.php', '/tmp', FALSE]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests scanCodeFileForPerfPatterns skips S3 patterns when not enabled.
   *
   * @covers ::scanCodeFileForPerfPatterns
   */
  public function testScanCodeFileForPerfPatternsSkipsS3(): void {
    $tempDir = sys_get_temp_dir() . '/test_s3_skip_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $content = '<?php
$size = getimagesize($uri);
';
    $file = $tempDir . '/s3_test.php';
    file_put_contents($file, $content);

    // S3 disabled - should skip S3-related patterns.
    $result = $this->invokeProtectedMethod(
      'scanCodeFileForPerfPatterns',
      [$file, sys_get_temp_dir(), FALSE]
    );

    $codes = array_column($result, 'code');
    $this->assertNotContains('GETIMAGESIZE_REMOTE', $codes);

    // Cleanup.
    unlink($file);
    rmdir($tempDir);
  }

  /**
   * Tests scanCodeFileForPerfPatterns detects S3 patterns when enabled.
   *
   * @covers ::scanCodeFileForPerfPatterns
   */
  public function testScanCodeFileForPerfPatternsWithS3(): void {
    $tempDir = sys_get_temp_dir() . '/test_s3_on_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $content = '<?php
$size = getimagesize($uri);
';
    $file = $tempDir . '/s3_detect.php';
    file_put_contents($file, $content);

    // S3 enabled - should detect S3-related patterns.
    $result = $this->invokeProtectedMethod(
      'scanCodeFileForPerfPatterns',
      [$file, sys_get_temp_dir(), TRUE]
    );

    $codes = array_column($result, 'code');
    $this->assertContains('GETIMAGESIZE_REMOTE', $codes);

    // Cleanup.
    unlink($file);
    rmdir($tempDir);
  }

  /**
   * Tests isContextualPerfIssue with loop context required.
   *
   * @covers ::isContextualPerfIssue
   */
  public function testIsContextualPerfIssueRequiresLoop(): void {
    $lines = [
      'foreach ($items as $item) {',
      '  $node = \Drupal::entityTypeManager()->getStorage("node")->load($id);',
      '}',
    ];

    $patternInfo = ['requires_loop_context' => TRUE];
    // Line 2 is inside the loop.
    $result = $this->invokeProtectedMethod(
      'isContextualPerfIssue',
      [$patternInfo, $lines, 2]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isContextualPerfIssue with no range required.
   *
   * @covers ::isContextualPerfIssue
   */
  public function testIsContextualPerfIssueRequiresNoRange(): void {
    $lines = [
      '$query = \Drupal::entityQuery("node")',
      '  ->condition("status", 1)',
      '  ->execute();',
    ];

    $patternInfo = ['requires_no_range' => TRUE];
    $result = $this->invokeProtectedMethod(
      'isContextualPerfIssue',
      [$patternInfo, $lines, 1]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isContextualPerfIssue with no access check required.
   *
   * @covers ::isContextualPerfIssue
   */
  public function testIsContextualPerfIssueRequiresNoAccessCheck(): void {
    $lines = [
      '$query = \Drupal::entityQuery("node")',
      '  ->condition("status", 1)',
      '  ->execute();',
    ];

    $patternInfo = ['requires_no_access_check' => TRUE];
    $result = $this->invokeProtectedMethod(
      'isContextualPerfIssue',
      [$patternInfo, $lines, 1]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isContextualPerfIssue with query in body required.
   *
   * @covers ::isContextualPerfIssue
   */
  public function testIsContextualPerfIssueRequiresQueryInBody(): void {
    $lines = [
      'function my_preprocess_node(&$variables) {',
      '  $query = \Drupal::entityQuery("node");',
      '  $variables["nids"] = $query->execute();',
      '}',
    ];

    $patternInfo = ['requires_query_in_body' => TRUE];
    $result = $this->invokeProtectedMethod(
      'isContextualPerfIssue',
      [$patternInfo, $lines, 1]
    );
    $this->assertTrue($result);
  }

  /**
   * Tests isContextualPerfIssue with no context requirements.
   *
   * @covers ::isContextualPerfIssue
   */
  public function testIsContextualPerfIssueNoRequirements(): void {
    $patternInfo = [];
    $result = $this->invokeProtectedMethod(
      'isContextualPerfIssue',
      [$patternInfo, ['some code'], 1]
    );
    // Should return TRUE when no context is required.
    $this->assertTrue($result);
  }

  /**
   * Tests scanYmlFileForViewsCacheIssues detects no-cache views.
   *
   * @covers ::scanYmlFileForViewsCacheIssues
   */
  public function testScanYmlFileForViewsCacheIssues(): void {
    $tempDir = sys_get_temp_dir() . '/test_yml_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $ymlContent = "display:\n  default:\n    cache:\n      type: none\n";
    $file = $tempDir . '/views.view.test.yml';
    file_put_contents($file, $ymlContent);

    $result = $this->invokeProtectedMethod(
      'scanYmlFileForViewsCacheIssues',
      [$file, sys_get_temp_dir()]
    );

    $this->assertNotEmpty($result);
    $this->assertEquals('VIEWS_NO_CACHE', $result[0]['code']);
    $this->assertEquals('views', $result[0]['category']);
    $this->assertArrayHasKey('code_context', $result[0]);

    // Cleanup.
    unlink($file);
    rmdir($tempDir);
  }

  /**
   * Tests scanYmlFileForViewsCacheIssues returns empty for good config.
   *
   * @covers ::scanYmlFileForViewsCacheIssues
   */
  public function testScanYmlFileForViewsCacheIssuesNoIssues(): void {
    $tempDir = sys_get_temp_dir() . '/test_yml_ok_' . uniqid();
    mkdir($tempDir, 0777, TRUE);

    $ymlContent = "display:\n  default:\n    cache:\n      type: tag\n";
    $file = $tempDir . '/views.view.test.yml';
    file_put_contents($file, $ymlContent);

    $result = $this->invokeProtectedMethod(
      'scanYmlFileForViewsCacheIssues',
      [$file, sys_get_temp_dir()]
    );

    $this->assertEmpty($result);

    // Cleanup.
    unlink($file);
    rmdir($tempDir);
  }

  /**
   * Tests scanYmlFileForViewsCacheIssues with unreadable file.
   *
   * @covers ::scanYmlFileForViewsCacheIssues
   */
  public function testScanYmlFileForViewsCacheIssuesUnreadable(): void {
    $result = $this->invokeProtectedMethod(
      'scanYmlFileForViewsCacheIssues',
      ['/nonexistent/views.view.test.yml', '/tmp']
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests buildPerfPatternResults with issues.
   *
   * @covers ::buildPerfPatternResults
   */
  public function testBuildPerfPatternResultsWithIssues(): void {
    $scanResult = [
      'files_scanned' => 10,
      'yml_files_scanned' => 2,
      'issues' => [
        [
          'file' => 'web/modules/custom/test/src/Service.php',
          'line' => 42,
          'pattern_id' => 'n1_load',
          'severity' => 'error',
          'code' => 'N1_ENTITY_LOAD',
          'message' => 'Entity load in loop',
          'recommendation' => 'Use loadMultiple()',
          'code_context' => [
            'lines' => [],
            'highlight_line' => 42,
          ],
          'category' => 'n1_queries',
        ],
        [
          'file' => 'web/modules/custom/test/src/Service.php',
          'line' => 55,
          'pattern_id' => 'deprecated_node_load',
          'severity' => 'warning',
          'code' => 'DEPRECATED_NODE_LOAD',
          'message' => 'node_load() deprecated',
          'recommendation' => 'Use entityTypeManager',
          'code_context' => [
            'lines' => [],
            'highlight_line' => 55,
          ],
          'category' => 'deprecated',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPerfPatternResults',
      [$scanResult, ['web/modules/custom']]
    );

    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertCount(2, $result['results']);
    $this->assertEquals(10, $result['stats']['files_scanned']);
    $this->assertEquals(2, $result['stats']['yml_files_scanned']);
    $this->assertEquals(2, $result['stats']['issues_found']);
    $this->assertArrayHasKey('n1_queries', $result['stats']['categories']);
    $this->assertArrayHasKey('deprecated', $result['stats']['categories']);
  }

  /**
   * Tests buildPerfPatternResults with no issues.
   *
   * @covers ::buildPerfPatternResults
   */
  public function testBuildPerfPatternResultsNoIssues(): void {
    $scanResult = [
      'files_scanned' => 15,
      'yml_files_scanned' => 3,
      'issues' => [],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPerfPatternResults',
      [$scanResult, ['web/modules/custom']]
    );

    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('NO_PERF_ISSUES', $result['results'][0]['code']);
  }

  /**
   * Tests buildProductionIssueDescription with recommendation.
   *
   * @covers ::buildProductionIssueDescription
   */
  public function testBuildProductionIssueDescriptionWithRecommendation(): void {
    $result = $this->invokeProtectedMethod(
      'buildProductionIssueDescription',
      [
        'Error message.',
        ['recommendation' => 'Fix this.'],
      ]
    );

    $this->assertEquals('Error message. Fix this.', $result);
  }

  /**
   * Tests buildProductionIssueDescription with fix detail.
   *
   * @covers ::buildProductionIssueDescription
   */
  public function testBuildProductionIssueDescriptionWithFix(): void {
    $result = $this->invokeProtectedMethod(
      'buildProductionIssueDescription',
      [
        'Twig debug is on.',
        ['fix' => 'Set debug: false'],
      ]
    );

    $this->assertEquals(
      'Twig debug is on. Set debug: false',
      $result
    );
  }

  /**
   * Tests buildProductionIssueDescription without extra details.
   *
   * @covers ::buildProductionIssueDescription
   */
  public function testBuildProductionIssueDescriptionPlain(): void {
    $result = $this->invokeProtectedMethod(
      'buildProductionIssueDescription',
      ['Just a message.', []]
    );

    $this->assertEquals('Just a message.', $result);
  }

  /**
   * Tests buildSingleProductionIssue produces expected structure.
   *
   * @covers ::buildSingleProductionIssue
   */
  public function testBuildSingleProductionIssue(): void {
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function ($params) {
        return $params;
      });

    $resultItem = [
      'severity' => 'error',
      'code' => 'ERROR_DISPLAY_VISIBLE',
      'message' => 'Errors are visible',
      'details' => [
        'setting' => 'system.logging.error_level',
        'value' => 'all',
        'is_production_safe' => FALSE,
        'recommended' => 'hide',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSingleProductionIssue',
      [$resultItem]
    );

    $this->assertEquals('error', $result['severity']);
    $this->assertEquals(
      'ERROR_DISPLAY_VISIBLE',
      $result['code']
    );
    $this->assertEquals(
      'Error Display Visible',
      $result['label']
    );
    $this->assertEquals(
      'system.logging.error_level',
      $result['file']
    );
    $this->assertContains('logging', $result['tags']);
    $this->assertContains('production', $result['tags']);
  }

  /**
   * Tests buildSingleProductionIssue for module issue.
   *
   * @covers ::buildSingleProductionIssue
   */
  public function testBuildSingleProductionIssueModule(): void {
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function ($params) {
        return $params;
      });

    $resultItem = [
      'severity' => 'warning',
      'code' => 'DEVEL_MODULE_ENABLED',
      'message' => 'Devel module is enabled',
      'details' => [
        'module' => 'devel',
        'is_production_safe' => FALSE,
        'recommendation' => 'Disable with drush pm:uninstall devel',
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSingleProductionIssue',
      [$resultItem]
    );

    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('devel', $result['file']);
    $this->assertContains('modules', $result['tags']);
  }

  /**
   * Tests buildDevModuleRows with no dev modules.
   *
   * @covers ::buildDevModuleRows
   */
  public function testBuildDevModuleRowsNoneEnabled(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);

    $results = [
      [
        'severity' => 'info',
        'code' => 'ERROR_DISPLAY_HIDDEN',
        'message' => 'Hidden',
        'details' => [],
      ],
    ];

    $rows = $this->invokeProtectedMethod(
      'buildDevModuleRows',
      [$results]
    );

    // Should produce 3 rows (Devel, Kint, Webprofiler).
    $this->assertCount(3, $rows);
  }

  /**
   * Tests buildDevModuleRows with devel enabled.
   *
   * @covers ::buildDevModuleRows
   */
  public function testBuildDevModuleRowsWithDevel(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#markup' => 'cell']);

    $results = [
      [
        'severity' => 'warning',
        'code' => 'DEVEL_MODULE_ENABLED',
        'message' => 'Devel is enabled',
        'details' => ['module' => 'devel'],
      ],
    ];

    $rows = $this->invokeProtectedMethod(
      'buildDevModuleRows',
      [$results]
    );

    // Still 3 rows for all 3 modules.
    $this->assertCount(3, $rows);
  }

  /**
   * Tests buildErrorDisplayRow when hidden.
   *
   * @covers ::buildErrorDisplayRow
   */
  public function testBuildErrorDisplayRowHidden(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text) {
        return ['text' => $text];
      });

    $results = [
      [
        'severity' => 'info',
        'code' => 'ERROR_DISPLAY_HIDDEN',
        'message' => 'Error messages are hidden',
        'details' => [
          'setting' => 'system.logging.error_level',
          'value' => 'hide',
        ],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildErrorDisplayRow',
      [$results]
    );

    $this->assertArrayHasKey('cells', $row);
    // First cell is 'Error Display'.
    $this->assertEquals('Error Display', $row['cells'][0]);
    // Third cell is the note.
    $this->assertEquals('Correctly hidden', $row['cells'][2]);
  }

  /**
   * Tests buildErrorDisplayRow when visible.
   *
   * @covers ::buildErrorDisplayRow
   */
  public function testBuildErrorDisplayRowVisible(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text) {
        return ['text' => $text];
      });

    $results = [
      [
        'severity' => 'error',
        'code' => 'ERROR_DISPLAY_VISIBLE',
        'message' => 'Error messages visible',
        'details' => [
          'setting' => 'system.logging.error_level',
          'value' => 'verbose',
        ],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildErrorDisplayRow',
      [$results]
    );

    $this->assertArrayHasKey('cells', $row);
    $this->assertEquals('Visible to users', $row['cells'][2]);
  }

  /**
   * Tests buildTwigSettingRow when disabled.
   *
   * @covers ::buildTwigSettingRow
   */
  public function testBuildTwigSettingRowDisabled(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text) {
        return ['text' => $text];
      });

    $results = [
      [
        'severity' => 'info',
        'code' => 'TWIG_DEBUG_DISABLED',
        'message' => 'Twig debug disabled',
        'details' => [],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildTwigSettingRow',
      [
        $results,
        'TWIG_DEBUG',
        'Twig Debug',
        'error',
        'Exposes template paths',
      ]
    );

    $this->assertArrayHasKey('cells', $row);
    $this->assertEquals('Twig Debug', $row['cells'][0]);
    $this->assertEquals(
      'Production safe',
      $row['cells'][2]
    );
  }

  /**
   * Tests buildTwigSettingRow when enabled.
   *
   * @covers ::buildTwigSettingRow
   */
  public function testBuildTwigSettingRowEnabled(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text) {
        return ['text' => $text];
      });

    $results = [
      [
        'severity' => 'error',
        'code' => 'TWIG_DEBUG_ENABLED',
        'message' => 'Twig debug enabled',
        'details' => [],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildTwigSettingRow',
      [
        $results,
        'TWIG_DEBUG',
        'Twig Debug',
        'error',
        'Exposes template paths',
      ]
    );

    $this->assertArrayHasKey('cells', $row);
    $this->assertEquals(
      'Exposes template paths',
      $row['cells'][2]
    );
  }

  /**
   * Tests buildCacheModulesInfoMessage for anonymous user type.
   *
   * @covers ::buildCacheModulesInfoMessage
   */
  public function testBuildCacheModulesInfoMessageAnonymous(): void {
    $stats = [
      'installed_count' => 3,
      'total_modules' => 4,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheModulesInfoMessage',
      ['anonymous', $stats]
    );

    $this->assertIsString($result);
    $this->assertStringContainsString('Anonymous users', $result);
    $this->assertStringContainsString('3', $result);
    $this->assertStringContainsString('4', $result);
  }

  /**
   * Tests buildCacheModulesInfoMessage for registered user type.
   *
   * @covers ::buildCacheModulesInfoMessage
   */
  public function testBuildCacheModulesInfoMessageRegistered(): void {
    $stats = [
      'installed_count' => 2,
      'total_modules' => 2,
    ];

    $result = $this->invokeProtectedMethod(
      'buildCacheModulesInfoMessage',
      ['registered', $stats]
    );

    $this->assertStringContainsString('Registered users', $result);
  }

  /**
   * Tests buildCacheModuleStatusRow when installed and required.
   *
   * @covers ::buildCacheModuleStatusRow
   */
  public function testBuildCacheModuleStatusRowInstalled(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) {
        return ['content' => $content];
      });
    $this->componentBuilder->method('icon')
      ->willReturn('check-icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text) {
        return '<badge>' . $text . '</badge>';
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(function ($label, $machine) {
        return $label . ' (' . $machine . ')';
      });

    $resultItem = [
      'severity' => 'info',
      'code' => 'CACHE_MODULE_INSTALLED',
      'message' => 'Page Cache installed',
      'details' => [
        'module' => 'page_cache',
        'label' => 'Page Cache',
        'description' => 'Caches pages for anonymous users',
        'installed' => TRUE,
        'required' => TRUE,
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildCacheModuleStatusRow',
      [$resultItem]
    );

    $this->assertArrayHasKey('cells', $row);
    // Badge should be 'Installed'.
    $this->assertStringContainsString(
      'Installed',
      $row['cells'][1]
    );
  }

  /**
   * Tests buildCacheModuleStatusRow when required module is missing.
   *
   * @covers ::buildCacheModuleStatusRow
   */
  public function testBuildCacheModuleStatusRowRequiredMissing(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) {
        return ['content' => $content];
      });
    $this->componentBuilder->method('icon')
      ->willReturn('cross-icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text) {
        return '<badge>' . $text . '</badge>';
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(function ($label, $machine) {
        return $label . ' (' . $machine . ')';
      });

    $resultItem = [
      'severity' => 'error',
      'code' => 'CACHE_MODULE_MISSING',
      'message' => 'Page Cache missing',
      'details' => [
        'module' => 'page_cache',
        'label' => 'Page Cache',
        'description' => 'Caches pages',
        'installed' => FALSE,
        'required' => TRUE,
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildCacheModuleStatusRow',
      [$resultItem]
    );

    $this->assertArrayHasKey('cells', $row);
    // Badge should be 'Required'.
    $this->assertStringContainsString(
      'Required',
      $row['cells'][1]
    );
  }

  /**
   * Tests buildCacheModuleStatusRow when optional module is missing.
   *
   * @covers ::buildCacheModuleStatusRow
   */
  public function testBuildCacheModuleStatusRowOptionalMissing(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) {
        return ['content' => $content];
      });
    $this->componentBuilder->method('icon')
      ->willReturn('cross-icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text) {
        return '<badge>' . $text . '</badge>';
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(function ($label, $machine) {
        return $label . ' (' . $machine . ')';
      });

    $resultItem = [
      'severity' => 'warning',
      'code' => 'CACHE_MODULE_MISSING',
      'message' => 'BigPipe Sessionless missing',
      'details' => [
        'module' => 'big_pipe_sessionless',
        'label' => 'BigPipe Sessionless',
        'description' => 'BigPipe for anonymous',
        'installed' => FALSE,
        'required' => FALSE,
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildCacheModuleStatusRow',
      [$resultItem]
    );

    $this->assertArrayHasKey('cells', $row);
    // Badge should be 'Recommended'.
    $this->assertStringContainsString(
      'Recommended',
      $row['cells'][1]
    );
  }

  /**
   * Tests analyzeProductionSettings produces correct structure.
   *
   * @covers ::analyzeProductionSettings
   */
  public function testAnalyzeProductionSettingsStructure(): void {
    $this->setupConfigFactory(
      systemLogging: ['error_level' => 'hide'],
    );

    $this->setProtectedProperty('twig', NULL);
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod(
      'analyzeProductionSettings',
      []
    );

    $this->assertArrayHasKey('metadata', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('error_level', $result['stats']);
    $this->assertArrayHasKey('twig_debug', $result['stats']);
    $this->assertArrayHasKey('twig_auto_reload', $result['stats']);
    $this->assertArrayHasKey('devel_enabled', $result['stats']);
    $this->assertEquals('hide', $result['stats']['error_level']);
    $this->assertFalse($result['stats']['twig_debug']);
    $this->assertFalse($result['stats']['devel_enabled']);
  }

  /**
   * Tests analyzeSystemConfiguration with all good settings.
   *
   * @covers ::analyzeSystemConfiguration
   */
  public function testAnalyzeSystemConfigurationAllGood(): void {
    $this->setupConfigFactory(
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'css.preprocess' => TRUE,
        'js.preprocess' => TRUE,
        'cache.page.max_age' => 21600,
        'css.compress' => TRUE,
        'js.compress' => TRUE,
        'fast_404' => ['enabled' => TRUE],
      ],
    );

    $result = $this->invokeProtectedMethod(
      'analyzeSystemConfiguration',
      []
    );

    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests analyzeSystemConfiguration with all bad settings.
   *
   * @covers ::analyzeSystemConfiguration
   */
  public function testAnalyzeSystemConfigurationAllBad(): void {
    $this->setupConfigFactory(
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'css.preprocess' => FALSE,
        'js.preprocess' => FALSE,
        'cache.page.max_age' => 0,
        'css.compress' => FALSE,
        'js.compress' => FALSE,
        'fast_404' => ['enabled' => FALSE],
      ],
    );

    $result = $this->invokeProtectedMethod(
      'analyzeSystemConfiguration',
      []
    );

    // CSS disabled + JS disabled + page cache disabled = 3 errors.
    $this->assertEquals(3, $result['summary']['errors']);
    // fast_404 disabled = 1 warning.
    $this->assertEquals(1, $result['summary']['warnings']);
    // CSS and JS compression disabled = 2 notices.
    $this->assertEquals(2, $result['summary']['notices']);
  }

  /**
   * Tests getProductionIssueCategory with different codes.
   *
   * @covers ::getProductionIssueCategory
   * @dataProvider productionIssueCategoryProvider
   */
  #[DataProvider('productionIssueCategoryProvider')]
  public function testGetProductionIssueCategory(
    string $code,
    string $expected,
  ): void {
    $result = $this->invokeProtectedMethod(
      'getProductionIssueCategory',
      [$code]
    );
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetProductionIssueCategory.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function productionIssueCategoryProvider(): array {
    return [
      'devel module' => [
        'DEVEL_MODULE_ENABLED',
        'modules',
      ],
      'kint module' => [
        'KINT_MODULE_ENABLED',
        'modules',
      ],
      'webprofiler module' => [
        'WEBPROFILER_MODULE_ENABLED',
        'modules',
      ],
      'twig debug' => ['TWIG_DEBUG_ENABLED', 'twig'],
      'twig auto reload' => [
        'TWIG_AUTO_RELOAD_ENABLED',
        'twig',
      ],
      'error display' => [
        'ERROR_DISPLAY_VISIBLE',
        'logging',
      ],
      'unknown code' => ['SOME_OTHER_SETTING', 'settings'],
    ];
  }

  /**
   * Tests getConfigurationIssueCategory with different codes.
   *
   * @covers ::getConfigurationIssueCategory
   * @dataProvider configurationIssueCategoryProvider
   */
  #[DataProvider('configurationIssueCategoryProvider')]
  public function testGetConfigurationIssueCategory(
    string $code,
    string $expected,
  ): void {
    $result = $this->invokeProtectedMethod(
      'getConfigurationIssueCategory',
      [$code]
    );
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetConfigurationIssueCategory.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function configurationIssueCategoryProvider(): array {
    return [
      'css aggregation' => [
        'CSS_AGGREGATION_DISABLED',
        'aggregation',
      ],
      'js aggregation' => [
        'JS_AGGREGATION_DISABLED',
        'aggregation',
      ],
      'page cache' => ['PAGE_CACHE_DISABLED', 'cache'],
      'fast 404' => ['FAST_404_DISABLED', 'fast404'],
      'unknown' => ['GZIP_DISABLED', 'config'],
    ];
  }

  /**
   * Tests buildCodeIssuesDescription with no issues.
   *
   * @covers ::buildCodeIssuesDescription
   */
  public function testBuildCodeIssuesDescriptionNoIssues(): void {
    $results = [
      'stats' => [
        'files_scanned' => 42,
        'debug_issues' => 0,
        'cache_issues' => 0,
        'issues_found' => 0,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildCodeIssuesDescription',
      [$results]
    );

    $this->assertStringContainsString('42', $result);
    $this->assertStringContainsString('No issues', $result);
  }

  /**
   * Tests buildCodeIssuesDescription with issues.
   *
   * @covers ::buildCodeIssuesDescription
   */
  public function testBuildCodeIssuesDescriptionWithIssues(): void {
    $results = [
      'stats' => [
        'files_scanned' => 50,
        'debug_issues' => 3,
        'cache_issues' => 2,
        'issues_found' => 5,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildCodeIssuesDescription',
      [$results]
    );

    $this->assertStringContainsString('5', $result);
    $this->assertStringContainsString('3', $result);
    $this->assertStringContainsString('2', $result);
  }

  /**
   * Tests buildPerformancePatternsDescription with no issues.
   *
   * @covers ::buildPerformancePatternsDescription
   */
  public function testBuildPerformancePatternsDescriptionNoIssues(): void {
    $results = [
      'stats' => [
        'files_scanned' => 30,
        'issues_found' => 0,
        'categories' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPerformancePatternsDescription',
      [$results]
    );

    $this->assertStringContainsString('No anti-patterns', $result);
    $this->assertStringContainsString('30', $result);
  }

  /**
   * Tests buildPerformancePatternsDescription with issues.
   *
   * @covers ::buildPerformancePatternsDescription
   */
  public function testBuildPerformancePatternsDescriptionWithIssues(): void {
    $results = [
      'stats' => [
        'files_scanned' => 40,
        'issues_found' => 5,
        'categories' => [
          'n1_queries' => 2,
          'deprecated' => 3,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildPerformancePatternsDescription',
      [$results]
    );

    $this->assertStringContainsString('5', $result);
    $this->assertStringContainsString('N+1', $result);
    $this->assertStringContainsString('deprecated', $result);
  }

  /**
   * Tests detectFileType for different extensions.
   *
   * @covers ::detectFileType
   * @dataProvider fileTypeProvider
   */
  #[DataProvider('fileTypeProvider')]
  public function testDetectFileType(
    string $file,
    string $expected,
  ): void {
    $result = $this->invokeProtectedMethod(
      'detectFileType',
      [$file]
    );
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testDetectFileType.
   *
   * @return array<string, array{string, string}>
   *   Test cases.
   */
  public static function fileTypeProvider(): array {
    return [
      'php file' => ['src/Service/MyService.php', 'php'],
      'module file' => ['my_module.module', 'module'],
      'yml file' => ['views.view.test.yml', 'yml'],
      'inc file' => ['my_module.inc', 'php'],
    ];
  }

  /**
   * Tests getCacheModulePriorityBadge for installed module.
   *
   * @covers ::getCacheModulePriorityBadge
   */
  public function testGetCacheModulePriorityBadgeInstalled(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<badge type="' . $type . '">' . $text . '</badge>';
      });

    $result = $this->invokeProtectedMethod(
      'getCacheModulePriorityBadge',
      [TRUE, TRUE, FALSE]
    );

    $this->assertStringContainsString('Installed', $result);
    $this->assertStringContainsString('success', $result);
  }

  /**
   * Tests getCacheModulePriorityBadge for required missing module.
   *
   * @covers ::getCacheModulePriorityBadge
   */
  public function testGetCacheModulePriorityBadgeRequiredMissing(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<badge type="' . $type . '">' . $text . '</badge>';
      });

    $result = $this->invokeProtectedMethod(
      'getCacheModulePriorityBadge',
      [FALSE, TRUE, FALSE]
    );

    $this->assertStringContainsString('Required', $result);
    $this->assertStringContainsString('error', $result);
  }

  /**
   * Tests getCacheModulePriorityBadge for optional missing module.
   *
   * @covers ::getCacheModulePriorityBadge
   */
  public function testGetCacheModulePriorityBadgeOptionalMissing(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<badge type="' . $type . '">' . $text . '</badge>';
      });

    $result = $this->invokeProtectedMethod(
      'getCacheModulePriorityBadge',
      [FALSE, FALSE, FALSE]
    );

    $this->assertStringContainsString('Recommended', $result);
    $this->assertStringContainsString('info', $result);
  }

  /**
   * Tests getCacheModulePriorityBadge for a module declared as not needed.
   *
   * @covers ::getCacheModulePriorityBadge
   */
  public function testGetCacheModulePriorityBadgeAcknowledged(): void {
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($text, $type) {
        return '<badge type="' . $type . '">' . $text . '</badge>';
      });

    $required = $this->invokeProtectedMethod('getCacheModulePriorityBadge', [FALSE, TRUE, TRUE]);
    $optional = $this->invokeProtectedMethod('getCacheModulePriorityBadge', [FALSE, FALSE, TRUE]);

    $this->assertSame('<badge type="info">Not needed</badge>', $required);
    $this->assertSame('<badge type="info">Not needed</badge>', $optional);
    // An installed module keeps the Installed badge even if it is listed.
    $installed = $this->invokeProtectedMethod('getCacheModulePriorityBadge', [TRUE, TRUE, TRUE]);
    $this->assertStringContainsString('Installed', $installed);
    $this->assertStringNotContainsString('Not needed', $installed);
  }

  /**
   * Tests buildIssueDescriptionWithRecommendation with recommendation.
   *
   * @covers ::buildIssueDescriptionWithRecommendation
   */
  public function testBuildIssueDescriptionWithRecommendation(): void {
    $result = $this->invokeProtectedMethod(
      'buildIssueDescriptionWithRecommendation',
      ['Base message.', ['recommendation' => 'Do this.']]
    );

    $this->assertStringContainsString('Base message.', $result);
    $this->assertStringContainsString('Recommendation:', $result);
    $this->assertStringContainsString('Do this.', $result);
  }

  /**
   * Tests buildIssueDescriptionWithRecommendation without recommendation.
   *
   * @covers ::buildIssueDescriptionWithRecommendation
   */
  public function testBuildIssueDescriptionWithoutRecommendation(): void {
    $result = $this->invokeProtectedMethod(
      'buildIssueDescriptionWithRecommendation',
      ['Just a message.', []]
    );

    $this->assertEquals('Just a message.', $result);
  }

  /**
   * Tests checkPageCacheMaxAge when below recommended.
   *
   * @covers ::checkPageCacheMaxAge
   */
  public function testCheckPageCacheMaxAgeBelowRecommended(): void {
    $this->setupConfigFactory(
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'cache.page.max_age' => 3600,
      ],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkPageCacheMaxAge',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'PAGE_CACHE_BELOW_RECOMMENDED',
      $results[0]['code']
    );
  }

  /**
   * Tests checkPageCacheMaxAge when disabled (zero).
   *
   * @covers ::checkPageCacheMaxAge
   */
  public function testCheckPageCacheMaxAgeZero(): void {
    $this->setupConfigFactory(
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'cache.page.max_age' => 0,
      ],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkPageCacheMaxAge',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(1, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals(
      'PAGE_CACHE_DISABLED',
      $results[0]['code']
    );
  }

  /**
   * Tests checkPageCacheMaxAge when meets recommended.
   *
   * @covers ::checkPageCacheMaxAge
   */
  public function testCheckPageCacheMaxAgeOk(): void {
    $this->setupConfigFactory(
      performanceSettings: [
        'recommended_cache_max_age' => 21600,
      ],
      systemPerformance: [
        'cache.page.max_age' => 21600,
      ],
    );
    $config = $this->configFactory->get('system.performance');

    $results = [];
    $errors = 0;
    $this->invokeProtectedMethod(
      'checkPageCacheMaxAge',
      [$config, &$results, &$errors]
    );

    $this->assertCount(1, $results);
    $this->assertEquals(0, $errors);
    /** @var list<array<string, mixed>> $results */
    $this->assertEquals('PAGE_CACHE_OK', $results[0]['code']);
  }

  /**
   * Tests buildProductionIssues when there are issues.
   *
   * @covers ::buildProductionIssues
   */
  public function testBuildProductionIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $files = [
      'production_settings' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'ERROR_DISPLAY_VISIBLE',
            'message' => 'Error messages are visible',
            'details' => [
              'setting' => 'system.logging.error_level',
              'value' => 'all',
              'is_production_safe' => FALSE,
            ],
          ],
          [
            'severity' => 'warning',
            'code' => 'DEVEL_MODULE_ENABLED',
            'message' => 'Devel module is enabled',
            'details' => [
              'module' => 'devel',
              'is_production_safe' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildProductionIssues', [$files]);

    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildCacheModulesIssues when modules are missing.
   *
   * @covers ::buildCacheModulesIssues
   */
  public function testBuildCacheModulesIssuesWithMissing(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $files = [
      'cache_modules' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'CACHE_MODULE_MISSING',
            'message' => 'Page Cache is not installed',
            'details' => [
              'module' => 'page_cache',
              'label' => 'Internal Page Cache',
              'description' => 'Caches pages for anonymous users',
              'required' => TRUE,
              'installed' => FALSE,
            ],
          ],
          [
            'severity' => 'warning',
            'code' => 'CACHE_MODULE_MISSING',
            'message' => 'BigPipe is not installed',
            'details' => [
              'module' => 'big_pipe',
              'label' => 'BigPipe',
              'description' => 'Streams page content',
              'required' => FALSE,
              'installed' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCacheModulesIssues', [$files]);

    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildSingleCacheModuleIssue method.
   *
   * @covers ::buildSingleCacheModuleIssue
   */
  public function testBuildSingleCacheModuleIssue(): void {
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function ($params) {
        return $params;
      });

    $result = [
      'severity' => 'error',
      'code' => 'CACHE_MODULE_MISSING',
      'message' => 'Page Cache is not installed',
      'details' => [
        'module' => 'page_cache',
        'label' => 'Internal Page Cache',
        'description' => 'Caches pages for anonymous users',
        'required' => TRUE,
        'installed' => FALSE,
      ],
    ];

    $issue = $this->invokeProtectedMethod('buildSingleCacheModuleIssue', [$result]);

    $this->assertEquals('error', $issue['severity']);
    $this->assertEquals('CACHE_MODULE_MISSING', $issue['code']);
    $this->assertEquals('Internal Page Cache', $issue['label']);
    $this->assertEquals('page_cache', $issue['file']);
    $this->assertContains('required', $issue['tags']);
    $this->assertContains('cache', $issue['tags']);
    $this->assertEquals('required', $issue['custom_data']['priority']);
    $this->assertEquals('page_cache', $issue['custom_data']['module']);
  }

  /**
   * Tests buildConfigurationIssues when there are issues.
   *
   * @covers ::buildConfigurationIssues
   */
  public function testBuildConfigurationIssuesWithIssues(): void {
    $this->componentBuilder->method('issueList')
      ->willReturn(['#type' => 'issue_list']);
    $this->componentBuilder->method('issue')
      ->willReturn(['#type' => 'issue']);

    $files = [
      'configuration' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'CSS_AGGREGATION_DISABLED',
            'message' => 'CSS aggregation is disabled',
            'details' => [
              'setting' => 'css.preprocess',
              'value' => FALSE,
              'recommended' => TRUE,
            ],
          ],
          [
            'severity' => 'error',
            'code' => 'PAGE_CACHE_DISABLED',
            'message' => 'Page cache is disabled',
            'details' => [
              'setting' => 'cache.page.max_age',
              'value' => 0,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildConfigurationIssues', [$files]);

    $this->assertArrayHasKey('list', $result);
  }

  /**
   * Tests buildSingleConfigurationIssue method.
   *
   * @covers ::buildSingleConfigurationIssue
   */
  public function testBuildSingleConfigurationIssue(): void {
    $this->componentBuilder->method('issue')
      ->willReturnCallback(function ($params) {
        return $params;
      });

    $result = [
      'severity' => 'error',
      'code' => 'CSS_AGGREGATION_DISABLED',
      'message' => 'CSS aggregation is disabled',
      'details' => [
        'setting' => 'css.preprocess',
        'value' => FALSE,
        'recommended' => TRUE,
      ],
    ];

    $issue = $this->invokeProtectedMethod('buildSingleConfigurationIssue', [$result]);

    $this->assertEquals('error', $issue['severity']);
    $this->assertEquals('CSS_AGGREGATION_DISABLED', $issue['code']);
    $this->assertEquals('css.preprocess', $issue['file']);
    $this->assertContains('aggregation', $issue['tags']);
    $this->assertContains('performance', $issue['tags']);
    $this->assertEquals('aggregation', $issue['custom_data']['category']);
    $this->assertEquals('css.preprocess', $issue['custom_data']['setting']);
  }

  /**
   * Tests buildAggregationStatusRow method.
   *
   * @covers ::buildAggregationStatusRow
   */
  public function testBuildAggregationStatusRow(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text, $options = []) {
        return ['text' => $text, 'options' => $options];
      });

    // Test CSS enabled.
    $results = [
      [
        'severity' => 'info',
        'code' => 'CSS_AGGREGATION_ENABLED',
        'message' => 'CSS aggregation enabled',
        'details' => ['setting' => 'css.preprocess', 'value' => TRUE],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildAggregationStatusRow',
      [$results, 'CSS', 'CSS Aggregation']
    );

    $this->assertArrayHasKey('cells', $row);
    $this->assertEquals('CSS Aggregation', $row['cells'][0]);

    // Test JS disabled.
    $results = [
      [
        'severity' => 'error',
        'code' => 'JS_AGGREGATION_DISABLED',
        'message' => 'JS aggregation disabled',
        'details' => ['setting' => 'js.preprocess', 'value' => FALSE],
      ],
    ];

    $row = $this->invokeProtectedMethod(
      'buildAggregationStatusRow',
      [$results, 'JS', 'JavaScript Aggregation']
    );

    $this->assertArrayHasKey('cells', $row);
    $this->assertEquals('JavaScript Aggregation', $row['cells'][0]);
  }

  /**
   * Tests buildPageCacheStatusRow method.
   *
   * @covers ::buildPageCacheStatusRow
   */
  public function testBuildPageCacheStatusRow(): void {
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) {
        return ['cells' => $cells];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($text, $options = []) {
        return ['text' => $text, 'options' => $options];
      });

    // Test OK status.
    $results = [
      [
        'severity' => 'info',
        'code' => 'PAGE_CACHE_OK',
        'message' => 'Page cache OK',
        'details' => [
          'setting' => 'cache.page.max_age',
          'value' => 21600,
          'recommended' => 21600,
          'level' => 'ok',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildPageCacheStatusRow', [$results]);

    $this->assertArrayHasKey('row', $result);
    $this->assertArrayHasKey('recommended', $result);
    $this->assertEquals(21600, $result['recommended']);

    // Test below recommended.
    $results = [
      [
        'severity' => 'error',
        'code' => 'PAGE_CACHE_BELOW_RECOMMENDED',
        'message' => 'Page cache below recommended',
        'details' => [
          'setting' => 'cache.page.max_age',
          'value' => 3600,
          'recommended' => 21600,
          'level' => 'below_recommended',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildPageCacheStatusRow', [$results]);
    $this->assertArrayHasKey('row', $result);

    // Test disabled.
    $results = [
      [
        'severity' => 'error',
        'code' => 'PAGE_CACHE_DISABLED',
        'message' => 'Page cache disabled',
        'details' => [
          'setting' => 'cache.page.max_age',
          'value' => 0,
          'recommended' => 21600,
          'level' => 'disabled',
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildPageCacheStatusRow', [$results]);
    $this->assertArrayHasKey('row', $result);
  }

  /**
   * Tests buildCodeIssuesEmptyState method.
   *
   * @covers ::buildCodeIssuesEmptyState
   */
  public function testBuildCodeIssuesEmptyState(): void {
    $this->componentBuilder->method('message')
      ->willReturnCallback(function ($text, $type) {
        return ['message' => $text, 'type' => $type];
      });

    $stats = [
      'files_scanned' => 42,
      'directories' => ['web/modules/custom', 'web/themes/custom'],
    ];

    $result = $this->invokeProtectedMethod('buildCodeIssuesEmptyState', [$stats]);

    $this->assertArrayHasKey('message', $result);
    $this->assertEquals('success', $result['message']['type']);
    $this->assertStringContainsString('42', $result['message']['message']);
    $this->assertStringContainsString('web/modules/custom', $result['message']['message']);
  }

  /**
   * Tests stripComments removes line comments.
   *
   * @covers ::stripComments
   */
  public function testStripCommentsLineComment(): void {
    $content = "function test() {\n  // This is var_dump commented out\n  return TRUE;\n}";
    $result = $this->invokeProtectedMethod('stripComments', [$content]);

    // The comment should be blanked, but newlines preserved.
    $this->assertStringContainsString("  ", $result);
    $this->assertStringNotContainsString('var_dump', $result);
    $this->assertStringContainsString("return TRUE", $result);
  }

  /**
   * Tests stripComments removes block comments.
   *
   * @covers ::stripComments
   */
  public function testStripCommentsBlockComment(): void {
    $content = "function test() {\n  /* var_dump(\$data) */\n  return TRUE;\n}";
    $result = $this->invokeProtectedMethod('stripComments', [$content]);

    // The block comment should be blanked.
    $this->assertStringNotContainsString('var_dump', $result);
    $this->assertStringContainsString("return TRUE", $result);
  }

  /**
   * Tests stripComments removes multiline block comments.
   *
   * @covers ::stripComments
   */
  public function testStripCommentsMultilineBlockComment(): void {
    $content = "function test() {\n  /*\n   * var_dump(\$data)\n   * dump(\$var)\n   */\n  return TRUE;\n}";
    $result = $this->invokeProtectedMethod('stripComments', [$content]);

    // All commented lines should be blanked.
    $this->assertStringNotContainsString('var_dump', $result);
    $this->assertStringNotContainsString('dump(', $result);
    $this->assertStringContainsString("return TRUE", $result);
    // Line count should be preserved.
    $this->assertSame(substr_count($content, "\n"), substr_count($result, "\n"));
  }

  /**
   * Tests stripComments preserves line numbers.
   *
   * @covers ::stripComments
   */
  public function testStripCommentsPreservesLineNumbers(): void {
    $content = "<?php\n// var_dump\n\$x = 5;\nvar_dump(\$x);\n";
    $result = $this->invokeProtectedMethod('stripComments', [$content]);

    // Line count should be identical.
    $this->assertSame(substr_count($content, "\n"), substr_count($result, "\n"));

    // Real var_dump should still be present on the correct line.
    $lines = explode("\n", $result);
    $this->assertStringContainsString('var_dump', $lines[3]);
  }

  /**
   * Tests stripComments detects real code after removing comments.
   *
   * @covers ::stripComments
   */
  public function testStripCommentsDetectsRealCodeWithComments(): void {
    $content = "function test() {\n  // old debug: dpm(\$data)\n  dpm(\$var);\n}";
    $result = $this->invokeProtectedMethod('stripComments', [$content]);

    // The real dpm() on line 3 should still be there.
    $lines = explode("\n", $result);
    $this->assertStringContainsString('dpm', $lines[2]);

    // The commented dpm() on line 2 should be blanked.
    $this->assertStringNotContainsString('dpm', $lines[1]);
  }

  /**
   * Tests that inline audit-ignore markers acknowledge code issues.
   *
   * @covers ::scanDirectoryForIssues
   * @covers ::scanFileForPatterns
   * @covers ::markAcknowledged
   * @covers ::buildPerfPatternResults
   */
  public function testScanDirectoryForIssuesAcknowledgesInlineMarker(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_ack_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/test_ack.php', implode("\n", [
      '<?php',
      'function my_function() {',
      '  dpm($first);',
      '  // audit-ignore: DEBUG_DPM -- kept for the support team',
      '  dpm($second);',
      '}',
    ]));

    $result = $this->invokeProtectedMethod('scanDirectoryForIssues', [$tempDir, sys_get_temp_dir(), []]);
    unlink($tempDir . '/test_ack.php');
    rmdir($tempDir);

    $dpm = array_values(array_filter($result['issues'], fn(array $issue): bool => $issue['code'] === 'DEBUG_DPM'));
    $this->assertCount(2, $dpm);
    $this->assertArrayNotHasKey('acknowledged', $dpm[0]);
    $this->assertSame('kept for the support team', $dpm[1]['acknowledged']);

    $built = $this->invokeProtectedMethod('buildPerfPatternResults', [
      ['issues' => $dpm, 'files_scanned' => 1, 'yml_files_scanned' => 0],
      [],
    ]);
    $this->assertSame(1, $built['summary']['errors']);
    $this->assertSame(1, $built['stats']['issues_found']);
    $this->assertSame(1, $built['stats']['acknowledged']);
    $acknowledged = array_values(array_filter($built['results'], fn(array $item): bool => !empty($item['details']['acknowledged'])));
    $this->assertCount(1, $acknowledged);
    $this->assertSame('info', $acknowledged[0]['severity']);
    $this->assertSame('DEBUG_DPM', $acknowledged[0]['code']);
    $this->assertSame(5, $acknowledged[0]['details']['line']);
  }

  /**
   * Tests that audit.settings:rule_overrides apply to code issues by path.
   *
   * @covers ::scanDirectoryForIssues
   * @covers ::applyRuleOverrides
   */
  public function testScanDirectoryForIssuesAppliesRuleOverrides(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_overrides_' . uniqid();
    mkdir($tempDir . '/admin', 0777, TRUE);
    file_put_contents($tempDir . '/admin/admin.php', "<?php\ndpm(\$a);\nvar_dump(\$b);\n");
    file_put_contents($tempDir . '/public.php', "<?php\ndpm(\$a);\n");
    $this->setProtectedProperty('ruleOverrides', RuleOverrides::fromString("DEBUG_DPM */admin/* disabled\nDEBUG_VAR_DUMP notice"));

    $result = $this->invokeProtectedMethod('scanDirectoryForIssues', [$tempDir, sys_get_temp_dir(), []]);
    unlink($tempDir . '/admin/admin.php');
    unlink($tempDir . '/public.php');
    rmdir($tempDir . '/admin');
    rmdir($tempDir);

    $found = [];
    foreach ($result['issues'] as $issue) {
      $found[basename($issue['file']) . ':' . $issue['code']] = $issue['severity'];
    }
    $this->assertArrayNotHasKey('admin.php:DEBUG_DPM', $found);
    $this->assertSame('notice', $found['admin.php:DEBUG_VAR_DUMP']);
    $this->assertArrayHasKey('public.php:DEBUG_DPM', $found);
  }

  /**
   * Tests that commented-out debug code is ignored in PHP and Twig files.
   *
   * @covers ::scanDirectoryForIssues
   * @covers ::scanFileForPatterns
   * @covers ::stripComments
   */
  public function testScanDirectoryForIssuesIgnoresCommentedDebugCode(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_comments_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/probe.php', implode("\n", [
      '<?php',
      '# var_dump($x);',
      '$y = 1; # print_r($y);',
      '$u = \'https://example.com\'; dpm($u);',
      'var_dump($real);',
    ]));
    file_put_contents($tempDir . '/probe.html.twig', implode("\n", [
      '<div>',
      '{# {{ kint(content) }} #}',
      '{#',
      '  {{ dump(node) }}',
      '#}',
      '{# debug: remove before launch #}',
      '{{ dump(real) }}',
      '{# {{ _context }} #}',
      '{{ _context }}',
      '</div>',
    ]));

    $result = $this->invokeProtectedMethod('scanDirectoryForIssues', [$tempDir, sys_get_temp_dir(), []]);
    unlink($tempDir . '/probe.php');
    unlink($tempDir . '/probe.html.twig');
    rmdir($tempDir);

    $found = array_map(
      fn(array $issue): string => basename($issue['file']) . ':' . $issue['line'] . ':' . $issue['code'],
      $result['issues'],
    );
    sort($found);
    $this->assertSame([
      'probe.html.twig:6:TWIG_DEBUG_CONTEXT',
      'probe.html.twig:7:TWIG_DEBUG_DUMP',
      'probe.html.twig:9:TWIG_DEBUG_CONTEXT',
      'probe.php:4:DEBUG_DPM',
      'probe.php:5:DEBUG_VAR_DUMP',
    ], $found);
  }

  /**
   * Tests that max-age 0 is found wherever it is in the #cache array.
   *
   * @covers ::scanDirectoryForIssues
   * @covers ::scanFileForPatterns
   */
  public function testScanDirectoryForIssuesDetectsMaxAgeZeroInAnyPosition(): void {
    $tempDir = sys_get_temp_dir() . '/test_scan_max_age_' . uniqid();
    mkdir($tempDir, 0777, TRUE);
    file_put_contents($tempDir . '/probe.php', implode("\n", [
      '<?php',
      '$a = [\'#cache\' => [\'max-age\' => 0]];',
      '$b = [\'#cache\' => [\'contexts\' => [\'user\'], \'max-age\' => 0]];',
      '$c = [',
      '  \'#cache\' => [',
      '    \'tags\' => [\'config:system.site\'],',
      '    \'max-age\' => 0,',
      '  ],',
      '];',
      '$d = [\'#cache\' => [\'contexts\' => [\'user\'], \'max-age\' => 3600]];',
      '$e = [\'#cache\' => [\'contexts\' => [\'user\']], \'#other\' => [\'max-age\' => 0]];',
    ]));

    $result = $this->invokeProtectedMethod('scanDirectoryForIssues', [$tempDir, sys_get_temp_dir(), []]);
    unlink($tempDir . '/probe.php');
    rmdir($tempDir);

    $lines = array_column(array_filter($result['issues'], fn(array $issue): bool => $issue['code'] === 'CACHE_MAX_AGE_ZERO'), 'line');
    sort($lines);
    $this->assertSame([2, 3, 5], $lines);
  }

  /**
   * Tests texts are not double escaped.
   *
   * Result messages are plain text. The issue description and the stats
   * message are markup (a string #description is filtered, not escaped), so
   * the values in them must be escaped exactly once.
   *
   * @covers ::buildIssueDescriptionWithRecommendation
   * @covers ::buildPerformanceStatsSummary
   */
  public function testTextsAreNotDoubleEscaped(): void {
    $this->assertSame(
      'Found &amp; fixed Recommendation: Use &quot;node_list:article&quot; &lt;tags&gt;',
      $this->invokeProtectedMethod('buildIssueDescriptionWithRecommendation', [
        'Found & fixed',
        ['recommendation' => 'Use "node_list:article" <tags>'],
      ]),
    );

    $messages = [];
    $this->componentBuilder->method('message')
      ->willReturnCallback(function (string $message) use (&$messages): array {
        $messages[] = $message;
        return [];
      });
    $this->invokeProtectedMethod('buildPerformanceStatsSummary', [[
      'files_scanned' => 1,
      'issues_found' => 2,
      'categories' => ['R&D' => 2],
      'directories' => ['modules/custom'],
    ],
    ]);
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('2 R&amp;D', $messages[0]);
    $this->assertStringNotContainsString('&amp;amp;', $messages[0]);
  }

}
