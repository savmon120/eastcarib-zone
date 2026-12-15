<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Console;

use Drupal\audit\Console\AuditCommandHandler;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Kernel tests for the AuditCommandHandler CLI logic.
 *
 * Tests the audit:list, audit:run and audit:filters logic with real Drupal
 * services, verifying JSON output structure and table output format. The
 * handler is framework-agnostic: no Drush runtime is needed.
 *
 * @coversDefaultClass \Drupal\audit\Console\AuditCommandHandler
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditCommandHandlerKernelTest extends KernelTestBase {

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
   * The audit command handler under test.
   *
   * @var \Drupal\audit\Console\AuditCommandHandler
   */
  protected $commands;

  /**
   * The buffered output for capturing command output.
   *
   * @var \Symfony\Component\Console\Output\BufferedOutput
   */
  protected $output;

  /**
   * The audit runner service.
   *
   * @var \Drupal\audit\Service\AuditRunner
   */
  protected $runner;

  /**
   * The audit score storage service.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage
   */
  protected $scoreStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    // The user module's runtime requirements query the user tables.
    $this->installEntitySchema('user');

    $this->runner = \Drupal::service('audit.runner');
    $pluginManager = \Drupal::service('plugin.manager.audit_analyzer');
    $this->scoreStorage = \Drupal::service('audit.score_storage');

    // Set up I/O for command output capture.
    $this->output = new BufferedOutput();
    $input = new ArrayInput([]);

    $this->commands = new AuditCommandHandler(
      $this->runner,
      $pluginManager,
      $this->scoreStorage,
      $this->output,
      new SymfonyStyle($input, $this->output),
      new NullLogger(),
    );
  }

  /**
   * Tests that the AuditCommandHandler class can be instantiated with services.
   *
   * @covers ::__construct
   */
  public function testCommandInstantiation(): void {
    $this->assertInstanceOf(AuditCommandHandler::class, $this->commands);
  }

  /**
   * Tests listAnalyzers with JSON format returns valid JSON.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonReturnsValidJson(): void {
    $exitCode = $this->commands->listAnalyzers(['format' => 'json']);

    $this->assertEquals(0, $exitCode, 'listAnalyzers --format=json should return EXIT_SUCCESS.');
    $output = $this->output->fetch();
    $this->assertNotEmpty($output, 'JSON output should not be empty.');

    $decoded = json_decode($output, TRUE);
    $this->assertNotNull($decoded, 'Output should be valid JSON. Raw: ' . substr($output, 0, 200));
  }

  /**
   * Tests listAnalyzers JSON output has required structure.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonStructure(): void {
    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);
    $this->assertIsArray($decoded);

    // Verify top-level keys.
    $this->assertArrayHasKey('timestamp', $decoded, 'JSON must contain timestamp.');
    $this->assertArrayHasKey('count', $decoded, 'JSON must contain count.');
    $this->assertArrayHasKey('analyzers', $decoded, 'JSON must contain analyzers.');

    // Verify timestamp is ISO 8601.
    $this->assertNotFalse(
      \DateTime::createFromFormat(\DateTime::ATOM, $decoded['timestamp']),
      'Timestamp must be in ISO 8601 (ATOM) format.'
    );

    // Verify count matches analyzers array length.
    $this->assertCount($decoded['count'], $decoded['analyzers']);
    $this->assertGreaterThan(0, $decoded['count'], 'Should have at least one analyzer.');
  }

  /**
   * Tests listAnalyzers JSON contains correct analyzer fields.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonAnalyzerFields(): void {
    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);

    $this->assertNotEmpty($decoded['analyzers']);

    $required_fields = ['id', 'label', 'description', 'weight', 'score', 'last_run'];

    foreach ($decoded['analyzers'] as $index => $analyzer) {
      foreach ($required_fields as $field) {
        $this->assertArrayHasKey(
          $field,
          $analyzer,
          "Analyzer at index $index must have '$field' field."
        );
      }

      $this->assertNotEmpty($analyzer["id"], "Analyzer ID must not be empty.");
      $this->assertNotEmpty($analyzer["label"], "Analyzer label must not be empty.");
      $this->assertNotEmpty($analyzer["description"], "Analyzer description must not be empty.");
    }
  }

  /**
   * Tests listAnalyzers JSON contains the status analyzer.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonContainsStatusAnalyzer(): void {
    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);

    $analyzer_ids = array_column($decoded['analyzers'], 'id');
    $this->assertContains('status', $analyzer_ids, 'JSON should contain the status analyzer.');
  }

  /**
   * Tests listAnalyzers JSON shows last_run after running an analyzer.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonShowsLastRunAfterExecution(): void {
    // Run the status analyzer first so it has a last_run timestamp.
    $this->runner->runAnalyzer('status', TRUE);

    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);

    // Find the status analyzer.
    $status_analyzer = NULL;
    foreach ($decoded['analyzers'] as $analyzer) {
      if ($analyzer['id'] === 'status') {
        $status_analyzer = $analyzer;
        break;
      }
    }

    $this->assertNotNull($status_analyzer, 'Status analyzer should be present.');
    $this->assertNotNull(
      $status_analyzer['last_run'],
      'Status analyzer should have a last_run timestamp after execution.'
    );

    // Verify last_run is ISO 8601.
    $this->assertNotFalse(
      \DateTime::createFromFormat(\DateTime::ATOM, $status_analyzer['last_run']),
      'last_run must be in ISO 8601 (ATOM) format.'
    );
  }

  /**
   * Tests listAnalyzers JSON shows score as null before running.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonShowsNullScoreBeforeRunning(): void {
    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);

    // Find the status analyzer - score should be null initially.
    foreach ($decoded['analyzers'] as $analyzer) {
      if ($analyzer['id'] === 'status') {
        $this->assertNull(
          $analyzer['score'],
          'Status analyzer should have null score before being run.'
        );
        $this->assertNull(
          $analyzer['last_run'],
          'Status analyzer should have null last_run before being run.'
        );
        break;
      }
    }
  }

  /**
   * Tests runAnalyzer with valid ID returns SUCCESS.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerWithValidIdReturnsSuccess(): void {
    $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

    $this->assertEquals(0, $exitCode, 'runAnalyzer should return EXIT_SUCCESS for a valid analyzer.');
  }

  /**
   * Tests runAnalyzer with invalid ID returns FAILURE.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerWithInvalidIdReturnsFailure(): void {
    $exitCode = $this->commands->runAnalyzer('nonexistent_analyzer', ['format' => 'json']);

    $this->assertEquals(1, $exitCode, 'runAnalyzer should return EXIT_FAILURE for an invalid analyzer ID.');
  }

  /**
   * Tests runAnalyzer with invalid ID shows available analyzers in output.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerWithInvalidIdShowsAvailableAnalyzers(): void {
    $this->commands->runAnalyzer('nonexistent_analyzer', ['format' => 'json']);

    $output = $this->output->fetch();
    $this->assertStringContainsString(
      'status',
      $output,
      'Error output should list available analyzers including "status".'
    );
  }

  /**
   * Tests runAnalyzer JSON output is valid JSON.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonOutputIsValidJson(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $output = $this->output->fetch();
    $this->assertNotEmpty($output, 'JSON output should not be empty.');

    // The output may contain Drush logger messages before JSON.
    // Extract JSON by finding the first '{' character.
    $json_start = strpos($output, '{');
    $this->assertNotFalse($json_start, 'Output should contain JSON object.');

    $json_string = substr($output, $json_start);
    $decoded = json_decode($json_string, TRUE);
    $this->assertNotNull(
      $decoded,
      'runAnalyzer output should contain valid JSON. Raw: ' . substr($json_string, 0, 300)
    );
    $this->assertIsArray($decoded);
  }

  /**
   * Tests runAnalyzer JSON output has all required top-level keys.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonHasRequiredKeys(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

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
      $this->assertArrayHasKey(
        $key,
        $decoded,
        "JSON output must contain '$key' key."
      );
    }
  }

  /**
   * Tests runAnalyzer JSON output does not contain internal keys.
   *
   * Internal keys prefixed with underscore should be filtered out
   * by the outputJson method.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonExcludesInternalKeys(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    // Verify no underscore-prefixed keys exist.
    foreach (array_keys($decoded) as $key) {
      $this->assertStringStartsNotWith(
        '_',
        (string) $key,
        "JSON output should not contain internal key '$key'."
      );
    }

    // Verify legacy 'results' key is removed.
    $this->assertArrayNotHasKey(
      'results',
      $decoded,
      "JSON output should not contain legacy 'results' key."
    );
  }

  /**
   * Tests runAnalyzer JSON output audit_id matches requested analyzer.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonAuditIdMatchesRequest(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);
    $this->assertEquals('status', $decoded['audit_id']);
  }

  /**
   * Tests runAnalyzer JSON timestamp is ISO 8601 format.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonTimestampFormat(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);
    $this->assertIsString($decoded['timestamp']);
    $this->assertNotFalse(
      \DateTime::createFromFormat(\DateTime::ATOM, $decoded['timestamp']),
      'Timestamp must be in ISO 8601 (ATOM) format.'
    );
  }

  /**
   * Tests runAnalyzer JSON status field is a valid value.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonStatusIsValid(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    $valid_statuses = ['completed', 'requirements_not_met', 'error'];
    $this->assertContains(
      $decoded['status'],
      $valid_statuses,
      'Status must be one of: ' . implode(', ', $valid_statuses)
    );
  }

  /**
   * Tests runAnalyzer JSON score structure when completed.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonScoreStructure(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    if ($decoded['status'] === 'completed' && $decoded['score'] !== NULL) {
      $score = $decoded['score'];
      $this->assertArrayHasKey('total', $score);
      $this->assertArrayHasKey('max', $score);
      $this->assertArrayHasKey('grade', $score);
      $this->assertArrayHasKey('factors', $score);

      $this->assertIsInt($score['total']);
      $this->assertGreaterThanOrEqual(0, $score['total']);
      $this->assertLessThanOrEqual(100, $score['total']);
      $this->assertEquals(100, $score['max']);

      $valid_grades = ['A', 'B', 'C', 'D', 'F'];
      $this->assertContains($score['grade'], $valid_grades);
    }
  }

  /**
   * Tests runAnalyzer JSON summary structure.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonSummaryStructure(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    $summary = $decoded['summary'];
    $this->assertIsArray($summary);

    $required_keys = ['errors', 'warnings', 'notices', 'total_issues'];
    foreach ($required_keys as $key) {
      $this->assertArrayHasKey($key, $summary, "Summary must contain '$key'.");
      $this->assertIsInt($summary[$key], "Summary '$key' must be an integer.");
      $this->assertGreaterThanOrEqual(0, $summary[$key], "Summary '$key' must be non-negative.");
    }

    // Verify total_issues consistency.
    $expected_total = $summary['errors'] + $summary['warnings'] + $summary['notices'];
    $this->assertEquals(
      $expected_total,
      $summary['total_issues'],
      'total_issues should equal errors + warnings + notices.'
    );
  }

  /**
   * Tests runAnalyzer JSON findings structure.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonFindingsStructure(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    $this->assertIsArray($decoded['findings']);

    // Informational items and acknowledged findings are exported as 'info'.
    $valid_severities = ['error', 'warning', 'notice', 'info'];
    $valid_categories = ['security', 'performance', 'compatibility', 'best_practice'];

    foreach ($decoded['findings'] as $index => $finding) {
      $this->assertIsArray($finding, "Finding at index $index must be an array.");
      $this->assertArrayHasKey('severity', $finding, "Finding $index must have 'severity'.");
      $this->assertArrayHasKey('category', $finding, "Finding $index must have 'category'.");
      $this->assertArrayHasKey('message', $finding, "Finding $index must have 'message'.");
      $this->assertArrayHasKey('recommendation', $finding, "Finding $index must have 'recommendation'.");
      $this->assertArrayHasKey('check', $finding, "Finding $index must have 'check' (detail page section key).");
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
    }
  }

  /**
   * Tests runAnalyzer JSON metadata structure.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonMetadataStructure(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    $metadata = $decoded['metadata'];
    $this->assertIsArray($metadata);

    $this->assertArrayHasKey('analyzer', $metadata);
    $this->assertEquals('status', $metadata['analyzer']);

    $this->assertArrayHasKey('drupal_version', $metadata);
    $this->assertIsString($metadata['drupal_version']);

    $this->assertArrayHasKey('execution_time_ms', $metadata);
    $this->assertIsInt($metadata['execution_time_ms']);
    $this->assertGreaterThanOrEqual(0, $metadata['execution_time_ms']);

    $this->assertArrayHasKey('memory_usage_mb', $metadata);
    $this->assertArrayHasKey('peak_memory_mb', $metadata);
  }

  /**
   * Tests that runAnalyzer JSON output is fully re-parseable.
   *
   * Encodes the result to JSON and decodes it back, verifying the
   * roundtrip preserves all data.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonRoundtrip(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    // Re-encode and decode again to verify roundtrip.
    $re_encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($re_encoded, 'Re-encoding should succeed.');

    $re_decoded = json_decode((string) $re_encoded, TRUE);
    $this->assertEquals(
      $decoded['audit_id'],
      $re_decoded['audit_id'],
      'Roundtrip should preserve audit_id.'
    );
    $this->assertEquals(
      $decoded['status'],
      $re_decoded['status'],
      'Roundtrip should preserve status.'
    );
    $this->assertEquals(
      $decoded['summary'],
      $re_decoded['summary'],
      'Roundtrip should preserve summary.'
    );
  }

  /**
   * Tests that runAnalyzer executes correctly and returns valid JSON.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerExecutesCorrectly(): void {
    $exitCode = $this->commands->runAnalyzer('status', ['format' => 'json']);

    $this->assertEquals(0, $exitCode, 'runAnalyzer should return EXIT_SUCCESS.');

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);
    $this->assertEquals('status', $decoded['audit_id']);
  }

  /**
   * Tests that JSON score factors have required fields.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonScoreFactorsFields(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    if ($decoded['status'] === 'completed' && !empty($decoded['score']['factors'])) {
      foreach ($decoded['score']['factors'] as $factor_id => $factor) {
        $this->assertArrayHasKey('id', $factor, "Factor '$factor_id' must have 'id'.");
        $this->assertArrayHasKey('score', $factor, "Factor '$factor_id' must have 'score'.");
        $this->assertArrayHasKey('max', $factor, "Factor '$factor_id' must have 'max'.");
        $this->assertArrayHasKey('weight', $factor, "Factor '$factor_id' must have 'weight'.");
        $this->assertArrayHasKey('label', $factor, "Factor '$factor_id' must have 'label'.");
        $this->assertArrayHasKey('description', $factor, "Factor '$factor_id' must have 'description'.");

        $this->assertEquals(100, $factor['max']);
        $this->assertGreaterThanOrEqual(0, $factor['score']);
        $this->assertLessThanOrEqual(100, $factor['score']);
      }
    }
  }

  /**
   * Tests listAnalyzers JSON shows scores after running an analyzer.
   *
   * @covers ::listAnalyzers
   * @covers ::listAnalyzersJson
   */
  public function testListAnalyzersJsonShowsScoresAfterRunning(): void {
    // Run the status analyzer to generate a score.
    $this->runner->runAnalyzer('status', TRUE);

    $this->commands->listAnalyzers(['format' => 'json']);

    $output = $this->output->fetch();
    $decoded = json_decode($output, TRUE);

    // Find the status analyzer and verify it has a score.
    foreach ($decoded['analyzers'] as $analyzer) {
      if ($analyzer['id'] === 'status') {
        $this->assertNotNull(
          $analyzer['score'],
          'Status analyzer should have a score after running.'
        );
        $this->assertIsInt($analyzer['score']);
        $this->assertGreaterThanOrEqual(0, $analyzer['score']);
        $this->assertLessThanOrEqual(100, $analyzer['score']);
        break;
      }
    }
  }

  /**
   * Tests runAnalyzer audit_name is a non-empty string.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonAuditNameIsNonEmpty(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);
    $this->assertIsString($decoded['audit_name']);
    $this->assertNotEmpty($decoded['audit_name'], 'audit_name should not be empty.');
  }

  /**
   * Tests runAnalyzer description is a string.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonDescriptionIsString(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);
    $this->assertIsString($decoded['description']);
  }

  /**
   * Tests that the JSON output from runAnalyzer uses consistent key names.
   *
   * Validates that keys follow the snake_case convention used throughout
   * the audit module's JSON output.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonUsesSnakeCaseKeys(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    // Top-level keys should be snake_case.
    $expected_top_keys = [
      'audit_id', 'audit_name', 'description', 'timestamp',
      'status', 'score', 'summary', 'findings', 'metadata',
    ];
    foreach ($expected_top_keys as $key) {
      $this->assertArrayHasKey($key, $decoded, "Missing expected key: $key");
    }
  }

  /**
   * Tests that metadata timestamp is also in ISO 8601 format.
   *
   * @covers ::runAnalyzer
   * @covers ::outputJson
   */
  public function testRunAnalyzerJsonMetadataTimestampFormat(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $decoded = $this->extractJsonFromOutput();
    $this->assertNotNull($decoded);

    if (isset($decoded['metadata']['timestamp'])) {
      $this->assertNotFalse(
        \DateTime::createFromFormat(\DateTime::ATOM, $decoded['metadata']['timestamp']),
        'Metadata timestamp must be in ISO 8601 (ATOM) format.'
      );
    }
  }

  /**
   * Tests that running an analyzer saves the score to storage.
   *
   * @covers ::runAnalyzer
   */
  public function testRunAnalyzerSavesScore(): void {
    $this->commands->runAnalyzer('status', ['format' => 'json']);

    $stored = $this->scoreStorage->getScore('status');
    $this->assertNotNull($stored, 'Score should be stored after running an analyzer.');
  }

  /**
   * Extracts JSON from command output, skipping any Drush logger messages.
   *
   * Drush commands may output logger messages (notice, warning, error)
   * before the actual JSON payload. This method finds the first '{' and
   * extracts only the JSON portion.
   *
   * @return array<string, mixed>|null
   *   The decoded JSON array, or NULL if no valid JSON found.
   */
  protected function extractJsonFromOutput(): ?array {
    $output = $this->output->fetch();

    // Find the first JSON object start.
    $json_start = strpos($output, '{');
    if ($json_start === FALSE) {
      return NULL;
    }

    $json_string = substr($output, $json_start);
    $decoded = json_decode($json_string, TRUE);

    return is_array($decoded) ? $decoded : NULL;
  }

  /**
   * Tests running every enabled analyzer with the "all" keyword.
   *
   * @covers ::runAnalyzer
   * @covers ::resolveAnalyzerIds
   * @covers ::outputCombinedJson
   */
  public function testRunAllOutputsCombinedJson(): void {
    $exitCode = $this->commands->runAnalyzer('all', ['format' => 'json']);

    $this->assertEquals(0, $exitCode);
    $decoded = $this->extractJsonFromOutput();
    $this->assertIsArray($decoded);
    $this->assertArrayHasKey('totals', $decoded);
    $this->assertArrayHasKey('results', $decoded);
    $this->assertSame([], $decoded['failed']);
    $this->assertArrayHasKey('status', $decoded['results']);
    $this->assertArrayHasKey('findings', $decoded['results']['status']);
  }

  /**
   * Tests that the file filter narrows findings by path substring.
   *
   * @covers ::runAnalyzer
   * @covers ::applyFilters
   */
  public function testRunAnalyzerWithFileFilter(): void {
    $exitCode = $this->commands->runAnalyzer('status', [
      'format' => 'json',
      'filter' => 'file:this-path-matches-nothing-xyz',
    ]);

    $this->assertEquals(0, $exitCode);
    $decoded = $this->extractJsonFromOutput();
    $this->assertIsArray($decoded);
    $this->assertSame([], $decoded['findings']);
    $this->assertSame(0, $decoded['summary']['total_issues']);
    $this->assertArrayHasKey('filters_applied', $decoded);
  }

}
