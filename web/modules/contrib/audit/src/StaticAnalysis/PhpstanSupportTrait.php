<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Shared PHPStan helper methods (NEON generation, excludes, scan paths).
 *
 * Classes using this trait must extend
 * \Drupal\audit\AuditAnalyzerBase: getScanDirectories() calls its
 * filterScanDirectories() method.
 */
trait PhpstanSupportTrait {

  use ScanDirectoriesTrait;

  /**
   * Checks if a message/identifier indicates a deprecation.
   *
   * The identifier decides when there is one: the identifiers of the PHPStan
   * deprecation rules (phpstan-deprecation-rules, phpstan-drupal) contain
   * "deprecat", except the one listed below. Only a message without an
   * identifier is decided by its text, so a message that merely mentions a
   * class or method named "...Deprecated..." is not a deprecation.
   *
   * @param string $message
   *   Lowercase message text.
   * @param string $identifier
   *   Lowercase identifier text.
   *
   * @return bool
   *   TRUE if the item is a deprecation.
   */
  protected function isDeprecationMessage(string $message, string $identifier): bool {
    if ($identifier !== '') {
      // The identifier of the phpstan-drupal rule for the deprecated "context"
      // key of plugin annotations has no "deprecat" in it.
      return str_contains($identifier, 'deprecat')
        || $identifier === 'pluginannotationcontextdefinitions.usecontextdefinitionskey';
    }
    return str_contains($message, 'deprecat');
  }

  /**
   * Encodes a value as a NEON double-quoted string.
   *
   * NEON double-quoted strings use the JSON escape sequences, so quotes,
   * commas, brackets or "#" in a path or a pattern cannot end the value,
   * start a comment or add configuration.
   *
   * @param string $value
   *   The value.
   *
   * @return string
   *   The quoted value.
   */
  protected function neonString(string $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

  /**
   * Generates a NEON list section string.
   *
   * @param string $key
   *   The NEON key name (e.g. 'paths', 'excludePaths').
   * @param array<int, string> $items
   *   The list items.
   *
   * @return string
   *   NEON formatted list section.
   */
  protected function generateNeonListSection(string $key, array $items): string {
    $neon = "    " . $key . ":\n";
    foreach ($items as $item) {
      $neon .= "        - " . $this->neonString($item) . "\n";
    }
    return $neon;
  }

  /**
   * Builds exclude items from config paths and patterns.
   *
   * Combines PHPStan-specific excluded paths and global exclude patterns
   * from audit.settings into a single list.
   *
   * @param array<string, mixed> $config
   *   Configuration array with 'excluded_paths', 'exclude_patterns',
   *   and 'paths' keys.
   *
   * @return array<int, string>
   *   Array of exclude path items.
   */
  protected function buildExcludeItems(array $config): array {
    $exclude_items = [];

    // PHPStan-specific excluded paths (full paths) - only if they exist.
    foreach ($config['excluded_paths'] ?? [] as $path) {
      $full_path = DRUPAL_ROOT . '/' . ltrim($path, '/');
      if (is_dir($full_path) || is_file($full_path)) {
        $exclude_items[] = $full_path;
      }
    }

    // Global exclude patterns from audit.settings.
    // These are patterns like *Test.php, tests/, etc.
    foreach ($config['exclude_patterns'] ?? [] as $pattern) {
      $this->addExcludePattern($exclude_items, $pattern, $config['paths']);
    }

    // Directories analyzed with their own phpstan.neon.
    foreach ($config['exclude_dirs'] ?? [] as $directory) {
      $exclude_items[] = $directory;
    }

    return $exclude_items;
  }

  /**
   * Adds a single exclude pattern expanded against base paths.
   *
   * @param array<int, string> &$exclude_items
   *   The exclude items array (passed by reference).
   * @param string $pattern
   *   The exclude pattern (e.g. 'tests/' or '*Test.php').
   * @param array<int, string> $base_paths
   *   The base paths to expand the pattern against.
   */
  protected function addExcludePattern(array &$exclude_items, string $pattern, array $base_paths): void {
    // Directory patterns (ending with /): the directory at the top of the
    // base path, if it exists, and at any depth below it (module tests/).
    if (str_ends_with($pattern, '/')) {
      foreach ($base_paths as $base_path) {
        $dir_path = $base_path . '/' . rtrim($pattern, '/');
        if (is_dir($dir_path)) {
          $exclude_items[] = $dir_path;
        }
        $exclude_items[] = $base_path . '/*/' . rtrim($pattern, '/') . '/*';
      }
      return;
    }

    // File patterns (like *Test.php) - use glob pattern for all paths.
    foreach ($base_paths as $base_path) {
      $exclude_items[] = $base_path . '/**/' . $pattern;
    }
  }

}
