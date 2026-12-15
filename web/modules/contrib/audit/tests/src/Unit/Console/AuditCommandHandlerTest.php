<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Console {

  use Drupal\audit\AuditAnalyzerPluginManager;
  use Drupal\audit\Console\AuditCommandHandler;
  use Drupal\audit\Service\AuditRunner;
  use Drupal\audit\Service\AuditScoreStorage;
  use Drupal\Tests\UnitTestCase;
  use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
  use PHPUnit\Framework\Attributes\DataProvider;
  use PHPUnit\Framework\Attributes\Group;
  use Psr\Log\NullLogger;
  use Symfony\Component\Console\Input\ArrayInput;
  use Symfony\Component\Console\Output\BufferedOutput;
  use Symfony\Component\Console\Style\SymfonyStyle;

  /**
   * Unit tests for the AuditCommandHandler CLI logic.
   *
   * Tests the handler methods: listAnalyzers, runAnalyzer,
   * and protected helper methods like outputJson and truncateDescription.
   *
   * @coversDefaultClass \Drupal\audit\Console\AuditCommandHandler
   * @group audit
   */
  #[Group('audit')]
  #[AllowMockObjectsWithoutExpectations]
  class AuditCommandHandlerTest extends UnitTestCase {

    /**
     * The handler under test.
     *
     * @var \Drupal\audit\Console\AuditCommandHandler
     */
    protected $commands;

    /**
     * The mocked audit runner.
     *
     * @var \Drupal\audit\Service\AuditRunner&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $runner;

    /**
     * The mocked plugin manager.
     *
     * @var \Drupal\audit\AuditAnalyzerPluginManager&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $pluginManager;

    /**
     * The mocked score storage.
     *
     * @var \Drupal\audit\Service\AuditScoreStorage&\PHPUnit\Framework\MockObject\MockObject
     */
    protected $scoreStorage;

    /**
     * The buffered output for testing.
     *
     * @var \Symfony\Component\Console\Output\BufferedOutput
     */
    protected $output;

    /**
     * The input for testing.
     *
     * @var \Symfony\Component\Console\Input\ArrayInput
     */
    protected $input;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void {
      parent::setUp();

      $this->runner = $this->createMock(AuditRunner::class);
      $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
      $this->scoreStorage = $this->createMock(AuditScoreStorage::class);
      $this->output = new BufferedOutput();
      $this->input = new ArrayInput([]);

      $this->commands = new AuditCommandHandler(
        $this->runner,
        $this->pluginManager,
        $this->scoreStorage,
        $this->output,
        new SymfonyStyle($this->input, $this->output),
        new NullLogger(),
      );
    }

    /**
     * Invokes a protected method on the commands object.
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
      $reflection = new \ReflectionClass($this->commands);
      $method = $reflection->getMethod($name);
      return $method->invokeArgs($this->commands, $args);
    }

    /**
     * Tests listAnalyzers returns success when no analyzers exist.
     *
     * @covers ::listAnalyzers
     */
    public function testListAnalyzersWithNoAnalyzers(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([]);

      $exitCode = $this->commands->listAnalyzers(['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);
    }

    /**
     * Tests listAnalyzers outputs table when format is table.
     *
     * @covers ::listAnalyzers
     * @covers ::listAnalyzersTable
     */
    public function testListAnalyzersWithAnalyzersTableFormat(): void {
      $definitions = [
        'status' => [
          'id' => 'status',
          'label' => 'Status Analyzer',
          'description' => 'Checks system status.',
          'weight' => 0,
        ],
        'security' => [
          'id' => 'security',
          'label' => 'Security Analyzer',
          'description' => 'Security checks.',
          'weight' => 10,
        ],
      ];

      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn($definitions);

      $this->scoreStorage->expects($this->exactly(2))
        ->method('getLastUpdate')
        ->willReturnOnConsecutiveCalls(1234567890, 1234567890, NULL, NULL);

      $this->scoreStorage->expects($this->exactly(2))
        ->method('getTotalScore')
        ->willReturnOnConsecutiveCalls(85, 92, NULL, NULL);

      $exitCode = $this->commands->listAnalyzers(['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Audit Analyzers', $output);
      $this->assertStringContainsString('status', $output);
      $this->assertStringContainsString('security', $output);
    }

    /**
     * Tests listAnalyzers outputs JSON when format is json.
     *
     * @covers ::listAnalyzers
     * @covers ::listAnalyzersJson
     */
    public function testListAnalyzersWithAnalyzersJsonFormat(): void {
      $definitions = [
        'status' => [
          'id' => 'status',
          'label' => 'Status Analyzer',
          'description' => 'Checks system status.',
          'weight' => 0,
        ],
      ];

      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn($definitions);

      $this->scoreStorage->expects($this->once())
        ->method('getLastUpdate')
        ->willReturn(1234567890);

      $this->scoreStorage->expects($this->once())
        ->method('getTotalScore')
        ->willReturn(85);

      $exitCode = $this->commands->listAnalyzers(['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('"id": "status"', $output);
      $this->assertStringContainsString('"label": "Status Analyzer"', $output);
      $this->assertStringContainsString('"score": 85', $output);
    }

    /**
     * Tests runAnalyzer returns failure when analyzer not found.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerNotFound(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status'],
          'security' => ['id' => 'security', 'label' => 'Security'],
        ]);

      $exitCode = $this->commands->runAnalyzer('unknown_analyzer', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Available analyzers:', $output);
      $this->assertStringContainsString('status', $output);
      $this->assertStringContainsString('security', $output);
    }

    /**
     * Tests runAnalyzer succeeds with JSON output.
     *
     * @covers ::runAnalyzer
     * @covers ::outputJson
     */
    public function testRunAnalyzerSuccessJsonFormat(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status Analyzer', 'description' => 'Test'],
        ]);

      $result = [
        'audit_id' => 'status',
        'audit_name' => 'Status Analyzer',
        'status' => 'completed',
        'summary' => ['errors' => 0, 'warnings' => 1, 'notices' => 2, 'total_issues' => 3],
        'findings' => [
          ['severity' => 'warning', 'category' => 'performance', 'message' => 'Test warning'],
        ],
        'score' => [
          'total' => 85,
          'max' => 100,
          'grade' => 'B',
        ],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('status')
        ->willReturn($result);

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('"audit_id": "status"', $output);
      $this->assertStringContainsString('"grade": "B"', $output);
    }

    /**
     * Tests runAnalyzer succeeds with table output.
     *
     * @covers ::runAnalyzer
     * @covers ::outputTable
     */
    public function testRunAnalyzerSuccessTableFormat(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status Analyzer', 'description' => 'Test'],
        ]);

      $result = [
        'audit_id' => 'status',
        'audit_name' => 'Status Analyzer',
        'status' => 'completed',
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0, 'total_issues' => 0],
        'findings' => [],
        'score' => [
          'total' => 95,
          'max' => 100,
          'grade' => 'A',
          'factors' => [],
        ],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('status')
        ->willReturn($result);

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Audit: Status Analyzer', $output);
      $this->assertStringContainsString('Status: completed', $output);
    }

    /**
     * Tests runAnalyzer returns failure when runner returns NULL.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerFailureReturnsNull(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status Analyzer', 'description' => 'Test'],
        ]);

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('status')
        ->willReturn(NULL);

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests runAnalyzer handles exceptions gracefully.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerThrowsException(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status Analyzer', 'description' => 'Test'],
        ]);

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->willThrowException(new \RuntimeException('Analysis failed'));

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests outputJson filters internal keys starting with underscore.
     *
     * @covers ::outputJson
     */
    public function testOutputJsonFiltersInternalKeys(): void {
      $result = [
        'audit_id' => 'test',
        'audit_name' => 'Test Analyzer',
        '_internal_key' => 'should be filtered',
        '_files' => ['data' => 'should be filtered'],
        'results' => 'legacy key to be removed',
        'findings' => [],
      ];

      $exitCode = $this->invokeMethod('outputJson', [$result]);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('"audit_id": "test"', $output);
      $this->assertStringNotContainsString('_internal_key', $output);
      $this->assertStringNotContainsString('_files', $output);
      $this->assertStringNotContainsString('"results":', $output);
    }

    /**
     * Tests outputJson keeps valid keys.
     *
     * @covers ::outputJson
     */
    public function testOutputJsonKeepsValidKeys(): void {
      $result = [
        'audit_id' => 'status',
        'audit_name' => 'Status',
        'status' => 'completed',
        'summary' => ['errors' => 0],
        'findings' => [],
        'score' => ['total' => 90],
        'metadata' => ['time' => 100],
      ];

      $exitCode = $this->invokeMethod('outputJson', [$result]);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $decoded = json_decode($output, TRUE);
      $this->assertNotNull($decoded);
      $this->assertArrayHasKey('audit_id', $decoded);
      $this->assertArrayHasKey('score', $decoded);
      $this->assertArrayHasKey('metadata', $decoded);
    }

    /**
     * Tests truncateDescription with various lengths.
     *
     * @covers ::truncateDescription
     * @dataProvider truncateDescriptionProvider
     */
    #[DataProvider('truncateDescriptionProvider')]
    public function testTruncateDescription(string $input, int $maxLength, string $expected): void {
      $result = $this->invokeMethod('truncateDescription', [$input, $maxLength]);
      $this->assertEquals($expected, $result);
    }

    /**
     * Data provider for testTruncateDescription.
     *
     * @return array<string, array{string, int, string}>
     *   Test cases with input, maxLength, and expected output.
     */
    public static function truncateDescriptionProvider(): array {
      return [
        'short text unchanged' => [
          'Short description',
          50,
          'Short description',
        ],
        'exact length unchanged' => [
          'Exactly fifty characters long description!',
          50,
          'Exactly fifty characters long description!',
        ],
        'long text truncated' => [
          'This is a very long description that definitely exceeds the fifty character limit by quite a bit',
          50,
          'This is a very long description that definitely...',
        ],
        'custom max length' => [
          'This text is too long for 20 chars',
          20,
          'This text is too ...',
        ],
        'empty string' => [
          '',
          50,
          '',
        ],
        'single char' => [
          'X',
          50,
          'X',
        ],
      ];
    }

    /**
     * Tests runAnalyzer outputs findings in table format.
     *
     * @covers ::runAnalyzer
     * @covers ::outputTable
     * @covers ::outputFindings
     */
    public function testRunAnalyzerWithFindingsTableFormat(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'security' => ['id' => 'security', 'label' => 'Security Analyzer', 'description' => 'Test'],
        ]);

      $result = [
        'audit_id' => 'security',
        'audit_name' => 'Security Analyzer',
        'status' => 'completed',
        'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 3, 'total_issues' => 6],
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'message' => 'Critical issue'],
          ['severity' => 'warning', 'category' => 'performance', 'message' => 'Slow query'],
          ['severity' => 'notice', 'category' => 'best_practice', 'message' => 'Suggestion'],
        ],
        'score' => [
          'total' => 75,
          'max' => 100,
          'grade' => 'C',
          'factors' => [
            ['id' => 'factor1', 'label' => 'Factor 1', 'score' => 75, 'max' => 100, 'weight' => 50],
          ],
        ],
        'metadata' => [
          'execution_time_ms' => 1500,
          'memory_usage_mb' => 64,
          'peak_memory_mb' => 128,
        ],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('security')
        ->willReturn($result);

      $exitCode = $this->commands->runAnalyzer('security', ['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Audit: Security Analyzer', $output);
      $this->assertStringContainsString('ERROR', $output);
      $this->assertStringContainsString('WARNING', $output);
      $this->assertStringContainsString('NOTICE', $output);
    }

    /**
     * Tests outputTable with NULL score.
     *
     * @covers ::outputTable
     * @covers ::outputScore
     */
    public function testOutputTableWithNullScore(): void {
      $result = [
        'audit_id' => 'test',
        'audit_name' => 'Test Analyzer',
        'status' => 'completed',
        'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0, 'total_issues' => 0],
        'findings' => [],
        'score' => NULL,
        'metadata' => [],
      ];

      $exitCode = $this->invokeMethod('outputTable', [$result]);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      // Should not contain score section when score is NULL.
      $this->assertStringContainsString('Status: completed', $output);
    }

    /**
     * Tests outputMetadata with execution time data.
     *
     * @covers ::outputMetadata
     */
    public function testOutputMetadataWithData(): void {
      $metadata = [
        'execution_time_ms' => 1500,
        'memory_usage_mb' => 64,
        'peak_memory_mb' => 128,
      ];

      $this->invokeMethod('outputMetadata', [$metadata]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('1500', $output);
      $this->assertStringContainsString('64', $output);
      $this->assertStringContainsString('128', $output);
      $this->assertStringContainsString('Execution time', $output);
    }

    /**
     * Tests outputMetadata with empty metadata.
     *
     * @covers ::outputMetadata
     */
    public function testOutputMetadataWithEmptyMetadata(): void {
      $this->invokeMethod('outputMetadata', [[]]);

      $output = $this->output->fetch();
      $this->assertEmpty($output);
    }

    /**
     * Tests outputMetadata with missing execution_time_ms.
     *
     * @covers ::outputMetadata
     */
    public function testOutputMetadataWithoutExecutionTime(): void {
      $metadata = [
        'memory_usage_mb' => 64,
        'peak_memory_mb' => 128,
      ];

      $this->invokeMethod('outputMetadata', [$metadata]);

      $output = $this->output->fetch();
      // Should not output anything without execution_time_ms.
      $this->assertStringNotContainsString('Execution time', $output);
    }

    /**
     * Tests outputMetadata with zero execution time.
     *
     * @covers ::outputMetadata
     */
    public function testOutputMetadataWithZeroExecutionTime(): void {
      $metadata = [
        'execution_time_ms' => 0,
        'memory_usage_mb' => 10,
        'peak_memory_mb' => 20,
      ];

      $this->invokeMethod('outputMetadata', [$metadata]);

      $output = $this->output->fetch();
      // Zero is falsy, so should not output.
      $this->assertStringNotContainsString('Execution time', $output);
    }

    /**
     * Tests outputMetadata with missing memory keys.
     *
     * @covers ::outputMetadata
     */
    public function testOutputMetadataDefaultsMemoryToZero(): void {
      $metadata = [
        'execution_time_ms' => 500,
      ];

      $this->invokeMethod('outputMetadata', [$metadata]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('500', $output);
      $this->assertStringContainsString('Memory: 0', $output);
      $this->assertStringContainsString('Peak: 0', $output);
    }

    /**
     * Tests outputScoreFactors with factor data.
     *
     * @covers ::outputScoreFactors
     */
    public function testOutputScoreFactorsWithFactors(): void {
      $factors = [
        [
          'id' => 'factor1',
          'label' => 'Performance',
          'score' => 85,
          'max' => 100,
          'weight' => 60,
          'description' => 'Performance metrics',
        ],
        [
          'id' => 'factor2',
          'label' => 'Security',
          'score' => 90,
          'max' => 100,
          'weight' => 40,
          'description' => 'Security checks',
        ],
      ];

      $this->invokeMethod('outputScoreFactors', [$factors]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Score Factors', $output);
      $this->assertStringContainsString('Performance', $output);
      $this->assertStringContainsString('Security', $output);
      $this->assertStringContainsString('85/100', $output);
      $this->assertStringContainsString('90/100', $output);
      $this->assertStringContainsString('w:60', $output);
      $this->assertStringContainsString('w:40', $output);
    }

    /**
     * Tests outputScoreFactors with empty factors.
     *
     * @covers ::outputScoreFactors
     */
    public function testOutputScoreFactorsWithEmptyFactors(): void {
      $this->invokeMethod('outputScoreFactors', [[]]);

      $output = $this->output->fetch();
      $this->assertEmpty($output);
    }

    /**
     * Tests outputScoreFactors with missing optional keys.
     *
     * @covers ::outputScoreFactors
     */
    public function testOutputScoreFactorsWithMinimalData(): void {
      $factors = [
        [
          'id' => 'minimal',
        ],
      ];

      $this->invokeMethod('outputScoreFactors', [$factors]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Score Factors', $output);
      // Falls back to id when label is missing.
      $this->assertStringContainsString('minimal', $output);
      // Defaults: score=0, max=100, weight=1.
      $this->assertStringContainsString('0/100', $output);
      $this->assertStringContainsString('w:1', $output);
    }

    /**
     * Tests outputSummary with issue counts.
     *
     * @covers ::outputSummary
     */
    public function testOutputSummaryWithData(): void {
      $summary = [
        'errors' => 3,
        'warnings' => 5,
        'notices' => 10,
        'total_issues' => 18,
      ];

      $this->invokeMethod('outputSummary', [$summary]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Summary', $output);
      $this->assertStringContainsString('3 errors', $output);
      $this->assertStringContainsString('5 warnings', $output);
      $this->assertStringContainsString('10 notices', $output);
      $this->assertStringContainsString('18 total', $output);
    }

    /**
     * Tests outputSummary with empty summary.
     *
     * @covers ::outputSummary
     */
    public function testOutputSummaryWithEmptySummary(): void {
      $this->invokeMethod('outputSummary', [[]]);

      $output = $this->output->fetch();
      $this->assertEmpty($output);
    }

    /**
     * Tests outputSummary with zero counts.
     *
     * @covers ::outputSummary
     */
    public function testOutputSummaryWithZeroCounts(): void {
      $summary = [
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'total_issues' => 0,
      ];

      $this->invokeMethod('outputSummary', [$summary]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Summary', $output);
      $this->assertStringContainsString('0 errors', $output);
      $this->assertStringContainsString('0 warnings', $output);
      $this->assertStringContainsString('0 notices', $output);
      $this->assertStringContainsString('0 total', $output);
    }

    /**
     * Tests outputSummary defaults missing keys to zero.
     *
     * @covers ::outputSummary
     */
    public function testOutputSummaryDefaultsMissingKeys(): void {
      $summary = [
        'errors' => 2,
      ];

      $this->invokeMethod('outputSummary', [$summary]);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Summary', $output);
      $this->assertStringContainsString('2 errors', $output);
      $this->assertStringContainsString('0 warnings', $output);
      $this->assertStringContainsString('0 notices', $output);
      $this->assertStringContainsString('0 total', $output);
    }

    /**
     * Tests parseFilterString with valid filter string.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringValid(): void {
      $result = $this->invokeMethod('parseFilterString', ['severity:warning,category:security']);
      $this->assertIsArray($result);
      $this->assertArrayHasKey('severity', $result);
      $this->assertArrayHasKey('category', $result);
      $this->assertEquals(['warning'], $result['severity']);
      $this->assertEquals(['security'], $result['category']);
    }

    /**
     * Tests parseFilterString with multiple values for same field.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringMultipleValues(): void {
      $result = $this->invokeMethod('parseFilterString', ['severity:error,severity:warning']);
      $this->assertIsArray($result);
      $this->assertArrayHasKey('severity', $result);
      $this->assertEquals(['error', 'warning'], $result['severity']);
    }

    /**
     * Tests parseFilterString with invalid format returns NULL.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringInvalidFormat(): void {
      $result = $this->invokeMethod('parseFilterString', ['invalid_no_colon']);
      $this->assertNull($result);
    }

    /**
     * Tests parseFilterString with unknown field returns NULL.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringUnknownField(): void {
      $result = $this->invokeMethod('parseFilterString', ['unknown_field:value']);
      $this->assertNull($result);
    }

    /**
     * Tests parseFilterString with empty string.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringEmpty(): void {
      $result = $this->invokeMethod('parseFilterString', ['']);
      $this->assertIsArray($result);
      $this->assertEmpty($result);
    }

    /**
     * Tests findingMatchesFilters with matching finding.
     *
     * @covers ::findingMatchesFilters
     */
    public function testFindingMatchesFiltersMatch(): void {
      $finding = [
        'severity' => 'warning',
        'category' => 'security',
        'code' => 'TEST_CODE',
      ];

      $filters = ['severity' => ['warning']];
      $result = $this->invokeMethod('findingMatchesFilters', [$finding, $filters]);
      $this->assertTrue($result);
    }

    /**
     * Tests findingMatchesFilters with non-matching finding.
     *
     * @covers ::findingMatchesFilters
     */
    public function testFindingMatchesFiltersNoMatch(): void {
      $finding = [
        'severity' => 'error',
        'category' => 'performance',
        'code' => 'TEST_CODE',
      ];

      $filters = ['severity' => ['warning']];
      $result = $this->invokeMethod('findingMatchesFilters', [$finding, $filters]);
      $this->assertFalse($result);
    }

    /**
     * Tests findingMatchesFilters with AND logic across fields.
     *
     * @covers ::findingMatchesFilters
     */
    public function testFindingMatchesFiltersAndLogic(): void {
      $finding = [
        'severity' => 'warning',
        'category' => 'security',
        'code' => 'TEST_CODE',
      ];

      // Must match both: severity=warning AND category=performance.
      $filters = [
        'severity' => ['warning'],
        'category' => ['performance'],
      ];
      $result = $this->invokeMethod('findingMatchesFilters', [$finding, $filters]);
      $this->assertFalse($result);

      // Must match both: severity=warning AND category=security.
      $filters = [
        'severity' => ['warning'],
        'category' => ['security'],
      ];
      $result = $this->invokeMethod('findingMatchesFilters', [$finding, $filters]);
      $this->assertTrue($result);
    }

    /**
     * Tests findingMatchesFilters with OR logic within a field.
     *
     * @covers ::findingMatchesFilters
     */
    public function testFindingMatchesFiltersOrLogic(): void {
      $finding = [
        'severity' => 'warning',
        'category' => 'security',
        'code' => 'TEST_CODE',
      ];

      // Severity can be error OR warning.
      $filters = ['severity' => ['error', 'warning']];
      $result = $this->invokeMethod('findingMatchesFilters', [$finding, $filters]);
      $this->assertTrue($result);
    }

    /**
     * Tests applyFilters reduces findings and recalculates summary.
     *
     * @covers ::applyFilters
     * @covers ::recalculateSummary
     */
    public function testApplyFilters(): void {
      $result = [
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
          ['severity' => 'warning', 'category' => 'security', 'code' => 'SEC_002', 'message' => 'Warning 1'],
          ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001', 'message' => 'Warning 2'],
          ['severity' => 'notice', 'category' => 'best_practice', 'code' => 'BP_001', 'message' => 'Notice 1'],
        ],
        'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 1, 'total_issues' => 4],
      ];

      $filters = ['severity' => ['warning']];
      $filtered = $this->invokeMethod('applyFilters', [$result, $filters]);

      $this->assertCount(2, $filtered['findings']);
      $this->assertEquals(0, $filtered['summary']['errors']);
      $this->assertEquals(2, $filtered['summary']['warnings']);
      $this->assertEquals(0, $filtered['summary']['notices']);
      $this->assertEquals(2, $filtered['summary']['total_issues']);
      $this->assertArrayHasKey('filters_applied', $filtered);
    }

    /**
     * Tests applyFilters with multiple filter dimensions.
     *
     * @covers ::applyFilters
     */
    public function testApplyFiltersMultipleDimensions(): void {
      $result = [
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
          ['severity' => 'warning', 'category' => 'security', 'code' => 'SEC_002', 'message' => 'Warning 1'],
          ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001', 'message' => 'Warning 2'],
          ['severity' => 'notice', 'category' => 'best_practice', 'code' => 'BP_001', 'message' => 'Notice 1'],
        ],
        'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 1, 'total_issues' => 4],
      ];

      // AND logic: severity=warning AND category=security.
      $filters = [
        'severity' => ['warning'],
        'category' => ['security'],
      ];
      $filtered = $this->invokeMethod('applyFilters', [$result, $filters]);

      $this->assertCount(1, $filtered['findings']);
      $this->assertEquals('SEC_002', $filtered['findings'][0]['code']);
    }

    /**
     * Tests extractFilterData extracts correct data from findings.
     *
     * @covers ::extractFilterData
     */
    public function testExtractFilterData(): void {
      $findings = [
        ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001'],
        ['severity' => 'warning', 'category' => 'security', 'code' => 'SEC_002'],
        ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001'],
        ['severity' => 'notice', 'category' => 'best_practice', 'code' => 'BP_001'],
      ];

      $filterData = $this->invokeMethod('extractFilterData', [$findings]);

      // Check severity.
      $this->assertArrayHasKey('severity', $filterData);
      $this->assertEquals(1, $filterData['severity']['error']);
      $this->assertEquals(2, $filterData['severity']['warning']);
      $this->assertEquals(1, $filterData['severity']['notice']);

      // Check category.
      $this->assertArrayHasKey('category', $filterData);
      $this->assertEquals(2, $filterData['category']['security']);
      $this->assertEquals(1, $filterData['category']['performance']);
      $this->assertEquals(1, $filterData['category']['best_practice']);

      // Check code.
      $this->assertArrayHasKey('code', $filterData);
      $this->assertEquals(1, $filterData['code']['SEC_001']);
      $this->assertEquals(1, $filterData['code']['SEC_002']);
    }

    /**
     * Tests extractFilterData with empty findings.
     *
     * @covers ::extractFilterData
     */
    public function testExtractFilterDataEmpty(): void {
      $filterData = $this->invokeMethod('extractFilterData', [[]]);
      $this->assertEmpty($filterData);
    }

    /**
     * Tests showFilters command with valid analyzer.
     *
     * @covers ::showFilters
     */
    public function testShowFiltersTableFormat(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'security' => ['id' => 'security', 'label' => 'Security Analyzer'],
        ]);

      $result = [
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
          ['severity' => 'warning', 'category' => 'security', 'code' => 'SEC_002', 'message' => 'Warning 1'],
        ],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('security')
        ->willReturn($result);

      $exitCode = $this->commands->showFilters('security', ['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Available Filters', $output);
      $this->assertStringContainsString('severity', $output);
      $this->assertStringContainsString('category', $output);
    }

    /**
     * Tests showFilters command with JSON format.
     *
     * @covers ::showFilters
     * @covers ::outputFiltersJson
     */
    public function testShowFiltersJsonFormat(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'security' => ['id' => 'security', 'label' => 'Security Analyzer'],
        ]);

      $result = [
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
          ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001', 'message' => 'Warning 1'],
        ],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('security')
        ->willReturn($result);

      $exitCode = $this->commands->showFilters('security', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $decoded = json_decode($output, TRUE);
      $this->assertNotNull($decoded);
      $this->assertEquals('security', $decoded['analyzer_id']);
      $this->assertArrayHasKey('filters', $decoded);
      $this->assertNotEmpty($decoded['filters']);
      $this->assertArrayHasKey('usage', $decoded);
    }

    /**
     * Tests showFilters command with non-existent analyzer.
     *
     * @covers ::showFilters
     */
    public function testShowFiltersAnalyzerNotFound(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status'],
        ]);

      $exitCode = $this->commands->showFilters('nonexistent', ['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('Available analyzers:', $output);
    }

    /**
     * Tests runAnalyzer with --filter option applies filters.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerWithFilterOption(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'security' => ['id' => 'security', 'label' => 'Security Analyzer', 'description' => 'Test'],
        ]);

      $result = [
        'audit_id' => 'security',
        'audit_name' => 'Security Analyzer',
        'status' => 'completed',
        'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 1, 'total_issues' => 4],
        'findings' => [
          ['severity' => 'error', 'category' => 'security', 'code' => 'SEC_001', 'message' => 'Error 1'],
          ['severity' => 'warning', 'category' => 'security', 'code' => 'SEC_002', 'message' => 'Warning 1'],
          ['severity' => 'warning', 'category' => 'performance', 'code' => 'PERF_001', 'message' => 'Warning 2'],
          ['severity' => 'notice', 'category' => 'best_practice', 'code' => 'BP_001', 'message' => 'Notice 1'],
        ],
        'score' => ['total' => 75, 'max' => 100, 'grade' => 'C'],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->with('security')
        ->willReturn($result);

      $exitCode = $this->commands->runAnalyzer('security', [
        'format' => 'json',
        'filter' => 'severity:warning',
      ]);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $decoded = json_decode($output, TRUE);
      $this->assertNotNull($decoded);
      // Only warnings should remain.
      $this->assertCount(2, $decoded['findings']);
      $this->assertEquals(0, $decoded['summary']['errors']);
      $this->assertEquals(2, $decoded['summary']['warnings']);
      $this->assertArrayHasKey('filters_applied', $decoded);
    }

    /**
     * Tests runAnalyzer with invalid filter fails before running.
     *
     * An invalid filter must abort BEFORE executing the analyzer, so an
     * expensive analysis is never wasted on a typo in the filter string.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerWithInvalidFilter(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'security' => ['id' => 'security', 'label' => 'Security Analyzer', 'description' => 'Test'],
        ]);

      $this->runner->expects($this->never())
        ->method('runAnalyzer');

      $exitCode = $this->commands->runAnalyzer('security', [
        'format' => 'json',
        'filter' => 'invalid_no_colon',
      ]);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests recalculateSummary with mixed findings.
     *
     * @covers ::recalculateSummary
     */
    public function testRecalculateSummary(): void {
      $findings = [
        ['severity' => 'error'],
        ['severity' => 'error'],
        ['severity' => 'warning'],
        ['severity' => 'notice'],
      ];

      $summary = $this->invokeMethod('recalculateSummary', [$findings]);
      $this->assertEquals(2, $summary['errors']);
      $this->assertEquals(1, $summary['warnings']);
      $this->assertEquals(1, $summary['notices']);
      $this->assertEquals(4, $summary['total_issues']);
      $this->assertEquals(0, $summary['acknowledged']);
    }

    /**
     * Tests recalculateSummary counts acknowledged findings separately.
     *
     * @covers ::recalculateSummary
     */
    public function testRecalculateSummaryCountsAcknowledged(): void {
      $findings = [
        ['severity' => 'warning'],
        // Findings map 'info' result items to 'notice'.
        ['severity' => 'notice', 'data' => ['acknowledged' => TRUE]],
      ];

      $summary = $this->invokeMethod('recalculateSummary', [$findings]);
      $this->assertEquals(1, $summary['total_issues']);
      $this->assertEquals(1, $summary['acknowledged']);
    }

    /**
     * Tests recalculateSummary with empty findings.
     *
     * @covers ::recalculateSummary
     */
    public function testRecalculateSummaryEmpty(): void {
      $summary = $this->invokeMethod('recalculateSummary', [[]]);
      $this->assertEquals(0, $summary['errors']);
      $this->assertEquals(0, $summary['warnings']);
      $this->assertEquals(0, $summary['notices']);
      $this->assertEquals(0, $summary['total_issues']);
    }

    /**
     * Tests parseFilterString is case-insensitive.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringCaseInsensitive(): void {
      $result = $this->invokeMethod('parseFilterString', ['Severity:WARNING,Category:Security']);
      $this->assertIsArray($result);
      $this->assertArrayHasKey('severity', $result);
      $this->assertEquals(['warning'], $result['severity']);
      $this->assertArrayHasKey('category', $result);
      $this->assertEquals(['security'], $result['category']);
    }

    /**
     * Tests parseFilterString with code filter.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringWithCode(): void {
      $result = $this->invokeMethod('parseFilterString', ['code:NO_CACHE']);
      $this->assertIsArray($result);
      $this->assertArrayHasKey('code', $result);
      $this->assertEquals(['no_cache'], $result['code']);
    }

    /**
     * Tests showFilters with empty findings.
     *
     * @covers ::showFilters
     */
    public function testShowFiltersEmptyFindings(): void {
      $this->pluginManager->expects($this->once())
        ->method('getDefinitions')
        ->willReturn([
          'status' => ['id' => 'status', 'label' => 'Status Analyzer'],
        ]);

      $result = [
        'findings' => [],
      ];

      $this->runner->expects($this->once())
        ->method('runAnalyzer')
        ->willReturn($result);

      $exitCode = $this->commands->showFilters('status', ['format' => 'table']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);

      $output = $this->output->fetch();
      $this->assertStringContainsString('No filterable findings', $output);
    }

    /**
     * Tests that a \Throwable thrown by an analyzer does not escape.
     *
     * @covers ::runAnalyzer
     * @covers ::runSingleAnalyzer
     */
    public function testRunAnalyzerCatchesThrowable(): void {
      $this->pluginManager->method('getDefinitions')
        ->willReturn(['status' => ['id' => 'status', 'label' => 'Status']]);
      $this->runner->method('runAnalyzer')
        ->willThrowException(new \Error('type error inside analyzer'));

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests running every analyzer with the "all" keyword.
     *
     * @covers ::runAnalyzer
     * @covers ::resolveAnalyzerIds
     * @covers ::outputCombinedJson
     */
    public function testRunAnalyzerAllOutputsCombinedJson(): void {
      $this->pluginManager->method('getDefinitions')->willReturn([
        'status' => ['id' => 'status', 'label' => 'Status', 'weight' => 1],
        'security' => ['id' => 'security', 'label' => 'Security', 'weight' => 2],
      ]);
      $this->runner->expects($this->exactly(2))
        ->method('runAnalyzer')
        ->willReturnCallback(static fn (string $id): array => [
          'audit_id' => $id,
          'summary' => ['errors' => 1, 'warnings' => 2, 'notices' => 0, 'total_issues' => 3],
          'findings' => [],
        ]);

      $exitCode = $this->commands->runAnalyzer('all', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $exitCode);
      $decoded = json_decode($this->output->fetch(), TRUE);
      $this->assertIsArray($decoded);
      $this->assertSame(2, $decoded['count']);
      $this->assertSame([], $decoded['failed']);
      $this->assertSame(2, $decoded['totals']['errors']);
      $this->assertSame(6, $decoded['totals']['total_issues']);
      $this->assertArrayHasKey('status', $decoded['results']);
      $this->assertArrayHasKey('security', $decoded['results']);
    }

    /**
     * Tests that an unknown ID in a comma-separated list aborts the run.
     *
     * @covers ::runAnalyzer
     * @covers ::resolveAnalyzerIds
     */
    public function testRunAnalyzerCommaSeparatedUnknownIdFails(): void {
      $this->pluginManager->method('getDefinitions')
        ->willReturn(['status' => ['id' => 'status', 'label' => 'Status']]);
      $this->runner->expects($this->never())->method('runAnalyzer');

      $exitCode = $this->commands->runAnalyzer('status,nonexistent', ['format' => 'json']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests the --fail-on threshold behavior.
     *
     * @covers ::runAnalyzer
     * @covers ::severityThresholdReached
     */
    public function testRunAnalyzerFailOnErrorThreshold(): void {
      $this->pluginManager->method('getDefinitions')
        ->willReturn(['status' => ['id' => 'status', 'label' => 'Status']]);
      $result = [
        'audit_id' => 'status',
        'summary' => ['errors' => 1, 'warnings' => 0, 'notices' => 0, 'total_issues' => 1],
        'findings' => [],
      ];
      $this->runner->method('runAnalyzer')->willReturn($result);

      $failing = $this->commands->runAnalyzer('status', ['format' => 'json', 'fail-on' => 'error']);
      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $failing);

      $default = $this->commands->runAnalyzer('status', ['format' => 'json']);
      $this->assertEquals(AuditCommandHandler::EXIT_SUCCESS, $default);
    }

    /**
     * Tests that an invalid --fail-on value aborts before running.
     *
     * @covers ::runAnalyzer
     */
    public function testRunAnalyzerFailOnInvalidValue(): void {
      $this->pluginManager->method('getDefinitions')
        ->willReturn(['status' => ['id' => 'status', 'label' => 'Status']]);
      $this->runner->expects($this->never())->method('runAnalyzer');

      $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json', 'fail-on' => 'bogus']);

      $this->assertEquals(AuditCommandHandler::EXIT_FAILURE, $exitCode);
    }

    /**
     * Tests parsing of the check and file filter fields.
     *
     * @covers ::parseFilterString
     */
    public function testParseFilterStringCheckAndFileFields(): void {
      $filters = $this->invokeMethod('parseFilterString', ['check:cache_bubbling,file:Modules/Custom']);

      $this->assertSame([
        'check' => ['cache_bubbling'],
        'file' => ['modules/custom'],
      ], $filters);
    }

    /**
     * Tests that the file filter matches by substring.
     *
     * @covers ::applyFilters
     * @covers ::findingMatchesFilters
     */
    public function testApplyFiltersFileSubstringMatch(): void {
      $result = [
        'findings' => [
          ['severity' => 'error', 'file' => 'modules/custom/foo/foo.module'],
          ['severity' => 'error', 'file' => 'core/lib/Drupal.php'],
          ['severity' => 'warning', 'file' => NULL],
        ],
      ];

      $filtered = $this->invokeMethod('applyFilters', [$result, ['file' => ['modules/custom']]]);

      $this->assertCount(1, $filtered['findings']);
      $this->assertSame('modules/custom/foo/foo.module', $filtered['findings'][0]['file']);
      $this->assertSame(1, $filtered['summary']['errors']);
    }

    /**
     * Tests that findings can be filtered by their check/section key.
     *
     * @covers ::applyFilters
     * @covers ::findingMatchesFilters
     */
    public function testApplyFiltersByCheck(): void {
      $result = [
        'findings' => [
          ['severity' => 'error', 'check' => 'cache_bubbling'],
          ['severity' => 'error', 'check' => 'anti_patterns'],
        ],
      ];

      $filtered = $this->invokeMethod('applyFilters', [$result, ['check' => ['cache_bubbling']]]);

      $this->assertCount(1, $filtered['findings']);
      $this->assertSame('cache_bubbling', $filtered['findings'][0]['check']);
    }

  }
}
