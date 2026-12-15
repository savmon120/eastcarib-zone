<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Builds the code excerpt shown around a finding, from an array of lines.
 */
trait CodeContextTrait {

  /**
   * Extracts code context around a specific line.
   *
   * @param array<int, string> $lines
   *   Array of all lines in the file.
   * @param int $target_line
   *   The line number with the issue (1-indexed).
   * @param int $context_lines
   *   Number of lines to show before and after.
   *
   * @return array{lines: list<array{number: int, content: string, is_highlight: bool}>, highlight_line: int}
   *   Array with 'lines' containing line data and 'highlight_line' with target.
   */
  protected function extractCodeContext(array $lines, int $target_line, int $context_lines = 2): array {
    $total_lines = count($lines);
    $target_index = $target_line - 1;

    // Calculate start and end indices.
    $start_index = max(0, $target_index - $context_lines);
    $end_index = min($total_lines - 1, $target_index + $context_lines);

    $context = [
      'lines' => [],
      'highlight_line' => $target_line,
    ];

    for ($i = $start_index; $i <= $end_index; $i++) {
      $line_number = $i + 1;
      $context['lines'][] = [
        'number' => $line_number,
        'content' => $lines[$i] ?? '',
        'is_highlight' => ($line_number === $target_line),
      ];
    }

    return $context;
  }

}
