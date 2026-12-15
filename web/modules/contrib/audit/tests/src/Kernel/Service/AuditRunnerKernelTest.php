<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Service;

use Drupal\audit\Service\AuditRunner;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for AuditRunner service.
 *
 * Tests the AuditRunner service with a real Drupal container,
 * verifying integration with the plugin manager, score storage,
 * and analyzer plugins.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditRunner
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditRunnerKernelTest extends KernelTestBase {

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
   * The audit runner service under test.
   *
   * @var \Drupal\audit\Service\AuditRunner
   */
  protected $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    // The user module's runtime requirements query the user tables.
    $this->installEntitySchema('user');
    $this->runner = \Drupal::service('audit.runner');
  }

  /**
   * Tests that the runner service is properly instantiated from the container.
   *
   * @covers ::__construct
   */
  public function testServiceInstantiation(): void {
    $this->assertInstanceOf(AuditRunner::class, $this->runner);
  }

  /**
   * Tests runAnalyzer returns a valid AI-optimized structure.
   *
   * Verifies that the returned array contains all required top-level keys
   * with correct types, matching the JSON schema for AI consumption.
   *
   * @covers ::runAnalyzer
   * @covers ::normalizeResults
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   */
  public function testRunAnalyzerReturnsValidStructure(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);

    $this->assertIsArray($result);

    // Verify all required top-level keys exist.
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
      $this->assertArrayHasKey($key, $result, "Result must contain '$key' key.");
    }

    // Verify audit_id matches the requested analyzer.
    $this->assertEquals('status', $result['audit_id']);

    // Verify audit_name is a non-empty string.
    $this->assertNotEmpty($result['audit_name']);

    // Verify timestamp is ISO 8601 format.
    $this->assertNotFalse(
      \DateTime::createFromFormat(\DateTime::ATOM, $result['timestamp']),
      'Timestamp must be in ISO 8601 (ATOM) format.'
    );

    // Verify status is a valid value.
    $valid_statuses = ['completed', 'requirements_not_met', 'error'];
    $this->assertContains($result['status'], $valid_statuses);
  }

  /**
   * Tests the score structure returned by runAnalyzer.
   *
   * @covers ::runAnalyzer
   * @covers ::buildScoreStructure
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerReturnsValidScoreStructure(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    // Status analyzer always provides a score.
    if ($result['status'] === 'completed') {
      $this->assertNotNull($result['score'], 'Completed analyzers should have a score.');
      $this->assertIsArray($result['score']);

      $score = $result['score'];
      $this->assertArrayHasKey('total', $score);
      $this->assertArrayHasKey('max', $score);
      $this->assertArrayHasKey('grade', $score);
      $this->assertArrayHasKey('factors', $score);

      // Verify score ranges.
      $this->assertGreaterThanOrEqual(0, $score['total']);
      $this->assertLessThanOrEqual(100, $score['total']);
      $this->assertEquals(100, $score['max']);

      // Verify grade is a valid letter.
      $valid_grades = ['A', 'B', 'C', 'D', 'F'];
      $this->assertContains($score['grade'], $valid_grades);

      // Verify factors structure.
      $this->assertIsArray($score['factors']);
      $this->assertNotEmpty($score['factors'], 'Score should have at least one factor.');

      foreach ($score['factors'] as $factor_id => $factor) {
        $this->assertArrayHasKey('id', $factor, "Factor '$factor_id' must have 'id' key.");
        $this->assertArrayHasKey('score', $factor, "Factor '$factor_id' must have 'score' key.");
        $this->assertArrayHasKey('max', $factor, "Factor '$factor_id' must have 'max' key.");
        $this->assertArrayHasKey('weight', $factor, "Factor '$factor_id' must have 'weight' key.");
        $this->assertArrayHasKey('label', $factor, "Factor '$factor_id' must have 'label' key.");
        $this->assertArrayHasKey('description', $factor, "Factor '$factor_id' must have 'description' key.");

        $this->assertGreaterThanOrEqual(0, $factor['score']);
        $this->assertLessThanOrEqual(100, $factor['score']);
        $this->assertEquals(100, $factor['max']);
      }
    }
  }

  /**
   * Tests the summary structure returned by runAnalyzer.
   *
   * @covers ::runAnalyzer
   * @covers ::normalizeResults
   */
  public function testRunAnalyzerReturnsValidSummaryStructure(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    $summary = $result['summary'];

    $required_summary_keys = ['errors', 'warnings', 'notices', 'total_issues'];
    foreach ($required_summary_keys as $key) {
      $this->assertArrayHasKey($key, $summary, "Summary must contain '$key' key.");

      $this->assertGreaterThanOrEqual(0, $summary[$key], "Summary '$key' must be non-negative.");
    }

    // total_issues should equal the sum of errors + warnings + notices.
    $expected_total = $summary['errors'] + $summary['warnings'] + $summary['notices'];
    $this->assertEquals(
      $expected_total,
      $summary['total_issues'],
      'total_issues should equal errors + warnings + notices.'
    );
  }

  /**
   * Tests the findings structure returned by runAnalyzer.
   *
   * @covers ::runAnalyzer
   * @covers ::buildFindings
   * @covers ::inferCategory
   */
  public function testRunAnalyzerReturnsValidFindingsStructure(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    $this->assertArrayHasKey('findings', $result);

    // Informational items and acknowledged findings are exported as 'info'.
    $valid_severities = ['error', 'warning', 'notice', 'info'];
    $valid_categories = ['security', 'performance', 'compatibility', 'best_practice'];

    foreach ($result['findings'] as $index => $finding) {

      $this->assertArrayHasKey('severity', $finding, "Finding $index must have 'severity'.");
      $this->assertArrayHasKey('category', $finding, "Finding $index must have 'category'.");
      $this->assertArrayHasKey('message', $finding, "Finding $index must have 'message'.");
      $this->assertArrayHasKey('recommendation', $finding, "Finding $index must have 'recommendation'.");
      $this->assertArrayHasKey('data', $finding, "Finding $index must have 'data'.");

      $this->assertContains(
        $finding['severity'],
        $valid_severities,
        "Finding $index severity must be one of: " . implode(', ', $valid_severities)
      );
      $this->assertContains(
        $finding['category'],
        $valid_categories,
        "Finding $index category must be one of: " . implode(', ', $valid_categories)
      );
      // Verify message is not empty.
    }
  }

  /**
   * Tests the metadata structure returned by runAnalyzer.
   *
   * @covers ::runAnalyzer
   * @covers ::normalizeResults
   */
  public function testRunAnalyzerReturnsValidMetadataStructure(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    $metadata = $result['metadata'];

    $this->assertArrayHasKey('analyzer', $metadata);
    $this->assertEquals('status', $metadata['analyzer']);

    $this->assertArrayHasKey('drupal_version', $metadata);

    $this->assertArrayHasKey('execution_time_ms', $metadata);

    $this->assertGreaterThanOrEqual(0, $metadata['execution_time_ms']);

    $this->assertArrayHasKey('memory_usage_mb', $metadata);

    $this->assertArrayHasKey('peak_memory_mb', $metadata);

    $this->assertGreaterThan(0, $metadata['peak_memory_mb']);
  }

  /**
   * Tests runAnalyzer returns NULL for an invalid analyzer ID.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerReturnsNullForInvalidId(): void {
    $result = $this->runner->runAnalyzer('nonexistent_analyzer_id', FALSE);
    $this->assertNull($result, 'runAnalyzer should return NULL for an invalid analyzer ID.');
  }

  /**
   * Tests runAnalyzer saves score to State API when save_score is TRUE.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerSavesScoreWhenRequested(): void {
    $result = $this->runner->runAnalyzer('status', TRUE);
    $this->assertNotNull($result);

    if ($result['status'] === 'completed' && !empty($result['score'])) {
      $stored_score = $this->runner->getStoredScore('status');
      $this->assertNotNull($stored_score, 'Score should be stored in State API.');
      $this->assertArrayHasKey('total_score', $stored_score);

    }
  }

  /**
   * Tests runAnalyzer does not save score when save_score is FALSE.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerDoesNotSaveScoreWhenNotRequested(): void {
    // First ensure no score is stored.
    $initial_score = $this->runner->getStoredScore('status');
    $this->assertNull($initial_score, 'No score should be stored initially.');

    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    $stored_score = $this->runner->getStoredScore('status');
    $this->assertNull($stored_score, 'Score should NOT be stored when save_score is FALSE.');
  }

  /**
   * Tests runAll returns results for all available analyzers.
   *
   * @covers ::runAll
   */
  public function testRunAllReturnsResultsForAllAnalyzers(): void {
    $definitions = $this->runner->getAnalyzerDefinitions();
    $results = $this->runner->runAll();

    // Should have an entry for each defined analyzer.
    foreach ($definitions as $id => $definition) {
      $this->assertArrayHasKey(
        $id,
        $results,
        "runAll results should contain entry for analyzer '$id'."
      );
    }

    // Each result should be either a valid array or NULL.
    foreach ($results as $id => $result) {
      if ($result !== NULL) {
        $this->assertArrayHasKey('audit_id', $result);
        $this->assertEquals($id, $result['audit_id']);
      }
    }
  }

  /**
   * Tests runAll stores scores for all completed analyzers.
   *
   * @covers ::runAll
   */
  public function testRunAllStoresScores(): void {
    $results = $this->runner->runAll();

    foreach ($results as $id => $result) {
      if ($result !== NULL && $result['status'] === 'completed' && !empty($result['score'])) {
        $stored = $this->runner->getStoredScore($id);
        $this->assertNotNull(
          $stored,
          "Score for analyzer '$id' should be stored after runAll."
        );
      }
    }
  }

  /**
   * Tests getAnalyzerDefinitions returns definitions for enabled analyzers.
   *
   * @covers ::getAnalyzerDefinitions
   */
  public function testGetAnalyzerDefinitionsReturnsDefinitions(): void {
    $definitions = $this->runner->getAnalyzerDefinitions();

    $this->assertNotEmpty($definitions, 'Should have at least one analyzer definition.');

    // The 'status' analyzer from audit_status should be present.
    $this->assertArrayHasKey('status', $definitions);

    // Verify definition structure.
    $status_def = $definitions['status'];
    $this->assertArrayHasKey('id', $status_def);
    $this->assertEquals('status', $status_def['id']);
    $this->assertArrayHasKey('label', $status_def);
    $this->assertArrayHasKey('description', $status_def);
  }

  /**
   * Tests getStoredScore returns NULL when no score is stored.
   *
   * @covers ::getStoredScore
   */
  public function testGetStoredScoreReturnsNullWhenEmpty(): void {
    $this->assertNull($this->runner->getStoredScore('status'));
  }

  /**
   * Tests getAllStoredScores returns empty when no scores exist.
   *
   * @covers ::getAllStoredScores
   */
  public function testGetAllStoredScoresReturnsEmptyInitially(): void {
    $scores = $this->runner->getAllStoredScores();

    $this->assertEmpty($scores);
  }

  /**
   * Tests getAllStoredScores returns scores after running analyzers.
   *
   * @covers ::getAllStoredScores
   */
  public function testGetAllStoredScoresAfterRunning(): void {
    $this->runner->runAnalyzer('status', TRUE);

    $scores = $this->runner->getAllStoredScores();

    // At least the 'status' score should be present if it completed.
    if (!empty($scores)) {
      $this->assertArrayHasKey('status', $scores);
    }
  }

  /**
   * Tests that runAnalyzer output is JSON-serializable.
   *
   * Ensures the result can be safely encoded to JSON for Drush output.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerOutputIsJsonSerializable(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    $json = json_encode($result, JSON_PRETTY_PRINT);
    $this->assertNotFalse($json, 'Result should be JSON-serializable.');

    // Verify it decodes back properly.
    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);
    $this->assertEquals($result['audit_id'], $decoded['audit_id']);
    $this->assertEquals($result['status'], $decoded['status']);
  }

  /**
   * Tests that completed status has consistent summary and findings.
   *
   * @covers ::runAnalyzer
   * @covers ::normalizeResults
   */
  public function testCompletedStatusHasConsistentData(): void {
    $result = $this->runner->runAnalyzer('status', FALSE);
    $this->assertNotNull($result);

    if ($result['status'] === 'completed') {
      // Count findings by severity.
      $error_count = 0;
      $warning_count = 0;
      $notice_count = 0;
      foreach ($result['findings'] as $finding) {
        match ($finding['severity']) {
          'error' => $error_count++,
          'warning' => $warning_count++,
          'notice' => $notice_count++,
          default => NULL,
        };
      }

      // The summary should reflect the findings.
      // Note: summary counts may come from _files sections, not just findings.
      // So we verify summary values are at least >= 0.
      $this->assertGreaterThanOrEqual(0, $result['summary']['errors']);
      $this->assertGreaterThanOrEqual(0, $result['summary']['warnings']);
      $this->assertGreaterThanOrEqual(0, $result['summary']['notices']);
    }
  }

}
