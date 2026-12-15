<?php

declare(strict_types=1);

namespace Drupal\audit_health_check\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Hook implementations of the Audit Health Check module.
 */
class AuditHealthCheckHooks {

  use StringTranslationTrait;

  /**
   * Constructs an AuditHealthCheckHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): ?string {
    if ($route_name === 'help.page.audit_health_check') {
      return '<p>' . $this->t('Audit Health Check exposes /audit/health, protected by a secret, for uptime monitors and load balancers. It answers 200 OK while the selected audits reach their minimum scores and the database, cron, files and cache checks pass, and 503 FAIL otherwise, with one line per check. It is configured in the audit settings page, under Health check endpoint.') . '</p>';
    }
    return NULL;
  }

  /**
   * Implements hook_form_FORM_ID_alter() for audit_settings.
   *
   * The endpoint is configured in the shared audit settings page, where every
   * other audit setting lives.
   */
  #[Hook('form_audit_settings_alter')]
  public function formAuditSettingsAlter(array &$form, FormStateInterface $form_state): void {
    $settings = $this->configFactory->get('audit_health_check.settings');
    $form['audit_health_check'] = $this->buildSection($settings);
    $this->applyOverrides($form['audit_health_check'], $settings);
    $form['#submit'][] = [self::class, 'settingsSubmit'];
  }

  /**
   * Builds the health check section of the audit settings form.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The audit_health_check.settings configuration, with overrides.
   *
   * @return array<string, mixed>
   *   The details element.
   */
  protected function buildSection(ImmutableConfig $settings): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Health check endpoint'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#weight' => -79,
    ] + $this->buildEndpointFields($settings) + $this->buildCheckFields($settings);
  }

  /**
   * Builds the endpoint description, URL and secret elements.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The audit_health_check.settings configuration, with overrides.
   *
   * @return array<string, mixed>
   *   The form elements, keyed by element name.
   */
  protected function buildEndpointFields(ImmutableConfig $settings): array {
    $secret = (string) $settings->get('secret');
    $url = Url::fromRoute('audit_health_check.health', [], [
      'absolute' => TRUE,
      'query' => ['secret' => $secret],
    ])->toString();

    return [
      'info' => [
        '#type' => 'item',
        '#markup' => $this->t('For uptime monitors and load balancers: the endpoint answers <code>200 OK</code> while every enabled check passes and <code>503 FAIL</code> otherwise. It is never cached and only runs checks that cost next to nothing, so it can be polled often.'),
      ],
      'url' => [
        '#type' => 'item',
        '#title' => $this->t('Endpoint URL'),
        '#markup' => '<code>' . Html::escape($url) . '</code>',
        '#description' => $this->t('Reflects the saved settings. Without the right secret the endpoint answers 404.'),
      ],
      'secret' => [
        '#type' => 'textfield',
        '#title' => $this->t('Secret'),
        '#default_value' => $secret,
        '#required' => TRUE,
        '#description' => $this->t('Requests must pass it as <code>?secret=</code>: the endpoint is never public, because its answer tells which checks fail. At least 16 letters, digits, hyphens or underscores.'),
        '#element_validate' => [[self::class, 'validateSecret']],
      ],
    ];
  }

  /**
   * Builds the elements that choose which checks the endpoint runs.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The audit_health_check.settings configuration, with overrides.
   *
   * @return array<string, mixed>
   *   The form elements, keyed by element name.
   */
  protected function buildCheckFields(ImmutableConfig $settings): array {
    $min_scores = (array) $settings->get('min_scores');

    return [
      'config_checks' => [
        '#type' => 'number',
        '#title' => $this->t('Minimum score of the Config Checks Audit'),
        '#default_value' => $min_scores['config_checks'] ?? NULL,
        '#min' => 0,
        '#max' => 100,
        '#description' => $this->t('The check fails when the score of the config checks is lower. 100 fails on any failing or unverifiable check. Leave it empty to leave the audit out.'),
      ],
      'check_database' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Check that the database answers'),
        '#default_value' => (bool) $settings->get('check_database'),
        '#description' => $this->t('A page can be served from a cache backend such as Redis without the database, so a successful request alone does not prove it works.'),
      ],
      'cron_max_age' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum hours since the last cron run'),
        '#default_value' => (int) $settings->get('cron_max_age') ?: NULL,
        '#min' => 1,
        '#field_suffix' => $this->t('hours'),
        '#description' => $this->t('Leave it empty to leave cron out.'),
      ],
      'check_files' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Check that the files directories are writable'),
        '#default_value' => (bool) $settings->get('check_files'),
        '#description' => $this->t('The public files directory, and the private one when it is configured.'),
      ],
      'check_cache' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Check that the default cache backend works'),
        '#default_value' => (bool) $settings->get('check_cache'),
        '#description' => $this->t('Writes a small entry to the default cache bin and reads it back, which detects an unreachable Redis or Memcache server.'),
      ],
      'show_time' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Show the time the answer was generated'),
        '#default_value' => (bool) $settings->get('show_time'),
        '#description' => $this->t('Adds the generation time on a second line. If it does not change between requests, a CDN or proxy in front of the site is caching the answer.'),
      ],
      'show_details' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Show the result of every check'),
        '#default_value' => (bool) $settings->get('show_details'),
        '#description' => $this->t('Adds one line per check with OK or FAIL and a short detail, such as the score of an audit against its minimum, to find out what fails. It never says which setting or module is wrong.'),
      ],
    ];
  }

  /**
   * Marks the settings that settings.php overrides as not editable.
   *
   * Values set in settings.php are shown but not editable, so saving the form
   * never copies them, the secret in particular, into the exportable
   * configuration.
   *
   * @param array<string, mixed> $section
   *   The health check details element.
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The audit_health_check.settings configuration, with overrides.
   */
  protected function applyOverrides(array &$section, ImmutableConfig $settings): void {
    foreach ($this->settingKeys() as $element => $key) {
      if (!$settings->hasOverrides($key)) {
        continue;
      }
      if ($element === 'secret') {
        $section['secret'] = [
          '#type' => 'item',
          '#title' => $this->t('Secret'),
          '#markup' => '<em>' . $this->t('The secret is defined in <code>settings.php</code> and cannot be modified from this form.') . '</em>',
        ];
        continue;
      }
      $definition = &$section[$element];
      if (is_array($definition)) {
        $definition['#disabled'] = TRUE;
        $definition['#description'] = $this->t('This setting is defined in <code>settings.php</code> and cannot be modified from this form.');
      }
      unset($definition);
    }
  }

  /**
   * Maps the health check form elements to their configuration keys.
   *
   * @return array<string, string>
   *   Configuration keys of audit_health_check.settings, keyed by element.
   */
  protected function settingKeys(): array {
    return [
      'secret' => 'secret',
      'config_checks' => 'min_scores',
      'check_database' => 'check_database',
      'cron_max_age' => 'cron_max_age',
      'check_files' => 'check_files',
      'check_cache' => 'check_cache',
      'show_time' => 'show_time',
      'show_details' => 'show_details',
    ];
  }

  /**
   * Element validation callback for the health check secret.
   *
   * Static so the callable stored in the form is a plain string pair that
   * survives form caching; static callbacks cannot receive injected services.
   *
   * @param array<mixed> $element
   *   The secret form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateSecret(array &$element, FormStateInterface $form_state): void {
    $secret = trim((string) ($element['#value'] ?? ''));
    if ($secret !== '' && preg_match('/^[A-Za-z0-9_-]{16,}$/', $secret) !== 1) {
      $form_state->setError($element, new TranslatableMarkup('The secret must be at least 16 letters, digits, hyphens or underscores.'));
    }
  }

  /**
   * Form submission handler: saves the health check settings.
   *
   * Static so the callable stored in the form is a plain string pair that
   * survives form caching; static callbacks cannot receive injected services.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function settingsSubmit(array &$form, FormStateInterface $form_state): void {
    $values = (array) $form_state->getValue('audit_health_check');
    $min_scores = [];
    if (($values['config_checks'] ?? '') !== '') {
      $min_scores['config_checks'] = max(0, min(100, (int) $values['config_checks']));
    }

    $new_values = [
      'secret' => trim((string) ($values['secret'] ?? '')),
      'min_scores' => $min_scores,
      'check_database' => (bool) ($values['check_database'] ?? FALSE),
      'cron_max_age' => max(0, (int) ($values['cron_max_age'] ?? 0)),
      'check_files' => (bool) ($values['check_files'] ?? FALSE),
      'check_cache' => (bool) ($values['check_cache'] ?? FALSE),
      'show_time' => (bool) ($values['show_time'] ?? FALSE),
      'show_details' => (bool) ($values['show_details'] ?? FALSE),
    ];

    // Keys overridden in settings.php keep their stored value: the form only
    // showed the overridden one, which must not end up in the configuration.
    $overrides = \Drupal::config('audit_health_check.settings');
    $config = \Drupal::configFactory()->getEditable('audit_health_check.settings');
    foreach ($new_values as $key => $value) {
      if (!$overrides->hasOverrides($key)) {
        $config->set($key, $value);
      }
    }
    $config->save();
  }

}
