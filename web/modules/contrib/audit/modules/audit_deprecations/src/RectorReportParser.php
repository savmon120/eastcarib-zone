<?php

declare(strict_types=1);

namespace Drupal\audit_deprecations;

/**
 * Parses the JSON report of "rector process --output-format=json".
 */
final class RectorReportParser {

  /**
   * Parses a Rector JSON report.
   *
   * @param string $json
   *   The standard output of Rector.
   *
   * @return array{errors: int, error_messages: list<string>, files: list<array{file: string, rules: list<string>, diff: string, blocks: list<array{0: int, 1: int}>}>}|null
   *   The report, or NULL when the output is not a Rector report. A report
   *   with errors has no file diffs; the error messages are exposed.
   */
  public function parse(string $json): ?array {
    $report = json_decode($json, TRUE);
    if (!is_array($report) || !isset($report['totals']) || !is_array($report['totals'])) {
      return NULL;
    }

    $has_diffs = isset($report['file_diffs']) && is_array($report['file_diffs']);
    $has_errors = isset($report['errors']) && is_array($report['errors']) && $report['errors'] !== [];
    // A run without changes and without errors has neither list.
    $is_clean = array_key_exists('changed_files', $report['totals']);
    if (!$has_diffs && !$has_errors && !$is_clean) {
      return NULL;
    }

    $messages = $this->errorMessages($has_errors ? $report['errors'] : []);

    return [
      'errors' => max((int) ($report['totals']['errors'] ?? 0), count($messages)),
      'error_messages' => $messages,
      'files' => $this->fileEntries($has_diffs ? $report['file_diffs'] : []),
    ];
  }

  /**
   * Collects the string messages of the report errors.
   *
   * @param array<mixed> $errors
   *   The "errors" list of the report.
   *
   * @return list<string>
   *   The error messages; malformed entries are skipped.
   */
  private function errorMessages(array $errors): array {
    $messages = [];
    foreach ($errors as $error) {
      if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
        $messages[] = $error['message'];
      }
    }
    return $messages;
  }

  /**
   * Maps the "file_diffs" list of the report to file entries.
   *
   * @param array<mixed> $file_diffs
   *   The "file_diffs" list of the report.
   *
   * @return list<array{file: string, rules: list<string>, diff: string, blocks: list<array{0: int, 1: int}>}>
   *   One entry per well-formed file diff.
   */
  private function fileEntries(array $file_diffs): array {
    $files = [];
    foreach ($file_diffs as $file_diff) {
      if (!is_array($file_diff) || !isset($file_diff['file']) || !is_string($file_diff['file'])) {
        continue;
      }
      $diff = isset($file_diff['diff']) && is_string($file_diff['diff']) ? $file_diff['diff'] : '';
      $rules = array_values(array_filter((array) ($file_diff['applied_rectors'] ?? []), 'is_string'));
      $files[] = [
        'file' => $file_diff['file'],
        'rules' => $rules,
        'diff' => $diff,
        'blocks' => $this->changeBlocks($diff),
      ];
    }
    return $files;
  }

  /**
   * Maps a unified diff to the ranges of original lines it changes.
   *
   * A pure insertion is anchored on the next original line.
   *
   * @param string $diff
   *   The unified diff of one file.
   *
   * @return list<array{0: int, 1: int}>
   *   The [first, last] original line of every change block.
   */
  public function changeBlocks(string $diff): array {
    $old = 0;
    $current = NULL;
    $blocks = [];

    foreach (explode("\n", $diff) as $line) {
      if (preg_match('/^@@ -(\d+)(?:,\d+)? \+\d+(?:,\d+)? @@/', $line, $hunk)) {
        if ($current !== NULL) {
          $blocks[] = $current;
          $current = NULL;
        }
        $old = (int) $hunk[1];
        continue;
      }
      // The "--- Original" and "+++ New" headers come before any hunk.
      if ($old === 0) {
        continue;
      }
      $marker = $line[0] ?? ' ';
      if ($marker === '\\') {
        continue;
      }
      if ($marker === '-') {
        $current ??= [$old, $old];
        $current[1] = $old;
        $old++;
      }
      elseif ($marker === '+') {
        $current ??= [$old, $old];
      }
      else {
        if ($current !== NULL) {
          $blocks[] = $current;
          $current = NULL;
        }
        $old++;
      }
    }
    if ($current !== NULL) {
      $blocks[] = $current;
    }

    return $blocks;
  }

}
