<?php

declare(strict_types=1);

namespace Drupal\audit_watchdog\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Component\Utility\Html;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes watchdog (database logging) grouped by time bucket.
 *
 * The analyzer organizes findings into three disjoint temporal buckets
 * (last 24 hours, last week excluding the last 24 hours, older) and
 * computes a cascading score:
 *   - Each bucket has its own sub-scores (php_errors, log_errors,
 *     not_found, security, log_health) combined with the SCORE_WEIGHTS.
 *   - The analyzer total is the weighted average of bucket totals using
 *     BUCKET_WEIGHTS (60/30/10 for 24h/7d/older).
 *
 * Sub-scores do not contribute directly to the analyzer total; only the
 * bucket totals do.
 */
#[AuditAnalyzer(
  id: 'watchdog',
  label: new TranslatableMarkup('Watchdog Audit'),
  description: new TranslatableMarkup('Analyzes database logging grouped by time bucket (last 24 hours, last week, older).'),
  menu_title: new TranslatableMarkup('Watchdog'),
  output_directory: 'watchdog',
  weight: 2,
)]
class WatchdogAnalyzer extends AuditAnalyzerBase {

  /**
   * Bucket identifiers.
   */
  public const BUCKET_24H = 'bucket_24h';
  public const BUCKET_7D = 'bucket_7d';
  public const BUCKET_OLDER = 'bucket_older';

  /**
   * Temporal weights for the analyzer total. Must sum to 100.
   */
  protected const BUCKET_WEIGHTS = [
    self::BUCKET_24H => 60,
    self::BUCKET_7D => 30,
    self::BUCKET_OLDER => 10,
  ];

  /**
   * Sub-score weights inside a single bucket. Must sum to 100.
   */
  protected const SCORE_WEIGHTS = [
    'php_errors' => 25,
    'log_errors' => 20,
    'not_found' => 15,
    'security' => 25,
    'log_health' => 15,
  ];

  /**
   * Watchdog type for PHP errors and warnings.
   */
  protected const TYPE_PHP = 'php';

  /**
   * Watchdog type for 404 (page not found) entries.
   */
  protected const TYPE_PAGE_NOT_FOUND = 'page not found';

  /**
   * Watchdog types treated as security related.
   *
   * Restricted to the dedicated 'security' channel on purpose: the 'user'
   * channel covers routine logins/logouts/registrations and would inflate the
   * security counter. Failed-login attempts are counted separately via
   * fetchFailedLoginsPerBucket().
   */
  protected const SECURITY_TYPES = ['security'];

  /**
   * Severity levels in watchdog (RFC 5424).
   */
  protected const SEVERITY_LEVELS = [
    0 => 'Emergency',
    1 => 'Alert',
    2 => 'Critical',
    3 => 'Error',
    4 => 'Warning',
    5 => 'Notice',
    6 => 'Info',
    7 => 'Debug',
  ];

  /**
   * Maximum rows returned per bucket detail query.
   */
  protected const DETAIL_LIMIT = 150;

  /**
   * Number of seconds in 24 hours.
   */
  protected const SECONDS_24H = 86400;

  /**
   * Number of seconds in 7 days.
   */
  protected const SECONDS_7D = 86400 * 7;

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * The date formatter service.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * Lowest watchdog ID within the dblog row limit, NULL when not limited.
   *
   * Set at the start of analyze() so every query reads the same entries.
   */
  protected ?int $minWid = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->configFactory = $container->get('config.factory');
    $instance->database = $container->get('database');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->time = $container->get('datetime.time');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];
    if (!$this->moduleHandler->moduleExists('dblog')) {
      $warnings[] = (string) $this->t('Database Logging (dblog) module is not enabled. This analyzer requires dblog to analyze watchdog entries.');
    }
    return $warnings;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'ignore_patterns' => [
        '#type' => 'textarea',
        '#title' => $this->t('Ignored log entries'),
        '#description' => $this->t("Text fragments, one per line. Log entries whose message or message variables contain one of them are left out of the counts, the score and the listings. Use it for known entries that are not defects of the site, such as <code>Attempting to re-run cron while it is already running</code> (Automated Cron overlapping a running cron) or <code>eval()'d code</code> (errors typed in drush php:eval). The SQL wildcards % and _ are allowed."),
        '#default_value' => $config['ignore_patterns'] ?? '',
        '#rows' => 4,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $now = $this->time->getCurrentTime();
    $ts_24h = $now - self::SECONDS_24H;
    $ts_7d = $now - self::SECONDS_7D;
    $this->minWid = $this->fetchMinWid();

    $bucket_stats = $this->buildEmptyBucketStatsAll();

    try {
      $rows = $this->fetchAggregatedStats($ts_24h, $ts_7d);
      $bucket_stats = $this->buildBucketStatsFromAggregated($rows);
    }
    catch (\Exception $e) {
      // Watchdog table missing or unavailable — keep empty defaults.
    }

    $failed_logins = $this->fetchFailedLoginsPerBucket($ts_24h, $ts_7d);
    $query_errors = $this->fetchQueryErrorsPerBucket($ts_24h, $ts_7d);

    $bucket_scores = [];
    foreach (array_keys(self::BUCKET_WEIGHTS) as $bucket_id) {
      $bucket_scores[$bucket_id] = $this->computeBucketScore(
        $bucket_stats[$bucket_id],
        $failed_logins[$bucket_id] ?? 0,
        $query_errors[$bucket_id] ?? 0,
      );
    }

    $details = $this->fetchAllBucketDetails($ts_24h, $ts_7d);
    $items_per_bucket = $this->buildItemsPerBucket($details);

    return [
      '_files' => $this->buildFilesFromBuckets($items_per_bucket),
      'score' => [
        'factors' => $this->buildScoreFactors($bucket_stats, $bucket_scores),
      ],
      'bucket_stats' => $bucket_stats,
      'bucket_scores' => $bucket_scores,
      'boundaries' => [
        'now' => $now,
        'ts_24h' => $ts_24h,
        'ts_7d' => $ts_7d,
      ],
      'details' => $details,
      'log_age' => $this->fetchLogAge(),
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Forces section order 24h → 7d → older → overview, regardless of
   * how the parent class would have sorted by error counts.
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array keyed by check id in the desired order.
   */
  public function buildDetailedResults(array $data): array {
    $build = parent::buildDetailedResults($data);
    $sorted = [];
    foreach (array_keys($this->getAuditChecks()) as $check_id) {
      if (isset($build[$check_id])) {
        $sorted[$check_id] = $build[$check_id];
      }
    }
    // Append any unexpected extras from the parent (defensive).
    foreach ($build as $check_id => $section) {
      if (!isset($sorted[$check_id])) {
        $sorted[$check_id] = $section;
      }
    }
    return $sorted;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      self::BUCKET_24H => [
        'label' => $this->t('Last 24 hours'),
        'description' => $this->t('Watchdog entries from the last 24 hours. Weighted at @weight% in the analyzer total.', ['@weight' => self::BUCKET_WEIGHTS[self::BUCKET_24H]]),
        'file_key' => self::BUCKET_24H,
        'affects_score' => TRUE,
        'score_factor_key' => self::BUCKET_24H,
      ],
      self::BUCKET_7D => [
        'label' => $this->t('Last week'),
        'description' => $this->t('Watchdog entries from the last 7 days, excluding the last 24 hours. Weighted at @weight% in the analyzer total.', ['@weight' => self::BUCKET_WEIGHTS[self::BUCKET_7D]]),
        'file_key' => self::BUCKET_7D,
        'affects_score' => TRUE,
        'score_factor_key' => self::BUCKET_7D,
      ],
      self::BUCKET_OLDER => [
        'label' => $this->t('Older entries'),
        'description' => $this->t('Watchdog entries older than 7 days. Weighted at @weight% in the analyzer total.', ['@weight' => self::BUCKET_WEIGHTS[self::BUCKET_OLDER]]),
        'file_key' => self::BUCKET_OLDER,
        'affects_score' => TRUE,
        'score_factor_key' => self::BUCKET_OLDER,
      ],
      'overview' => [
        'label' => $this->t('Overview'),
        'description' => $this->t('Combined view of all time buckets with totals and per-bucket scores.'),
        'file_key' => 'overview',
        'affects_score' => FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      'overview' => $this->buildOverviewContent($data),
      self::BUCKET_24H, self::BUCKET_7D, self::BUCKET_OLDER => $this->buildBucketContent($check_id, $data),
      default => [],
    };
  }

  /**
   * Returns the empty stats structure for one bucket.
   *
   * @return array<string, mixed>
   *   Empty bucket stats.
   */
  protected function buildEmptyBucketStats(): array {
    return [
      'total' => 0,
      'php_errors' => ['errors' => 0, 'warnings' => 0],
      'log_errors' => ['errors' => 0, 'warnings' => 0],
      'not_found' => 0,
      'security' => 0,
      'critical' => 0,
      'by_severity' => [],
      'by_type' => [],
    ];
  }

  /**
   * Returns the empty stats structure for all buckets.
   *
   * @return array<string, array<string, mixed>>
   *   Empty stats keyed by bucket id.
   */
  protected function buildEmptyBucketStatsAll(): array {
    $all = [];
    foreach (array_keys(self::BUCKET_WEIGHTS) as $bucket_id) {
      $all[$bucket_id] = $this->buildEmptyBucketStats();
    }
    return $all;
  }

  /**
   * Runs the single aggregated query that powers all bucket scores.
   *
   * One scan over watchdog grouped by (type, severity), with per-bucket
   * counts emitted via SUM(CASE WHEN ...). This single query feeds:
   *   - per-bucket totals,
   *   - per-bucket counts by severity,
   *   - per-bucket counts of php errors / log errors / 404 / security,
   *   - per-bucket critical-percentage (severity ≤ 3).
   *
   * @param int $ts_24h
   *   Timestamp boundary for last-24h bucket.
   * @param int $ts_7d
   *   Timestamp boundary for last-7d bucket.
   *
   * @return array<int, array<string, int|string>>
   *   Rows keyed numerically with type, severity, c_24h, c_7d, c_older.
   */
  protected function fetchAggregatedStats(int $ts_24h, int $ts_7d): array {
    $rows = [];
    $query = $this->database->select('watchdog', 'w');
    $query->addField('w', 'type');
    $query->addField('w', 'severity');
    $this->addBucketCountExpressions($query, $ts_24h, $ts_7d);
    $query->groupBy('w.type');
    $query->groupBy('w.severity');
    $this->addEntryConditions($query);

    $result = $query->execute();
    if ($result === NULL) {
      return $rows;
    }

    foreach ($result as $row) {
      $rows[] = [
        'type' => (string) $row->type,
        'severity' => (int) $row->severity,
        'c_24h' => (int) $row->c_24h,
        'c_7d' => (int) $row->c_7d,
        'c_older' => (int) $row->c_older,
      ];
    }
    return $rows;
  }

  /**
   * Folds aggregated rows into per-bucket stats.
   *
   * @param array<int, array<string, int|string>> $rows
   *   Aggregated rows from fetchAggregatedStats().
   *
   * @return array<string, array<string, mixed>>
   *   Stats keyed by bucket id.
   */
  protected function buildBucketStatsFromAggregated(array $rows): array {
    $stats = $this->buildEmptyBucketStatsAll();
    $bucket_columns = [
      self::BUCKET_24H => 'c_24h',
      self::BUCKET_7D => 'c_7d',
      self::BUCKET_OLDER => 'c_older',
    ];

    foreach ($rows as $row) {
      $type = (string) $row['type'];
      $severity = (int) $row['severity'];

      foreach ($bucket_columns as $bucket_id => $col) {
        $count = (int) ($row[$col] ?? 0);
        if ($count > 0) {
          $this->addRowCountToBucket($stats[$bucket_id], $type, $severity, $count);
        }
      }
    }

    return $stats;
  }

  /**
   * Adds the entries of one aggregated row to the stats of one bucket.
   *
   * @param array<string, mixed> $bucket
   *   The bucket stats, updated in place.
   * @param string $type
   *   The watchdog type.
   * @param int $severity
   *   The RFC 5424 severity level.
   * @param int $count
   *   The number of entries, greater than zero.
   */
  private function addRowCountToBucket(array &$bucket, string $type, int $severity, int $count): void {
    $sev_label = self::SEVERITY_LEVELS[$severity] ?? 'Unknown';
    $bucket['total'] += $count;
    $bucket['by_severity'][$sev_label] = ($bucket['by_severity'][$sev_label] ?? 0) + $count;
    $bucket['by_type'][$type] = ($bucket['by_type'][$type] ?? 0) + $count;

    if ($severity <= 3) {
      $bucket['critical'] += $count;
    }
    $this->addLogErrorCount($bucket, $type, $severity, $count);
    if ($type === self::TYPE_PAGE_NOT_FOUND) {
      $bucket['not_found'] += $count;
    }
    if (in_array($type, self::SECURITY_TYPES, TRUE)) {
      $bucket['security'] += $count;
    }
  }

  /**
   * Counts error (3) and warning (4) entries as PHP or other log errors.
   *
   * @param array<string, mixed> $bucket
   *   The bucket stats, updated in place.
   * @param string $type
   *   The watchdog type.
   * @param int $severity
   *   The RFC 5424 severity level.
   * @param int $count
   *   The number of entries.
   */
  private function addLogErrorCount(array &$bucket, string $type, int $severity, int $count): void {
    if ($severity !== 3 && $severity !== 4) {
      return;
    }
    $key = $severity === 3 ? 'errors' : 'warnings';
    if ($type === self::TYPE_PHP) {
      $bucket['php_errors'][$key] += $count;
    }
    elseif ($type !== self::TYPE_PAGE_NOT_FOUND) {
      $bucket['log_errors'][$key] += $count;
    }
  }

  /**
   * Watchdog channels that may emit failed-login messages.
   *
   * Drupal core writes failed logins on the 'user' channel; some auth modules
   * (e.g. flood protection) also emit on 'security'. Both are scanned.
   */
  protected const FAILED_LOGIN_CHANNELS = ['user', 'security'];

  /**
   * Message LIKE patterns that match failed-login attempts.
   *
   * The list is intentionally conservative: it matches Drupal core's English
   * watchdog message. If your site logs failed logins with a different string
   * (translated DB, alternate auth modules), extend this list.
   */
  protected const FAILED_LOGIN_PATTERNS = ['%Login attempt failed%'];

  /**
   * Watchdog channels that carry database/query errors.
   */
  protected const QUERY_ERROR_CHANNELS = ['php', 'database'];

  /**
   * Message LIKE patterns indicating a SQL query error (possible probing).
   *
   * Mirrors security_review's QueryErrors check: an abnormal number of query
   * errors mentioning a SELECT statement can indicate SQL-injection probing.
   */
  protected const QUERY_ERROR_PATTERNS = ['%SQL%', '%SELECT%'];

  /**
   * Counts failed login attempts per bucket in a single query.
   *
   * @param int $ts_24h
   *   Timestamp boundary for last-24h bucket.
   * @param int $ts_7d
   *   Timestamp boundary for last-7d bucket.
   *
   * @return array<string, int>
   *   Counts keyed by bucket id.
   */
  protected function fetchFailedLoginsPerBucket(int $ts_24h, int $ts_7d): array {
    return $this->fetchCountsPerBucket($ts_24h, $ts_7d, function (SelectInterface $query): void {
      $query->condition('w.type', self::FAILED_LOGIN_CHANNELS, 'IN');
      $message_or = $query->orConditionGroup();
      foreach (self::FAILED_LOGIN_PATTERNS as $pattern) {
        $message_or->condition('w.message', $pattern, 'LIKE');
      }
      $query->condition($message_or);
    });
  }

  /**
   * Counts database/query errors per time bucket (SQL-injection probing).
   *
   * @param int $ts_24h
   *   Timestamp for the 24h boundary.
   * @param int $ts_7d
   *   Timestamp for the 7d boundary.
   *
   * @return array<string, int>
   *   Counts keyed by bucket id.
   */
  protected function fetchQueryErrorsPerBucket(int $ts_24h, int $ts_7d): array {
    return $this->fetchCountsPerBucket($ts_24h, $ts_7d, function (SelectInterface $query): void {
      $query->condition('w.type', self::QUERY_ERROR_CHANNELS, 'IN');
      // The message must reference a SELECT statement (all patterns required).
      foreach (self::QUERY_ERROR_PATTERNS as $pattern) {
        $query->condition('w.message', $pattern, 'LIKE');
      }
    });
  }

  /**
   * Adds the per-bucket SUM(CASE ...) count expressions to a watchdog query.
   *
   * @param \Drupal\Core\Database\Query\SelectInterface $query
   *   The query on the watchdog table, aliased 'w'.
   * @param int $ts_24h
   *   Timestamp boundary for last-24h bucket.
   * @param int $ts_7d
   *   Timestamp boundary for last-7d bucket.
   */
  private function addBucketCountExpressions(SelectInterface $query, int $ts_24h, int $ts_7d): void {
    $query->addExpression(
      'SUM(CASE WHEN [w].[timestamp] >= :ts_24h_a THEN 1 ELSE 0 END)',
      'c_24h',
      [':ts_24h_a' => $ts_24h]
    );
    $query->addExpression(
      'SUM(CASE WHEN [w].[timestamp] >= :ts_7d_a AND [w].[timestamp] < :ts_24h_b THEN 1 ELSE 0 END)',
      'c_7d',
      [':ts_7d_a' => $ts_7d, ':ts_24h_b' => $ts_24h]
    );
    $query->addExpression(
      'SUM(CASE WHEN [w].[timestamp] < :ts_7d_b THEN 1 ELSE 0 END)',
      'c_older',
      [':ts_7d_b' => $ts_7d]
    );
  }

  /**
   * Counts the watchdog entries that match a filter per time bucket.
   *
   * @param int $ts_24h
   *   Timestamp boundary for last-24h bucket.
   * @param int $ts_7d
   *   Timestamp boundary for last-7d bucket.
   * @param callable $add_filter
   *   Receives the select query and adds the conditions that select the
   *   entries to count.
   *
   * @return array<string, int>
   *   Counts keyed by bucket id; zeros when the table is missing.
   */
  private function fetchCountsPerBucket(int $ts_24h, int $ts_7d, callable $add_filter): array {
    $counts = [
      self::BUCKET_24H => 0,
      self::BUCKET_7D => 0,
      self::BUCKET_OLDER => 0,
    ];

    try {
      $query = $this->database->select('watchdog', 'w');
      $this->addBucketCountExpressions($query, $ts_24h, $ts_7d);
      $add_filter($query);
      $this->addEntryConditions($query);

      $result = $query->execute();
      $row = $result !== NULL ? $result->fetchObject() : NULL;
      if ($row !== NULL && $row !== FALSE) {
        $counts[self::BUCKET_24H] = (int) ($row->c_24h ?? 0);
        $counts[self::BUCKET_7D] = (int) ($row->c_7d ?? 0);
        $counts[self::BUCKET_OLDER] = (int) ($row->c_older ?? 0);
      }
    }
    catch (\Exception $e) {
      // Table missing — return zeros.
    }

    return $counts;
  }

  /**
   * Computes the cascading score for one bucket.
   *
   * @param array<string, mixed> $stats
   *   Bucket stats.
   * @param int $failed_logins
   *   Failed logins for this bucket.
   * @param int $query_errors
   *   Database/query errors for this bucket (possible SQL probing).
   *
   * @return array<string, mixed>
   *   Array with 'total' (weighted avg) and 'sub_scores' map.
   */
  protected function computeBucketScore(array $stats, int $failed_logins, int $query_errors = 0): array {
    $sub_scores = [
      'php_errors' => $this->computeErrorWarningScore(
        $stats['php_errors']['errors'],
        $stats['php_errors']['warnings'],
      ),
      'log_errors' => $this->computeErrorWarningScore(
        $stats['log_errors']['errors'],
        $stats['log_errors']['warnings'],
      ),
      'not_found' => $this->computeNotFoundScore($stats),
      'security' => $this->computeSecurityScore($failed_logins, $query_errors),
      'log_health' => $this->computeLogHealthScore($this->computeCriticalPercentage($stats)),
    ];

    $weighted_sum = 0;
    $weight_total = 0;
    foreach (self::SCORE_WEIGHTS as $key => $weight) {
      $weighted_sum += $sub_scores[$key] * $weight;
      $weight_total += $weight;
    }
    // SCORE_WEIGHTS is a non-empty const map with positive values, so
    // $weight_total is always > 0; documented invariant, no fallback.
    $total = (int) round($weighted_sum / $weight_total);

    return [
      'total' => $total,
      'sub_scores' => $sub_scores,
    ];
  }

  /**
   * Computes the not-found score from bucket stats.
   *
   * @param array<string, mixed> $stats
   *   Bucket stats.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function computeNotFoundScore(array $stats): int {
    $total = (int) ($stats['total'] ?? 0);
    $not_found = (int) ($stats['not_found'] ?? 0);
    $percentage = $total > 0 ? ($not_found / $total) * 100 : 0;
    if ($percentage >= 20) {
      return 50;
    }
    if ($percentage >= 10) {
      return 70;
    }
    if ($not_found > 100) {
      return 85;
    }
    return 100;
  }

  /**
   * Computes the security score based on failed logins and query errors.
   *
   * Both failed login attempts and an abnormal number of SQL query errors are
   * signals of attack activity; the worse (lower) of the two scores is used.
   *
   * @param int $failed_logins
   *   Number of failed login attempts in the bucket.
   * @param int $query_errors
   *   Number of SQL query errors in the bucket (possible SQLi probing).
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function computeSecurityScore(int $failed_logins, int $query_errors = 0): int {
    return min(
      $this->scoreFromSignalCount($failed_logins),
      $this->scoreFromSignalCount($query_errors),
    );
  }

  /**
   * Maps an attack-signal count to a cascading score.
   *
   * @param int $count
   *   The number of suspicious events.
   *
   * @return int
   *   Score from 0 to 100.
   */
  protected function scoreFromSignalCount(int $count): int {
    if ($count > 100) {
      return 50;
    }
    if ($count > 50) {
      return 70;
    }
    if ($count > 10) {
      return 85;
    }
    return 100;
  }

  /**
   * Returns the percentage of severity ≤ Error in the bucket.
   *
   * @param array<string, mixed> $stats
   *   Bucket stats.
   *
   * @return float
   *   Percentage from 0 to 100.
   */
  protected function computeCriticalPercentage(array $stats): float {
    $total = (int) ($stats['total'] ?? 0);
    $critical = (int) ($stats['critical'] ?? 0);
    return $total > 0 ? ($critical / $total) * 100 : 0;
  }

  /**
   * Maps critical percentage to a log-health score.
   */
  protected function computeLogHealthScore(float $critical_percentage): int {
    if ($critical_percentage >= 20) {
      return 40;
    }
    if ($critical_percentage >= 10) {
      return 60;
    }
    if ($critical_percentage >= 5) {
      return 80;
    }
    return 100;
  }

  /**
   * Combines error/warning counts into a 0-100 score.
   *
   * Errors penalize heavily, warnings moderately. An empty bucket
   * yields 100 (the highest possible score).
   */
  protected function computeErrorWarningScore(int $error_count, int $warning_count): int {
    $base = $this->computeErrorBaseScore($error_count);
    $penalty = $this->computeWarningPenalty($warning_count);
    return max(0, $base - $penalty);
  }

  /**
   * Returns the base score for an error count using threshold lookup.
   */
  protected function computeErrorBaseScore(int $error_count): int {
    $thresholds = [
      100 => 5,
      50 => 15,
      20 => 30,
      10 => 45,
      5 => 55,
      0 => 65,
    ];
    foreach ($thresholds as $min_count => $score) {
      if ($error_count > $min_count) {
        return $score;
      }
    }
    return 100;
  }

  /**
   * Returns the penalty for a warning count using threshold lookup.
   */
  protected function computeWarningPenalty(int $warning_count): int {
    $thresholds = [
      100 => 15,
      50 => 10,
      20 => 8,
      0 => 5,
    ];
    foreach ($thresholds as $min_count => $penalty) {
      if ($warning_count > $min_count) {
        return $penalty;
      }
    }
    return 0;
  }

  /**
   * Builds the score factors structure exposed in analyze() output.
   *
   * @param array<string, array<string, mixed>> $bucket_stats
   *   Per-bucket stats.
   * @param array<string, array<string, mixed>> $bucket_scores
   *   Per-bucket scores (each has 'total' and 'sub_scores').
   *
   * @return array<string, array<string, mixed>>
   *   Score factors keyed by bucket id.
   */
  protected function buildScoreFactors(array $bucket_stats, array $bucket_scores): array {
    $factors = [];
    foreach (self::BUCKET_WEIGHTS as $bucket_id => $weight) {
      $score = (int) ($bucket_scores[$bucket_id]['total'] ?? 100);
      $factors[$bucket_id] = [
        'score' => $score,
        'weight' => $weight,
        'label' => $this->getBucketLabel($bucket_id),
        'description' => $this->buildBucketScoreDescription(
          $bucket_stats[$bucket_id] ?? $this->buildEmptyBucketStats(),
          $score,
        ),
      ];
    }
    return $factors;
  }

  /**
   * Builds one result-item per finding for every bucket.
   *
   * A "finding" is one row of a category detail table: each distinct PHP
   * error/warning, each distinct log error/warning, each 404 URL group and
   * each security entry. The severity-breakdown card is informational and
   * does not produce items (it would double-count).
   *
   * The runner counts severities from these items to compute the listing
   * page totals. The bucket-level badge derives from the same source via
   * AuditComponentBuilder::calculateCounters(), which keeps the numbers
   * shown in children, parent badge and listing perfectly aligned.
   *
   * @param array<string, mixed> $details
   *   Output of fetchAllBucketDetails().
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Result items keyed by bucket id.
   */
  protected function buildItemsPerBucket(array $details): array {
    $items_per_bucket = [];
    foreach (array_keys(self::BUCKET_WEIGHTS) as $bucket_id) {
      $items_per_bucket[$bucket_id] = array_merge(
        $this->buildPhpErrorItems($details['php_errors'][$bucket_id] ?? []),
        $this->buildLogErrorItems($details['log_errors'][$bucket_id] ?? []),
        $this->buildNotFoundItems($details['not_found'][$bucket_id] ?? []),
        $this->buildSecurityItems($details['security'][$bucket_id] ?? []),
      );
    }
    return $items_per_bucket;
  }

  /**
   * Maps a log entry severity label to a result severity.
   *
   * @param array<string, mixed> $entry
   *   The log entry.
   *
   * @return string
   *   'error' for entries with severity Error, 'warning' otherwise.
   */
  private function entrySeverity(array $entry): string {
    return ($entry['severity'] ?? '') === 'Error' ? 'error' : 'warning';
  }

  /**
   * Builds result items for the PHP errors of one bucket.
   *
   * @param array<int, array<string, mixed>> $entries
   *   PHP error entries.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  private function buildPhpErrorItems(array $entries): array {
    $items = [];
    foreach ($entries as $entry) {
      $items[] = $this->createResultItem(
        $this->entrySeverity($entry),
        'WATCHDOG_PHP',
        sprintf('[php/%s] %s', (string) ($entry['severity'] ?? '?'), (string) ($entry['message'] ?? '')),
        $entry,
      );
    }
    return $items;
  }

  /**
   * Builds result items for the log errors of one bucket, grouped by type.
   *
   * @param array<string, array<int, array<string, mixed>>> $entries_by_type
   *   Log error entries keyed by watchdog type.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  private function buildLogErrorItems(array $entries_by_type): array {
    $items = [];
    foreach ($entries_by_type as $type => $entries) {
      foreach ($entries as $entry) {
        $items[] = $this->createResultItem(
          $this->entrySeverity($entry),
          'WATCHDOG_LOG',
          sprintf('[%s/%s] %s', (string) $type, (string) ($entry['severity'] ?? '?'), (string) ($entry['message'] ?? '')),
          $entry + ['type' => (string) $type],
        );
      }
    }
    return $items;
  }

  /**
   * Builds result items for the 404 URL groups of one bucket.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Not-found entries.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  private function buildNotFoundItems(array $entries): array {
    $items = [];
    foreach ($entries as $entry) {
      $items[] = $this->createResultItem(
        'notice',
        'WATCHDOG_404',
        sprintf('404: %s', (string) ($entry['url'] ?? '')),
        $entry,
      );
    }
    return $items;
  }

  /**
   * Builds result items for the security entries of one bucket.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Security entries.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  private function buildSecurityItems(array $entries): array {
    $items = [];
    foreach ($entries as $entry) {
      $items[] = $this->createResultItem(
        'notice',
        'WATCHDOG_SECURITY',
        sprintf('[%s] %s', (string) ($entry['type'] ?? '?'), (string) ($entry['message'] ?? '')),
        $entry,
      );
    }
    return $items;
  }

  /**
   * Builds the _files structure consumed by the audit module.
   *
   * @param array<string, array<int, array<string, mixed>>> $items_per_bucket
   *   Result items keyed by bucket id.
   *
   * @return array<string, array<string, mixed>>
   *   Files structure keyed by check id.
   */
  protected function buildFilesFromBuckets(array $items_per_bucket): array {
    $files = ['overview' => $this->createResult([], 0, 0, 0)];
    foreach (array_keys(self::BUCKET_WEIGHTS) as $bucket_id) {
      $items = $items_per_bucket[$bucket_id] ?? [];
      $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
      foreach ($items as $item) {
        $severity = (string) ($item['severity'] ?? '');
        if (isset($counts[$severity])) {
          $counts[$severity]++;
        }
      }
      $files[$bucket_id] = $this->createResult($items, $counts['error'], $counts['warning'], $counts['notice']);
    }
    return $files;
  }

  /**
   * Returns the human-readable label for a bucket.
   */
  protected function getBucketLabel(string $bucket_id): string {
    return match ($bucket_id) {
      self::BUCKET_24H => (string) $this->t('Last 24 hours'),
      self::BUCKET_7D => (string) $this->t('Last week'),
      self::BUCKET_OLDER => (string) $this->t('Older entries'),
      default => $bucket_id,
    };
  }

  /**
   * Builds a short textual description of a bucket's score.
   *
   * @param array<string, mixed> $stats
   *   Bucket stats.
   * @param int $score
   *   Bucket score.
   */
  protected function buildBucketScoreDescription(array $stats, int $score): string {
    $total = (int) ($stats['total'] ?? 0);
    if ($total === 0) {
      return (string) $this->t('No log entries in this period');
    }
    return $this->plainText($this->t('@total entries · score @score/100', [
      '@total' => number_format($total),
      '@score' => $score,
    ]));
  }

  /**
   * Fetches every detail table for every bucket using 4 union queries.
   *
   * Per category (php, log, 404, security) one UNION ALL query covers
   * all three buckets. Each subquery enforces its own LIMIT so the
   * top-N within a category-bucket pair stays correct. This replaces
   * 4 categories × 3 buckets = 12 queries with 4 queries total.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array<string, mixed>>
   *   Map of category => [bucket_id => entries]. For 'log_errors' the
   *   inner value is a map type => entries to keep the per-type grouping.
   */
  protected function fetchAllBucketDetails(int $ts_24h, int $ts_7d): array {
    $details = [
      'php_errors' => $this->emptyDetailsByBucket(),
      'log_errors' => $this->emptyDetailsByBucket(),
      'not_found' => $this->emptyDetailsByBucket(),
      'security' => $this->emptyDetailsByBucket(),
    ];

    $details['php_errors'] = $this->fetchPhpErrorsUnion($ts_24h, $ts_7d);
    $details['log_errors'] = $this->fetchLogErrorsUnion($ts_24h, $ts_7d);
    $details['not_found'] = $this->fetch404ErrorsUnion($ts_24h, $ts_7d);
    $details['security'] = $this->fetchSecurityIssuesUnion($ts_24h, $ts_7d);

    return $details;
  }

  /**
   * Returns an empty per-bucket details map.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Empty entries keyed by bucket id.
   */
  protected function emptyDetailsByBucket(): array {
    return [
      self::BUCKET_24H => [],
      self::BUCKET_7D => [],
      self::BUCKET_OLDER => [],
    ];
  }

  /**
   * Returns SQL clauses describing each bucket's timestamp window.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array{label: string, where: string, params: array<string, int>}>
   *   Per-bucket WHERE fragments and parameters.
   */
  protected function getBucketSqlFragments(int $ts_24h, int $ts_7d): array {
    return [
      self::BUCKET_24H => [
        'label' => self::BUCKET_24H,
        'where' => '[timestamp] >= :ts_24h_a',
        'params' => [':ts_24h_a' => $ts_24h],
      ],
      self::BUCKET_7D => [
        'label' => self::BUCKET_7D,
        'where' => '[timestamp] >= :ts_7d_a AND [timestamp] < :ts_24h_b',
        'params' => [':ts_7d_a' => $ts_7d, ':ts_24h_b' => $ts_24h],
      ],
      self::BUCKET_OLDER => [
        'label' => self::BUCKET_OLDER,
        'where' => '[timestamp] < :ts_7d_b',
        'params' => [':ts_7d_b' => $ts_7d],
      ],
    ];
  }

  /**
   * Builds a UNION ALL query across the 3 buckets for a given category.
   *
   * Each subquery has its own ORDER BY count DESC and LIMIT, so each
   * bucket gets its top-N independently. The subqueries are derived tables
   * (SELECT * FROM (...) alias) rather than parenthesized members, which
   * SQLite does not accept.
   *
   * @param string $extra_where
   *   Additional SQL fragment for the WHERE clause (without leading AND),
   *   shared across all subqueries.
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   * @param array<string, mixed> $extra_params
   *   Placeholders referenced by $extra_where.
   *
   * @return array<int, \stdClass>
   *   Rows tagged with bucket label, message, variables, severity, type, cnt.
   */
  protected function executeBucketUnion(string $extra_where, int $ts_24h, int $ts_7d, array $extra_params = []): array {
    $fragments = $this->getBucketSqlFragments($ts_24h, $ts_7d);
    $subqueries = [];
    $params = $extra_params;

    foreach ($fragments as $bucket_id => $fragment) {
      $bucket_literal = "'" . $bucket_id . "'";
      $entry_where = '';
      if ($this->minWid !== NULL) {
        $entry_where .= ' AND [wid] >= :min_wid_' . $bucket_id;
        $params[':min_wid_' . $bucket_id] = $this->minWid;
      }
      foreach ($this->getIgnorePatterns() as $index => $pattern) {
        // Placeholders must be unique across the UNION subqueries.
        $placeholder = ':ignore_' . $bucket_id . '_' . $index;
        $entry_where .= " AND [message] NOT LIKE $placeholder";
        if ($this->canMatchVariables()) {
          $entry_where .= " AND [variables] NOT LIKE $placeholder";
        }
        $params[$placeholder] = '%' . $pattern . '%';
      }
      // Each member is wrapped as a derived table: SQLite rejects
      // parenthesized compound-select members, and a derived table keeps the
      // per-bucket ORDER BY and LIMIT portable across all drivers.
      $subqueries[] = "SELECT * FROM (SELECT $bucket_literal AS bucket, [type], [message], [variables], [severity], COUNT(*) AS cnt
        FROM {watchdog}
        WHERE {$fragment['where']} AND $extra_where$entry_where
        GROUP BY [type], [message], [variables], [severity]
        ORDER BY cnt DESC
        LIMIT " . self::DETAIL_LIMIT . ") {$bucket_id}_rows";
      $params += $fragment['params'];
    }

    $sql = implode(' UNION ALL ', $subqueries);
    $rows = [];
    try {
      $result = $this->database->query($sql, $params);
      if (is_iterable($result)) {
        foreach ($result as $row) {
          $rows[] = $row;
        }
      }
    }
    catch (\Exception $e) {
      // Table missing or query failed.
    }
    return $rows;
  }

  /**
   * Fetches PHP errors across all buckets in a single UNION ALL query.
   *
   * The literal 'php' below mirrors self::TYPE_PHP. Kept inline because each
   * UNION subquery would otherwise need a uniquely-named placeholder.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Entries keyed by bucket id.
   */
  protected function fetchPhpErrorsUnion(int $ts_24h, int $ts_7d): array {
    $partitioned = $this->emptyDetailsByBucket();
    $rows = $this->executeBucketUnion(
      "[type] = 'php' AND [severity] IN (3, 4)",
      $ts_24h,
      $ts_7d
    );
    foreach ($rows as $row) {
      $message = $this->formatWatchdogMessage((string) $row->message, $row->variables);
      $bucket = (string) $row->bucket;
      if (!isset($partitioned[$bucket])) {
        continue;
      }
      $partitioned[$bucket][] = [
        'message' => $this->truncateMessage($message, 200),
        'count' => (int) $row->cnt,
        'severity' => self::SEVERITY_LEVELS[(int) $row->severity] ?? 'Unknown',
      ];
    }
    return $partitioned;
  }

  /**
   * Fetches non-PHP, non-404 error/warning messages across all buckets.
   *
   * Returned shape: per bucket, entries are grouped by watchdog type
   * (e.g. 'system', 'cron') so the UI can render one details block per type.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array<string, array<int, array<string, mixed>>>>
   *   Entries keyed by bucket id, then by watchdog type.
   */
  protected function fetchLogErrorsUnion(int $ts_24h, int $ts_7d): array {
    $partitioned = [
      self::BUCKET_24H => [],
      self::BUCKET_7D => [],
      self::BUCKET_OLDER => [],
    ];
    // Literals 'php' / 'page not found' mirror self::TYPE_PHP and
    // self::TYPE_PAGE_NOT_FOUND. Kept inline for the UNION subqueries.
    $rows = $this->executeBucketUnion(
      "[severity] IN (3, 4) AND [type] <> 'php' AND [type] <> 'page not found'",
      $ts_24h,
      $ts_7d
    );
    // Sort by type so each bucket's grouping is deterministic.
    usort($rows, function ($a, $b) {
      $cmp = strcmp((string) $a->type, (string) $b->type);
      return $cmp !== 0 ? $cmp : ((int) $b->cnt - (int) $a->cnt);
    });
    foreach ($rows as $row) {
      $message = $this->formatWatchdogMessage((string) $row->message, $row->variables);
      $bucket = (string) $row->bucket;
      if (!isset($partitioned[$bucket])) {
        continue;
      }
      $type = (string) $row->type;
      $partitioned[$bucket][$type][] = [
        'message' => $this->truncateMessage($message, 200),
        'count' => (int) $row->cnt,
        'severity' => self::SEVERITY_LEVELS[(int) $row->severity] ?? 'Unknown',
      ];
    }
    return $partitioned;
  }

  /**
   * Fetches 404 URLs across all buckets in a single UNION ALL query.
   *
   * The literal 'page not found' below mirrors self::TYPE_PAGE_NOT_FOUND.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Entries keyed by bucket id.
   */
  protected function fetch404ErrorsUnion(int $ts_24h, int $ts_7d): array {
    $partitioned = $this->emptyDetailsByBucket();
    $rows = $this->executeBucketUnion(
      "[type] = 'page not found'",
      $ts_24h,
      $ts_7d
    );
    foreach ($rows as $row) {
      $message = $this->formatWatchdogMessage((string) $row->message, $row->variables);
      $bucket = (string) $row->bucket;
      if (!isset($partitioned[$bucket])) {
        continue;
      }
      $partitioned[$bucket][] = [
        'url' => $this->truncateMessage($message, 150),
        'count' => (int) $row->cnt,
      ];
    }
    return $partitioned;
  }

  /**
   * Fetches security entries across all buckets in a single UNION ALL query.
   *
   * The literal 'security' below mirrors self::SECURITY_TYPES. The 'user'
   * channel is intentionally excluded; routine login/logout activity does not
   * belong here. Failed-login counts are surfaced via the security sub-score.
   *
   * @param int $ts_24h
   *   Lower boundary of the 24h bucket.
   * @param int $ts_7d
   *   Lower boundary of the 7d bucket.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Entries keyed by bucket id.
   */
  protected function fetchSecurityIssuesUnion(int $ts_24h, int $ts_7d): array {
    $partitioned = $this->emptyDetailsByBucket();
    $rows = $this->executeBucketUnion(
      "[type] = 'security'",
      $ts_24h,
      $ts_7d
    );
    foreach ($rows as $row) {
      $message = $this->formatWatchdogMessage((string) $row->message, $row->variables);
      $bucket = (string) $row->bucket;
      if (!isset($partitioned[$bucket])) {
        continue;
      }
      $partitioned[$bucket][] = [
        'type' => (string) $row->type,
        'message' => $this->truncateMessage($message, 150),
        'count' => (int) $row->cnt,
      ];
    }
    return $partitioned;
  }

  /**
   * Returns the configured ignore patterns.
   *
   * @return array<int, string>
   *   Non-empty text fragments, one per configured line.
   */
  protected function getIgnorePatterns(): array {
    $raw = (string) ($this->configFactory->get('audit_watchdog.settings')->get('ignore_patterns') ?? '');
    return array_values(array_filter(array_map('trim', preg_split('/\R/', $raw) ?: [])));
  }

  /**
   * Whether ignore patterns can also be matched against the variables.
   *
   * The variables column is a blob, which PostgreSQL stores as bytea and
   * cannot compare with ILIKE, the operator Drupal uses there for LIKE.
   */
  protected function canMatchVariables(): bool {
    return $this->database->databaseType() !== 'pgsql';
  }

  /**
   * Returns the lowest watchdog ID within the dblog row limit.
   *
   * The dblog cron deletes the entries older than the newest row_limit ones,
   * the same way. Until it runs (it may never run, or fail), the table can
   * hold far more entries than configured; reading only the newest row_limit
   * entries keeps every query of this analyzer bounded.
   *
   * @return int|null
   *   The watchdog ID, or NULL when there is no limit or fewer entries.
   */
  protected function fetchMinWid(): ?int {
    $row_limit = (int) ($this->configFactory->get('dblog.settings')->get('row_limit') ?? 0);
    if ($row_limit <= 0) {
      return NULL;
    }
    try {
      $result = $this->database->select('watchdog', 'w')
        ->fields('w', ['wid'])
        ->orderBy('wid', 'DESC')
        ->range($row_limit - 1, 1)
        ->execute();
      $wid = $result !== NULL ? $result->fetchField() : FALSE;
    }
    catch (\Exception $e) {
      return NULL;
    }
    return $wid !== FALSE && $wid !== NULL ? (int) $wid : NULL;
  }

  /**
   * Restricts a query to the entries this analyzer reads.
   *
   * Leaves out the entries beyond the dblog row limit and those matching an
   * ignore pattern.
   *
   * @param \Drupal\Core\Database\Query\SelectInterface $query
   *   A query on the watchdog table aliased as 'w'.
   */
  protected function addEntryConditions(SelectInterface $query): void {
    if ($this->minWid !== NULL) {
      $query->condition('w.wid', $this->minWid, '>=');
    }
    foreach ($this->getIgnorePatterns() as $pattern) {
      $query->condition('w.message', '%' . $pattern . '%', 'NOT LIKE');
      if ($this->canMatchVariables()) {
        $query->condition('w.variables', '%' . $pattern . '%', 'NOT LIKE');
      }
    }
  }

  /**
   * Fetches the oldest and newest watchdog timestamps in a single query.
   *
   * Returns raw integer timestamps and lets the render layer apply the site
   * timezone and locale via DateFormatterInterface.
   *
   * @return array{oldest: ?int, newest: ?int}
   *   Unix timestamps, or NULL when unavailable.
   */
  protected function fetchLogAge(): array {
    $age = ['oldest' => NULL, 'newest' => NULL];
    try {
      $query = $this->database->select('watchdog', 'w');
      $query->addExpression('MIN([w].[timestamp])', 'oldest');
      $query->addExpression('MAX([w].[timestamp])', 'newest');
      $this->addEntryConditions($query);
      $result = $query->execute();
      $row = $result !== NULL ? $result->fetchObject() : NULL;
      if ($row !== NULL && $row !== FALSE) {
        $age['oldest'] = !empty($row->oldest) ? (int) $row->oldest : NULL;
        $age['newest'] = !empty($row->newest) ? (int) $row->newest : NULL;
      }
    }
    catch (\Exception $e) {
      // Table missing.
    }
    return $age;
  }

  /**
   * Builds the overview content (no detail queries).
   *
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildOverviewContent(array $data): array {
    $bucket_stats = $data['bucket_stats'] ?? $this->buildEmptyBucketStatsAll();
    $bucket_scores = $data['bucket_scores'] ?? [];
    $log_age = $data['log_age'] ?? [];

    $headers = [
      $this->ui->header((string) $this->t('Period')),
      $this->ui->header((string) $this->t('Weight'), 'right'),
      $this->ui->header((string) $this->t('Score'), 'right'),
      $this->ui->header((string) $this->t('Total'), 'right'),
      $this->ui->header((string) $this->t('Errors'), 'right'),
      $this->ui->header((string) $this->t('Warnings'), 'right'),
      $this->ui->header((string) $this->t('404s'), 'right'),
    ];

    $rows = [];
    foreach (self::BUCKET_WEIGHTS as $bucket_id => $weight) {
      $stats = $bucket_stats[$bucket_id] ?? $this->buildEmptyBucketStats();
      $score = (int) ($bucket_scores[$bucket_id]['total'] ?? 100);
      $errors = (int) $stats['php_errors']['errors'] + (int) $stats['log_errors']['errors'];
      $warnings = (int) $stats['php_errors']['warnings'] + (int) $stats['log_errors']['warnings'];

      $rows[] = $this->ui->row([
        $this->ui->cell($this->getBucketLabel($bucket_id)),
        $this->ui->cell($weight . '%', ['align' => 'right']),
        $this->ui->cell((string) $score, ['align' => 'right']),
        $this->ui->cell(number_format((int) $stats['total']), ['align' => 'right']),
        $this->ui->cell(number_format($errors), ['align' => 'right']),
        $this->ui->cell(number_format($warnings), ['align' => 'right']),
        $this->ui->cell(number_format((int) $stats['not_found']), ['align' => 'right']),
      ]);
    }

    $build = ['summary' => $this->ui->table($headers, $rows)];

    if (!empty($log_age['oldest']) && !empty($log_age['newest'])) {
      $build['log_age'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Logs span from @oldest to @newest.', [
          '@oldest' => $this->dateFormatter->format((int) $log_age['oldest'], 'short'),
          '@newest' => $this->dateFormatter->format((int) $log_age['newest'], 'short'),
        ]),
      ];
    }

    return $build;
  }

  /**
   * Builds the content for a bucket tab.
   *
   * @param string $bucket_id
   *   Bucket identifier.
   * @param array<string, mixed> $data
   *   Analysis data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBucketContent(string $bucket_id, array $data): array {
    $bucket_stats = $data['bucket_stats'][$bucket_id] ?? $this->buildEmptyBucketStats();
    $bucket_score = $data['bucket_scores'][$bucket_id] ?? ['total' => 100, 'sub_scores' => []];
    $details = $data['details'] ?? [];
    $sub_scores = $bucket_score['sub_scores'] ?? [];

    return [
      'header' => $this->buildBucketHeader($bucket_id, $bucket_stats, $bucket_score),
      'php_errors' => $this->buildPhpErrorsSection(
        $details['php_errors'][$bucket_id] ?? [],
        (int) ($sub_scores['php_errors'] ?? 100),
      ),
      'log_errors' => $this->buildLogErrorsSection(
        $details['log_errors'][$bucket_id] ?? [],
        (int) ($sub_scores['log_errors'] ?? 100),
      ),
      'not_found' => $this->buildNotFoundSection(
        $details['not_found'][$bucket_id] ?? [],
        (int) ($sub_scores['not_found'] ?? 100),
      ),
      'security' => $this->buildSecuritySection(
        $details['security'][$bucket_id] ?? [],
        (int) ($sub_scores['security'] ?? 100),
      ),
      'severity' => $this->buildSeveritySection(
        $bucket_stats,
        (int) ($sub_scores['log_health'] ?? 100),
      ),
    ];
  }

  /**
   * Builds the bucket header showing total + sub-scores.
   *
   * @param string $bucket_id
   *   Bucket identifier.
   * @param array<string, mixed> $stats
   *   Bucket stats.
   * @param array<string, mixed> $score
   *   Bucket score (with 'total' and 'sub_scores').
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildBucketHeader(string $bucket_id, array $stats, array $score): array {
    return [
      'summary' => [
        '#type' => 'inline_template',
        '#template' => '<p>{{ summary }}</p>',
        '#context' => [
          'summary' => $this->t('Bucket score: @score/100 — @total log entries in this period (analyzer weight @weight%).', [
            '@score' => (int) ($score['total'] ?? 100),
            '@total' => number_format((int) $stats['total']),
            '@weight' => self::BUCKET_WEIGHTS[$bucket_id] ?? 0,
          ]),
        ],
      ],
    ];
  }

  /**
   * Returns the severity level for a section based on its counters.
   *
   * @param array<string, int> $counters
   *   Counters with 'errors', 'warnings', 'notices'.
   *
   * @return string
   *   One of error / warning / notice / success.
   */
  protected function severityFromCounters(array $counters): string {
    if (($counters['errors'] ?? 0) > 0) {
      return 'error';
    }
    if (($counters['warnings'] ?? 0) > 0) {
      return 'warning';
    }
    if (($counters['notices'] ?? 0) > 0) {
      return 'notice';
    }
    return 'success';
  }

  /**
   * Builds the section options array used by every sub-section.
   *
   * @param int $sub_score
   *   The sub-score for the score circle.
   * @param array<string, int> $counters
   *   Counters with 'errors', 'warnings', 'notices'.
   *
   * @return array<string, mixed>
   *   Options for AuditComponentBuilder::section().
   */
  protected function buildSubSectionOptions(int $sub_score, array $counters): array {
    return [
      'open' => FALSE,
      'severity' => $this->severityFromCounters($counters),
      'score' => $this->ui->score($sub_score, '', 'small'),
      'counters' => ['#markup' => $this->ui->counterBadges($counters)],
    ];
  }

  /**
   * Builds the PHP errors section for a bucket.
   *
   * @param array<int, array<string, mixed>> $php_errors
   *   PHP error entries.
   * @param int $sub_score
   *   The sub-score for the score circle.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildPhpErrorsSection(array $php_errors, int $sub_score): array {
    $errors = 0;
    $warnings = 0;
    foreach ($php_errors as $entry) {
      if (($entry['severity'] ?? '') === 'Error') {
        $errors++;
      }
      else {
        $warnings++;
      }
    }
    $counters = ['errors' => $errors, 'warnings' => $warnings, 'notices' => 0];

    if (empty($php_errors)) {
      $content = ['#markup' => '<p>' . $this->t('No PHP errors or warnings in this period.') . '</p>'];
    }
    else {
      $headers = [
        $this->ui->header((string) $this->t('Error Message')),
        $this->ui->header((string) $this->t('Severity')),
        $this->ui->header((string) $this->t('Count'), 'right'),
      ];
      $rows = [];
      foreach ($php_errors as $error) {
        $severity_status = ($error['severity'] ?? '') === 'Error' ? 'error' : 'warning';
        $rows[] = $this->ui->row([
          $this->ui->cell(Html::escape((string) ($error['message'] ?? ''))),
          $this->ui->cell($this->ui->badge($error['severity'] ?? 'Unknown', $severity_status)),
          $this->ui->cell(number_format((int) ($error['count'] ?? 0)), ['align' => 'right']),
        ], $severity_status);
      }
      $content = $this->ui->table($headers, $rows);
    }

    return $this->ui->section(
      (string) $this->t('PHP Errors & Warnings'),
      $content,
      $this->buildSubSectionOptions($sub_score, $counters),
    );
  }

  /**
   * Builds the log errors section for a bucket (grouped by type).
   *
   * @param array<string, array<int, array<string, mixed>>> $log_errors
   *   Grouped log error entries.
   * @param int $sub_score
   *   The sub-score for the score circle.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildLogErrorsSection(array $log_errors, int $sub_score): array {
    $errors = 0;
    $warnings = 0;
    foreach ($log_errors as $entries) {
      foreach ($entries as $entry) {
        if (($entry['severity'] ?? '') === 'Error') {
          $errors++;
        }
        else {
          $warnings++;
        }
      }
    }
    $counters = ['errors' => $errors, 'warnings' => $warnings, 'notices' => 0];

    if (empty($log_errors)) {
      $content = ['#markup' => '<p>' . $this->t('No non-PHP log errors or warnings in this period.') . '</p>'];
    }
    else {
      $content = [];
      foreach ($log_errors as $type => $entries) {
        $content[$type] = $this->buildLogErrorsTypeSection((string) $type, $entries);
      }
    }

    return $this->ui->section(
      (string) $this->t('Log Errors & Warnings'),
      $content,
      $this->buildSubSectionOptions($sub_score, $counters),
    );
  }

  /**
   * Builds a per-type details section inside the log errors block.
   *
   * @param string $type
   *   Watchdog type.
   * @param array<int, array<string, mixed>> $entries
   *   Entries for the type.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildLogErrorsTypeSection(string $type, array $entries): array {
    $errors = 0;
    $warnings = 0;
    foreach ($entries as $entry) {
      if (($entry['severity'] ?? '') === 'Error') {
        $errors++;
      }
      else {
        $warnings++;
      }
    }
    $title = match (TRUE) {
      $errors > 0 && $warnings > 0 => $this->t('@type (@errors errors, @warnings warnings)', [
        '@type' => ucfirst($type),
        '@errors' => $errors,
        '@warnings' => $warnings,
      ]),
      $errors > 0 => $this->t('@type (@errors errors)', [
        '@type' => ucfirst($type),
        '@errors' => $errors,
      ]),
      $warnings > 0 => $this->t('@type (@warnings warnings)', [
        '@type' => ucfirst($type),
        '@warnings' => $warnings,
      ]),
      default => ucfirst($type),
    };

    $headers = [
      $this->ui->header((string) $this->t('Message')),
      $this->ui->header((string) $this->t('Severity')),
      $this->ui->header((string) $this->t('Count'), 'right'),
    ];
    $rows = [];
    foreach ($entries as $entry) {
      $severity_status = ($entry['severity'] ?? '') === 'Error' ? 'error' : 'warning';
      $rows[] = $this->ui->row([
        $this->ui->cell(Html::escape((string) ($entry['message'] ?? ''))),
        $this->ui->cell($this->ui->badge($entry['severity'] ?? 'Unknown', $severity_status)),
        $this->ui->cell(number_format((int) ($entry['count'] ?? 0)), ['align' => 'right']),
      ], $severity_status);
    }
    return [
      '#type' => 'details',
      '#title' => $title,
      '#open' => FALSE,
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds the not-found section for a bucket.
   *
   * @param array<int, array<string, mixed>> $not_found
   *   Not-found entries.
   * @param int $sub_score
   *   The sub-score for the score circle.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildNotFoundSection(array $not_found, int $sub_score): array {
    // One notice per distinct 404 URL group, matching the analyzer's
    // items-per-finding model used by the bucket parent badge and the
    // listing-page totals.
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => count($not_found)];

    if (empty($not_found)) {
      $content = ['#markup' => '<p>' . $this->t('No 404 errors in this period.') . '</p>'];
    }
    else {
      $headers = [
        $this->ui->header((string) $this->t('URL')),
        $this->ui->header((string) $this->t('Count'), 'right'),
      ];
      $rows = [];
      foreach ($not_found as $error) {
        $rows[] = $this->ui->row([
          $this->ui->cell(Html::escape((string) ($error['url'] ?? ''))),
          $this->ui->cell(number_format((int) ($error['count'] ?? 0)), ['align' => 'right']),
        ]);
      }
      $content = $this->ui->table($headers, $rows);
    }

    return $this->ui->section(
      (string) $this->t('404 Errors'),
      $content,
      $this->buildSubSectionOptions($sub_score, $counters),
    );
  }

  /**
   * Builds the security section for a bucket.
   *
   * @param array<int, array<string, mixed>> $issues
   *   Security entries.
   * @param int $sub_score
   *   The sub-score for the score circle.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildSecuritySection(array $issues, int $sub_score): array {
    // One notice per distinct security entry group, matching the analyzer's
    // items-per-finding model used by the bucket parent badge and the
    // listing-page totals.
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => count($issues)];

    if (empty($issues)) {
      $content = ['#markup' => '<p>' . $this->t('No security entries in this period.') . '</p>'];
    }
    else {
      $headers = [
        $this->ui->header((string) $this->t('Type')),
        $this->ui->header((string) $this->t('Message')),
        $this->ui->header((string) $this->t('Count'), 'right'),
      ];
      $rows = [];
      foreach ($issues as $issue) {
        $rows[] = $this->ui->row([
          $this->ui->cell(Html::escape((string) ($issue['type'] ?? ''))),
          $this->ui->cell(Html::escape((string) ($issue['message'] ?? ''))),
          $this->ui->cell(number_format((int) ($issue['count'] ?? 0)), ['align' => 'right']),
        ]);
      }
      $content = $this->ui->table($headers, $rows);
    }

    return $this->ui->section(
      (string) $this->t('Security'),
      $content,
      $this->buildSubSectionOptions($sub_score, $counters),
    );
  }

  /**
   * Builds the severity breakdown table for a bucket.
   *
   * @param array<string, mixed> $stats
   *   Bucket stats.
   * @param int $sub_score
   *   The sub-score for the score circle.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildSeveritySection(array $stats, int $sub_score): array {
    $by_severity = $stats['by_severity'] ?? [];
    // This card is informational: it reports the severity distribution of
    // every watchdog row in the period, not a list of findings. Surfacing
    // RFC-5424 counts as error/warning/notice badges would contradict the
    // bucket parent badge (which counts findings, not occurrences). Passing
    // zero severities + a non-zero total renders an "@count analyzed"
    // badge instead.
    $counters = [
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
      'total' => array_sum(array_map('intval', $by_severity)),
    ];

    if (empty($by_severity)) {
      $content = ['#markup' => '<p>' . $this->t('No severity data for this period.') . '</p>'];
    }
    else {
      $total = max(1, (int) ($stats['total'] ?? 1));
      $headers = [
        $this->ui->header((string) $this->t('Severity')),
        $this->ui->header((string) $this->t('Count'), 'right'),
        $this->ui->header((string) $this->t('Percentage'), 'right'),
      ];
      $rows = [];
      foreach ($by_severity as $severity => $count) {
        $percentage = round(($count / $total) * 100, 1);
        $severity_status = match ($severity) {
          'Emergency', 'Alert', 'Critical', 'Error' => 'error',
          'Warning' => 'warning',
          'Notice' => 'notice',
          default => NULL,
        };
        $rows[] = $this->ui->row([
          $this->ui->cell($this->ui->badge($severity, $severity_status ?? 'neutral')),
          $this->ui->cell(number_format((int) $count), ['align' => 'right']),
          $this->ui->cell($percentage . '%', ['align' => 'right']),
        ], $severity_status);
      }
      $content = $this->ui->table($headers, $rows);
    }

    return $this->ui->section(
      (string) $this->t('Severity breakdown'),
      $content,
      $this->buildSubSectionOptions($sub_score, $counters),
    );
  }

  /**
   * Truncates a message to a maximum length, stripping HTML.
   *
   * Uses multibyte-safe functions so UTF-8 watchdog messages (translated
   * strings, non-ASCII user content) are not corrupted at the cut boundary.
   */
  protected function truncateMessage(string $message, int $max_length): string {
    $message = strip_tags($message);
    if (mb_strlen($message) > $max_length) {
      return mb_substr($message, 0, $max_length - 3) . '...';
    }
    return $message;
  }

  /**
   * Markup classes allowed when unserializing watchdog variables.
   *
   * Drupal core may store FormattableMarkup / TranslatableMarkup / Markup
   * placeholders inside the watchdog 'variables' column. Anything else is
   * rejected to avoid object-instantiation gadgets in untrusted data.
   */
  protected const ALLOWED_VARIABLE_CLASSES = [
    'Drupal\Component\Render\FormattableMarkup',
    'Drupal\Core\StringTranslation\TranslatableMarkup',
    'Drupal\Core\Render\Markup',
  ];

  /**
   * Formats a watchdog message by substituting its serialized variables.
   *
   * Returns the raw message if variables can't be parsed. Object placeholders
   * outside the allow-list become __PHP_Incomplete_Class instances and are
   * silently dropped from the substitution map.
   */
  protected function formatWatchdogMessage(string $message, ?string $serialized_variables): string {
    if (empty($serialized_variables)) {
      return $message;
    }
    try {
      // Malformed input makes unserialize() emit an E_WARNING (not an
      // exception) and return FALSE; suppress it and rely on the is_array()
      // guard below, since invalid serialized data is an expected case here.
      // audit-ignore-next-line: INSECURE_UNSERIALIZE -- class allow-list.
      $variables = @unserialize($serialized_variables, [
        'allowed_classes' => self::ALLOWED_VARIABLE_CLASSES,
      ]);
    }
    catch (\Throwable $e) {
      return $message;
    }
    if (!is_array($variables)) {
      return $message;
    }

    $safe = [];
    foreach ($variables as $key => $value) {
      if (is_string($value)) {
        $safe[$key] = $value;
      }
      elseif ($value instanceof \Stringable) {
        $safe[$key] = (string) $value;
      }
      elseif (is_scalar($value)) {
        $safe[$key] = (string) $value;
      }
    }
    return strtr($message, $safe);
  }

}
