<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_status\Kernel\Plugin\AuditAnalyzer;

use Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the StatusAnalyzer plugin.
 *
 * Tests the full analyze() flow with a real Drupal container, verifying
 * that the returned structure is valid JSON-serializable data matching
 * the AI-optimized output specification.
 *
 * @coversDefaultClass \Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class StatusAnalyzerKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_status',
  ];

  /**
   * The audit analyzer plugin manager.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager
   */
  protected $pluginManager;

  /**
   * The status analyzer plugin instance.
   *
   * @var \Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    // The user module's runtime requirements query the user tables.
    $this->installEntitySchema('user');

    $pluginManager = \Drupal::service('plugin.manager.audit_analyzer');
    $this->pluginManager = $pluginManager;

    $instance = $this->pluginManager->createInstance('status');
    assert($instance instanceof StatusAnalyzer);
    $this->analyzer = $instance;
  }

  /**
   * Tests that the status analyzer plugin is discovered and instantiated.
   *
   * @covers ::create
   */
  public function testPluginInstantiation(): void {
    $this->assertInstanceOf(StatusAnalyzer::class, $this->analyzer);
  }

  /**
   * Tests that the plugin has a valid definition.
   *
   * @covers ::create
   */
  public function testPluginDefinition(): void {
    $definitions = $this->pluginManager->getDefinitions();
    $this->assertArrayHasKey('status', $definitions);

    $definition = $definitions['status'];
    $this->assertEquals('status', $definition['id']);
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
   * The StatusAnalyzer defines four sections: system_info, php_version,
   * database_version, and requirements.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsExpectedFileSections(): void {
    $result = $this->analyzer->analyze();

    $expected_sections = [
      'system_info',
      'php_version',
      'php_config',
      'database_version',
      'requirements',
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
   * The StatusAnalyzer defines weights for: php_version, database_version,
   * drupal_requirements, cron_status, and update_status.
   *
   * @covers ::analyze
   * @covers ::calculateScores
   */
  public function testAnalyzeReturnsAllScoreFactors(): void {
    $result = $this->analyzer->analyze();

    $expected_factors = [
      'php_version',
      'php_config',
      'database_version',
      'drupal_requirements',
      'cron_status',
      'update_status',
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

      // Verify weight is a positive integer. Kernel tests run in the CLI,
      // where the PHP configuration is left out of the score (weight 0).
      if ($factor_id !== 'php_config') {
        $this->assertGreaterThan(
          0,
          $factor['weight'],
          "Factor '$factor_id' weight must be > 0."
        );
      }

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

    // Kernel tests run in the CLI, where the PHP configuration does not
    // describe the web server and is left out of the score.
    $expected_weights = [
      'php_version' => 12,
      'php_config' => PHP_SAPI === 'cli' ? 0 : 15,
      'database_version' => 10,
      'database_config' => 13,
      'drupal_requirements' => 30,
      'cron_status' => 10,
      'update_status' => 10,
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
   * Tests that analyze() returns system_info data.
   *
   * @covers ::analyze
   * @covers ::getSystemInfo
   */
  public function testAnalyzeReturnsSystemInfo(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('system_info', $result);
    $this->assertIsArray($result['system_info']);

    // Drupal info.
    $this->assertArrayHasKey('drupal', $result['system_info']);
    $this->assertArrayHasKey('version', $result['system_info']['drupal']);
    $this->assertNotEmpty($result['system_info']['drupal']['version']);
    $this->assertArrayHasKey('major', $result['system_info']['drupal']);
    $this->assertArrayHasKey('minor', $result['system_info']['drupal']);

    // PHP info.
    $this->assertArrayHasKey('php', $result['system_info']);
    $this->assertArrayHasKey('version', $result['system_info']['php']);
    $this->assertEquals(PHP_VERSION, $result['system_info']['php']['version']);
    $this->assertArrayHasKey('major_minor', $result['system_info']['php']);
    $this->assertArrayHasKey('supported_for_drupal', $result['system_info']['php']);

    // Database info.
    $this->assertArrayHasKey('database', $result['system_info']);

    // Server info.
    $this->assertArrayHasKey('server', $result['system_info']);
    $this->assertArrayHasKey('os', $result['system_info']['server']);
    $this->assertEquals(PHP_OS, $result['system_info']['server']['os']);
  }

  /**
   * Tests that analyze() returns PHP analysis data.
   *
   * @covers ::analyze
   * @covers ::analyzePhpVersion
   */
  public function testAnalyzeReturnsPhpAnalysis(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('php_analysis', $result);
    $this->assertIsArray($result['php_analysis']);

    // Must have required fields.
    $this->assertArrayHasKey('results', $result['php_analysis']);
    $this->assertArrayHasKey('errors', $result['php_analysis']);
    $this->assertArrayHasKey('warnings', $result['php_analysis']);
    $this->assertArrayHasKey('notices', $result['php_analysis']);
    $this->assertArrayHasKey('is_compatible', $result['php_analysis']);
    $this->assertArrayHasKey('is_latest', $result['php_analysis']);

    // Type checks.
    $this->assertIsArray($result['php_analysis']['results']);
  }

  /**
   * Tests that analyze() returns database analysis data.
   *
   * @covers ::analyze
   * @covers ::analyzeDatabaseVersion
   */
  public function testAnalyzeReturnsDatabaseAnalysis(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('db_analysis', $result);
    $this->assertIsArray($result['db_analysis']);

    // Must have required fields.
    $this->assertArrayHasKey('results', $result['db_analysis']);
    $this->assertArrayHasKey('errors', $result['db_analysis']);
    $this->assertArrayHasKey('warnings', $result['db_analysis']);
    $this->assertArrayHasKey('notices', $result['db_analysis']);
    $this->assertArrayHasKey('is_compatible', $result['db_analysis']);

    // Type checks.
    $this->assertIsArray($result['db_analysis']['results']);
  }

  /**
   * Tests that analyze() returns requirements analysis data.
   *
   * @covers ::analyze
   * @covers ::analyzeSystemRequirements
   */
  public function testAnalyzeReturnsRequirementsAnalysis(): void {
    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('req_analysis', $result);
    $this->assertIsArray($result['req_analysis']);

    // Must have required fields.
    $this->assertArrayHasKey('results', $result['req_analysis']);
    $this->assertArrayHasKey('errors', $result['req_analysis']);
    $this->assertArrayHasKey('warnings', $result['req_analysis']);
    $this->assertArrayHasKey('notices', $result['req_analysis']);
    $this->assertArrayHasKey('cron_ok', $result['req_analysis']);
    $this->assertArrayHasKey('updates_ok', $result['req_analysis']);
    $this->assertArrayHasKey('total_requirements', $result['req_analysis']);

    // Type checks.
    $this->assertIsArray($result['req_analysis']['results']);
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
  }

  /**
   * Tests that analyze() output integrates with AuditRunner correctly.
   *
   * Runs the status analyzer through the AuditRunner service and validates
   * the full AI-optimized structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeIntegrationWithAuditRunner(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('status', FALSE);

    $this->assertNotNull($result, 'AuditRunner should return non-null for status analyzer.');

    // The runner normalizes the output into AI-optimized format.
    $this->assertEquals('status', $result['audit_id']);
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
      'system_info',
      'php_version',
      'php_config',
      'database_version',
      'requirements',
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
   * Tests system_info check is informational only.
   *
   * @covers ::getAuditChecks
   */
  public function testSystemInfoCheckIsInformationalOnly(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertFalse(
      $checks['system_info']['affects_score'],
      'system_info check should not affect score.'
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
   * The StatusAnalyzer has no external dependencies and should always
   * pass requirements.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmpty(): void {
    $result = $this->analyzer->checkRequirements();

    $this->assertEmpty(
      $result,
      'StatusAnalyzer should have no unmet requirements.'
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
   * Tests that PHP version score is > 0 when running in a supported env.
   *
   * In the kernel test environment, PHP should be compatible with Drupal,
   * so the php_version score should be positive.
   *
   * @covers ::analyze
   * @covers ::analyzePhpVersion
   * @covers ::calculateScores
   */
  public function testPhpVersionScoreIsPositiveInSupportedEnvironment(): void {
    $result = $this->analyzer->analyze();

    $php_factor = $result['score']['factors']['php_version'];
    $this->assertGreaterThan(
      0,
      $php_factor['score'],
      'PHP version score should be positive in a supported environment.'
    );
  }

  /**
   * Tests that database version score is 100 for compatible database.
   *
   * In the kernel test environment, the database should be compatible,
   * so the database_version score should be 100.
   *
   * @covers ::analyze
   * @covers ::analyzeDatabaseVersion
   * @covers ::calculateScores
   */
  public function testDatabaseVersionScoreIsMaxInCompatibleEnvironment(): void {
    $result = $this->analyzer->analyze();

    $db_factor = $result['score']['factors']['database_version'];
    $this->assertEquals(
      100,
      $db_factor['score'],
      'Database version score should be 100 in a compatible environment.'
    );

    // Also verify the analysis confirms compatibility.
    $this->assertTrue($result['db_analysis']['is_compatible']);
  }

  /**
   * Tests that _files summary counts match the number of result items.
   *
   * For sections that have results, the sum of errors + warnings + notices
   * in the summary should match the number of result items.
   *
   * @covers ::analyze
   */
  public function testFilesSummaryCounts(): void {
    $result = $this->analyzer->analyze();

    foreach ($result['_files'] as $section_key => $section_data) {
      $summary = $section_data['summary'];
      // Informational items are listed but not counted in the summary.
      $result_count = count(array_filter(
        $section_data['results'],
        static fn (array $item): bool => ($item['severity'] ?? '') !== 'info',
      ));
      $summary_total = $summary['errors'] + $summary['warnings'] + $summary['notices'];

      $this->assertEquals(
        $result_count,
        $summary_total,
        "Section '$section_key': summary counts ($summary_total) must match result items count ($result_count)."
      );
    }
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
  }

  /**
   * Tests that the system_info section has no result items.
   *
   * The system_info section is informational only and should not produce
   * error/warning/notice items.
   *
   * @covers ::analyze
   */
  public function testSystemInfoSectionHasNoResults(): void {
    $result = $this->analyzer->analyze();

    $system_info_section = $result['_files']['system_info'];
    $this->assertEmpty(
      $system_info_section['results'],
      'system_info section should have no result items.'
    );
    $this->assertEquals(0, $system_info_section['summary']['errors']);
    $this->assertEquals(0, $system_info_section['summary']['warnings']);
    $this->assertEquals(0, $system_info_section['summary']['notices']);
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

    // In the CLI, the PHP configuration factor (15) is left out.
    $this->assertEquals(
      PHP_SAPI === 'cli' ? 85 : 100,
      $total_weight,
      'Score factor weights should sum to 100.'
    );
  }

  /**
   * Tests full flow through AuditRunner produces valid JSON structure.
   *
   * This is the end-to-end test that validates the complete pipeline:
   * StatusAnalyzer::analyze() -> AuditRunner::normalizeResults() -> JSON.
   *
   * @covers ::analyze
   */
  public function testFullFlowProducesValidJsonStructure(): void {
    /** @var \Drupal\audit\Service\AuditRunner $runner */
    $runner = \Drupal::service('audit.runner');
    $result = $runner->runAnalyzer('status', FALSE);

    $this->assertNotNull($result);

    // Encode to JSON.
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($json, 'Full flow result must be JSON-serializable.');
    $this->assertNotEmpty($json);

    // Decode and validate the complete structure.
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);
  }

}
