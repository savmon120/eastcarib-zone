<?php

declare(strict_types=1);

namespace Drupal\audit_deprecations;

/**
 * Parses a PHPStan deprecation message into its parts.
 *
 * The class is pure: it never autoloads a class, because the symbol comes
 * from scanned code and autoloading would execute that code in the web
 * process.
 */
final class DeprecationMessageParser {

  /**
   * Matches "in project:X.Y.Z and is removed from|in project:X.Y.Z.".
   */
  private const VERSION_PATTERN = '/\bin ([a-z0-9_]+):(\d+\.\d+(?:\.\d+)?) and is removed (?:from|in) ([a-z0-9_]+):(\d+\.\d+(?:\.\d+)?)\.?/i';

  /**
   * Matches the kind and the name of the deprecated symbol.
   */
  private const SYMBOL_PATTERN = '/deprecated (class constant|static property|static method|function|method|class|interface|trait|constant|property) ([\\\\\w:$]+)/i';

  /**
   * Matches the message of a deprecated constant ("Use of constant X ...").
   */
  private const CONSTANT_PATTERN = '/\buse of constant ([\\\\\w]+) is deprecated/i';

  /**
   * Matches the class that owns a deprecated member ("of class Foo").
   */
  private const OWNER_PATTERN = '/ of (?:class|interface|trait|enum) ([\\\\\w]+)/i';

  /**
   * Kinds of symbol that belong to a class.
   */
  private const MEMBER_KINDS = [
    'method',
    'static method',
    'property',
    'static property',
    'class constant',
  ];

  /**
   * Parses a deprecation message.
   *
   * @param string $message
   *   The message as reported by PHPStan.
   * @param int $coreMajor
   *   The major version of the installed Drupal core.
   *
   * @return array{code: string, severity: string, project: string|null, deprecated_in: string|null, removed_in: string|null, replacement: string|null, symbol: string|null}
   *   The parsed parts.
   */
  public function parse(string $message, int $coreMajor): array {
    $normalized = trim((string) preg_replace('/\s+/', ' ', $message));

    $project = NULL;
    $deprecated_in = NULL;
    $removed_in = NULL;
    $replacement = NULL;
    $versioned = FALSE;
    if (preg_match(self::VERSION_PATTERN, $normalized, $version, PREG_OFFSET_CAPTURE)) {
      $versioned = TRUE;
      $project = strtolower($version[1][0]);
      $deprecated_in = $version[2][0];
      $removed_in = $version[4][0];
      $after = trim(substr($normalized, $version[0][1] + strlen($version[0][0])));
      $replacement = $after === '' ? NULL : $after;
    }

    $symbol = $this->extractSymbol($normalized);

    if ($project === 'drupal') {
      $code = 'DRUPAL_DEPRECATION';
      $severity = (int) $removed_in <= $coreMajor + 1 ? 'error' : 'warning';
    }
    elseif (!$versioned && $this->isPhpInternal($symbol)) {
      $code = 'PHP_DEPRECATION';
      $severity = 'warning';
    }
    else {
      $code = 'LIBRARY_DEPRECATION';
      $severity = 'warning';
    }

    return [
      'code' => $code,
      'severity' => $severity,
      'project' => $project,
      'deprecated_in' => $deprecated_in,
      'removed_in' => $removed_in,
      'replacement' => $replacement,
      'symbol' => $symbol,
    ];
  }

  /**
   * Checks whether a symbol is defined by PHP itself.
   *
   * Only functions and classes that are already loaded are considered.
   * A symbol that cannot be resolved in the running PHP (for example a
   * function of an extension that is not loaded) is not reported as internal.
   *
   * @param string|null $symbol
   *   A function or class name, or "Class::member".
   *
   * @return bool
   *   TRUE if the symbol belongs to PHP.
   */
  public function isPhpInternal(?string $symbol): bool {
    if ($symbol === NULL || $symbol === '') {
      return FALSE;
    }
    $symbol = ltrim($symbol, '\\');
    $separator = strpos($symbol, '::');
    if ($separator !== FALSE) {
      return $this->isInternalClass(substr($symbol, 0, $separator));
    }
    return $this->isInternalFunction($symbol) || $this->isInternalClass($symbol) || $this->isInternalConstant($symbol);
  }

  /**
   * Extracts the deprecated symbol from a normalized message.
   *
   * @param string $message
   *   The whitespace-normalized message.
   *
   * @return string|null
   *   The symbol, "Class::member" for class members, or NULL.
   */
  private function extractSymbol(string $message): ?string {
    if (!preg_match(self::SYMBOL_PATTERN, $message, $match) && !preg_match(self::CONSTANT_PATTERN, $message, $match)) {
      return NULL;
    }
    // The constant form has no kind: the only group is the name.
    $kind = isset($match[2]) ? strtolower($match[1]) : 'constant';
    $symbol = rtrim($match[2] ?? $match[1], ':');
    if ($symbol === '') {
      return NULL;
    }
    if (in_array($kind, self::MEMBER_KINDS, TRUE) && !str_contains($symbol, '::') && preg_match(self::OWNER_PATTERN, $message, $owner)) {
      return $owner[1] . '::' . $symbol;
    }
    return $symbol;
  }

  /**
   * Checks whether a function is defined by PHP, without autoloading.
   *
   * @param string $name
   *   The function name.
   *
   * @return bool
   *   TRUE for an internal function.
   */
  private function isInternalFunction(string $name): bool {
    return function_exists($name) && (new \ReflectionFunction($name))->isInternal();
  }

  /**
   * Checks whether a constant is defined by PHP itself, not by user code.
   *
   * @param string $name
   *   The constant name.
   *
   * @return bool
   *   TRUE for a constant that is defined and is not a user constant.
   */
  private function isInternalConstant(string $name): bool {
    return defined($name) && !array_key_exists($name, get_defined_constants(TRUE)['user'] ?? []);
  }

  /**
   * Checks whether a class-like is defined by PHP, without autoloading.
   *
   * @param string $name
   *   The class, interface or trait name.
   *
   * @return bool
   *   TRUE for an internal class-like that is already loaded.
   */
  private function isInternalClass(string $name): bool {
    $loaded = class_exists($name, FALSE) || interface_exists($name, FALSE) || trait_exists($name, FALSE);
    return $loaded && (new \ReflectionClass($name))->isInternal();
  }

}
