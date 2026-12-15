<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\StaticAnalysis;

use Drupal\Tests\UnitTestCase;
use Drupal\audit\StaticAnalysis\SuppressionMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the inline audit-ignore marker parser.
 *
 * @group audit
 */
#[CoversClass(SuppressionMap::class)]
#[Group('audit')]
class SuppressionMapTest extends UnitTestCase {

  /**
   * Tests that a file without markers acknowledges nothing.
   */
  public function testNoMarkers(): void {
    $map = SuppressionMap::fromContent("<?php\n\$build['#cache'] = ['max-age' => 0];\n");
    $this->assertNull($map->reasonFor(2, 'CACHE_MAX_AGE_ZERO'));
  }

  /**
   * Tests a marker trailing the code on the same line.
   */
  public function testSameLineMarker(): void {
    $map = SuppressionMap::fromContent("<?php\n\$x = \\Drupal::database(); // audit-ignore: DIRECT_DB_CONNECTION -- batch callback\n");
    $this->assertSame('batch callback', $map->reasonFor(2, 'DIRECT_DB_CONNECTION'));
  }

  /**
   * Tests a marker on the line before the code.
   */
  public function testPreviousLineMarker(): void {
    $content = "<?php\n// audit-ignore: CACHE_MAX_AGE_ZERO -- admin report, no cache tags.\n'#cache' => ['max-age' => 0],\n\$other = 1;\n";
    $map = SuppressionMap::fromContent($content);
    $this->assertSame('admin report, no cache tags.', $map->reasonFor(3, 'CACHE_MAX_AGE_ZERO'));
    $this->assertNull($map->reasonFor(4, 'CACHE_MAX_AGE_ZERO'));
  }

  /**
   * Tests that audit-ignore-next-line only applies to the next line.
   */
  public function testNextLineMarker(): void {
    $map = SuppressionMap::fromContent("<?php\n// audit-ignore-next-line: SAVE_IN_LOOP\n\$config->save();\n");
    $this->assertNull($map->reasonFor(2, 'SAVE_IN_LOOP'));
    $this->assertSame('', $map->reasonFor(3, 'SAVE_IN_LOOP'));
  }

  /**
   * Tests a marker on the last line of a docblock.
   */
  public function testDocblockMarker(): void {
    $content = "<?php\n/**\n * Builds it.\n *\n * audit-ignore-next-line: LOW_MI -- section content, no logic\n */\npublic function build() {\n}\n";
    $map = SuppressionMap::fromContent($content);
    $this->assertSame('section content, no logic', $map->reasonFor(7, 'LOW_MI'));
    $this->assertNull($map->reasonFor(8, 'LOW_MI'));
    $this->assertNull($map->reasonFor(1, 'LOW_MI'));
  }

  /**
   * Tests that a marker after code starting with "*" is not a docblock one.
   */
  public function testMarkerOutsideDocblock(): void {
    $content = "<?php\n\$a = 1\n  * 2; // audit-ignore-next-line: LOW_MI\n\$b = 1;\n/* x */\n\$c = 2;\n";
    $map = SuppressionMap::fromContent($content);
    $this->assertSame('', $map->reasonFor(4, 'LOW_MI'));
    $this->assertNull($map->reasonFor(6, 'LOW_MI'));
  }

  /**
   * Tests a file-level marker.
   */
  public function testFileMarker(): void {
    $map = SuppressionMap::fromContent("<?php\n/* audit-ignore-file: LOAD_MULTIPLE_ALL -- config entities */\n\n\n\$storage->loadMultiple();\n");
    $this->assertSame('config entities', $map->reasonFor(5, 'LOAD_MULTIPLE_ALL'));
    $this->assertSame('config entities', $map->reasonFor(500, 'LOAD_MULTIPLE_ALL'));
    $this->assertNull($map->reasonFor(5, 'SAVE_IN_LOOP'));
  }

  /**
   * Tests several rule IDs in one marker, matched case-insensitively.
   */
  public function testMultipleIds(): void {
    $map = SuppressionMap::fromContent("<?php\n// audit-ignore: t_function_xss, Render_Array_Markup_Xss -- trusted labels\n");
    $this->assertSame('trusted labels', $map->reasonFor(2, 'T_FUNCTION_XSS'));
    $this->assertSame('trusted labels', $map->reasonFor(3, 'render_array_markup_xss'));
    $this->assertNull($map->reasonFor(2, 'CONCATENATED_QUERY'));
  }

  /**
   * Tests Twig comments, whose terminator is not part of the reason.
   */
  public function testTwigMarker(): void {
    $map = SuppressionMap::fromContent("{# audit-ignore: TWIG_DEBUG_KINT -- documentation example #}\n{{ kint() }}\n{# audit-ignore: TWIG_DEBUG_DUMP #}\n");
    $this->assertSame('documentation example', $map->reasonFor(2, 'TWIG_DEBUG_KINT'));
    $this->assertSame('', $map->reasonFor(3, 'TWIG_DEBUG_DUMP'));
  }

}
