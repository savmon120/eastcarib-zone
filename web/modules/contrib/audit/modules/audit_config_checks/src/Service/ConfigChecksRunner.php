<?php

declare(strict_types=1);

namespace Drupal\audit_config_checks\Service;

use Drupal\audit_config_checks\ConfigChecksSummary;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Evaluates the configured expectations for this environment.
 *
 * A check compares a configuration value against the one this environment
 * declares, for equality or, with the "!=" operator, for anything but a
 * given value. Values are read through the config factory, so overrides from
 * settings.php and modules such as Config Split are what gets checked.
 *
 * Every check is a comparison against configuration or against the module
 * list, so a full run costs a handful of already-cached configuration reads:
 * no filesystem access, no queries, no external calls. That is what makes
 * the summary cheap enough to render on any page.
 *
 * A check has three outcomes, and the difference between the last two is the
 * whole point: a value that differs is a defect on this environment, while a
 * value that does not exist here is a defect in the expectation itself. Both
 * count against the score, the second one at half weight.
 */
final class ConfigChecksRunner {

  use StringTranslationTrait;

  /**
   * The settings config object.
   */
  private const SETTINGS = 'audit_config_checks.settings';

  /**
   * Matches "config.object:key = value" and its negated form with "!=".
   *
   * The key path is Drupal's own ("cache.page.max_age", as Config::get()
   * takes it) and the colon is the separator Drush prints in config:get
   * output, so an expectation reads exactly like the value it inspects.
   */
  public const EXPECTATION_PATTERN = '/^([a-z0-9_]+(?:\.[a-z0-9_-]+)+)\s*:\s*([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_-]+)*)\s*(!?=)\s*(.*)$/';

  /**
   * Matches configuration keys whose values must never be displayed.
   */
  public const SENSITIVE_KEY_PATTERN = '/pass|secret|token|salt|api_?key|private_?key|credential/i';

  /**
   * Matches a module machine name.
   */
  public const MODULE_PATTERN = '/^[a-z][a-z0-9_]*$/';

  /**
   * Constructs a ConfigChecksRunner.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $stringTranslation
   *   The string translation service.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
    TranslationInterface $stringTranslation,
  ) {
    $this->setStringTranslation($stringTranslation);
  }

  /**
   * Runs every configured check.
   *
   * @return \Drupal\audit_config_checks\ConfigChecksSummary
   *   The summary of the run, including its cache metadata.
   */
  public function run(): ConfigChecksSummary {
    $settings = $this->configFactory->get(self::SETTINGS);

    $cacheability = new CacheableMetadata();
    $cacheability->addCacheableDependency($settings);

    $results = [];
    foreach ($this->configExpectations($settings) as $expectation) {
      $results[] = array_key_exists('invalid', $expectation)
        ? $this->invalidDeclarationResult($expectation['invalid'])
        : $this->checkConfigExpectation($expectation, $cacheability);
    }

    $required = $this->moduleList($settings, 'required_modules');
    $forbidden = $this->moduleList($settings, 'forbidden_modules');
    if ($required !== [] || $forbidden !== []) {
      // The module list only changes when core.extension does.
      $cacheability->addCacheTags(['config:core.extension']);
    }

    foreach ([[$required, TRUE], [$forbidden, FALSE]] as [$modules, $must_be_installed]) {
      foreach ($modules as $module) {
        // The settings form validates names, but a settings.php override
        // bypasses it; a typo there must not pass as "not installed".
        $results[] = preg_match(self::MODULE_PATTERN, $module) === 1
          ? $this->checkModuleExpectation($module, $must_be_installed)
          : $this->invalidDeclarationResult($module);
      }
    }

    return new ConfigChecksSummary($results, $cacheability);
  }

  /**
   * Builds a single check result.
   *
   * @param string $status
   *   One of the ConfigChecksSummary::STATUS_* constants.
   * @param string|\Stringable $label
   *   What is being checked.
   * @param string|\Stringable $expected
   *   The declared value or state.
   * @param string|\Stringable $actual
   *   The value or state found on this environment.
   * @param \Stringable $detail
   *   A sentence explaining the outcome.
   *
   * @return array<string, mixed>
   *   The check result.
   */
  private function check(string $status, string|\Stringable $label, string|\Stringable $expected, string|\Stringable $actual, \Stringable $detail): array {
    return [
      'status' => $status,
      'label' => $label,
      'expected' => $expected,
      'actual' => $actual,
      'detail' => $detail,
    ];
  }

  /**
   * Evaluates a single configuration expectation.
   *
   * @param array{config: string, key: string, operator: string, value: string} $expectation
   *   The expectation to evaluate.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The run cacheability, extended with the inspected config object.
   *
   * @return array<string, mixed>
   *   The check result.
   */
  private function checkConfigExpectation(array $expectation, CacheableMetadata $cacheability): array {
    $config = $this->configFactory->get($expectation['config']);
    $cacheability->addCacheableDependency($config);

    // Placeholder-only strings carry nothing to translate, so the label is
    // built as plain text instead of going through t().
    $label = $expectation['config'] . ': ' . $expectation['key'];
    $negated = $expectation['operator'] === '!=';
    $value = self::normalizeExpectedValue($expectation['value']);
    $raw = $config->get($expectation['key']);
    // Secrets are compared but never shown: the report is readable by every
    // holder of "view audit results" and is printed by Drush.
    $sensitive = self::isSensitive($expectation['key'], $raw);
    $shown_value = $sensitive ? (string) $this->t('(hidden)') : $value;
    // What the report shows in the "Expected" column.
    $expected = $negated ? $this->t('not @value', ['@value' => $shown_value]) : $shown_value;

    if ($raw === NULL) {
      // Configuration absent from storage may still be supplied entirely by
      // a settings.php override (the factory applies $GLOBALS['config'] to
      // new objects too), so "does not exist" is only true when the override
      // does not provide the key either.
      if ($config->isNew()) {
        return $this->check(ConfigChecksSummary::STATUS_MISSING, $label, $expected,
          $this->t('Configuration not found'),
          $this->t('The configuration does not exist on this site, so the expectation cannot be verified.'));
      }
      // The 'null' literal makes an unset key a comparable state: "= null"
      // demands that a key stays unset and "!= null" that it is set. Any
      // other expected value cannot be compared against an unset key.
      if ($value !== 'null') {
        return $this->check(ConfigChecksSummary::STATUS_MISSING, $label, $expected,
          $this->t('Not set'),
          $this->t('The configuration exists but does not define this key, so the expectation cannot be verified.'));
      }
    }

    $actual = self::normalizeValue($raw);
    $passed = $negated ? $actual !== $value : $actual === $value;
    if ($sensitive) {
      $actual = (string) $this->t('(hidden)');
    }
    if ($passed) {
      return $this->check(ConfigChecksSummary::STATUS_PASSED, $label, $expected, $actual,
        $negated
          ? $this->t('Any value other than @value is accepted.', ['@value' => $shown_value])
          : $this->t('Matches the expected value.'));
    }

    return $this->check(ConfigChecksSummary::STATUS_FAILED, $label, $expected, $actual,
      match (TRUE) {
        $negated => $this->t('Must be anything other than @value.', ['@value' => $shown_value]),
        $sensitive => $this->t('Does not match the expected value.'),
        default => $this->t('Expected @expected, found @actual.', ['@expected' => $expected, '@actual' => $actual]),
      });
  }

  /**
   * Evaluates a single module expectation.
   *
   * @param string $module
   *   The module machine name.
   * @param bool $must_be_installed
   *   Whether the module is required (TRUE) or forbidden (FALSE).
   *
   * @return array<string, mixed>
   *   The check result.
   */
  private function checkModuleExpectation(string $module, bool $must_be_installed): array {
    $installed = $this->moduleHandler->moduleExists($module);
    $installed_label = $this->t('Installed');
    $absent_label = $this->t('Not installed');

    if ($installed === $must_be_installed) {
      $detail = $this->t('Matches the expected state.');
    }
    else {
      $detail = $must_be_installed
        ? $this->t('Must be installed, but it is not.')
        : $this->t('Must not be installed, but it is.');
    }

    return $this->check(
      $installed === $must_be_installed ? ConfigChecksSummary::STATUS_PASSED : ConfigChecksSummary::STATUS_FAILED,
      $this->t('Module: @module', ['@module' => $module]),
      $must_be_installed ? $installed_label : $absent_label,
      $installed ? $installed_label : $absent_label,
      $detail,
    );
  }

  /**
   * Builds the result for a declaration that could not be understood.
   *
   * Only overrides can produce one: the settings form rejects these lines
   * before they are saved, but settings.php bypasses the form, and a typo
   * there must fail loudly instead of silently disappearing from the run.
   *
   * @param string $line
   *   The declaration as written.
   *
   * @return array<string, mixed>
   *   The check result.
   */
  private function invalidDeclarationResult(string $line): array {
    return $this->check(ConfigChecksSummary::STATUS_FAILED, $line,
      $this->t('A valid declaration'),
      $this->t('Not parseable'),
      $this->t('This line could not be understood. Expectations use config.object:key = expected value; module lists take one machine name per line.'));
  }

  /**
   * Returns the configured expectations, keeping malformed override lines.
   *
   * A settings.php override of a list is merged index by index, not
   * replaced, so a shorter override leaves the tail of the stored list in
   * place. Giving the whole list as one block of text sidesteps that: a
   * scalar override replaces the value outright. Both text forms use the
   * same one-line syntax as the settings form.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The settings config object.
   *
   * @return array<int, array{config: string, key: string, operator: string, value: string}|array{invalid: string}>
   *   The expectations; a malformed override line is kept as an entry with
   *   only an 'invalid' key so the run can report it.
   */
  private function configExpectations(ImmutableConfig $settings): array {
    $stored = $settings->get('config_expectations');
    if (is_string($stored)) {
      $stored = array_values(self::splitLines($stored));
    }
    if (!is_array($stored)) {
      return [];
    }

    $expectations = [];
    foreach ($stored as $entry) {
      $expectation = $this->normalizeExpectation($entry);
      if ($expectation !== NULL) {
        $expectations[] = $expectation;
      }
    }

    return $expectations;
  }

  /**
   * Normalizes one stored expectation entry.
   *
   * @param mixed $entry
   *   A stored entry: a structured expectation or a line of text.
   *
   * @return array{config: string, key: string, operator: string, value: string}|array{invalid: string}|null
   *   The expectation, an 'invalid' entry for a malformed text line, or NULL
   *   when the entry is blank, a comment or incomplete and must be skipped.
   */
  private function normalizeExpectation(mixed $entry): ?array {
    if (is_string($entry)) {
      return $this->normalizeExpectationLine($entry);
    }

    return is_array($entry) ? $this->normalizeStructuredExpectation($entry) : NULL;
  }

  /**
   * Normalizes one stored expectation written as a line of text.
   *
   * @param string $entry
   *   The stored line.
   *
   * @return array{config: string, key: string, operator: string, value: string}|array{invalid: string}|null
   *   The expectation, an 'invalid' entry for a malformed line, or NULL when
   *   the line is blank, a comment or incomplete.
   */
  private function normalizeExpectationLine(string $entry): ?array {
    $line = trim($entry);
    // The same comment convention as the settings textarea.
    if ($line === '' || str_starts_with($line, '#')) {
      return NULL;
    }
    $parsed = self::parseExpectation($line);

    return $parsed === NULL ? ['invalid' => $line] : $this->normalizeStructuredExpectation($parsed);
  }

  /**
   * Normalizes one structured expectation.
   *
   * @param array<mixed> $entry
   *   The stored expectation.
   *
   * @return array{config: string, key: string, operator: string, value: string}|null
   *   The expectation, or NULL when it names no configuration object or key.
   */
  private function normalizeStructuredExpectation(array $entry): ?array {
    $name = trim((string) ($entry['config'] ?? ''));
    $key = trim((string) ($entry['key'] ?? ''));
    if ($name === '' || $key === '') {
      return NULL;
    }

    return [
      'config' => $name,
      'key' => $key,
      'operator' => ($entry['operator'] ?? '=') === '!=' ? '!=' : '=',
      'value' => (string) ($entry['value'] ?? ''),
    ];
  }

  /**
   * Returns a configured list of module machine names.
   *
   * As with the expectations, a text override (one module per line) replaces
   * the whole list instead of merging into it.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The settings config object.
   * @param string $key
   *   The settings key holding the list.
   *
   * @return array<int, string>
   *   The module machine names.
   */
  private function moduleList(ImmutableConfig $settings, string $key): array {
    $stored = $settings->get($key);
    if (is_string($stored)) {
      return array_values(self::splitLines($stored));
    }
    if (!is_array($stored)) {
      return [];
    }
    $modules = array_map(static fn (mixed $module): string => trim((string) $module), $stored);

    return array_values(array_filter($modules, static fn (string $module): bool => $module !== ''));
  }

  /**
   * Splits a text list into meaningful lines.
   *
   * Blank lines and comments are dropped. Keys are the original 1-based line
   * numbers, so validation messages can point at what the user typed.
   *
   * @param string $input
   *   The raw text.
   *
   * @return array<int, string>
   *   The trimmed lines, keyed by line number.
   */
  public static function splitLines(string $input): array {
    $lines = [];
    foreach (preg_split('/\R/', $input) ?: [] as $index => $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $lines[$index + 1] = $line;
      }
    }

    return $lines;
  }

  /**
   * Parses expectation lines into their structured form.
   *
   * @param string $input
   *   One expectation per line.
   *
   * @return array<int, array{config: string, key: string, operator: string, value: string}>
   *   The parsed expectations; malformed lines are skipped.
   */
  public static function parseExpectations(string $input): array {
    $expectations = [];
    foreach (self::splitLines($input) as $line) {
      $expectation = self::parseExpectation($line);
      if ($expectation !== NULL) {
        $expectations[] = $expectation;
      }
    }

    return $expectations;
  }

  /**
   * Parses a single expectation line.
   *
   * @param string $line
   *   The line, without surrounding whitespace.
   *
   * @return array{config: string, key: string, operator: string, value: string}|null
   *   The expectation, or NULL if the line is malformed.
   */
  public static function parseExpectation(string $line): ?array {
    $matches = [];
    if (preg_match(self::EXPECTATION_PATTERN, $line, $matches) !== 1) {
      return NULL;
    }

    return [
      'config' => $matches[1],
      'key' => $matches[2],
      'operator' => $matches[3],
      'value' => trim($matches[4]),
    ];
  }

  /**
   * Checks whether a configuration value must not be displayed.
   *
   * A key is sensitive when its path, or any key nested in its value (an
   * expectation can point at a whole mapping), looks like a secret.
   *
   * @param string $key
   *   The configuration key path.
   * @param mixed $value
   *   The raw configuration value.
   *
   * @return bool
   *   TRUE if the value must be hidden.
   */
  public static function isSensitive(string $key, mixed $value): bool {
    if (preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
      return TRUE;
    }
    if (is_array($value)) {
      foreach ($value as $nested_key => $nested_value) {
        if (self::isSensitive((string) $nested_key, $nested_value)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Normalizes an actual configuration value for comparison and display.
   *
   * Configuration holds typed values while expectations are stored as text,
   * so both sides are reduced to a canonical string representation.
   *
   * @param mixed $value
   *   The raw configuration value.
   *
   * @return string
   *   The canonical string representation.
   */
  public static function normalizeValue(mixed $value): string {
    return match (TRUE) {
      $value === NULL => 'null',
      is_bool($value) => $value ? 'true' : 'false',
      is_array($value) => (string) json_encode($value),
      is_scalar($value) => trim((string) $value),
      default => (string) json_encode($value),
    };
  }

  /**
   * Normalizes an expected value written by an administrator.
   *
   * Only the boolean and null literals are case-insensitive; everything else
   * is compared verbatim, because configuration values such as machine names
   * are case-sensitive.
   *
   * @param string $value
   *   The expected value as typed in the settings form.
   *
   * @return string
   *   The canonical string representation.
   */
  public static function normalizeExpectedValue(string $value): string {
    $value = trim($value);
    $lowercase = strtolower($value);

    return in_array($lowercase, ['true', 'false', 'null'], TRUE) ? $lowercase : $value;
  }

}
