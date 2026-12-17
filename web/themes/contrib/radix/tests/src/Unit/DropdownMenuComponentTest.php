<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Unit;

use Drupal\Tests\UnitTestCase;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the props schema of the dropdown-menu component.
 *
 * Validates against the component's JSON schema directly, like
 * ComponentValidator does. Drupal core before 11.5 implicitly added the
 * "object" type to every prop, which would hide schema errors here.
 */
#[Group('radix')]
final class DropdownMenuComponentTest extends UnitTestCase {

  /**
   * Tests that the menu item shapes passed by radix:nav pass validation.
   *
   * @param array<string, mixed> $props
   *   The props passed to the component.
   */
  #[DataProvider('validPropsProvider')]
  public function testValidProps(array $props): void {
    $definition = Yaml::parseFile(dirname(__DIR__, 3) . '/components/dropdown-menu/dropdown-menu.component.yml');

    $value = Validator::arrayToObjectRecursive($props);
    $schema = Validator::arrayToObjectRecursive($definition['props']);
    $validator = new Validator();
    $validator->validate($value, $schema, Constraint::CHECK_MODE_TYPE_CAST);
    self::assertSame([], $validator->getErrors());
  }

  /**
   * Provides props as radix:nav passes them to the component.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The test cases.
   */
  public static function validPropsProvider(): array {
    return [
      // Core keys the children of a menu item ("below") by menu link ID.
      'items keyed by menu link ID' => [
        [
          'items' => [
            'menu_link_content:4c1e6b2a' => ['title' => 'First', 'below' => []],
            'standard.front_page' => ['title' => 'Second', 'below' => []],
          ],
        ],
      ],
      'items as a list' => [
        ['items' => [['title' => 'First']]],
      ],
      'empty items' => [
        ['items' => []],
      ],
      'no items' => [
        ['items' => NULL],
      ],
    ];
  }

}
