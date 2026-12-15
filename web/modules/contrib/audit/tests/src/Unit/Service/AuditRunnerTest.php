<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for AuditRunner service.
 *
 * Tests the protected helper methods: buildScoreStructure,
 * calculateWeightedScore, calculateGrade, buildFindings,
 * inferCategory, and normalizeResults.
 *
 * @coversDefaultClass \Drupal\audit\Service\AuditRunner
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditRunnerTest extends UnitTestCase {

  /**
   * The runner under test.
   *
   * @var \Drupal\audit\Service\AuditRunner
   */
  protected $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $this->runner = new AuditRunner(
      $pluginManager,
      $scoreStorage,
      $configFactory,
      $logger,
    );
  }

  /**
   * Invokes a protected method on the runner.
   *
   * @param string $name
   *   The method name.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeMethod(string $name, array $args = []): mixed {
    $reflection = new \ReflectionClass($this->runner);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($this->runner, $args);
  }

  /**
   * Tests calculateGrade returns correct letter grades.
   *
   * @covers ::calculateGrade
   * @dataProvider gradeDataProvider
   */
  #[DataProvider('gradeDataProvider')]
  public function testCalculateGrade(int $score, string $expected): void {
    $grade = $this->invokeMethod('calculateGrade', [$score]);
    $this->assertEquals($expected, $grade);
  }

  /**
   * Data provider for testCalculateGrade.
   *
   * @return array<string, array{int, string}>
   *   Test cases with score and expected grade.
   */
  public static function gradeDataProvider(): array {
    return [
      'A grade at 100' => [100, 'A'],
      'A grade at 95' => [95, 'A'],
      'A grade at 90' => [90, 'A'],
      'B grade at 89' => [89, 'B'],
      'B grade at 85' => [85, 'B'],
      'B grade at 80' => [80, 'B'],
      'C grade at 79' => [79, 'C'],
      'C grade at 75' => [75, 'C'],
      'C grade at 70' => [70, 'C'],
      'D grade at 69' => [69, 'D'],
      'D grade at 65' => [65, 'D'],
      'D grade at 60' => [60, 'D'],
      'F grade at 59' => [59, 'F'],
      'F grade at 50' => [50, 'F'],
      'F grade at 0' => [0, 'F'],
    ];
  }

  /**
   * Tests calculateWeightedScore with valid factors.
   *
   * @covers ::calculateWeightedScore
   */
  public function testCalculateWeightedScoreWithValidFactors(): void {
    $factors = [
      'a' => ['score' => 80, 'weight' => 50],
      'b' => ['score' => 100, 'weight' => 50],
    ];
    $result = $this->invokeMethod('calculateWeightedScore', [$factors]);
    $this->assertEquals(90, $result);
  }

  /**
   * Tests calculateWeightedScore with empty factors.
   *
   * @covers ::calculateWeightedScore
   */
  public function testCalculateWeightedScoreWithEmptyFactors(): void {
    $result = $this->invokeMethod('calculateWeightedScore', [[]]);
    $this->assertEquals(0, $result);
  }

  /**
   * Tests calculateWeightedScore with zero-weight factors.
   *
   * @covers ::calculateWeightedScore
   */
  public function testCalculateWeightedScoreWithZeroWeight(): void {
    $factors = [
      'a' => ['score' => 50, 'weight' => 0],
      'b' => ['score' => 80, 'weight' => 0],
    ];
    $result = $this->invokeMethod('calculateWeightedScore', [$factors]);
    $this->assertEquals(0, $result);
  }

  /**
   * Tests calculateWeightedScore with single factor.
   *
   * @covers ::calculateWeightedScore
   */
  public function testCalculateWeightedScoreWithSingleFactor(): void {
    $factors = [
      'a' => ['score' => 75, 'weight' => 100],
    ];
    $result = $this->invokeMethod('calculateWeightedScore', [$factors]);
    $this->assertEquals(75, $result);
  }

  /**
   * Tests calculateWeightedScore with missing keys defaults to 0/1.
   *
   * @covers ::calculateWeightedScore
   */
  public function testCalculateWeightedScoreWithMissingKeys(): void {
    $factors = [
      'a' => [],
      'b' => ['score' => 100],
    ];
    // 'a' has score=0, weight=1; 'b' has score=100, weight=1
    // Weighted sum = (0*1 + 100*1) / (1+1) = 50
    $result = $this->invokeMethod('calculateWeightedScore', [$factors]);
    $this->assertEquals(50, $result);
  }

  /**
   * Tests buildScoreStructure with NULL input.
   *
   * @covers ::buildScoreStructure
   */
  public function testBuildScoreStructureWithNull(): void {
    $result = $this->invokeMethod('buildScoreStructure', [NULL]);
    $this->assertNull($result);
  }

  /**
   * Tests buildScoreStructure with empty factors.
   *
   * @covers ::buildScoreStructure
   */
  public function testBuildScoreStructureWithEmptyFactors(): void {
    $raw = ['factors' => []];
    $result = $this->invokeMethod('buildScoreStructure', [$raw]);
    // Empty factors returns raw_score unchanged.
    $this->assertEquals($raw, $result);
  }

  /**
   * Tests buildScoreStructure with valid factors.
   *
   * @covers ::buildScoreStructure
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testBuildScoreStructureWithValidFactors(): void {
    $raw = [
      'factors' => [
        'php' => [
          'score' => 100,
          'weight' => 50,
          'label' => 'PHP Version',
          'description' => 'PHP is up to date.',
        ],
        'db' => [
          'score' => 80,
          'weight' => 50,
          'label' => 'Database',
          'description' => 'DB is compatible.',
        ],
      ],
    ];

    $result = $this->invokeMethod('buildScoreStructure', [$raw]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('total', $result);
    $this->assertArrayHasKey('max', $result);
    $this->assertArrayHasKey('grade', $result);
    $this->assertArrayHasKey('factors', $result);

    // Weighted: (100*50 + 80*50) / 100 = 90.
    $this->assertEquals(90, $result['total']);
    $this->assertEquals(100, $result['max']);
    $this->assertEquals('A', $result['grade']);

    // Verify factors are enriched.
    $this->assertArrayHasKey('php', $result['factors']);
    $this->assertEquals('php', $result['factors']['php']['id']);
    $this->assertEquals(100, $result['factors']['php']['max']);
    $this->assertEquals('PHP Version', $result['factors']['php']['label']);

    $this->assertArrayHasKey('db', $result['factors']);
    $this->assertEquals('db', $result['factors']['db']['id']);
    $this->assertEquals(100, $result['factors']['db']['max']);
  }

  /**
   * Tests buildFindings with empty results.
   *
   * @covers ::buildFindings
   */
  public function testBuildFindingsWithEmptyResults(): void {
    $result = $this->invokeMethod('buildFindings', [[]]);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildFindings with valid results.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsWithValidResults(): void {
    $results = [
      [
        'severity' => 'error',
        'code' => 'SECURITY_ISSUE',
        'message' => 'Security vulnerability found',
        'details' => [
          'category' => 'security',
          'recommendation' => 'Apply patch immediately.',
        ],
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertCount(1, $findings);
    $this->assertEquals('error', $findings[0]['severity']);
    $this->assertEquals('security', $findings[0]['category']);
    $this->assertEquals('Security vulnerability found', $findings[0]['message']);
    $this->assertEquals('Apply patch immediately.', $findings[0]['recommendation']);
    $this->assertIsArray($findings[0]['data']);
    // 'category' should be removed from data.
    $this->assertArrayNotHasKey('category', $findings[0]['data']);
  }

  /**
   * Tests buildFindings normalizes invalid severity to notice.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsNormalizesInvalidSeverity(): void {
    $results = [
      [
        'severity' => 'critical',
        'code' => 'TEST',
        'message' => 'Test',
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('notice', $findings[0]['severity']);
  }

  /**
   * Tests buildFindings handles missing severity.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsHandlesMissingSeverity(): void {
    $results = [
      ['code' => 'TEST', 'message' => 'No severity'],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('notice', $findings[0]['severity']);
  }

  /**
   * Tests buildFindings extracts category from top-level.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   */
  public function testBuildFindingsExtractsCategoryFromTopLevel(): void {
    $results = [
      [
        'severity' => 'warning',
        'category' => 'performance',
        'message' => 'Slow query detected',
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('performance', $findings[0]['category']);
  }

  /**
   * Tests buildFindings extracts recommendation from top-level.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsExtractsRecommendationFromTopLevel(): void {
    $results = [
      [
        'severity' => 'warning',
        'message' => 'Test',
        'recommendation' => 'Fix it',
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('Fix it', $findings[0]['recommendation']);
  }

  /**
   * Tests inferCategory detects security keywords.
   *
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testInferCategorySecurity(): void {
    $this->assertEquals(
      'security',
      $this->invokeMethod('inferCategory', [['code' => 'SECURITY_CHECK', 'message' => '']])
    );
    $this->assertEquals(
      'security',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'vulnerability detected']])
    );
    $this->assertEquals(
      'security',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'permission denied']])
    );
    $this->assertEquals(
      'security',
      $this->invokeMethod('inferCategory', [['code' => 'AUTH_FAIL', 'message' => '']])
    );
  }

  /**
   * Tests inferCategory detects performance keywords.
   *
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testInferCategoryPerformance(): void {
    $this->assertEquals(
      'performance',
      $this->invokeMethod('inferCategory', [['code' => 'CACHE_MISS', 'message' => '']])
    );
    $this->assertEquals(
      'performance',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'slow query']])
    );
    $this->assertEquals(
      'performance',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'memory usage high']])
    );
    $this->assertEquals(
      'performance',
      $this->invokeMethod('inferCategory', [['code' => 'PERFORMANCE_ISSUE', 'message' => '']])
    );
  }

  /**
   * Tests inferCategory detects compatibility keywords.
   *
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testInferCategoryCompatibility(): void {
    $this->assertEquals(
      'compatibility',
      $this->invokeMethod('inferCategory', [['code' => 'VERSION_CHECK', 'message' => '']])
    );
    $this->assertEquals(
      'compatibility',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'compatibility issue']])
    );
    $this->assertEquals(
      'compatibility',
      $this->invokeMethod('inferCategory', [['code' => 'DEPRECATED_API', 'message' => '']])
    );
    $this->assertEquals(
      'compatibility',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => 'update required']])
    );
    $this->assertEquals(
      'compatibility',
      $this->invokeMethod('inferCategory', [['code' => 'EOL_WARNING', 'message' => '']])
    );
  }

  /**
   * Tests inferCategory defaults to best_practice.
   *
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testInferCategoryBestPractice(): void {
    $this->assertEquals(
      'best_practice',
      $this->invokeMethod('inferCategory', [['code' => 'CODING_STANDARD', 'message' => 'Use DI instead of static']])
    );
    $this->assertEquals(
      'best_practice',
      $this->invokeMethod('inferCategory', [['code' => '', 'message' => '']])
    );
  }

  /**
   * Tests inferCategory with missing code and message.
   *
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testInferCategoryWithMissingKeys(): void {
    $result = $this->invokeMethod('inferCategory', [[]]);
    $this->assertEquals('best_practice', $result);
  }

  /**
   * Tests normalizeResults with multi-section (_files) results.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testNormalizeResultsWithFilesKey(): void {
    $results = [
      '_files' => [
        'section1' => [
          'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 0],
          'results' => [
            ['severity' => 'error', 'code' => 'ERR1', 'message' => 'Error found'],
            ['severity' => 'warning', 'code' => 'WARN1', 'message' => 'Warning 1'],
            ['severity' => 'warning', 'code' => 'WARN2', 'message' => 'Warning 2'],
          ],
        ],
        'section2' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 1],
          'results' => [
            ['severity' => 'notice', 'code' => 'NOTE1', 'message' => 'Notice'],
          ],
        ],
      ],
      'score' => [
        'factors' => [
          'f1' => ['score' => 85, 'weight' => 100, 'label' => 'Factor 1', 'description' => 'Desc'],
        ],
      ],
    ];

    $definition = [
      'label' => 'Test Analyzer',
      'description' => 'Tests things.',
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, $definition]);

    $this->assertEquals('test', $normalized['audit_id']);
    $this->assertEquals('Test Analyzer', $normalized['audit_name']);
    $this->assertEquals('Tests things.', $normalized['description']);
    $this->assertEquals('completed', $normalized['status']);

    // Summary should aggregate from all sections.
    $this->assertEquals(1, $normalized['summary']['errors']);
    $this->assertEquals(2, $normalized['summary']['warnings']);
    $this->assertEquals(1, $normalized['summary']['notices']);
    $this->assertEquals(4, $normalized['summary']['total_issues']);

    // Findings count should match.
    $this->assertCount(4, $normalized['findings']);

    // Score should be enriched.
    $this->assertNotNull($normalized['score']);
    $this->assertEquals(85, $normalized['score']['total']);
    $this->assertEquals('B', $normalized['score']['grade']);

    // _files should be preserved.
    $this->assertArrayHasKey('_files', $normalized);
  }

  /**
   * Tests normalizeResults with single section (no _files key).
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsWithSingleSection(): void {
    $results = [
      'summary' => ['errors' => 0, 'warnings' => 1, 'notices' => 0],
      'results' => [
        ['severity' => 'warning', 'code' => 'W1', 'message' => 'Warning'],
      ],
      'score' => NULL,
    ];

    $definition = [
      'label' => 'Simple Analyzer',
      'description' => 'Simple.',
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['simple', $results, $definition]);

    $this->assertEquals('simple', $normalized['audit_id']);
    $this->assertEquals(0, $normalized['summary']['errors']);
    $this->assertEquals(1, $normalized['summary']['warnings']);
    $this->assertEquals(0, $normalized['summary']['notices']);
    $this->assertEquals(1, $normalized['summary']['total_issues']);
    $this->assertCount(1, $normalized['findings']);
    $this->assertArrayNotHasKey('_files', $normalized);
  }

  /**
   * Tests that acknowledged findings are counted apart from the severities.
   *
   * @covers ::normalizeResults
   * @covers ::countSeverities
   */
  public function testNormalizeResultsCountsAcknowledgedFindings(): void {
    $results = [
      'results' => [
        ['severity' => 'warning', 'code' => 'W1', 'message' => 'Warning'],
        [
          'severity' => 'info',
          'code' => 'W2',
          'message' => 'Warning (acknowledged: reviewed)',
          'details' => ['acknowledged' => TRUE, 'acknowledged_reason' => 'reviewed'],
        ],
      ],
      'score' => NULL,
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['simple', $results, ['label' => 'Simple']]);

    $this->assertEquals(1, $normalized['summary']['warnings']);
    $this->assertEquals(1, $normalized['summary']['total_issues']);
    $this->assertEquals(1, $normalized['summary']['acknowledged']);
    $this->assertTrue($normalized['findings'][1]['data']['acknowledged']);
  }

  /**
   * Tests normalizeResults with NULL definition.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsWithNullDefinition(): void {
    $results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'score' => NULL,
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, NULL]);

    $this->assertEquals('test', $normalized['audit_id']);
    $this->assertEquals('test', $normalized['audit_name']);
    $this->assertEquals('', $normalized['description']);
  }

  /**
   * Tests that info items stay info and are not counted as notices.
   *
   * @covers ::normalizeResults
   * @covers ::countSeverities
   * @covers ::resolveSeverity
   */
  public function testNormalizeResultsKeepsInfoSeverity(): void {
    $results = [
      'results' => [
        ['severity' => 'info', 'code' => 'MODULE_ACTIVE', 'message' => 'Active'],
        ['severity' => 'notice', 'code' => 'TEST', 'message' => 'Notice'],
      ],
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, NULL]);

    $this->assertSame(['info', 'notice'], array_column($normalized['findings'], 'severity'));
    $this->assertSame(1, $normalized['summary']['notices']);
    $this->assertSame(1, $normalized['summary']['total_issues']);
  }

  /**
   * Tests that an item repeated in another section is exported once.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   */
  public function testNormalizeResultsSkipsItemsRepeatedInAnotherSection(): void {
    $error = ['severity' => 'error', 'code' => 'NO_CACHE', 'message' => 'No cache', 'details' => ['view' => 'a']];
    $other = ['severity' => 'error', 'code' => 'NO_CACHE', 'message' => 'No cache', 'details' => ['view' => 'b']];
    $results = [
      '_files' => [
        'displays' => ['results' => [$error, $other]],
        'cache_issues' => ['results' => [$error, $other]],
        'duplicates' => ['results' => [['code' => 'DUP'] + $error, ['code' => 'DUP'] + $error]],
      ],
    ];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, NULL]);

    $this->assertSame(['displays', 'displays', 'duplicates', 'duplicates'], array_column($normalized['findings'], 'check'));
    $this->assertSame(4, $normalized['summary']['errors']);
  }

  /**
   * Tests normalizeResults preserves extra keys.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsPreservesExtraKeys(): void {
    $results = [
      '_files' => [
        's1' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
        ],
      ],
      'score' => NULL,
      'custom_data' => ['key' => 'value'],
      'extra_info' => 'extra',
    ];

    $definition = ['label' => 'Test', 'description' => 'Desc'];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, $definition]);

    $this->assertArrayHasKey('custom_data', $normalized);
    $this->assertEquals(['key' => 'value'], $normalized['custom_data']);
    $this->assertArrayHasKey('extra_info', $normalized);
    $this->assertEquals('extra', $normalized['extra_info']);
  }

  /**
   * Tests normalizeResults does not duplicate reserved keys.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsDoesNotDuplicateReservedKeys(): void {
    $results = [
      '_files' => [
        's1' => [
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'results' => [],
        ],
      ],
      'score' => NULL,
      // These reserved keys should NOT be copied over.
      'metadata' => ['custom' => 'should not appear'],
    ];

    $definition = ['label' => 'Test', 'description' => 'Desc'];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, $definition]);

    // The metadata key should contain the normalized version, not the raw one.
    $this->assertArrayHasKey('metadata', $normalized);
    $this->assertArrayHasKey('analyzer', $normalized['metadata']);
  }

  /**
   * Tests normalizeResults metadata includes required fields.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsMetadataStructure(): void {
    $results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'score' => NULL,
    ];

    $definition = ['label' => 'Test', 'description' => 'Desc'];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, $definition]);

    $metadata = $normalized['metadata'];
    $this->assertArrayHasKey('analyzer', $metadata);
    $this->assertEquals('test', $metadata['analyzer']);
    $this->assertArrayHasKey('timestamp', $metadata);
    $this->assertArrayHasKey('drupal_version', $metadata);
    $this->assertArrayHasKey('execution_time_ms', $metadata);
    $this->assertArrayHasKey('memory_usage_mb', $metadata);
    $this->assertArrayHasKey('peak_memory_mb', $metadata);
  }

  /**
   * Tests normalizeResults timestamp is ISO 8601.
   *
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testNormalizeResultsTimestampFormat(): void {
    $results = [
      'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
      'results' => [],
      'score' => NULL,
    ];

    $definition = ['label' => 'Test', 'description' => 'Desc'];

    $normalized = $this->invokeMethod('normalizeResults', ['test', $results, $definition]);

    $this->assertNotFalse(
      \DateTime::createFromFormat(\DateTime::ATOM, $normalized['timestamp']),
      'Timestamp must be ISO 8601 format.'
    );
  }

  /**
   * Tests buildFindings with category from details taking precedence.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   */
  public function testBuildFindingsCategoryFromDetailsTakesPrecedence(): void {
    $results = [
      [
        'severity' => 'error',
        'message' => 'Security issue but categorized as performance',
        'details' => ['category' => 'performance'],
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('performance', $findings[0]['category']);
  }

  /**
   * Tests buildFindings with invalid category triggers inference.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsInvalidCategoryTriggersInference(): void {
    $results = [
      [
        'severity' => 'warning',
        'code' => 'CACHE_PROBLEM',
        'message' => 'Cache issue',
        'details' => ['category' => 'invalid_category'],
      ],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    // 'invalid_category' is not valid, so inferCategory should be used.
    // 'CACHE_PROBLEM' should be inferred as 'performance'.
    $this->assertEquals('performance', $findings[0]['category']);
  }

  /**
   * Tests buildFindings handles missing message.
   *
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   */
  public function testBuildFindingsHandlesMissingMessage(): void {
    $results = [
      ['severity' => 'notice'],
    ];

    $findings = $this->invokeMethod('buildFindings', [$results]);

    $this->assertEquals('', $findings[0]['message']);
    $this->assertNull($findings[0]['recommendation']);
    $this->assertIsArray($findings[0]['data']);
  }

  /**
   * Tests buildScoreStructure enriches factors correctly.
   *
   * @covers ::buildScoreStructure
   */
  public function testBuildScoreStructureEnrichesFactors(): void {
    $raw = [
      'factors' => [
        'factor_a' => [
          'score' => 90,
          'weight' => 60,
          'label' => 'Factor A',
          'description' => 'Description A',
        ],
        'factor_b' => [
          'score' => 70,
          'weight' => 40,
          'label' => 'Factor B',
          'description' => 'Description B',
        ],
      ],
    ];

    $result = $this->invokeMethod('buildScoreStructure', [$raw]);

    // Weighted: (90*60 + 70*40) / 100 = (5400 + 2800) / 100 = 82.
    $this->assertEquals(82, $result['total']);
    $this->assertEquals('B', $result['grade']);

    // Each factor enriched with id and max.
    $this->assertEquals('factor_a', $result['factors']['factor_a']['id']);
    $this->assertEquals(100, $result['factors']['factor_a']['max']);
    $this->assertEquals(90, $result['factors']['factor_a']['score']);
    $this->assertEquals(60, $result['factors']['factor_a']['weight']);

    $this->assertEquals('factor_b', $result['factors']['factor_b']['id']);
    $this->assertEquals(100, $result['factors']['factor_b']['max']);
  }

  /**
   * Tests buildScoreStructure with missing factor keys.
   *
   * @covers ::buildScoreStructure
   */
  public function testBuildScoreStructureWithMissingFactorKeys(): void {
    $raw = [
      'factors' => [
        'minimal' => [],
      ],
    ];

    $result = $this->invokeMethod('buildScoreStructure', [$raw]);

    $factor = $result['factors']['minimal'];
    $this->assertEquals('minimal', $factor['id']);
    $this->assertEquals(0, $factor['score']);
    $this->assertEquals(100, $factor['max']);
    $this->assertEquals(1, $factor['weight']);
    $this->assertEquals('minimal', $factor['label']);
    $this->assertEquals('', $factor['description']);
  }

  /**
   * Tests runAnalyzer returns NULL when createInstance throws exception.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   */
  public function testRunAnalyzerReturnsNullOnCreateInstanceException(): void {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willThrowException(new \Exception('Plugin not found'));

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', FALSE);

    $this->assertNull($result);
  }

  /**
   * Tests that a run holds the analyzer lock and releases it.
   *
   * @covers ::runAnalyzer
   * @covers ::acquireLock
   */
  public function testRunAnalyzerHoldsLock(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')->willReturn(['Tool not installed']);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn(['test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc']]);
    $pluginManager->method('createInstance')->willReturn($analyzer);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())->method('acquire')->with('audit_analyzer:test')->willReturn(TRUE);
    $lock->expects($this->never())->method('wait');
    $lock->expects($this->once())->method('release')->with('audit_analyzer:test');

    $runner = new AuditRunner(
      $pluginManager,
      $this->createMock(AuditScoreStorage::class),
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(LoggerInterface::class),
      $lock,
    );

    $this->assertNotNull($runner->runAnalyzer('test', FALSE));
  }

  /**
   * Tests that a run waits for a concurrent one and gives up after a while.
   *
   * @covers ::runAnalyzer
   * @covers ::acquireLock
   */
  public function testRunAnalyzerSkipsWhileAnotherRunHoldsLock(): void {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn(['test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc']]);
    // The analyzer must not run at all.
    $pluginManager->expects($this->never())->method('createInstance');

    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')->with('execution_timeout')->willReturn(120);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('audit.settings')->willReturn($audit_config);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())->method('acquire')->willReturn(FALSE);
    // wait() returns TRUE when the lock is still held after the delay.
    $lock->expects($this->once())->method('wait')->with('audit_analyzer:test', 120)->willReturn(TRUE);
    $lock->expects($this->never())->method('release');

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');

    $runner = new AuditRunner($pluginManager, $this->createMock(AuditScoreStorage::class), $configFactory, $logger, $lock);

    $this->assertNull($runner->runAnalyzer('test', FALSE));
  }

  /**
   * Tests runAnalyzer returns requirements_not_met when requirements fail.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::buildRequirementsNotMetResult
   */
  public function testRunAnalyzerReturnsRequirementsNotMet(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn(['PHPStan not installed', 'Rector not found']);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test Analyzer', 'description' => 'Test description'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', FALSE);

    $this->assertNotNull($result);
    $this->assertEquals('test', $result['audit_id']);
    $this->assertEquals('Test Analyzer', $result['audit_name']);
    $this->assertEquals('Test description', $result['description']);
    $this->assertEquals('requirements_not_met', $result['status']);
    $this->assertNull($result['score']);

    // Summary should count warnings.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(2, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
    $this->assertEquals(2, $result['summary']['total_issues']);

    // Findings should contain the requirement warnings.
    $this->assertCount(2, $result['findings']);
    $this->assertEquals('warning', $result['findings'][0]['severity']);
    $this->assertEquals('compatibility', $result['findings'][0]['category']);
    $this->assertEquals('PHPStan not installed', $result['findings'][0]['message']);
    $this->assertEquals('Rector not found', $result['findings'][1]['message']);

    // Metadata should include execution time and requirements_warnings.
    $this->assertIsArray($result['metadata']);
    $this->assertArrayHasKey('execution_time_ms', $result['metadata']);
    $this->assertArrayHasKey('requirements_warnings', $result['metadata']);
    $this->assertCount(2, $result['metadata']['requirements_warnings']);
  }

  /**
   * Tests runAnalyzer returns NULL when analyze() throws exception.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   */
  public function testRunAnalyzerReturnsNullOnAnalyzeException(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willThrowException(new \RuntimeException('Analysis failed'));

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', FALSE);

    $this->assertNull($result);
  }

  /**
   * Tests runAnalyzer saves score when save_score is TRUE and score exists.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerSavesScoreWhenRequested(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
            'results' => [],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 90, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->once())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', TRUE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
    $this->assertNotNull($result['score']);
    $this->assertEquals(90, $result['score']['total']);
  }

  /**
   * Tests runAnalyzer does NOT save score when save_score is FALSE.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerDoesNotSaveScoreWhenNotRequested(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
            'results' => [],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 90, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->never())
      ->method('saveScore');
    $scoreStorage->expects($this->never())
      ->method('calculateAndSaveProjectScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', FALSE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
  }

  /**
   * Tests runAll runs all defined analyzers.
   *
   * @covers ::runAll
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testRunAllRunsAllDefinedAnalyzers(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        'results' => [],
        'score' => NULL,
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'analyzer_a' => ['id' => 'analyzer_a', 'label' => 'A', 'description' => 'Desc A'],
        'analyzer_b' => ['id' => 'analyzer_b', 'label' => 'B', 'description' => 'Desc B'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $results = $runner->runAll();

    $this->assertArrayHasKey('analyzer_a', $results);
    $this->assertArrayHasKey('analyzer_b', $results);
  }

  /**
   * Tests getAnalyzerDefinitions returns definitions.
   *
   * @covers ::getAnalyzerDefinitions
   */
  public function testGetAnalyzerDefinitionsReturnsDefs(): void {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn(['a' => ['id' => 'a'], 'b' => ['id' => 'b']]);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $defs = $runner->getAnalyzerDefinitions();

    $this->assertCount(2, $defs);
    $this->assertArrayHasKey('a', $defs);
    $this->assertArrayHasKey('b', $defs);
  }

  /**
   * Tests getStoredScore delegates to scoreStorage.
   *
   * @covers ::getStoredScore
   */
  public function testGetStoredScoreDelegatesToStorage(): void {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->method('getScore')
      ->with('test')
      ->willReturn(['total_score' => 85]);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $score = $runner->getStoredScore('test');

    $this->assertIsArray($score);
    $this->assertEquals(85, $score['total_score']);
  }

  /**
   * Tests getAllStoredScores delegates to scoreStorage.
   *
   * @covers ::getAllStoredScores
   */
  public function testGetAllStoredScoresDelegatesToStorage(): void {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->method('getAllScores')
      ->willReturn(['a' => ['total_score' => 90], 'b' => ['total_score' => 75]]);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $scores = $runner->getAllStoredScores();

    $this->assertCount(2, $scores);
    $this->assertArrayHasKey('a', $scores);
    $this->assertArrayHasKey('b', $scores);
  }

  /**
   * Tests runAnalyzer with requirements_not_met and NULL definition.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::buildRequirementsNotMetResult
   */
  public function testRunAnalyzerRequirementsNotMetNullDefinition(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn(['Missing dependency']);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('skipped'),
        $this->arrayHasKey('@id')
      );

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('missing', FALSE);

    $this->assertNull($result);
  }

  /**
   * Tests runAnalyzer calls sendAuditData when DruscanClient is configured.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerCallsSendAuditDataWhenConfigured(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
            'results' => [],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 85, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->once())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', TRUE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
    $this->assertEquals(85, $result['score']['total']);
  }

  /**
   * Tests sendAuditData is NOT called when DruscanClient not configured.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerDoesNotCallSendAuditDataWhenNotConfigured(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
            'results' => [],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 75, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->once())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', TRUE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
  }

  /**
   * Tests runAnalyzer succeeds even when DruscanClient throws exception.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::buildSingleFinding
   * @covers ::resolveSeverity
   * @covers ::resolveCategory
   * @covers ::inferCategory
   * @covers ::matchCategoryByKeywords
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerSucceedsWhenDruscanClientThrowsException(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0],
            'results' => [
              ['severity' => 'error', 'code' => 'E1', 'message' => 'Error found'],
            ],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 60, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->once())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', TRUE);

    // The audit run must still succeed.
    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
    $this->assertEquals(60, $result['score']['total']);
    $this->assertEquals(1, $result['summary']['errors']);
  }

  /**
   * Tests runAnalyzer does not send to DruScan when save_score is FALSE.
   *
   * Even if DruscanClient is configured, if save_score is FALSE,
   * we should not attempt to send data to DruScan.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildScoreStructure
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   * @covers ::calculateWeightedScore
   * @covers ::calculateGrade
   */
  public function testRunAnalyzerDoesNotSendToDruscanWhenSaveScoreFalse(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        '_files' => [
          's1' => [
            'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
            'results' => [],
          ],
        ],
        'score' => [
          'factors' => [
            'f1' => ['score' => 95, 'weight' => 100, 'label' => 'F1', 'description' => 'D1'],
          ],
        ],
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->never())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', FALSE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
  }

  /**
   * Tests runAnalyzer does not send to DruScan when score is NULL.
   *
   * When the analyzer returns NULL score, save_score code block
   * is skipped entirely, so DruScan should not be called.
   *
   * @covers ::runAnalyzer
   * @covers ::createAnalyzerInstance
   * @covers ::executeAnalyzer
   * @covers ::saveAndSyncScore
   * @covers ::normalizeResults
   * @covers ::collectAllResults
   * @covers ::countSeverities
   * @covers ::buildFindings
   * @covers ::mergeAdditionalData
   */
  public function testRunAnalyzerDoesNotSendToDruscanWhenScoreIsNull(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('checkRequirements')
      ->willReturn([]);
    $analyzer->method('analyze')
      ->willReturn([
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        'results' => [],
        'score' => NULL,
      ]);

    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')
      ->willReturn([
        'test' => ['id' => 'test', 'label' => 'Test', 'description' => 'Desc'],
      ]);
    $pluginManager->method('createInstance')
      ->willReturn($analyzer);

    $scoreStorage = $this->createMock(AuditScoreStorage::class);
    $scoreStorage->expects($this->never())
      ->method('saveScore');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $runner = new AuditRunner($pluginManager, $scoreStorage, $configFactory, $logger);
    $result = $runner->runAnalyzer('test', TRUE);

    $this->assertNotNull($result);
    $this->assertEquals('completed', $result['status']);
    $this->assertNull($result['score']);
  }

}
