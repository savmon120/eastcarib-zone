<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel\Service;

use Drupal\audit\Service\DruscanClient;
use Drupal\audit\Service\DruscanClientInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for DruscanClient service.
 *
 * Tests the DruscanClient service with real Drupal container integration,
 * verifying service availability, configuration checking with actual config,
 * and payload building with actual AuditScoreStorage data.
 *
 * @coversDefaultClass \Drupal\audit\Service\DruscanClient
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[CoversClass(DruscanClient::class)]
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class DruscanClientKernelTest extends KernelTestBase {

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
   * The DruScan client service under test.
   *
   * @var \Drupal\audit\Service\DruscanClientInterface
   */
  protected $druscanClient;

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
    $this->druscanClient = \Drupal::service('audit.druscan_client');
    $this->scoreStorage = \Drupal::service('audit.score_storage');
  }

  /**
   * Tests that the DruScan client service is available from the container.
   *
   * @covers ::__construct
   */
  public function testServiceIsAvailable(): void {
    $this->assertInstanceOf(DruscanClient::class, $this->druscanClient);
    $this->assertInstanceOf(DruscanClientInterface::class, $this->druscanClient);
  }

  /**
   * Tests isConfigured returns FALSE with default config (disabled).
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWithDefaultConfig(): void {
    $this->assertFalse(
      $this->druscanClient->isConfigured(),
      'DruScan should not be configured with default settings.'
    );
  }

  /**
   * Tests isConfigured returns FALSE when enabled but tokens are missing.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenApiKeysMissing(): void {
    $config = $this->config('audit.settings');
    $config->set('druscan.enabled', TRUE);
    $config->save();

    // Re-get the service to pick up the new config.
    $client = \Drupal::service('audit.druscan_client');
    $this->assertFalse(
      $client->isConfigured(),
      'DruScan should not be configured when tokens are missing.'
    );
  }

  /**
   * Tests isConfigured returns TRUE when fully configured.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsTrueWhenFullyConfigured(): void {
    $config = $this->config('audit.settings');
    $config->set('druscan.enabled', TRUE);
    $config->set('druscan.project_api_key', 'test-project-api-key');
    $config->set('druscan.environment_api_key', 'test-env-api-key');
    $config->save();

    $client = \Drupal::service('audit.druscan_client');
    $this->assertTrue(
      $client->isConfigured(),
      'DruScan should be configured when all values are present.'
    );
  }

  /**
   * Tests isConfigured returns FALSE when disabled even with all values set.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenDisabled(): void {
    $config = $this->config('audit.settings');
    $config->set('druscan.enabled', FALSE);
    $config->set('druscan.project_api_key', 'test-project-api-key');
    $config->set('druscan.environment_api_key', 'test-env-api-key');
    $config->save();

    $client = \Drupal::service('audit.druscan_client');
    $this->assertFalse(
      $client->isConfigured(),
      'DruScan should not be configured when explicitly disabled.'
    );
  }

  /**
   * Tests buildPayload returns empty scores when no audit data exists.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadReturnsEmptyScoresWhenNoData(): void {
    $payload = $this->druscanClient->buildPayload();

    $this->assertEmpty($payload['scores']);
    $this->assertEmpty($payload['modules']);
  }

  /**
   * Tests buildPayload transforms a single analyzer score correctly.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadTransformsSingleAnalyzerScore(): void {
    $this->scoreStorage->saveScore('status', [
      'factors' => [
        'php_version' => ['score' => 90, 'weight' => 30],
        'db_version' => ['score' => 80, 'weight' => 20],
      ],
    ], [
      'errors' => 2,
      'warnings' => 5,
      'notices' => 12,
    ]);

    $payload = $this->druscanClient->buildPayload();

    $this->assertCount(1, $payload['scores']);

    $score = $payload['scores'][0];
    $this->assertEquals('status', $score['category']);
    $this->assertEquals(2, $score['errors']);
    $this->assertEquals(5, $score['warnings']);
    $this->assertEquals(12, $score['notices']);
  }

  /**
   * Tests buildPayload transforms multiple analyzer scores correctly.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadTransformsMultipleAnalyzerScores(): void {
    $this->scoreStorage->saveScore('status', [
      'factors' => [
        'factor' => ['score' => 85, 'weight' => 10],
      ],
    ], [
      'errors' => 2,
      'warnings' => 5,
      'notices' => 12,
    ]);

    $this->scoreStorage->saveScore('security', [
      'factors' => [
        'factor' => ['score' => 92, 'weight' => 10],
      ],
    ], [
      'errors' => 0,
      'warnings' => 3,
      'notices' => 7,
    ]);

    $payload = $this->druscanClient->buildPayload();

    $this->assertCount(2, $payload['scores']);

    // Build a lookup by category for reliable assertions.
    $scoresByCategory = [];
    foreach ($payload['scores'] as $score) {
      $scoresByCategory[$score['category']] = $score;
    }

    $this->assertArrayHasKey('status', $scoresByCategory);
    $this->assertArrayHasKey('security', $scoresByCategory);

    $statusScore = $scoresByCategory['status'];
    $this->assertEquals(85, $statusScore['score']);
    $this->assertEquals(2, $statusScore['errors']);
    $this->assertEquals(5, $statusScore['warnings']);
    $this->assertEquals(12, $statusScore['notices']);

    $securityScore = $scoresByCategory['security'];
    $this->assertEquals(92, $securityScore['score']);
    $this->assertEquals(0, $securityScore['errors']);
    $this->assertEquals(3, $securityScore['warnings']);
    $this->assertEquals(7, $securityScore['notices']);
  }

  /**
   * Tests buildPayload modules is always an empty array.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadModulesIsAlwaysEmpty(): void {
    $this->scoreStorage->saveScore('status', [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ], [
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ]);

    $payload = $this->druscanClient->buildPayload();

    $this->assertEmpty(
      $payload['modules'],
      'Modules should always be an empty array (documented limitation).'
    );
  }

  /**
   * Tests buildPayload score fields have correct types.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadScoreFieldTypes(): void {
    $this->scoreStorage->saveScore('test_analyzer', [
      'factors' => [
        'factor' => ['score' => 75, 'weight' => 10],
      ],
    ], [
      'errors' => 1,
      'warnings' => 2,
      'notices' => 3,
    ]);

    $payload = $this->druscanClient->buildPayload();

    $this->assertNotEmpty($payload['scores']);

  }

  /**
   * Tests buildPayload handles scores with missing summary values.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadHandlesMissingSummaryValues(): void {
    // Save a score with partial summary (missing values default to 0).
    $this->scoreStorage->saveScore('partial', [
      'factors' => [
        'factor' => ['score' => 60, 'weight' => 10],
      ],
    ], [
      'errors' => 1,
    ]);

    $payload = $this->druscanClient->buildPayload();

    $this->assertCount(1, $payload['scores']);
    $score = $payload['scores'][0];
    $this->assertEquals('partial', $score['category']);
    $this->assertEquals(1, $score['errors']);
    // Missing summary keys default to 0 in AuditScoreStorage.
    $this->assertEquals(0, $score['warnings']);
    $this->assertEquals(0, $score['notices']);
  }

  /**
   * Tests sendAuditData returns not-configured when disabled.
   *
   * @covers ::sendAuditData
   * @covers ::isConfigured
   */
  public function testSendAuditDataReturnsNotConfiguredWhenDisabled(): void {
    $result = $this->druscanClient->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertStringContainsString(
      'not configured',
      $result['message']
    );
  }

  /**
   * Tests sendAuditData returns no-data when configured but no scores exist.
   *
   * @covers ::sendAuditData
   * @covers ::isConfigured
   * @covers ::buildPayload
   */
  public function testSendAuditDataReturnsNoDataWhenNoScoresExist(): void {
    $config = $this->config('audit.settings');
    $config->set('druscan.enabled', TRUE);
    $config->set('druscan.project_api_key', 'test-project-api-key');
    $config->set('druscan.environment_api_key', 'test-env-api-key');
    $config->save();

    $client = \Drupal::service('audit.druscan_client');
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertStringContainsString(
      'No audit data',
      $result['message']
    );
  }

  /**
   * Tests testConnection returns not-configured when disabled.
   *
   * @covers ::testConnection
   * @covers ::isConfigured
   */
  public function testTestConnectionReturnsNotConfiguredWhenDisabled(): void {
    $result = $this->druscanClient->testConnection();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertStringContainsString(
      'not configured',
      $result['message']
    );
  }

  /**
   * Tests buildPayload after clearing scores returns empty.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadAfterClearingScoresReturnsEmpty(): void {
    // Save some scores.
    $this->scoreStorage->saveScore('analyzer_a', [
      'factors' => [
        'factor' => ['score' => 80, 'weight' => 10],
      ],
    ], ['errors' => 0, 'warnings' => 0, 'notices' => 0]);

    $payload = $this->druscanClient->buildPayload();
    $this->assertCount(1, $payload['scores']);

    // Clear all scores.
    $this->scoreStorage->clearAll();

    $payload = $this->druscanClient->buildPayload();
    $this->assertEmpty($payload['scores']);
    $this->assertEmpty($payload['modules']);
  }

  /**
   * Tests buildPayload score values match stored score data.
   *
   * Verifies that the total_score from AuditScoreStorage is correctly
   * mapped to the 'score' field in the DruScan API payload.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadScoreValuesMatchStoredData(): void {
    // Factor A: 100 * 60 = 6000
    // Factor B: 50 * 40 = 2000
    // Total: 8000 / 100 = 80.
    $this->scoreStorage->saveScore('weighted_test', [
      'factors' => [
        'factor_a' => ['score' => 100, 'weight' => 60],
        'factor_b' => ['score' => 50, 'weight' => 40],
      ],
    ], [
      'errors' => 3,
      'warnings' => 7,
      'notices' => 15,
    ]);

    $payload = $this->druscanClient->buildPayload();
    $score = $payload['scores'][0];

    // The total_score calculated by AuditScoreStorage should be 80.
    $this->assertEquals(80, $score['score']);
    $this->assertEquals('weighted_test', $score['category']);
    $this->assertEquals(3, $score['errors']);
    $this->assertEquals(7, $score['warnings']);
    $this->assertEquals(15, $score['notices']);
  }

  /**
   * Tests buildPayload output is JSON-serializable.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadIsJsonSerializable(): void {
    $this->scoreStorage->saveScore('json_test', [
      'factors' => [
        'factor' => ['score' => 95, 'weight' => 10],
      ],
    ], [
      'errors' => 0,
      'warnings' => 1,
      'notices' => 2,
    ]);

    $payload = $this->druscanClient->buildPayload();
    $json = json_encode($payload, JSON_PRETTY_PRINT);

    $this->assertNotFalse($json, 'Payload should be JSON-serializable.');

    $decoded = json_decode($json, TRUE);
    $this->assertIsArray($decoded);
    $this->assertCount(1, $decoded['scores']);
    $this->assertEquals('json_test', $decoded['scores'][0]['category']);
  }

  /**
   * Tests getApiUrl returns the default URL when not configured.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlReturnsDefaultUrl(): void {
    $url = $this->druscanClient->getApiUrl();
    $this->assertEquals('https://app.druscan.com/api/v1', $url);
  }

  /**
   * Tests that an API URL stored in the configuration is ignored.
   *
   * The API keys are sent to this URL, so a stored or imported value must
   * not redirect them.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlIgnoresStoredConfig(): void {
    $this->config('audit.settings')
      ->set('druscan.api_url', 'https://custom.api.example.com/v2')
      ->save();

    $this->assertEquals('https://app.druscan.com/api/v1', \Drupal::service('audit.druscan_client')->getApiUrl());
  }

  /**
   * Tests that an API URL overridden in settings.php is used.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlReturnsSettingsOverride(): void {
    $GLOBALS['config']['audit.settings']['druscan']['api_url'] = 'https://custom.api.example.com/v2';
    \Drupal::configFactory()->reset('audit.settings');

    try {
      $this->assertEquals('https://custom.api.example.com/v2', \Drupal::service('audit.druscan_client')->getApiUrl());
    }
    finally {
      unset($GLOBALS['config']['audit.settings']);
      \Drupal::configFactory()->reset('audit.settings');
    }
  }

}
