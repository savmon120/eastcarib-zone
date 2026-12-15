<?php

declare(strict_types=1);

namespace Drupal\audit\StaticAnalysis;

/**
 * Blanks out comments so static scanners ignore code that is commented out.
 *
 * Comments are replaced with spaces rather than removed, and newlines are
 * kept, so offsets and line numbers match the original content.
 */
final class CommentStripper {

  /**
   * Blanks the comments of PHP code.
   *
   * Uses the PHP tokenizer, so "//", "#", "/* *\/" and docblock comments are
   * blanked while strings (e.g. 'https://example.com' or '#cache') and PHP 8
   * attributes (#[...]) are left untouched.
   *
   * @param string $content
   *   The PHP file content.
   *
   * @return string
   *   The content with its comments blanked out.
   */
  public static function php(string $content): string {
    // Snippets without an open tag would be tokenized as inline HTML.
    $open_tag = str_contains($content, '<?') ? '' : '<?php ';
    $result = '';
    foreach (token_get_all($open_tag . $content) as $token) {
      if (!is_array($token)) {
        $result .= $token;
        continue;
      }
      $result .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], TRUE) ? self::blank($token[1]) : $token[1];
    }
    return substr($result, strlen($open_tag));
  }

  /**
   * Blanks the {# ... #} comments of a Twig template.
   *
   * @param string $content
   *   The Twig template content.
   *
   * @return string
   *   The content with its comments blanked out.
   */
  public static function twig(string $content): string {
    return preg_replace_callback(
      '/\{#.*?#\}/s',
      static fn(array $matches): string => self::blank($matches[0]),
      $content,
    ) ?? $content;
  }

  /**
   * Replaces every character except newlines with a space.
   *
   * @param string $text
   *   The text to blank.
   *
   * @return string
   *   The blanked text, with the same length and newlines.
   */
  private static function blank(string $text): string {
    return (string) preg_replace('/[^\n]/', ' ', $text);
  }

}
