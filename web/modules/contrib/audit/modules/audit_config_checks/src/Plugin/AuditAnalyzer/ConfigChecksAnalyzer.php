<?php

declare(strict_types=1);

namespace Drupal\audit_config_checks\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit_config_checks\ConfigChecksSummary;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Scores the environment against its declared configuration expectations.
 *
 * The expectations are not hardcoded here: every project declares its own in
 * the shared audit settings page, which is what lets the same analyzer score
 * a production environment (aggregation on, devel absent) and a development
 * one (devel present) without forking the module. The analyzer, the summary
 * block and any other consumer share a single evaluation service, so the
 * report and the block can never disagree.
 */
#[AuditAnalyzer(
  id: 'config_checks',
  label: new TranslatableMarkup('Config Checks Audit'),
  description: new TranslatableMarkup('Verifies that configuration values and installed modules match the expectations declared for this environment.'),
  menu_title: new TranslatableMarkup('Config checks'),
  output_directory: 'config_checks',
  weight: 3,
)]
class ConfigChecksAnalyzer extends AuditAnalyzerBase {

  /**
   * The weight of the only scoring factor.
   */
  protected const SCORE_WEIGHT = 100;

  /**
   * Maps a check status to the severity used by the audit UI.
   *
   * A differing value is an error on this environment; a value that does not
   * exist here is a warning, because the expectation itself is wrong rather
   * than the environment. See ConfigChecksSummary::MISSING_WEIGHT.
   */
  protected const SEVERITIES = [
    ConfigChecksSummary::STATUS_FAILED => 'error',
    ConfigChecksSummary::STATUS_MISSING => 'warning',
    ConfigChecksSummary::STATUS_PASSED => 'info',
  ];

  /**
   * The configuration checks runner.
   */
  protected ConfigChecksRunner $runner;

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
    $instance->runner = $container->get('audit_config_checks.runner');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $summary = $this->runner->run();

    $results = [];
    foreach ($summary->results as $result) {
      $status = (string) $result['status'];
      $results[] = $this->createResultItem(
        self::SEVERITIES[$status] ?? 'info',
        'CONFIG_EXPECTATION_' . strtoupper($status),
        $this->toPlainText($result['detail']),
        [
          'identifier' => $this->toPlainText($result['label']),
          'expected' => $this->toPlainText($result['expected']),
          'actual' => $this->toPlainText($result['actual']),
          'status' => $status,
        ],
      );
    }

    $failures = count($summary->failures());
    $missing = count($summary->missing());

    return [
      '_files' => [
        'expectations' => $this->createResult($results, $failures, $missing, 0),
      ],
      'summary' => [
        'errors' => $failures,
        'warnings' => $missing,
        'notices' => 0,
      ],
      'score' => [
        'overall' => $summary->score(),
        'factors' => ['expectations' => $this->buildExpectationsFactor($summary, $failures, $missing)],
      ],
    ];
  }

  /**
   * Builds the score factor of the declared expectations.
   *
   * @param \Drupal\audit_config_checks\ConfigChecksSummary $summary
   *   The run summary.
   * @param int $failures
   *   The number of expectations that differ.
   * @param int $missing
   *   The number of expectations that point at missing values.
   *
   * @return array<string, mixed>
   *   The score factor.
   */
  private function buildExpectationsFactor(ConfigChecksSummary $summary, int $failures, int $missing): array {
    return [
      'score' => $summary->score(),
      'weight' => self::SCORE_WEIGHT,
      'label' => (string) $this->t('Configuration expectations'),
      'description' => $this->plainText($this->t('@passed of @total declared expectations match this environment, @failed differ and @missing point at values that do not exist here (worth half a point each).', [
        '@passed' => $summary->passed(),
        '@total' => $summary->total(),
        '@failed' => $failures,
        '@missing' => $missing,
      ])),
    ];
  }

  /**
   * Converts a check result value to plain text.
   *
   * Translated sentences already escape their placeholders, so they are
   * turned back into plain text; result messages and details are escaped
   * once when rendered.
   *
   * @param string|\Stringable $value
   *   A plain string or a markup object.
   *
   * @return string
   *   The plain text.
   */
  protected function toPlainText(string|\Stringable $value): string {
    return $value instanceof MarkupInterface ? PlainTextOutput::renderFromHtml($value) : (string) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'expectations' => [
        'label' => $this->t('Declared expectations'),
        'description' => $this->t('Every expectation declared for this environment and its current state: green when the value matches, red when it exists with a different value, amber when the value does not exist here at all. A green row is worth one point, a red one none, and an amber one half, because an expectation aimed at something that does not exist is itself misconfigured.'),
        'file_key' => 'expectations',
        'affects_score' => TRUE,
        'score_factor_key' => 'expectations',
        'weight' => self::SCORE_WEIGHT,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * This analyzer's detail page has a single section, so collapsing it would
   * only put one extra click in front of the table.
   *
   * @param array<string, mixed> $section_data
   *   Section data with check, counters, score_data, and content.
   *
   * @return array<string, mixed>
   *   Render array for the section.
   */
  protected function buildCheckSection(array $section_data): array {
    return ['#open' => TRUE] + parent::buildCheckSection($section_data);
  }

  /**
   * {@inheritdoc}
   *
   * @param string $check_id
   *   The check machine name.
   * @param array<string, mixed> $data
   *   The analysis data.
   *
   * @return array<string, mixed>
   *   The render array for the check.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    return $check_id === 'expectations'
      ? $this->buildExpectationsTable($data['_files'] ?? [])
      : [];
  }

  /**
   * {@inheritdoc}
   *
   * The three lists live here, in the shared audit settings page, instead of
   * on a page of their own: that is where every other submodule is
   * configured, and where an administrator looks for them.
   *
   * @param array<string, mixed> $config
   *   The current configuration values.
   *
   * @return array<string, mixed>
   *   Form elements array.
   */
  public function buildConfigurationForm(array $config): array {
    $elements = [
      'config_checks_intro' => [
        '#type' => 'item',
        '#markup' => $this->buildIntroMarkup(),
      ],
    ];

    if ($this->hasOverrides()) {
      $elements['config_checks_override'] = [
        '#theme' => 'audit_message',
        '#message' => $this->t('These expectations are currently overridden for this environment, from settings.php or from a module such as Config Split. The audit runs against the overridden values; these fields edit the stored configuration, which the override keeps masking.'),
        '#type' => 'warning',
      ];
    }

    $elements['config_expectations'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Configuration expectations'),
      '#default_value' => self::formatExpectations($config['config_expectations'] ?? NULL),
      '#rows' => 8,
      '#description' => $this->t('One expectation per line, in the format <code>config.object:key = expected value</code>. Use <code>!=</code> instead of <code>=</code> when any other value is acceptable, for instance <code>system.performance:cache.page.max_age != 0</code> to require that page caching is on whatever its lifetime. Values are compared as text: use <code>true</code> / <code>false</code> for booleans. Values of keys that look like secrets (passwords, tokens, API keys, salts), or of mappings that contain one, are compared but shown as (hidden) in the report. Lines starting with # are comments.'),
      '#placeholder' => "system.performance:css.preprocess = true\nsystem.logging:error_level = hide",
      '#element_validate' => [[static::class, 'validateExpectationsElement']],
    ];
    $elements['required_modules'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Modules that must be installed'),
      '#default_value' => self::formatModules($config['required_modules'] ?? NULL),
      '#rows' => 4,
      '#description' => $this->t('One module machine name per line.'),
      '#element_validate' => [[static::class, 'validateModulesElement']],
    ];
    $elements['forbidden_modules'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Modules that must not be installed'),
      '#default_value' => self::formatModules($config['forbidden_modules'] ?? NULL),
      '#rows' => 4,
      '#description' => $this->t('One module machine name per line. Development modules belong here.'),
      '#element_validate' => [[static::class, 'validateModulesElement']],
    ];

    return $elements;
  }

  /**
   * {@inheritdoc}
   *
   * The lists are edited as text and stored as structured configuration, so
   * the schema stays typed and the values stay reviewable in a diff.
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    return match ($key) {
      'config_expectations' => ConfigChecksRunner::parseExpectations((string) $value),
      'required_modules', 'forbidden_modules' => array_values(ConfigChecksRunner::splitLines((string) $value)),
      // Informational elements must not reach configuration.
      default => NULL,
    };
  }

  /**
   * Validates the expectations textarea.
   *
   * @param array<mixed> $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateExpectationsElement(array &$element, FormStateInterface $form_state): void {
    $seen = [];

    foreach (ConfigChecksRunner::splitLines((string) ($element['#value'] ?? '')) as $number => $line) {
      $expectation = ConfigChecksRunner::parseExpectation($line);
      if ($expectation === NULL) {
        $form_state->setError($element, new TranslatableMarkup(
          'Line @line is not a valid expectation. Use the format config.object:key = expected value.',
          ['@line' => $number],
        ));
        continue;
      }

      $identifier = $expectation['config'] . ':' . $expectation['key'];
      if (isset($seen[$identifier])) {
        // Both checks run, so one of them is guaranteed to fail forever.
        self::warn(new TranslatableMarkup(
          'Line @line declares @identifier again, already declared on line @first. Both checks will run and one of them will always fail.',
          ['@line' => $number, '@identifier' => $identifier, '@first' => $seen[$identifier]],
        ));
      }
      else {
        $seen[$identifier] = $number;
      }

      self::warnAboutUnverifiableExpectation($number, $expectation['config'], $expectation['key'], $expectation['value']);
    }
  }

  /**
   * Validates a module list textarea.
   *
   * @param array<mixed> $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateModulesElement(array &$element, FormStateInterface $form_state): void {
    foreach (ConfigChecksRunner::splitLines((string) ($element['#value'] ?? '')) as $number => $line) {
      if (preg_match(ConfigChecksRunner::MODULE_PATTERN, $line) !== 1) {
        $form_state->setError($element, new TranslatableMarkup(
          'Line @line is not a valid module machine name.',
          ['@line' => $number],
        ));
      }
    }
  }

  /**
   * Warns about expectations this environment cannot verify.
   *
   * Warnings rather than errors on purpose: an expectation may legitimately
   * target something that only exists on another environment. But the usual
   * cause is a typo, and afterwards a typo is invisible — it turns into an
   * amber row that quietly costs half a point — so the moment to surface it
   * is while the administrator is still looking at the text.
   *
   * @param int $number
   *   The line number, as typed.
   * @param string $name
   *   The configuration object name.
   * @param string $key
   *   The configuration key.
   * @param string $value
   *   The expected value.
   */
  protected static function warnAboutUnverifiableExpectation(int $number, string $name, string $key, string $value): void {
    $config = \Drupal::config($name);
    $identifier = $name . ':' . $key;

    if ($config->isNew()) {
      self::warn(new TranslatableMarkup(
        'Line @line expects @identifier, but the configuration @config does not exist on this environment. The check cannot be verified here and scores half a point. Check the spelling, or keep it if the expectation is meant for an environment where that module is installed.',
        ['@line' => $number, '@identifier' => $identifier, '@config' => $name],
      ));
    }
    elseif ($config->get($key) === NULL) {
      self::warn(new TranslatableMarkup(
        'Line @line expects @identifier, but @config does not define that key. The check cannot be verified here and scores half a point.',
        ['@line' => $number, '@identifier' => $identifier, '@config' => $name],
      ));
    }
    elseif (is_bool($config->get($key)) && !in_array(strtolower($value), ['true', 'false'], TRUE)) {
      self::warn(new TranslatableMarkup(
        'Line @line compares @identifier, which holds a boolean, against "@value". Use true or false, or the check can never match.',
        ['@line' => $number, '@identifier' => $identifier, '@value' => $value],
      ));
    }
  }

  /**
   * Shows a warning about the submitted text.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message.
   */
  protected static function warn(TranslatableMarkup $message): void {
    \Drupal::messenger()->addWarning($message);
  }

  /**
   * Builds the explanation shown above the three lists.
   *
   * @return string
   *   The intro markup.
   */
  protected function buildIntroMarkup(): string {
    // Kept out of the translatable string: escaping it inline would force
    // backslashes into the source string translators work with.
    $override_example = "\$config['audit_config_checks.settings']";

    return '<p>' . $this->t('These expectations describe what a correct configuration looks like on this environment. They are the single source for two things: the score of this audit, and the "Audit: configuration checks" summary block. Both read the same list, so the report and the block can never disagree.') . '</p>'
      . '<p>' . $this->t('Because the list is configuration, every project and every environment declares its own rules, for core, contrib or custom modules alike. For example: CSS and JS aggregation must be enabled in production; the Devel module must not be installed in production but must be installed on a development environment; a project specific custom module must stay enabled here.') . '</p>'
      . '<p>' . $this->t('And because it is a plain configuration object, it can be overridden per environment like any other: assign <code>@override</code> in <code>settings.php</code>, or ship a different version of that configuration from a Config Split. The checks then run against the overridden values.', ['@override' => $override_example]) . '</p>';
  }

  /**
   * Returns whether the stored lists are overridden on this environment.
   *
   * @return bool
   *   TRUE if any of the three lists is overridden.
   */
  protected function hasOverrides(): bool {
    $config = $this->configFactory->get('audit_config_checks.settings');

    foreach (['config_expectations', 'required_modules', 'forbidden_modules'] as $key) {
      if ($config->hasOverrides($key)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Renders stored expectations back into textarea lines.
   *
   * @param mixed $stored
   *   The stored expectations.
   *
   * @return string
   *   One expectation per line.
   */
  public static function formatExpectations(mixed $stored): string {
    $lines = array_map(
      static fn (array $e): string => sprintf('%s:%s %s %s', $e['config'] ?? '', $e['key'] ?? '', $e['operator'] ?? '=', $e['value'] ?? ''),
      array_filter(is_array($stored) ? $stored : [], 'is_array'),
    );

    return implode("\n", $lines);
  }

  /**
   * Renders a stored module list back into textarea lines.
   *
   * @param mixed $stored
   *   The stored module list.
   *
   * @return string
   *   One module machine name per line.
   */
  public static function formatModules(mixed $stored): string {
    if (!is_array($stored)) {
      return '';
    }

    return implode("\n", array_map(static fn (mixed $module): string => (string) $module, $stored));
  }

  /**
   * Builds the table with every declared expectation and its state.
   *
   * The whole list is shown, not only the problems: on an environment that
   * is correct, seeing the checks that ran is what makes the green score
   * trustworthy.
   *
   * @param array<string, mixed> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function buildExpectationsTable(array $files): array {
    $results = $files['expectations']['results'] ?? [];

    if ($results === []) {
      return $this->ui->message(
        (string) $this->t('No expectations are declared yet. Add them on the Config checks settings page.'),
        'info',
      );
    }

    $headers = [
      $this->ui->header((string) $this->t('State')),
      $this->ui->header((string) $this->t('Check')),
      $this->ui->header((string) $this->t('Expected')),
      $this->ui->header((string) $this->t('Actual')),
      $this->ui->header((string) $this->t('Details')),
    ];

    return $this->ui->table($headers, array_map($this->buildExpectationRow(...), $results));
  }

  /**
   * Builds a single table row for a declared expectation.
   *
   * @param array<string, mixed> $item
   *   The result item produced by analyze().
   *
   * @return array<string, mixed>
   *   The row definition.
   */
  protected function buildExpectationRow(array $item): array {
    $details = $item['details'] ?? [];
    $status = (string) ($details['status'] ?? ConfigChecksSummary::STATUS_PASSED);

    [$row_severity, $badge_variant, $cell_status, $icon, $label] = match ($status) {
      ConfigChecksSummary::STATUS_FAILED => ['error', 'error', 'error', 'cross', $this->t('Failed')],
      ConfigChecksSummary::STATUS_MISSING => ['warning', 'warning', 'warning', 'warning', $this->t('Missing')],
      default => ['success', 'success', 'ok', 'check', $this->t('Passed')],
    };

    // Configuration values are data, not markup: a value may legitimately
    // contain HTML (system.performance:fast_404.html is a whole document),
    // so it is escaped here instead of being rejected on input. The table
    // filters cells with Xss::filterAdmin(), which would otherwise render
    // it.
    return $this->ui->row([
      $this->ui->cell(
        $this->ui->icon($icon) . ' ' . $this->ui->badge((string) $label, $badge_variant),
        ['nowrap' => TRUE],
      ),
      $this->ui->cell('<code>' . Html::escape((string) ($details['identifier'] ?? '')) . '</code>'),
      $this->ui->cell('<code>' . Html::escape((string) ($details['expected'] ?? '')) . '</code>'),
      $this->ui->cell(
        '<code>' . Html::escape((string) ($details['actual'] ?? '')) . '</code>',
        ['status' => $cell_status],
      ),
      $this->ui->cell(Html::escape((string) ($item['message'] ?? '')), ['wrap' => TRUE]),
    ], $row_severity);
  }

}
