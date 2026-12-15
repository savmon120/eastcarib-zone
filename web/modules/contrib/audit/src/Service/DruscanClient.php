<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Component\Utility\Unicode;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Service for communicating with the DruScan API.
 *
 * Handles building payloads from audit score data, sending audit results
 * to the DruScan API, and testing connectivity.
 */
class DruscanClient implements DruscanClientInterface {

  /**
   * The default DruScan API base URL.
   */
  protected const DEFAULT_API_URL = 'https://app.druscan.com/api/v1';

  /**
   * Maximum length of an API error response kept in logs and messages.
   */
  public const ERROR_BODY_LENGTH = 500;

  /**
   * State key for the next allowed sync timestamp.
   */
  protected const STATE_NEXT_ALLOWED = 'audit.druscan_next_allowed';

  /**
   * State key for the plan interval label.
   */
  protected const STATE_PLAN_INTERVAL = 'audit.druscan_plan_interval';

  /**
   * State key for the retry_after value in seconds.
   */
  protected const STATE_RETRY_AFTER = 'audit.druscan_retry_after';

  /**
   * State key for the last successful sync timestamp.
   */
  protected const STATE_LAST_SYNCED_AT = 'audit.druscan_last_synced_at';

  /**
   * Constructs a DruscanClient.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The audit score storage service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The audit analyzer plugin manager.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly ClientInterface $httpClient,
    protected readonly AuditScoreStorage $scoreStorage,
    protected readonly LoggerInterface $logger,
    protected readonly AuditAnalyzerPluginManager $pluginManager,
    protected readonly StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isConfigured(): bool {
    $config = $this->configFactory->get('audit.settings');

    return (bool) $config->get('druscan.enabled')
      && !empty($config->get('druscan.project_api_key'))
      && !empty($config->get('druscan.environment_api_key'));
  }

  /**
   * {@inheritdoc}
   */
  public function getApiUrl(): string {
    $config = $this->configFactory->get('audit.settings');
    // The API keys are sent to this URL, so it is only taken from an
    // override in settings.php, never from stored or imported configuration.
    $override = $config->hasOverrides('druscan.api_url') ? $config->get('druscan.api_url') : NULL;

    return !empty($override) ? (string) $override : self::DEFAULT_API_URL;
  }

  /**
   * {@inheritdoc}
   */
  public function buildPayload(): array {
    $data = $this->scoreStorage->getDataForExternalApi();
    $analyzers = $data['analyzers'] ?? [];

    $scores = [];
    foreach ($analyzers as $analyzerId => $analyzerData) {
      $scores[] = $this->buildScoreItem((string) $analyzerId, $analyzerData);
    }

    // Include the pre-calculated project score (weighted average) so the
    // receiving DruScan app displays exactly the same overall score as the
    // audit page. The receiver should store this value as-is rather than
    // recalculating from individual category scores.
    $projectScoreData = $this->scoreStorage->getProjectScore();
    $projectScore = $projectScoreData !== NULL ? (int) $projectScoreData['score'] : NULL;

    // Use the project score timestamp as the authoritative "collected at"
    // time. This is when the scores were actually calculated, which may
    // differ from the current time if the DruScan sync queue runs later.
    // This gives the receiver accurate date traceability.
    $collectedAt = $projectScoreData['timestamp'] ?? $data['collected_at'] ?? time();

    // Extract module data from the updates analyzer.
    $modules = $this->extractModuleData();

    // Extract system status data (Drupal/PHP/DB versions) from the status
    // analyzer. This populates the druscan_status table on the receiving end.
    $status = $this->extractStatusData();

    $payload = [
      'collected_at' => (int) $collectedAt,
      'scores' => $scores,
      'modules' => $modules,
    ];

    if (!empty($status)) {
      $payload['status'] = $status;
    }

    if ($projectScore !== NULL) {
      $payload['project_score'] = $projectScore;
    }

    return $payload;
  }

  /**
   * Builds the payload score entry of one analyzer.
   *
   * @param string $analyzerId
   *   The analyzer plugin ID.
   * @param array<string, mixed> $analyzerData
   *   The stored score data of the analyzer.
   *
   * @return array{category: string, score: int, errors: int, warnings: int, notices: int}
   *   The score entry, with factor sub-scores when available.
   */
  private function buildScoreItem(string $analyzerId, array $analyzerData): array {
    $scoreItem = [
      'category' => $analyzerId,
      'score' => (int) ($analyzerData['total_score'] ?? 0),
      'errors' => (int) ($analyzerData['errors'] ?? 0),
      'warnings' => (int) ($analyzerData['warnings'] ?? 0),
      'notices' => (int) ($analyzerData['notices'] ?? 0),
    ];

    $factors = $analyzerData['factors'] ?? [];
    if (!empty($factors)) {
      $scoreItem['factors'] = [];
      foreach ($factors as $factorKey => $factor) {
        $scoreItem['factors'][] = [
          'key' => (string) $factorKey,
          'score' => (int) ($factor['score'] ?? 0),
          'label' => (string) ($factor['label'] ?? $factorKey),
          'description' => (string) ($factor['description'] ?? ''),
        ];
      }
    }

    return $scoreItem;
  }

  /**
   * Extracts module update data from the updates analyzer.
   *
   * Runs the updates analyzer (without saving scores) to collect all
   * module/theme update data, then transforms it into the flat array
   * format expected by the DruScan API.
   *
   * @return array<int, array{name: string, current_version: string, recommended_version: string|null, has_security_update: bool, needs_update: bool}>
   *   Array of module update data.
   */
  protected function extractModuleData(): array {
    try {
      $definitions = $this->pluginManager->getDefinitions();
      if (!isset($definitions['updates'])) {
        return [];
      }

      /** @var \Drupal\audit\AuditAnalyzerInterface $analyzer */
      $analyzer = $this->pluginManager->createInstance('updates');
      $results = $analyzer->analyze();

      $files = $results['_files'] ?? [];

      $modules = [];
      /** @var array<string, bool> $seen */
      $seen = [];

      $this->collectUpdateItems($modules, $seen, $files['security']['results'] ?? [], 'SECURITY_UPDATE', TRUE);
      $this->collectUpdateItems($modules, $seen, $files['regular']['results'] ?? [], 'UPDATE_AVAILABLE', FALSE);

      // Also collect all installed modules/themes that are up to date.
      // This gives the DruScan API a complete inventory.
      $this->addUpToDateModules($modules, $seen);

      return $modules;
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to extract module data for DruScan payload: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Appends the update items of one result section to the module list.
   *
   * Items with another code, an empty name or an already seen name are
   * skipped.
   *
   * @param array<int, array{name: string, current_version: string, recommended_version: string|null, has_security_update: bool, needs_update: bool}> $modules
   *   The module list to append to (modified by reference).
   * @param array<string, bool> $seen
   *   Names already collected (modified by reference).
   * @param array<int, array<string, mixed>> $items
   *   The result items of the updates analyzer section.
   * @param string $expected_code
   *   The result code an item must have to be collected.
   * @param bool $has_security_update
   *   Whether the collected items are security updates.
   */
  private function collectUpdateItems(array &$modules, array &$seen, array $items, string $expected_code, bool $has_security_update): void {
    foreach ($items as $item) {
      if (($item['code'] ?? '') !== $expected_code) {
        continue;
      }
      $details = $item['details'] ?? [];
      $name = (string) ($details['name'] ?? '');
      if ($name === '' || isset($seen[$name])) {
        continue;
      }
      $seen[$name] = TRUE;
      $modules[] = [
        'name' => $name,
        'current_version' => (string) ($details['current_version'] ?? 'unknown'),
        'recommended_version' => !empty($details['recommended_version']) ? (string) $details['recommended_version'] : NULL,
        'has_security_update' => $has_security_update,
        'needs_update' => TRUE,
      ];
    }
  }

  /**
   * Extracts current system status data for the DruScan API payload.
   *
   * Instantiates the status analyzer and calls its lightweight
   * collectSystemInfo() method to get fresh Drupal, PHP, database,
   * and web server version data. This does NOT run a full analysis
   * (no PHP config checks, no DB variable queries, no score
   * calculations), keeping it fast for every payload build.
   *
   * @return array{drupal_version: string, php_version: string, webserver: string, database: string}|array{}
   *   The status data, or an empty array if the status analyzer is unavailable.
   */
  protected function extractStatusData(): array {
    try {
      $definitions = $this->pluginManager->getDefinitions();
      if (!isset($definitions['status'])) {
        return [];
      }

      /** @var \Drupal\audit_status\Plugin\AuditAnalyzer\StatusAnalyzer $analyzer */
      $analyzer = $this->pluginManager->createInstance('status');
      $systemInfo = $analyzer->collectSystemInfo();

      $drupalVersion = (string) ($systemInfo['drupal']['version'] ?? '');
      $phpVersion = (string) ($systemInfo['php']['version'] ?? '');
      $webserver = (string) ($systemInfo['server']['software'] ?? 'unknown');
      $dbDriver = (string) ($systemInfo['database']['driver'] ?? '');
      $dbVersion = (string) ($systemInfo['database']['version'] ?? '');
      $database = trim($dbDriver . ' ' . $dbVersion);

      if ($drupalVersion === '' || $phpVersion === '') {
        return [];
      }

      return [
        'drupal_version' => $drupalVersion,
        'php_version' => $phpVersion,
        'webserver' => $webserver !== '' ? $webserver : 'unknown',
        'database' => $database !== '' ? $database : 'unknown',
      ];
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to extract status data for DruScan payload: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Adds up-to-date modules/themes to the module list.
   *
   * Queries the update module's project data to find modules that are
   * current (no updates available) and adds them to the inventory.
   *
   * @param array<int, array{name: string, current_version: string, recommended_version: string|null, has_security_update: bool, needs_update: bool}> &$modules
   *   The modules array to add to (modified by reference).
   * @param array<string, bool> $seen
   *   Tracking array for already-processed module names.
   */
  protected function addUpToDateModules(array &$modules, array $seen): void {
    try {
      $definitions = $this->pluginManager->getDefinitions();
      if (!isset($definitions['updates'])) {
        return;
      }

      $analyzer = $this->pluginManager->createInstance('updates');
      // The updates analyzer lives in a submodule, so the method is checked
      // instead of depending on its class.
      $project_data = method_exists($analyzer, 'getProjectData') ? $analyzer->getProjectData() : NULL;

      if (!is_array($project_data)) {
        return;
      }

      foreach ($project_data as $project_name => $project) {
        $project_name = (string) $project_name;
        if (isset($seen[$project_name])) {
          continue;
        }
        $seen[$project_name] = TRUE;

        $existing_version = $project['existing_version'] ?? NULL;

        if ($existing_version === NULL) {
          continue;
        }

        $modules[] = [
          'name' => $project_name,
          'current_version' => (string) $existing_version,
          'recommended_version' => NULL,
          'has_security_update' => FALSE,
          'needs_update' => FALSE,
        ];
      }
    }
    catch (\Exception $e) {
      // Non-critical: we already have the update items.
      $this->logger->warning('Could not collect up-to-date module data: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isSyncAllowed(): bool {
    $nextAllowed = $this->state->get(self::STATE_NEXT_ALLOWED, 0);

    return time() >= (int) $nextAllowed;
  }

  /**
   * {@inheritdoc}
   */
  public function updateRateLimitState(int $nextAllowed, string $interval, int $retryAfter): void {
    $this->saveRateLimitState($nextAllowed, $interval, $retryAfter);
  }

  /**
   * {@inheritdoc}
   */
  public function getRetryAfter(): int {
    return (int) $this->state->get(self::STATE_RETRY_AFTER, 86400);
  }

  /**
   * {@inheritdoc}
   */
  public function hasNewDataToSync(): bool {
    $lastRecalculated = $this->scoreStorage->getLastCalculatedAt();
    if ($lastRecalculated === 0) {
      return FALSE;
    }

    $lastSynced = (int) $this->state->get(self::STATE_LAST_SYNCED_AT, 0);

    return $lastRecalculated > $lastSynced;
  }

  /**
   * Saves rate limit state from the API response.
   *
   * @param int $nextAllowed
   *   The Unix timestamp when the next sync is allowed.
   * @param string $interval
   *   The human-readable plan interval label.
   * @param int $retryAfter
   *   The retry_after value in seconds.
   */
  protected function saveRateLimitState(int $nextAllowed, string $interval, int $retryAfter): void {
    $this->state->setMultiple([
      self::STATE_NEXT_ALLOWED => $nextAllowed,
      self::STATE_PLAN_INTERVAL => $interval,
      self::STATE_RETRY_AFTER => $retryAfter,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function sendAuditData(): array {
    if (!$this->isConfigured()) {
      return [
        'success' => FALSE,
        'status_code' => 0,
        'message' => 'DruScan integration not configured',
      ];
    }

    $payload = $this->buildPayload();
    if (empty($payload['scores'])) {
      return [
        'success' => FALSE,
        'status_code' => 0,
        'message' => 'No audit data available to send',
      ];
    }

    return $this->doRequest($payload);
  }

  /**
   * {@inheritdoc}
   */
  public function testConnection(): array {
    if (!$this->isConfigured()) {
      return [
        'success' => FALSE,
        'status_code' => 0,
        'message' => 'DruScan integration not configured',
      ];
    }

    $payload = $this->buildPayload();
    if (empty($payload['scores'])) {
      $payload = [
        'scores' => [
          [
            'category' => 'connectivity_test',
            'score' => 0,
            'errors' => 0,
            'warnings' => 0,
            'notices' => 0,
          ],
        ],
      ];
    }

    return $this->doRequest($payload);
  }

  /**
   * Performs the HTTP request to the DruScan API.
   *
   * @param array<string, mixed> $payload
   *   The JSON payload to send.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result of the API call.
   */
  protected function doRequest(array $payload): array {
    $config = $this->configFactory->get('audit.settings');
    $baseUrl = rtrim($this->getApiUrl(), '/');
    $apiUrl = $baseUrl . '/report';
    $projectApiKey = (string) $config->get('druscan.project_api_key');
    $environmentApiKey = (string) $config->get('druscan.environment_api_key');

    $headers = [
      'Content-Type' => 'application/json',
      'X-Project-Api-Key' => $projectApiKey,
      'X-Environment-Api-Key' => $environmentApiKey,
    ];

    // When the API URL uses HTTPS, include X-Forwarded-Proto header.
    // This is needed for reverse proxy environments (DDEV, cloud hosting)
    // where SSL is terminated at the proxy and the request reaches the
    // PHP container over HTTP.
    $scheme = parse_url($apiUrl, PHP_URL_SCHEME);
    if ($scheme === 'https') {
      $headers['X-Forwarded-Proto'] = 'https';
    }

    try {
      $response = $this->httpClient->request('POST', $apiUrl, [
        'headers' => $headers,
        'json' => $payload,
        'timeout' => 30,
        'http_errors' => FALSE,
      ]);

      $statusCode = $response->getStatusCode();
      $body = (string) $response->getBody();

      return match (TRUE) {
        $statusCode === 200 => $this->handleSuccess($statusCode, $body),
        $statusCode === 401 => $this->handleAuthError($statusCode),
        $statusCode === 429 => $this->handleRateLimit($statusCode, $body),
        default => $this->handleOtherError($statusCode, $body, $apiUrl),
      };
    }
    catch (GuzzleException $e) {
      $this->logger->error('DruScan API connection error: @message', [
        '@message' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'status_code' => 0,
        'message' => 'Could not connect to DruScan API at ' . $apiUrl . '. Error: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Handles a successful (200) response.
   *
   * @param int $statusCode
   *   The HTTP status code.
   * @param string $body
   *   The response body.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result array.
   */
  protected function handleSuccess(int $statusCode, string $body): array {
    $decoded = json_decode($body, TRUE);
    $nextAllowed = isset($decoded['next_allowed']) ? (int) $decoded['next_allowed'] : 0;
    $retryAfter = isset($decoded['retry_after']) ? (int) $decoded['retry_after'] : 0;
    $interval = $decoded['interval'] ?? '';

    // Record the successful sync timestamp.
    $this->state->set(self::STATE_LAST_SYNCED_AT, time());

    if ($nextAllowed > 0) {
      // Use the exact values from the API — the server is authoritative.
      $this->saveRateLimitState($nextAllowed, $interval, $retryAfter);
    }
    else {
      // Fallback for older API versions that don't include rate limit
      // data in the 200 response.
      $this->state->set(self::STATE_NEXT_ALLOWED, time() + $this->getRetryAfter());
    }

    return [
      'success' => TRUE,
      'status_code' => $statusCode,
      'message' => 'Data submitted successfully',
    ];
  }

  /**
   * Handles an authentication error (401) response.
   *
   * @param int $statusCode
   *   The HTTP status code.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result array.
   */
  protected function handleAuthError(int $statusCode): array {
    $this->logger->error('DruScan API authentication failed (401). Check project and environment API keys.');

    return [
      'success' => FALSE,
      'status_code' => $statusCode,
      'message' => 'Authentication failed. Please verify your project and environment tokens.',
    ];
  }

  /**
   * Handles a rate limit (429) response.
   *
   * @param int $statusCode
   *   The HTTP status code.
   * @param string $body
   *   The response body.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result array.
   */
  protected function handleRateLimit(int $statusCode, string $body): array {
    $decoded = json_decode($body, TRUE);
    $interval = $decoded['interval'] ?? 'unknown';
    $nextAllowed = isset($decoded['next_allowed']) ? (int) $decoded['next_allowed'] : 0;
    $retryAfter = isset($decoded['retry_after']) ? (int) $decoded['retry_after'] : 0;

    // Persist the rate limit state so future cron runs skip sending.
    if ($nextAllowed > 0) {
      $this->saveRateLimitState($nextAllowed, $interval, $retryAfter);
    }

    $this->logger->warning('DruScan API rate limited. Plan interval: @interval. Next allowed: @next.', [
      '@interval' => $interval,
      '@next' => $nextAllowed > 0 ? date('Y-m-d H:i:s', $nextAllowed) : 'unknown',
    ]);

    return [
      'success' => FALSE,
      'status_code' => $statusCode,
      'message' => 'Rate limited. Your plan allows submissions every ' . $interval . '.',
    ];
  }

  /**
   * Handles unexpected HTTP error responses.
   *
   * @param int $statusCode
   *   The HTTP status code.
   * @param string $body
   *   The response body.
   * @param string $url
   *   The API endpoint that answered, for the log.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result array.
   */
  protected function handleOtherError(int $statusCode, string $body, string $url = ''): array {
    $excerpt = self::errorExcerpt($body);
    $this->logger->error('DruScan API returned HTTP @code from @url: @body', [
      '@code' => $statusCode,
      '@url' => $url,
      '@body' => $excerpt,
    ]);

    return [
      'success' => FALSE,
      'status_code' => $statusCode,
      'message' => 'DruScan API returned HTTP ' . $statusCode . ': ' . $excerpt,
    ];
  }

  /**
   * Returns the part of an API error response worth logging or showing.
   *
   * The API answers errors in JSON, and a proxy may answer with a short text.
   * A markup response, typically a whole HTML page from a router or proxy
   * that answered instead of the API, is not copied into the logs or the UI:
   * it can be large and hold third-party content.
   *
   * @param string $body
   *   The response body.
   *
   * @return string
   *   The body truncated to ERROR_BODY_LENGTH characters, or a note saying a
   *   markup response was omitted.
   */
  public static function errorExcerpt(string $body): string {
    if (!is_array(json_decode($body, TRUE)) && str_contains($body, '<')) {
      return sprintf('non-JSON response of %d bytes omitted', strlen($body));
    }
    return Unicode::truncate(trim($body), self::ERROR_BODY_LENGTH, FALSE, TRUE);
  }

}
