<?php

declare(strict_types=1);

namespace Drupal\audit_health_check;

use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

/**
 * Runs the checks of the health check endpoint.
 *
 * Every check must cost next to nothing, because monitors poll the endpoint:
 * the audits that are scored here only read configuration, and the other
 * checks are a trivial query, one state read, a directory test and a cache
 * write and read.
 */
final class HealthChecker {

  /**
   * The settings config object.
   */
  private const SETTINGS = 'audit_health_check.settings';

  /**
   * The cache entry written and read back by the cache check.
   */
  private const CACHE_PROBE = 'audit_health_check:probe';

  /**
   * Constructs a HealthChecker.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\audit_config_checks\Service\ConfigChecksRunner $configChecksRunner
   *   The configuration checks runner.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $streamWrapperManager
   *   The stream wrapper manager.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The default cache bin.
   */
  public function __construct(
    private ConfigFactoryInterface $configFactory,
    private ConfigChecksRunner $configChecksRunner,
    private Connection $database,
    private StateInterface $state,
    private TimeInterface $time,
    private StreamWrapperManagerInterface $streamWrapperManager,
    private CacheBackendInterface $cache,
  ) {}

  /**
   * Runs the enabled checks.
   *
   * @return array<string, array{ok: bool, detail: string}>
   *   The result of each check, keyed by its name, with a short detail that
   *   never says which setting or module is wrong.
   */
  public function run(): array {
    $settings = $this->configFactory->get(self::SETTINGS);

    $results = [];
    foreach ((array) $settings->get('min_scores') as $analyzer_id => $min_score) {
      $results[(string) $analyzer_id] = $this->checkAudit((string) $analyzer_id, (int) $min_score);
    }
    if ($settings->get('check_database')) {
      $results['database'] = $this->checkDatabase();
    }
    $cron_max_age = (int) $settings->get('cron_max_age');
    if ($cron_max_age > 0) {
      $results['cron'] = $this->checkCron($cron_max_age);
    }
    if ($settings->get('check_files')) {
      $results['files'] = $this->checkFiles();
    }
    if ($settings->get('check_cache')) {
      $results['cache'] = $this->checkCache();
    }

    return $results;
  }

  /**
   * Compares the score of an audit with its minimum score.
   *
   * @param string $analyzer_id
   *   The analyzer ID.
   * @param int $min_score
   *   The lowest accepted score.
   *
   * @return array{ok: bool, detail: string}
   *   The check result.
   */
  private function checkAudit(string $analyzer_id, int $min_score): array {
    $score = match ($analyzer_id) {
      'config_checks' => $this->configChecksRunner->run()->score(),
      default => NULL,
    };
    // An audit that cannot be scored here must not pass silently.
    if ($score === NULL) {
      return ['ok' => FALSE, 'detail' => 'cannot be scored by the health check'];
    }

    return [
      'ok' => $score >= $min_score,
      'detail' => sprintf('score %d, minimum %d', $score, $min_score),
    ];
  }

  /**
   * Checks that the database answers.
   *
   * A page can be served from a cache backend such as Redis without touching
   * the database, so a successful request alone does not prove it.
   *
   * @return array{ok: bool, detail: string}
   *   The check result.
   */
  private function checkDatabase(): array {
    try {
      $this->database->query('SELECT 1');
      return ['ok' => TRUE, 'detail' => ''];
    }
    catch (\Throwable) {
      return ['ok' => FALSE, 'detail' => 'not reachable'];
    }
  }

  /**
   * Checks that cron ran recently.
   *
   * @param int $max_age
   *   The longest accepted time since the last run, in hours.
   *
   * @return array{ok: bool, detail: string}
   *   The check result.
   */
  private function checkCron(int $max_age): array {
    $last = (int) $this->state->get('system.cron_last', 0);
    if ($last === 0) {
      return ['ok' => FALSE, 'detail' => 'never run'];
    }
    $hours = intdiv(max(0, $this->time->getCurrentTime() - $last), 3600);

    return [
      'ok' => $hours < $max_age,
      'detail' => sprintf('last run %d h ago, maximum %d h', $hours, $max_age),
    ];
  }

  /**
   * Checks that the public and, if configured, private files are writable.
   *
   * @return array{ok: bool, detail: string}
   *   The check result.
   */
  private function checkFiles(): array {
    $failing = [];
    foreach (['public', 'private'] as $scheme) {
      if ($scheme === 'private' && !$this->streamWrapperManager->isValidScheme('private')) {
        continue;
      }
      $uri = $scheme . '://';
      if (!is_dir($uri) || !is_writable($uri)) {
        $failing[] = $scheme;
      }
    }

    return $failing === []
      ? ['ok' => TRUE, 'detail' => '']
      : ['ok' => FALSE, 'detail' => implode(', ', $failing) . ' not writable'];
  }

  /**
   * Checks that the default cache backend stores and returns data.
   *
   * @return array{ok: bool, detail: string}
   *   The check result.
   */
  private function checkCache(): array {
    $value = bin2hex(random_bytes(8));
    try {
      $this->cache->set(self::CACHE_PROBE, $value, $this->time->getCurrentTime() + 60);
      $cached = $this->cache->get(self::CACHE_PROBE);
      $ok = $cached !== FALSE && $cached->data === $value;
    }
    catch (\Throwable) {
      $ok = FALSE;
    }

    return $ok ? ['ok' => TRUE, 'detail' => ''] : ['ok' => FALSE, 'detail' => 'cannot write and read back'];
  }

}
