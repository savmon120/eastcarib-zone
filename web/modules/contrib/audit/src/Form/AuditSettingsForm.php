<?php

declare(strict_types=1);

namespace Drupal\audit\Form;

use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\DruscanClientInterface;
use Drupal\audit\StaticAnalysis\RuleOverrides;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\audit\Service\DruscanClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure Audit module settings.
 */
class AuditSettingsForm extends ConfigFormBase {

  /**
   * The config name.
   */
  protected const SETTINGS = 'audit.settings';

  /**
   * Constructs an AuditSettingsForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The plugin manager.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\audit\Service\DruscanClientInterface $druscanClient
   *   The DruScan client service.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected AuditAnalyzerPluginManager $pluginManager,
    protected ClientInterface $httpClient,
    protected DruscanClientInterface $druscanClient,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    // @phpstan-ignore new.static
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('plugin.manager.audit_analyzer'),
      $container->get('http_client'),
      $container->get('audit.druscan_client'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'audit_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   An array of config names.
   */
  protected function getEditableConfigNames(): array {
    $names = [static::SETTINGS];

    foreach ($this->pluginManager->getDefinitions() as $definition) {
      $provider = $definition['provider'] ?? NULL;
      if ($provider && $provider !== 'audit') {
        $names[] = $provider . '.settings';
      }
    }

    return $names;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config(static::SETTINGS);
    $immutable_config = $this->configFactory->get(static::SETTINGS);
    $definitions = $this->pluginManager->getDefinitions();

    $form['druscan'] = $this->buildDruscanSection($config, $immutable_config);
    $form['general'] = $this->buildGeneralSection($config, $definitions);
    $form['submodules'] = $this->buildSubmodulesSection($definitions);

    return parent::buildForm($form, $form_state);
  }

  /**
   * Builds the DruScan integration form section.
   *
   * @param \Drupal\Core\Config\Config|\Drupal\Core\Config\ImmutableConfig $config
   *   The audit settings config (editable, no overrides applied).
   * @param \Drupal\Core\Config\ImmutableConfig $immutable_config
   *   The immutable audit settings config (with settings.php overrides).
   *
   * @return array<string, mixed>
   *   The DruScan form section render array.
   */
  private function buildDruscanSection($config, $immutable_config): array {
    $enabled_overridden = $immutable_config->hasOverrides('druscan.enabled');

    // Use the overridden value when available, otherwise the stored value.
    $effective_enabled = $enabled_overridden
      ? (bool) $immutable_config->get('druscan.enabled')
      : (bool) $config->get('druscan.enabled');

    $section = [
      '#type' => 'details',
      '#title' => $this->t('DruScan Integration'),
      '#open' => $effective_enabled,
      '#weight' => -100,
    ];

    $section['druscan_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send audit data to DruScan'),
      '#default_value' => $effective_enabled,
    ];
    if ($enabled_overridden) {
      $section['druscan_enabled']['#disabled'] = TRUE;
      $section['druscan_enabled']['#description'] = $this->t('This setting is defined in <code>settings.php</code> and cannot be modified from this form.');
    }

    $section['druscan_project_api_key'] = $immutable_config->hasOverrides('druscan.project_api_key')
      ? $this->buildOverriddenKeyItem(
        $this->t('Project API Key'),
        $this->t('The Project API Key is defined in <code>settings.php</code> and cannot be modified from this form.'),
      )
      : $this->buildKeyInput(
        $this->t('Project API Key'),
        $this->t('The authentication API key for your DruScan project. You can enter the value here, but it is <strong>strongly recommended</strong> to store it in <code>settings.php</code> or <code>settings.local.php</code> instead, as each environment (local, staging, production) should have its own API key and connection credentials should not be stored in exported configuration.'),
        "\$config['audit.settings']['druscan']['project_api_key'] = 'your-project-token-here';",
        'druscan_proj_a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8',
        ($config->get('druscan.project_api_key') ?? '') !== '',
      );

    $section['druscan_environment_api_key'] = $immutable_config->hasOverrides('druscan.environment_api_key')
      ? $this->buildOverriddenKeyItem(
        $this->t('Environment API Key'),
        $this->t('The Environment API Key is defined in <code>settings.php</code> and cannot be modified from this form.'),
      )
      : $this->buildKeyInput(
        $this->t('Environment API Key'),
        $this->t('The authentication API key for your DruScan environment. You can enter the value here, but it is <strong>strongly recommended</strong> to store it in <code>settings.php</code> or <code>settings.local.php</code> instead, as each environment (local, staging, production) should have its own API key and connection credentials should not be stored in exported configuration.'),
        "\$config['audit.settings']['druscan']['environment_api_key'] = 'your-environment-token-here';",
        'druscan_env_f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c3b2a1f0e9',
        ($config->get('druscan.environment_api_key') ?? '') !== '',
      );

    $section['druscan_test_connection'] = [
      '#type' => 'button',
      '#value' => $this->t('Test Connection'),
      '#states' => $this->buildDruscanStates(FALSE),
      '#ajax' => [
        'callback' => '::testDruscanConnection',
        'wrapper' => 'druscan-connection-result',
      ],
      '#limit_validation_errors' => [
        ['druscan_enabled'],
        ['druscan_project_api_key'],
        ['druscan_environment_api_key'],
      ],
    ];
    $section['druscan_connection_result'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'druscan-connection-result'],
    ];

    return $section;
  }

  /**
   * Builds the #states that show DruScan fields only when it is enabled.
   *
   * @param bool $required
   *   Whether the field also becomes required when DruScan is enabled.
   *
   * @return array<string, mixed>
   *   The #states array.
   */
  private function buildDruscanStates(bool $required): array {
    $condition = [':input[name="druscan_enabled"]' => ['checked' => TRUE]];
    $states = ['visible' => $condition];
    if ($required) {
      $states['required'] = $condition;
    }
    return $states;
  }

  /**
   * Builds the read-only item shown when settings.php defines an API key.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The field title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The translated notice (static markup from a translatable literal).
   *
   * @return array<string, mixed>
   *   The form element.
   */
  private function buildOverriddenKeyItem(TranslatableMarkup $title, TranslatableMarkup $message): array {
    return [
      '#type' => 'item',
      '#title' => $title,
      '#markup' => '<em>' . $message . '</em>',
      '#states' => $this->buildDruscanStates(FALSE),
    ];
  }

  /**
   * Builds the password input of a DruScan API key.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The field title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   The translated description sentence.
   * @param string $example
   *   The settings.php line that sets the key.
   * @param string $placeholder
   *   The placeholder shown when no key is stored.
   * @param bool $key_saved
   *   Whether a key is already stored.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  private function buildKeyInput(TranslatableMarkup $title, TranslatableMarkup $description, string $example, string $placeholder, bool $key_saved): array {
    return [
      '#type' => 'password',
      '#title' => $title,
      '#description' => $this->buildApiKeyDescription($description, $example),
      // The key is never sent back to the browser: an empty field keeps
      // the stored key.
      '#attributes' => ['autocomplete' => 'off'],
      '#placeholder' => $key_saved
        ? (string) $this->t('A key is saved. Leave empty to keep it.')
        : $placeholder,
      '#maxlength' => 255,
      '#states' => $this->buildDruscanStates(TRUE),
    ];
  }

  /**
   * Builds the description of a DruScan API key field.
   *
   * The sentence is translated on its own; the "Example:" label and the
   * settings.php line, which is code and not translatable, are added here.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The translated description sentence.
   * @param string $example
   *   The settings.php line that sets the key.
   *
   * @return array<string, mixed>
   *   The description render array.
   */
  private function buildApiKeyDescription(TranslatableMarkup $text, string $example): array {
    return [
      'text' => ['#markup' => $text],
      'example' => [
        '#prefix' => ' ',
        'label' => ['#markup' => $this->t('Example:')],
        'code' => [
          '#type' => 'html_tag',
          '#tag' => 'code',
          '#prefix' => '<br>',
          'value' => ['#plain_text' => $example],
        ],
      ],
    ];
  }

  /**
   * Builds the general settings form section.
   *
   * @param \Drupal\Core\Config\Config|\Drupal\Core\Config\ImmutableConfig $config
   *   The audit settings config.
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return array<string, mixed>
   *   The general settings form section render array.
   */
  private function buildGeneralSection($config, array $definitions): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('General Settings'),
      '#open' => FALSE,
      '#weight' => -90,
      'user_type' => [
        '#type' => 'select',
        '#title' => $this->t('Primary user type'),
        '#description' => $this->t('Select the primary type of users visiting your site. This helps tailor recommendations for caching, performance, and security.'),
        '#options' => [
          'anonymous' => $this->t('Mostly anonymous users (e.g., news sites, blogs)'),
          'registered' => $this->t('Mostly registered users (e.g., intranets, membership sites)'),
          'mixed' => $this->t('Mixed anonymous and registered (e.g., forums, e-commerce)'),
        ],
        '#default_value' => $config->get('user_type') ?? 'mixed',
      ],
      'scan_directories' => [
        '#type' => 'textarea',
        '#title' => $this->t('Directories to scan'),
        '#description' => $this->t('Enter one directory path per line, relative to the project root (e.g., web/modules/custom). These directories will be scanned by analyzers that perform code analysis (Performance, Twig, PHPStan, PHPCS, Rector, etc.). They must stay inside the project: paths with ".." and absolute paths outside it are not allowed.'),
        '#default_value' => $config->get('scan_directories') ?? "web/modules/custom\nweb/themes/custom",
        '#rows' => 4,
      ],
      'exclude_patterns' => [
        '#type' => 'textarea',
        '#title' => $this->t('Exclude patterns'),
        '#description' => $this->t('Enter one pattern per line. Files or directories matching these patterns will be excluded from scanning (e.g., *Test.php, tests/, node_modules/).'),
        '#default_value' => $config->get('exclude_patterns') ?? AuditAnalyzerBase::DEFAULT_EXCLUDE_PATTERNS,
        '#rows' => 4,
      ],
      'rule_overrides' => [
        '#type' => 'textarea',
        '#title' => $this->t('Static rule overrides'),
        '#description' => $this->t('Disable a code rule of the Security, Performance, Cache or Twig audit, or change its severity, for the whole site or for some paths. One override per line: <code>RULE_ID [PATH_PATTERN] SEVERITY</code>, where SEVERITY is error, warning, notice or disabled and PATH_PATTERN is matched against the file path relative to the project root (<code>*</code> also matches <code>/</code>). Rule IDs are the finding codes shown in the reports. When several lines match, the last one wins. Example: <code>CACHE_MAX_AGE_ZERO */src/Controller/Admin* notice</code>'),
        '#default_value' => $config->get('rule_overrides') ?? '',
        '#rows' => 4,
      ],
      'allowed_modules' => [
        '#type' => 'textarea',
        '#title' => $this->t('Modules allowed to be enabled'),
        '#description' => $this->t('Development or risky modules that this site keeps ENABLED on purpose, one machine name per line. The opposite of "Modules not needed on this site" below. The Performance audit checks devel, kint and webprofiler; the Modules audit also checks stage_file_proxy, reroute_email, masquerade and backup_migrate, among other development modules. A listed module that is enabled is still shown in the report, as acknowledged information, and does not affect the score. To allow a module on development environments only, set this value in that environment\'s settings.php: <code>@code</code>', [
          '@code' => "\$config['audit.settings']['allowed_modules'] = \"devel\";",
        ]),
        '#default_value' => $config->get('allowed_modules') ?? '',
        '#rows' => 3,
      ],
      'not_needed_modules' => [
        '#type' => 'textarea',
        '#title' => $this->t('Modules not needed on this site'),
        '#description' => $this->t('Recommended or required modules that this site intentionally does NOT install, one machine name per line. The opposite of "Modules allowed to be enabled" above. Audits that honor it: Performance and Cache (page_cache, dynamic_page_cache, big_pipe, big_pipe_sessionless, redis, memcache), Modules (fast_404, seckit, password_policy and its other recommendations), SEO (metatag, pathauto, simple_sitemap, redirect), Images (responsive_image, imageapi_optimize, webp) and Internationalization (config_translation, drush_language). A listed module that is missing is still shown in the report, as acknowledged information, and does not affect the score. It does not apply to the modules declared in the Config Checks audit. Example: <code>big_pipe_sessionless</code> on a site that does not want BigPipe for anonymous users. Per environment, in settings.php: <code>@code</code>', [
          '@code' => "\$config['audit.settings']['not_needed_modules'] = \"big_pipe\\nbig_pipe_sessionless\";",
        ]),
        '#default_value' => $config->get('not_needed_modules') ?? '',
        '#rows' => 3,
      ],
      'accept_environment_overrides' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Accept configuration overridden only in this environment'),
        '#description' => $this->t('For development environments that override configuration on purpose (for example DDEV sets the error level to verbose). Findings caused by such an override, such as visible error messages or disabled CSS/JS aggregation, are listed as acknowledged information when the stored configuration is production-safe; when the stored value fails too, they keep their severity. Enable it in the settings.php of that environment, never in exported configuration: <code>@code</code>', [
          '@code' => "\$config['audit.settings']['accept_environment_overrides'] = TRUE;",
        ]),
        '#default_value' => (bool) ($config->get('accept_environment_overrides') ?? FALSE),
      ],
      'execution_timeout' => [
        '#type' => 'number',
        '#title' => $this->t('Execution timeout (seconds)'),
        '#description' => $this->t('Maximum time for external tools (PHPCS, PHPStan, phploc) to complete analysis. <strong>Recommended: 60 seconds.</strong> Increase for very large codebases. Also limited by PHP max_execution_time.'),
        '#default_value' => $config->get('execution_timeout') ?? 60,
        '#min' => 10,
        '#max' => 600,
        '#field_suffix' => $this->t('seconds'),
      ],
    ];

    $section['score_multipliers'] = $this->buildScoreMultipliersSection($config, $definitions);

    return $section;
  }

  /**
   * Builds the score multipliers form sub-section.
   *
   * @param \Drupal\Core\Config\Config|\Drupal\Core\Config\ImmutableConfig $config
   *   The audit settings config.
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return array<string, mixed>
   *   The score multipliers form section render array.
   */
  private function buildScoreMultipliersSection($config, array $definitions): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Project Score Multipliers'),
      '#description' => $this->t('These multipliers determine how each audit contributes to the <strong>overall Project Score</strong> displayed on the audit overview page. The Project Score is calculated as a weighted average: audits with higher multipliers have more influence on the final score. For example, if "Updates" has a multiplier of 5 (Critical) and "Twig" has a multiplier of 2 (Low), security updates will affect the Project Score 2.5 times more than Twig issues. Set a multiplier to 0 to completely exclude that audit from the Project Score calculation.'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $multiplier_options = [
      0 => $this->t('0 - Excluded'),
      1 => $this->t('1 - Low'),
      2 => $this->t('2 - Below Average'),
      3 => $this->t('3 - Average'),
      4 => $this->t('4 - Above Average'),
      5 => $this->t('5 - Critical'),
    ];

    foreach ($definitions as $id => $definition) {
      $default_weight = $definition['weight'] ?? 3;
      $section['multiplier_' . $id] = [
        '#type' => 'select',
        '#title' => $definition['label'],
        '#options' => $multiplier_options,
        '#default_value' => $config->get('multipliers.' . $id) ?? $default_weight,
      ];
    }

    return $section;
  }

  /**
   * Builds the submodules configuration form section.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The plugin definitions.
   *
   * @return array<string, mixed>
   *   The submodules form section render array.
   */
  private function buildSubmodulesSection(array $definitions): array {
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Audit Submodules Settings'),
      '#description' => $this->t('Settings for each audit submodule. Adjust parameters and enable or disable specific checks.'),
      '#open' => TRUE,
      '#weight' => -80,
      '#tree' => TRUE,
    ];

    foreach ($definitions as $id => $definition) {
      $provider = $definition['provider'] ?? 'audit';
      /** @var \Drupal\audit\AuditAnalyzerInterface $analyzer */
      $analyzer = $this->pluginManager->createInstance($id);
      $analyzer_config = $this->getAnalyzerConfig($provider);

      $config_form = $analyzer->buildConfigurationForm($analyzer_config);

      // Skip submodules without configuration options.
      if (empty($config_form)) {
        continue;
      }

      $analyzer_section = [
        '#type' => 'details',
        '#title' => $definition['label'],
        '#open' => FALSE,
      ];

      $warnings = $analyzer->checkRequirements();
      if (!empty($warnings)) {
        $warnings_build = [];
        foreach ($warnings as $idx => $warning) {
          $warnings_build['warning_' . $idx] = [
            '#theme' => 'audit_message',
            '#message' => Markup::create(Xss::filterAdmin((string) $warning)),
            '#type' => 'warning',
          ];
        }
        $analyzer_section['warnings'] = $warnings_build;
      }

      foreach ($config_form as $key => $element) {
        $analyzer_section[$provider . '_' . $key] = $element;
      }
      $section[$id] = $analyzer_section;
    }

    return $section;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $directories = array_filter(array_map('trim', explode("\n", (string) $form_state->getValue('scan_directories'))));
    $outside = array_filter($directories, static fn (string $directory): bool => !AuditAnalyzerBase::isScanDirectoryAllowed($directory));
    if ($outside !== []) {
      $form_state->setErrorByName('scan_directories', $this->t('These directories are outside the project and cannot be scanned: %directories.', [
        '%directories' => implode(', ', $outside),
      ]));
    }

    $invalid = RuleOverrides::invalidLines((string) $form_state->getValue('rule_overrides'));
    if ($invalid !== []) {
      $form_state->setErrorByName('rule_overrides', $this->t('Invalid rule overrides: %lines. Use one "RULE_ID [PATH_PATTERN] SEVERITY" per line, where SEVERITY is error, warning, notice or disabled.', [
        '%lines' => implode(' | ', $invalid),
      ]));
    }

    if ($form_state->getValue('druscan_enabled')) {
      $immutable_config = $this->configFactory->get(static::SETTINGS);

      if (!$immutable_config->hasOverrides('druscan.project_api_key')
        && $this->submittedApiKey($form_state, 'project') === '') {
        $form_state->setErrorByName('druscan_project_api_key', $this->t('Project API Key is required when DruScan integration is enabled.'));
      }

      if (!$immutable_config->hasOverrides('druscan.environment_api_key')
        && $this->submittedApiKey($form_state, 'environment') === '') {
        $form_state->setErrorByName('druscan_environment_api_key', $this->t('Environment API Key is required when DruScan integration is enabled.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form render array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config(static::SETTINGS);
    $immutable_config = $this->configFactory->get(static::SETTINGS);

    // Only persist druscan.enabled when it is not overridden in settings.php.
    // Otherwise the form has no editable input for it and we would overwrite
    // the stored value with the disabled checkbox's default.
    if (!$immutable_config->hasOverrides('druscan.enabled')) {
      $config->set('druscan.enabled', (bool) $form_state->getValue('druscan_enabled'));
    }

    $config
      ->set('user_type', $form_state->getValue('user_type'))
      ->set('scan_directories', $form_state->getValue('scan_directories'))
      ->set('exclude_patterns', $form_state->getValue('exclude_patterns'))
      ->set('rule_overrides', (string) $form_state->getValue('rule_overrides'))
      ->set('allowed_modules', (string) $form_state->getValue('allowed_modules'))
      ->set('not_needed_modules', (string) $form_state->getValue('not_needed_modules'))
      ->set('accept_environment_overrides', (bool) $form_state->getValue('accept_environment_overrides'))
      ->set('execution_timeout', (int) $form_state->getValue('execution_timeout'));

    // Only persist API keys when they are not overridden in settings.php.
    // Otherwise the form has no editable input for them and we would
    // overwrite the stored value with NULL.
    if (!$immutable_config->hasOverrides('druscan.project_api_key')) {
      $config->set('druscan.project_api_key', $this->submittedApiKey($form_state, 'project'));
    }
    if (!$immutable_config->hasOverrides('druscan.environment_api_key')) {
      $config->set('druscan.environment_api_key', $this->submittedApiKey($form_state, 'environment'));
    }

    $this->saveScoreMultipliers($config, $form_state);
    $config->save();

    $this->saveSubmoduleConfigurations($form_state);

    parent::submitForm($form, $form_state);
  }

  /**
   * Saves score multipliers from the form state to config.
   *
   * @param \Drupal\Core\Config\Config $config
   *   The audit settings config object.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  private function saveScoreMultipliers($config, FormStateInterface $form_state): void {
    $definitions = $this->pluginManager->getDefinitions();
    $multipliers_values = $form_state->getValue('score_multipliers') ?? [];

    foreach ($definitions as $id => $definition) {
      $multiplier_key = 'multiplier_' . $id;
      if (isset($multipliers_values[$multiplier_key])) {
        $config->set('multipliers.' . $id, (int) $multipliers_values[$multiplier_key]);
      }
    }
  }

  /**
   * Saves configuration for each analyzer submodule provider.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  private function saveSubmoduleConfigurations(FormStateInterface $form_state): void {
    $definitions = $this->pluginManager->getDefinitions();
    $saved_providers = [];
    $submodules_values = $form_state->getValue('submodules') ?? [];

    foreach ($definitions as $id => $definition) {
      $provider = $definition['provider'] ?? 'audit';

      if (isset($saved_providers[$provider]) || $provider === 'audit') {
        continue;
      }

      /** @var \Drupal\audit\AuditAnalyzerInterface $analyzer */
      $analyzer = $this->pluginManager->createInstance($id);
      $config_form = $analyzer->buildConfigurationForm([]);

      if (empty($config_form)) {
        continue;
      }

      $provider_config = $this->configFactory->getEditable($provider . '.settings');
      $analyzer_values = $submodules_values[$id] ?? [];

      $this->saveProviderConfigValues($analyzer, $config_form, $analyzer_values, $provider, $provider_config);

      $provider_config->save();
      $saved_providers[$provider] = TRUE;
    }
  }

  /**
   * Saves processed configuration values for a single provider.
   *
   * Iterates through the analyzer's configuration form keys, processes
   * each value, and saves it to the provider's config object. Array values
   * (e.g., from details containers) are flattened into individual config keys.
   *
   * @param \Drupal\audit\AuditAnalyzerInterface $analyzer
   *   The analyzer plugin instance.
   * @param array<string, mixed> $config_form
   *   The configuration form elements from the analyzer.
   * @param array<string, mixed> $analyzer_values
   *   The submitted form values for this analyzer.
   * @param string $provider
   *   The provider module name.
   * @param \Drupal\Core\Config\Config $provider_config
   *   The editable config object for the provider.
   */
  private function saveProviderConfigValues($analyzer, array $config_form, array $analyzer_values, string $provider, $provider_config): void {
    foreach ($config_form as $key => $element) {
      $form_key = $provider . '_' . $key;
      $value = $analyzer_values[$form_key] ?? NULL;
      if ($value === NULL) {
        continue;
      }

      // Allow analyzer to process value before saving.
      // A NULL return from processConfigurationValue() means
      // "skip this key" (e.g., informational #type => item elements
      // that should not be persisted to configuration).
      $value = $analyzer->processConfigurationValue($key, $value);
      if ($value === NULL) {
        continue;
      }

      // If the processed value is an array from a container element
      // (details, fieldset, container), flatten it: save each sub-key
      // individually instead of storing the container as a single
      // config key. Arrays from value elements (checkboxes, select
      // with #multiple, etc.) are saved directly.
      $element_type = $element['#type'] ?? '';
      $container_types = ['details', 'fieldset', 'container'];
      if (is_array($value) && in_array($element_type, $container_types, TRUE)) {
        $this->saveFlattenedConfigValues($analyzer, $value, $provider_config);
      }
      else {
        $provider_config->set($key, $value);
      }
    }
  }

  /**
   * Saves flattened sub-values from an array config value.
   *
   * When a processed value is an array (e.g., from a details container),
   * each sub-key is saved individually after processing.
   *
   * @param \Drupal\audit\AuditAnalyzerInterface $analyzer
   *   The analyzer plugin instance.
   * @param array<string, mixed> $values
   *   The array of sub-key/sub-value pairs to save.
   * @param \Drupal\Core\Config\Config $provider_config
   *   The editable config object for the provider.
   */
  private function saveFlattenedConfigValues($analyzer, array $values, $provider_config): void {
    foreach ($values as $sub_key => $sub_value) {
      $sub_value = $analyzer->processConfigurationValue($sub_key, $sub_value);
      // Skip NULL values (informational elements).
      if ($sub_value === NULL) {
        continue;
      }
      $provider_config->set($sub_key, $sub_value);
    }
  }

  /**
   * AJAX callback for the Test Connection button.
   *
   * @param array<string, mixed> &$form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   An AJAX response with the connection test result.
   */
  public function testDruscanConnection(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();

    // Prefer values from settings.php overrides when available, falling back
    // to the form values. This ensures the test uses the same credentials
    // that the runtime client (DruscanClient) will use to send real data.
    $immutable_config = $this->configFactory->get(static::SETTINGS);

    $project_api_key = $immutable_config->hasOverrides('druscan.project_api_key')
      ? (string) $immutable_config->get('druscan.project_api_key')
      : $this->submittedApiKey($form_state, 'project');

    $environment_api_key = $immutable_config->hasOverrides('druscan.environment_api_key')
      ? (string) $immutable_config->get('druscan.environment_api_key')
      : $this->submittedApiKey($form_state, 'environment');

    if (empty($project_api_key) || empty($environment_api_key)) {
      $markup = $this->buildConnectionResultMarkup('error', (string) $this->t('Please fill in all DruScan fields before testing the connection.'));
      $response->addCommand(new ReplaceCommand('#druscan-connection-result', $markup));
      return $response;
    }

    // Use the hardcoded API URL from DruscanClient (with settings.php override
    // support). Append /report to reach the report endpoint.
    $api_url = $this->druscanClient->getApiUrl();
    $report_url = rtrim($api_url, '/') . '/report';

    $payload = $this->buildTestPayload();
    $result = $this->sendDruscanTestRequest($report_url, $project_api_key, $environment_api_key, $payload);

    $markup = $this->buildConnectionResultMarkup($result['type'], (string) $result['message']);
    $response->addCommand(new ReplaceCommand('#druscan-connection-result', $markup));

    return $response;
  }

  /**
   * Returns the API key typed in the form, or the stored one.
   *
   * The key fields are password fields, which are never filled in with the
   * stored key, so an empty field means "keep the stored key".
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $which
   *   The key: 'project' or 'environment'.
   *
   * @return string
   *   The API key.
   */
  private function submittedApiKey(FormStateInterface $form_state, string $which): string {
    $typed = trim((string) $form_state->getValue('druscan_' . $which . '_api_key'));
    if ($typed !== '') {
      return $typed;
    }
    return (string) $this->configFactory->getEditable(static::SETTINGS)->get('druscan.' . $which . '_api_key');
  }

  /**
   * Builds the test payload for the DruScan connection test.
   *
   * Tries to use real audit data if available, falling back to a minimal
   * connectivity test payload.
   *
   * @return array<string, mixed>
   *   The payload to send to the DruScan API.
   */
  private function buildTestPayload(): array {
    $fallback = [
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
    try {
      $payload = $this->druscanClient->buildPayload();
      return !empty($payload['scores']) ? $payload : $fallback;
    }
    catch (\Exception $e) {
      return $fallback;
    }
  }

  /**
   * Sends a test request to the DruScan API and returns the result.
   *
   * @param string $api_url
   *   The DruScan API URL.
   * @param string $project_api_key
   *   The project API key.
   * @param string $environment_api_key
   *   The environment API key.
   * @param array<string, mixed> $payload
   *   The payload to send.
   *
   * @return array{type: string, message: \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   An array with 'type' (message severity) and 'message' keys.
   */
  private function sendDruscanTestRequest(string $api_url, string $project_api_key, string $environment_api_key, array $payload): array {
    try {
      $headers = [
        'Content-Type' => 'application/json',
        'X-Project-Api-Key' => $project_api_key,
        'X-Environment-Api-Key' => $environment_api_key,
        // Marks this as a Test Connection request. The API treats it as a
        // throwaway submission that overwrites the day's existing test data
        // and is gated by a per-environment daily counter instead of the
        // plan rate limit, so cron submissions are not delayed by tests.
        'X-Audit-Test' => '1',
      ];

      // When the API URL uses HTTPS, include X-Forwarded-Proto header.
      // This is needed for reverse proxy environments (DDEV, cloud hosting)
      // where SSL is terminated at the proxy and the request reaches the
      // PHP container over HTTP.
      $scheme = parse_url($api_url, PHP_URL_SCHEME);
      if ($scheme === 'https') {
        $headers['X-Forwarded-Proto'] = 'https';
      }

      $http_response = $this->httpClient->request('POST', $api_url, [
        'headers' => $headers,
        'json' => $payload,
        'timeout' => 30,
        'http_errors' => FALSE,
      ]);

      return $this->parseConnectionResponse($http_response);
    }
    catch (GuzzleException $e) {
      return [
        'type' => 'error',
        'message' => $this->t('Could not connect to DruScan API at @url. Please verify the URL is correct.', [
          '@url' => $api_url,
        ]),
      ];
    }
  }

  /**
   * Parses the HTTP response from the DruScan API connection test.
   *
   * @param \Psr\Http\Message\ResponseInterface $http_response
   *   The HTTP response.
   *
   * @return array{type: string, message: \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   An array with 'type' (message severity) and 'message' keys.
   */
  private function parseConnectionResponse(ResponseInterface $http_response): array {
    $status_code = $http_response->getStatusCode();

    return match ($status_code) {
      200 => $this->parseConnectionSuccess($http_response),
      401 => [
        'type' => 'error',
        'message' => $this->t('Authentication failed. Please verify your project and environment API keys.'),
      ],
      429 => $this->parseRateLimitedResponse($http_response),
      default => [
        'type' => 'error',
        'message' => $this->t('DruScan API returned HTTP @code: @message', [
          '@code' => $status_code,
          '@message' => DruscanClient::errorExcerpt((string) $http_response->getBody()),
        ]),
      ],
    };
  }

  /**
   * Parses a successful (HTTP 200) connection test response.
   *
   * @param \Psr\Http\Message\ResponseInterface $http_response
   *   The HTTP response.
   *
   * @return array{type: string, message: \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   An array with 'type' (message severity) and 'message' keys.
   */
  private function parseConnectionSuccess(ResponseInterface $http_response): array {
    // The test payload is now the day's canonical snapshot on the API
    // side and counts as a submission for the plan rate limit. Mirror
    // the API's next_allowed locally so cron skips its next run instead
    // of being rejected with a 429.
    $body = json_decode((string) $http_response->getBody(), TRUE);
    $nextAllowed = isset($body['next_allowed']) ? (int) $body['next_allowed'] : 0;
    $retryAfter = isset($body['retry_after']) ? (int) $body['retry_after'] : 0;
    $interval = $body['interval'] ?? '';

    if ($nextAllowed > 0) {
      $this->druscanClient->updateRateLimitState($nextAllowed, $interval, $retryAfter);
    }

    return [
      'type' => 'status',
      'message' => $this->t("Connection successful! DruScan API accepted the test data and it is now today's canonical snapshot."),
    ];
  }

  /**
   * Parses a rate limited (HTTP 429) connection test response.
   *
   * @param \Psr\Http\Message\ResponseInterface $http_response
   *   The HTTP response.
   *
   * @return array{type: string, message: \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   An array with 'type' (message severity) and 'message' keys.
   */
  private function parseRateLimitedResponse(ResponseInterface $http_response): array {
    $body = json_decode((string) $http_response->getBody(), TRUE);
    $reason = $body['reason'] ?? '';

    return match ($reason) {
      // Test Connection daily limit reached for this environment. The
      // counter resets at midnight; retry_after gives the seconds until
      // then.
      'test_limit_exceeded' => [
        'type' => 'warning',
        'message' => $this->t('Test Connection daily limit reached for this environment (@count of @limit used today). The counter resets in approximately @hours hours.', [
          '@count' => (int) ($body['count'] ?? 0),
          '@limit' => (int) ($body['limit'] ?? 0),
          '@hours' => max(1, (int) round((int) ($body['retry_after'] ?? 0) / 3600)),
        ]),
      ],
      // IP-based rate limit: too many requests from this IP in a short
      // window. Resets automatically once the window elapses — the API
      // tells us how many seconds to wait via retry_after.
      'ip_rate_limited' => [
        'type' => 'warning',
        'message' => $this->t('IP request limit reached: too many requests in a short window. Wait @seconds seconds and try again.', [
          '@seconds' => (int) ($body['retry_after'] ?? 60),
        ]),
      ],
      // Persistent admin block on this IP — only an admin can lift it.
      'ip_blocked_admin' => [
        'type' => 'error',
        'message' => $this->t('This IP is blocked by an administrator on the DruScan API. Contact to support@druscan.com to unblock it.'),
      ],
      default => [
        'type' => 'warning',
        'message' => $this->t('Request rejected by the DruScan API (HTTP 429, reason: @reason).', [
          '@reason' => $reason !== '' ? $reason : 'unknown',
        ]),
      ],
    };
  }

  /**
   * Builds the HTML markup for the connection result container.
   *
   * @param string $message_type
   *   The message type ('status', 'error', 'warning').
   * @param string $message
   *   The message text.
   *
   * @return string
   *   The HTML markup.
   */
  private function buildConnectionResultMarkup(string $message_type, string $message): string {
    return '<div id="druscan-connection-result"><div class="messages messages--' . $message_type . '">' . $message . '</div></div>';
  }

  /**
   * Gets the configuration array for an analyzer's provider.
   *
   * @param string $provider
   *   The provider module name.
   *
   * @return array<string, mixed>
   *   The configuration array.
   */
  protected function getAnalyzerConfig(string $provider): array {
    if ($provider === 'audit') {
      return [];
    }

    $config = $this->config($provider . '.settings');
    return $config->get() ?? [];
  }

}
