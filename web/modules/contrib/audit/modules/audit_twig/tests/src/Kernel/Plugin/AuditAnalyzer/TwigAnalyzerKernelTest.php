<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_twig\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer;
use Drupal\KernelTests\KernelTestBase;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the TwigAnalyzer plugin.
 *
 * Tests the full analyze() flow with a real Drupal container, verifying
 * that the returned structure is valid JSON-serializable data matching
 * the AI-optimized output specification. Uses test fixture templates
 * to ensure deterministic results.
 *
 * @coversDefaultClass \Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class TwigAnalyzerKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_twig',
  ];

  /**
   * The audit analyzer plugin manager.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager
   */
  protected $pluginManager;

  /**
   * The twig analyzer plugin instance.
   *
   * @var \Drupal\audit_twig\Plugin\AuditAnalyzer\TwigAnalyzer
   */
  protected $analyzer;

  /**
   * Path to the test fixture templates directory.
   *
   * @var string
   */
  protected $fixturesPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_twig']);

    // Point scan_directories to our test fixtures.
    $this->fixturesPath = dirname(__DIR__, 4) . '/fixtures/twig_templates';

    /** @var \Drupal\Core\Config\ConfigFactoryInterface $configFactory */
    $configFactory = \Drupal::service('config.factory');
    $configFactory->getEditable('audit.settings')
      ->set('scan_directories', $this->fixturesPath)
      ->set('exclude_patterns', '')
      ->save();

    // Enable all analysis sections.
    $configFactory->getEditable('audit_twig.settings')
      ->set('ignore_cache_analysis', FALSE)
      ->set('ignore_anti_patterns', FALSE)
      ->set('ignore_field_sync', FALSE)
      ->set('ignore_theme_suggestions', FALSE)
      ->set('ignore_preprocess_analysis', FALSE)
      ->set('ignore_external_libraries', FALSE)
      ->save();

    $this->pluginManager = \Drupal::service('plugin.manager.audit_analyzer');

    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);
    $this->analyzer = $instance;
  }

  /**
   * Tests that the twig analyzer plugin is discovered and instantiated.
   *
   * @covers ::create
   */
  public function testPluginInstantiation(): void {
    $this->assertInstanceOf(TwigAnalyzer::class, $this->analyzer);
  }

  /**
   * Tests that the plugin has a valid definition.
   *
   * @covers ::create
   */
  public function testPluginDefinition(): void {
    $definitions = $this->pluginManager->getDefinitions();
    $this->assertArrayHasKey('twig', $definitions);

    $definition = $definitions['twig'];
    $this->assertEquals('twig', $definition['id']);
    $this->assertNotEmpty((string) $definition['label']);
    $this->assertNotEmpty((string) $definition['description']);
  }

  /**
   * Tests that analyze() returns an array with _files key.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsFilesStructure(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
  }

  /**
   * Tests that analyze() returns all expected _files sections.
   *
   * The TwigAnalyzer defines six sections: cache_bubbling, anti_patterns,
   * field_sync, theme_suggestions, preprocess_antipatterns, and
   * external_libraries.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedFileSections(): void {
    $result = $this->analyzer->analyze();

    $expected_sections = [
      'cache_bubbling',
      'anti_patterns',
      'field_sync',
      'theme_suggestions',
      'preprocess_antipatterns',
      'external_libraries',
    ];

    foreach ($expected_sections as $section) {
      $this->assertArrayHasKey(
        $section,
        $result['_files'],
        "The '_files' array must contain the '$section' section."
      );
    }
  }

  /**
   * Tests that each _files section has the standard result structure.
   *
   * Each section must have metadata, summary, and results keys as created
   * by AuditAnalyzerBase::createResult().
   *
   * @covers ::analyze
   */
  public function testFileSectionsHaveStandardResultStructure(): void {
    $result = $this->analyzer->analyze();

    foreach ($result['_files'] as $section_key => $section_data) {
      $this->assertIsArray(
        $section_data,
        "Section '$section_key' must be an array."
      );
      $this->assertArrayHasKey(
        'metadata',
        $section_data,
        "Section '$section_key' must have 'metadata' key."
      );
      $this->assertArrayHasKey(
        'summary',
        $section_data,
        "Section '$section_key' must have 'summary' key."
      );
      $this->assertArrayHasKey(
        'results',
        $section_data,
        "Section '$section_key' must have 'results' key."
      );

      // Verify summary has error/warning/notice counts.
      $summary = $section_data['summary'];
      $this->assertArrayHasKey('errors', $summary);
      $this->assertArrayHasKey('warnings', $summary);
      $this->assertArrayHasKey('notices', $summary);
    }
  }

  /**
   * Tests that analyze() returns a score structure with factors.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAnalyzeReturnsScoreWithFactors(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('score', $result);
    $this->assertIsArray($result['score']);
    $this->assertArrayHasKey('factors', $result['score']);
    $this->assertNotEmpty(
      $result['score']['factors'],
      'Score must have at least one factor.'
    );
  }

  /**
   * Tests that all expected score factors are present.
   *
   * The TwigAnalyzer defines weights for: anti_patterns, cache_bubbling,
   * field_optimization, and external_libraries.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAnalyzeReturnsAllScoreFactors(): void {
    $result = $this->analyzer->analyze();

    $expected_factors = [
      'anti_patterns',
      'cache_bubbling',
      'field_optimization',
      'external_libraries',
    ];

    foreach ($expected_factors as $factor) {
      $this->assertArrayHasKey(
        $factor,
        $result['score']['factors'],
        "Score must contain the '$factor' factor."
      );
    }
  }

  /**
   * Tests that each score factor has required fields.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testScoreFactorsHaveRequiredFields(): void {
    $result = $this->analyzer->analyze();

    foreach ($result['score']['factors'] as $factor_id => $factor) {
      $this->assertArrayHasKey(
        'score',
        $factor,
        "Factor '$factor_id' must have 'score'."
      );
      $this->assertArrayHasKey(
        'weight',
        $factor,
        "Factor '$factor_id' must have 'weight'."
      );
      $this->assertArrayHasKey(
        'label',
        $factor,
        "Factor '$factor_id' must have 'label'."
      );
      $this->assertArrayHasKey(
        'description',
        $factor,
        "Factor '$factor_id' must have 'description'."
      );

      // Verify score is within valid range.
      $this->assertGreaterThanOrEqual(
        0,
        $factor['score'],
        "Factor '$factor_id' score must be >= 0."
      );
      $this->assertLessThanOrEqual(
        100,
        $factor['score'],
        "Factor '$factor_id' score must be <= 100."
      );

      // Verify weight is a positive integer.
      $this->assertGreaterThan(
        0,
        $factor['weight'],
        "Factor '$factor_id' weight must be > 0."
      );

      // Verify label and description are non-empty strings.
      $this->assertNotEmpty(
        $factor['label'],
        "Factor '$factor_id' label must not be empty."
      );
      $this->assertNotEmpty(
        $factor['description'],
        "Factor '$factor_id' description must not be empty."
      );
    }
  }

  /**
   * Tests that score factor weights match the defined constants.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testScoreFactorWeightsMatchConstants(): void {
    $result = $this->analyzer->analyze();

    $expected_weights = [
      'anti_patterns' => 40,
      'cache_bubbling' => 30,
      'field_optimization' => 15,
      'external_libraries' => 15,
    ];

    foreach ($expected_weights as $factor_id => $expected_weight) {
      $this->assertEquals(
        $expected_weight,
        $result['score']['factors'][$factor_id]['weight'],
        "Factor '$factor_id' weight should be $expected_weight."
      );
    }
  }

  /**
   * Tests that the total score weights sum to 100.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testScoreWeightsSumTo100(): void {
    $result = $this->analyzer->analyze();

    $total_weight = 0;
    foreach ($result['score']['factors'] as $factor) {
      $total_weight += $factor['weight'];
    }

    $this->assertEquals(
      100,
      $total_weight,
      'Score factor weights should sum to 100.'
    );
  }

  /**
   * Tests that cache_bubbling section detects missing {{ content }}.
   *
   * The fixture node--page--full.html.twig accesses fields individually
   * without rendering {{ content }}, which should be flagged.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBubbling
   */
  public function testCacheBubblingDetectsMissingContent(): void {
    $result = $this->analyzer->analyze();

    $cache_section = $result['_files']['cache_bubbling'];
    $this->assertGreaterThan(
      0,
      $cache_section['summary']['errors'],
      'Cache bubbling should detect errors for templates without {{ content }}.'
    );

    // Verify stats contain the counts.
    $this->assertArrayHasKey('stats', $cache_section);
    $this->assertArrayHasKey('without_content', $cache_section['stats']);
    $this->assertGreaterThan(
      0,
      $cache_section['stats']['without_content'],
      'Should have at least one template without {{ content }}.'
    );
  }

  /**
   * Tests that cache_bubbling section recognizes proper {{ content }} usage.
   *
   * The fixture node--article--teaser.html.twig uses {{ content }} correctly.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBubbling
   */
  public function testCacheBubblingRecognizesProperUsage(): void {
    $result = $this->analyzer->analyze();

    $cache_section = $result['_files']['cache_bubbling'];
    $this->assertArrayHasKey('stats', $cache_section);
    $this->assertArrayHasKey('with_content', $cache_section['stats']);
    $this->assertGreaterThan(
      0,
      $cache_section['stats']['with_content'],
      'Should have at least one template with proper {{ content }} usage.'
    );
  }

  /**
   * Tests that cache_bubbling recognizes {{ content|without() }} pattern.
   *
   * The fixture node--blog--default.html.twig uses {{ content|without() }}.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBubbling
   */
  public function testCacheBubblingRecognizesContentWithout(): void {
    $result = $this->analyzer->analyze();

    $cache_results = $result['_files']['cache_bubbling']['results'];

    // The blog template uses content|without, so should NOT be flagged.
    $blog_errors = array_filter($cache_results, function (array $item): bool {
      return str_contains($item['details']['file'] ?? '', 'node--blog');
    });

    $this->assertEmpty(
      $blog_errors,
      'Template using {{ content|without() }} should not be flagged as cache bubbling error.'
    );
  }

  /**
   * Tests that anti_patterns section detects kint() debug function.
   *
   * The fixture paragraph--text--default.html.twig contains kint().
   *
   * @covers ::analyze
   * @covers ::analyzeAntiPatterns
   */
  public function testAntiPatternsDetectsKint(): void {
    $result = $this->analyzer->analyze();

    $anti_pattern_results = $result['_files']['anti_patterns']['results'];
    $kint_issues = array_filter($anti_pattern_results, function (array $item): bool {
      return ($item['code'] ?? '') === 'KINT_IN_TWIG';
    });

    $this->assertNotEmpty(
      $kint_issues,
      'Should detect kint() anti-pattern in fixture templates.'
    );

    $kint_issue = array_values($kint_issues)[0];
    $this->assertEquals('error', $kint_issue['severity']);
  }

  /**
   * Tests that anti_patterns section detects render array drilling.
   *
   * The fixture paragraph--text--default.html.twig uses [0]['#markup'].
   *
   * @covers ::analyze
   * @covers ::analyzeAntiPatterns
   */
  public function testAntiPatternsDetectsRenderArrayDrilling(): void {
    $result = $this->analyzer->analyze();

    $anti_pattern_results = $result['_files']['anti_patterns']['results'];
    $drilling_issues = array_filter($anti_pattern_results, function (array $item): bool {
      return ($item['code'] ?? '') === 'RENDER_ARRAY_DRILLING';
    });

    $this->assertNotEmpty(
      $drilling_issues,
      'Should detect render array drilling anti-pattern in fixture templates.'
    );

    $drilling_issue = array_values($drilling_issues)[0];
    $this->assertEquals('error', $drilling_issue['severity']);
  }

  /**
   * Tests that anti_patterns section detects inline CSS.
   *
   * The fixture paragraph--text--default.html.twig has <style> tag.
   *
   * @covers ::analyze
   * @covers ::analyzeAntiPatterns
   */
  public function testAntiPatternsDetectsInlineCss(): void {
    $result = $this->analyzer->analyze();

    $anti_pattern_results = $result['_files']['anti_patterns']['results'];
    $css_issues = array_filter($anti_pattern_results, function (array $item): bool {
      return ($item['code'] ?? '') === 'INLINE_CSS_IN_TWIG';
    });

    $this->assertNotEmpty(
      $css_issues,
      'Should detect inline CSS anti-pattern in fixture templates.'
    );

    $css_issue = array_values($css_issues)[0];
    $this->assertEquals('warning', $css_issue['severity']);
  }

  /**
   * Tests that anti_patterns summary counts are correct.
   *
   * @covers ::analyze
   * @covers ::analyzeAntiPatterns
   */
  public function testAntiPatternsSummaryCounts(): void {
    $result = $this->analyzer->analyze();

    $anti_section = $result['_files']['anti_patterns'];
    $summary = $anti_section['summary'];
    $total_count = $summary['errors'] + $summary['warnings'] + $summary['notices'];

    $this->assertEquals(
      count($anti_section['results']),
      $total_count,
      'Anti-patterns summary counts must match number of result items.'
    );
  }

  /**
   * Tests that result items have the correct structure.
   *
   * Each result item should follow the createResultItem() format:
   * severity, code, message, details.
   *
   * @covers ::analyze
   */
  public function testResultItemsHaveCorrectStructure(): void {
    $result = $this->analyzer->analyze();

    $valid_severities = ['error', 'warning', 'notice', 'info'];

    foreach ($result['_files'] as $section_key => $section_data) {
      foreach ($section_data['results'] as $index => $item) {
        $this->assertIsArray(
          $item,
          "Result item $index in '$section_key' must be an array."
        );
        $this->assertArrayHasKey(
          'severity',
          $item,
          "Result item $index in '$section_key' must have 'severity'."
        );
        $this->assertArrayHasKey(
          'code',
          $item,
          "Result item $index in '$section_key' must have 'code'."
        );
        $this->assertArrayHasKey(
          'message',
          $item,
          "Result item $index in '$section_key' must have 'message'."
        );

        $this->assertContains(
          $item['severity'],
          $valid_severities,
          "Result item $index in '$section_key' severity must be one of: " . implode(', ', $valid_severities)
        );
        $this->assertIsString($item['code']);
        $this->assertNotEmpty($item['code']);
        $this->assertIsString($item['message']);
      }
    }
  }

  /**
   * Tests that the full analyze() output is JSON-serializable.
   *
   * Ensures the result can be safely encoded to JSON for Drush output,
   * without TranslatableMarkup or non-scalar types causing issues.
   *
   * @covers ::analyze
   */
  public function testAnalyzeOutputIsJsonSerializable(): void {
    $result = $this->analyzer->analyze();

    $json = json_encode($result, JSON_PRETTY_PRINT);
    $this->assertNotFalse(
      $json,
      'analyze() result must be JSON-serializable.'
    );

    // Verify roundtrip.
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);
    $this->assertArrayHasKey('_files', $decoded);
    $this->assertArrayHasKey('score', $decoded);
  }

  /**
   * Tests that analyze() output integrates with AuditRunner correctly.
   *
   * Runs the twig analyzer through the AuditRunner service and validates
   * the full AI-optimized structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIntegrationWithAuditRunner(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('twig', FALSE);

    $this->assertNotNull($result, 'AuditRunner should return non-null for twig analyzer.');

    // The runner normalizes the output into AI-optimized format.
    $this->assertEquals('twig', $result['audit_id']);
    $this->assertNotEmpty($result['audit_name']);
    $this->assertEquals('completed', $result['status']);

    // Score should be populated.
    $this->assertNotNull($result['score']);
    $this->assertArrayHasKey('total', $result['score']);
    $this->assertArrayHasKey('grade', $result['score']);
    $this->assertArrayHasKey('factors', $result['score']);

    // Summary should be valid.
    $total_expected = $result['summary']['errors']
      + $result['summary']['warnings']
      + $result['summary']['notices'];
    $this->assertEquals($total_expected, $result['summary']['total_issues']);
  }

  /**
   * Tests that getAuditChecks() returns correct check definitions.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsValidDefinitions(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertNotEmpty($checks);

    $expected_checks = [
      'cache_bubbling',
      'anti_patterns',
      'field_sync',
      'theme_suggestions',
      'preprocess_antipatterns',
      'external_libraries',
    ];

    foreach ($expected_checks as $check_id) {
      $this->assertArrayHasKey(
        $check_id,
        $checks,
        "Checks should contain '$check_id'."
      );

      $check = $checks[$check_id];
      $this->assertArrayHasKey('label', $check);
      $this->assertArrayHasKey('description', $check);
      $this->assertArrayHasKey('affects_score', $check);
      $this->assertArrayHasKey('file_key', $check);

      $this->assertNotEmpty((string) $check['label']);
      $this->assertNotEmpty((string) $check['description']);
    }
  }

  /**
   * Tests that theme_suggestions check is informational only.
   *
   * @covers ::getAuditChecks
   */
  public function testThemeSuggestionsCheckIsInformationalOnly(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertFalse(
      $checks['theme_suggestions']['affects_score'],
      'theme_suggestions check should not affect score.'
    );
  }

  /**
   * Tests that preprocess_antipatterns check is informational only.
   *
   * @covers ::getAuditChecks
   */
  public function testPreprocessAntipatternsCheckIsInformationalOnly(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertFalse(
      $checks['preprocess_antipatterns']['affects_score'],
      'preprocess_antipatterns check should not affect score.'
    );
  }

  /**
   * Tests that scored checks define score_factor_key and weight.
   *
   * @covers ::getAuditChecks
   */
  public function testScoredChecksHaveFactorKeyAndWeight(): void {
    $checks = $this->analyzer->getAuditChecks();

    foreach ($checks as $check_id => $check) {
      if ($check['affects_score']) {
        $this->assertArrayHasKey(
          'score_factor_key',
          $check,
          "Scored check '$check_id' must have 'score_factor_key'."
        );
        $this->assertArrayHasKey(
          'weight',
          $check,
          "Scored check '$check_id' must have 'weight'."
        );
        $this->assertIsInt($check['weight']);
        $this->assertGreaterThan(0, $check['weight']);
      }
    }
  }

  /**
   * Tests that checkRequirements() returns empty array.
   *
   * The TwigAnalyzer has no external dependencies and should always
   * pass requirements.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmpty(): void {
    $result = $this->analyzer->checkRequirements();

    $this->assertEmpty(
      $result,
      'TwigAnalyzer should have no unmet requirements.'
    );
  }

  /**
   * Tests that label() returns a non-empty string.
   *
   * @covers ::label
   */
  public function testLabelReturnsNonEmptyString(): void {
    $label = $this->analyzer->label();

    $this->assertNotEmpty($label);
  }

  /**
   * Tests that description() returns a non-empty string.
   *
   * @covers ::description
   */
  public function testDescriptionReturnsNonEmptyString(): void {
    $description = $this->analyzer->description();

    $this->assertNotEmpty($description);
  }

  /**
   * Tests that cache_bubbling score reflects missing content errors.
   *
   * With fixture templates, the node--page--full.html.twig template has
   * missing {{ content }}, so the cache_bubbling score should be < 100.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testCacheBubblingScoreReflectsErrors(): void {
    $result = $this->analyzer->analyze();

    $cache_factor = $result['score']['factors']['cache_bubbling'];

    // Our fixtures include at least one template without {{ content }}.
    $this->assertLessThan(
      100,
      $cache_factor['score'],
      'Cache bubbling score should be < 100 when templates lack {{ content }}.'
    );
  }

  /**
   * Tests that anti_patterns score reflects detected issues.
   *
   * With fixture templates containing kint(), render array drilling,
   * and inline CSS, the anti_patterns score should be < 100.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAntiPatternsScoreReflectsIssues(): void {
    $result = $this->analyzer->analyze();

    $ap_factor = $result['score']['factors']['anti_patterns'];

    // Our fixtures contain multiple anti-patterns.
    $this->assertLessThan(
      100,
      $ap_factor['score'],
      'Anti-patterns score should be < 100 when templates have anti-patterns.'
    );
  }

  /**
   * Tests that analyze() produces consistent results on repeated calls.
   *
   * Running analyze() twice should produce structurally identical results
   * (same keys, same types, same score factor names).
   *
   * @covers ::analyze
   */
  public function testAnalyzeProducesConsistentResults(): void {
    $result1 = $this->analyzer->analyze();
    $result2 = $this->analyzer->analyze();

    // Same top-level keys.
    $this->assertEquals(
      array_keys($result1),
      array_keys($result2),
      'Repeated analyze() calls should produce the same top-level keys.'
    );

    // Same _files sections.
    $this->assertEquals(
      array_keys($result1['_files']),
      array_keys($result2['_files']),
      'Repeated analyze() calls should produce the same _files sections.'
    );

    // Same score factors.
    $this->assertEquals(
      array_keys($result1['score']['factors']),
      array_keys($result2['score']['factors']),
      'Repeated analyze() calls should produce the same score factors.'
    );

    // Same score values (fixtures do not change between calls).
    foreach ($result1['score']['factors'] as $id => $factor1) {
      $this->assertEquals(
        $factor1['score'],
        $result2['score']['factors'][$id]['score'],
        "Factor '$id' score should be the same across calls."
      );
    }
  }

  /**
   * Tests that ignoring cache analysis excludes that section.
   *
   * @covers ::analyze
   */
  public function testIgnoreCacheAnalysis(): void {
    /** @var \Drupal\Core\Config\ConfigFactoryInterface $configFactory */
    $configFactory = \Drupal::service('config.factory');
    $configFactory->getEditable('audit_twig.settings')
      ->set('ignore_cache_analysis', TRUE)
      ->save();

    // Create a fresh analyzer instance to pick up the config change.
    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);

    $result = $instance->analyze();

    $this->assertArrayNotHasKey(
      'cache_bubbling',
      $result['_files'],
      'Cache bubbling section should be absent when analysis is disabled.'
    );
  }

  /**
   * Tests that ignoring anti-patterns analysis excludes that section.
   *
   * @covers ::analyze
   */
  public function testIgnoreAntiPatternsAnalysis(): void {
    /** @var \Drupal\Core\Config\ConfigFactoryInterface $configFactory */
    $configFactory = \Drupal::service('config.factory');
    $configFactory->getEditable('audit_twig.settings')
      ->set('ignore_anti_patterns', TRUE)
      ->save();

    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);

    $result = $instance->analyze();

    $this->assertArrayNotHasKey(
      'anti_patterns',
      $result['_files'],
      'Anti-patterns section should be absent when analysis is disabled.'
    );
  }

  /**
   * Tests that ignoring external libraries analysis excludes that section.
   *
   * @covers ::analyze
   */
  public function testIgnoreExternalLibrariesAnalysis(): void {
    /** @var \Drupal\Core\Config\ConfigFactoryInterface $configFactory */
    $configFactory = \Drupal::service('config.factory');
    $configFactory->getEditable('audit_twig.settings')
      ->set('ignore_external_libraries', TRUE)
      ->save();

    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);

    $result = $instance->analyze();

    $this->assertArrayNotHasKey(
      'external_libraries',
      $result['_files'],
      'External libraries section should be absent when analysis is disabled.'
    );
  }

  /**
   * Tests that _files summary counts match the number of result items.
   *
   * @covers ::analyze
   */
  public function testFilesSummaryCounts(): void {
    $result = $this->analyzer->analyze();

    foreach ($result['_files'] as $section_key => $section_data) {
      $summary = $section_data['summary'];
      $result_count = count($section_data['results']);
      $summary_total = $summary['errors'] + $summary['warnings'] + $summary['notices'];

      $this->assertEquals(
        $result_count,
        $summary_total,
        "Section '$section_key': summary counts ($summary_total) must match result items count ($result_count)."
      );
    }
  }

  /**
   * Tests that anti-pattern results include file and line information.
   *
   * @covers ::analyze
   * @covers ::analyzeAntiPatterns
   */
  public function testAntiPatternResultsIncludeFileAndLine(): void {
    $result = $this->analyzer->analyze();

    $anti_pattern_results = $result['_files']['anti_patterns']['results'];

    // Filter to only results from our paragraph fixture (has known issues).
    $paragraph_results = array_filter($anti_pattern_results, function (array $item): bool {
      return str_contains($item['details']['file'] ?? '', 'paragraph--text');
    });

    $this->assertNotEmpty(
      $paragraph_results,
      'Should have anti-pattern results from the paragraph fixture template.'
    );

    foreach ($paragraph_results as $item) {
      $this->assertArrayHasKey('details', $item);
      $this->assertArrayHasKey('file', $item['details']);
      $this->assertArrayHasKey('line', $item['details']);
      $this->assertIsString($item['details']['file']);
      $this->assertNotEmpty($item['details']['file']);
      $this->assertIsInt($item['details']['line']);
      $this->assertGreaterThan(0, $item['details']['line']);
    }
  }

  /**
   * Tests full flow through AuditRunner produces valid JSON structure.
   *
   * This is the end-to-end test that validates the complete pipeline:
   * TwigAnalyzer::analyze() -> AuditRunner::normalizeResults() -> JSON.
   *
   * @covers ::analyze
   */
  public function testFullFlowProducesValidJsonStructure(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('twig', FALSE);

    $this->assertNotNull($result);

    // Encode to JSON.
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($json, 'Full flow result must be JSON-serializable.');
    $this->assertNotEmpty($json);

    // Decode and validate the complete structure.
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);

    // Validate top-level keys.
    $required_keys = [
      'audit_id',
      'audit_name',
      'description',
      'timestamp',
      'status',
      'score',
      'summary',
      'findings',
      'metadata',
    ];
    foreach ($required_keys as $key) {
      $this->assertArrayHasKey($key, $decoded, "JSON must contain '$key'.");
    }

    // Validate the JSON can be consumed by AI: all values are primitives
    // or arrays of primitives (no objects, no circular refs).
    $this->assertValidJsonValues($decoded);
  }

  /**
   * Tests that cache bubbling results include entity type information.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBubbling
   */
  public function testCacheBubblingResultsIncludeEntityInfo(): void {
    $result = $this->analyzer->analyze();

    $cache_results = $result['_files']['cache_bubbling']['results'];

    foreach ($cache_results as $item) {
      $this->assertArrayHasKey('details', $item);
      $details = $item['details'];
      $this->assertArrayHasKey('entity_type', $details);
      $this->assertArrayHasKey('file', $details);
      $this->assertNotEmpty($details['entity_type']);
      $this->assertNotEmpty($details['file']);
    }
  }

  /**
   * Tests the buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsFormElements(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $expected_keys = [
      'ignore_cache_analysis',
      'ignore_anti_patterns',
      'ignore_field_sync',
      'ignore_theme_suggestions',
      'ignore_preprocess_analysis',
      'ignore_external_libraries',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $form, "Form should contain '$key' element.");
      $this->assertEquals('checkbox', $form[$key]['#type']);
    }
  }

  /**
   * Tests that the external_libraries section returns valid results.
   *
   * With our test fixtures (no libraries.yml files), the section should
   * be present but have no results.
   *
   * @covers ::analyze
   * @covers ::analyzeExternalLibraries
   */
  public function testExternalLibrariesSectionStructure(): void {
    $result = $this->analyzer->analyze();

    $ext_section = $result['_files']['external_libraries'];
    $this->assertIsArray($ext_section);
    $this->assertArrayHasKey('summary', $ext_section);
    $this->assertArrayHasKey('results', $ext_section);
    $this->assertIsArray($ext_section['results']);

    // With no libraries.yml in fixtures, score should be perfect.
    $ext_factor = $result['score']['factors']['external_libraries'];
    $this->assertEquals(
      100,
      $ext_factor['score'],
      'External libraries score should be 100 when no external libraries found.'
    );
  }

  /**
   * Tests that the theme_suggestions section returns valid structure.
   *
   * @covers ::analyze
   * @covers ::analyzeThemeSuggestions
   */
  public function testThemeSuggestionsSectionStructure(): void {
    $result = $this->analyzer->analyze();

    $suggestions_section = $result['_files']['theme_suggestions'];
    $this->assertIsArray($suggestions_section);
    $this->assertArrayHasKey('summary', $suggestions_section);
    $this->assertArrayHasKey('results', $suggestions_section);
    $this->assertIsArray($suggestions_section['results']);
  }

  /**
   * Tests that field sync reads the display of the template's machine names.
   *
   * Template file names use "-" where the bundle and view mode machine names
   * use "_". A view mode display that is disabled is not used by Drupal, so
   * the default display applies to its template.
   *
   * @covers ::analyze
   * @covers ::analyzeFieldSync
   * @covers ::getViewModeFields
   * @covers ::parseTemplateName
   */
  public function testFieldSyncResolvesMachineNamesOfTemplateSuggestions(): void {
    // Each template renders only some of the fields of its display.
    $article = fn(string $field): string => "<article{{ attributes }}>{{ content.$field }}</article>";
    vfsStream::create([
      'field_sync' => [
        'node--project--teaser-embedded.html.twig' => $article('field_summary'),
        'node--project--card.html.twig' => $article('field_summary'),
        'node--podcast-episode.html.twig' => $article('field_audio'),
      ],
    ], $this->vfsRoot);
    \Drupal::configFactory()->getEditable('audit.settings')
      ->set('scan_directories', 'vfs://root/field_sync')
      ->save();

    $hidden = ['field_a', 'field_b', 'field_c', 'field_d', 'field_e'];
    $this->saveViewDisplay('project', 'default', TRUE, ['field_summary', ...$hidden], []);
    // Every field but the summary is hidden in the embedded teaser.
    $this->saveViewDisplay('project', 'teaser_embedded', TRUE, ['field_summary'], $hidden);
    // The card display is disabled, so cards use the default display.
    $this->saveViewDisplay('project', 'card', FALSE, ['field_summary'], $hidden);
    $this->saveViewDisplay('podcast_episode', 'default', TRUE, ['field_audio', 'field_transcript'], []);

    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);
    $results = $instance->analyze()['_files']['field_sync']['results'];

    $missing = [];
    foreach ($results as $item) {
      if ($item['code'] === 'FIELD_CONFIGURED_NOT_USED') {
        $details = $item['details'];
        $missing[basename($details['file'])][] = $details['bundle'] . '.' . $details['view_mode'] . ':' . $details['field'];
      }
    }
    ksort($missing);

    $this->assertSame([
      'node--podcast-episode.html.twig' => ['podcast_episode.default:field_transcript'],
      'node--project--card.html.twig' => array_map(fn(string $field): string => 'project.card:' . $field, $hidden),
    ], $missing);
  }

  /**
   * Tests that markers and rule overrides apply to every scored section.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBubbling
   * @covers ::analyzeFieldSync
   * @covers ::analyzePreprocessAntiPatterns
   * @covers ::analyzeExternalLibraries
   */
  public function testMarkersAndRuleOverridesApplyToAllSections(): void {
    vfsStream::create([
      'overrides' => [
        'node--project--teaser.html.twig' => "{# audit-ignore-file: FIELD_CONFIGURED_NOT_USED #}\n<article{{ attributes }}>{{ content.field_summary }}</article>\n",
        'overrides.libraries.yml' => "# audit-ignore-file: EXTERNAL_LIBRARY\nmaps:\n  js:\n    https://maps.example.com/api.js: { type: external }\n",
        'overrides.theme' => "<?php\n\nfunction overrides_preprocess_node(array &\$variables) {\n  // audit-ignore-next-line: RENDERER_IN_PREPROCESS\n  \$variables['summary'] = \\Drupal::service('renderer')->render(\$variables['content']['field_summary']);\n}\n",
      ],
    ], $this->vfsRoot);
    \Drupal::configFactory()->getEditable('audit.settings')
      ->set('scan_directories', 'vfs://root/overrides')
      ->set('rule_overrides', 'MISSING_CONTENT_RENDER disabled')
      ->save();
    $this->saveViewDisplay('project', 'teaser', TRUE, ['field_summary', 'field_a'], []);

    $instance = $this->pluginManager->createInstance('twig');
    assert($instance instanceof TwigAnalyzer);
    $output = $instance->analyze();
    $files = $output['_files'];

    // MISSING_CONTENT_RENDER is disabled by the rule override.
    $this->assertSame([], $files['cache_bubbling']['results']);

    // Each remaining finding is acknowledged by its marker.
    $acknowledged = [];
    foreach (['field_sync', 'preprocess_antipatterns', 'external_libraries'] as $section) {
      foreach ($files[$section]['results'] as $item) {
        $acknowledged[$section][] = [$item['code'], $item['severity'], $item['details']['acknowledged'] ?? FALSE];
      }
      $this->assertSame(['errors' => 0, 'warnings' => 0, 'notices' => 0], $files[$section]['summary'], $section);
    }
    $this->assertSame([
      'field_sync' => [['FIELD_CONFIGURED_NOT_USED', 'info', TRUE]],
      'preprocess_antipatterns' => [['RENDERER_IN_PREPROCESS', 'info', TRUE]],
      'external_libraries' => [['EXTERNAL_LIBRARY', 'info', TRUE]],
    ], $acknowledged);

    // Acknowledged and disabled findings do not lower the score.
    foreach (['cache_bubbling', 'field_optimization', 'external_libraries'] as $factor) {
      $this->assertSame(100, $output['score']['factors'][$factor]['score'], $factor);
    }
  }

  /**
   * Saves a node entity view display configuration.
   *
   * @param string $bundle
   *   The bundle machine name.
   * @param string $mode
   *   The view mode machine name.
   * @param bool $status
   *   Whether the display is enabled.
   * @param list<string> $visible
   *   Field names shown in the display.
   * @param list<string> $hidden
   *   Field names hidden in the display.
   */
  protected function saveViewDisplay(string $bundle, string $mode, bool $status, array $visible, array $hidden): void {
    $content = [];
    foreach ($visible as $weight => $field) {
      $content[$field] = [
        'type' => 'string',
        'label' => 'above',
        'settings' => ['link_to_entity' => FALSE],
        'third_party_settings' => [],
        'weight' => $weight,
        'region' => 'content',
      ];
    }
    \Drupal::configFactory()->getEditable("core.entity_view_display.node.$bundle.$mode")
      ->setData([
        'langcode' => 'en',
        'status' => $status,
        'dependencies' => [],
        'id' => "node.$bundle.$mode",
        'targetEntityType' => 'node',
        'bundle' => $bundle,
        'mode' => $mode,
        'content' => $content,
        'hidden' => array_fill_keys($hidden, TRUE),
      ])
      ->save();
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
   * Recursively asserts that all values in the array are JSON-safe.
   *
   * @param array<string|int, mixed> $data
   *   The data to validate.
   * @param string $path
   *   The current path for error messages.
   */
  protected function assertValidJsonValues(array $data, string $path = ''): void {
    foreach ($data as $key => $value) {
      $current_path = $path ? "$path.$key" : (string) $key;

      if (is_array($value)) {
        $this->assertValidJsonValues($value, $current_path);
      }
      elseif ($value !== NULL) {
        $this->assertTrue(
          is_scalar($value),
          "Value at '$current_path' must be scalar or null for JSON, got " . gettype($value)
        );
      }
    }
  }

}
