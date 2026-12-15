<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

/**
 * Interface for the DruScan API client service.
 */
interface DruscanClientInterface {

  /**
   * Sends audit data to the DruScan API.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result of the API call.
   */
  public function sendAuditData(): array;

  /**
   * Tests connectivity to the DruScan API.
   *
   * @return array{success: bool, status_code: int, message: string}
   *   The result of the connectivity test.
   */
  public function testConnection(): array;

  /**
   * Checks whether DruScan integration is enabled and configured.
   *
   * @return bool
   *   TRUE if DruScan integration is enabled and all required
   *   configuration values (project API key, environment API key)
   *   are present.
   */
  public function isConfigured(): bool;

  /**
   * Returns the DruScan API base URL.
   *
   * The URL defaults to the production DruScan API endpoint and can be
   * overridden via settings.php for local development purposes.
   *
   * @return string
   *   The DruScan API base URL.
   */
  public function getApiUrl(): string;

  /**
   * Transforms audit score storage data into DruScan API payload format.
   *
   * @return array{scores: array<int, array{category: string, score: int, errors: int, warnings: int, notices: int}>, modules: array<int, array{name: string, current_version: string, recommended_version: ?string, has_security_update: bool, needs_update: bool}>}
   *   The payload formatted for DruScan API.
   */
  public function buildPayload(): array;

  /**
   * Checks whether a sync request is currently allowed by rate limits.
   *
   * Compares the current time against the stored next_allowed timestamp
   * from the last API response. If the current time is before next_allowed,
   * the sync should be skipped to avoid unnecessary 429 responses.
   *
   * @return bool
   *   TRUE if a sync is allowed, FALSE if rate-limited.
   */
  public function isSyncAllowed(): bool;

  /**
   * Updates the stored rate limit state from an external API response.
   *
   * This allows callers (e.g. the settings form connection test) to persist
   * rate limit information received from the DruScan API without going
   * through sendAuditData().
   *
   * @param int $nextAllowed
   *   The Unix timestamp when the next sync is allowed.
   * @param string $interval
   *   The human-readable plan interval label (e.g. "1 week").
   * @param int $retryAfter
   *   The number of seconds to wait before retrying.
   */
  public function updateRateLimitState(int $nextAllowed, string $interval, int $retryAfter): void;

  /**
   * Returns the stored retry_after value in seconds.
   *
   * @return int
   *   The retry_after value, or 86400 (24h) as a safe default.
   */
  public function getRetryAfter(): int;

  /**
   * Checks whether new audit data exists that hasn't been synced yet.
   *
   * Compares the project score recalculation timestamp against the last
   * successful sync timestamp. Returns TRUE only if the project score
   * was recalculated after the last sync.
   *
   * @return bool
   *   TRUE if there is new data to sync, FALSE otherwise.
   */
  public function hasNewDataToSync(): bool;

}
