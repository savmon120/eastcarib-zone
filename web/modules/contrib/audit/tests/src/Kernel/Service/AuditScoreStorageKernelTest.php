<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Service;

use Drupal\audit\Service\AuditScoreStorage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for AuditScoreStorage service.
 *
 * Tests the AuditScoreStorage service with real State API integration,
 * verifying saveScore/getScore roundtrip, project score calculation,
 * index management, and data formatting for external API.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditScoreStorage
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditScoreStorageKernelTest extends KernelTestBase {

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
   * The audit score storage service under test.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage
   */
  protected AuditScoreStorage $scoreStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    $this->scoreStorage = \Drupal::service('audit.score_storage');
  }

  /**
   * Tests that the score storage service is properly instantiated.
   *
   * @covers ::__construct
   */
  public function testServiceInstantiation(): void {
    $this->assertInstanceOf(AuditScoreStorage::class, $this->scoreStorage);
  }

  /**
   * Tests saveScore and getScore roundtrip with valid data.
   *
   * @covers ::saveScore
   * @covers ::getScore
   */
  public function testSaveScoreGetScoreRoundtrip(): void {
    $score_data = [
      'factors' => [
        'php_version' => [
          'score' => 90,
          'weight' => 30,
          'label' => 'PHP Version',
          'description' => 'PHP version is up to date.',
        ],
        'db_version' => [
          'score' => 80,
          'weight' => 20,
          'label' => 'Database Version',
          'description' => 'Database version check.',
        ],
      ],
    ];
    $summary = [
      'errors' => 1,
      'warnings' => 3,
      'notices' => 2,
    ];

    $this->scoreStorage->saveScore('status', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('status');
    $this->assertNotNull($stored, 'Stored score should not be NULL after saving.');

    // Verify stored data structure.
    $this->assertArrayHasKey('timestamp', $stored);
    $this->assertArrayHasKey('total_score', $stored);
    $this->assertArrayHasKey('factors', $stored);
    $this->assertArrayHasKey('errors', $stored);
    $this->assertArrayHasKey('warnings', $stored);
    $this->assertArrayHasKey('notices', $stored);

    // Verify summary values are stored correctly.
    $this->assertEquals(1, $stored['errors']);
    $this->assertEquals(3, $stored['warnings']);
    $this->assertEquals(2, $stored['notices']);

    // Verify factors are preserved.
    $this->assertCount(2, $stored['factors']);
    $this->assertArrayHasKey('php_version', $stored['factors']);
    $this->assertArrayHasKey('db_version', $stored['factors']);

    // Verify timestamp is recent.
    $this->assertGreaterThanOrEqual(time() - 5, $stored['timestamp']);
  }

  /**
   * Tests that saveScore calculates correct weighted total score.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreCalculatesWeightedTotalScore(): void {
    // Factor 1: score 90, weight 30 => 2700
    // Factor 2: score 80, weight 20 => 1600
    // Total: 4300 / 50 = 86.
    $score_data = [
      'factors' => [
        'factor_a' => ['score' => 90, 'weight' => 30],
        'factor_b' => ['score' => 80, 'weight' => 20],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('test_analyzer', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('test_analyzer');
    $this->assertNotNull($stored);
    $this->assertEquals(86, $stored['total_score']);
  }

  /**
   * Tests total score calculation with empty factors.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithEmptyFactorsReturnsZero(): void {
    $score_data = ['factors' => []];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('empty_analyzer', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('empty_analyzer');
    $this->assertNotNull($stored);
    $this->assertEquals(0, $stored['total_score']);
  }

  /**
   * Tests total score with zero-weight factors.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithZeroWeightFactors(): void {
    $score_data = [
      'factors' => [
        'factor_a' => ['score' => 100, 'weight' => 0],
        'factor_b' => ['score' => 50, 'weight' => 0],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('zero_weight', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('zero_weight');
    $this->assertNotNull($stored);
    $this->assertEquals(0, $stored['total_score']);
  }

  /**
   * Tests getScore returns NULL for non-existent analyzer.
   *
   * @covers ::getScore
   */
  public function testGetScoreReturnsNullForNonexistent(): void {
    $result = $this->scoreStorage->getScore('nonexistent_analyzer');
    $this->assertNull($result);
  }

  /**
   * Tests saveScore updates existing score data.
   *
   * @covers ::saveScore
   * @covers ::getScore
   */
  public function testSaveScoreOverwritesPreviousScore(): void {
    $score_data_v1 = [
      'factors' => [
        'factor' => ['score' => 50, 'weight' => 10],
      ],
    ];
    $summary_v1 = ['errors' => 5, 'warnings' => 3, 'notices' => 1];

    $this->scoreStorage->saveScore('updatable', $score_data_v1, $summary_v1);
    $stored_v1 = $this->scoreStorage->getScore('updatable');
    $this->assertNotNull($stored_v1);
    $this->assertEquals(50, $stored_v1['total_score']);
    $this->assertEquals(5, $stored_v1['errors']);

    // Overwrite with new data.
    $score_data_v2 = [
      'factors' => [
        'factor' => ['score' => 95, 'weight' => 10],
      ],
    ];
    $summary_v2 = ['errors' => 0, 'warnings' => 1, 'notices' => 0];

    $this->scoreStorage->saveScore('updatable', $score_data_v2, $summary_v2);
    $stored_v2 = $this->scoreStorage->getScore('updatable');
    $this->assertNotNull($stored_v2);
    $this->assertEquals(95, $stored_v2['total_score']);
    $this->assertEquals(0, $stored_v2['errors']);
    $this->assertEquals(1, $stored_v2['warnings']);
  }

  /**
   * Tests getAllScores returns empty array when no scores exist.
   *
   * @covers ::getAllScores
   */
  public function testGetAllScoresReturnsEmptyInitially(): void {
    $scores = $this->scoreStorage->getAllScores();
    $this->assertEmpty($scores);
  }

  /**
   * Tests getAllScores returns all stored scores keyed by analyzer ID.
   *
   * @covers ::getAllScores
   */
  public function testGetAllScoresReturnsMultipleScores(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('analyzer_a', $score_data, $summary);
    $this->scoreStorage->saveScore('analyzer_b', $score_data, $summary);
    $this->scoreStorage->saveScore('analyzer_c', $score_data, $summary);

    $scores = $this->scoreStorage->getAllScores();
    $this->assertCount(3, $scores);
    $this->assertArrayHasKey('analyzer_a', $scores);
    $this->assertArrayHasKey('analyzer_b', $scores);
    $this->assertArrayHasKey('analyzer_c', $scores);

    // Each score should have valid structure.
    foreach ($scores as $analyzer_id => $data) {
      $this->assertArrayHasKey('total_score', $data, "Score for '$analyzer_id' must have 'total_score'.");
      $this->assertArrayHasKey('timestamp', $data, "Score for '$analyzer_id' must have 'timestamp'.");
      $this->assertEquals(80, $data['total_score']);
    }
  }

  /**
   * Tests getDataForExternalApi returns correctly formatted data.
   *
   * @covers ::getDataForExternalApi
   */
  public function testGetDataForExternalApiFormat(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 85, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 1, 'warnings' => 2, 'notices' => 0];

    $this->scoreStorage->saveScore('status', $score_data, $summary);

    $api_data = $this->scoreStorage->getDataForExternalApi();

    // Verify required top-level keys.
    $this->assertArrayHasKey('site_uuid', $api_data);
    $this->assertArrayHasKey('collected_at', $api_data);
    $this->assertArrayHasKey('analyzers', $api_data);

    // Verify collected_at is a recent timestamp.
    $this->assertGreaterThanOrEqual(time() - 5, $api_data['collected_at']);

    // Verify analyzers contain our stored score.
    $this->assertArrayHasKey('status', $api_data['analyzers']);
  }

  /**
   * Tests getDataForExternalApi returns empty analyzers when no scores exist.
   *
   * @covers ::getDataForExternalApi
   */
  public function testGetDataForExternalApiWithNoScores(): void {
    $api_data = $this->scoreStorage->getDataForExternalApi();
    $this->assertArrayHasKey('analyzers', $api_data);
    $this->assertEmpty($api_data['analyzers']);
  }

  /**
   * Tests deleteScore removes a specific analyzer score.
   *
   * @covers ::deleteScore
   */
  public function testDeleteScoreRemovesScore(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 75, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('to_delete', $score_data, $summary);
    $this->assertNotNull($this->scoreStorage->getScore('to_delete'));

    $this->scoreStorage->deleteScore('to_delete');

    $this->assertNull($this->scoreStorage->getScore('to_delete'));
  }

  /**
   * Tests deleteScore removes analyzer from the index.
   *
   * @covers ::deleteScore
   */
  public function testDeleteScoreRemovesFromIndex(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 70, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('keep_me', $score_data, $summary);
    $this->scoreStorage->saveScore('delete_me', $score_data, $summary);

    $this->assertCount(2, $this->scoreStorage->getAllScores());

    $this->scoreStorage->deleteScore('delete_me');

    $all_scores = $this->scoreStorage->getAllScores();
    $this->assertCount(1, $all_scores);
    $this->assertArrayHasKey('keep_me', $all_scores);
    $this->assertArrayNotHasKey('delete_me', $all_scores);
  }

  /**
   * Tests deleteScore for non-existent analyzer does not throw.
   *
   * @covers ::deleteScore
   */
  public function testDeleteScoreForNonexistentDoesNotThrow(): void {
    // Should not throw any exception.
    $this->scoreStorage->deleteScore('never_existed');
    $this->assertNull($this->scoreStorage->getScore('never_existed'));
  }

  /**
   * Tests clearAll removes all stored scores.
   *
   * @covers ::clearAll
   */
  public function testClearAllRemovesAllScores(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 60, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('analyzer_1', $score_data, $summary);
    $this->scoreStorage->saveScore('analyzer_2', $score_data, $summary);
    $this->scoreStorage->saveScore('analyzer_3', $score_data, $summary);

    $this->assertCount(3, $this->scoreStorage->getAllScores());

    $this->scoreStorage->clearAll();

    $this->assertEmpty($this->scoreStorage->getAllScores());
    $this->assertNull($this->scoreStorage->getScore('analyzer_1'));
    $this->assertNull($this->scoreStorage->getScore('analyzer_2'));
    $this->assertNull($this->scoreStorage->getScore('analyzer_3'));
  }

  /**
   * Tests clearAll on empty storage does not throw.
   *
   * @covers ::clearAll
   */
  public function testClearAllOnEmptyStorageDoesNotThrow(): void {
    $this->scoreStorage->clearAll();
    $this->assertEmpty($this->scoreStorage->getAllScores());
  }

  /**
   * Tests hasScore returns TRUE for stored analyzer.
   *
   * @covers ::hasScore
   */
  public function testHasScoreReturnsTrueForStoredAnalyzer(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 88, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('existing', $score_data, $summary);

    $this->assertTrue($this->scoreStorage->hasScore('existing'));
  }

  /**
   * Tests hasScore returns FALSE for non-existent analyzer.
   *
   * @covers ::hasScore
   */
  public function testHasScoreReturnsFalseForNonexistent(): void {
    $this->assertFalse($this->scoreStorage->hasScore('nonexistent'));
  }

  /**
   * Tests hasScore returns FALSE after score deletion.
   *
   * @covers ::hasScore
   * @covers ::deleteScore
   */
  public function testHasScoreReturnsFalseAfterDeletion(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 70, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('temporary', $score_data, $summary);
    $this->assertTrue($this->scoreStorage->hasScore('temporary'));

    $this->scoreStorage->deleteScore('temporary');
    $this->assertFalse($this->scoreStorage->hasScore('temporary'));
  }

  /**
   * Tests getLastUpdate returns timestamp for stored analyzer.
   *
   * @covers ::getLastUpdate
   */
  public function testGetLastUpdateReturnsTimestamp(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 77, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $before = time();
    $this->scoreStorage->saveScore('timestamped', $score_data, $summary);
    $after = time();

    $last_update = $this->scoreStorage->getLastUpdate('timestamped');
    $this->assertNotNull($last_update);
    $this->assertGreaterThanOrEqual($before, $last_update);
    $this->assertLessThanOrEqual($after, $last_update);
  }

  /**
   * Tests getLastUpdate returns NULL for non-existent analyzer.
   *
   * @covers ::getLastUpdate
   */
  public function testGetLastUpdateReturnsNullForNonexistent(): void {
    $this->assertNull($this->scoreStorage->getLastUpdate('nonexistent'));
  }

  /**
   * Tests getTotalScore returns correct weighted score.
   *
   * @covers ::getTotalScore
   */
  public function testGetTotalScoreReturnsWeightedScore(): void {
    // Factor A: 100 * 60 = 6000
    // Factor B: 50 * 40 = 2000
    // Total: 8000 / 100 = 80.
    $score_data = [
      'factors' => [
        'factor_a' => ['score' => 100, 'weight' => 60],
        'factor_b' => ['score' => 50, 'weight' => 40],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('weighted', $score_data, $summary);

    $total = $this->scoreStorage->getTotalScore('weighted');
    $this->assertNotNull($total);
    $this->assertEquals(80, $total);
  }

  /**
   * Tests getTotalScore returns NULL for non-existent analyzer.
   *
   * @covers ::getTotalScore
   */
  public function testGetTotalScoreReturnsNullForNonexistent(): void {
    $this->assertNull($this->scoreStorage->getTotalScore('nonexistent'));
  }

  /**
   * Tests calculateAndSaveProjectScore computes and stores project score.
   *
   * @covers ::calculateAndSaveProjectScore
   * @covers ::getProjectScore
   */
  public function testCalculateAndSaveProjectScore(): void {
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    // Save scores for two analyzers.
    $this->scoreStorage->saveScore('analyzer_a', [
      'factors' => [
        'factor' => ['score' => 90, 'weight' => 10],
      ],
    ], $summary);

    $this->scoreStorage->saveScore('analyzer_b', [
      'factors' => [
        'factor' => ['score' => 70, 'weight' => 10],
      ],
    ], $summary);

    $this->scoreStorage->calculateAndSaveProjectScore();

    $project_score = $this->scoreStorage->getProjectScore();
    $this->assertNotNull($project_score, 'Project score should be stored after calculation.');
    $this->assertArrayHasKey('score', $project_score);
    $this->assertArrayHasKey('timestamp', $project_score);
    $this->assertArrayHasKey('analyzers_count', $project_score);

    // Verify score is within valid range.
    $this->assertGreaterThanOrEqual(0, $project_score['score']);
    $this->assertLessThanOrEqual(100, $project_score['score']);

    // Verify analyzers count.
    $this->assertEquals(2, $project_score['analyzers_count']);

    // Verify timestamp is recent.
    $this->assertGreaterThanOrEqual(time() - 5, $project_score['timestamp']);
  }

  /**
   * Tests calculateAndSaveProjectScore with empty scores deletes project score.
   *
   * @covers ::calculateAndSaveProjectScore
   * @covers ::getProjectScore
   */
  public function testCalculateAndSaveProjectScoreWithEmptyScores(): void {
    // First store a project score.
    $this->scoreStorage->saveScore('temp', [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ], ['errors' => 0, 'warnings' => 0, 'notices' => 0]);
    $this->scoreStorage->calculateAndSaveProjectScore();
    $this->assertNotNull($this->scoreStorage->getProjectScore());

    // Clear all scores and recalculate.
    $this->scoreStorage->clearAll();
    $this->scoreStorage->calculateAndSaveProjectScore();

    $this->assertNull(
      $this->scoreStorage->getProjectScore(),
      'Project score should be NULL when no individual scores exist.'
    );
  }

  /**
   * Tests getProjectScore returns NULL when never calculated.
   *
   * @covers ::getProjectScore
   */
  public function testGetProjectScoreReturnsNullInitially(): void {
    $this->assertNull($this->scoreStorage->getProjectScore());
  }

  /**
   * Tests deleteProjectScore removes the project score.
   *
   * @covers ::deleteProjectScore
   * @covers ::getProjectScore
   */
  public function testDeleteProjectScore(): void {
    $this->scoreStorage->saveScore('for_project', [
      'factors' => [
        'factor' => ['score' => 75, 'weight' => 10],
      ],
    ], ['errors' => 0, 'warnings' => 0, 'notices' => 0]);
    $this->scoreStorage->calculateAndSaveProjectScore();
    $this->assertNotNull($this->scoreStorage->getProjectScore());

    $this->scoreStorage->deleteProjectScore();

    $this->assertNull($this->scoreStorage->getProjectScore());
  }

  /**
   * Tests saveScore handles missing summary keys gracefully.
   *
   * @covers ::saveScore
   */
  public function testSaveScoreHandlesMissingSummaryKeys(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 50, 'weight' => 10],
      ],
    ];
    // Partial summary with missing keys.
    $summary = ['errors' => 2];

    $this->scoreStorage->saveScore('partial_summary', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('partial_summary');
    $this->assertNotNull($stored);
    $this->assertEquals(2, $stored['errors']);
    $this->assertEquals(0, $stored['warnings']);
    $this->assertEquals(0, $stored['notices']);
  }

  /**
   * Tests saveScore handles missing factors key gracefully.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreHandlesMissingFactorsKey(): void {
    // Score data without 'factors' key.
    $score_data = [];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('no_factors', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('no_factors');
    $this->assertNotNull($stored);
    $this->assertEquals(0, $stored['total_score']);
    $this->assertEmpty($stored['factors']);
  }

  /**
   * Tests saveScore handles factors with missing score/weight keys.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithFactorsMissingScoreWeight(): void {
    $score_data = [
      'factors' => [
        'factor_a' => ['score' => 80],
        'factor_b' => ['weight' => 20],
        'factor_c' => [],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $this->scoreStorage->saveScore('incomplete_factors', $score_data, $summary);

    $stored = $this->scoreStorage->getScore('incomplete_factors');
    $this->assertNotNull($stored);
    // factor_a: score 80 * weight 1(default) = 80
    // factor_b: score 0(default) * weight 20 = 0
    // factor_c: score 0(default) * weight 1(default) = 0
    // Total weight: 1 + 20 + 1 = 22
    // Weighted sum: 80 + 0 + 0 = 80
    // Score: round(80 / 22) = 4.
    $this->assertEquals(4, $stored['total_score']);
  }

  /**
   * Tests that the index is properly maintained across multiple operations.
   *
   * @covers ::saveScore
   * @covers ::deleteScore
   * @covers ::getAllScores
   */
  public function testIndexConsistencyAcrossOperations(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    // Add three analyzers.
    $this->scoreStorage->saveScore('idx_a', $score_data, $summary);
    $this->scoreStorage->saveScore('idx_b', $score_data, $summary);
    $this->scoreStorage->saveScore('idx_c', $score_data, $summary);
    $this->assertCount(3, $this->scoreStorage->getAllScores());

    // Delete middle one.
    $this->scoreStorage->deleteScore('idx_b');
    $scores = $this->scoreStorage->getAllScores();
    $this->assertCount(2, $scores);
    $this->assertArrayHasKey('idx_a', $scores);
    $this->assertArrayNotHasKey('idx_b', $scores);
    $this->assertArrayHasKey('idx_c', $scores);

    // Re-add the deleted one.
    $this->scoreStorage->saveScore('idx_b', $score_data, $summary);
    $this->assertCount(3, $this->scoreStorage->getAllScores());

    // Clear all.
    $this->scoreStorage->clearAll();
    $this->assertEmpty($this->scoreStorage->getAllScores());

    // Add new after clear.
    $this->scoreStorage->saveScore('idx_new', $score_data, $summary);
    $scores = $this->scoreStorage->getAllScores();
    $this->assertCount(1, $scores);
    $this->assertArrayHasKey('idx_new', $scores);
  }

  /**
   * Tests calculateAndSaveProjectScore uses plugin definition weights.
   *
   * When no multiplier config exists, the method falls back to plugin
   * definition weight. The 'status' analyzer from audit_status module
   * has a defined weight in its plugin attribute.
   *
   * @covers ::calculateAndSaveProjectScore
   * @covers ::getProjectScore
   */
  public function testProjectScoreUsesPluginWeightAsFallback(): void {
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    // Save a score for the real 'status' analyzer plugin.
    $this->scoreStorage->saveScore('status', [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ], $summary);

    $this->scoreStorage->calculateAndSaveProjectScore();

    $project_score = $this->scoreStorage->getProjectScore();
    $this->assertNotNull($project_score);
    // With a single analyzer, the project score should equal that
    // analyzer's total score regardless of multiplier weight.
    $this->assertEquals(80, $project_score['score']);
    $this->assertEquals(1, $project_score['analyzers_count']);
  }

  /**
   * Tests that State API data persists across service re-instantiations.
   *
   * Verifies the score is stored in the real State API backend and
   * survives getting the service from the container again.
   *
   * @covers ::saveScore
   * @covers ::getScore
   */
  public function testStatePersistenceAcrossServiceInstances(): void {
    $score_data = [
      'factors' => [
        'factor' => ['score' => 92, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 1, 'notices' => 3];

    $this->scoreStorage->saveScore('persistent', $score_data, $summary);

    // Get a fresh service instance from the container.
    $fresh_storage = \Drupal::service('audit.score_storage');
    $this->assertInstanceOf(AuditScoreStorage::class, $fresh_storage);

    $stored = $fresh_storage->getScore('persistent');
    $this->assertNotNull($stored, 'Score should persist across service instances.');
    $this->assertEquals(92, $stored['total_score']);
    $this->assertEquals(1, $stored['warnings']);
    $this->assertEquals(3, $stored['notices']);
  }

  /**
   * Tests that scores are JSON-serializable for Drush output.
   *
   * @covers ::getScore
   * @covers ::getAllScores
   */
  public function testScoresAreJsonSerializable(): void {
    $score_data = [
      'factors' => [
        'security' => [
          'score' => 95,
          'weight' => 40,
          'label' => 'Security',
          'description' => 'No security issues found.',
        ],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 1, 'notices' => 2];

    $this->scoreStorage->saveScore('json_test', $score_data, $summary);

    // Verify individual score is JSON-serializable.
    $stored = $this->scoreStorage->getScore('json_test');
    $this->assertNotNull($stored);
    $json = json_encode($stored, JSON_PRETTY_PRINT);
    $this->assertNotFalse($json, 'Individual score should be JSON-serializable.');
    $decoded = json_decode($json, TRUE);
    $this->assertEquals($stored['total_score'], $decoded['total_score']);

    // Verify all scores are JSON-serializable.
    $all = $this->scoreStorage->getAllScores();
    $json_all = json_encode($all, JSON_PRETTY_PRINT);
    $this->assertNotFalse($json_all, 'All scores should be JSON-serializable.');

    // Verify external API data is JSON-serializable.
    $api_data = $this->scoreStorage->getDataForExternalApi();
    $json_api = json_encode($api_data, JSON_PRETTY_PRINT);
    $this->assertNotFalse($json_api, 'External API data should be JSON-serializable.');
  }

}
