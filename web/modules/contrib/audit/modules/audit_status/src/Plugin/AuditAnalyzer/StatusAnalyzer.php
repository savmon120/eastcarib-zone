<?php

declare(strict_types=1);

namespace Drupal\audit_status\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\system\SystemManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Database\StatementInterface;

/**
 * Analyzes Drupal system status.
 */
#[AuditAnalyzer(
  id: 'status',
  label: new TranslatableMarkup('Status Audit'),
  description: new TranslatableMarkup('Analyzes PHP version, Drupal version, database version, and system status.'),
  menu_title: new TranslatableMarkup('Status'),
  output_directory: 'status',
  weight: 4,
)]
class StatusAnalyzer extends AuditAnalyzerBase {

  /**
   * Requirement severity levels as integers.
   *
   * Mirror the int-backed values of
   * \Drupal\Core\Extension\Requirement\RequirementSeverity (added in Drupal
   * 11.2) and the legacy REQUIREMENT_* constants (removed in Drupal 12). They
   * are declared locally so severity comparisons work identically on every
   * supported core version (^10.2 || ^11 || ^12) without referencing either
   * the version-specific enum or the deprecated constants.
   *
   * @see \Drupal\Core\Extension\Requirement\RequirementSeverity
   */
  private const SEVERITY_OK = 0;
  private const SEVERITY_WARNING = 1;
  private const SEVERITY_ERROR = 2;

  /**
   * PHP compatibility matrix: Drupal version => [supported PHP versions].
   *
   * @see https://www.drupal.org/docs/system-requirements/php-requirements
   */
  protected const PHP_COMPATIBILITY = [
    '10.3' => ['8.1', '8.2', '8.3'],
    '10.4' => ['8.1', '8.2', '8.3', '8.4'],
    '10.5' => ['8.1', '8.2', '8.3', '8.4'],
    '10.6' => ['8.1', '8.2', '8.3', '8.4'],
    '11.0' => ['8.3'],
    '11.1' => ['8.3', '8.4'],
    '11.2' => ['8.3', '8.4'],
    '11.3' => ['8.3', '8.4', '8.5'],
    '11.4' => ['8.3', '8.4', '8.5'],
    '12.0' => ['8.5'],
    '12.1' => ['8.5', '8.6'],
  ];

  /**
   * MySQL/MariaDB minimum versions by Drupal major version.
   *
   * @see https://www.drupal.org/docs/system-requirements/database-server-requirements
   */
  protected const MYSQL_REQUIREMENTS = [
    '10' => ['mysql' => '5.7.8', 'mariadb' => '10.3.7'],
    '11' => ['mysql' => '8.0.0', 'mariadb' => '10.6.0'],
    '12' => ['mysql' => '8.0.0', 'mariadb' => '10.11.0'],
  ];

  /**
   * PostgreSQL minimum versions by Drupal major version.
   *
   * @see https://www.drupal.org/docs/system-requirements/database-server-requirements
   */
  protected const PGSQL_REQUIREMENTS = [
    '10' => '12.0',
    '11' => '16.0',
    '12' => '18.0',
  ];

  /**
   * SQLite minimum versions by Drupal major version.
   *
   * @see https://www.drupal.org/docs/system-requirements/database-server-requirements
   */
  protected const SQLITE_REQUIREMENTS = [
    '10' => '3.26',
    '11' => '3.45',
    '12' => '3.45',
  ];

  /**
   * Recommended PHP configuration for Drupal.
   *
   * Each entry: directive => [recommended, severity, category, description].
   * - 'min': value must be >= recommended (numeric comparison).
   * - 'exact': value must match exactly (on/off, 0/1).
   * - 'max': value must be <= recommended.
   */
  /**
   * Impact weights for scoring: how many points a failed check deducts.
   *
   * - critical: Drupal breaks or becomes unusable without this (40 pts).
   * - high: Major performance or security risk (20 pts).
   * - medium: Significant improvement recommended (10 pts).
   * - low: Nice-to-have optimization (5 pts).
   */
  protected const IMPACT_POINTS = [
    'critical' => 40,
    'high' => 20,
    'medium' => 10,
    'low' => 5,
  ];

  /**
   * Prime numbers used internally by OPcache for max_accelerated_files.
   *
   * OPcache uses a hash table to store cached scripts. The actual number
   * of slots is the first prime from this set that is >= the configured
   * value of opcache.max_accelerated_files. For example, setting the
   * directive to 10000 results in an effective maximum of 16229 slots.
   *
   * @see https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.max-accelerated-files
   */
  protected const OPCACHE_PRIME_SLOTS = [
    223, 463, 983, 1979, 3907, 7963, 16229, 32531,
    65407, 130987, 262237, 524521, 1048793,
  ];

  /**
   * Warning threshold percentage for OPcache resource usage.
   *
   * When usage exceeds this percentage, a warning is emitted.
   */
  protected const OPCACHE_USAGE_WARNING_THRESHOLD = 90;

  /**
   * Warning threshold for realpath cache usage percentage.
   *
   * At 70% usage, the cache is filling up and should be monitored.
   */
  protected const REALPATH_CACHE_WARNING_THRESHOLD = 70;

  /**
   * Critical threshold for realpath cache usage percentage.
   *
   * At 85% usage, the cache is nearly full and realpath_cache_size should
   * be increased immediately (recommend doubling the current value).
   */
  protected const REALPATH_CACHE_CRITICAL_THRESHOLD = 85;

  protected const PHP_RECOMMENDED_CONFIG = [
    // ---------------------------------------------------------------
    // OPcache settings.
    // ---------------------------------------------------------------
    'opcache.enable' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'error',
      'impact' => 'critical',
      'category' => 'opcache',
      'label' => 'OPcache Enable',
      'description' => 'OPcache must be enabled to avoid recompiling PHP files on every request. Without it, Drupal is 2–5× slower because every page load parses thousands of PHP files from scratch.',
    ],
    'opcache.memory_consumption' => [
      'recommended' => 128,
      'comparison' => 'min',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'opcache',
      'label' => 'OPcache Memory',
      'description' => 'Drupal core plus contrib modules typically consume 80–120 MB of OPcache memory. At least 128 MB is needed to cache all scripts; otherwise OPcache evicts entries and triggers costly recompilations.',
      'unit' => 'MB',
    ],
    'opcache.max_accelerated_files' => [
      'recommended' => 20000,
      'comparison' => 'min',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'opcache',
      'label' => 'OPcache Max Files',
      'description' => 'A typical Drupal site has 10,000–15,000 PHP files. Important: OPcache does NOT use this value directly — it rounds up to the next prime from an internal set {223, 463, 983, …, 16229, 32531, …, 1048793}. For example, setting 10000 gives you 16229 effective slots (which may not be enough), while setting 20000 gives you 32531 effective slots. The runtime status below shows the actual effective limit and current usage.',
    ],
    'opcache.interned_strings_buffer' => [
      'recommended' => 16,
      'comparison' => 'min',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'opcache',
      'label' => 'OPcache Interned Strings',
      'description' => 'Drupal uses many repeated strings for class names, annotations, service IDs, and route definitions. A 16 MB buffer allows PHP to deduplicate these strings in shared memory, reducing per-worker memory usage across PHP-FPM processes.',
      'unit' => 'MB',
    ],
    'opcache.save_comments' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'error',
      'impact' => 'critical',
      'category' => 'opcache',
      'label' => 'OPcache Save Comments',
      'description' => 'Drupal relies on PHP attributes and legacy annotations for plugin discovery (Blocks, Fields, Views handlers, etc.). Disabling save_comments strips these from the opcode cache and breaks the entire plugin system.',
    ],
    'opcache.validate_timestamps' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'opcache',
      'label' => 'OPcache Validate Timestamps',
      'description' => 'When enabled (1), OPcache checks if files have changed on disk every revalidate_freq seconds. In production, setting this to 0 gives a small performance boost but requires a PHP-FPM restart or opcache_reset() after every deployment. Most Drupal hosting keeps it at 1 for safer deployments.',
      'informational' => TRUE,
    ],
    'opcache.revalidate_freq' => [
      'recommended' => 60,
      'comparison' => 'min',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'opcache',
      'label' => 'OPcache Revalidate Frequency',
      'description' => 'Controls how often (in seconds) OPcache checks files for changes. The default of 2 seconds is suitable for development but wastes stat() calls in production. Set to 60 or higher on production servers where deployments are infrequent.',
      'unit' => 's',
    ],
    'opcache.enable_file_override' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'opcache',
      'label' => 'OPcache File Override',
      'description' => 'When enabled, file_exists(), is_file(), and is_readable() use the opcode cache instead of hitting the filesystem. Drupal calls these functions frequently during module and theme discovery, so enabling this reduces I/O overhead.',
    ],

    // ---------------------------------------------------------------
    // Resource limits.
    // ---------------------------------------------------------------
    'memory_limit' => [
      // -1 means no limit.
      'unlimited' => '-1',
      'recommended' => '256M',
      'comparison' => 'min_bytes',
      'severity' => 'warning',
      'impact' => 'high',
      'category' => 'limits',
      'label' => 'Memory Limit',
      'description' => 'Drupal with Views, Paragraphs, Media Library, and contrib modules can easily consume 128–200 MB per request. Complex pages, cron jobs, and batch operations often exceed 128 MB. A 256 MB limit prevents fatal "Allowed memory size exhausted" errors that crash page loads silently.',
    ],
    'max_execution_time' => [
      // 0 means no limit.
      'unlimited' => '0',
      'recommended' => 30,
      'comparison' => 'min',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'limits',
      'label' => 'Max Execution Time',
      'description' => 'Drupal cron tasks, batch operations, and complex Views queries need at least 30 seconds. Below this, long-running operations get killed mid-execution, potentially leaving the site in an inconsistent state. Values above 300 seconds are also risky because a hung script can block a PHP-FPM worker indefinitely.',
      'unit' => 's',
    ],
    'max_input_time' => [
      // -1 means the max_execution_time value is used.
      'inherit' => ['-1' => 'max_execution_time'],
      'recommended' => 60,
      'comparison' => 'min',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'limits',
      'label' => 'Max Input Time',
      'description' => 'Time limit for parsing input data (POST body, file uploads). Drupal forms with media uploads or large Paragraphs structures need sufficient time to receive all data before PHP starts processing. The value -1 means it inherits from max_execution_time.',
      'unit' => 's',
    ],
    'max_input_vars' => [
      'recommended' => 5000,
      'comparison' => 'min',
      'severity' => 'error',
      'impact' => 'high',
      'category' => 'limits',
      'label' => 'Max Input Vars',
      'description' => 'Drupal forms with Paragraphs, inline entity forms, Field Groups, and translations can easily generate 2,000–3,000+ form variables. The default of 1000 causes PHP to silently truncate form data — Drupal receives incomplete submissions without any visible error, leading to lost content and corrupted entities. This is one of the most common "invisible" bugs in Drupal production sites.',
    ],
    'upload_max_filesize' => [
      'recommended' => '32M',
      'comparison' => 'min_bytes',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'limits',
      'label' => 'Upload Max Filesize',
      'description' => 'Maximum size for a single uploaded file. Drupal Media Library and file fields respect this PHP limit independently of any Drupal-level file size setting. If users need to upload high-resolution images, PDFs, or videos, this value should match your content needs.',
    ],
    'post_max_size' => [
      'recommended' => '48M',
      'comparison' => 'min_bytes',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'limits',
      'label' => 'POST Max Size',
      'description' => 'Maximum size of the entire POST request body, including all uploaded files and form fields combined. This must be larger than upload_max_filesize — otherwise file uploads fail silently. A good rule is post_max_size = upload_max_filesize + 16 MB to allow room for form data alongside the file.',
    ],

    // ---------------------------------------------------------------
    // Realpath cache settings.
    // ---------------------------------------------------------------
    'realpath_cache_size' => [
      'recommended' => '4096K',
      'comparison' => 'min_bytes',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'realpath',
      'label' => 'Realpath Cache Size',
      'description' => 'Drupal includes thousands of PHP files per request via autoloading. Each include resolves the file path through the filesystem (following symlinks, checking directories). A 4 MB realpath cache keeps these resolved paths in memory, avoiding thousands of redundant stat() system calls per request.',
    ],
    'realpath_cache_ttl' => [
      'recommended' => 300,
      'comparison' => 'min',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'realpath',
      'label' => 'Realpath Cache TTL',
      'description' => 'How long resolved file paths stay cached. In production, files rarely move or change between deployments, so a 300-second (5 minute) TTL is safe. The default of 120 seconds causes unnecessary filesystem re-validation.',
      'unit' => 's',
    ],

    // ---------------------------------------------------------------
    // Error handling (production readiness).
    // ---------------------------------------------------------------
    'display_errors' => [
      'recommended' => '0',
      'comparison' => 'exact',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'error_handling',
      'label' => 'Display Errors',
      'description' => 'When enabled, PHP errors are shown directly in the browser response. In production this leaks sensitive information: internal file paths, database table names, SQL fragments, and stack traces. Attackers use this information to map the application structure and find vulnerabilities.',
    ],
    'display_startup_errors' => [
      'recommended' => '0',
      'comparison' => 'exact',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'error_handling',
      'label' => 'Display Startup Errors',
      'description' => 'Shows errors that occur during PHP startup (extension loading, ini parsing). These errors expose server configuration details. In production they should go to logs, not to the browser.',
    ],
    'log_errors' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'error_handling',
      'label' => 'Log Errors',
      'description' => 'Errors must be logged to a file for debugging and monitoring. Without error logging, PHP errors vanish silently — Drupal may malfunction without any trace for developers to diagnose. Combined with display_errors=Off, this ensures errors are captured but not exposed to users.',
    ],

    // ---------------------------------------------------------------
    // Security settings.
    // ---------------------------------------------------------------
    'expose_php' => [
      'recommended' => '0',
      'comparison' => 'exact',
      'severity' => 'warning',
      'impact' => 'low',
      'category' => 'security',
      'label' => 'Expose PHP',
      'description' => 'Adds an "X-Powered-By: PHP/x.x.x" header to every HTTP response. This reveals the exact PHP version to anyone inspecting headers, helping attackers target known vulnerabilities for that version.',
    ],
    'allow_url_include' => [
      'recommended' => '0',
      'comparison' => 'exact',
      'severity' => 'error',
      'impact' => 'critical',
      'category' => 'security',
      'label' => 'Allow URL Include',
      'description' => 'Allows include/require to load PHP code from remote URLs. This creates a Remote File Inclusion (RFI) attack vector — an attacker who controls any user input used in an include path can execute arbitrary PHP code on your server. Drupal does not need this feature.',
    ],
    // session.cookie_httponly and session.use_only_cookies are not checked:
    // DrupalKernel sets both on every web request, so their php.ini values
    // never apply to Drupal sessions. session.use_strict_mode is not checked
    // either: Drupal's SessionManager extends Symfony's NativeSessionStorage,
    // which always enables it at runtime.
    'session.cookie_secure' => [
      'recommended' => '1',
      'comparison' => 'exact',
      'severity' => 'warning',
      'impact' => 'high',
      'category' => 'security',
      'label' => 'Session Cookie Secure',
      'description' => 'Ensures the session cookie is only sent over HTTPS connections. Without this flag, if a user visits any HTTP page (even briefly), the session cookie is transmitted in plaintext and can be intercepted via network sniffing or a man-in-the-middle attack.',
      'conditional' => 'https_only',
    ],
    'session.cookie_samesite' => [
      'recommended' => 'Lax',
      'comparison' => 'exact_string',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'security',
      'label' => 'Session Cookie SameSite',
      // Drupal sets it from the session.storage.options container parameter.
      'source' => 'session_storage_options',
      'description' => 'Controls whether cookies are sent with cross-site requests. "Lax" prevents the session cookie from being sent in cross-origin POST requests, mitigating CSRF attacks. "Strict" is more secure but can break legitimate cross-site login flows. "None" offers no protection.',
    ],
  ];

  /**
   * PHP extensions required or recommended for Drupal.
   *
   * Each entry: extension => [required, description].
   */
  protected const PHP_RECOMMENDED_EXTENSIONS = [
    'opcache' => [
      'required' => FALSE,
      'severity' => 'warning',
      'impact' => 'critical',
      'description' => 'Dramatically improves PHP performance by caching compiled bytecode. Without it Drupal is 2-5x slower.',
    ],
    'apcu' => [
      'required' => FALSE,
      'severity' => 'warning',
      'impact' => 'medium',
      'description' => 'Provides fast in-memory key/value cache for frequently accessed data. Recommended for Drupal performance.',
    ],
    'gd' => [
      'required' => TRUE,
      'severity' => 'error',
      'impact' => 'critical',
      'description' => 'Required for image manipulation (thumbnails, image styles). Drupal cannot generate derivatives without it.',
      'alternative' => 'imagick',
    ],
    'mbstring' => [
      'required' => TRUE,
      'severity' => 'error',
      'impact' => 'critical',
      'description' => 'Required for multibyte string handling. Without it Drupal cannot process UTF-8 content correctly.',
    ],
    'curl' => [
      'required' => TRUE,
      'severity' => 'error',
      'impact' => 'critical',
      'description' => 'Required for HTTP requests (API integrations, update checks, module installation).',
    ],
    'intl' => [
      'required' => FALSE,
      'severity' => 'warning',
      'impact' => 'medium',
      'description' => 'Recommended for internationalization, transliteration, and locale support.',
    ],
    'sodium' => [
      'required' => FALSE,
      'severity' => 'notice',
      'impact' => 'low',
      'description' => 'Provides modern cryptographic operations used by Drupal core.',
    ],
  ];

  /**
   * PHP directives displayed for informational purposes only.
   *
   * These are not scored — they provide context for the auditor.
   * Each entry: directive => [label, description, category, formatter].
   */
  protected const PHP_INFORMATIONAL_CONFIG = [
    'session.cookie_lifetime' => [
      'label' => 'Session Cookie Lifetime',
      'category' => 'security',
      'description' => 'How long (in seconds) the session cookie lives. A value of 0 means it expires when the browser closes (safest). Any positive value keeps the session alive even after the user leaves, increasing the window for session hijacking on shared computers.',
    ],
    'error_reporting' => [
      'label' => 'Error Reporting Level',
      'category' => 'error_handling',
      'description' => 'Controls which PHP errors are reported. E_ALL (32767) reports everything, which is ideal for development. In production, errors should be logged but not displayed — see display_errors and log_errors directives.',
      'formatter' => 'error_reporting',
    ],
    'disable_functions' => [
      'label' => 'Disabled Functions',
      'category' => 'security',
      'description' => 'Lists PHP functions disabled by the server administrator. Disabling dangerous functions like exec(), system(), shell_exec(), passthru(), and popen() reduces the attack surface if an attacker achieves code execution. Drupal core does not require these functions, though some contrib modules (e.g. backup, migration) may.',
    ],
    'open_basedir' => [
      'label' => 'Open Basedir',
      'category' => 'security',
      'description' => 'Restricts which directories PHP can access. When configured, PHP cannot read, write, or include files outside the listed directories. This limits the damage of a file inclusion or path traversal vulnerability to the allowed directories only.',
    ],
    'allow_url_fopen' => [
      'label' => 'Allow URL Fopen',
      'category' => 'security',
      'description' => 'Allows file functions (fopen, file_get_contents) to access remote URLs. Drupal needs this enabled for Composer operations, update status checks, and some API integrations. Unlike allow_url_include, this does not execute remote code — it only reads data.',
    ],
    'opcache.jit' => [
      'label' => 'OPcache JIT Compiler',
      'category' => 'opcache',
      'description' => 'The Just-In-Time compiler (PHP 8.0+) compiles PHP bytecode to native machine code at runtime. For Drupal, JIT provides modest gains (5–15%) on CPU-intensive operations like complex Views, token replacement, and serialization. The "tracing" mode is recommended. "disable" means JIT is completely off.',
    ],
    'opcache.jit_buffer_size' => [
      'label' => 'OPcache JIT Buffer Size',
      'category' => 'opcache',
      'description' => 'Amount of shared memory reserved for JIT-compiled machine code. If JIT is enabled but this is 0, no code gets compiled. 64 MB is a reasonable starting point for Drupal sites.',
    ],
  ];

  /**
   * Redo log check for MySQL 8.0.30+, replacing innodb_log_file_size.
   *
   * @var array<string, mixed>
   */
  protected const MYSQL_REDO_LOG_CAPACITY = [
    'recommended' => '256M',
    'comparison' => 'min_bytes',
    'severity' => 'notice',
    'impact' => 'medium',
    'category' => 'performance',
    'label' => 'InnoDB Redo Log Capacity',
    'description' => 'Total size of the InnoDB redo log (MySQL 8.0.30+, replacing innodb_log_file_size). A larger redo log improves write performance by allowing more changes to accumulate before a checkpoint flush; Drupal cron, batch imports and migrations generate heavy writes. The default of 100 MB causes frequent checkpoint stalls; 256 MB or more reduces these I/O spikes.',
  ];

  /**
   * MySQL/MariaDB variables to audit.
   *
   * Each entry: variable => [recommended, comparison, severity, impact,
   * category, label, description].
   *
   * Comparison types:
   * - 'min_bytes': value must be >= recommended (with byte parsing).
   * - 'min': numeric comparison >=.
   * - 'max': numeric comparison <=.
   * - 'exact': must match exactly.
   * - 'exact_string': case-insensitive string match.
   * - 'contains': value must contain the recommended string.
   * - 'informational': display only, no comparison.
   */
  protected const MYSQL_RECOMMENDED_CONFIG = [
    'innodb_buffer_pool_size' => [
      'recommended' => '256M',
      'comparison' => 'min_bytes',
      'severity' => 'warning',
      'impact' => 'high',
      'category' => 'performance',
      'label' => 'InnoDB Buffer Pool Size',
      'description' => 'The single most important MySQL tuning variable. Drupal stores all data in InnoDB tables — this buffer caches table data and indexes in RAM, avoiding disk reads. The default of 128 MB is far too small for most Drupal sites. On a dedicated database server, set this to 50–70% of available RAM. On a shared server, at least 256 MB is recommended.',
    ],
    'innodb_log_file_size' => [
      'recommended' => '128M',
      'comparison' => 'min_bytes',
      'severity' => 'notice',
      'impact' => 'medium',
      'category' => 'performance',
      'label' => 'InnoDB Log File Size',
      'description' => 'Size of each InnoDB redo log file. Larger logs improve write performance by allowing more changes to accumulate before a checkpoint flush. Drupal cron, batch imports, and content migrations generate heavy writes. The default (48 MB in older versions) causes frequent checkpoint stalls. 128 MB or higher reduces these I/O spikes.',
    ],
    'max_allowed_packet' => [
      'recommended' => '64M',
      'comparison' => 'min_bytes',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'performance',
      'label' => 'Max Allowed Packet',
      'description' => 'Maximum size of a single SQL packet (query + data). Drupal serializes large render arrays, cached pages, and entity data into cache tables — these can exceed the default 4 MB limit. When a packet is too large, the query fails silently and cached data is lost. 64 MB accommodates even large Views and Panels configurations.',
    ],
    'max_connections' => [
      'recommended' => 150,
      'comparison' => 'min',
      'severity' => 'notice',
      'impact' => 'medium',
      'category' => 'performance',
      'label' => 'Max Connections',
      'description' => 'Maximum number of simultaneous database connections. Each PHP-FPM worker holds one connection. If this value is less than the number of PHP workers, traffic spikes cause "Too many connections" errors and the site goes down. A typical setup needs max_connections ≥ PHP-FPM pm.max_children + 10 for cron and CLI.',
    ],
    'wait_timeout' => [
      'recommended' => 300,
      'comparison' => 'max',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'performance',
      'label' => 'Wait Timeout',
      'description' => 'Seconds before an idle connection is closed. The default of 28800 (8 hours) keeps connections open far longer than needed for web requests, wasting connection slots and memory. For web applications like Drupal, 300 seconds is sufficient — persistent connections are re-established quickly.',
      'unit' => 's',
    ],
    'slow_query_log' => [
      'recommended' => 'ON',
      'comparison' => 'exact_string',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'monitoring',
      'label' => 'Slow Query Log',
      'description' => 'Records queries that exceed long_query_time to a log file. Essential for identifying performance bottlenecks in Drupal — slow Views queries, unoptimized custom queries, and N+1 patterns. Without this log, you are blind to query performance problems.',
    ],
    'long_query_time' => [
      'recommended' => 2,
      'comparison' => 'max',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'monitoring',
      'label' => 'Long Query Time',
      'description' => 'Threshold (in seconds) for a query to be considered slow. The default of 10 seconds is far too high for web applications — a 3-second query already degrades user experience significantly. Set to 1–2 seconds to catch problematic queries before they impact site performance.',
      'unit' => 's',
    ],
    'sql_mode' => [
      'recommended' => 'STRICT_TRANS_TABLES',
      'comparison' => 'contains',
      'severity' => 'warning',
      'impact' => 'high',
      'category' => 'integrity',
      'label' => 'SQL Mode',
      'description' => 'Drupal requires STRICT_TRANS_TABLES in the SQL mode. Without strict mode, MySQL silently truncates data that is too long for a column, converts invalid dates to "0000-00-00", and inserts default values for missing NOT NULL columns — all without any error. This leads to data corruption that is difficult to detect and fix.',
    ],
    'character_set_server' => [
      'recommended' => 'utf8mb4',
      'comparison' => 'exact_string',
      'severity' => 'warning',
      'impact' => 'medium',
      'category' => 'integrity',
      'label' => 'Server Character Set',
      'description' => 'Drupal uses utf8mb4 (full 4-byte UTF-8) to support emoji, CJK characters, and all Unicode content. If the server default is "utf8" (which in MySQL is actually utf8mb3 — only 3 bytes), new tables may be created with the wrong character set, causing "Incorrect string value" errors when users enter emoji or special characters.',
    ],
    'collation_server' => [
      'recommended' => 'utf8mb4',
      'comparison' => 'starts_with',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'integrity',
      'label' => 'Server Collation',
      'description' => 'The default collation for new tables. Should use a utf8mb4 collation (e.g. utf8mb4_unicode_ci or utf8mb4_0900_ai_ci) to match Drupal character set requirements. An incompatible collation causes sorting and comparison issues with multilingual content.',
    ],
    'innodb_file_per_table' => [
      'recommended' => 'ON',
      'comparison' => 'exact_string',
      'severity' => 'notice',
      'impact' => 'low',
      'category' => 'performance',
      'label' => 'InnoDB File Per Table',
      'description' => 'When enabled, each InnoDB table gets its own tablespace file. This allows disk space to be reclaimed when tables are dropped or optimized (e.g. after clearing Drupal cache tables). Without it, all data goes into the shared ibdata1 file, which can only grow — never shrink.',
    ],
    'transaction_isolation' => [
      'recommended' => 'READ-COMMITTED',
      'comparison' => 'exact_string',
      'severity' => 'notice',
      'impact' => 'medium',
      'category' => 'performance',
      'label' => 'Transaction Isolation',
      'description' => 'Drupal.org recommends READ-COMMITTED instead of the MySQL default REPEATABLE-READ. The default causes gap locks and next-key locks that lead to deadlocks under concurrent writes — common during cron, queue processing, and cache rebuilds. READ-COMMITTED reduces locking contention and avoids most of these deadlocks.',
    ],
  ];

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'php_version' => 12,
    'php_config' => 15,
    'database_version' => 10,
    'database_config' => 13,
    'drupal_requirements' => 30,
    'cron_status' => 10,
    'update_status' => 10,
  ];

  /**
   * Maps PHP SAPI names to human-readable labels.
   */
  private const SAPI_LABELS = [
    'fpm-fcgi' => 'PHP-FPM (FastCGI)',
    'apache2handler' => 'Apache mod_php',
    'cli' => 'CLI',
    'litespeed' => 'LiteSpeed',
    'cgi-fcgi' => 'CGI/FastCGI',
  ];

  /**
   * The renderer service.
   */
  protected RendererInterface $renderer;

  /**
   * The Drupal version string.
   */
  protected string $drupalVersion;

  /**
   * The system manager, which collects the status report requirements.
   */
  protected SystemManager $systemManager;

  /**
   * The session.storage.options container parameter.
   *
   * @var array<string, mixed>
   */
  protected array $sessionStorageOptions = [];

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
    $instance->database = $container->get('database');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->renderer = $container->get('renderer');
    $instance->systemManager = $container->get('system.manager');
    $session_options = $container->hasParameter('session.storage.options') ? $container->getParameter('session.storage.options') : [];
    $instance->sessionStorageOptions = is_array($session_options) ? $session_options : [];

    /** @var \Drupal\Core\Extension\ModuleExtensionList $moduleExtensionList */
    $moduleExtensionList = $container->get('extension.list.module');
    $systemInfo = $moduleExtensionList->getExtensionInfo('system');
    $instance->drupalVersion = $systemInfo['version'] ?? '0.0.0';

    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $drupal_version = $this->drupalVersion;
    $drupal_major = $this->getDrupalMajorVersion($drupal_version);
    $drupal_minor = $this->getDrupalMinorVersion($drupal_version);

    // Analyze each area separately.
    $php_analysis = $this->analyzePhpVersion($drupal_minor);
    $php_config_analysis = $this->analyzePhpConfiguration();
    $db_analysis = $this->analyzeDatabaseVersion($drupal_major);
    $db_config_analysis = $this->analyzeDatabaseConfiguration();
    $req_analysis = $this->analyzeSystemRequirements();

    // Calculate scores.
    $scores = $this->calculateScores(
      $php_analysis,
      $php_config_analysis,
      $db_analysis,
      $db_config_analysis,
      $req_analysis,
    );

    // Get system info.
    $system_info = $this->getSystemInfo($drupal_version, $drupal_major, $drupal_minor);

    // Structure output using _files pattern.
    return [
      '_files' => [
        'system_info' => $this->createResult([], 0, 0, 0),
        'php_version' => $this->createResult(
          $php_analysis['results'],
          $php_analysis['errors'],
          $php_analysis['warnings'],
          $php_analysis['notices']
        ),
        'php_config' => $this->createResult(
          $php_config_analysis['results'],
          $php_config_analysis['errors'],
          $php_config_analysis['warnings'],
          $php_config_analysis['notices']
        ),
        'database_version' => $this->createResult(
          $db_analysis['results'],
          $db_analysis['errors'],
          $db_analysis['warnings'],
          $db_analysis['notices']
        ),
        'database_config' => $this->createResult(
          $db_config_analysis['results'],
          $db_config_analysis['errors'],
          $db_config_analysis['warnings'],
          $db_config_analysis['notices']
        ),
        'requirements' => $this->createResult(
          $req_analysis['results'],
          $req_analysis['errors'],
          $req_analysis['warnings'],
          $req_analysis['notices']
        ),
      ],
      'score' => $scores,
      'system_info' => $system_info,
      'php_analysis' => $php_analysis,
      'php_config_analysis' => $php_config_analysis,
      'db_analysis' => $db_analysis,
      'db_config_analysis' => $db_config_analysis,
      'req_analysis' => $req_analysis,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'system_info' => [
        'label' => $this->t('System Information'),
        'description' => $this->t('Overview of your system configuration including Drupal, PHP, database, and web server versions.'),
        'file_types' => [],
        'affects_score' => FALSE,
        'file_key' => 'system_info',
      ],
      'php_version' => [
        'label' => $this->t('PHP Version'),
        'description' => $this->t('Checks PHP version compatibility with your Drupal installation.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'php_version',
        'score_factor_key' => 'php_version',
        'weight' => self::SCORE_WEIGHTS['php_version'],
      ],
      'php_config' => [
        'label' => $this->t('PHP Configuration'),
        'description' => $this->t('Analyzes OPcache, realpath cache, security directives, and required extensions.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'php_config',
        'score_factor_key' => 'php_config',
        'weight' => self::SCORE_WEIGHTS['php_config'],
      ],
      'database_version' => [
        'label' => $this->t('Database Version'),
        'description' => $this->t('Checks database version compatibility with your Drupal installation.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'database_version',
        'score_factor_key' => 'database_version',
        'weight' => self::SCORE_WEIGHTS['database_version'],
      ],
      'database_config' => [
        'label' => $this->t('Database Configuration'),
        'description' => $this->t('Analyzes MySQL/MariaDB server variables for performance, data integrity, and monitoring.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'database_config',
        'score_factor_key' => 'database_config',
        'weight' => self::SCORE_WEIGHTS['database_config'],
      ],
      'requirements' => [
        'label' => $this->t('System Requirements'),
        'description' => $this->t('Analyzes Drupal system requirements and status reports.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'requirements',
        'score_factor_key' => 'drupal_requirements',
        'weight' => self::SCORE_WEIGHTS['drupal_requirements'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return match ($check_id) {
      'system_info' => $this->buildSystemInfoContent($data),
      'php_version' => $this->buildPhpVersionContent($data),
      'php_config' => $this->buildPhpConfigContent($data),
      'database_version' => $this->buildDatabaseVersionContent($data),
      'database_config' => $this->buildDatabaseConfigContent($data),
      'requirements' => $this->buildRequirementsContent($data),
      default => [],
    };
  }

  /**
   * Builds content for the system info check.
   *
   * @param array<string, mixed> $data
   *   The data array containing system information.
   *
   * @return array<string, mixed>
   *   The render array for the system info content.
   */
  protected function buildSystemInfoContent(array $data): array {
    $system_info = $data['system_info'] ?? [];
    if (empty($system_info)) {
      return [];
    }

    $headers = [
      $this->ui->header(
        (string) $this->t('Property'),
        'left',
        '30%'
      ),
      $this->ui->header(
        (string) $this->t('Value'),
        'left'
      ),
    ];

    $rows = $this->buildSystemInfoRows($system_info);

    return ['table' => $this->ui->table($headers, $rows)];
  }

  /**
   * Builds all rows for the system info table.
   *
   * @param array<string, mixed> $system_info
   *   The system information array with drupal, php, database,
   *   and server keys.
   *
   * @return array<int, array<int|string, mixed>>
   *   Array of table row render arrays.
   */
  private function buildSystemInfoRows(
    array $system_info,
  ): array {
    $php = $system_info['php'] ?? [];
    $server = $system_info['server'] ?? [];

    // Collect all rows; nullable builders return NULL when data is absent.
    $rows = [
      $this->buildDrupalVersionRow($system_info['drupal'] ?? []),
      $this->buildPhpVersionRow($php),
      $this->buildDatabaseRow($system_info['database'] ?? []),
      $this->buildServerRow($server),
      $this->buildSapiRow($php),
      $this->buildArchitectureRow($php),
      $this->buildOsRow($server),
    ];

    return array_values(array_filter($rows));
  }

  /**
   * Builds the Drupal version row.
   *
   * @param array<string, mixed> $drupal_info
   *   The Drupal info array with a version key.
   *
   * @return array<int|string, mixed>
   *   A table row render array.
   */
  private function buildDrupalVersionRow(array $drupal_info): array {
    return [
      $this->ui->itemName((string) $this->t('Drupal Version')),
      $drupal_info['version'] ?? '-',
    ];
  }

  /**
   * Builds the architecture row for the system info table.
   *
   * @param array<string, mixed> $php_info
   *   The PHP info array.
   *
   * @return array<int|string, mixed>
   *   A table row render array.
   */
  private function buildArchitectureRow(array $php_info): array {
    $arch = $php_info['architecture'] ?? $this->detectArchitecture();

    return [
      $this->ui->itemName((string) $this->t('Architecture')),
      $arch,
    ];
  }

  /**
   * Detects the system architecture from PHP_INT_SIZE.
   *
   * @return string
   *   '64-bit' or '32-bit'.
   */
  private function detectArchitecture(): string {
    return PHP_INT_SIZE === 8 ? '64-bit' : '32-bit';
  }

  /**
   * Builds the operating system row for the system info table.
   *
   * @param array<string, mixed> $server_info
   *   The server info array.
   *
   * @return array<int|string, mixed>
   *   A table row render array.
   */
  private function buildOsRow(array $server_info): array {
    return [
      $this->ui->itemName((string) $this->t('Operating System')),
      $server_info['os'] ?? PHP_OS,
    ];
  }

  /**
   * Builds the PHP SAPI row for the system info table.
   *
   * @param array<string, mixed> $php_info
   *   The PHP info array.
   *
   * @return array<int|string, mixed>
   *   A table row render array.
   */
  private function buildSapiRow(array $php_info): array {
    $sapi = $php_info['sapi'] ?? php_sapi_name() ?: 'unknown';
    $label = self::SAPI_LABELS[$sapi] ?? $sapi;

    return [
      $this->ui->itemName((string) $this->t('PHP SAPI')),
      $label,
    ];
  }

  /**
   * Builds the PHP version row for the system info table.
   *
   * @param array<string, mixed> $php_info
   *   The PHP info array with version, major_minor, and
   *   supported_for_drupal keys.
   *
   * @return array<int|string, mixed>
   *   A table row render array.
   */
  private function buildPhpVersionRow(
    array $php_info,
  ): array {
    $php_version = $php_info['version'] ?? '-';
    $supported = $php_info['supported_for_drupal'] ?? [];
    $php_major_minor = $php_info['major_minor'] ?? '';
    $is_supported = in_array(
      $php_major_minor,
      $supported,
      TRUE
    );

    $badge_label = $is_supported
      ? (string) $this->t('Compatible')
      : (string) $this->t('Incompatible');
    $badge_variant = $is_supported ? 'success' : 'error';

    return $this->ui->row([
      $this->ui->itemName(
        (string) $this->t('PHP Version')
      ),
      $this->ui->cell(
        $php_version . ' ' . $this->ui->badge(
          $badge_label,
          $badge_variant
        )
      ),
    ], $is_supported ? NULL : 'error');
  }

  /**
   * Builds the database row for the system info table.
   *
   * @param array<string, mixed> $db_info
   *   The database info array with driver and version keys.
   *
   * @return array<int|string, mixed>|null
   *   A table row array, or NULL if no driver info.
   */
  private function buildDatabaseRow(
    array $db_info,
  ): ?array {
    if (empty($db_info['driver'])) {
      return NULL;
    }

    return [
      $this->ui->itemName(
        (string) $this->t('Database')
      ),
      $db_info['driver'] . ' ' . ($db_info['version'] ?? ''),
    ];
  }

  /**
   * Builds the web server row for the system info table.
   *
   * @param array<string, mixed> $server_info
   *   The server info array with software key.
   *
   * @return array<int|string, mixed>|null
   *   A table row array, or NULL if no software info.
   */
  private function buildServerRow(
    array $server_info,
  ): ?array {
    if (empty($server_info['software'])) {
      return NULL;
    }

    return [
      $this->ui->itemName(
        (string) $this->t('Web Server')
      ),
      $server_info['software'],
    ];
  }

  /**
   * Builds content for the PHP version check.
   *
   * @param array<string, mixed> $data
   *   The data array containing PHP version analysis.
   *
   * @return array<string, mixed>
   *   The render array for the PHP version content.
   */
  protected function buildPhpVersionContent(array $data): array {
    $system_info = $data['system_info'] ?? [];
    $files = $data['_files'] ?? [];

    // Show any issues as faceted list.
    $results = $files['php_version']['results'] ?? [];
    if (!empty($results)) {
      return $this->ui->buildIssueListFromResults(
        $results,
        (string) $this->t('PHP version is compatible.'),
        function (array $item, $ui): array {
          return [
            'severity' => $item['severity'] ?? 'warning',
            'code' => $item['code'] ?? 'PHP_ISSUE',
            'label' => $item['message'] ?? '',
            'tags' => ['config'],
          ];
        }
      );
    }

    // No issues - show success message.
    return [
      'message' => $this->ui->message(
        (string) $this->t('PHP @version is compatible and recommended for your Drupal installation.', [
          '@version' => $system_info['php']['version'] ?? PHP_VERSION,
        ]),
        'success'
      ),
    ];
  }

  /**
   * Builds content for the database version check.
   *
   * @param array<string, mixed> $data
   *   The data array containing database version analysis.
   *
   * @return array<string, mixed>
   *   The render array for the database version content.
   */
  protected function buildDatabaseVersionContent(array $data): array {
    $system_info = $data['system_info'] ?? [];
    $files = $data['_files'] ?? [];

    $results = $files['database_version']['results'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('Database @driver @version is compatible with your Drupal installation.', [
        '@driver' => $system_info['database']['driver'] ?? 'Unknown',
        '@version' => $system_info['database']['version'] ?? '',
      ]),
      function (array $item, $ui): array {
        return [
          'severity' => $item['severity'] ?? 'error',
          'code' => $item['code'] ?? 'DB_ISSUE',
          'label' => $item['message'] ?? '',
          'tags' => ['config'],
        ];
      }
    );
  }

  /**
   * Builds content for the requirements check.
   *
   * @param array<string, mixed> $data
   *   The data array containing system requirements analysis.
   *
   * @return array<string, mixed>
   *   The render array for the requirements content.
   */
  protected function buildRequirementsContent(array $data): array {
    $files = $data['_files'] ?? [];
    $results = $files['requirements']['results'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All system requirements are met.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $description = $details['description'] ?? '';

        return [
          'severity' => $item['severity'] ?? 'warning',
          'code' => $item['code'] ?? 'REQ_ISSUE',
          'label' => $item['message'] ?? '',
          // Requirement descriptions can contain block elements (lists,
          // paragraphs), which are not allowed inside a <p>.
          'description' => $description ? ['#markup' => '<div>' . $description . '</div>'] : NULL,
          'tags' => ['config'],
        ];
      }
    );
  }

  /**
   * Builds content for the database configuration check.
   *
   * Shows a table with all checked MySQL variables and their current
   * vs recommended values, followed by an issue list.
   *
   * @param array<string, mixed> $data
   *   The data array from analyze().
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function buildDatabaseConfigContent(array $data): array {
    $db_config = $data['db_config_analysis'] ?? [];
    $files = $data['_files'] ?? [];

    // If skipped (non-MySQL database), show info message.
    if (!empty($db_config['skipped'])) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('Database configuration analysis is only available for MySQL/MariaDB. Current driver: @driver.', [
            '@driver' => $db_config['driver'] ?? 'unknown',
          ]),
          'info'
        ),
      ];
    }

    $config_values = $db_config['config_values'] ?? [];
    if (empty($config_values)) {
      return [];
    }

    $sections = [
      'config_table' => $this->buildMysqlConfigTable($config_values),
      'issues' => $this->buildMysqlConfigIssueList($files['database_config']['results'] ?? []),
    ];

    return array_filter($sections);
  }

  /**
   * Builds the MySQL configuration variables table.
   *
   * @param array<string, array<string, mixed>> $config_values
   *   The config values keyed by variable name.
   *
   * @return array<string, mixed>
   *   A render array for the table.
   */
  private function buildMysqlConfigTable(array $config_values): array {
    if (empty($config_values)) {
      return [];
    }

    $headers = [
      $this->ui->header((string) $this->t('Variable'), 'left', '35%'),
      $this->ui->header((string) $this->t('Current'), 'left'),
      $this->ui->header((string) $this->t('Recommended'), 'left'),
      $this->ui->header((string) $this->t('Status'), 'center'),
    ];

    $category_labels = [
      'performance' => (string) $this->t('Performance'),
      'monitoring' => (string) $this->t('Monitoring'),
      'integrity' => (string) $this->t('Data Integrity'),
    ];

    $current_category = '';
    $rows = [];
    foreach ($config_values as $variable => $info) {
      if ($info['category'] !== $current_category) {
        $current_category = $info['category'];
        $rows[] = $this->ui->row([
          $this->ui->cell('<strong>' . ($category_labels[$current_category] ?? $current_category) . '</strong>', ['colspan' => 4]),
        ]);
      }

      // Format byte values for readability.
      $current_display = $this->formatMysqlValue($variable, (string) $info['current']);

      $status_badge = $info['ok']
        ? $this->ui->badge((string) $this->t('OK'), 'success')
        : $this->ui->badge((string) $this->t('Review'), 'error');

      $rows[] = $this->ui->row([
        $this->ui->cell('<code>' . $variable . '</code>'),
        $this->ui->cell($current_display),
        $this->ui->cell((string) $info['recommended']),
        $this->ui->cell($status_badge, ['align' => 'center']),
      ], $info['ok'] ? NULL : 'warning');
    }

    return $this->ui->table($headers, $rows, [
      'caption' => (string) $this->t('MySQL/MariaDB Server Variables'),
    ]);
  }

  /**
   * Formats a MySQL variable value for display.
   *
   * Converts raw byte values to human-readable format.
   *
   * @param string $variable
   *   The variable name.
   * @param string $value
   *   The raw value.
   *
   * @return string
   *   The formatted value.
   */
  private function formatMysqlValue(string $variable, string $value): string {
    $byte_variables = [
      'innodb_buffer_pool_size',
      'innodb_log_file_size',
      'innodb_redo_log_capacity',
      'max_allowed_packet',
    ];

    if (in_array($variable, $byte_variables, TRUE) && is_numeric($value)) {
      $bytes = (int) $value;
      if ($bytes >= 1073741824) {
        return round($bytes / 1073741824, 1) . ' GB';
      }
      if ($bytes >= 1048576) {
        return round($bytes / 1048576, 0) . ' MB';
      }
      if ($bytes >= 1024) {
        return round($bytes / 1024, 0) . ' KB';
      }
      return $value . ' B';
    }

    return $value;
  }

  /**
   * Builds the faceted issue list for MySQL config problems.
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array from the database_config section.
   *
   * @return array<string, mixed>
   *   A render array for the issue list.
   */
  private function buildMysqlConfigIssueList(array $results): array {
    if (empty($results)) {
      return [];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All MySQL/MariaDB configuration checks passed.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $description = $details['description'] ?? '';
        $tags = ['config', 'database'];
        if (!empty($details['category'])) {
          $tags[] = $details['category'];
        }

        return [
          'severity' => $item['severity'] ?? 'warning',
          'code' => $item['code'] ?? 'DB_CFG',
          'label' => $item['message'] ?? '',
          'description' => $description ? ['#markup' => '<p>' . $description . '</p>'] : NULL,
          'tags' => $tags,
        ];
      }
    );
  }

  /**
   * Analyzes PHP version compatibility.
   *
   * @param string $drupal_minor
   *   The Drupal minor version (e.g., '10.3').
   *
   * @return array<string, mixed>
   *   Analysis results with errors, warnings, notices counts.
   */
  protected function analyzePhpVersion(string $drupal_minor): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    $php_version = PHP_VERSION;
    $php_major_minor = $this->getMajorMinorVersion($php_version);

    $supported_versions = self::PHP_COMPATIBILITY[$drupal_minor] ?? [];
    $is_compatible = in_array($php_major_minor, $supported_versions, TRUE);

    if (empty($supported_versions)) {
      $results[] = $this->createResultItem(
        'warning',
        'PHP_UNKNOWN_DRUPAL',
        $this->t('Unknown Drupal version @version - cannot verify PHP compatibility', ['@version' => $drupal_minor]),
        [
          'php_version' => $php_version,
          'drupal_version' => $drupal_minor,
        ]
      );
      $warnings++;
    }
    elseif (!$is_compatible) {
      $results[] = $this->createResultItem(
        'error',
        'PHP_INCOMPATIBLE',
        $this->t('PHP @php is not compatible with Drupal @drupal. Supported: @supported', [
          '@php' => $php_version,
          '@drupal' => $drupal_minor,
          '@supported' => implode(', ', $supported_versions),
        ]),
        [
          'php_version' => $php_version,
          'php_major_minor' => $php_major_minor,
          'drupal_version' => $drupal_minor,
          'supported_versions' => $supported_versions,
        ]
      );
      $errors++;
    }
    else {
      $latest_supported = end($supported_versions);
      if ($php_major_minor !== $latest_supported) {
        $results[] = $this->createResultItem(
          'warning',
          'PHP_UPGRADE_AVAILABLE',
          $this->t('PHP @php is compatible but @latest is recommended for Drupal @drupal', [
            '@php' => $php_version,
            '@latest' => $latest_supported,
            '@drupal' => $drupal_minor,
          ]),
          [
            'php_version' => $php_version,
            'recommended' => $latest_supported,
            'supported_versions' => $supported_versions,
          ]
        );
        $warnings++;
      }
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
      'is_compatible' => $is_compatible,
      'is_latest' => $is_compatible && $php_major_minor === ($supported_versions[array_key_last($supported_versions)] ?? ''),
    ];
  }

  /**
   * Analyzes PHP configuration directives and extensions.
   *
   * Checks OPcache settings, realpath cache, security directives,
   * OPcache runtime status, and required/recommended extensions.
   *
   * @return array<string, mixed>
   *   Analysis results with errors, warnings, notices, config_values,
   *   opcache_status, and extensions data.
   */
  protected function analyzePhpConfiguration(): array {
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];

    $config_values = $this->checkPhpDirectives($results, $counters);
    $this->checkPostMaxSizeVsUpload($results, $counters);
    $opcache_status = $this->checkOpcacheRuntimeStatus($results, $counters);
    $realpath_status = $this->checkRealpathCacheStatus($results, $counters);
    $extensions = $this->checkPhpExtensions($results, $counters);
    $total_possible_points = $this->calculateTotalPossiblePoints();

    // The CLI SAPI has its own php.ini values (often memory_limit -1, no
    // OPcache, display_errors On), which say nothing about the web server.
    $measured_in_cli = $this->isCli();
    if ($measured_in_cli) {
      foreach ($results as &$result) {
        if ($result['severity'] !== 'info') {
          $result['severity'] = 'info';
          $result['message'] .= ' ' . (string) $this->t('(measured in the PHP command line, not the web server)');
        }
      }
      unset($result);
      array_unshift($results, $this->createResultItem(
        'info',
        'PHP_CONFIG_MEASURED_IN_CLI',
        (string) $this->t('The PHP configuration was measured in the PHP command line (Drush), whose php.ini values can differ from the web server. It is listed for information and left out of the score; open the Status audit in the browser to check the web server values.'),
        [],
      ));
      $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    }

    return [
      'measured_in_cli' => $measured_in_cli,
      'results' => $results,
      'errors' => $counters['errors'],
      'warnings' => $counters['warnings'],
      'notices' => $counters['notices'],
      'config_values' => $config_values,
      'opcache_status' => $opcache_status,
      'realpath_status' => $realpath_status,
      'extensions' => $extensions,
      'total_possible_points' => $total_possible_points,
    ];
  }

  /**
   * Checks PHP ini directives against recommended values.
   *
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array with 'errors', 'warnings', 'notices' keys.
   *
   * @return array<string, array<string, mixed>>
   *   Config values keyed by directive name.
   */
  private function checkPhpDirectives(array &$results, array &$counters): array {
    $config_values = [];

    foreach (self::PHP_RECOMMENDED_CONFIG as $directive => $spec) {
      if (!$this->isConditionalCheckApplicable($spec)) {
        continue;
      }
      $config_values[$directive] = $this->evaluateRecommendedDirective(
        $directive, $spec, $results, $counters
      );
    }

    foreach (self::PHP_INFORMATIONAL_CONFIG as $directive => $spec) {
      $config_values[$directive] = $this->evaluateInformationalDirective($directive, $spec);
    }

    return $config_values;
  }

  /**
   * Evaluates a single recommended PHP directive against its specification.
   *
   * @param string $directive
   *   The php.ini directive name.
   * @param array<string, mixed> $spec
   *   The directive specification from PHP_RECOMMENDED_CONFIG.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array with 'errors', 'warnings', 'notices' keys.
   *
   * @return array<string, mixed>
   *   Directive evaluation result with label, current, recommended, ok, and
   *   category keys.
   */
  private function evaluateRecommendedDirective(string $directive, array $spec, array &$results, array &$counters): array {
    $current = ($spec['source'] ?? '') === 'session_storage_options'
      ? (string) ($this->sessionStorageOptions[substr($directive, strlen('session.'))] ?? ini_get($directive))
      : $this->getIniValue($directive);
    $current_display = ($current === '' || $current === FALSE) ? '' : $current;
    if (isset($spec['inherit'][$current_display])) {
      // The value of the other directive applies, with its "unlimited" value.
      $inherited = $spec['inherit'][$current_display];
      $current_display = (string) $this->getIniValue($inherited);
      $spec['unlimited'] = self::PHP_RECOMMENDED_CONFIG[$inherited]['unlimited'] ?? NULL;
    }
    if (isset($spec['unlimited']) && $current_display === $spec['unlimited']) {
      return [
        'label' => $spec['label'],
        'current' => (string) $this->t('unlimited'),
        'recommended' => (string) $spec['recommended'],
        'ok' => TRUE,
        'category' => $spec['category'],
      ];
    }

    // Informational-only directives within recommended config skip scoring.
    if (!empty($spec['informational'])) {
      return [
        'label' => $spec['label'],
        'current' => $current_display,
        'recommended' => (string) $spec['recommended'],
        'ok' => TRUE,
        'category' => $spec['category'],
        'informational' => TRUE,
      ];
    }

    $recommended_display = (string) $spec['recommended'];
    [$is_ok, $current_display, $recommended_display] = $this->compareDirectiveValue(
      $spec['comparison'],
      $current_display,
      $recommended_display,
      $spec
    );

    if (!$is_ok) {
      $this->addDirectiveIssue($directive, $spec, $current_display, $recommended_display, $results, $counters);
    }

    return [
      'label' => $spec['label'],
      'current' => $current_display,
      'recommended' => $recommended_display,
      'ok' => $is_ok,
      'category' => $spec['category'],
    ];
  }

  /**
   * Reads a php.ini directive of the current process.
   *
   * @param string $directive
   *   The directive name.
   *
   * @return string|false
   *   The value, or FALSE if the directive does not exist.
   */
  protected function getIniValue(string $directive): string|false {
    return ini_get($directive);
  }

  /**
   * Whether the analyzer runs in the PHP command line (Drush, drush cron).
   *
   * @return bool
   *   TRUE in the CLI SAPI.
   */
  protected function isCli(): bool {
    return PHP_SAPI === 'cli';
  }

  /**
   * Evaluates a single informational-only PHP directive.
   *
   * @param string $directive
   *   The php.ini directive name.
   * @param array<string, mixed> $spec
   *   The directive specification from PHP_INFORMATIONAL_CONFIG.
   *
   * @return array<string, mixed>
   *   Directive evaluation result with label, current, recommended, ok,
   *   category, informational, and description keys.
   */
  private function evaluateInformationalDirective(string $directive, array $spec): array {
    $current = ini_get($directive);
    $current_display = ($current === '' || $current === FALSE) ? '(not set)' : $current;

    $formatter = $spec['formatter'] ?? NULL;
    if ($formatter === 'error_reporting') {
      $current_display = $this->formatErrorReporting((int) $current_display);
    }

    return [
      'label' => $spec['label'],
      'current' => $current_display,
      'recommended' => '-',
      'ok' => TRUE,
      'category' => $spec['category'],
      'informational' => TRUE,
      'description' => $spec['description'],
    ];
  }

  /**
   * Checks whether a conditional directive check should be applied.
   *
   * Some directives only make sense under certain conditions. For example,
   * session.cookie_secure should only be checked when the site uses HTTPS.
   *
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return bool
   *   TRUE if the check should be performed.
   */
  private function isConditionalCheckApplicable(array $spec): bool {
    if (empty($spec['conditional'])) {
      return TRUE;
    }

    return match ($spec['conditional']) {
      'https_only' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
      default => TRUE,
    };
  }

  /**
   * Formats the error_reporting integer into a human-readable string.
   *
   * @param int $level
   *   The error_reporting level.
   *
   * @return string
   *   A human-readable representation.
   */
  private function formatErrorReporting(int $level): string {
    if ($level === E_ALL) {
      return 'E_ALL (' . $level . ')';
    }
    if ($level === 0) {
      return '0 (none)';
    }

    $known = [
      'E_ERROR' => E_ERROR,
      'E_WARNING' => E_WARNING,
      'E_NOTICE' => E_NOTICE,
      'E_DEPRECATED' => E_DEPRECATED,
    ];

    $flags = [];
    foreach ($known as $name => $flag) {
      if ($level & $flag) {
        $flags[] = $name;
      }
    }

    return implode(' | ', $flags) . ' (' . $level . ')';
  }

  /**
   * Compares a PHP directive's current value against the recommended value.
   *
   * @param string $comparison
   *   The comparison type ('exact', 'min', 'min_bytes').
   * @param string $current_display
   *   The current value for display.
   * @param string $recommended_display
   *   The recommended value for display.
   * @param array<string, mixed> $spec
   *   The directive specification from PHP_RECOMMENDED_CONFIG.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareDirectiveValue(string $comparison, string $current_display, string $recommended_display, array $spec): array {
    return match ($comparison) {
      'exact' => $this->compareExact($current_display, $recommended_display, $spec),
      'exact_string' => $this->compareExactString($current_display, $spec),
      'min' => $this->compareMin($current_display, $spec),
      'max' => $this->compareMax($current_display, $spec),
      'min_bytes' => $this->compareMinBytes($current_display, $spec),
      'contains' => $this->compareContains($current_display, $spec),
      'starts_with' => $this->compareStartsWith($current_display, $spec),
      'informational' => [TRUE, $current_display, $recommended_display],
      default => [TRUE, $current_display, $recommended_display],
    };
  }

  /**
   * Performs an exact (boolean) comparison for a PHP directive.
   *
   * @param string $current_display
   *   The current value.
   * @param string $recommended_display
   *   The recommended value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareExact(string $current_display, string $recommended_display, array $spec): array {
    $is_ok = $this->normalizeIniBoolean($current_display) === $this->normalizeIniBoolean($recommended_display);
    $rec = $spec['recommended'] === '1' ? 'On' : 'Off';
    $cur = $this->normalizeIniBoolean($current_display) === '1' ? 'On' : 'Off';
    return [$is_ok, $cur, $rec];
  }

  /**
   * Performs a minimum numeric comparison for a PHP directive.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareMin(string $current_display, array $spec): array {
    $is_ok = (int) $current_display >= (int) $spec['recommended'];
    $unit = $spec['unit'] ?? '';
    return [$is_ok, $current_display . $unit, "\u{2265} " . $spec['recommended'] . $unit];
  }

  /**
   * Performs a minimum bytes comparison for a PHP directive.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareMinBytes(string $current_display, array $spec): array {
    $current_bytes = $this->parseBytes($current_display);
    $recommended_bytes = $this->parseBytes((string) $spec['recommended']);
    $is_ok = $current_bytes >= $recommended_bytes;
    return [$is_ok, $current_display, "\u{2265} " . $spec['recommended']];
  }

  /**
   * Performs a maximum numeric comparison for a directive.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareMax(string $current_display, array $spec): array {
    $current_val = (float) $current_display;
    $recommended_val = (float) $spec['recommended'];
    $is_ok = $current_val <= $recommended_val;
    $unit = $spec['unit'] ?? '';
    return [$is_ok, $current_display . $unit, "\u{2264} " . $spec['recommended'] . $unit];
  }

  /**
   * Performs a case-insensitive exact string comparison.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareExactString(string $current_display, array $spec): array {
    $is_ok = strcasecmp(trim($current_display), trim((string) $spec['recommended'])) === 0;
    return [$is_ok, $current_display, (string) $spec['recommended']];
  }

  /**
   * Checks if the current value contains the recommended string.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareContains(string $current_display, array $spec): array {
    $is_ok = stripos($current_display, (string) $spec['recommended']) !== FALSE;
    return [$is_ok, $current_display, 'must contain "' . $spec['recommended'] . '"'];
  }

  /**
   * Checks if the current value starts with the recommended prefix.
   *
   * @param string $current_display
   *   The current value.
   * @param array<string, mixed> $spec
   *   The directive specification.
   *
   * @return array{bool, string, string}
   *   A tuple of [is_ok, current_display, recommended_display].
   */
  private function compareStartsWith(string $current_display, array $spec): array {
    $prefix = (string) $spec['recommended'];
    $is_ok = str_starts_with(strtolower(trim($current_display)), strtolower($prefix));
    return [$is_ok, $current_display, 'starts with "' . $prefix . '"'];
  }

  /**
   * Adds a result item for a failed PHP directive check.
   *
   * @param string $directive
   *   The PHP directive name.
   * @param array<string, mixed> $spec
   *   The directive specification.
   * @param string $current_display
   *   The current value for display.
   * @param string $recommended_display
   *   The recommended value for display.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function addDirectiveIssue(string $directive, array $spec, string $current_display, string $recommended_display, array &$results, array &$counters): void {
    $severity = $spec['severity'];
    // Build message without t() to avoid double HTML-escaping of symbols
    // like ≥, ≤, and quotes that appear in display values. These values
    // are generated internally and do not need sanitization.
    $message = $spec['label'] . ': current value "' . $current_display . '" does not meet the recommended value (' . $recommended_display . ')';
    $results[] = $this->createResultItem(
      $severity,
      'PHP_CFG_' . strtoupper(str_replace('.', '_', $directive)),
      $message,
      [
        'directive' => $directive,
        'current' => $current_display,
        'recommended' => $recommended_display,
        'description' => $spec['description'],
        'category' => $spec['category'],
        'impact' => $spec['impact'] ?? 'medium',
      ]
    );
    $this->incrementSeverityCounter($severity, $counters);
  }

  /**
   * Checks that post_max_size is larger than upload_max_filesize.
   *
   * If post_max_size is smaller or equal to upload_max_filesize, file
   * uploads silently fail because the entire POST body (file + form data)
   * exceeds the limit before PHP even starts parsing the upload.
   *
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkPostMaxSizeVsUpload(array &$results, array &$counters): void {
    $post_max = $this->parseBytes((string) ini_get('post_max_size'));
    $upload_max = $this->parseBytes((string) ini_get('upload_max_filesize'));

    // post_max_size of 0 means unlimited.
    if ($post_max === 0) {
      return;
    }

    if ($post_max <= $upload_max) {
      $results[] = $this->createResultItem(
        'warning',
        'PHP_POST_SIZE_TOO_SMALL',
        $this->t('post_max_size (@post) must be larger than upload_max_filesize (@upload) — file uploads may fail silently', [
          '@post' => ini_get('post_max_size'),
          '@upload' => ini_get('upload_max_filesize'),
        ]),
        [
          'post_max_size' => ini_get('post_max_size'),
          'upload_max_filesize' => ini_get('upload_max_filesize'),
          'category' => 'limits',
          'impact' => 'medium',
          'description' => 'The POST body contains both the uploaded file and all form data. When post_max_size is less than or equal to upload_max_filesize, a maximum-size file upload always fails because the form data pushes the total over the limit. PHP returns an empty $_POST and $_FILES array with no error message.',
        ]
      );
      $counters['warnings']++;
    }
  }

  /**
   * Checks OPcache runtime status for memory and restart issues.
   *
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array with 'errors', 'warnings', 'notices' keys.
   *
   * @return array<string, mixed>
   *   OPcache status data.
   */
  private function checkOpcacheRuntimeStatus(array &$results, array &$counters): array {
    if (!function_exists('opcache_get_status')) {
      return [];
    }

    $status = @opcache_get_status(FALSE);
    if (!$status || empty($status['opcache_enabled'])) {
      return ['enabled' => FALSE];
    }

    $opcache_status = $this->extractOpcacheMetrics($status);
    $this->checkOpcacheWastedMemory($opcache_status['wasted_pct'], $results, $counters);
    $this->checkOpcacheOomRestarts($opcache_status['oom_restarts'], $results, $counters);
    $this->checkOpcacheMemoryUsage($opcache_status, $results, $counters);
    $this->checkOpcacheInternedStringsUsage($opcache_status, $results, $counters);
    $this->checkOpcacheCachedKeysUsage($opcache_status, $results, $counters);

    return $opcache_status;
  }

  /**
   * Extracts OPcache metrics from the status array.
   *
   * @param array<string, mixed> $status
   *   The raw opcache_get_status() output.
   *
   * @return array<string, mixed>
   *   Extracted and formatted OPcache metrics.
   */
  private function extractOpcacheMetrics(array $status): array {
    return [
      'enabled' => TRUE,
      ...$this->extractOpcacheMemoryMetrics($status['memory_usage'] ?? []),
      ...$this->extractOpcacheStatsMetrics($status['opcache_statistics'] ?? []),
      ...$this->extractOpcacheInternedMetrics($status['interned_strings_usage'] ?? []),
    ];
  }

  /**
   * Extracts OPcache shared memory metrics.
   *
   * @param array<string, mixed> $memory
   *   The memory_usage section from opcache_get_status().
   *
   * @return array<string, float|int>
   *   Memory metrics: used_mb, free_mb, total_mb, memory_usage_pct,
   *   wasted_pct.
   */
  private function extractOpcacheMemoryMetrics(array $memory): array {
    $used = (int) ($memory['used_memory'] ?? 0);
    $free = (int) ($memory['free_memory'] ?? 0);
    $total = $used + $free;

    return [
      'used_mb' => round($used / 1048576, 1),
      'free_mb' => round($free / 1048576, 1),
      'total_mb' => round($total / 1048576, 1),
      'memory_usage_pct' => $total > 0
        ? round(($used / $total) * 100, 1)
        : 0.0,
      'wasted_pct' => round($memory['current_wasted_percentage'] ?? 0, 1),
    ];
  }

  /**
   * Extracts OPcache statistics metrics.
   *
   * @param array<string, mixed> $stats
   *   The opcache_statistics section from opcache_get_status().
   *
   * @return array<string, float|int>
   *   Stats metrics: oom_restarts, hit_rate, cached_scripts,
   *   max_cached_keys, num_cached_keys, keys_usage_pct.
   */
  private function extractOpcacheStatsMetrics(array $stats): array {
    $max_keys = $stats['max_cached_keys'] ?? 0;
    $num_keys = $stats['num_cached_keys'] ?? 0;

    return [
      'oom_restarts' => $stats['oom_restarts'] ?? 0,
      'hit_rate' => round($stats['opcache_hit_rate'] ?? 0, 1),
      'cached_scripts' => $stats['num_cached_scripts'] ?? 0,
      'max_cached_keys' => $max_keys,
      'num_cached_keys' => $num_keys,
      'keys_usage_pct' => $max_keys > 0
        ? round(($num_keys / $max_keys) * 100, 1)
        : 0.0,
    ];
  }

  /**
   * Extracts OPcache interned strings metrics.
   *
   * @param array<string, mixed> $interned
   *   The interned_strings_usage section from opcache_get_status().
   *
   * @return array<string, float|int>
   *   Interned string metrics: interned_used_mb, interned_free_mb,
   *   interned_total_mb, interned_usage_pct, interned_strings_count.
   */
  private function extractOpcacheInternedMetrics(array $interned): array {
    $used = (int) ($interned['used_memory'] ?? 0);
    $free = (int) ($interned['free_memory'] ?? 0);
    $total = $used + $free;

    return [
      'interned_used_mb' => round($used / 1048576, 1),
      'interned_free_mb' => round($free / 1048576, 1),
      'interned_total_mb' => round($total / 1048576, 1),
      'interned_usage_pct' => $total > 0
        ? round(($used / $total) * 100, 1)
        : 0.0,
      'interned_strings_count' => $interned['number_of_strings'] ?? 0,
    ];
  }

  /**
   * Checks if OPcache wasted memory exceeds the threshold.
   *
   * @param float $wasted_pct
   *   The wasted memory percentage.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkOpcacheWastedMemory(float $wasted_pct, array &$results, array &$counters): void {
    if ($wasted_pct <= 5.0) {
      return;
    }

    $results[] = $this->createResultItem(
      'warning',
      'PHP_OPCACHE_WASTED',
      $this->t('OPcache wasted memory is @pct% — consider restarting PHP-FPM or increasing opcache.max_wasted_percentage', [
        '@pct' => $wasted_pct,
      ]),
      [
        'wasted_pct' => $wasted_pct,
        'category' => 'opcache',
        'impact' => 'medium',
        'description' => 'High wasted memory indicates many script invalidations. A PHP-FPM restart or increasing max_wasted_percentage may help.',
      ]
    );
    $counters['warnings']++;
  }

  /**
   * Checks if OPcache has experienced out-of-memory restarts.
   *
   * @param int $oom_restarts
   *   The number of OOM restarts.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkOpcacheOomRestarts(int $oom_restarts, array &$results, array &$counters): void {
    if ($oom_restarts === 0) {
      return;
    }

    $results[] = $this->createResultItem(
      'error',
      'PHP_OPCACHE_OOM',
      $this->t('OPcache has restarted @count time(s) due to insufficient memory — increase opcache.memory_consumption', [
        '@count' => $oom_restarts,
      ]),
      [
        'oom_restarts' => $oom_restarts,
        'category' => 'opcache',
        'impact' => 'high',
        'description' => 'Out-of-memory restarts flush the entire cache, causing a performance drop until all scripts are re-cached.',
      ]
    );
    $counters['errors']++;
  }

  /**
   * Checks if OPcache memory usage exceeds the warning threshold.
   *
   * Warns when the allocated OPcache shared memory is nearly full,
   * indicating that opcache.memory_consumption should be increased.
   *
   * @param array<string, mixed> $opcache_status
   *   OPcache status metrics.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkOpcacheMemoryUsage(array $opcache_status, array &$results, array &$counters): void {
    $usage_pct = $opcache_status['memory_usage_pct'] ?? 0.0;
    if ($usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD) {
      return;
    }

    $results[] = $this->createResultItem(
      'warning',
      'PHP_OPCACHE_MEMORY_FULL',
      $this->t('OPcache memory usage is @pct% (@used MB of @total MB) — consider increasing opcache.memory_consumption', [
        '@pct' => $usage_pct,
        '@used' => $opcache_status['used_mb'],
        '@total' => $opcache_status['total_mb'],
      ]),
      [
        'usage_pct' => $usage_pct,
        'used_mb' => $opcache_status['used_mb'],
        'free_mb' => $opcache_status['free_mb'],
        'total_mb' => $opcache_status['total_mb'],
        'category' => 'opcache',
        'impact' => 'high',
        'description' => 'OPcache shared memory is nearly full. When it runs out, new scripts cannot be cached and OPcache may restart, flushing the entire cache. Increase opcache.memory_consumption in php.ini.',
      ]
    );
    $counters['warnings']++;
  }

  /**
   * Checks if OPcache interned strings buffer is nearly full.
   *
   * Interned strings store deduplicated strings (class names, property names,
   * doc comments, etc.). When this buffer fills up, PHP falls back to
   * per-process string storage, increasing memory usage across workers.
   *
   * @param array<string, mixed> $opcache_status
   *   OPcache status metrics.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkOpcacheInternedStringsUsage(array $opcache_status, array &$results, array &$counters): void {
    $usage_pct = $opcache_status['interned_usage_pct'] ?? 0.0;
    if ($usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD) {
      return;
    }

    $results[] = $this->createResultItem(
      'warning',
      'PHP_OPCACHE_INTERNED_FULL',
      $this->t('OPcache interned strings buffer usage is @pct% (@used MB of @total MB) — consider increasing opcache.interned_strings_buffer', [
        '@pct' => $usage_pct,
        '@used' => $opcache_status['interned_used_mb'],
        '@total' => $opcache_status['interned_total_mb'],
      ]),
      [
        'usage_pct' => $usage_pct,
        'used_mb' => $opcache_status['interned_used_mb'],
        'free_mb' => $opcache_status['interned_free_mb'],
        'total_mb' => $opcache_status['interned_total_mb'],
        'category' => 'opcache',
        'impact' => 'medium',
        'description' => 'The interned strings buffer is nearly full. When exhausted, PHP falls back to per-process string allocation, increasing memory usage across all PHP-FPM workers. Increase opcache.interned_strings_buffer in php.ini.',
      ]
    );
    $counters['warnings']++;
  }

  /**
   * Checks if cached scripts/keys are approaching the maximum slots.
   *
   * OPcache uses a hash table with a fixed number of slots determined by
   * opcache.max_accelerated_files. The actual slot count is rounded up to the
   * next prime from an internal set (e.g. 10000 becomes 16229). When the hash
   * table fills up, new scripts cannot be cached, degrading performance.
   *
   * @param array<string, mixed> $opcache_status
   *   OPcache status metrics.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   *
   * @see https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.max-accelerated-files
   */
  private function checkOpcacheCachedKeysUsage(array $opcache_status, array &$results, array &$counters): void {
    $max_keys = $opcache_status['max_cached_keys'] ?? 0;
    $num_keys = $opcache_status['num_cached_keys'] ?? 0;
    if ($max_keys === 0) {
      return;
    }

    $usage_pct = $opcache_status['keys_usage_pct'];
    if ($usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD) {
      return;
    }

    $configured_value = (int) ini_get('opcache.max_accelerated_files');
    $effective_slots = $this->resolveEffectiveMaxFiles($configured_value);

    $results[] = $this->createResultItem(
      'warning',
      'PHP_OPCACHE_KEYS_FULL',
      $this->t('OPcache hash table usage is @pct% (@keys of @max slots) — increase opcache.max_accelerated_files (configured: @configured, effective: @effective)', [
        '@pct' => $usage_pct,
        '@keys' => $num_keys,
        '@max' => $max_keys,
        '@configured' => $configured_value,
        '@effective' => $effective_slots,
      ]),
      [
        'usage_pct' => $usage_pct,
        'num_cached_keys' => $num_keys,
        'max_cached_keys' => $max_keys,
        'cached_scripts' => $opcache_status['cached_scripts'],
        'configured_max_files' => $configured_value,
        'effective_max_files' => $effective_slots,
        'category' => 'opcache',
        'impact' => 'high',
        'description' => 'The OPcache hash table is nearly full. OPcache rounds opcache.max_accelerated_files up to the next prime number from a fixed set (e.g. 10000 → 16229). When all slots are used, new scripts cannot be cached. Increase opcache.max_accelerated_files in php.ini.',
      ]
    );
    $counters['warnings']++;
  }

  /**
   * Checks realpath cache runtime status for usage and open_basedir impact.
   *
   * PHP's realpath cache stores resolved filesystem paths to avoid redundant
   * stat() calls. Drupal autoloads thousands of files per request, so a full
   * cache causes significant performance degradation. Additionally, when
   * open_basedir is active, PHP completely disables the realpath cache.
   *
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array with 'errors', 'warnings', 'notices' keys.
   *
   * @return array<string, mixed>
   *   Realpath cache status data including used_bytes, configured_bytes,
   *   usage_pct, entry_count, ttl, and open_basedir_active.
   */
  private function checkRealpathCacheStatus(array &$results, array &$counters): array {
    $configured_raw = (string) ini_get('realpath_cache_size');
    $configured_bytes = $this->parseBytes($configured_raw);
    $used_bytes = realpath_cache_size();
    $ttl = (int) ini_get('realpath_cache_ttl');
    $open_basedir = (string) ini_get('open_basedir');
    $open_basedir_active = $open_basedir !== '';
    $entries = realpath_cache_get();
    $entry_count = count($entries);

    $usage_pct = $configured_bytes > 0
      ? round(($used_bytes / $configured_bytes) * 100, 2)
      : 0.0;

    $realpath_status = [
      'used_bytes' => $used_bytes,
      'configured_bytes' => $configured_bytes,
      'configured_display' => $configured_raw,
      'used_display' => $this->formatBytesHuman($used_bytes),
      'configured_human' => $this->formatBytesHuman($configured_bytes),
      'usage_pct' => $usage_pct,
      'entry_count' => $entry_count,
      'ttl' => $ttl,
      'open_basedir_active' => $open_basedir_active,
      'open_basedir_value' => $open_basedir_active ? $open_basedir : '',
    ];

    $this->checkRealpathCacheUsage($realpath_status, $results, $counters);
    $this->checkRealpathOpenBasedir($realpath_status, $results, $counters);

    return $realpath_status;
  }

  /**
   * Checks if realpath cache usage exceeds warning or critical thresholds.
   *
   * @param array<string, mixed> $realpath_status
   *   Realpath cache status metrics.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkRealpathCacheUsage(array $realpath_status, array &$results, array &$counters): void {
    $usage_pct = $realpath_status['usage_pct'];

    // Skip check if open_basedir is active (cache is disabled anyway).
    if ($realpath_status['open_basedir_active']) {
      return;
    }

    if ($usage_pct >= self::REALPATH_CACHE_CRITICAL_THRESHOLD) {
      $recommended = $this->formatBytesHuman($realpath_status['configured_bytes'] * 2);
      $results[] = $this->createResultItem(
        'warning',
        'PHP_REALPATH_CACHE_CRITICAL',
        $this->t('Realpath cache usage is @pct% (@used of @configured) — double realpath_cache_size to at least @recommended', [
          '@pct' => $usage_pct,
          '@used' => $realpath_status['used_display'],
          '@configured' => $realpath_status['configured_human'],
          '@recommended' => $recommended,
        ]),
        [
          'usage_pct' => $usage_pct,
          'used_bytes' => $realpath_status['used_bytes'],
          'configured_bytes' => $realpath_status['configured_bytes'],
          'entry_count' => $realpath_status['entry_count'],
          'category' => 'realpath',
          'impact' => 'high',
          'description' => 'The realpath cache is nearly full. When exhausted, PHP must resolve every file path via the filesystem on every request, causing thousands of extra stat() system calls. Drupal autoloads thousands of classes per request — a full realpath cache causes significant performance degradation. Double the realpath_cache_size value in php.ini.',
        ]
      );
      $counters['warnings']++;
    }
    elseif ($usage_pct >= self::REALPATH_CACHE_WARNING_THRESHOLD) {
      $results[] = $this->createResultItem(
        'notice',
        'PHP_REALPATH_CACHE_WARNING',
        $this->t('Realpath cache usage is @pct% (@used of @configured) — monitor and consider increasing realpath_cache_size', [
          '@pct' => $usage_pct,
          '@used' => $realpath_status['used_display'],
          '@configured' => $realpath_status['configured_human'],
        ]),
        [
          'usage_pct' => $usage_pct,
          'used_bytes' => $realpath_status['used_bytes'],
          'configured_bytes' => $realpath_status['configured_bytes'],
          'entry_count' => $realpath_status['entry_count'],
          'category' => 'realpath',
          'impact' => 'medium',
          'description' => 'The realpath cache is filling up. While not yet critical, continued growth (e.g. enabling more modules or using complex autoloading) may exhaust the cache. Consider increasing realpath_cache_size in php.ini.',
        ]
      );
      $counters['notices']++;
    }
  }

  /**
   * Checks if open_basedir is active, which disables the realpath cache.
   *
   * @param array<string, mixed> $realpath_status
   *   Realpath cache status metrics.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function checkRealpathOpenBasedir(array $realpath_status, array &$results, array &$counters): void {
    if (!$realpath_status['open_basedir_active']) {
      return;
    }

    $results[] = $this->createResultItem(
      'notice',
      'PHP_REALPATH_CACHE_DISABLED',
      $this->t('Realpath cache is disabled because open_basedir is active (@value) — realpath_cache_size and realpath_cache_ttl settings have no effect', [
        '@value' => $realpath_status['open_basedir_value'],
      ]),
      [
        'open_basedir' => $realpath_status['open_basedir_value'],
        'category' => 'realpath',
        'impact' => 'low',
        'description' => 'When open_basedir is set, PHP completely disables the realpath cache. Every file path resolution requires a filesystem stat() call. This is a PHP limitation — the only way to restore the cache is to remove the open_basedir restriction (if your security policy allows it).',
      ]
    );
    $counters['notices']++;
  }

  /**
   * Formats a byte value into a human-readable string.
   *
   * @param int $bytes
   *   The value in bytes.
   *
   * @return string
   *   A formatted string like "4.0 MB" or "512 KB".
   */
  private function formatBytesHuman(int $bytes): string {
    if ($bytes >= 1073741824) {
      return number_format($bytes / 1073741824, 1) . ' GB';
    }
    if ($bytes >= 1048576) {
      return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
      return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
  }

  /**
   * Resolves the effective max_accelerated_files from the configured value.
   *
   * OPcache internally rounds the configured value up to the next prime
   * from a fixed set. This method replicates that logic.
   *
   * @param int $configured
   *   The configured opcache.max_accelerated_files value.
   *
   * @return int
   *   The effective number of hash table slots.
   */
  private function resolveEffectiveMaxFiles(int $configured): int {
    foreach (self::OPCACHE_PRIME_SLOTS as $prime) {
      if ($prime >= $configured) {
        return $prime;
      }
    }
    // If configured exceeds all primes, return the largest.
    $slots = self::OPCACHE_PRIME_SLOTS;
    // @phpstan-ignore ternary.alwaysTrue
    return end($slots) ?: $configured;
  }

  /**
   * Checks required and recommended PHP extensions.
   *
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append issues to.
   * @param array<string, int> &$counters
   *   Counters array with 'errors', 'warnings', 'notices' keys.
   *
   * @return array<string, array<string, mixed>>
   *   Extensions data keyed by extension name.
   */
  private function checkPhpExtensions(array &$results, array &$counters): array {
    $extensions = [];

    foreach (self::PHP_RECOMMENDED_EXTENSIONS as $ext => $spec) {
      $loaded = $this->isExtensionLoaded($ext);
      $alt_loaded = (!$loaded && isset($spec['alternative']))
        ? extension_loaded($spec['alternative'])
        : FALSE;

      $extensions[$ext] = [
        'loaded' => $loaded,
        'required' => $spec['required'],
        'alternative' => $spec['alternative'] ?? NULL,
        'alternative_loaded' => $alt_loaded,
      ];

      if (!$loaded && !$alt_loaded) {
        $this->addExtensionIssue($ext, $spec, $results, $counters);
      }
    }

    return $extensions;
  }

  /**
   * Checks if a PHP extension is loaded, with OPcache fallback.
   *
   * @param string $ext
   *   The extension name.
   *
   * @return bool
   *   TRUE if the extension is loaded.
   */
  private function isExtensionLoaded(string $ext): bool {
    $loaded = extension_loaded($ext);

    // OPcache is a Zend Extension, so extension_loaded() may return FALSE
    // even when it is compiled into PHP and fully functional. Fall back to
    // checking whether its API functions exist.
    if (!$loaded && $ext === 'opcache') {
      $loaded = function_exists('opcache_get_status');
    }

    return $loaded;
  }

  /**
   * Adds a result item for a missing PHP extension.
   *
   * @param string $ext
   *   The extension name.
   * @param array<string, mixed> $spec
   *   The extension specification.
   * @param array<int, array<string, mixed>> &$results
   *   Results array to append to.
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function addExtensionIssue(string $ext, array $spec, array &$results, array &$counters): void {
    $severity = $spec['severity'];
    $message = $spec['required']
      ? $this->t('Required PHP extension "@ext" is not loaded', ['@ext' => $ext])
      : $this->t('Recommended PHP extension "@ext" is not loaded', ['@ext' => $ext]);

    $results[] = $this->createResultItem(
      $severity,
      'PHP_EXT_' . strtoupper($ext),
      $message,
      [
        'extension' => $ext,
        'required' => $spec['required'],
        'description' => $spec['description'],
        'category' => 'extensions',
        'impact' => $spec['impact'] ?? 'medium',
      ]
    );
    $this->incrementSeverityCounter($severity, $counters);
  }

  /**
   * Calculates total possible impact points from all PHP checks.
   *
   * @return int
   *   The total possible impact points.
   */
  private function calculateTotalPossiblePoints(): int {
    $total = 0;

    foreach (self::PHP_RECOMMENDED_CONFIG as $spec) {
      // Skip informational-only directives from scoring.
      if (!empty($spec['informational'])) {
        continue;
      }
      $total += self::IMPACT_POINTS[$spec['impact']];
    }
    foreach (self::PHP_RECOMMENDED_EXTENSIONS as $spec) {
      $total += self::IMPACT_POINTS[$spec['impact']];
    }

    // OPcache runtime checks:
    // - wasted memory (medium)
    // - OOM restarts (high)
    // - memory usage near full (high)
    // - interned strings buffer near full (medium)
    // - cached keys near full (high).
    $total += self::IMPACT_POINTS['medium'];
    $total += self::IMPACT_POINTS['high'];
    $total += self::IMPACT_POINTS['high'];
    $total += self::IMPACT_POINTS['medium'];
    $total += self::IMPACT_POINTS['high'];

    // Cross-check: post_max_size vs upload_max_filesize (medium).
    $total += self::IMPACT_POINTS['medium'];

    // Realpath cache runtime checks:
    // - cache usage critical (high)
    // - cache usage warning (medium)
    // - open_basedir disabling cache (low).
    $total += self::IMPACT_POINTS['high'];
    $total += self::IMPACT_POINTS['medium'];
    $total += self::IMPACT_POINTS['low'];

    return $total;
  }

  /**
   * Increments the appropriate severity counter.
   *
   * @param string $severity
   *   The severity level ('error', 'warning', or 'notice').
   * @param array<string, int> &$counters
   *   Counters array to increment.
   */
  private function incrementSeverityCounter(string $severity, array &$counters): void {
    match ($severity) {
      'error' => $counters['errors']++,
      'warning' => $counters['warnings']++,
      default => $counters['notices']++,
    };
  }

  /**
   * Builds content for the PHP configuration check.
   *
   * Shows a table with all checked directives and their current vs recommended
   * values, followed by a faceted issue list for any problems found.
   *
   * @param array<string, mixed> $data
   *   The data array from analyze().
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function buildPhpConfigContent(array $data): array {
    $php_config = $data['php_config_analysis'] ?? [];
    $files = $data['_files'] ?? [];

    $sections = [
      'config_table' => $this->buildConfigDirectivesTable($php_config['config_values'] ?? []),
      'opcache_table' => $this->buildOpcacheStatusTable($php_config['opcache_status'] ?? []),
      'realpath_table' => $this->buildRealpathCacheStatusTable($php_config['realpath_status'] ?? []),
      'extensions_table' => $this->buildExtensionsTable($php_config['extensions'] ?? []),
      'issues' => $this->buildPhpConfigIssueList($files['php_config']['results'] ?? []),
    ];

    return array_filter($sections);
  }

  /**
   * Builds the configuration directives table.
   *
   * @param array<string, array<string, mixed>> $config_values
   *   The config values keyed by directive name.
   *
   * @return array<string, mixed>
   *   A render array for the table, or empty array if no values.
   */
  private function buildConfigDirectivesTable(array $config_values): array {
    if (empty($config_values)) {
      return [];
    }

    $headers = [
      $this->ui->header((string) $this->t('Directive'), 'left', '35%'),
      $this->ui->header((string) $this->t('Current'), 'left'),
      $this->ui->header((string) $this->t('Recommended'), 'left'),
      $this->ui->header((string) $this->t('Status'), 'center'),
    ];

    $category_labels = [
      'opcache' => (string) $this->t('OPcache'),
      'limits' => (string) $this->t('Resource Limits'),
      'realpath' => (string) $this->t('Realpath Cache'),
      'error_handling' => (string) $this->t('Error Handling'),
      'security' => (string) $this->t('Security'),
    ];

    $current_category = '';
    $rows = [];
    foreach ($config_values as $directive => $info) {
      if ($info['category'] !== $current_category) {
        $current_category = $info['category'];
        $rows[] = $this->ui->row([
          $this->ui->cell('<strong>' . ($category_labels[$current_category] ?? $current_category) . '</strong>', ['colspan' => 4]),
        ]);
      }

      $rows[] = $this->buildDirectiveRow($directive, $info);
    }

    return $this->ui->table($headers, $rows);
  }

  /**
   * Builds a single directive row for the config directives table.
   *
   * @param string $directive
   *   The php.ini directive name.
   * @param array<string, mixed> $info
   *   The directive evaluation info with ok, informational, current,
   *   and recommended keys.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildDirectiveRow(string $directive, array $info): array {
    $is_informational = !empty($info['informational']);
    $status_badge = $this->buildDirectiveStatusBadge($is_informational, $info['ok'] ?? TRUE);
    $row_severity = (!$is_informational && !($info['ok'] ?? TRUE)) ? 'warning' : NULL;

    return $this->ui->row([
      $this->ui->cell('<code>' . $directive . '</code>'),
      $this->ui->cell((string) $info['current']),
      $this->ui->cell((string) $info['recommended']),
      $this->ui->cell($status_badge, ['align' => 'center']),
    ], $row_severity);
  }

  /**
   * Builds the status badge for a PHP directive.
   *
   * @param bool $is_informational
   *   Whether this is an informational-only directive.
   * @param bool $is_ok
   *   Whether the directive passes the check.
   *
   * @return string
   *   The rendered badge markup.
   */
  private function buildDirectiveStatusBadge(bool $is_informational, bool $is_ok): string {
    if ($is_informational) {
      return $this->ui->badge((string) $this->t('Info'), 'info');
    }

    return $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('Review'), 'error');
  }

  /**
   * Builds the OPcache runtime status table.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A render array for the table, or empty array if OPcache is disabled.
   */
  private function buildOpcacheStatusTable(array $opcache_status): array {
    if (empty($opcache_status) || !($opcache_status['enabled'] ?? FALSE)) {
      return [];
    }

    $headers = [
      $this->ui->header((string) $this->t('Metric'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [
      $this->buildOpcacheMemoryUsageRow($opcache_status),
      $this->buildOpcacheWastedMemoryRow($opcache_status),
      $this->buildOpcacheInternedStringsRow($opcache_status),
      $this->buildOpcacheCachedKeysRow($opcache_status),
      [$this->ui->itemName((string) $this->t('Cached Scripts')), (string) $opcache_status['cached_scripts']],
      [$this->ui->itemName((string) $this->t('Hit Rate')), $opcache_status['hit_rate'] . '%'],
      $this->buildOpcacheOomRestartsRow($opcache_status),
    ];

    return $this->ui->table($headers, $rows, [
      'caption' => (string) $this->t('OPcache Runtime Status'),
    ]);
  }

  /**
   * Builds the wasted memory row for the OPcache status table.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildOpcacheWastedMemoryRow(array $opcache_status): array {
    $wasted_pct = $opcache_status['wasted_pct'];
    $is_ok = $wasted_pct <= 5;
    $badge = $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('High'), 'warning');

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Wasted Memory')),
      $this->ui->cell($wasted_pct . '% ' . $badge),
    ], $is_ok ? NULL : 'warning');
  }

  /**
   * Builds the OOM restarts row for the OPcache status table.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildOpcacheOomRestartsRow(array $opcache_status): array {
    $oom_restarts = $opcache_status['oom_restarts'];
    $is_ok = $oom_restarts === 0;
    $badge = $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('Critical'), 'error');

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('OOM Restarts')),
      $this->ui->cell((string) $oom_restarts . ' ' . $badge),
    ], $is_ok ? NULL : 'error');
  }

  /**
   * Builds the memory usage row for the OPcache status table.
   *
   * Shows used/total memory with a percentage and a status badge when
   * usage exceeds the warning threshold.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildOpcacheMemoryUsageRow(array $opcache_status): array {
    $usage_pct = $opcache_status['memory_usage_pct'];
    $is_ok = $usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD;
    $badge = $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('High'), 'warning');

    $value = (string) $this->t('@used MB / @total MB (@pct%)', [
      '@used' => $opcache_status['used_mb'],
      '@total' => $opcache_status['total_mb'],
      '@pct' => $usage_pct,
    ]);

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Memory Usage')),
      $this->ui->cell($value . ' ' . $badge),
    ], $is_ok ? NULL : 'warning');
  }

  /**
   * Builds the interned strings usage row for the OPcache status table.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildOpcacheInternedStringsRow(array $opcache_status): array {
    $usage_pct = $opcache_status['interned_usage_pct'];
    $is_ok = $usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD;
    $badge = $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('High'), 'warning');

    $value = (string) $this->t('@used MB / @total MB (@pct%) — @count strings', [
      '@used' => $opcache_status['interned_used_mb'],
      '@total' => $opcache_status['interned_total_mb'],
      '@pct' => $usage_pct,
      '@count' => number_format($opcache_status['interned_strings_count']),
    ]);

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Interned Strings')),
      $this->ui->cell($value . ' ' . $badge),
    ], $is_ok ? NULL : 'warning');
  }

  /**
   * Builds the cached keys row for the OPcache status table.
   *
   * Shows the number of cached keys vs the maximum available slots,
   * including the effective prime-number limit and the configured value.
   *
   * @param array<string, mixed> $opcache_status
   *   The OPcache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildOpcacheCachedKeysRow(array $opcache_status): array {
    $usage_pct = $opcache_status['keys_usage_pct'];
    $is_ok = $usage_pct <= self::OPCACHE_USAGE_WARNING_THRESHOLD;
    $badge = $is_ok
      ? $this->ui->badge((string) $this->t('OK'), 'success')
      : $this->ui->badge((string) $this->t('High'), 'warning');

    $configured_value = (int) ini_get('opcache.max_accelerated_files');
    $effective_slots = $this->resolveEffectiveMaxFiles($configured_value);

    $value = (string) $this->t('@keys / @max slots (@pct%) — configured: @configured, effective: @effective', [
      '@keys' => $opcache_status['num_cached_keys'],
      '@max' => $opcache_status['max_cached_keys'],
      '@pct' => $usage_pct,
      '@configured' => number_format($configured_value),
      '@effective' => number_format($effective_slots),
    ]);

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Cached Keys')),
      $this->ui->cell($value . ' ' . $badge),
    ], $is_ok ? NULL : 'warning');
  }

  /**
   * Builds the realpath cache runtime status table.
   *
   * Shows memory usage, entry count, TTL, and open_basedir status with
   * appropriate badges based on usage thresholds.
   *
   * @param array<string, mixed> $realpath_status
   *   The realpath cache status data from checkRealpathCacheStatus().
   *
   * @return array<string, mixed>
   *   A render array for the table, or empty array if no data.
   */
  private function buildRealpathCacheStatusTable(array $realpath_status): array {
    if (empty($realpath_status)) {
      return [];
    }

    $headers = [
      $this->ui->header((string) $this->t('Metric'), 'left', '40%'),
      $this->ui->header((string) $this->t('Value'), 'left'),
    ];

    $rows = [
      $this->buildRealpathMemoryUsageRow($realpath_status),
      $this->buildRealpathEntryCountRow($realpath_status),
      $this->buildRealpathTtlRow($realpath_status),
      $this->buildRealpathOpenBasedirRow($realpath_status),
    ];

    return $this->ui->table($headers, $rows, [
      'caption' => (string) $this->t('Realpath Cache Runtime Status'),
    ]);
  }

  /**
   * Builds the memory usage row for the realpath cache status table.
   *
   * Shows used/configured memory with a percentage and a status badge
   * based on warning (70%) and critical (85%) thresholds.
   *
   * @param array<string, mixed> $realpath_status
   *   The realpath cache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildRealpathMemoryUsageRow(array $realpath_status): array {
    $usage_pct = $realpath_status['usage_pct'];

    if ($realpath_status['open_basedir_active']) {
      $badge = $this->ui->badge((string) $this->t('Disabled'), 'info');
      $value = (string) $this->t('@used / @configured — cache disabled by open_basedir', [
        '@used' => $realpath_status['used_display'],
        '@configured' => $realpath_status['configured_human'],
      ]);
      return $this->ui->row([
        $this->ui->itemName((string) $this->t('Memory Usage')),
        $this->ui->cell($value . ' ' . $badge),
      ]);
    }

    if ($usage_pct >= self::REALPATH_CACHE_CRITICAL_THRESHOLD) {
      $badge = $this->ui->badge((string) $this->t('Critical'), 'error');
      $severity = 'error';
    }
    elseif ($usage_pct >= self::REALPATH_CACHE_WARNING_THRESHOLD) {
      $badge = $this->ui->badge((string) $this->t('Warning'), 'warning');
      $severity = 'warning';
    }
    else {
      $badge = $this->ui->badge((string) $this->t('OK'), 'success');
      $severity = NULL;
    }

    $value = (string) $this->t('@used / @configured (@pct%)', [
      '@used' => $realpath_status['used_display'],
      '@configured' => $realpath_status['configured_human'],
      '@pct' => $usage_pct,
    ]);

    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Memory Usage')),
      $this->ui->cell($value . ' ' . $badge),
    ], $severity);
  }

  /**
   * Builds the entry count row for the realpath cache status table.
   *
   * @param array<string, mixed> $realpath_status
   *   The realpath cache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildRealpathEntryCountRow(array $realpath_status): array {
    return $this->ui->row([
      $this->ui->itemName((string) $this->t('Cached Entries')),
      $this->ui->cell((string) number_format($realpath_status['entry_count'])),
    ]);
  }

  /**
   * Builds the TTL row for the realpath cache status table.
   *
   * @param array<string, mixed> $realpath_status
   *   The realpath cache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildRealpathTtlRow(array $realpath_status): array {
    return $this->ui->row([
      $this->ui->itemName((string) $this->t('TTL')),
      $this->ui->cell($realpath_status['ttl'] . 's'),
    ]);
  }

  /**
   * Builds the open_basedir status row for the realpath cache status table.
   *
   * When open_basedir is active, PHP disables the realpath cache entirely.
   * This row highlights that condition with an appropriate badge.
   *
   * @param array<string, mixed> $realpath_status
   *   The realpath cache status data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildRealpathOpenBasedirRow(array $realpath_status): array {
    if ($realpath_status['open_basedir_active']) {
      $badge = $this->ui->badge((string) $this->t('Active — cache disabled'), 'warning');
      return $this->ui->row([
        $this->ui->itemName((string) $this->t('open_basedir')),
        $this->ui->cell($realpath_status['open_basedir_value'] . ' ' . $badge),
      ], 'warning');
    }

    $badge = $this->ui->badge((string) $this->t('OK'), 'success');
    return $this->ui->row([
      $this->ui->itemName((string) $this->t('open_basedir')),
      $this->ui->cell((string) $this->t('(not set)') . ' ' . $badge),
    ]);
  }

  /**
   * Builds the PHP extensions table.
   *
   * @param array<string, array<string, mixed>> $extensions
   *   The extensions data keyed by extension name.
   *
   * @return array<string, mixed>
   *   A render array for the table, or empty array if no extensions.
   */
  private function buildExtensionsTable(array $extensions): array {
    if (empty($extensions)) {
      return [];
    }

    $headers = [
      $this->ui->header((string) $this->t('Extension'), 'left', '30%'),
      $this->ui->header((string) $this->t('Type'), 'left'),
      $this->ui->header((string) $this->t('Status'), 'center'),
    ];

    $rows = [];
    foreach ($extensions as $ext => $info) {
      $rows[] = $this->buildExtensionRow($ext, $info);
    }

    return $this->ui->table($headers, $rows, [
      'caption' => (string) $this->t('PHP Extensions'),
    ]);
  }

  /**
   * Builds a single extension row for the extensions table.
   *
   * @param string $ext
   *   The extension name.
   * @param array<string, mixed> $info
   *   The extension info with 'loaded', 'required', 'alternative',
   *   'alternative_loaded' keys.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildExtensionRow(string $ext, array $info): array {
    $type = $info['required']
      ? (string) $this->t('Required')
      : (string) $this->t('Recommended');

    [$status, $severity] = $this->getExtensionStatusBadge($info);

    return $this->ui->row([
      $this->ui->cell('<code>' . $ext . '</code>'),
      $type,
      $this->ui->cell($status, ['align' => 'center']),
    ], $severity);
  }

  /**
   * Determines the status badge and severity for an extension.
   *
   * @param array<string, mixed> $info
   *   The extension info.
   *
   * @return array{string, string|null}
   *   A tuple of [badge_markup, severity_or_null].
   */
  private function getExtensionStatusBadge(array $info): array {
    if ($info['loaded']) {
      return [$this->ui->badge((string) $this->t('Loaded'), 'success'), NULL];
    }
    if ($info['alternative_loaded']) {
      return [
        $this->ui->badge($this->plainText($this->t('Alternative: @alt', ['@alt' => $info['alternative']])), 'success'),
        NULL,
      ];
    }
    $severity = $info['required'] ? 'error' : 'warning';
    return [$this->ui->badge((string) $this->t('Missing'), $severity), $severity];
  }

  /**
   * Builds the faceted issue list for PHP config problems.
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array from the php_config section.
   *
   * @return array<string, mixed>
   *   A render array for the issue list, or empty array if no issues.
   */
  private function buildPhpConfigIssueList(array $results): array {
    if (empty($results)) {
      return [];
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All PHP configuration checks passed.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        $description = $details['description'] ?? '';
        $tags = ['config'];
        if (!empty($details['category'])) {
          $tags[] = $details['category'];
        }

        return [
          'severity' => $item['severity'] ?? 'warning',
          'code' => $item['code'] ?? 'PHP_CFG',
          'label' => $item['message'] ?? '',
          'description' => $description ? ['#markup' => '<p>' . $description . '</p>'] : NULL,
          'tags' => $tags,
        ];
      }
    );
  }

  /**
   * Normalizes an INI boolean value to '0' or '1'.
   *
   * @param string $value
   *   The raw ini_get() value.
   *
   * @return string
   *   '0' or '1'.
   */
  protected function normalizeIniBoolean(string $value): string {
    $lower = strtolower(trim($value));
    if (in_array($lower, ['1', 'on', 'yes', 'true'], TRUE)) {
      return '1';
    }
    return '0';
  }

  /**
   * Parses a PHP ini byte value (e.g., '128M', '4096K') into bytes.
   *
   * @param string $value
   *   The ini value string.
   *
   * @return int
   *   The value in bytes.
   */
  protected function parseBytes(string $value): int {
    $value = trim($value);
    $last = strtolower(substr($value, -1));
    $num = (int) $value;

    return match ($last) {
      'g' => $num * 1073741824,
      'm' => $num * 1048576,
      'k' => $num * 1024,
      default => $num,
    };
  }

  /**
   * Analyzes database version compatibility.
   *
   * @param string $drupal_major
   *   The Drupal major version (e.g., '10').
   *
   * @return array<string, mixed>
   *   Analysis results with errors, warnings, notices counts.
   */
  protected function analyzeDatabaseVersion(string $drupal_major): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;
    $is_compatible = TRUE;

    try {
      $db_version = $this->database->version();
      $db_driver = $this->database->driver();

      $compatibility = $this->checkDatabaseCompatibility($db_driver, $db_version, $drupal_major);

      if (!$compatibility['compatible']) {
        $results[] = $this->createResultItem(
          'error',
          'DATABASE_INCOMPATIBLE',
          $this->t('@driver @version is not compatible with Drupal @drupal. Minimum required: @minimum', [
            '@driver' => $compatibility['name'],
            '@version' => $db_version,
            '@drupal' => $drupal_major,
            '@minimum' => $compatibility['minimum'],
          ]),
          [
            'driver' => $db_driver,
            'version' => $db_version,
            'minimum_required' => $compatibility['minimum'],
          ]
        );
        $errors++;
        $is_compatible = FALSE;
      }
    }
    catch (\Exception $e) {
      $results[] = $this->createResultItem(
        'error',
        'DATABASE_ERROR',
        $this->t('Unable to determine database version: @error', ['@error' => $e->getMessage()]),
        ['error' => $e->getMessage()]
      );
      $errors++;
      $is_compatible = FALSE;
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
      'is_compatible' => $is_compatible,
    ];
  }

  /**
   * Checks database compatibility with Drupal version.
   *
   * @param string $driver
   *   The database driver.
   * @param string $version
   *   The database version.
   * @param string $drupal_major
   *   The Drupal major version.
   *
   * @return array<string, mixed>
   *   Compatibility info with 'compatible', 'name', 'minimum' keys.
   */
  protected function checkDatabaseCompatibility(string $driver, string $version, string $drupal_major): array {
    $clean_version = $this->extractCleanVersion($version);
    $db_info = $this->getDatabaseInfo($driver, $version, $drupal_major);

    return [
      'compatible' => version_compare($clean_version, $db_info['minimum'], '>='),
      'name' => $db_info['name'],
      'minimum' => $db_info['minimum'],
    ];
  }

  /**
   * Extracts a clean version number from a version string.
   *
   * @param string $version
   *   The raw version string.
   *
   * @return string
   *   The cleaned version number.
   */
  private function extractCleanVersion(string $version): string {
    $clean_version = (string) preg_replace('/[^0-9.]/', '', $version);
    if (preg_match('/(\d+\.\d+(\.\d+)?)/', $clean_version, $matches)) {
      $clean_version = $matches[1];
    }
    return $clean_version;
  }

  /**
   * Gets database name and minimum version for a given driver.
   *
   * @param string $driver
   *   The database driver.
   * @param string $version
   *   The raw database version string.
   * @param string $drupal_major
   *   The Drupal major version.
   *
   * @return array{name: string, minimum: string}
   *   Array with 'name' and 'minimum' keys.
   */
  private function getDatabaseInfo(string $driver, string $version, string $drupal_major): array {
    if ($driver === 'mysql') {
      return $this->getMysqlInfo($version, $drupal_major);
    }

    $driver_map = [
      'pgsql' => [
        'name' => 'PostgreSQL',
        'defaults' => self::PGSQL_REQUIREMENTS,
        'fallback' => '12.0',
      ],
      'sqlite' => [
        'name' => 'SQLite',
        'defaults' => self::SQLITE_REQUIREMENTS,
        'fallback' => '3.26',
      ],
    ];

    if (isset($driver_map[$driver])) {
      $info = $driver_map[$driver];
      return [
        'name' => $info['name'],
        'minimum' => $info['defaults'][$drupal_major] ?? $info['fallback'],
      ];
    }

    return [
      'name' => $driver,
      'minimum' => '0.0.0',
    ];
  }

  /**
   * Gets MySQL/MariaDB name and minimum version.
   *
   * @param string $version
   *   The raw database version string.
   * @param string $drupal_major
   *   The Drupal major version.
   *
   * @return array{name: string, minimum: string}
   *   Array with 'name' and 'minimum' keys.
   */
  private function getMysqlInfo(string $version, string $drupal_major): array {
    $is_mariadb = stripos($version, 'mariadb') !== FALSE || stripos($version, '-maria') !== FALSE;

    if ($is_mariadb) {
      return [
        'name' => 'MariaDB',
        'minimum' => self::MYSQL_REQUIREMENTS[$drupal_major]['mariadb'] ?? '10.3.7',
      ];
    }

    return [
      'name' => 'MySQL',
      'minimum' => self::MYSQL_REQUIREMENTS[$drupal_major]['mysql'] ?? '5.7.8',
    ];
  }

  /**
   * Analyzes MySQL/MariaDB server configuration variables.
   *
   * Queries SHOW VARIABLES for each variable defined in
   * MYSQL_RECOMMENDED_CONFIG and compares against recommended values.
   * Only runs for MySQL/MariaDB drivers — other databases are skipped.
   *
   * @return array<string, mixed>
   *   Analysis results with results, errors, warnings, notices,
   *   config_values, and total_possible_points.
   */
  protected function analyzeDatabaseConfiguration(): array {
    $results = [];
    $counters = ['errors' => 0, 'warnings' => 0, 'notices' => 0];
    $config_values = [];

    try {
      $driver = $this->database->driver();
    }
    catch (\Exception $e) {
      return [
        'results' => $results,
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'config_values' => [],
        'total_possible_points' => 0,
      ];
    }

    // Only analyze MySQL/MariaDB variables.
    if ($driver !== 'mysql') {
      return [
        'results' => $results,
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'config_values' => [],
        'total_possible_points' => 0,
        'skipped' => TRUE,
        'driver' => $driver,
      ];
    }

    foreach (self::MYSQL_RECOMMENDED_CONFIG as $variable => $spec) {
      // MySQL 8.0.30+ sizes the redo log with innodb_redo_log_capacity;
      // innodb_log_file_size is deprecated there and not the effective size.
      if ($variable === 'innodb_log_file_size' && $this->getMysqlVariable('innodb_redo_log_capacity') !== NULL) {
        $variable = 'innodb_redo_log_capacity';
        $spec = self::MYSQL_REDO_LOG_CAPACITY;
      }
      $current = $this->getMysqlVariable($variable);
      if ($current === NULL) {
        $config_values[$variable] = [
          'label' => $spec['label'],
          'current' => '(unknown)',
          'recommended' => (string) $spec['recommended'],
          'ok' => TRUE,
          'category' => $spec['category'],
        ];
        continue;
      }

      [$is_ok, $current_display, $recommended_display] = $this->compareDirectiveValue(
        $spec['comparison'],
        $current,
        (string) $spec['recommended'],
        $spec
      );

      $config_values[$variable] = [
        'label' => $spec['label'],
        'current' => $current_display,
        'recommended' => $recommended_display,
        'ok' => $is_ok,
        'category' => $spec['category'],
      ];

      if (!$is_ok) {
        $severity = $spec['severity'];
        // Build message without t() to avoid double HTML-escaping of
        // symbols like ≥, ≤ that appear in display values.
        $message = $spec['label'] . ': current value "' . $current_display . '" does not meet the recommended value (' . $recommended_display . ')';
        $results[] = $this->createResultItem(
          $severity,
          'DB_CFG_' . strtoupper(str_replace(['.', '-'], '_', $variable)),
          $message,
          [
            'variable' => $variable,
            'current' => $current_display,
            'recommended' => $recommended_display,
            'description' => $spec['description'],
            'category' => $spec['category'],
            'impact' => $spec['impact'],
          ]
        );
        $this->incrementSeverityCounter($severity, $counters);
      }
    }

    // Calculate total possible points for MySQL checks.
    $total_possible = 0;
    foreach (self::MYSQL_RECOMMENDED_CONFIG as $spec) {
      $total_possible += self::IMPACT_POINTS[$spec['impact']];
    }

    return [
      'results' => $results,
      'errors' => $counters['errors'],
      'warnings' => $counters['warnings'],
      'notices' => $counters['notices'],
      'config_values' => $config_values,
      'total_possible_points' => $total_possible,
    ];
  }

  /**
   * Queries a single MySQL server variable.
   *
   * @param string $variable
   *   The variable name (e.g. 'innodb_buffer_pool_size').
   *
   * @return string|null
   *   The variable value, or NULL if not found.
   */
  private function getMysqlVariable(string $variable): ?string {
    try {
      $statement = $this->database->query("SHOW VARIABLES LIKE :variable", [
        ':variable' => $variable,
      ]);
      if (!$statement instanceof StatementInterface) {
        return NULL;
      }
      $result = $statement->fetchAssoc();
      return $result['Value'] ?? NULL;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Analyzes system requirements from hook_requirements.
   *
   * @return array<string, mixed>
   *   Analysis results.
   */
  protected function analyzeSystemRequirements(): array {
    // Like the status report: every .install file is loaded and the
    // requirements alter hook runs.
    $requirements = $this->systemManager->listRequirements();

    $results = [];
    $errors = 0;
    $warnings = 0;
    $cron_ok = TRUE;
    $updates_ok = TRUE;

    foreach ($requirements as $key => $requirement) {
      $key = (string) $key;
      $severity = $this->normalizeRequirementSeverity($requirement['severity'] ?? self::SEVERITY_OK);

      $this->trackSubsystemStatus($key, $severity, $cron_ok, $updates_ok);

      $result_item = $this->buildRequirementResultItem($key, $requirement, $severity);
      if ($result_item !== NULL) {
        $results[] = $result_item;
        $severity === self::SEVERITY_ERROR ? $errors++ : $warnings++;
      }
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => 0,
      'cron_ok' => $cron_ok,
      'updates_ok' => $updates_ok,
      'total_requirements' => count($requirements),
    ];
  }

  /**
   * Normalizes a requirement severity to its int representation.
   *
   * Drupal 11.2 deprecated returning int severities from hook_requirements()
   * in favor of the \Drupal\Core\Extension\Requirement\RequirementSeverity
   * enum. Both forms are accepted until Drupal 12. Unwrap the enum to its
   * int-backed value so downstream comparisons against REQUIREMENT_* keep
   * working on every supported core version (10.2+ and 11.x).
   *
   * @param mixed $severity
   *   The raw severity value from a hook_requirements() implementation.
   *
   * @return int
   *   The severity as an int matching the legacy REQUIREMENT_* constants.
   */
  private function normalizeRequirementSeverity(mixed $severity): int {
    if ($severity instanceof RequirementSeverity) {
      return $severity->value;
    }
    return (int) $severity;
  }

  /**
   * Tracks cron and update subsystem status based on requirement severity.
   *
   * @param string $key
   *   The requirement key.
   * @param int $severity
   *   The requirement severity level.
   * @param bool &$cron_ok
   *   Reference to cron status flag.
   * @param bool &$updates_ok
   *   Reference to updates status flag.
   */
  private function trackSubsystemStatus(string $key, int $severity, bool &$cron_ok, bool &$updates_ok): void {
    $lower_key = strtolower($key);
    if (str_contains($lower_key, 'cron')) {
      $cron_ok = $severity <= self::SEVERITY_WARNING;
    }
    if (str_contains($lower_key, 'update')) {
      $updates_ok = $severity <= self::SEVERITY_WARNING;
    }
  }

  /**
   * Builds a result item for a requirement if it has error or warning severity.
   *
   * @param string $key
   *   The requirement key.
   * @param array<string, mixed> $requirement
   *   The requirement data.
   * @param int $severity
   *   The requirement severity level.
   *
   * @return array<string, mixed>|null
   *   A result item array, or NULL if severity is not error or warning.
   */
  private function buildRequirementResultItem(string $key, array $requirement, int $severity): ?array {
    if ($severity !== self::SEVERITY_ERROR && $severity !== self::SEVERITY_WARNING) {
      return NULL;
    }

    // The message is plain text, escaped when rendered, while requirement
    // titles and values are often markup (links, emphasis).
    $title = PlainTextOutput::renderFromHtml($this->renderRequirementValue($requirement['title'] ?? $key));
    $value = PlainTextOutput::renderFromHtml($this->renderRequirementValue($requirement['value'] ?? ''));
    $description = $this->renderRequirementValue($requirement['description'] ?? '');
    $severity_label = $severity === self::SEVERITY_ERROR ? 'error' : 'warning';

    return $this->createResultItem(
      $severity_label,
      'REQ_' . strtoupper($key),
      $title . ($value ? ': ' . $value : ''),
      ['description' => $description, 'key' => $key]
    );
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, mixed> $php_analysis
   *   PHP version analysis results.
   * @param array<string, mixed> $php_config_analysis
   *   PHP configuration analysis results.
   * @param array<string, mixed> $db_analysis
   *   Database analysis results.
   * @param array<string, mixed> $db_config_analysis
   *   Database configuration analysis results.
   * @param array<string, mixed> $req_analysis
   *   Requirements analysis results.
   *
   * @return array<string, mixed>
   *   Score data with overall and factors.
   */
  protected function calculateScores(array $php_analysis, array $php_config_analysis, array $db_analysis, array $db_config_analysis, array $req_analysis): array {
    return [
      'factors' => [
        'php_version' => $this->calculatePhpVersionFactor($php_analysis),
        'php_config' => $this->calculatePhpConfigFactor($php_config_analysis),
        'database_version' => $this->calculateDatabaseVersionFactor($db_analysis),
        'database_config' => $this->calculateDatabaseConfigFactor($db_config_analysis),
        'drupal_requirements' => $this->calculateRequirementsFactor($req_analysis),
        'cron_status' => $this->calculateCronStatusFactor($req_analysis),
        'update_status' => $this->calculateUpdateStatusFactor($req_analysis),
      ],
    ];
  }

  /**
   * Calculates the PHP version score factor.
   *
   * @param array<string, mixed> $php_analysis
   *   PHP version analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculatePhpVersionFactor(array $php_analysis): array {
    $score = 0;
    if ($php_analysis['is_compatible']) {
      $score = $php_analysis['is_latest'] ? 100 : 70;
    }

    $description_map = [
      100 => (string) $this->t('Using recommended PHP version'),
      70 => (string) $this->t('PHP compatible but upgrade available'),
    ];

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['php_version'],
      'label' => (string) $this->t('PHP Version'),
      'description' => $description_map[$score] ?? (string) $this->t('PHP version not compatible'),
    ];
  }

  /**
   * Calculates the PHP configuration score factor.
   *
   * Each check has an impact level (critical=40, high=20, medium=10, low=5).
   * The score starts at 100% and is reduced proportionally by the impact
   * points of each failed check relative to the total possible points.
   *
   * @param array<string, mixed> $php_config_analysis
   *   PHP configuration analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculatePhpConfigFactor(array $php_config_analysis): array {
    $total_possible = $php_config_analysis['total_possible_points'] ?? 0;
    $lost_points = $this->calculateLostImpactPoints(array_filter(
      $php_config_analysis['results'] ?? [],
      static fn (array $result): bool => ($result['severity'] ?? '') !== 'info',
    ));

    $score = $total_possible > 0
      ? (int) round(max(0, (1 - ($lost_points / $total_possible)) * 100))
      : 100;

    $issue_count = $php_config_analysis['errors'] + $php_config_analysis['warnings'] + $php_config_analysis['notices'];

    // Values measured in the CLI are left out of the weighting (weight 0).
    return [
      'score' => $score,
      'weight' => empty($php_config_analysis['measured_in_cli']) ? self::SCORE_WEIGHTS['php_config'] : 0,
      'label' => (string) $this->t('PHP Configuration'),
      'description' => $issue_count === 0
        ? (string) $this->t('All PHP directives and extensions are properly configured')
        : $this->plainText($this->t('@count configuration issue(s) found', ['@count' => $issue_count])),
    ];
  }

  /**
   * Sums the impact points lost from failed checks.
   *
   * @param array<int, array<string, mixed>> $results
   *   The results array from PHP config analysis.
   *
   * @return int
   *   Total impact points lost.
   */
  private function calculateLostImpactPoints(array $results): int {
    $lost = 0;
    foreach ($results as $result) {
      $impact = $result['details']['impact'] ?? 'medium';
      $lost += self::IMPACT_POINTS[$impact] ?? self::IMPACT_POINTS['medium'];
    }
    return $lost;
  }

  /**
   * Calculates the database version score factor.
   *
   * @param array<string, mixed> $db_analysis
   *   Database analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateDatabaseVersionFactor(array $db_analysis): array {
    $score = $db_analysis['is_compatible'] ? 100 : 0;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['database_version'],
      'label' => (string) $this->t('Database Version'),
      'description' => $score === 100
        ? (string) $this->t('Database version compatible')
        : (string) $this->t('Database version not compatible'),
    ];
  }

  /**
   * Calculates the database configuration score factor.
   *
   * Uses the same impact-point scoring as PHP config — each failed check
   * deducts points proportional to its severity.
   *
   * @param array<string, mixed> $db_config_analysis
   *   Database configuration analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateDatabaseConfigFactor(array $db_config_analysis): array {
    $total_possible = $db_config_analysis['total_possible_points'] ?? 0;

    // If skipped (non-MySQL), give full score.
    if (!empty($db_config_analysis['skipped']) || $total_possible === 0) {
      return [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['database_config'],
        'label' => (string) $this->t('Database Configuration'),
        'description' => (string) $this->t('Database configuration analysis not applicable'),
      ];
    }

    $lost_points = $this->calculateLostImpactPoints($db_config_analysis['results'] ?? []);
    $score = (int) round(max(0, (1 - ($lost_points / $total_possible)) * 100));

    $issue_count = $db_config_analysis['errors'] + $db_config_analysis['warnings'] + $db_config_analysis['notices'];

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['database_config'],
      'label' => (string) $this->t('Database Configuration'),
      'description' => $issue_count === 0
        ? (string) $this->t('All MySQL/MariaDB variables are properly configured')
        : $this->plainText($this->t('@count configuration issue(s) found', ['@count' => $issue_count])),
    ];
  }

  /**
   * Calculates the system requirements score factor.
   *
   * @param array<string, mixed> $req_analysis
   *   Requirements analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateRequirementsFactor(array $req_analysis): array {
    $score = $this->calculateRequirementsScore($req_analysis);

    if ($req_analysis['errors'] > 0) {
      $description = $this->plainText($this->t('@count critical issues', ['@count' => $req_analysis['errors']]));
    }
    elseif ($req_analysis['warnings'] > 0) {
      $description = $this->plainText($this->t('@count warnings', ['@count' => $req_analysis['warnings']]));
    }
    else {
      $description = (string) $this->t('All requirements met');
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['drupal_requirements'],
      'label' => (string) $this->t('System Requirements'),
      'description' => $description,
    ];
  }

  /**
   * Calculates the numeric requirements score from error/warning counts.
   *
   * Penalties are cumulative (25 points per error, 10 per warning), so fixing
   * any issue never lowers the score. Warnings alone never go below 50.
   *
   * @param array<string, mixed> $req_analysis
   *   Requirements analysis results.
   *
   * @return int
   *   The calculated score (0-100).
   */
  private function calculateRequirementsScore(array $req_analysis): int {
    $errors = (int) $req_analysis['errors'];
    $score = 100 - ($errors * 25) - ((int) $req_analysis['warnings'] * 10);
    return max($errors > 0 ? 0 : 50, $score);
  }

  /**
   * Calculates the cron status score factor.
   *
   * @param array<string, mixed> $req_analysis
   *   Requirements analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateCronStatusFactor(array $req_analysis): array {
    $score = $req_analysis['cron_ok'] ? 100 : 0;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['cron_status'],
      'label' => (string) $this->t('Cron Status'),
      'description' => $score === 100
        ? (string) $this->t('Cron running correctly')
        : (string) $this->t('Cron issues detected'),
    ];
  }

  /**
   * Calculates the update status score factor.
   *
   * @param array<string, mixed> $req_analysis
   *   Requirements analysis results.
   *
   * @return array<string, mixed>
   *   The score factor array.
   */
  private function calculateUpdateStatusFactor(array $req_analysis): array {
    $score = $req_analysis['updates_ok'] ? 100 : 50;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['update_status'],
      'label' => (string) $this->t('Update Status'),
      'description' => $score === 100
        ? (string) $this->t('All modules up to date')
        : (string) $this->t('Updates available'),
    ];
  }

  /**
   * Collects current system information without running a full analysis.
   *
   * This is a lightweight public entry point for external consumers
   * (e.g., DruscanClient) that need fresh version data without the overhead
   * of a full analyze() call. The returned structure is identical to the
   * 'system_info' key in the analyze() result.
   *
   * @return array<string, mixed>
   *   System information with 'drupal', 'php', 'database', 'server' keys.
   */
  public function collectSystemInfo(): array {
    return $this->getSystemInfo(
      $this->drupalVersion,
      $this->getDrupalMajorVersion($this->drupalVersion),
      $this->getDrupalMinorVersion($this->drupalVersion),
    );
  }

  /**
   * Builds the system information array.
   *
   * @param string $drupal_version
   *   Full Drupal version.
   * @param string $drupal_major
   *   Drupal major version.
   * @param string $drupal_minor
   *   Drupal minor version.
   *
   * @return array<string, mixed>
   *   System information.
   */
  protected function getSystemInfo(string $drupal_version, string $drupal_major, string $drupal_minor): array {
    $db_info = [];
    try {
      $db_info = [
        'driver' => $this->database->driver(),
        'version' => $this->database->version(),
      ];
    }
    catch (\Exception $e) {
      $db_info = ['error' => $e->getMessage()];
    }

    return [
      'drupal' => [
        'version' => $drupal_version,
        'major' => $drupal_major,
        'minor' => $drupal_minor,
      ],
      'php' => [
        'version' => PHP_VERSION,
        'major_minor' => $this->getMajorMinorVersion(PHP_VERSION),
        'sapi' => php_sapi_name() ?: 'unknown',
        'architecture' => PHP_INT_SIZE === 8 ? '64-bit' : '32-bit',
        'supported_for_drupal' => self::PHP_COMPATIBILITY[$drupal_minor] ?? [],
      ],
      'database' => $db_info,
      'server' => [
        'software' => $this->detectWebServer(),
        'os' => PHP_OS,
      ],
    ];
  }

  /**
   * Detects the web server software and version.
   *
   * In web request context, $_SERVER['SERVER_SOFTWARE'] is the authoritative
   * source. In CLI context (drush, cron), falls back to checking for running
   * processes and then installed binaries to identify the active web server.
   *
   * @return string
   *   The web server identification string (e.g., "nginx/1.26.3"), or
   *   "unknown" if detection fails.
   */
  protected function detectWebServer(): string {
    // 1. Web request context: use the authoritative value.
    if (!empty($_SERVER['SERVER_SOFTWARE'])) {
      return (string) $_SERVER['SERVER_SOFTWARE'];
    }

    // 2. Apache module mode: apache_get_version() is available even in CLI
    //    when PHP is compiled as an Apache module (rare with FPM, but check).
    if (function_exists('apache_get_version')) {
      $version = apache_get_version();
      if ($version !== FALSE) {
        return $version;
      }
    }

    // 3. CLI context: detect the active web server from running processes.
    return $this->detectWebServerFromSystem();
  }

  /**
   * Detects the active web server by inspecting system processes and binaries.
   *
   * Checks running processes first (most reliable indicator of which server
   * is actually active), then falls back to binary version output. Requires
   * shell_exec to be available; returns "unknown" on restricted environments.
   *
   * @return string
   *   The detected web server string, or "unknown".
   */
  private function detectWebServerFromSystem(): string {
    if (!$this->isShellExecAvailable()) {
      return 'unknown';
    }

    // Check running processes to determine which server is active.
    // audit-ignore-next-line: DANGEROUS_EXEC -- constant command.
    $ps_output = shell_exec('ps axo comm 2>/dev/null');
    if (is_string($ps_output)) {
      $active = $this->identifyActiveServer($ps_output);
      if ($active !== NULL) {
        $version = $this->getServerVersion($active);
        return $version ?? $active;
      }
    }

    // Fallback: try binary version commands directly.
    return $this->detectWebServerFromBinaries();
  }

  /**
   * Checks whether shell_exec() is available in the current environment.
   *
   * Many production servers disable shell_exec via disable_functions in
   * php.ini. This method checks both function existence and the disabled
   * functions list to avoid triggering warnings or errors.
   *
   * @return bool
   *   TRUE if shell_exec can be called safely.
   */
  private function isShellExecAvailable(): bool {
    if (!function_exists('shell_exec')) {
      return FALSE;
    }

    $disabled = ini_get('disable_functions');
    if ($disabled !== FALSE && $disabled !== '') {
      $functions = array_map('trim', explode(',', strtolower($disabled)));
      if (in_array('shell_exec', $functions, TRUE)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Identifies the active web server from process list output.
   *
   * @param string $ps_output
   *   The output from `ps axo comm`.
   *
   * @return string|null
   *   'nginx' or 'apache' if detected, NULL otherwise.
   */
  private function identifyActiveServer(string $ps_output): ?string {
    if (preg_match('/\bnginx\b/', $ps_output)) {
      return 'nginx';
    }

    // Apache process names vary by OS: apache2 (Debian), httpd (RHEL/CentOS).
    if (preg_match('/\b(apache2|httpd)\b/', $ps_output)) {
      return 'apache';
    }

    return NULL;
  }

  /**
   * Gets the version string for a detected web server.
   *
   * @param string $server
   *   Either 'nginx' or 'apache'.
   *
   * @return string|null
   *   The version string (e.g., "nginx/1.26.3") or NULL.
   */
  private function getServerVersion(string $server): ?string {
    if ($server === 'nginx') {
      // Nginx writes version to stderr.
      // audit-ignore-next-line: DANGEROUS_EXEC -- constant command.
      $output = shell_exec('nginx -v 2>&1');
      if (is_string($output) && preg_match('/(nginx\/[\d.]+)/', $output, $matches)) {
        return $matches[1];
      }
      return 'nginx';
    }

    if ($server === 'apache') {
      // audit-ignore-next-line: DANGEROUS_EXEC -- constant command.
      $output = shell_exec('apache2 -v 2>/dev/null || httpd -v 2>/dev/null');
      if (is_string($output) && preg_match('/(Apache\/[\d.]+)/', $output, $matches)) {
        return $matches[1];
      }
      return 'Apache';
    }

    return NULL;
  }

  /**
   * Attempts web server detection by running version commands directly.
   *
   * Used as a last resort when process list inspection is unavailable.
   *
   * @return string
   *   The detected web server string, or "unknown".
   */
  private function detectWebServerFromBinaries(): string {
    // audit-ignore-next-line: DANGEROUS_EXEC -- constant command.
    $output = shell_exec('nginx -v 2>&1');
    if (is_string($output) && preg_match('/(nginx\/[\d.]+)/', $output, $matches)) {
      return $matches[1];
    }

    // audit-ignore-next-line: DANGEROUS_EXEC -- constant command.
    $output = shell_exec('apache2 -v 2>/dev/null || httpd -v 2>/dev/null');
    if (is_string($output) && preg_match('/(Apache\/[\d.]+)/', $output, $matches)) {
      return $matches[1];
    }

    return 'unknown';
  }

  /**
   * Gets the major version from a full version string.
   *
   * @param string $version
   *   The full version string.
   *
   * @return string
   *   The major version.
   */
  protected function getDrupalMajorVersion(string $version): string {
    $parts = explode('.', $version);
    return $parts[0];
  }

  /**
   * Gets the minor version (major.minor) from a full version string.
   *
   * @param string $version
   *   The full version string.
   *
   * @return string
   *   The major.minor version.
   */
  protected function getDrupalMinorVersion(string $version): string {
    // Ignore pre-release suffixes such as 12.0-dev or 11.4.0-rc1.
    if (preg_match('/^(\d+)(?:\.(\d+))?/', $version, $matches)) {
      return $matches[1] . '.' . ($matches[2] ?? '0');
    }
    return $version;
  }

  /**
   * Gets major.minor from a version string.
   *
   * @param string $version
   *   The full version string.
   *
   * @return string
   *   The major.minor version.
   */
  protected function getMajorMinorVersion(string $version): string {
    if (preg_match('/^(\d+\.\d+)/', $version, $matches)) {
      return $matches[1];
    }
    return $version;
  }

  /**
   * Renders a requirement value to string.
   *
   * @param mixed $value
   *   The value from hook_requirements (can be string,
   *   array, or TranslatableMarkup).
   *
   * @return string
   *   The rendered string value.
   */
  protected function renderRequirementValue(mixed $value): string {
    if (is_string($value)) {
      return $value;
    }

    if ($value instanceof TranslatableMarkup) {
      return (string) $value;
    }

    if (is_array($value)) {
      // Try to render as markup if it's a render array.
      try {
        return (string) $this->renderer->renderInIsolation($value);
      }
      catch (\Exception $e) {
        // Fallback: try to extract #markup.
        if (isset($value['#markup'])) {
          return (string) $value['#markup'];
        }
        return '';
      }
    }

    return (string) $value;
  }

}
