<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Inline audit-ignore markers found in a source file.
 *
 * Markers are written inside any comment (PHP, Twig or YAML):
 * - "audit-ignore: RULE_ID[, RULE_ID...] [-- reason]" applies to its own line
 *   and to the next one, so it can trail the code or precede it.
 * - "audit-ignore-next-line: ..." applies to the next line only.
 * - "audit-ignore-file: ..." applies to the whole file.
 *
 * A marker written on a line of a multi-line block comment (such as the last
 * line of a docblock) also applies to the line after the end of the comment,
 * so it can document the function declared right below.
 *
 * Rule IDs are the finding codes shown in the report, e.g. CACHE_MAX_AGE_ZERO.
 */
final class SuppressionMap {

  /**
   * Matches a marker, its rule IDs and its optional reason.
   *
   * A trailing comment terminator ("*\/" or "#}") is not part of the reason.
   */
  private const MARKER = '/audit-ignore(-next-line|-file)?\s*:\s*([A-Za-z0-9_]+(?:\s*,\s*[A-Za-z0-9_]+)*)(?:\s+--\s*(.*?))?\s*(?:\*\/|#\})?\s*$/';

  /**
   * Constructs a SuppressionMap.
   *
   * @param array<int, array<string, string>> $lines
   *   Reasons keyed by line number and rule ID.
   * @param array<string, string> $file
   *   Reasons keyed by rule ID, for markers that apply to the whole file.
   */
  private function __construct(
    private readonly array $lines,
    private readonly array $file,
  ) {}

  /**
   * Builds the map from the raw content of a file.
   *
   * @param string $content
   *   The file content, before any comment stripping.
   *
   * @return self
   *   The suppression map.
   */
  public static function fromContent(string $content): self {
    $lines = [];
    $file = [];
    if (!str_contains($content, 'audit-ignore')) {
      return new self($lines, $file);
    }

    $text_lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
    foreach ($text_lines as $index => $text) {
      if (preg_match(self::MARKER, $text, $matches) !== 1) {
        continue;
      }
      $line = $index + 1;
      $reason = trim($matches[3] ?? '');
      $ids = array_map('strtoupper', preg_split('/\s*,\s*/', $matches[2]) ?: []);
      $targets = match ($matches[1]) {
        '-file' => [],
        '-next-line' => [$line + 1],
        default => [$line, $line + 1],
      };
      if ($matches[1] !== '-file') {
        $comment_end = self::blockCommentEnd($text_lines, $index);
        if ($comment_end !== NULL) {
          $targets[] = $comment_end + 2;
        }
      }
      foreach ($ids as $id) {
        if ($matches[1] === '-file') {
          $file[$id] = $reason;
        }
        foreach ($targets as $target) {
          $lines[$target][$id] = $reason;
        }
      }
    }

    return new self($lines, $file);
  }

  /**
   * Finds the line where the block comment containing a line ends.
   *
   * Only comments whose lines start with "*" (docblocks) are followed.
   *
   * @param list<string> $text_lines
   *   The lines of the file.
   * @param int $index
   *   The 0-based index of the line with the marker.
   *
   * @return int|null
   *   The 0-based index of the line closing the comment, or NULL when the
   *   marker is not on a line of a block comment.
   */
  private static function blockCommentEnd(array $text_lines, int $index): ?int {
    for ($i = $index; isset($text_lines[$i]); $i++) {
      if (!str_starts_with(ltrim($text_lines[$i]), '*')) {
        return NULL;
      }
      if (str_contains($text_lines[$i], '*/')) {
        return $i;
      }
    }
    return NULL;
  }

  /**
   * Returns the reason a finding is acknowledged, if it is.
   *
   * @param int $line
   *   The 1-based line number of the finding.
   * @param string $code
   *   The finding code (rule ID).
   *
   * @return string|null
   *   The reason, an empty string for a marker without a reason, or NULL when
   *   the finding is not acknowledged.
   */
  public function reasonFor(int $line, string $code): ?string {
    $code = strtoupper($code);
    return $this->lines[$line][$code] ?? $this->file[$code] ?? NULL;
  }

}
