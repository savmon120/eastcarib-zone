<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for AuditScoreStorage service.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditScoreStorage
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditScoreStorageTest extends UnitTestCase {

  /**
   * The mocked state service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked plugin manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\AuditAnalyzerPluginManager
   */
  protected $pluginManager;

  /**
   * The service under test.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage
   */
  protected AuditScoreStorage $storage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->state = $this->createMock(StateInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);

    $this->storage = new AuditScoreStorage(
      $this->state,
      $this->configFactory,
      $this->pluginManager,
    );
  }

  /**
   * Tests calculateTotalScore via saveScore with weighted factors.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreCalculatesTotalFromWeightedFactors(): void {
    // Factors: score 80 weight 30, score 100 weight 70.
    // Expected total: (80*30 + 100*70) / (30+70) = (2400+7000)/100 = 94.
    $score_data = [
      'factors' => [
        [
          'score' => 80,
          'weight' => 30,
          'label' => 'PHP Version',
          'description' => 'PHP version check',
        ],
        [
          'score' => 100,
          'weight' => 70,
          'label' => 'DB Version',
          'description' => 'Database version check',
        ],
      ],
    ];
    $summary = [
      'errors' => 1,
      'warnings' => 3,
      'notices' => 5,
    ];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    // The index get call returns empty (first save).
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('status', $score_data, $summary);

    // Verify score data was stored.
    $this->assertArrayHasKey('audit.score.status', $state_store);
    $stored = $state_store['audit.score.status'];
    $this->assertEquals(94, $stored['total_score']);
    $this->assertEquals(1, $stored['errors']);
    $this->assertEquals(3, $stored['warnings']);
    $this->assertEquals(5, $stored['notices']);
    $this->assertArrayHasKey('timestamp', $stored);
    $this->assertIsInt($stored['timestamp']);
    $this->assertCount(2, $stored['factors']);

    // Verify index was updated.
    $this->assertArrayHasKey('audit.scores.index', $state_store);
    $index = $state_store['audit.scores.index'];
    $this->assertArrayHasKey('status', $index);
  }

  /**
   * Tests calculateTotalScore with empty factors returns 0.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithEmptyFactorsStoresTotalZero(): void {
    $score_data = ['factors' => []];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('empty_test', $score_data, $summary);

    $stored = $state_store['audit.score.empty_test'];
    $this->assertEquals(0, $stored['total_score']);
  }

  /**
   * Tests calculateTotalScore with missing factors key.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithMissingFactorsKey(): void {
    $score_data = [];
    $summary = ['errors' => 2, 'warnings' => 0, 'notices' => 1];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('no_factors', $score_data, $summary);

    $stored = $state_store['audit.score.no_factors'];
    $this->assertEquals(0, $stored['total_score']);
    $this->assertEmpty($stored['factors']);
  }

  /**
   * Tests calculateTotalScore with zero-weight factors returns 0.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithZeroWeightFactors(): void {
    $score_data = [
      'factors' => [
        ['score' => 50, 'weight' => 0],
        ['score' => 80, 'weight' => 0],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('zero_weight', $score_data, $summary);

    $stored = $state_store['audit.score.zero_weight'];
    $this->assertEquals(0, $stored['total_score']);
  }

  /**
   * Tests calculateTotalScore uses default weight of 1 when missing.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithFactorsMissingWeightUsesDefaultOne(): void {
    // Without weights, each defaults to 1.
    // Expected: (60*1 + 80*1) / 2 = 70.
    $score_data = [
      'factors' => [
        ['score' => 60],
        ['score' => 80],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('default_weight', $score_data, $summary);

    $stored = $state_store['audit.score.default_weight'];
    $this->assertEquals(70, $stored['total_score']);
  }

  /**
   * Tests saveScore with missing summary keys defaults to 0.
   *
   * @covers ::saveScore
   */
  public function testSaveScoreWithMissingSummaryKeysDefaultsToZero(): void {
    $score_data = [
      'factors' => [
        ['score' => 100, 'weight' => 10],
      ],
    ];
    $summary = [];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('missing_summary', $score_data, $summary);

    $stored = $state_store['audit.score.missing_summary'];
    $this->assertEquals(0, $stored['errors']);
    $this->assertEquals(0, $stored['warnings']);
    $this->assertEquals(0, $stored['notices']);
  }

  /**
   * Tests saveScore updates existing index entry.
   *
   * @covers ::saveScore
   */
  public function testSaveScoreUpdatesExistingIndex(): void {
    $score_data = [
      'factors' => [
        ['score' => 90, 'weight' => 10],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $existing_index = ['old_analyzer' => 1000000];
    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($existing_index);

    $this->storage->saveScore('new_analyzer', $score_data, $summary);

    $index = $state_store['audit.scores.index'];
    $this->assertArrayHasKey('old_analyzer', $index);
    $this->assertArrayHasKey('new_analyzer', $index);
    $this->assertEquals(1000000, $index['old_analyzer']);
  }

  /**
   * Tests getScore returns stored data.
   *
   * @covers ::getScore
   */
  public function testGetScoreReturnsStoredData(): void {
    $expected = [
      'timestamp' => 1700000000,
      'total_score' => 85,
      'factors' => [],
      'errors' => 1,
      'warnings' => 2,
      'notices' => 0,
    ];

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.status')
      ->willReturn($expected);

    $result = $this->storage->getScore('status');
    $this->assertEquals($expected, $result);
  }

  /**
   * Tests getScore returns NULL for non-existent analyzer.
   *
   * @covers ::getScore
   */
  public function testGetScoreReturnsNullForNonExistent(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.nonexistent')
      ->willReturn(NULL);

    $result = $this->storage->getScore('nonexistent');
    $this->assertNull($result);
  }

  /**
   * Tests getAllScores returns all stored scores keyed by analyzer ID.
   *
   * @covers ::getAllScores
   */
  public function testGetAllScoresReturnsAllStoredScores(): void {
    $index = [
      'status' => 1700000000,
      'twig' => 1700000001,
    ];

    $scores = [
      'audit.score.status' => [
        'total_score' => 85,
        'timestamp' => 1700000000,
      ],
      'audit.score.twig' => [
        'total_score' => 72,
        'timestamp' => 1700000001,
      ],
    ];

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->with(['audit.score.status', 'audit.score.twig'])
      ->willReturn($scores);

    $result = $this->storage->getAllScores();

    $this->assertCount(2, $result);
    $this->assertArrayHasKey('status', $result);
    $this->assertArrayHasKey('twig', $result);
    $this->assertEquals(85, $result['status']['total_score']);
    $this->assertEquals(72, $result['twig']['total_score']);
  }

  /**
   * Tests getAllScores returns empty array when index is empty.
   *
   * @covers ::getAllScores
   */
  public function testGetAllScoresReturnsEmptyWhenNoIndex(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->state->expects($this->never())
      ->method('getMultiple');

    $result = $this->storage->getAllScores();
    $this->assertEmpty($result);
  }

  /**
   * Tests calculateAndSaveProjectScore with valid scores.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreWithValidScores(): void {
    $index = [
      'status' => 1700000000,
      'twig' => 1700000001,
    ];
    $scores = [
      'audit.score.status' => ['total_score' => 80],
      'audit.score.twig' => ['total_score' => 90],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnMap([
        ['multipliers.status', 5],
        ['multipliers.twig', 3],
      ]);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'status' => ['weight' => 5],
        'twig' => ['weight' => 3],
      ]);

    // First call: get index. Second: getMultiple happens via getMultiple.
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $project_data = NULL;
    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$project_data): void {
        if ($key === 'audit.project_score') {
          $project_data = $value;
        }
      });

    $this->storage->calculateAndSaveProjectScore();

    // Expected: (80*5 + 90*3) / (5+3) = (400+270)/8 = 83.75 => 84.
    $this->assertNotNull($project_data);
    $this->assertSame(84, $project_data['score']);
    $this->assertSame(2, $project_data['analyzers_count']);
    $this->assertArrayHasKey('timestamp', $project_data);
  }

  /**
   * Tests calculateAndSaveProjectScore with empty scores deletes key.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreWithEmptyScoresDeletes(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.project_score');

    // Still stamps audit.last_calculated_at so the scheduler treats the empty
    // recalculation as a completed pass.
    $this->state->expects($this->once())
      ->method('set')
      ->with('audit.last_calculated_at', $this->callback(static fn ($value): bool => is_int($value)));

    $this->storage->calculateAndSaveProjectScore();
  }

  /**
   * Tests calculateAndSaveProjectScore uses definition weight as fallback.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreUsesDefinitionWeightFallback(): void {
    $index = ['status' => 1700000000];
    $scores = [
      'audit.score.status' => ['total_score' => 70],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    // Config returns NULL for multiplier, so definition weight is used.
    $config->method('get')
      ->with('multipliers.status')
      ->willReturn(NULL);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'status' => ['weight' => 4],
      ]);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $captured = NULL;
    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$captured): void {
        if ($key === 'audit.project_score') {
          $captured = $value;
        }
      });

    $this->storage->calculateAndSaveProjectScore();

    // 70 * 4 / 4 = 70.
    $this->assertNotNull($captured);
    $this->assertSame(70, $captured['score']);
    $this->assertSame(1, $captured['analyzers_count']);
  }

  /**
   * Tests calculateAndSaveProjectScore skips zero-multiplier analyzers.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreSkipsZeroMultiplier(): void {
    $index = [
      'status' => 1700000000,
      'disabled' => 1700000001,
    ];
    $scores = [
      'audit.score.status' => ['total_score' => 80],
      'audit.score.disabled' => ['total_score' => 50],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnMap([
        ['multipliers.status', 5],
        ['multipliers.disabled', 0],
      ]);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'status' => ['weight' => 5],
        'disabled' => ['weight' => 0],
      ]);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $captured = NULL;
    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$captured): void {
        if ($key === 'audit.project_score') {
          $captured = $value;
        }
      });

    $this->storage->calculateAndSaveProjectScore();

    // Only 'status' counted: 80*5 / 5 = 80.
    $this->assertNotNull($captured);
    $this->assertSame(80, $captured['score']);
    $this->assertSame(2, $captured['analyzers_count']);
  }

  /**
   * Tests calculateAndSaveProjectScore skips scores with null total.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreSkipsNullTotalScore(): void {
    $index = [
      'status' => 1700000000,
      'broken' => 1700000001,
    ];
    $scores = [
      'audit.score.status' => ['total_score' => 90],
      'audit.score.broken' => ['some_key' => 'no total_score'],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnMap([
        ['multipliers.status', 5],
        ['multipliers.broken', 3],
      ]);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'status' => ['weight' => 5],
        'broken' => ['weight' => 3],
      ]);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $captured = NULL;
    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$captured): void {
        if ($key === 'audit.project_score') {
          $captured = $value;
        }
      });

    $this->storage->calculateAndSaveProjectScore();

    // Only 'status': 90*5 / 5 = 90.
    $this->assertNotNull($captured);
    $this->assertSame(90, $captured['score']);
  }

  /**
   * Tests calculateAndSaveProjectScore deletes when all multipliers are zero.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreDeletesWhenAllZeroWeight(): void {
    $index = ['analyzer1' => 1700000000];
    $scores = [
      'audit.score.analyzer1' => ['total_score' => 50],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('multipliers.analyzer1')
      ->willReturn(0);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'analyzer1' => ['weight' => 0],
      ]);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.project_score');

    $this->state->expects($this->once())
      ->method('set')
      ->with('audit.last_calculated_at', $this->callback(static fn ($value): bool => is_int($value)));

    $this->storage->calculateAndSaveProjectScore();
  }

  /**
   * Tests getProjectScore returns stored data.
   *
   * @covers ::getProjectScore
   */
  public function testGetProjectScoreReturnsData(): void {
    $expected = [
      'score' => 85,
      'timestamp' => 1700000000,
      'analyzers_count' => 5,
    ];

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.project_score')
      ->willReturn($expected);

    $result = $this->storage->getProjectScore();
    $this->assertEquals($expected, $result);
  }

  /**
   * Tests getProjectScore returns NULL when not calculated.
   *
   * @covers ::getProjectScore
   */
  public function testGetProjectScoreReturnsNullWhenNotSet(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.project_score')
      ->willReturn(NULL);

    $this->assertNull($this->storage->getProjectScore());
  }

  /**
   * Tests getTotalScore returns score for existing analyzer.
   *
   * @covers ::getTotalScore
   */
  public function testGetTotalScoreReturnsScore(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.status')
      ->willReturn(['total_score' => 92, 'timestamp' => 1700000000]);

    $this->assertEquals(92, $this->storage->getTotalScore('status'));
  }

  /**
   * Tests getTotalScore returns NULL when not found.
   *
   * @covers ::getTotalScore
   */
  public function testGetTotalScoreReturnsNullForNonExistent(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.nonexistent')
      ->willReturn(NULL);

    $this->assertNull($this->storage->getTotalScore('nonexistent'));
  }

  /**
   * Tests hasScore returns TRUE when score exists.
   *
   * @covers ::hasScore
   */
  public function testHasScoreReturnsTrueWhenExists(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.status')
      ->willReturn(['total_score' => 50]);

    $this->assertTrue($this->storage->hasScore('status'));
  }

  /**
   * Tests hasScore returns FALSE when score does not exist.
   *
   * @covers ::hasScore
   */
  public function testHasScoreReturnsFalseWhenNotExists(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.nonexistent')
      ->willReturn(NULL);

    $this->assertFalse($this->storage->hasScore('nonexistent'));
  }

  /**
   * Tests deleteScore removes score and updates index.
   *
   * @covers ::deleteScore
   */
  public function testDeleteScoreRemovesFromStateAndIndex(): void {
    $existing_index = ['status' => 1700000000, 'twig' => 1700000001];

    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.score.status');

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($existing_index);

    $this->state->expects($this->once())
      ->method('set')
      ->with('audit.scores.index', ['twig' => 1700000001]);

    $this->storage->deleteScore('status');
  }

  /**
   * Tests clearAll removes all scores and index.
   *
   * @covers ::clearAll
   */
  public function testClearAllRemovesAllScoresAndIndex(): void {
    $existing_index = ['status' => 1700000000, 'twig' => 1700000001];

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($existing_index);

    // Deletes each analyzer score + the index + project score + the last
    // calculated timestamp.
    $deleted_keys = [];
    $this->state->expects($this->exactly(5))
      ->method('delete')
      ->willReturnCallback(function (string $key) use (&$deleted_keys): void {
        $deleted_keys[] = $key;
      });

    $this->storage->clearAll();

    $this->assertSame(
      [
        'audit.score.status',
        'audit.score.twig',
        'audit.scores.index',
        'audit.project_score',
        'audit.last_calculated_at',
      ],
      $deleted_keys,
    );
  }

  /**
   * Tests getLastUpdate returns timestamp from score data.
   *
   * @covers ::getLastUpdate
   */
  public function testGetLastUpdateReturnsTimestamp(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.status')
      ->willReturn(['timestamp' => 1700000000, 'total_score' => 85]);

    $this->assertEquals(1700000000, $this->storage->getLastUpdate('status'));
  }

  /**
   * Tests getLastUpdate returns NULL when score not found.
   *
   * @covers ::getLastUpdate
   */
  public function testGetLastUpdateReturnsNullWhenNotFound(): void {
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.score.nonexistent')
      ->willReturn(NULL);

    $this->assertNull($this->storage->getLastUpdate('nonexistent'));
  }

  /**
   * Tests getDataForExternalApi returns formatted data.
   *
   * @covers ::getDataForExternalApi
   */
  public function testGetDataForExternalApiReturnsFormattedData(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('uuid')
      ->willReturn('test-uuid-1234');

    $this->configFactory->method('get')
      ->with('system.site')
      ->willReturn($config);

    // getAllScores returns empty because index is empty.
    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $result = $this->storage->getDataForExternalApi();

    $this->assertArrayHasKey('site_uuid', $result);
    $this->assertEquals('test-uuid-1234', $result['site_uuid']);
    $this->assertArrayHasKey('collected_at', $result);
    $this->assertIsInt($result['collected_at']);
    $this->assertArrayHasKey('analyzers', $result);
    $this->assertEmpty($result['analyzers']);
  }

  /**
   * Tests calculateTotalScore with single factor.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreWithSingleFactor(): void {
    $score_data = [
      'factors' => [
        ['score' => 75, 'weight' => 50],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 1, 'notices' => 0];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('single', $score_data, $summary);

    $stored = $state_store['audit.score.single'];
    // Single factor: 75*50/50 = 75.
    $this->assertEquals(75, $stored['total_score']);
  }

  /**
   * Tests calculateTotalScore rounds correctly.
   *
   * @covers ::saveScore
   * @covers ::calculateTotalScore
   */
  public function testSaveScoreRoundsCorrectly(): void {
    // 33*1 + 67*1 + 50*1 = 150 / 3 = 50.
    // Another case: 33*2 + 67*1 = 66+67 = 133 / 3 = 44.333... => 44.
    $score_data = [
      'factors' => [
        ['score' => 33, 'weight' => 2],
        ['score' => 67, 'weight' => 1],
      ],
    ];
    $summary = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $state_store = [];

    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$state_store): void {
        $state_store[$key] = $value;
      });

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $this->storage->saveScore('rounding', $score_data, $summary);

    $stored = $state_store['audit.score.rounding'];
    // (33*2 + 67*1) / 3 = 133/3 = 44.333... => 44.
    $this->assertEquals(44, $stored['total_score']);
  }

  /**
   * Tests getDataForExternalApi returns populated data with scores.
   *
   * @covers ::getDataForExternalApi
   */
  public function testGetDataForExternalApiReturnsPopulatedData(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('uuid')
      ->willReturn('site-uuid-5678');

    $this->configFactory->method('get')
      ->with('system.site')
      ->willReturn($config);

    $index = [
      'status' => 1700000000,
      'security' => 1700000001,
    ];
    $scores = [
      'audit.score.status' => [
        'total_score' => 85,
        'timestamp' => 1700000000,
        'errors' => 2,
        'warnings' => 5,
        'notices' => 12,
        'factors' => [],
      ],
      'audit.score.security' => [
        'total_score' => 92,
        'timestamp' => 1700000001,
        'errors' => 0,
        'warnings' => 3,
        'notices' => 7,
        'factors' => [],
      ],
    ];

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $result = $this->storage->getDataForExternalApi();

    $this->assertArrayHasKey('site_uuid', $result);
    $this->assertEquals('site-uuid-5678', $result['site_uuid']);
    $this->assertArrayHasKey('collected_at', $result);
    $this->assertIsInt($result['collected_at']);
    $this->assertArrayHasKey('analyzers', $result);
    $this->assertCount(2, $result['analyzers']);

    // Verify analyzer data is keyed by analyzer ID.
    $this->assertArrayHasKey('status', $result['analyzers']);
    $this->assertArrayHasKey('security', $result['analyzers']);
    $this->assertEquals(85, $result['analyzers']['status']['total_score']);
    $this->assertEquals(2, $result['analyzers']['status']['errors']);
    $this->assertEquals(5, $result['analyzers']['status']['warnings']);
    $this->assertEquals(12, $result['analyzers']['status']['notices']);
    $this->assertEquals(92, $result['analyzers']['security']['total_score']);
    $this->assertEquals(0, $result['analyzers']['security']['errors']);
    $this->assertEquals(3, $result['analyzers']['security']['warnings']);
    $this->assertEquals(7, $result['analyzers']['security']['notices']);
  }

  /**
   * Tests deleteScore for non-existent analyzer does not error.
   *
   * @covers ::deleteScore
   */
  public function testDeleteScoreForNonExistentAnalyzer(): void {
    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.score.nonexistent');

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    // Set should be called with an empty array (key wasn't in index).
    $this->state->expects($this->once())
      ->method('set')
      ->with('audit.scores.index', []);

    $this->storage->deleteScore('nonexistent');
  }

  /**
   * Tests getDataForExternalApi collected_at is recent timestamp.
   *
   * @covers ::getDataForExternalApi
   */
  public function testGetDataForExternalApiCollectedAtIsRecent(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('uuid')
      ->willReturn('test-uuid');

    $this->configFactory->method('get')
      ->with('system.site')
      ->willReturn($config);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn([]);

    $before = time();
    $result = $this->storage->getDataForExternalApi();
    $after = time();

    $this->assertGreaterThanOrEqual($before, $result['collected_at']);
    $this->assertLessThanOrEqual($after, $result['collected_at']);
  }

  /**
   * Tests calculateAndSaveProjectScore with mixed valid and null scores.
   *
   * When one analyzer has a valid score and another has a null total_score,
   * only the valid score contributes to the project score.
   *
   * @covers ::calculateAndSaveProjectScore
   */
  public function testCalculateAndSaveProjectScoreWithMixedScores(): void {
    $index = [
      'status' => 1700000000,
      'security' => 1700000001,
      'twig' => 1700000002,
    ];
    $scores = [
      'audit.score.status' => ['total_score' => 80],
      'audit.score.security' => ['total_score' => NULL],
      'audit.score.twig' => ['total_score' => 60],
    ];

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnMap([
        ['multipliers.status', 2],
        ['multipliers.security', 5],
        ['multipliers.twig', 3],
      ]);

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $this->pluginManager->method('getDefinitions')
      ->willReturn([
        'status' => ['weight' => 2],
        'security' => ['weight' => 5],
        'twig' => ['weight' => 3],
      ]);

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.scores.index', [])
      ->willReturn($index);

    $this->state->expects($this->once())
      ->method('getMultiple')
      ->willReturn($scores);

    $captured = NULL;
    $this->state->expects($this->exactly(2))
      ->method('set')
      ->willReturnCallback(function (string $key, mixed $value) use (&$captured): void {
        if ($key === 'audit.project_score') {
          $captured = $value;
        }
      });

    $this->storage->calculateAndSaveProjectScore();

    // status: 80*2=160, twig: 60*3=180, total weight: 5. (160+180)/5 = 68.
    $this->assertNotNull($captured);
    $this->assertSame(68, $captured['score']);
    $this->assertSame(3, $captured['analyzers_count']);
  }

  /**
   * Tests deleteProjectScore delegates to State::delete.
   *
   * @covers ::deleteProjectScore
   */
  public function testDeleteProjectScoreCallsStateDelete(): void {
    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.project_score');

    $this->storage->deleteProjectScore();
  }

  /**
   * Tests deleteProjectScore can be called multiple times safely.
   *
   * @covers ::deleteProjectScore
   */
  public function testDeleteProjectScoreMultipleCalls(): void {
    $this->state->expects($this->exactly(2))
      ->method('delete')
      ->with('audit.project_score');

    $this->storage->deleteProjectScore();
    $this->storage->deleteProjectScore();
  }

  /**
   * Tests deleteProjectScore removes score so getProjectScore returns NULL.
   *
   * @covers ::deleteProjectScore
   * @covers ::getProjectScore
   */
  public function testDeleteProjectScoreThenGetReturnsNull(): void {
    $this->state->expects($this->once())
      ->method('delete')
      ->with('audit.project_score');

    $this->state->expects($this->once())
      ->method('get')
      ->with('audit.project_score')
      ->willReturn(NULL);

    $this->storage->deleteProjectScore();
    $this->assertNull($this->storage->getProjectScore());
  }

}
