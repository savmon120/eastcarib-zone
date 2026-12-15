<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Site-wide overrides for static rules, from audit.settings:rule_overrides.
 *
 * One override per line: "RULE_ID [PATH_PATTERN] SEVERITY", where SEVERITY is
 * error, warning, notice or disabled. PATH_PATTERN is matched against the
 * whole file path relative to the project root, like scan_directories: "*"
 * matches any characters, "/" included, and "?" one character. Without a
 * pattern the override applies everywhere. Empty lines and lines starting
 * with "#" are ignored. When several overrides match, the last one wins.
 */
final class RuleOverrides {

  /**
   * The severities an override can set.
   */
  public const SEVERITIES = ['error', 'warning', 'notice', 'disabled'];

  /**
   * Constructs a RuleOverrides.
   *
   * @param list<array{rule: string, path: string|null, severity: string}> $overrides
   *   The parsed overrides, in configuration order, with the path pattern
   *   compiled to a regular expression.
   */
  private function __construct(
    private readonly array $overrides,
  ) {}

  /**
   * Parses the rule_overrides setting.
   *
   * @param string $raw
   *   The setting value. Invalid lines are ignored; the settings form rejects
   *   them before they are saved.
   *
   * @return self
   *   The overrides.
   */
  public static function fromString(string $raw): self {
    $overrides = [];
    foreach (self::lines($raw) as $line) {
      $override = self::parseLine($line);
      if ($override !== NULL) {
        $overrides[] = $override;
      }
    }
    return new self($overrides);
  }

  /**
   * Returns the lines of the setting that are not valid overrides.
   *
   * @param string $raw
   *   The setting value.
   *
   * @return list<string>
   *   The invalid lines, trimmed.
   */
  public static function invalidLines(string $raw): array {
    return array_values(array_filter(
      self::lines($raw),
      fn(string $line): bool => self::parseLine($line) === NULL,
    ));
  }

  /**
   * Applies the overrides to a finding.
   *
   * @param string $code
   *   The finding code (rule ID).
   * @param string $path
   *   The file path relative to the project root.
   * @param string $severity
   *   The severity defined by the rule.
   *
   * @return string|null
   *   The severity to report, or NULL when the rule is disabled for the path.
   */
  public function apply(string $code, string $path, string $severity): ?string {
    $code = strtoupper($code);
    foreach ($this->overrides as $override) {
      if ($override['rule'] === $code && ($override['path'] === NULL || preg_match($override['path'], $path) === 1)) {
        $severity = $override['severity'];
      }
    }
    return $severity === 'disabled' ? NULL : $severity;
  }

  /**
   * Splits the setting into trimmed lines, skipping empty lines and comments.
   *
   * @param string $raw
   *   The setting value.
   *
   * @return list<string>
   *   The lines to parse.
   */
  private static function lines(string $raw): array {
    $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: []);
    return array_values(array_filter(
      $lines,
      fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'),
    ));
  }

  /**
   * Parses one override line.
   *
   * @param string $line
   *   A trimmed, non-empty line.
   *
   * @return array{rule: string, path: string|null, severity: string}|null
   *   The override, or NULL if the line is not valid.
   */
  private static function parseLine(string $line): ?array {
    $parts = preg_split('/\s+/', $line) ?: [];
    if (count($parts) < 2 || count($parts) > 3 || preg_match('/^[A-Za-z0-9_]+$/', $parts[0]) !== 1) {
      return NULL;
    }
    $severity = strtolower((string) end($parts));
    if (!in_array($severity, self::SEVERITIES, TRUE)) {
      return NULL;
    }
    return [
      'rule' => strtoupper($parts[0]),
      'path' => count($parts) === 3 ? '/^' . strtr(preg_quote($parts[1], '/'), ['\\*' => '.*', '\\?' => '.']) . '$/' : NULL,
      'severity' => $severity,
    ];
  }

}
