<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\audit\Service\DruscanClient;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for DruscanClient service.
 *
 * Tests isConfigured, buildPayload, sendAuditData, and testConnection
 * with various scenarios using mocked dependencies.
 *
 * @coversDefaultClass \Drupal\audit\Service\DruscanClient
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class DruscanClientTest extends UnitTestCase {

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked HTTP client.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The mocked audit score storage.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditScoreStorage
   */
  protected $scoreStorage;

  /**
   * The mocked logger.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The mocked state service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->httpClient = $this->createMock(ClientInterface::class);
    $this->scoreStorage = $this->createMock(AuditScoreStorage::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->state = $this->createMock(StateInterface::class);
  }

  /**
   * Creates a DruscanClient with the current mocks.
   *
   * @return \Drupal\audit\Service\DruscanClient
   *   The client under test.
   */
  protected function createClient(): DruscanClient {
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    return new DruscanClient(
      $this->configFactory,
      $this->httpClient,
      $this->scoreStorage,
      $this->logger,
      $pluginManager,
      $this->state,
    );
  }

  /**
   * Sets up the config mock with given values.
   *
   * @param bool $enabled
   *   Whether DruScan integration is enabled.
   * @param string $projectApiKey
   *   The project API key.
   * @param string $environmentApiKey
   *   The environment API key.
   */
  protected function setUpConfig(
    bool $enabled = TRUE,
    string $projectApiKey = 'project-api-key-123',
    string $environmentApiKey = 'env-api-key-456',
  ): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(function (string $key) use ($enabled, $projectApiKey, $environmentApiKey): mixed {
        return match ($key) {
          'druscan.enabled' => $enabled,
          'druscan.project_api_key' => $projectApiKey,
          'druscan.environment_api_key' => $environmentApiKey,
          default => NULL,
        };
      });

    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);
  }

  /**
   * Sets up the score storage mock with analyzer data.
   *
   * @param array<string, mixed> $externalApiData
   *   The data returned by getDataForExternalApi().
   */
  protected function setUpScoreStorage(array $externalApiData): void {
    $this->scoreStorage->method('getDataForExternalApi')
      ->willReturn($externalApiData);
  }

  /**
   * Returns sample external API data with two analyzers.
   *
   * @return array<string, mixed>
   *   The sample data.
   */
  protected function getSampleExternalApiData(): array {
    return [
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [
        'status' => [
          'timestamp' => 1700000000,
          'total_score' => 85,
          'factors' => [
            'php' => ['score' => 100, 'weight' => 50],
          ],
          'errors' => 2,
          'warnings' => 5,
          'notices' => 12,
        ],
        'security' => [
          'timestamp' => 1700000000,
          'total_score' => 92,
          'factors' => [
            'updates' => ['score' => 90, 'weight' => 60],
          ],
          'errors' => 0,
          'warnings' => 3,
          'notices' => 7,
        ],
      ],
    ];
  }

  /**
   * Tests isConfigured returns FALSE when disabled.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenDisabled(): void {
    $this->setUpConfig(enabled: FALSE);
    $client = $this->createClient();

    $this->assertFalse($client->isConfigured());
  }

  /**
   * Tests isConfigured returns FALSE when enabled but project token missing.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenProjectApiKeyMissing(): void {
    $this->setUpConfig(enabled: TRUE, projectApiKey: '');
    $client = $this->createClient();

    $this->assertFalse($client->isConfigured());
  }

  /**
   * Tests isConfigured returns FALSE when environment token missing.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenEnvironmentApiKeyMissing(): void {
    $this->setUpConfig(enabled: TRUE, environmentApiKey: '');
    $client = $this->createClient();

    $this->assertFalse($client->isConfigured());
  }

  /**
   * Tests isConfigured returns TRUE when fully configured.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsTrueWhenFullyConfigured(): void {
    $this->setUpConfig(enabled: TRUE);
    $client = $this->createClient();

    $this->assertTrue($client->isConfigured());
  }

  /**
   * Tests buildPayload transforms analyzer scores correctly.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadTransformsAnalyzerScores(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage($this->getSampleExternalApiData());
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertArrayHasKey('scores', $payload);
    $this->assertArrayHasKey('modules', $payload);
    $this->assertCount(2, $payload['scores']);

    // Verify first analyzer (status).
    $this->assertEquals('status', $payload['scores'][0]['category']);
    $this->assertEquals(85, $payload['scores'][0]['score']);
    $this->assertEquals(2, $payload['scores'][0]['errors']);
    $this->assertEquals(5, $payload['scores'][0]['warnings']);
    $this->assertEquals(12, $payload['scores'][0]['notices']);

    // Verify second analyzer (security).
    $this->assertEquals('security', $payload['scores'][1]['category']);
    $this->assertEquals(92, $payload['scores'][1]['score']);
    $this->assertEquals(0, $payload['scores'][1]['errors']);
    $this->assertEquals(3, $payload['scores'][1]['warnings']);
    $this->assertEquals(7, $payload['scores'][1]['notices']);
  }

  /**
   * Tests buildPayload returns empty scores when no audit data exists.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadReturnsEmptyScoresWhenNoData(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [],
    ]);
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertEmpty($payload['scores']);
    $this->assertEmpty($payload['modules']);
  }

  /**
   * Tests buildPayload modules is always empty array.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadModulesAlwaysEmptyArray(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage($this->getSampleExternalApiData());
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertEmpty($payload['modules']);
  }

  /**
   * Tests buildPayload handles missing analyzer keys gracefully.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadHandlesMissingAnalyzerKeys(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [
        'minimal' => [
          'timestamp' => 1700000000,
          // Missing total_score, errors, warnings, notices.
        ],
      ],
    ]);
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertCount(1, $payload['scores']);
    $this->assertEquals('minimal', $payload['scores'][0]['category']);
    $this->assertEquals(0, $payload['scores'][0]['score']);
    $this->assertEquals(0, $payload['scores'][0]['errors']);
    $this->assertEquals(0, $payload['scores'][0]['warnings']);
    $this->assertEquals(0, $payload['scores'][0]['notices']);
  }

  /**
   * Tests buildPayload handles missing analyzers key in external data.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadHandlesMissingAnalyzersKey(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
    ]);
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertEmpty($payload['scores']);
    $this->assertEmpty($payload['modules']);
  }

  /**
   * Tests sendAuditData returns not-configured when disabled.
   *
   * @covers ::sendAuditData
   */
  public function testSendAuditDataReturnsNotConfiguredWhenDisabled(): void {
    $this->setUpConfig(enabled: FALSE);
    $client = $this->createClient();

    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertEquals('DruScan integration not configured', $result['message']);
  }

  /**
   * Tests sendAuditData returns no-data when no scores exist.
   *
   * @covers ::sendAuditData
   */
  public function testSendAuditDataReturnsNoDataWhenScoresEmpty(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [],
    ]);
    $client = $this->createClient();

    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertEquals('No audit data available to send', $result['message']);
  }

  /**
   * Tests sendAuditData makes correct HTTP request and handles 200.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleSuccess
   */
  public function testSendAuditDataHandles200Response(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(200, [], '{"status":"ok"}');
    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://app.druscan.com/api/v1/report',
        $this->callback(function (array $options): bool {
          $this->assertEquals('application/json', $options['headers']['Content-Type']);
          $this->assertEquals('project-api-key-123', $options['headers']['X-Project-Api-Key']);
          $this->assertEquals('env-api-key-456', $options['headers']['X-Environment-Api-Key']);
          $this->assertEquals(30, $options['timeout']);
          $this->assertFalse($options['http_errors']);
          // TLS verification must stay on, as set by core's http_client.
          $this->assertArrayNotHasKey('verify', $options);
          $this->assertArrayHasKey('json', $options);
          $this->assertArrayHasKey('scores', $options['json']);
          $this->assertCount(2, $options['json']['scores']);
          return TRUE;
        }),
      )
      ->willReturn($response);

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertTrue($result['success']);
    $this->assertEquals(200, $result['status_code']);
    $this->assertEquals('Data submitted successfully', $result['message']);
  }

  /**
   * Tests sendAuditData handles 401 authentication error.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleAuthError
   */
  public function testSendAuditDataHandles401Response(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(401, [], '{"error":"Unauthorized"}');
    $this->httpClient->method('request')->willReturn($response);

    $this->logger->expects($this->once())
      ->method('error')
      ->with('DruScan API authentication failed (401). Check project and environment API keys.');

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(401, $result['status_code']);
    $this->assertStringContainsString('Authentication failed', $result['message']);
  }

  /**
   * Tests sendAuditData handles 429 rate limit response.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleRateLimit
   */
  public function testSendAuditDataHandles429Response(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(429, [], '{"error":"Rate limited","interval":"24 hours"}');
    $this->httpClient->method('request')->willReturn($response);

    $this->logger->expects($this->once())
      ->method('warning');

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(429, $result['status_code']);
    $this->assertStringContainsString('Rate limited', $result['message']);
    $this->assertStringContainsString('24 hours', $result['message']);
  }

  /**
   * Tests sendAuditData handles 429 response with unknown interval.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleRateLimit
   */
  public function testSendAuditDataHandles429WithUnknownInterval(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(429, [], '{"error":"Rate limited"}');
    $this->httpClient->method('request')->willReturn($response);

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(429, $result['status_code']);
    $this->assertStringContainsString('unknown', $result['message']);
  }

  /**
   * Tests sendAuditData handles other HTTP error responses.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleOtherError
   */
  public function testSendAuditDataHandles500Response(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(500, [], 'Internal Server Error');
    $this->httpClient->method('request')->willReturn($response);

    $this->logger->expects($this->once())
      ->method('error');

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(500, $result['status_code']);
    $this->assertStringContainsString('HTTP 500', $result['message']);
    $this->assertStringContainsString('Internal Server Error', $result['message']);
  }

  /**
   * Tests sendAuditData handles Guzzle connection exceptions.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   */
  public function testSendAuditDataHandlesConnectionException(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $request = new Request('POST', 'https://druscan.example.com/api/v1/report');
    $exception = new ConnectException(
      'Connection refused',
      $request,
    );
    $this->httpClient->method('request')->willThrowException($exception);

    $this->logger->expects($this->once())
      ->method('error')
      ->with(
        'DruScan API connection error: @message',
        $this->callback(function (array $context): bool {
          return str_contains($context['@message'], 'Connection refused');
        }),
      );

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertStringContainsString('Could not connect to DruScan API', $result['message']);
    $this->assertStringContainsString('https://app.druscan.com/api/v1/report', $result['message']);
  }

  /**
   * Tests testConnection returns not-configured when disabled.
   *
   * @covers ::testConnection
   */
  public function testTestConnectionReturnsNotConfiguredWhenDisabled(): void {
    $this->setUpConfig(enabled: FALSE);
    $client = $this->createClient();

    $result = $client->testConnection();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertEquals('DruScan integration not configured', $result['message']);
  }

  /**
   * Tests testConnection uses minimal payload when no scores available.
   *
   * @covers ::testConnection
   */
  public function testTestConnectionUsesMinimalPayloadWhenNoScores(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [],
    ]);

    $response = new Response(200, [], '{"status":"ok"}');
    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://app.druscan.com/api/v1/report',
        $this->callback(function (array $options): bool {
          $payload = $options['json'];
          $this->assertCount(1, $payload['scores']);
          $this->assertEquals('connectivity_test', $payload['scores'][0]['category']);
          $this->assertEquals(0, $payload['scores'][0]['score']);
          $this->assertEquals(0, $payload['scores'][0]['errors']);
          $this->assertEquals(0, $payload['scores'][0]['warnings']);
          $this->assertEquals(0, $payload['scores'][0]['notices']);
          return TRUE;
        }),
      )
      ->willReturn($response);

    $client = $this->createClient();
    $result = $client->testConnection();

    $this->assertTrue($result['success']);
    $this->assertEquals(200, $result['status_code']);
  }

  /**
   * Tests testConnection uses real payload when scores exist.
   *
   * @covers ::testConnection
   */
  public function testTestConnectionUsesRealPayloadWhenScoresExist(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(200, [], '{"status":"ok"}');
    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://app.druscan.com/api/v1/report',
        $this->callback(function (array $options): bool {
          $payload = $options['json'];
          // Should use real scores, not minimal payload.
          $this->assertCount(2, $payload['scores']);
          $this->assertEquals('status', $payload['scores'][0]['category']);
          $this->assertEquals('security', $payload['scores'][1]['category']);
          return TRUE;
        }),
      )
      ->willReturn($response);

    $client = $this->createClient();
    $result = $client->testConnection();

    $this->assertTrue($result['success']);
    $this->assertEquals(200, $result['status_code']);
  }

  /**
   * Tests testConnection handles 401 error.
   *
   * @covers ::testConnection
   * @covers ::doRequest
   */
  public function testTestConnectionHandles401(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(401, [], '{"error":"Unauthorized"}');
    $this->httpClient->method('request')->willReturn($response);

    $client = $this->createClient();
    $result = $client->testConnection();

    $this->assertFalse($result['success']);
    $this->assertEquals(401, $result['status_code']);
    $this->assertStringContainsString('Authentication failed', $result['message']);
  }

  /**
   * Tests testConnection handles connection exception.
   *
   * @covers ::testConnection
   * @covers ::doRequest
   */
  public function testTestConnectionHandlesConnectionException(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $request = new Request('POST', 'https://druscan.example.com/api/v1/report');
    $exception = new ConnectException('DNS resolution failed', $request);
    $this->httpClient->method('request')->willThrowException($exception);

    $client = $this->createClient();
    $result = $client->testConnection();

    $this->assertFalse($result['success']);
    $this->assertEquals(0, $result['status_code']);
    $this->assertStringContainsString('Could not connect', $result['message']);
  }

  /**
   * Tests sendAuditData handles 400 bad request response.
   *
   * @covers ::sendAuditData
   * @covers ::doRequest
   * @covers ::handleOtherError
   */
  public function testSendAuditDataHandles400Response(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(400, [], '{"error":"Invalid payload"}');
    $this->httpClient->method('request')->willReturn($response);

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(400, $result['status_code']);
    $this->assertStringContainsString('HTTP 400', $result['message']);
  }

  /**
   * Tests buildPayload casts category to string.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadCastsCategoryToString(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [
        'status' => [
          'timestamp' => 1700000000,
          'total_score' => 85,
          'errors' => 0,
          'warnings' => 0,
          'notices' => 0,
        ],
      ],
    ]);
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $this->assertEquals('status', $payload['scores'][0]['category']);
  }

  /**
   * Tests buildPayload casts score values to integers.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadCastsValuesToIntegers(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'site_uuid' => 'test-uuid',
      'collected_at' => 1700000000,
      'analyzers' => [
        'test' => [
          'timestamp' => 1700000000,
          'total_score' => '75',
          'errors' => '2',
          'warnings' => '3',
          'notices' => '1',
        ],
      ],
    ]);
    $client = $this->createClient();

    $payload = $client->buildPayload();

    $score = $payload['scores'][0];
    $this->assertEquals(75, $score['score']);
    $this->assertEquals(2, $score['errors']);
    $this->assertEquals(3, $score['warnings']);
    $this->assertEquals(1, $score['notices']);
  }

  /**
   * Tests sendAuditData result array always has required keys.
   *
   * @covers ::sendAuditData
   */
  public function testSendAuditDataResultHasRequiredKeys(): void {
    $this->setUpConfig(enabled: FALSE);
    $client = $this->createClient();

    $result = $client->sendAuditData();

    $this->assertArrayHasKey('success', $result);
    $this->assertArrayHasKey('status_code', $result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests testConnection result array always has required keys.
   *
   * @covers ::testConnection
   */
  public function testTestConnectionResultHasRequiredKeys(): void {
    $this->setUpConfig(enabled: FALSE);
    $client = $this->createClient();

    $result = $client->testConnection();

    $this->assertArrayHasKey('success', $result);
    $this->assertArrayHasKey('status_code', $result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests sendAuditData handles 429 with non-JSON body.
   *
   * @covers ::sendAuditData
   * @covers ::handleRateLimit
   */
  public function testSendAuditDataHandles429WithNonJsonBody(): void {
    $this->setUpConfig(enabled: TRUE);
    $this->setUpScoreStorage($this->getSampleExternalApiData());

    $response = new Response(429, [], 'Rate limited - not JSON');
    $this->httpClient->method('request')->willReturn($response);

    $client = $this->createClient();
    $result = $client->sendAuditData();

    $this->assertFalse($result['success']);
    $this->assertEquals(429, $result['status_code']);
    $this->assertStringContainsString('unknown', $result['message']);
  }

  /**
   * Tests isConfigured returns FALSE when all tokens are empty.
   *
   * @covers ::isConfigured
   */
  public function testIsConfiguredReturnsFalseWhenAllEmpty(): void {
    $this->setUpConfig(enabled: TRUE, projectApiKey: '', environmentApiKey: '');
    $client = $this->createClient();

    $this->assertFalse($client->isConfigured());
  }

  /**
   * Tests getApiUrl returns default when config is not set.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlReturnsDefaultWhenNotConfigured(): void {
    $this->setUpConfig();
    $client = $this->createClient();

    $this->assertEquals('https://app.druscan.com/api/v1', $client->getApiUrl());
  }

  /**
   * Tests getApiUrl returns override URL when druscan.api_url is configured.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlReturnsOverrideWhenConfigured(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(function (string $key): mixed {
        return match ($key) {
          'druscan.enabled' => TRUE,
          'druscan.api_url' => 'https://custom.druscan.io/api/v2',
          'druscan.project_api_key' => 'project-key',
          'druscan.environment_api_key' => 'env-key',
          default => NULL,
        };
      });
    $config->method('hasOverrides')
      ->willReturnCallback(fn (string $key): bool => $key === 'druscan.api_url');

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->configFactory->method('get')
      ->with('audit.settings')
      ->willReturn($config);

    $client = $this->createClient();

    $this->assertEquals('https://custom.druscan.io/api/v2', $client->getApiUrl());
  }

  /**
   * Tests that an API URL stored in the configuration is ignored.
   *
   * The API keys are sent to this URL, so only a settings.php override may
   * change it, never stored or imported configuration.
   *
   * @covers ::getApiUrl
   */
  public function testGetApiUrlIgnoresStoredUrl(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn (string $key): mixed => $key === 'druscan.api_url' ? 'https://attacker.example' : NULL);
    $config->method('hasOverrides')->willReturn(FALSE);

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);

    $this->assertEquals('https://app.druscan.com/api/v1', $this->createClient()->getApiUrl());
  }

  /**
   * Tests that an HTML error page is not copied into the logs or messages.
   *
   * A router or proxy answering instead of the API returns a whole HTML page,
   * which can be large and hold third-party content.
   *
   * @covers ::handleOtherError
   * @covers ::errorExcerpt
   */
  public function testHandleOtherErrorOmitsHtmlBody(): void {
    $this->setUpConfig();
    $this->logger->expects($this->once())
      ->method('error')
      ->with($this->anything(), $this->callback(fn (array $context): bool => !str_contains($context['@body'], '<html>') && $context['@url'] === 'https://api.example/report'));

    $client = $this->createClient();
    $result = (new \ReflectionMethod($client, 'handleOtherError'))->invoke($client, 404, str_repeat('<html>error page</html>', 500), 'https://api.example/report');

    $this->assertStringNotContainsString('<html>', $result['message']);
    $this->assertStringContainsString('non-JSON response', $result['message']);
  }

  /**
   * Tests that a long JSON error response is truncated.
   *
   * @covers ::errorExcerpt
   */
  public function testErrorExcerptTruncatesJson(): void {
    $body = json_encode(['error' => str_repeat('x', 2000)]);

    $excerpt = DruscanClient::errorExcerpt((string) $body);

    $this->assertStringStartsWith('{"error":"xxx', $excerpt);
    $this->assertLessThanOrEqual(DruscanClient::ERROR_BODY_LENGTH, mb_strlen($excerpt));
  }

  /**
   * Creates a client whose plugin manager serves an updates analyzer.
   *
   * @param array<string, mixed> $analysis
   *   The array the updates analyzer returns from analyze().
   *
   * @return \Drupal\audit\Service\DruscanClient
   *   The client under test.
   */
  protected function createClientWithUpdates(array $analysis): DruscanClient {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('analyze')->willReturn($analysis);
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')->willReturn(['updates' => ['id' => 'updates']]);
    $pluginManager->method('createInstance')->with('updates')->willReturn($analyzer);
    return new DruscanClient(
      $this->configFactory,
      $this->httpClient,
      $this->scoreStorage,
      $this->logger,
      $pluginManager,
      $this->state,
    );
  }

  /**
   * Tests extractModuleData maps security and regular update items.
   *
   * @covers ::extractModuleData
   */
  public function testExtractModuleDataMapsUpdateItems(): void {
    $views_security = [
      'name' => 'views_x',
      'current_version' => '1.0.0',
      'recommended_version' => '1.0.1',
    ];
    $views_regular = ['recommended_version' => '2.0.0'] + $views_security;
    $pathauto = [
      'name' => 'pathauto',
      'current_version' => '1.2.0',
      'recommended_version' => '1.3.0',
    ];
    $client = $this->createClientWithUpdates([
      '_files' => [
        'security' => [
          'results' => [
            ['code' => 'SECURITY_UPDATE', 'details' => $views_security],
            ['code' => 'SECURITY_UPDATE', 'details' => ['name' => 'bare']],
            ['code' => 'OTHER_CODE', 'details' => ['name' => 'ignored_code']],
            ['code' => 'SECURITY_UPDATE', 'details' => ['name' => '']],
          ],
        ],
        'regular' => [
          'results' => [
            ['code' => 'UPDATE_AVAILABLE', 'details' => $views_regular],
            ['code' => 'UPDATE_AVAILABLE', 'details' => $pathauto],
            ['code' => 'SECURITY_UPDATE', 'details' => ['name' => 'wrong_section']],
          ],
        ],
      ],
    ]);

    $modules = (new \ReflectionMethod($client, 'extractModuleData'))->invoke($client);

    $this->assertSame([
      [
        'name' => 'views_x',
        'current_version' => '1.0.0',
        'recommended_version' => '1.0.1',
        'has_security_update' => TRUE,
        'needs_update' => TRUE,
      ],
      [
        'name' => 'bare',
        'current_version' => 'unknown',
        'recommended_version' => NULL,
        'has_security_update' => TRUE,
        'needs_update' => TRUE,
      ],
      [
        'name' => 'pathauto',
        'current_version' => '1.2.0',
        'recommended_version' => '1.3.0',
        'has_security_update' => FALSE,
        'needs_update' => TRUE,
      ],
    ], $modules);
  }

  /**
   * Tests extractModuleData returns an empty list when analyze() throws.
   *
   * @covers ::extractModuleData
   */
  public function testExtractModuleDataReturnsEmptyOnException(): void {
    $analyzer = $this->createMock(AuditAnalyzerInterface::class);
    $analyzer->method('analyze')->willThrowException(new \RuntimeException('boom'));
    $pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $pluginManager->method('getDefinitions')->willReturn(['updates' => []]);
    $pluginManager->method('createInstance')->willReturn($analyzer);
    $client = new DruscanClient($this->configFactory, $this->httpClient, $this->scoreStorage, $this->logger, $pluginManager, $this->state);

    $this->assertSame([], (new \ReflectionMethod($client, 'extractModuleData'))->invoke($client));
  }

  /**
   * Tests buildPayload score entries carry a literal factors list.
   *
   * @covers ::buildPayload
   */
  public function testBuildPayloadScoreFactors(): void {
    $this->setUpConfig();
    $this->setUpScoreStorage([
      'analyzers' => [
        'status' => [
          'total_score' => 80,
          'factors' => [
            'php' => ['score' => '95', 'label' => 'PHP version', 'description' => 'Supported'],
            'db' => ['score' => 60],
          ],
        ],
        'plain' => ['total_score' => 10, 'factors' => []],
      ],
    ]);

    $payload = $this->createClient()->buildPayload();

    $this->assertArrayHasKey('factors', $payload['scores'][0]);
    $this->assertSame([
      ['key' => 'php', 'score' => 95, 'label' => 'PHP version', 'description' => 'Supported'],
      ['key' => 'db', 'score' => 60, 'label' => 'db', 'description' => ''],
    ], $payload['scores'][0]['factors']);
    $this->assertArrayNotHasKey('factors', $payload['scores'][1]);
  }

}
