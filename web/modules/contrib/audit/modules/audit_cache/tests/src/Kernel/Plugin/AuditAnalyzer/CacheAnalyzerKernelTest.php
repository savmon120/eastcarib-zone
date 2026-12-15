<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_cache\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the CacheAnalyzer plugin.
 *
 * Tests the full analyze() flow with a real Drupal container, verifying
 * that the analyzer discovers cache bins, detects backend issues, and
 * produces JSON-serializable results matching the AI-optimized format.
 *
 * @coversDefaultClass \Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class CacheAnalyzerKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_cache',
  ];

  /**
   * The audit analyzer plugin manager.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager
   */
  protected $pluginManager;

  /**
   * The cache analyzer plugin instance.
   *
   * @var \Drupal\audit_cache\Plugin\AuditAnalyzer\CacheAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_cache']);

    $this->pluginManager = \Drupal::service('plugin.manager.audit_analyzer');

    $instance = $this->pluginManager->createInstance('cache');
    assert($instance instanceof CacheAnalyzer);
    $this->analyzer = $instance;
  }

  /**
   * Tests that the cache analyzer plugin is discovered and instantiated.
   *
   * @covers ::create
   */
  public function testPluginInstantiation(): void {
    $this->assertInstanceOf(CacheAnalyzer::class, $this->analyzer);
  }

  /**
   * Tests that the plugin has a valid definition.
   *
   * @covers ::create
   */
  public function testPluginDefinition(): void {
    $definitions = $this->pluginManager->getDefinitions();
    $this->assertArrayHasKey('cache', $definitions);

    $definition = $definitions['cache'];
    $this->assertEquals('cache', $definition['id']);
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
   * The CacheAnalyzer defines three sections: bin_config, backend_config,
   * and tag_usage.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedFileSections(): void {
    $result = $this->analyzer->analyze();

    $expected_sections = [
      'bin_config',
      'backend_config',
      'tag_usage',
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
   * The CacheAnalyzer defines weights for: backend_config, bin_config,
   * and tag_usage.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAnalyzeReturnsAllScoreFactors(): void {
    $result = $this->analyzer->analyze();

    $expected_factors = [
      'backend_config',
      'bin_config',
      'tag_usage',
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
      'backend_config' => 35,
      'bin_config' => 30,
      'tag_usage' => 35,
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
   * Tests that bin_config section discovers cache bins.
   *
   * Verifies that at least some cache bins are discovered with their
   * backend information.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBins
   * @covers ::discoverCacheBins
   */
  public function testBinConfigDiscoversCacheBins(): void {
    $result = $this->analyzer->analyze();
    $bin_data = $result['_files']['bin_config'];

    // Should have at least a summary result.
    $this->assertNotEmpty($bin_data['results']);

    // Find the summary result with bin data.
    $bin_summary = NULL;
    foreach ($bin_data['results'] as $item) {
      if (($item['code'] ?? '') === 'BIN_SUMMARY') {
        $bin_summary = $item;
        break;
      }
    }

    $this->assertNotNull($bin_summary, 'bin_config should have a BIN_SUMMARY result');
    $this->assertArrayHasKey('details', $bin_summary);
    $this->assertArrayHasKey('total_bins', $bin_summary['details']);
    $this->assertArrayHasKey('bins', $bin_summary['details']);

    // Should have discovered at least some bins.
    $this->assertGreaterThan(
      0,
      $bin_summary['details']['total_bins'],
      'Should discover at least one cache bin.'
    );
  }

  /**
   * Tests that cache bins have required backend information.
   *
   * @covers ::analyze
   * @covers ::discoverCacheBins
   */
  public function testCacheBinsHaveBackendInfo(): void {
    $result = $this->analyzer->analyze();
    $bin_data = $result['_files']['bin_config'];

    // Find the summary with bins.
    $bins = [];
    foreach ($bin_data['results'] as $item) {
      if (($item['code'] ?? '') === 'BIN_SUMMARY') {
        $bins = $item['details']['bins'] ?? [];
        break;
      }
    }

    $this->assertNotEmpty($bins);

    // Check that each bin has required info.
    foreach ($bins as $bin_name => $bin_info) {
      $this->assertArrayHasKey(
        'backend_class',
        $bin_info,
        "Bin '$bin_name' must have backend_class."
      );
      $this->assertArrayHasKey(
        'backend_label',
        $bin_info,
        "Bin '$bin_name' must have backend_label."
      );
      $this->assertNotEmpty($bin_info['backend_class']);
    }
  }

  /**
   * Tests that backend_config section analyzes default cache backend.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBackend
   */
  public function testBackendConfigAnalyzesDefaultBackend(): void {
    $result = $this->analyzer->analyze();
    $backend_data = $result['_files']['backend_config'];

    // Should have at least one result about the default backend.
    $this->assertNotEmpty($backend_data['results']);

    // Look for the default backend result.
    $has_default_backend_result = FALSE;
    foreach ($backend_data['results'] as $item) {
      if (in_array($item['code'] ?? '', ['DEFAULT_BACKEND_DATABASE', 'DEFAULT_BACKEND_FAST'], TRUE)) {
        $has_default_backend_result = TRUE;
        $this->assertArrayHasKey('details', $item);
        $this->assertArrayHasKey('backend_class', $item['details']);
        $this->assertArrayHasKey('backend_label', $item['details']);
        break;
      }
    }

    $this->assertTrue(
      $has_default_backend_result,
      'backend_config should report on the default cache backend.'
    );
  }

  /**
   * Tests that backend_config detects page cache module status.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBackend
   */
  public function testBackendConfigChecksPageCacheModule(): void {
    $result = $this->analyzer->analyze();
    $backend_data = $result['_files']['backend_config'];

    // Verify we get results about page cache status (enabled or disabled).
    // In kernel tests, the page_cache module might be enabled or not,
    // so we just verify that we get some results in this section.
    $this->assertNotEmpty(
      $backend_data['results'],
      'Backend config results should contain page cache status information'
    );
  }

  /**
   * Tests that backend_config checks page cache max-age setting.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheBackend
   */
  public function testBackendConfigChecksPageCacheMaxAge(): void {
    $result = $this->analyzer->analyze();
    $backend_data = $result['_files']['backend_config'];

    // Should report on page cache max-age setting.
    $has_max_age_result = FALSE;
    foreach ($backend_data['results'] as $item) {
      if (in_array($item['code'] ?? '', [
        'PAGE_CACHE_MAX_AGE_ZERO',
        'PAGE_CACHE_MAX_AGE_LOW',
        'PAGE_CACHE_MAX_AGE_OK',
      ], TRUE)) {
        $has_max_age_result = TRUE;
        $this->assertArrayHasKey('details', $item);
        $this->assertArrayHasKey('value', $item['details']);
        $this->assertIsInt($item['details']['value']);
        break;
      }
    }

    $this->assertTrue(
      $has_max_age_result,
      'backend_config should report on page cache max-age setting.'
    );
  }

  /**
   * Tests that tag_usage section scans custom code for patterns.
   *
   * In kernel tests with no custom code, this should return empty results.
   *
   * @covers ::analyze
   * @covers ::analyzeCacheTagUsage
   */
  public function testTagUsageScansCustomCode(): void {
    $result = $this->analyzer->analyze();
    $tag_data = $result['_files']['tag_usage'];

    // Should have at least a summary result about file scanning.
    $this->assertNotEmpty($tag_data['results']);

    $has_scan_summary = FALSE;
    foreach ($tag_data['results'] as $item) {
      if (($item['code'] ?? '') === 'TAG_SCAN_SUMMARY') {
        $has_scan_summary = TRUE;
        $this->assertArrayHasKey('details', $item);
        $this->assertArrayHasKey('files_scanned', $item['details']);
        $this->assertIsInt($item['details']['files_scanned']);
        $this->assertGreaterThanOrEqual(0, $item['details']['files_scanned']);
        break;
      }
    }

    $this->assertTrue(
      $has_scan_summary,
      'tag_usage should include a TAG_SCAN_SUMMARY result.'
    );
  }

  /**
   * Tests that result items in _files sections have correct structure.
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
   * Runs the cache analyzer through the AuditRunner service and validates
   * the full AI-optimized structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIntegrationWithAuditRunner(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('cache', FALSE);

    $this->assertNotNull($result, 'AuditRunner should return non-null for cache analyzer.');

    // The runner normalizes the output into AI-optimized format.
    $this->assertEquals('cache', $result['audit_id']);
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

    // Findings should be present.
    $this->assertNotEmpty($result['findings']);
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
      'backend_issues',
      'bin_issues',
      'tag_issues',
      'bin_inventory',
      'backend_status',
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
   * Tests bin_inventory and backend_status checks are informational only.
   *
   * @covers ::getAuditChecks
   */
  public function testInformationalChecksDoNotAffectScore(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertFalse(
      $checks['bin_inventory']['affects_score'],
      'bin_inventory check should not affect score.'
    );
    $this->assertFalse(
      $checks['backend_status']['affects_score'],
      'backend_status check should not affect score.'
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
   * The CacheAnalyzer has no external dependencies and should always
   * pass requirements.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmpty(): void {
    $result = $this->analyzer->checkRequirements();

    $this->assertEmpty(
      $result,
      'CacheAnalyzer should have no unmet requirements.'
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

    // Same score values (environment does not change between calls).
    foreach ($result1['score']['factors'] as $id => $factor1) {
      $this->assertEquals(
        $factor1['score'],
        $result2['score']['factors'][$id]['score'],
        "Factor '$id' score should be the same across calls."
      );
    }

    // Same number of discovered bins.
    $bins1 = 0;
    $bins2 = 0;
    foreach ($result1['_files']['bin_config']['results'] as $item) {
      if (($item['code'] ?? '') === 'BIN_SUMMARY') {
        $bins1 = $item['details']['total_bins'] ?? 0;
        break;
      }
    }
    foreach ($result2['_files']['bin_config']['results'] as $item) {
      if (($item['code'] ?? '') === 'BIN_SUMMARY') {
        $bins2 = $item['details']['total_bins'] ?? 0;
        break;
      }
    }
    $this->assertEquals($bins1, $bins2, 'Same cache bins should be discovered.');
  }

  /**
   * Tests full flow through AuditRunner produces valid JSON structure.
   *
   * This is the end-to-end test that validates the complete pipeline:
   * CacheAnalyzer::analyze() -> AuditRunner::normalizeResults() -> JSON.
   *
   * @covers ::analyze
   */
  public function testFullFlowProducesValidJsonStructure(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('cache', FALSE);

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
   * Tests that _files summary counts match the number of result items.
   *
   * For sections that have results, the sum of errors + warnings + notices
   * in the summary should match the number of result items with those
   * severities. Informational items (severity 'info') are intentionally
   * excluded from summary counts.
   *
   * @covers ::analyze
   */
  public function testFilesSummaryCounts(): void {
    $result = $this->analyzer->analyze();

    foreach ($result['_files'] as $section_key => $section_data) {
      $summary = $section_data['summary'];
      $countable = array_filter(
        $section_data['results'],
        fn(array $item): bool => in_array($item['severity'] ?? 'info', ['error', 'warning', 'notice'], TRUE)
      );
      $result_count = count($countable);
      $summary_total = $summary['errors'] + $summary['warnings'] + $summary['notices'];

      $this->assertEquals(
        $result_count,
        $summary_total,
        "Section '$section_key': summary counts ($summary_total) must match countable result items ($result_count)."
      );
    }
  }

  /**
   * Tests that isDatabaseBackend() correctly identifies database backends.
   *
   * Uses reflection to test the protected method.
   *
   * @covers ::isDatabaseBackend
   */
  public function testIsDatabaseBackendDetection(): void {
    // Use reflection to access the protected method.
    $reflection = new \ReflectionMethod($this->analyzer, 'isDatabaseBackend');

    // Database backend classes should return TRUE.
    $this->assertTrue(
      $reflection->invoke($this->analyzer, 'Drupal\Core\Cache\DatabaseBackend')
    );

    // Fast backend classes should return FALSE.
    $this->assertFalse(
      $reflection->invoke($this->analyzer, 'Drupal\redis\Cache\PhpRedis')
    );

    // Classes with 'Database' in the name should return TRUE.
    $this->assertTrue(
      $reflection->invoke($this->analyzer, 'Some\Database\CacheBackend')
    );
  }

  /**
   * Tests that getBackendLabel() returns appropriate labels.
   *
   * Uses reflection to test the protected method. Note that is_subclass_of()
   * requires the class to be loadable, so for non-existent classes, we get
   * the short name.
   *
   * @covers ::getBackendLabel
   */
  public function testGetBackendLabel(): void {
    // Use reflection to access the protected method.
    $reflection = new \ReflectionMethod($this->analyzer, 'getBackendLabel');

    // Bin backend instances (what the cache factory returns) get the label.
    $this->assertEquals(
      'Redis',
      $reflection->invoke($this->analyzer, 'Drupal\redis\Cache\PhpRedis')
    );
    $this->assertEquals(
      'ChainedFast',
      $reflection->invoke($this->analyzer, 'Drupal\Core\Cache\ChainedFastBackend')
    );
    $this->assertEquals(
      'Database',
      $reflection->invoke($this->analyzer, 'Drupal\Core\Cache\DatabaseBackend')
    );

    // Unknown classes return the short class name.
    $this->assertEquals(
      'UnknownBackend',
      $reflection->invoke($this->analyzer, 'Drupal\Custom\Cache\UnknownBackend')
    );
  }

  /**
   * Tests that only the cache bins registered on the site are discovered.
   *
   * Bins of modules that are not installed (page_cache, toolbar, rest,
   * migrate, jsonapi) must not be listed, and every registered bin must be,
   * whatever the database driver, table prefix and cache backend are.
   *
   * @covers ::discoverCacheBins
   */
  public function testDiscoversExactlyTheRegisteredBins(): void {
    $registered = \Drupal::getContainer()->getParameter('cache_bins');
    $this->assertIsArray($registered);
    $expected = [];
    foreach ($registered as $bin) {
      $expected[] = 'cache_' . $bin;
    }
    sort($expected);

    $reflection = new \ReflectionMethod($this->analyzer, 'discoverCacheBins');
    $bins = $reflection->invoke($this->analyzer);

    $this->assertSame($expected, array_keys($bins));
    $this->assertArrayHasKey('cache_access_policy', $bins);
    foreach (['cache_page', 'cache_toolbar', 'cache_rest', 'cache_migrate', 'cache_jsonapi_normalizations'] as $missing) {
      $this->assertArrayNotHasKey($missing, $bins);
    }
  }

  /**
   * Tests reading the cachetags table without loading entity-specific tags.
   *
   * @covers ::readCacheTagsFromDatabase
   * @covers ::getCachetagsRowCount
   */
  public function testReadCacheTagsFromDatabase(): void {
    // The checksum service creates the cachetags table on demand.
    \Drupal::service('cache_tags.invalidator.checksum')->invalidateTags(['config:system.site']);
    $database = \Drupal::database();
    $database->delete('cachetags')->execute();
    $rows = [
      'node_list' => 30,
      'config:system.site' => 5,
      'node:42' => 100,
      'user:1' => 50,
      'library_info' => 12,
      'taxonomy_term_list:tags' => 1,
    ];
    foreach ($rows as $tag => $invalidations) {
      $database->insert('cachetags')->fields(['tag' => $tag, 'invalidations' => $invalidations])->execute();
    }

    $read = new \ReflectionMethod($this->analyzer, 'readCacheTagsFromDatabase');
    // Entity-specific tags are not loaded and the most invalidated come
    // first, so a capped read keeps the tags that matter.
    $this->assertSame([
      'node_list' => 30,
      'library_info' => 12,
      'config:system.site' => 5,
      'taxonomy_term_list:tags' => 1,
    ], $read->invoke($this->analyzer));

    // The bloat check counts every row, entity-specific tags included.
    $count = new \ReflectionMethod($this->analyzer, 'getCachetagsRowCount');
    $this->assertSame(6, $count->invoke($this->analyzer));
  }

  /**
   * Recursively asserts that all values in the array are JSON-safe.
   *
   * @param array<string, mixed> $data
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
