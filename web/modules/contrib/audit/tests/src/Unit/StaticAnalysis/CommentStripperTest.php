<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\StaticAnalysis;

use Drupal\Tests\UnitTestCase;
use Drupal\audit\StaticAnalysis\CommentStripper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the comment stripper used by the static scanners.
 *
 * @group audit
 */
#[CoversClass(CommentStripper::class)]
#[Group('audit')]
class CommentStripperTest extends UnitTestCase {

  /**
   * Tests that every kind of PHP comment is blanked.
   */
  public function testPhpComments(): void {
    $content = "<?php\n/**\n * Docblock with dpm().\n */\n// var_dump(\$a);\n# print_r(\$b);\n/* kint(\$c); */\n\$d = 1;\n";
    $stripped = CommentStripper::php($content);
    foreach (['dpm', 'var_dump', 'print_r', 'kint'] as $call) {
      $this->assertStringNotContainsString($call, $stripped);
    }
    $this->assertStringContainsString('$d = 1;', $stripped);
  }

  /**
   * Tests that strings and attributes that look like comments are kept.
   */
  public function testPhpStringsAndAttributesAreKept(): void {
    $content = "<?php\n#[Block(id: 'x')]\n\$u = 'https://example.com'; \$n = \$storage->load(\$id);\n\$build['#cache'] = ['max-age' => 0];\n\$g = '/*.php';\n";
    $this->assertSame($content, CommentStripper::php($content));
  }

  /**
   * Tests that offsets and line numbers are preserved.
   */
  public function testPhpKeepsLengthAndNewlines(): void {
    $content = "<?php\n/* a\n b */ \$x = 1; // tail\n\$y = 2;\n";
    $stripped = CommentStripper::php($content);
    $this->assertSame(strlen($content), strlen($stripped));
    $this->assertSame(substr_count($content, "\n"), substr_count($stripped, "\n"));
    $this->assertSame(strpos($content, '$y'), strpos($stripped, '$y'));
  }

  /**
   * Tests that a snippet without an open tag is still treated as PHP.
   */
  public function testPhpSnippetWithoutOpenTag(): void {
    $this->assertSame("\$a = 1;           ", CommentStripper::php("\$a = 1; // dpm(\$a)"));
  }

  /**
   * Tests that Twig comments are blanked and the rest is kept.
   */
  public function testTwigComments(): void {
    $content = "<div>{# {{ kint(content) }} #}\n{#\n  {{ dump(node) }}\n#}\n{{ dump(real) }} <a href=\"https://example.com\">x</a></div>\n";
    $stripped = CommentStripper::twig($content);
    $this->assertStringNotContainsString('kint', $stripped);
    $this->assertStringNotContainsString('dump(node)', $stripped);
    $this->assertStringContainsString('{{ dump(real) }} <a href="https://example.com">', $stripped);
    $this->assertSame(strlen($content), strlen($stripped));
    $this->assertSame(substr_count($content, "\n"), substr_count($stripped, "\n"));
  }

}
