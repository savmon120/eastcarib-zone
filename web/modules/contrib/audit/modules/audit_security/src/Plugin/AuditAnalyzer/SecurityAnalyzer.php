<?php

declare(strict_types=1);

namespace Drupal\audit_security\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\StaticAnalysis\CommentStripper;
use Drupal\audit\StaticAnalysis\ScanDirectoriesTrait;
use Drupal\audit\StaticAnalysis\SuppressionMap;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\Service\ViewRouteAccess;
use Drupal\Component\FileSecurity\FileSecurity;
use Drupal\Component\Utility\Html;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\PermissionHandlerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Performs security audits on the Drupal site.
 */
#[AuditAnalyzer(
  id: 'security',
  label: new TranslatableMarkup('Security Audit'),
  description: new TranslatableMarkup('Detects security configuration errors and potential vulnerabilities.'),
  menu_title: new TranslatableMarkup('Security'),
  output_directory: 'security',
  weight: 1,
)]
class SecurityAnalyzer extends AuditAnalyzerBase {

  use ScanDirectoriesTrait;

  /**
   * Score weights for different security factors.
   */
  protected const SCORE_WEIGHTS = [
    'code_security' => 22,
    'file_system' => 12,
    'permissions' => 12,
    'input_formats' => 10,
    'security_headers' => 8,
    'upload_extensions' => 7,
    'trusted_hosts' => 7,
    'views_access' => 6,
    'error_reporting' => 6,
    'account_creation' => 5,
    'admin_user' => 5,
  ];

  /**
   * Security response headers expected on a hardened site.
   */
  protected const EXPECTED_SECURITY_HEADERS = [
    'x-frame-options' => 'Protects against clickjacking by controlling framing.',
    'x-content-type-options' => 'Stops MIME-type sniffing (set to "nosniff").',
    'content-security-policy' => 'Mitigates XSS and data injection.',
    'strict-transport-security' => 'Forces HTTPS for future requests (HSTS).',
  ];

  /**
   * Score weights per static-code security group (for finding tags only).
   */
  protected const CODE_SECURITY_GROUPS = [
    'code_injection',
    'sql_injection',
    'xss',
    'access_control',
    'unsafe_practices',
  ];

  /**
   * Dangerous file extensions that should not be uploadable.
   */
  protected const DANGEROUS_EXTENSIONS = [
    'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'phar',
    'exe', 'com', 'bat', 'cmd', 'vbs', 'vbe', 'js', 'jse',
    'ws', 'wsf', 'wsc', 'wsh', 'ps1', 'ps2', 'psc1', 'psc2',
    'msc', 'msi', 'msp', 'mst', 'hta', 'cpl', 'reg', 'inf',
    'scr', 'pif', 'application', 'gadget', 'jar', 'py', 'pl',
    'cgi', 'sh', 'bash', 'asp', 'aspx', 'cer', 'csr', 'jsp',
    'drv', 'sys', 'dll', 'so', 'dylib',
    'swf', 'html', 'htm', 'vb',
    'pht', 'phtm', 'shtml', 'xhtml', 'svg', 'svgz', 'xml',
  ];

  /**
   * Unsafe HTML tags for text formats.
   */
  protected const UNSAFE_TAGS = [
    'applet', 'area', 'audio', 'base', 'basefont', 'body', 'button',
    'comment', 'embed', 'eval', 'form', 'frame', 'frameset', 'head',
    'html', 'iframe', 'image', 'img', 'input', 'isindex', 'label',
    'link', 'map', 'math', 'meta', 'noframes', 'noscript', 'object',
    'optgroup', 'option', 'param', 'script', 'select', 'style', 'svg',
    'textarea', 'title', 'video', 'vmlframe',
  ];

  /**
   * Finding codes a site may accept in audit_security.settings.
   */
  protected const ACCEPTABLE_FINDINGS = ['OPEN_REGISTRATION', 'ADMIN_USER_ACTIVE'];

  /**
   * The text format Webform manages and disables outside its own editor.
   */
  protected const WEBFORM_MANAGED_FORMAT = 'webform_default';

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The permission handler.
   */
  protected PermissionHandlerInterface $permissionHandler;

  /**
   * The file system service.
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The stream wrapper manager.
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The module extension list (used to locate the static rules file).
   */
  protected ModuleExtensionList $moduleExtensionList;

  /**
   * The site path (e.g. "sites/default").
   */
  protected string $sitePath;

  /**
   * Whether the super user (UID 1) bypasses access checks.
   *
   * The security.enable_super_user container parameter (Drupal 10.3+).
   */
  protected bool $superUserEnabled = TRUE;

  /**
   * Finds the access requirements of the routes serving view displays.
   */
  protected ?ViewRouteAccess $viewRouteAccess = NULL;

  /**
   * The HTTP client (used for the security headers self-request).
   */
  protected ClientInterface $httpClient;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * Whether the analyzer runs from the command line (Drush).
   */
  protected bool $commandLine = FALSE;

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
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->entityFieldManager = $container->get('entity_field.manager');
    $instance->permissionHandler = $container->get('user.permissions');
    $instance->fileSystem = $container->get('file_system');
    $instance->streamWrapperManager = $container->get('stream_wrapper_manager');
    $instance->moduleExtensionList = $container->get('extension.list.module');
    $instance->httpClient = $container->get('http_client');
    $instance->requestStack = $container->get('request_stack');
    $instance->commandLine = PHP_SAPI === 'cli';
    $site_path = $container->getParameter('site.path');
    $instance->sitePath = is_string($site_path) ? $site_path : 'sites/default';
    $instance->viewRouteAccess = $container->get('audit.view_route_access');
    $instance->superUserEnabled = !$container->hasParameter('security.enable_super_user')
      || (bool) $container->getParameter('security.enable_super_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    // Run all security checks.
    $check_results = [
      'code_security' => $this->checkStaticCode(),
      'permissions' => $this->checkAdminPermissions(),
      'error_reporting' => $this->checkErrorReporting(),
      'input_formats' => $this->checkInputFormats(),
      'file_system' => $this->checkFileSystem(),
      'trusted_hosts' => $this->checkTrustedHosts(),
      'admin_user' => $this->checkAdminUser(),
      'views_access' => $this->checkViewsAccess(),
      'upload_extensions' => $this->checkUploadExtensions(),
      'account_creation' => $this->checkAccountCreation(),
      'security_headers' => $this->checkSecurityHeaders(),
    ];

    // Calculate scores.
    $scores = $this->calculateScores($check_results);

    // Build _files structure from check_results.
    $files = [];
    foreach ($check_results as $check_id => $check_data) {
      $files[$check_id] = $this->createResult(
        $check_data['results'] ?? [],
        $check_data['errors'] ?? 0,
        $check_data['warnings'] ?? 0,
        $check_data['notices'] ?? 0
      );
    }

    return [
      '_files' => $files,
      'score' => $scores,
      'check_results' => $check_results,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'code_security' => [
        'label' => $this->t('Static Code Security'),
        'description' => $this->t('Scans custom PHP, module, theme and routing files for source-level vulnerability patterns: injection, RCE, XSS, CSRF/TLS and access-control issues. Heuristic static analysis — review each finding in context.'),
        'file_types' => ['php', 'yml'],
        'affects_score' => TRUE,
        'file_key' => 'code_security',
        'score_factor_key' => 'code_security',
        'weight' => self::SCORE_WEIGHTS['code_security'],
      ],
      'permissions' => [
        'label' => $this->t('Administrative Permissions'),
        'description' => $this->t('Checks for dangerous permissions granted to untrusted roles.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'permissions',
        'score_factor_key' => 'permissions',
        'weight' => self::SCORE_WEIGHTS['permissions'],
      ],
      'error_reporting' => [
        'label' => $this->t('Error Reporting'),
        'description' => $this->t('Checks if error messages are hidden from users.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'error_reporting',
        'score_factor_key' => 'error_reporting',
        'weight' => self::SCORE_WEIGHTS['error_reporting'],
      ],
      'input_formats' => [
        'label' => $this->t('Text Formats'),
        'description' => $this->t('Checks for unsafe HTML tags in text formats accessible by untrusted users.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'input_formats',
        'score_factor_key' => 'input_formats',
        'weight' => self::SCORE_WEIGHTS['input_formats'],
      ],
      'file_system' => [
        'label' => $this->t('File System Security'),
        'description' => $this->t('Checks private file path, .htaccess, and vendor directory configuration.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'file_system',
        'score_factor_key' => 'file_system',
        'weight' => self::SCORE_WEIGHTS['file_system'],
      ],
      'trusted_hosts' => [
        'label' => $this->t('Trusted Hosts'),
        'description' => $this->t('Checks if trusted host patterns are configured to prevent HTTP Host header attacks.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'trusted_hosts',
        'score_factor_key' => 'trusted_hosts',
        'weight' => self::SCORE_WEIGHTS['trusted_hosts'],
      ],
      'admin_user' => [
        'label' => $this->t('Admin Account'),
        'description' => $this->t('Checks the security status of the administrative account (UID 1).'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'admin_user',
        'score_factor_key' => 'admin_user',
        'weight' => self::SCORE_WEIGHTS['admin_user'],
      ],
      'views_access' => [
        'label' => $this->t('Views Access Control'),
        'description' => $this->t('Checks for View displays without access control configured.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'views_access',
        'score_factor_key' => 'views_access',
        'weight' => self::SCORE_WEIGHTS['views_access'],
      ],
      'upload_extensions' => [
        'label' => $this->t('Upload Security'),
        'description' => $this->t('Checks for dangerous file extensions allowed in upload fields.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'upload_extensions',
        'score_factor_key' => 'upload_extensions',
        'weight' => self::SCORE_WEIGHTS['upload_extensions'],
      ],
      'account_creation' => [
        'label' => $this->t('Account Creation'),
        'description' => $this->t('Checks whether anonymous visitors can create accounts without administrator approval.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'file_key' => 'account_creation',
        'score_factor_key' => 'account_creation',
        'weight' => self::SCORE_WEIGHTS['account_creation'],
      ],
      'security_headers' => [
        'label' => $this->t('Security Headers'),
        'description' => $this->t('Checks for recommended HTTP security response headers (X-Frame-Options, CSP, HSTS, X-Content-Type-Options).'),
        'file_types' => [],
        'affects_score' => TRUE,
        'file_key' => 'security_headers',
        'score_factor_key' => 'security_headers',
        'weight' => self::SCORE_WEIGHTS['security_headers'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $check_results = $data['check_results'] ?? [];
    $check_data = $check_results[$check_id] ?? [];

    return match ($check_id) {
      'code_security' => $this->buildCodeSecurityContent($check_data),
      'account_creation' => $this->buildAccountCreationContent($check_data),
      'security_headers' => $this->buildSecurityHeadersContent($check_data),
      'permissions' => $this->buildPermissionsContent($check_data),
      'error_reporting' => $this->buildErrorReportingContent($check_data),
      'input_formats' => $this->buildInputFormatsContent($check_data),
      'file_system' => $this->buildFileSystemContent($check_data),
      'trusted_hosts' => $this->buildTrustedHostsContent($check_data),
      'admin_user' => $this->buildAdminUserContent($check_data),
      'views_access' => $this->buildViewsAccessContent($check_data),
      'upload_extensions' => $this->buildUploadExtensionsContent($check_data),
      default => [],
    };
  }

  /**
   * Builds content for permissions check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildPermissionsContent(array $check_data): array {
    $issues = $check_data['issues'] ?? [];

    if (empty($issues)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No dangerous permissions granted to untrusted roles.'),
        'success'
        ),
      ];
    }

    $headers = [
      (string) $this->t('Role'),
      (string) $this->t('Permission'),
    ];

    $rows = [];
    foreach ($issues as $issue) {
      $rows[] = [
        Html::escape((string) ($issue['role'] ?? '')),
        Html::escape((string) ($issue['permission_label'] ?? $issue['permission'] ?? '')),
      ];
    }

    return [
      'info' => $this->ui->message(
        (string) $this->t('Review permissions at /admin/people/permissions and remove restricted permissions from untrusted roles.'),
        'warning'
      ),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds content for error reporting check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildErrorReportingContent(array $check_data): array {
    $passed = $check_data['passed'] ?? FALSE;
    $current_level = $check_data['current_level'] ?? 'unknown';

    if ($passed) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('Error messages are logged, not displayed to users.'),
        'success'
        ),
      ];
    }

    return [
      'message' => $this->ui->message(
        (string) $this->t('Error messages are displayed to users (current: @level). Set to "None" at /admin/config/development/logging.', [
          '@level' => $current_level,
        ]),
        'warning'
      ),
    ];
  }

  /**
   * Builds content for input formats check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildInputFormatsContent(array $check_data): array {
    $unsafe_formats = $check_data['unsafe_formats'] ?? [];

    if (empty($unsafe_formats)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('All text formats are properly filtered.'),
        'success'
        ),
      ];
    }

    $headers = [
      (string) $this->t('Format'),
      (string) $this->t('Issues'),
    ];

    $rows = [];
    foreach ($unsafe_formats as $format) {
      $rows[] = [
        Html::escape((string) ($format['format_name'] ?? $format['format_id'])),
        Html::escape(implode(', ', $format['issues'] ?? [])),
      ];
    }

    return [
      'info' => $this->ui->message(
        (string) $this->t('Review text formats at /admin/config/content/formats and enable HTML filtering for untrusted users.'),
        'warning'
      ),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds content for file system check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildFileSystemContent(array $check_data): array {
    $issues = $check_data['issues'] ?? [];

    if (empty($issues)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('File system is properly configured.'),
        'success'
        ),
      ];
    }

    $headers = [
      (string) $this->t('Issue'),
      (string) $this->t('Details'),
    ];

    $rows = [];
    foreach ($issues as $issue) {
      $rows[] = [
        Html::escape((string) ($issue['message'] ?? '')),
        Html::escape((string) ($issue['path'] ?? '-')),
      ];
    }

    return [
      'info' => $this->ui->message(
        (string) $this->t('Configure the private file system path outside the webroot and ensure .htaccess files are present.'),
        'warning'
      ),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds content for trusted hosts check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildTrustedHostsContent(array $check_data): array {
    $passed = $check_data['passed'] ?? FALSE;
    $patterns = $check_data['patterns'] ?? [];

    if ($passed) {
      $content = [
        'message' => $this->ui->message(
        (string) $this->t('Trusted host patterns are configured.'),
        'success'
        ),
      ];

      if (!empty($patterns)) {
        $content['patterns'] = [
          '#theme' => 'item_list',
          '#title' => $this->t('Configured patterns'),
          '#items' => array_map(fn($p) => ['#markup' => '<code>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</code>'], $patterns),
        ];
      }

      return $content;
    }

    return [
      'message' => $this->ui->message(
        (string) $this->t("Trusted host patterns are not configured. Add \$settings['trusted_host_patterns'] to settings.php."),
        'warning'
      ),
    ];
  }

  /**
   * Builds content for admin user check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAdminUserContent(array $check_data): array {
    $success_message = $this->getAdminUserSuccessMessage($check_data);
    if ($success_message !== NULL) {
      return ['message' => $success_message];
    }

    return $this->ui->buildIssueListFromResults(
      $check_data['results'] ?? [],
      (string) $this->t('Admin account is properly secured.'),
      fn(array $item, $ui): array => $this->formatAdminUserIssue($item, $ui)
    );
  }

  /**
   * Returns a success message if admin user check passed, or NULL.
   *
   * @param array<string, mixed> $check_data
   *   The admin user check data.
   *
   * @return array<string, mixed>|null
   *   A render array for the success message, or NULL if issues exist.
   */
  private function getAdminUserSuccessMessage(array $check_data): ?array {
    if (!empty($check_data['super_user_disabled'])) {
      return $this->ui->message(
        (string) $this->t('Super user access is disabled in settings.php.'),
        'success'
      );
    }

    if (!empty($check_data['passed']) && empty($check_data['results'])) {
      return $this->ui->message(
        (string) $this->t('Admin account (UID 1) is properly secured.'),
        'success'
      );
    }

    return NULL;
  }

  /**
   * Formats a single admin user issue for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   Formatted issue data.
   */
  private function formatAdminUserIssue(array $item, $ui): array {
    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'notice'),
      'code' => $item['code'] ?? 'ADMIN_USER',
      'label' => $item['message'] ?? '',
      'tags' => ['security'],
    ];
  }

  /**
   * Builds content for views access check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildViewsAccessContent(array $check_data): array {
    $skipped = $check_data['skipped'] ?? FALSE;
    $unprotected = $check_data['unprotected_views'] ?? [];

    if ($skipped) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('Views module is not installed.'),
        'info'
        ),
      ];
    }

    if (empty($unprotected)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('All View displays have access control configured.'),
        'success'
        ),
      ];
    }

    $headers = [
      (string) $this->t('View'),
      (string) $this->t('Display'),
    ];

    $rows = [];
    foreach ($unprotected as $view) {
      $rows[] = [
        Html::escape((string) ($view['view_label'] ?? $view['view_id'])),
        Html::escape((string) ($view['display_title'] ?? $view['display_id'])),
      ];
    }

    return [
      'info' => $this->ui->message(
        (string) $this->t('Configure access control for each View display at /admin/structure/views.'),
        'warning'
      ),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds content for upload extensions check.
   *
   * @param array<string, mixed> $check_data
   *   The check result data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildUploadExtensionsContent(array $check_data): array {
    $dangerous_fields = $check_data['dangerous_fields'] ?? [];

    if (empty($dangerous_fields)) {
      return [
        'message' => $this->ui->message(
        (string) $this->t('No dangerous file extensions are allowed in upload fields.'),
        'success'
        ),
      ];
    }

    $headers = [
      (string) $this->t('Field'),
      (string) $this->t('Entity/Bundle'),
      (string) $this->t('Dangerous Extensions'),
    ];

    $rows = [];
    foreach ($dangerous_fields as $field) {
      $rows[] = [
        Html::escape((string) ($field['field_label'] ?? $field['field_name'])),
        Html::escape($field['entity_type'] . '/' . $field['bundle']),
        Html::escape(implode(', ', $field['dangerous_extensions'] ?? [])),
      ];
    }

    return [
      'info' => $this->ui->message(
        (string) $this->t('Review file field settings and remove dangerous extensions like php, exe, js from allowed uploads.'),
        'warning'
      ),
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    $form = [];

    // Load all roles.
    $roles = [];
    $admin_roles = [];

    try {
      $role_storage = $this->entityTypeManager->getStorage('user_role');
      $all_roles = $role_storage->loadMultiple();

      foreach ($all_roles as $role_id => $role) {
        /** @var \Drupal\user\RoleInterface $role */
        // Skip anonymous and authenticated base roles.
        if (in_array($role_id, [AccountInterface::ANONYMOUS_ROLE, AccountInterface::AUTHENTICATED_ROLE])) {
          continue;
        }
        $roles[$role_id] = $role->label();

        // Track roles that are marked as admin in Drupal.
        if ($role->isAdmin()) {
          $admin_roles[] = $role_id;
        }
      }
    }
    catch (\Exception $e) {
      // Role storage not available.
    }

    // Determine default values: use saved config or fall back to admin roles.
    $default_trusted = $config['trusted_roles'] ?? [];
    if (empty($default_trusted)) {
      $default_trusted = $admin_roles;
    }

    $form['trusted_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Trusted roles'),
      '#description' => $this->t('Select roles that should be considered trusted (administrators). These roles will not be checked for dangerous permissions. Roles marked as "Administrator role" in Drupal are pre-selected by default.'),
      '#options' => $roles,
      '#default_value' => $default_trusted,
    ];

    $form['accepted_findings'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Accepted findings'),
      '#description' => $this->t('Findings this site accepts on purpose. An accepted finding stays in the report as acknowledged information and is left out of the summary and the score.'),
      '#options' => [
        'OPEN_REGISTRATION' => $this->t('Visitors can register without administrator approval (OPEN_REGISTRATION)'),
        'ADMIN_USER_ACTIVE' => $this->t('The administrative account (UID 1) is active (ADMIN_USER_ACTIVE)'),
      ],
      '#default_value' => array_values(array_intersect((array) ($config['accepted_findings'] ?? []), self::ACCEPTABLE_FINDINGS)),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    if (in_array($key, ['trusted_roles', 'accepted_findings'], TRUE) && is_array($value)) {
      // Checkboxes return ['key' => 'key', 'other' => 0].
      // Filter out unchecked values and re-index to a clean list.
      return array_values(array_filter($value));
    }
    return $value;
  }

  /**
   * Checks for dangerous permissions granted to untrusted roles.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkAdminPermissions(): array {
    $results = [];
    $warnings = 0;

    $restricted_permissions = $this->getRestrictedPermissions();
    $issues = $this->findDangerousPermissionGrants($restricted_permissions);

    if (!empty($issues)) {
      $results[] = $this->createResultItem(
        'warning',
        'ADMIN_PERMISSIONS',
        $this->t('@count restricted permissions granted to untrusted roles', ['@count' => count($issues)]),
        ['issues' => $issues]
      );
      $warnings++;
    }

    return [
      'results' => $results,
      'errors' => 0,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => empty($issues),
      'issues' => $issues,
    ];
  }

  /**
   * Gets all permissions with the 'restrict access' flag.
   *
   * @return array<string, mixed>
   *   Associative array of permission name => permission title.
   */
  private function getRestrictedPermissions(): array {
    $all_permissions = $this->permissionHandler->getPermissions();
    $restricted = [];

    foreach ($all_permissions as $perm_name => $perm_info) {
      if (!empty($perm_info['restrict access'])) {
        $restricted[$perm_name] = $perm_info['title'] ?? $perm_name;
      }
    }

    return $restricted;
  }

  /**
   * Finds dangerous permission grants for untrusted roles.
   *
   * @param array<string, mixed> $restricted_permissions
   *   Map of restricted permission name => title.
   *
   * @return list<array<string, mixed>>
   *   List of issues with role and permission details.
   */
  private function findDangerousPermissionGrants(array $restricted_permissions): array {
    $issues = [];
    $untrusted_roles = $this->getUntrustedRoles();

    try {
      $role_storage = $this->entityTypeManager->getStorage('user_role');
      foreach ($untrusted_roles as $role_id) {
        $role_issues = $this->checkRolePermissions($role_storage, $role_id, $restricted_permissions);
        array_push($issues, ...$role_issues);
      }
    }
    catch (\Exception $e) {
      // Role storage not available.
    }

    return $issues;
  }

  /**
   * Checks a single role for dangerous permissions.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $role_storage
   *   The role entity storage.
   * @param string $role_id
   *   The role ID to check.
   * @param array<string, mixed> $restricted_permissions
   *   Map of restricted permission name => title.
   *
   * @return list<array<string, mixed>>
   *   List of issues found for this role.
   */
  private function checkRolePermissions($role_storage, string $role_id, array $restricted_permissions): array {
    $issues = [];

    /** @var \Drupal\user\RoleInterface|null $role */
    $role = $role_storage->load($role_id);
    if (!$role) {
      return [];
    }

    $role_permissions = $role->getPermissions();
    $dangerous_perms = array_intersect($role_permissions, array_keys($restricted_permissions));

    foreach ($dangerous_perms as $perm) {
      $issues[] = [
        'role' => $role->label(),
        'role_id' => $role_id,
        'permission' => $perm,
        'permission_label' => (string) ($restricted_permissions[$perm] ?? $perm),
      ];
    }

    return $issues;
  }

  /**
   * Checks error reporting configuration.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkErrorReporting(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    $logging = $this->configFactory->get('system.logging');
    $error_level = $logging->get('error_level');

    // 'hide' is the secure setting.
    if ($error_level !== 'hide') {
      $item = $this->createResultItem('warning', 'ERROR_REPORTING', ...$this->addConfigValueSource(
        $logging,
        'error_level',
        (string) $this->t('Error messages are displayed to users. This can reveal sensitive information about your site.'),
        [
          'current_level' => $error_level,
          'recommended' => 'hide',
        ],
      ));
      $accepted = $this->acceptEnvironmentOverride($item, $logging, 'error_level', fn ($stored): bool => $stored === 'hide');
      $results[] = $accepted ?? $item;
      if ($accepted === NULL) {
        $warnings++;
      }
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => $warnings === 0,
      'current_level' => $error_level,
    ];
  }

  /**
   * Checks input formats for unsafe configurations.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkInputFormats(): array {
    $results = [];
    $warnings = 0;
    $unsafe_formats = [];

    $untrusted_roles = $this->getUntrustedRoles();

    try {
      $format_storage = $this->entityTypeManager->getStorage('filter_format');
      $formats = $format_storage->loadMultiple();

      foreach ($formats as $format_id => $format) {
        // Webform makes its own format unusable outside its HTML editor:
        // it is removed from text format selectors and renders as empty.
        if ($format_id === self::WEBFORM_MANAGED_FORMAT && $this->moduleHandler->moduleExists('webform')) {
          continue;
        }
        /** @var \Drupal\filter\FilterFormatInterface $format */
        if (!$this->isFormatAccessibleByUntrusted($format, $untrusted_roles)) {
          continue;
        }

        $format_issue = $this->analyzeFormatSecurity($format_id, $format);
        if ($format_issue !== NULL) {
          $unsafe_formats[] = $format_issue;
        }
      }
    }
    catch (\Exception $e) {
      // Filter format storage not available.
    }

    if (!empty($unsafe_formats)) {
      $results[] = $this->createResultItem(
        'warning',
        'INPUT_FORMATS',
        $this->t('@count text formats have potential security issues', ['@count' => count($unsafe_formats)]),
        ['formats' => $unsafe_formats]
      );
      $warnings++;
    }

    return [
      'results' => $results,
      'errors' => 0,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => empty($unsafe_formats),
      'unsafe_formats' => $unsafe_formats,
    ];
  }

  /**
   * Checks if a text format is accessible by untrusted roles.
   *
   * @param \Drupal\filter\FilterFormatInterface $format
   *   The filter format entity.
   * @param array<int, string> $untrusted_roles
   *   The untrusted role IDs.
   *
   * @return bool
   *   TRUE if the format is accessible by untrusted roles.
   */
  private function isFormatAccessibleByUntrusted(mixed $format, array $untrusted_roles): bool {
    $format_roles = $format->get('roles') ?: [];

    return !empty(array_intersect($format_roles, $untrusted_roles))
      || in_array(AccountInterface::ANONYMOUS_ROLE, $format_roles)
      || in_array(AccountInterface::AUTHENTICATED_ROLE, $format_roles);
  }

  /**
   * Analyzes a single text format for security issues.
   *
   * @param string $format_id
   *   The format machine name.
   * @param \Drupal\filter\FilterFormatInterface $format
   *   The filter format entity.
   *
   * @return array<string, mixed>|null
   *   The format issue data, or NULL if no issues found.
   */
  private function analyzeFormatSecurity(string $format_id, mixed $format): ?array {
    $filters = $format->get('filters') ?: [];
    $has_html_filter = FALSE;
    $has_html_escape = FALSE;
    $allowed_tags = [];

    foreach ($filters as $filter_id => $filter_config) {
      if (empty($filter_config['status'])) {
        continue;
      }
      if ($filter_id === 'filter_html') {
        $has_html_filter = TRUE;
        $allowed_html = $filter_config['settings']['allowed_html'] ?? '';
        if (preg_match_all('/<([a-z0-9]+)/i', $allowed_html, $matches)) {
          $allowed_tags = array_map('strtolower', $matches[1]);
        }
      }
      if ($filter_id === 'filter_html_escape') {
        $has_html_escape = TRUE;
      }
    }

    $format_issues = $this->detectFormatIssues($has_html_filter, $has_html_escape, $allowed_tags);

    if (empty($format_issues)) {
      return NULL;
    }

    return [
      'format_id' => $format_id,
      'format_name' => $format->label(),
      'issues' => $format_issues,
    ];
  }

  /**
   * Detects security issues in a text format's filter configuration.
   *
   * @param bool $has_html_filter
   *   Whether the format has HTML filter enabled.
   * @param bool $has_html_escape
   *   Whether the format has HTML escape filter enabled.
   * @param array<int, string> $allowed_tags
   *   The allowed HTML tags.
   *
   * @return array<int, string>
   *   List of issue descriptions.
   */
  private function detectFormatIssues(bool $has_html_filter, bool $has_html_escape, array $allowed_tags): array {
    $issues = [];

    if (!$has_html_filter && !$has_html_escape) {
      $issues[] = (string) $this->t('No HTML filtering enabled');
    }

    if ($has_html_filter && !empty($allowed_tags)) {
      $unsafe_allowed = array_intersect($allowed_tags, self::UNSAFE_TAGS);
      if (!empty($unsafe_allowed)) {
        $issues[] = $this->plainText($this->t('Unsafe tags allowed: @tags', ['@tags' => implode(', ', $unsafe_allowed)]));
      }
    }

    return $issues;
  }

  /**
   * Checks file system security.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkFileSystem(): array {
    $results = [];
    $issues = array_merge(
      $this->checkPrivateFilesPath(),
      $this->checkPublicFilesHtaccess(),
      $this->checkSettingsFileWritable(),
      $this->checkTemporarySensitiveFiles(),
      $this->checkVendorLocation(),
    );
    $severity_counts = array_count_values(array_column($issues, 'severity'));
    $errors = $severity_counts['error'] ?? 0;
    $warnings = $severity_counts['warning'] ?? 0;
    $notices = $severity_counts['notice'] ?? 0;

    if (!empty($issues)) {
      $results[] = $this->createResultItem(
        $errors > 0 ? 'error' : ($warnings > 0 ? 'warning' : 'notice'),
        'FILE_SYSTEM',
        $this->t('@count file system security issues detected', ['@count' => count($issues)]),
        ['issues' => $issues]
      );
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
      'passed' => $errors + $warnings === 0,
      'issues' => $issues,
    ];
  }

  /**
   * Checks the private files location.
   *
   * Without private file fields, a missing private path is only a note for the
   * future.
   *
   * @return array<int, array<string, mixed>>
   *   File system issues.
   */
  private function checkPrivateFilesPath(): array {
    $private_path = Settings::get('file_private_path');
    if (empty($private_path)) {
      $uses_private = $this->usesPrivateFiles();
      return [[
        'type' => 'private_files',
        'message' => $uses_private
          ? (string) $this->t('Private file system path is not configured, but file fields use the private scheme')
          : (string) $this->t('Private file system path is not configured (no file field uses the private scheme)'),
        'severity' => $uses_private ? 'warning' : 'notice',
      ],
      ];
    }
    if ($this->isPathInWebroot($private_path)) {
      return [[
        'type' => 'private_files',
        'message' => (string) $this->t('Private files directory is inside the webroot'),
        'severity' => 'error',
        'path' => $private_path,
      ],
      ];
    }
    return [];
  }

  /**
   * Checks the .htaccess file in the public files directory.
   *
   * @return array<int, array<string, mixed>>
   *   File system issues.
   */
  private function checkPublicFilesHtaccess(): array {
    $public_path = $this->getPublicFilesPath();
    if (!$public_path) {
      return [];
    }
    $htaccess_path = $public_path . '/.htaccess';
    if (!file_exists($htaccess_path)) {
      return [[
        'type' => 'htaccess',
        'message' => (string) $this->t('.htaccess file missing in public files directory'),
        'severity' => 'warning',
        'path' => $public_path,
      ],
      ];
    }

    $issues = [];
    if (is_writable($htaccess_path)) {
      $issues[] = [
        'type' => 'htaccess',
        'message' => (string) $this->t('.htaccess file is writable in public files directory'),
        'severity' => 'warning',
        'path' => $htaccess_path,
      ];
    }
    // Verify the .htaccess content matches what Drupal expects; a mismatch
    // can indicate it was altered to re-enable PHP execution. The rule is
    // skipped only on a web server known not to read .htaccess files
    // (e.g. nginx); drush and cron do not know the server, so they check.
    if (!$this->isNonHtaccessServer()) {
      $actual = (string) $this->readFile($htaccess_path);
      if ($this->normalizeLines($actual) !== $this->normalizeLines(FileSecurity::htaccessLines(FALSE))) {
        $issues[] = [
          'type' => 'htaccess',
          'message' => (string) $this->t('.htaccess content in the public files directory does not match the expected protection rules'),
          'severity' => 'error',
          'path' => $htaccess_path,
        ];
      }
    }
    return $issues;
  }

  /**
   * Checks settings.php writability.
   *
   * A writable settings.php lets an attacker who can write files take over the
   * site. Like core's status report, it is only a warning when the site sets
   * skip_permissions_hardening on purpose (development environments).
   *
   * @return array<int, array<string, mixed>>
   *   File system issues.
   */
  private function checkSettingsFileWritable(): array {
    $settings_file = DRUPAL_ROOT . '/' . $this->sitePath . '/settings.php';
    if (!is_file($settings_file) || !is_writable($settings_file)) {
      return [];
    }
    $skip_hardening = (bool) Settings::get('skip_permissions_hardening', FALSE);
    return [[
      'type' => 'settings',
      'message' => $skip_hardening
        ? (string) $this->t('settings.php is writable by the web server (skip_permissions_hardening is set in settings.php)')
        : (string) $this->t('settings.php is writable by the web server'),
      'severity' => $skip_hardening ? 'warning' : 'error',
      'path' => $this->sitePath . '/settings.php',
    ],
    ];
  }

  /**
   * Checks for leftover temporary/backup copies of sensitive files.
   *
   * @return array<int, array<string, mixed>>
   *   File system issues.
   */
  private function checkTemporarySensitiveFiles(): array {
    $issues = [];
    foreach ($this->findTemporarySensitiveFiles() as $temp_file) {
      $issues[] = [
        'type' => 'temporary_file',
        'message' => $this->plainText($this->t('Temporary or backup copy of a sensitive file found: @file', ['@file' => $temp_file])),
        'severity' => 'warning',
        'path' => $temp_file,
      ];
    }
    return $issues;
  }

  /**
   * Checks that the vendor directory is outside the webroot.
   *
   * @return array<int, array<string, mixed>>
   *   File system issues.
   */
  private function checkVendorLocation(): array {
    if (!file_exists(DRUPAL_ROOT . '/vendor/autoload.php')) {
      return [];
    }
    return [[
      'type' => 'vendor',
      'message' => (string) $this->t('Vendor directory is inside the webroot'),
      'severity' => 'warning',
    ],
    ];
  }

  /**
   * Checks whether any file field stores files in the private scheme.
   *
   * @return bool
   *   TRUE if a field storage uses private://, or if it cannot be determined.
   */
  protected function usesPrivateFiles(): bool {
    try {
      foreach ($this->entityTypeManager->getStorage('field_storage_config')->loadMultiple() as $field_storage) {
        if ($field_storage->getSetting('uri_scheme') === 'private') {
          return TRUE;
        }
      }
    }
    catch (\Exception) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Checks whether the trusted host patterns accept any host.
   *
   * A pattern such as '.*' accepts any host and protects nothing. Core
   * matches each pattern as '#' . $pattern . '#i' against the host.
   *
   * @return bool
   *   TRUE if a pattern matches an arbitrary host.
   */
  protected function trustedHostsAcceptAnyHost(): bool {
    foreach ((array) Settings::get('trusted_host_patterns') as $pattern) {
      if (@preg_match('#' . $pattern . '#i', 'any-host.invalid') === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks trusted hosts configuration.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkTrustedHosts(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    $trusted_hosts = Settings::get('trusted_host_patterns');
    $accepts_any_host = $this->trustedHostsAcceptAnyHost();
    $is_configured = !empty($trusted_hosts) && !$accepts_any_host;

    if (!$is_configured) {
      $results[] = $this->createResultItem(
        'warning',
        'TRUSTED_HOSTS',
        $accepts_any_host
          ? $this->t('Trusted host patterns accept any host (@patterns). This gives no protection against HTTP Host header attacks.', ['@patterns' => implode(', ', (array) $trusted_hosts)])
          : (string) $this->t('Trusted host patterns are not configured. This can expose the site to HTTP Host header attacks.'),
        ['configured' => !empty($trusted_hosts), 'accepts_any_host' => $accepts_any_host]
      );
      $warnings++;
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => $is_configured,
      'patterns' => $trusted_hosts ?: [],
    ];
  }

  /**
   * Checks admin user (UID 1) status.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkAdminUser(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    // Check if super user access is disabled.
    $super_user_disabled = !$this->superUserEnabled;

    if ($super_user_disabled) {
      return [
        'results' => $results,
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'passed' => TRUE,
        'super_user_disabled' => TRUE,
      ];
    }

    try {
      $user_storage = $this->entityTypeManager->getStorage('user');
      /** @var \Drupal\user\UserInterface $admin */
      $admin = $user_storage->load(1);

      /** @phpstan-ignore if.alwaysTrue (Admin user may not exist in all environments) */
      if ($admin) {
        $is_blocked = $admin->isBlocked();
        $username = $admin->getAccountName();

        // Check if username is something obvious.
        $obvious_usernames = ['admin', 'administrator', 'root', 'drupal'];
        $has_obvious_username = in_array(strtolower($username), $obvious_usernames);

        if (!$is_blocked) {
          $item = $this->createResultItem(
            'warning',
            'ADMIN_USER_ACTIVE',
            (string) $this->t('The administrative account (UID 1) is active. Block it and use individual admin accounts instead.'),
            ['username' => $username, 'blocked' => FALSE]
          );
          $accepted = $this->acceptFinding($item);
          $results[] = $accepted ?? $item;
          if ($accepted === NULL) {
            $warnings++;
          }
        }

        if ($has_obvious_username) {
          $results[] = $this->createResultItem(
            'warning',
            'ADMIN_USER_OBVIOUS',
            $this->t('The administrative account has an obvious username "@name". Consider changing it.', ['@name' => $username]),
            ['username' => $username]
          );
          $warnings++;
        }
      }
    }
    catch (\Exception $e) {
      // User storage not available.
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
      'passed' => ($errors + $warnings) === 0,
      'super_user_disabled' => FALSE,
    ];
  }

  /**
   * Checks Views access control configuration.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkViewsAccess(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;

    if (!$this->moduleHandler->moduleExists('views')) {
      return [
        'results' => $results,
        'errors' => 0,
        'warnings' => 0,
        'notices' => 0,
        'passed' => TRUE,
        'skipped' => TRUE,
      ];
    }

    $unprotected_views = $this->findUnprotectedViewDisplays();

    if (!empty($unprotected_views)) {
      $results[] = $this->createResultItem(
        'warning',
        'VIEWS_ACCESS',
        $this->t('@count View displays have no access control', ['@count' => count($unprotected_views)]),
        ['views' => $unprotected_views]
      );
      $warnings++;
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => empty($unprotected_views),
      'unprotected_views' => $unprotected_views,
    ];
  }

  /**
   * Finds view displays that have no access control configured.
   *
   * @return list<array<string, mixed>>
   *   List of unprotected view displays, each containing view_id,
   *   view_label, display_id, and display_title.
   */
  private function findUnprotectedViewDisplays(): array {
    $unprotected = [];
    // Views whose access is enforced by other means, as configured for the
    // Views audit.
    $excluded = $this->moduleHandler->moduleExists('audit_views')
      ? $this->splitLines((string) ($this->configFactory->get('audit_views.settings')->get('access_excluded_views') ?? ''))
      : [];

    try {
      $view_storage = $this->entityTypeManager->getStorage('view');
      $views = $view_storage->loadMultiple();

      foreach ($views as $view_id => $view) {
        /** @var \Drupal\views\ViewEntityInterface $view */
        if (!$view->status() || in_array($view_id, $excluded, TRUE)) {
          continue;
        }
        $unprotected = array_merge(
          $unprotected,
          $this->findUnprotectedDisplaysInView($view_id, $view)
        );
      }
    }
    catch (\Exception $e) {
      // Views storage not available.
    }

    return $unprotected;
  }

  /**
   * Finds displays without access control in a single view.
   *
   * @param string $view_id
   *   The view machine name.
   * @param mixed $view
   *   The view entity.
   *
   * @return list<array<string, mixed>>
   *   List of unprotected displays for this view.
   */
  private function findUnprotectedDisplaysInView(string $view_id, mixed $view): array {
    $unprotected = [];
    $displays = $view->get('display');

    foreach ($displays as $display_id => $display) {
      if ($display_id === 'default' || $this->isViewDisplayProtected($view_id, (string) $display_id, $displays)) {
        continue;
      }
      // An attachment is only rendered with the displays it is attached to.
      if (($display['display_plugin'] ?? '') === 'attachment') {
        $hosts = array_keys(array_filter($display['display_options']['displays'] ?? $displays['default']['display_options']['displays'] ?? []));
        $open_hosts = array_filter($hosts, fn ($host): bool => isset($displays[$host]) && !$this->isViewDisplayProtected($view_id, (string) $host, $displays));
        if ($hosts !== [] && $open_hosts === []) {
          continue;
        }
      }
      $unprotected[] = [
        'view_id' => $view_id,
        'view_label' => $view->label(),
        'display_id' => $display_id,
        'display_title' => $display['display_title'] ?? $display_id,
      ];
    }

    return $unprotected;
  }

  /**
   * Checks whether a view display has access control.
   *
   * @param string $view_id
   *   The view machine name.
   * @param string $display_id
   *   The display ID.
   * @param array<string, array<string, mixed>> $displays
   *   All displays of the view.
   *
   * @return bool
   *   TRUE if the display has an access plugin other than 'none', or the route
   *   that serves it adds access requirements.
   */
  private function isViewDisplayProtected(string $view_id, string $display_id, array $displays): bool {
    $access_type = $displays[$display_id]['display_options']['access']['type']
      ?? $displays['default']['display_options']['access']['type']
      ?? 'none';
    return $access_type !== 'none'
      || ($this->viewRouteAccess?->getAddedRequirements($view_id, $display_id) ?? []) !== [];
  }

  /**
   * Checks for dangerous file upload extensions.
   *
   * @return array<string, mixed>
   *   Check results.
   */
  protected function checkUploadExtensions(): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $dangerous_fields = [];

    try {
      $field_storage = $this->entityTypeManager->getStorage('field_config');
      $fields = $field_storage->loadMultiple();

      foreach ($fields as $field) {
        /** @var \Drupal\field\FieldConfigInterface $field */
        $field_type = $field->getType();

        if (!in_array($field_type, ['file', 'image'])) {
          continue;
        }

        $settings = $field->getSettings();
        $extensions = $settings['file_extensions'] ?? '';
        $allowed = array_filter(array_map('trim', explode(' ', strtolower($extensions))));

        $dangerous_allowed = array_intersect($allowed, self::DANGEROUS_EXTENSIONS);

        if (!empty($dangerous_allowed)) {
          $dangerous_fields[] = [
            'field_name' => $field->getName(),
            'entity_type' => $field->getTargetEntityTypeId(),
            'bundle' => $field->getTargetBundle(),
            'field_label' => $field->label(),
            'dangerous_extensions' => array_values($dangerous_allowed),
          ];
        }
      }
    }
    catch (\Exception $e) {
      // Field config storage not available.
    }

    if (!empty($dangerous_fields)) {
      $results[] = $this->createResultItem(
        'warning',
        'UPLOAD_EXTENSIONS',
        $this->t('@count fields allow dangerous file extensions', ['@count' => count($dangerous_fields)]),
        ['fields' => $dangerous_fields]
      );
      $warnings++;
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => 0,
      'passed' => empty($dangerous_fields),
      'dangerous_fields' => $dangerous_fields,
    ];
  }

  /**
   * Acknowledges a finding listed in audit_security.settings:accepted_findings.
   *
   * @param array<string, mixed> $item
   *   A result item built by createResultItem().
   *
   * @return array<string, mixed>|null
   *   The acknowledged item, or NULL when the finding stands.
   */
  protected function acceptFinding(array $item): ?array {
    $code = (string) ($item['code'] ?? '');
    if (!in_array($code, self::ACCEPTABLE_FINDINGS, TRUE)) {
      return NULL;
    }
    $accepted = $this->configFactory->get('audit_security.settings')->get('accepted_findings');
    if (!is_array($accepted) || !in_array($code, $accepted, TRUE)) {
      return NULL;
    }
    return $this->acknowledgeResultItem($item, (string) $this->t('accepted in the Security audit settings'));
  }

  /**
   * Gets untrusted role IDs.
   *
   * @return list<string>
   *   Array of role IDs that are not trusted.
   */
  protected function getUntrustedRoles(): array {
    // Get trusted roles from configuration.
    $config = $this->configFactory->get('audit_security.settings');
    $trusted_from_config = $config->get('trusted_roles') ?? [];

    // Filter out empty values (unchecked checkboxes return '0').
    $trusted = array_filter($trusted_from_config);

    try {
      $role_storage = $this->entityTypeManager->getStorage('user_role');
      $all_roles = $role_storage->loadMultiple();

      $untrusted = [];
      foreach ($all_roles as $role_id => $role) {
        /** @var \Drupal\user\RoleInterface $role */
        // A role is untrusted if it's not in the trusted list AND not marked
        // as admin role in Drupal.
        if (!in_array($role_id, $trusted) && !$role->isAdmin()) {
          $untrusted[] = $role_id;
        }
      }

      return $untrusted;
    }
    catch (\Exception $e) {
      return [AccountInterface::ANONYMOUS_ROLE, AccountInterface::AUTHENTICATED_ROLE];
    }
  }

  /**
   * Checks if a path is inside the webroot.
   *
   * @param string $path
   *   The path to check.
   *
   * @return bool
   *   TRUE if path is inside webroot.
   */
  protected function isPathInWebroot(string $path): bool {
    $real_path = $this->fileSystem->realpath($path);
    if (!$real_path) {
      // Path doesn't exist, check if it would be in webroot.
      if (!str_starts_with($path, '/')) {
        return TRUE;
      }
      $real_path = $path;
    }

    // Compare whole path segments: "/var/www/web_private" is not inside
    // "/var/www/web".
    $root = rtrim(DRUPAL_ROOT, '/');
    return $real_path === $root || str_starts_with($real_path, $root . '/');
  }

  /**
   * Gets the public files path.
   *
   * @return string|null
   *   The public files path or NULL.
   */
  protected function getPublicFilesPath(): ?string {
    try {
      $wrapper = $this->streamWrapperManager->getViaScheme('public');
      if ($wrapper instanceof StreamWrapperInterface) {
        $path = $wrapper->realpath();
        // realpath() can return false if path doesn't exist.
        /** @phpstan-ignore notIdentical.alwaysTrue (realpath() can return false at runtime) */
        return $path !== FALSE ? $path : NULL;
      }
    }
    catch (\Exception $e) {
      // Stream wrapper not available.
    }

    return NULL;
  }

  /**
   * Calculates scores for all security factors.
   *
   * @param array<string, mixed> $check_results
   *   Results from all checks.
   *
   * @return array<string, mixed>
   *   Score data with overall and factors.
   */
  protected function calculateScores(array $check_results): array {
    return [
      'factors' => [
        'code_security' => $this->calculateCodeSecurityFactor($check_results),
        'permissions' => $this->calculatePermissionsFactor($check_results),
        'error_reporting' => $this->calculateErrorReportingFactor($check_results),
        'input_formats' => $this->calculateInputFormatsFactor($check_results),
        'file_system' => $this->calculateFileSystemFactor($check_results),
        'trusted_hosts' => $this->calculateTrustedHostsFactor($check_results),
        'admin_user' => $this->calculateAdminUserFactor($check_results),
        'views_access' => $this->calculateViewsAccessFactor($check_results),
        'upload_extensions' => $this->calculateUploadExtensionsFactor($check_results),
        'account_creation' => $this->calculateAccountCreationFactor($check_results),
        'security_headers' => $this->calculateSecurityHeadersFactor($check_results),
      ],
    ];
  }

  /**
   * Calculates the permissions score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculatePermissionsFactor(array $check_results): array {
    $score = ($check_results['permissions']['passed'] ?? FALSE) ? 100 : 50;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['permissions'],
      'label' => (string) $this->t('Permissions'),
      'description' => $score === 100
        ? (string) $this->t('No dangerous permissions for untrusted roles')
        : (string) $this->t('Some restricted permissions granted to untrusted roles'),
    ];
  }

  /**
   * Calculates the error reporting score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateErrorReportingFactor(array $check_results): array {
    $score = ($check_results['error_reporting']['passed'] ?? FALSE) ? 100 : 0;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['error_reporting'],
      'label' => (string) $this->t('Error Reporting'),
      'description' => $score === 100
        ? (string) $this->t('Errors are logged, not displayed')
        : (string) $this->t('Error messages visible to users'),
    ];
  }

  /**
   * Calculates the input formats score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateInputFormatsFactor(array $check_results): array {
    $score = ($check_results['input_formats']['passed'] ?? FALSE) ? 100 : 40;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['input_formats'],
      'label' => (string) $this->t('Text Formats'),
      'description' => $score === 100
        ? (string) $this->t('All text formats properly filtered')
        : (string) $this->t('Some text formats may allow unsafe content'),
    ];
  }

  /**
   * Calculates the file system security score factor.
   *
   * File system has special logic: errors reduce score to 0, warnings to 50.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateFileSystemFactor(array $check_results): array {
    $file_score = 100;
    if (!($check_results['file_system']['passed'] ?? TRUE)) {
      $file_score = ($check_results['file_system']['errors'] ?? 0) > 0 ? 0 : 50;
    }
    return [
      'score' => $file_score,
      'weight' => self::SCORE_WEIGHTS['file_system'],
      'label' => (string) $this->t('File System'),
      'description' => $file_score === 100
        ? (string) $this->t('File system properly configured')
        : (string) $this->t('File system security issues detected'),
    ];
  }

  /**
   * Calculates the trusted hosts score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateTrustedHostsFactor(array $check_results): array {
    $score = ($check_results['trusted_hosts']['passed'] ?? FALSE) ? 100 : 0;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['trusted_hosts'],
      'label' => (string) $this->t('Trusted Hosts'),
      'description' => $score === 100
        ? (string) $this->t('Trusted host patterns configured')
        : (string) $this->t('Trusted host patterns not configured'),
    ];
  }

  /**
   * Calculates the admin user score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateAdminUserFactor(array $check_results): array {
    $score = ($check_results['admin_user']['passed'] ?? FALSE) ? 100 : 70;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['admin_user'],
      'label' => (string) $this->t('Admin Account'),
      'description' => $score === 100
        ? (string) $this->t('Admin account properly secured')
        : (string) $this->t('Admin account security can be improved'),
    ];
  }

  /**
   * Calculates the views access score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateViewsAccessFactor(array $check_results): array {
    $score = ($check_results['views_access']['passed'] ?? TRUE) ? 100 : 50;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['views_access'],
      'label' => (string) $this->t('Views Access'),
      'description' => $score === 100
        ? (string) $this->t('All Views have access control')
        : (string) $this->t('Some Views lack access control'),
    ];
  }

  /**
   * Calculates the upload extensions score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  private function calculateUploadExtensionsFactor(array $check_results): array {
    $score = ($check_results['upload_extensions']['passed'] ?? TRUE) ? 100 : 30;
    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['upload_extensions'],
      'label' => (string) $this->t('Upload Security'),
      'description' => $score === 100
        ? (string) $this->t('No dangerous upload extensions allowed')
        : (string) $this->t('Some fields allow dangerous file types'),
    ];
  }

  /**
   * Scans custom code for source-level security anti-patterns.
   *
   * @return array<string, mixed>
   *   Check result with results and severity counters.
   */
  protected function checkStaticCode(): array {
    $rules = $this->loadStaticRules();
    $audit_config = $this->configFactory->get('audit.settings');
    $directories = $this->getScanDirectories($audit_config);
    $exclude_patterns = $this->getExcludePatterns(TRUE);

    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;
    foreach ($this->scanStaticCode($directories, $exclude_patterns, $rules) as $item) {
      $results[] = $item;
      $severity = (string) ($item['severity'] ?? 'warning');
      if ($severity === 'error') {
        $errors++;
      }
      elseif ($severity === 'notice') {
        $notices++;
      }
      elseif ($severity !== 'info') {
        $warnings++;
      }
    }

    return [
      'results' => $results,
      'errors' => $errors,
      'warnings' => $warnings,
      'notices' => $notices,
      'passed' => $errors === 0 && $warnings === 0,
    ];
  }

  /**
   * Calculates the static-code security score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  protected function calculateCodeSecurityFactor(array $check_results): array {
    $data = $check_results['code_security'] ?? [];
    $errors = (int) ($data['errors'] ?? 0);
    $warnings = (int) ($data['warnings'] ?? 0);
    $notices = (int) ($data['notices'] ?? 0);
    $total = $errors + $warnings + $notices;

    return [
      'score' => max(0, 100 - ($errors * 30) - ($warnings * 12) - ($notices * 4)),
      'weight' => self::SCORE_WEIGHTS['code_security'],
      'label' => (string) $this->t('Static Code Security'),
      'description' => $total === 0
        ? (string) $this->t('No source-level security issues detected')
        : $this->plainText($this->t('@errors error(s), @warnings warning(s), @notices notice(s) in custom code', [
          '@errors' => $errors,
          '@warnings' => $warnings,
          '@notices' => $notices,
        ])),
    ];
  }

  /**
   * Builds the render content for the static code security section.
   *
   * @param array<string, mixed> $check_data
   *   The check data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildCodeSecurityContent(array $check_data): array {
    return $this->ui->buildIssueListFromResults(
      $check_data['results'] ?? [],
      (string) $this->t('No source-level security issues found in custom code.'),
      fn (array $item, $ui): array => $this->buildCodeSecurityIssue($item, $ui),
    );
  }

  /**
   * Maps one static code security result to issue options.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The component builder.
   *
   * @return array<string, mixed>
   *   The issue options.
   */
  private function buildCodeSecurityIssue(array $item, AuditComponentBuilder $ui): array {
    $details = $item['details'] ?? [];
    $severity = $ui->normalizeSeverity($item['severity'] ?? 'warning');
    $detail_options = $this->buildCodeSecurityDetailOptions($details);
    $options = [
      'severity' => $severity,
      'code' => $item['code'] ?? '',
      'file' => $detail_options['file'],
      'line' => $detail_options['line'],
      'label' => $item['message'] ?? '',
    ] + $detail_options;
    if (!empty($details['absolute_file']) && !empty($details['line'])) {
      $options['code_snippet'] = $ui->codeSnippet(
        (string) $details['absolute_file'],
        (int) $details['line'],
        $severity ?? 'error',
      );
    }
    return $options;
  }

  /**
   * Maps the details of a static code security result to issue options.
   *
   * @param array<string, mixed> $details
   *   The result item details.
   *
   * @return array<string, mixed>
   *   The file, line, description, tags and custom data options.
   */
  private function buildCodeSecurityDetailOptions(array $details): array {
    $recommendation = (string) ($details['recommendation'] ?? $this->t('Review this finding in context.'));
    return [
      'file' => (string) ($details['file'] ?? ''),
      'line' => $details['line'] ?? NULL,
      'description' => ['#markup' => '<p>' . htmlspecialchars($recommendation, ENT_QUOTES, 'UTF-8') . '</p>'],
      'tags' => $details['tags'] ?? ['security'],
      'custom_data' => $details['custom_data'] ?? [],
    ];
  }

  /**
   * Scans the given directories for static security rule matches.
   *
   * @param array<int, string> $directories
   *   Absolute directory paths.
   * @param array<int, string> $exclude_patterns
   *   Exclude patterns.
   * @param array<int, array<string, mixed>> $rules
   *   Compiled rules.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  protected function scanStaticCode(array $directories, array $exclude_patterns, array $rules): array {
    if ($rules === [] || $directories === []) {
      return [];
    }

    $suffixes = [];
    foreach ($rules as $rule) {
      foreach ($rule['file_types'] as $suffix) {
        $suffixes[$suffix] = TRUE;
      }
    }
    $suffixes = array_keys($suffixes);

    $results = [];
    foreach ($directories as $directory) {
      $unreadable = [];
      foreach ($this->findStaticFilesByTypes($directory, $suffixes, $exclude_patterns, $unreadable) as $file_path) {
        $matched = $this->staticMatchingSuffixes($file_path, $suffixes);
        $applicable = array_filter(
          $rules,
          static fn (array $rule): bool => array_intersect($rule['file_types'], $matched) !== [],
        );
        if ($applicable === []) {
          continue;
        }
        foreach ($this->scanStaticFile($file_path, $applicable) as $item) {
          $results[] = $item;
        }
      }
      foreach ($unreadable as $skipped) {
        $results[] = $this->createResultItem(
          'notice',
          'UNREADABLE_DIRECTORY',
          (string) $this->t('Directory could not be read and was not scanned'),
          [
            'file' => $this->staticRelativePath($skipped),
            'recommendation' => (string) $this->t('Make the directory readable by the web server user, or exclude it from the scan directories.'),
            'tags' => ['security'],
          ],
        );
      }
    }

    return $results;
  }

  /**
   * Scans a single file against the applicable static rules.
   *
   * @param string $file_path
   *   Absolute file path.
   * @param array<int, array<string, mixed>> $rules
   *   Applicable compiled rules.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  protected function scanStaticFile(string $file_path, array $rules): array {
    $items = [];
    $contents = $this->readFile($file_path);
    if ($contents === FALSE) {
      return $items;
    }

    // Read audit-ignore markers before comments are blanked.
    $suppressions = SuppressionMap::fromContent($contents);
    $file_context = $this->buildStaticFileContext($file_path);
    $is_yaml = str_ends_with($file_path, '.yml');
    [$lines, $code_lines] = $this->splitStaticLines($contents, $is_yaml, $rules);
    foreach ($lines as $index => $line) {
      if ($is_yaml && $this->isStaticCommentLine($line)) {
        continue;
      }
      $line_items = $this->scanStaticLine($rules, $line, $code_lines[$index] ?? $line, $index + 1, $file_context, $suppressions);
      array_push($items, ...$line_items);
    }

    return $items;
  }

  /**
   * Builds the per-file data shared by all static findings of a file.
   *
   * @param string $file_path
   *   Absolute file path.
   *
   * @return array<string, mixed>
   *   The file_path, relative_path, project_path and custom_data entries.
   */
  private function buildStaticFileContext(string $file_path): array {
    // Rule overrides use paths relative to the project root, like
    // scan_directories.
    $project_root = dirname(DRUPAL_ROOT) . '/';
    return [
      'file_path' => $file_path,
      'relative_path' => $this->staticRelativePath($file_path),
      'project_path' => str_starts_with($file_path, $project_root) ? substr($file_path, strlen($project_root)) : $file_path,
      'custom_data' => $this->buildStaticCustomData($file_path),
    ];
  }

  /**
   * Matches all rules against one line and builds the result items.
   *
   * @param array<int, array<string, mixed>> $rules
   *   Applicable compiled rules.
   * @param string $line
   *   The line, with comments blanked.
   * @param string $code_line
   *   The same line without string contents.
   * @param int $line_number
   *   The 1-based line number.
   * @param array<string, mixed> $file_context
   *   The data from buildStaticFileContext().
   * @param \Drupal\audit\StaticAnalysis\SuppressionMap $suppressions
   *   The audit-ignore markers of the file.
   *
   * @return array<int, array<string, mixed>>
   *   Result items, in rule order.
   */
  private function scanStaticLine(array $rules, string $line, string $code_line, int $line_number, array $file_context, SuppressionMap $suppressions): array {
    $items = [];
    foreach ($rules as $rule) {
      $subject = empty($rule['ignore_strings']) ? $line : $code_line;
      if (preg_match($rule['_regex'], $subject) !== 1) {
        continue;
      }
      $item = $this->buildStaticItem($rule, $line_number, $file_context);
      if ($item === NULL) {
        continue;
      }
      $reason = $suppressions->reasonFor($line_number, strtoupper((string) $rule['id']));
      $items[] = $reason === NULL ? $item : $this->acknowledgeResultItem($item, $reason);
    }
    return $items;
  }

  /**
   * Builds the module custom data attached to static findings of a file.
   *
   * @param string $file_path
   *   Absolute file path.
   *
   * @return array<string, mixed>
   *   The 'module' and 'module-type' entries that could be detected.
   */
  private function buildStaticCustomData(string $file_path): array {
    $module_data = $this->buildModuleCustomData($file_path);
    $custom_data = [];
    if (isset($module_data['module'])) {
      $custom_data['module'] = $module_data['module'];
    }
    if (isset($module_data['module_type'])) {
      $custom_data['module-type'] = $module_data['module_type'];
    }
    return $custom_data;
  }

  /**
   * Splits file contents into the lines scanned by the static rules.
   *
   * PHP comments are blanked wherever they are, keeping line numbers; YAML
   * files only have comments that start the line.
   *
   * @param string $contents
   *   The file contents.
   * @param bool $is_yaml
   *   Whether the file is YAML.
   * @param array<int, array<string, mixed>> $rules
   *   Applicable compiled rules.
   *
   * @return array{0: array<int, string>, 1: array<int, string>}
   *   The lines, and the same lines without string contents (identical to the
   *   lines unless a rule has ignore_strings).
   */
  private function splitStaticLines(string $contents, bool $is_yaml, array $rules): array {
    $scanned = $is_yaml ? $contents : CommentStripper::php($contents);
    $lines = preg_split('/\r\n|\r|\n/', $scanned) ?: [];
    // Rules with ignore_strings run on a copy without string contents.
    $code_lines = $lines;
    if (!$is_yaml && array_filter(array_column($rules, 'ignore_strings'))) {
      $code_lines = preg_split('/\r\n|\r|\n/', $this->blankPhpStrings($scanned)) ?: [];
    }
    return [$lines, $code_lines];
  }

  /**
   * Builds the result item for one matching static rule.
   *
   * @param array<string, mixed> $rule
   *   The compiled rule that matched.
   * @param int $line_number
   *   The 1-based line number of the match.
   * @param array<string, mixed> $file_context
   *   The file_path, relative_path, project_path and custom_data of the file.
   *
   * @return array<string, mixed>|null
   *   The result item, or NULL when the rule is disabled for this file.
   */
  private function buildStaticItem(array $rule, int $line_number, array $file_context): ?array {
    $code = strtoupper((string) $rule['id']);
    $severity = $this->getRuleOverrides()->apply($code, $file_context['project_path'], (string) $rule['severity']);
    if ($severity === NULL) {
      return NULL;
    }
    return $this->createResultItem(
      $severity,
      $code,
      (string) $rule['message'],
      [
        'file' => $file_context['relative_path'] . ':' . $line_number,
        'line' => $line_number,
        'absolute_file' => $file_context['file_path'],
        'recommendation' => $rule['recommendation'],
        'tags' => ['security', (string) $rule['group']],
        'custom_data' => $file_context['custom_data'],
      ],
    );
  }

  /**
   * Loads and compiles the static security rules from the bundled YAML file.
   *
   * @return array<int, array<string, mixed>>
   *   Compiled rules, each with a valid '_regex' key. Empty on failure.
   */
  protected function loadStaticRules(): array {
    $module_path = $this->moduleExtensionList->getPath('audit_security');
    $rules_file = DRUPAL_ROOT . '/' . $module_path . '/rules/static_security_rules.yml';
    if (!is_file($rules_file)) {
      return [];
    }

    $contents = $this->readFile($rules_file);
    if ($contents === FALSE) {
      return [];
    }

    try {
      $parsed = Yaml::decode($contents);
    }
    catch (\Throwable) {
      return [];
    }

    $raw_rules = (is_array($parsed) && isset($parsed['rules']) && is_array($parsed['rules']))
      ? $parsed['rules']
      : [];

    $compiled = [];
    foreach ($raw_rules as $rule) {
      $compiled_rule = $this->compileStaticRule($rule);
      if ($compiled_rule !== NULL) {
        $compiled[] = $compiled_rule;
      }
    }

    return $compiled;
  }

  /**
   * Validates and compiles one raw static security rule.
   *
   * @param mixed $rule
   *   The raw rule as read from the YAML file.
   *
   * @return array<string, mixed>|null
   *   The compiled rule with a valid '_regex' key, or NULL when the rule is
   *   incomplete, in an unknown group or has an invalid pattern.
   */
  private function compileStaticRule(mixed $rule): ?array {
    if (!is_array($rule) || !isset($rule['id'], $rule['group'], $rule['severity'], $rule['pattern'], $rule['file_types'])) {
      return NULL;
    }
    if (!in_array($rule['group'], self::CODE_SECURITY_GROUPS, TRUE) || !is_array($rule['file_types'])) {
      return NULL;
    }
    $regex = '/' . $rule['pattern'] . '/';
    if (@preg_match($regex, '') === FALSE) {
      return NULL;
    }
    return [
      'id' => (string) $rule['id'],
      'group' => (string) $rule['group'],
      'severity' => (string) $rule['severity'],
      'message' => (string) ($rule['message'] ?? ''),
      'recommendation' => (string) ($rule['recommendation'] ?? ''),
      'file_types' => array_values(array_map('strval', $rule['file_types'])),
      'ignore_strings' => !empty($rule['ignore_strings']),
      '_regex' => $regex,
    ];
  }

  /**
   * Returns the suffixes a file name matches (handles compound suffixes).
   *
   * @param string $file_path
   *   The file path.
   * @param array<int, string> $suffixes
   *   Candidate suffixes.
   *
   * @return array<int, string>
   *   Matching suffixes.
   */
  protected function staticMatchingSuffixes(string $file_path, array $suffixes): array {
    $name = basename($file_path);
    $matched = [];
    foreach ($suffixes as $suffix) {
      if (str_ends_with($name, $suffix)) {
        $matched[] = $suffix;
      }
    }
    return $matched;
  }

  /**
   * Recursively finds files matching any of the given suffixes.
   *
   * @param string $directory
   *   The absolute directory to scan.
   * @param array<int, string> $suffixes
   *   File suffixes to match.
   * @param array<int, string> $exclude_patterns
   *   Exclude patterns.
   * @param array<int, string> $unreadable
   *   Receives the directories that could not be read and were skipped.
   *
   * @return array<int, string>
   *   Absolute file paths.
   */
  protected function findStaticFilesByTypes(string $directory, array $suffixes, array $exclude_patterns, array &$unreadable = []): array {
    $files = [];
    if (!is_dir($directory)) {
      return $files;
    }

    // An unreadable directory would throw while iterating and lose the whole
    // analyzer, so it is skipped and reported instead.
    try {
      $directory_iterator = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
    }
    catch (\UnexpectedValueException $e) {
      $unreadable[] = $directory;
      return $files;
    }
    $filter = new \RecursiveCallbackFilterIterator(
      $directory_iterator,
      function (\SplFileInfo $current, string $key, \RecursiveDirectoryIterator $iterator) use (&$unreadable, $exclude_patterns): bool {
        if ($iterator->hasChildren()) {
          if ($this->isExcludedPath($current->getPathname() . '/', $current->getFilename(), $exclude_patterns)) {
            return FALSE;
          }
          if (!$current->isReadable() || !$current->isExecutable()) {
            $unreadable[] = $current->getPathname();
            return FALSE;
          }
        }
        return TRUE;
      },
    );
    $iterator = new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

    foreach ($iterator as $file) {
      if (!$file instanceof \SplFileInfo || !$file->isFile()) {
        continue;
      }
      $filepath = $file->getPathname();
      if ($this->staticMatchingSuffixes($filepath, $suffixes) === []) {
        continue;
      }
      if ($this->isExcludedPath($filepath, $file->getFilename(), $exclude_patterns)) {
        continue;
      }
      $size = $file->getSize();
      if ($size === FALSE || $size > 2 * 1024 * 1024) {
        continue;
      }
      $files[] = $filepath;
    }

    return $files;
  }

  /**
   * Blanks the contents of the string literals of PHP code.
   *
   * Quotes, newlines and everything outside strings are kept, so offsets and
   * line numbers match the original content.
   *
   * @param string $content
   *   The PHP code.
   *
   * @return string
   *   The code with the characters inside its strings replaced by spaces.
   */
  protected function blankPhpStrings(string $content): string {
    // Snippets without an open tag would be tokenized as inline HTML.
    $open_tag = str_contains($content, '<?') ? '' : '<?php ';
    $blank = static fn(string $text): string => (string) preg_replace('/[^\n]/', ' ', $text);
    $result = '';
    foreach (token_get_all($open_tag . $content) as $token) {
      if (!is_array($token)) {
        $result .= $token;
      }
      elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
        $result .= $token[1][0] . $blank(substr($token[1], 1, -1)) . substr($token[1], -1);
      }
      elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
        $result .= $blank($token[1]);
      }
      else {
        $result .= $token[1];
      }
    }
    return substr($result, strlen($open_tag));
  }

  /**
   * Determines whether a line is a single-line comment.
   *
   * @param string $line
   *   The line.
   *
   * @return bool
   *   TRUE if the line is a comment.
   */
  protected function isStaticCommentLine(string $line): bool {
    $trimmed = ltrim($line);
    return $trimmed !== '' && (
      str_starts_with($trimmed, '//')
      || str_starts_with($trimmed, '#')
      || str_starts_with($trimmed, '*')
    );
  }

  /**
   * Returns a Drupal-root-relative path for display.
   *
   * @param string $file_path
   *   The absolute file path.
   *
   * @return string
   *   The relative path.
   */
  protected function staticRelativePath(string $file_path): string {
    $root = DRUPAL_ROOT . '/';
    if (str_starts_with($file_path, $root)) {
      return substr($file_path, strlen($root));
    }
    $project_root = dirname(DRUPAL_ROOT) . '/';
    if (str_starts_with($file_path, $project_root)) {
      return substr($file_path, strlen($project_root));
    }
    return $file_path;
  }

  /**
   * Checks whether anonymous visitors can self-register accounts.
   *
   * @return array<string, mixed>
   *   Check result.
   */
  protected function checkAccountCreation(): array {
    $register = (string) $this->configFactory->get('user.settings')->get('register');
    // 'admin_only' is safe; 'visitors' and 'visitors_admin_approval' allow
    // self-registration. Open registration without approval is the riskiest.
    $results = [];
    $warnings = 0;
    $notices = 0;
    if ($register === 'visitors') {
      $item = $this->createResultItem(
        'warning',
        'OPEN_REGISTRATION',
        (string) $this->t('Anonymous visitors can create accounts without administrator approval.'),
        [
          'register' => $register,
          'recommendation' => (string) $this->t('Set account registration to "Administrators only" or require admin approval unless open registration is required.'),
        ]
      );
      $accepted = $this->acceptFinding($item);
      $results[] = $accepted ?? $item;
      if ($accepted === NULL) {
        $warnings++;
      }
    }
    elseif ($register === 'visitors_admin_approval') {
      $results[] = $this->createResultItem(
        'notice',
        'REGISTRATION_WITH_APPROVAL',
        (string) $this->t('Visitors can register, but accounts require administrator approval.'),
        ['register' => $register]
      );
      $notices++;
    }

    return [
      'results' => $results,
      'errors' => 0,
      'warnings' => $warnings,
      'notices' => $notices,
      'passed' => $warnings === 0,
      'register' => $register,
    ];
  }

  /**
   * Builds the result of a security headers check that could not run.
   *
   * @param string|null $message
   *   The reason the check was skipped, or NULL for the default one.
   *
   * @return array<string, mixed>
   *   Check result.
   */
  protected function buildSkippedHeadersResult(?string $message = NULL): array {
    return [
      'results' => [
        $this->createResultItem(
          'notice',
          'HEADERS_CHECK_SKIPPED',
          $message ?? (string) $this->t('Could not perform the security headers self-request; the check was skipped and is left out of the score. From Drush, pass the site URL with --uri (or set options.uri in drush.yml).'),
          []
        ),
      ],
      'errors' => 0,
      'warnings' => 0,
      'notices' => 1,
      'passed' => TRUE,
      'skipped' => TRUE,
    ];
  }

  /**
   * Checks for recommended HTTP security response headers.
   *
   * Performs a lightweight self-request and inspects the returned headers.
   * Failures to reach the site are reported as a notice rather than an error.
   *
   * @return array<string, mixed>
   *   Check result.
   */
  protected function checkSecurityHeaders(): array {
    $results = [];
    $warnings = 0;
    $notices = 0;

    // On a web request the host comes from the client's Host header, which
    // core only validates against trusted_host_patterns. Without them, the
    // self-request (also run by automated cron at the end of any request)
    // could be sent to any host the client names.
    if (!$this->commandLine && (empty(Settings::get('trusted_host_patterns')) || $this->trustedHostsAcceptAnyHost())) {
      return $this->buildSkippedHeadersResult((string) $this->t('The security headers self-request was skipped because trusted host patterns are not configured, so the host of the request cannot be trusted. Configure trusted_host_patterns in settings.php, or run the audit from Drush with --uri. The check is left out of the score.'));
    }

    $request = $this->requestStack->getCurrentRequest();
    $host = $request !== NULL ? $request->getSchemeAndHttpHost() : '';
    if ($host === '') {
      return $this->buildSkippedHeadersResult();
    }

    try {
      $response = $this->httpClient->request('GET', $host, [
        'timeout' => 5,
        'http_errors' => FALSE,
        'connect_timeout' => 3,
      ]);
      $present = [];
      foreach (array_keys($response->getHeaders()) as $name) {
        $present[strtolower($name)] = TRUE;
      }
      foreach (self::EXPECTED_SECURITY_HEADERS as $header => $why) {
        if (!isset($present[$header])) {
          $results[] = $this->createResultItem(
            'warning',
            'MISSING_SECURITY_HEADER',
            $this->t('The "@header" security header is not set. @why', ['@header' => $header, '@why' => $why]),
            [
              'header' => $header,
              'recommendation' => $this->plainText($this->t('Add the @header response header (via a module such as seckit, a reverse proxy, or hook_page_attachments).', ['@header' => $header])),
            ]
          );
          $warnings++;
        }
      }
    }
    catch (GuzzleException) {
      return $this->buildSkippedHeadersResult();
    }

    return [
      'results' => $results,
      'errors' => 0,
      'warnings' => $warnings,
      'notices' => $notices,
      'passed' => $warnings === 0,
    ];
  }

  /**
   * Calculates the account creation score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  protected function calculateAccountCreationFactor(array $check_results): array {
    $passed = (bool) ($check_results['account_creation']['passed'] ?? TRUE);
    return [
      'score' => $passed ? 100 : 60,
      'weight' => self::SCORE_WEIGHTS['account_creation'],
      'label' => (string) $this->t('Account Creation'),
      'description' => $passed
        ? (string) $this->t('Account registration is restricted')
        : (string) $this->t('Open visitor registration without approval'),
    ];
  }

  /**
   * Calculates the security headers score factor.
   *
   * @param array<string, mixed> $check_results
   *   All check results.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  protected function calculateSecurityHeadersFactor(array $check_results): array {
    $data = $check_results['security_headers'] ?? [];
    // A check that did not run is left out of the weighting (weight 0)
    // instead of counting as a perfect score.
    if (!empty($data['skipped'])) {
      return [
        'score' => 100,
        'weight' => 0,
        'label' => (string) $this->t('Security Headers'),
        'description' => (string) $this->t('Headers check skipped (site not reachable)'),
      ];
    }
    $missing = (int) ($data['warnings'] ?? 0);
    return [
      'score' => max(0, 100 - ($missing * 20)),
      'weight' => self::SCORE_WEIGHTS['security_headers'],
      'label' => (string) $this->t('Security Headers'),
      'description' => $missing === 0
        ? (string) $this->t('All recommended security headers are present')
        : $this->plainText($this->t('@count recommended security header(s) missing', ['@count' => $missing])),
    ];
  }

  /**
   * Builds the render content for the account creation section.
   *
   * @param array<string, mixed> $check_data
   *   The check data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildAccountCreationContent(array $check_data): array {
    return $this->ui->buildIssueListFromResults(
      $check_data['results'] ?? [],
      (string) $this->t('Account registration is appropriately restricted.'),
      fn (array $item, $ui): array => $this->buildSimpleSecurityIssue($item, $ui, ['security', 'account'])
    );
  }

  /**
   * Builds the render content for the security headers section.
   *
   * @param array<string, mixed> $check_data
   *   The check data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildSecurityHeadersContent(array $check_data): array {
    return $this->ui->buildIssueListFromResults(
      $check_data['results'] ?? [],
      (string) $this->t('All recommended security headers are present.'),
      fn (array $item, $ui): array => $this->buildSimpleSecurityIssue($item, $ui, ['security', 'headers'])
    );
  }

  /**
   * Maps a result item to a faceted issue array.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The component builder.
   * @param array<int, string> $tags
   *   Facet tags.
   *
   * @return array<string, mixed>
   *   The issue array.
   */
  protected function buildSimpleSecurityIssue(array $item, $ui, array $tags): array {
    $details = $item['details'] ?? [];
    $recommendation = (string) ($details['recommendation'] ?? '');
    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? '',
      'label' => $item['message'] ?? '',
      'description' => $recommendation === ''
        ? NULL
        : ['#markup' => '<p>' . htmlspecialchars($recommendation, ENT_QUOTES, 'UTF-8') . '</p>'],
      'tags' => $tags,
    ];
  }

  /**
   * Determines whether the web server is known not to read .htaccess files.
   *
   * Without a server name (drush, cron from the command line) the server is
   * unknown, so the result is FALSE and web and CLI runs agree on Apache.
   *
   * @return bool
   *   TRUE if the server software is reported and is neither Apache nor
   *   LiteSpeed.
   */
  protected function isNonHtaccessServer(): bool {
    $software = isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';
    return $software !== '' && preg_match('/apache|litespeed/i', $software) !== 1;
  }

  /**
   * Normalizes .htaccess text for comparison (trim each line).
   *
   * Older Drupal versions wrote "<IfModule mod_php7.c>" where core now writes
   * "<IfModule mod_php.c>", and core does not rewrite an existing file, so both
   * module names are read as the same.
   *
   * @param string $text
   *   The text.
   *
   * @return string
   *   Normalized text.
   */
  protected function normalizeLines(string $text): string {
    $text = (string) preg_replace('/<IfModule mod_php\d*\.c>/i', '<IfModule mod_php.c>', $text);
    return implode("\n", array_map('trim', explode("\n", trim($text))));
  }

  /**
   * Reads a file without raising a PHP warning.
   *
   * @param string $path
   *   The file path.
   *
   * @return string|false
   *   The contents, or FALSE when the path is not a readable file.
   */
  private function readFile(string $path): string|false {
    return is_file($path) && is_readable($path) ? file_get_contents($path) : FALSE;
  }

  /**
   * Finds leftover temporary/backup copies of sensitive files.
   *
   * @return array<int, string>
   *   Relative paths of suspicious files in the site directory.
   */
  protected function findTemporarySensitiveFiles(): array {
    $site_dir = DRUPAL_ROOT . '/' . $this->sitePath;
    if (!is_dir($site_dir)) {
      return [];
    }
    $found = [];
    $entries = (is_readable($site_dir) ? scandir($site_dir) : []) ?: [];
    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      if (preg_match('/.*(~|\.sw[op]|\.bak|\.orig|\.save)$/', $entry)) {
        $found[] = $this->sitePath . '/' . $entry;
      }
    }
    return $found;
  }

}
