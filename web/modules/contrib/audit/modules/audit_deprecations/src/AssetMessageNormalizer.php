<?php

declare(strict_types=1);

namespace Drupal\audit_deprecations;

/**
 * Normalizes the messages of the Upgrade Status asset analyzers.
 *
 * The analyzers of Upgrade Status return absolute paths, paths relative to the
 * docroot, template names and extension paths, and some messages are notes
 * and not deprecations.
 */
final class AssetMessageNormalizer {

  /**
   * Matches the notes of the analyzers that are not deprecations.
   */
  private const NOTE_PATTERN = '/\bcannot (?:check|decide)\b|syntax error/i';

  /**
   * Matches a message that reports a deprecation.
   */
  private const DEPRECATION_PATTERN = '/deprecat|removed (?:from|in)/i';

  /**
   * Normalizes the location, code and severity of one message.
   *
   * @param string $message
   *   The message of the analyzer.
   * @param string $file
   *   The file reported by the analyzer: absolute, relative to the docroot,
   *   relative to the extension, or a template name.
   * @param int $line
   *   The line reported by the analyzer.
   * @param string $analyzer
   *   The analyzer name.
   * @param string $drupalRoot
   *   The absolute docroot, without a trailing slash.
   * @param string $extensionPath
   *   The path of the analyzed extension, relative to the docroot.
   *
   * @return array{code: string, severity: string, file: string, line: int, identifier: string}
   *   The normalized values.
   */
  public function normalize(string $message, string $file, int $line, string $analyzer, string $drupalRoot, string $extensionPath): array {
    $prefix = $extensionPath . '/';
    $location_known = TRUE;

    if (str_starts_with($file, '/')) {
      $root_prefix = $drupalRoot . '/';
      $relative = str_starts_with($file, $root_prefix) ? substr($file, strlen($root_prefix)) : '';
      // A file outside the extension (a core template reported by the Twig
      // error handler) cannot be shown as a finding of the extension.
      if ($relative !== '' && str_starts_with($relative, $prefix)) {
        $file = $relative;
      }
      else {
        $file = $extensionPath;
        $location_known = FALSE;
      }
    }
    elseif ($file !== $extensionPath && !str_starts_with($file, $prefix)) {
      $file = $prefix . $file;
    }

    $is_deprecation = !preg_match(self::NOTE_PATTERN, $message) && preg_match(self::DEPRECATION_PATTERN, $message);

    return [
      'code' => $is_deprecation ? 'ASSET_DEPRECATION' : 'ASSET_DEPRECATION_NOTE',
      'severity' => $is_deprecation ? 'warning' : 'info',
      'file' => $file,
      'line' => $location_known ? $line : 0,
      'identifier' => $analyzer,
    ];
  }

}
