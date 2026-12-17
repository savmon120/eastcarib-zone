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
 * Tests the props schema of the dropdown component.
 *
 * Validates against the component's JSON schema directly, like
 * ComponentValidator does. Drupal core before 11.5 implicitly added the
 * "object" type to every prop, which would hide schema errors here.
 */
#[Group('radix')]
final class DropdownComponentTest extends UnitTestCase {

  /**
   * Tests that the item shapes passed by the dropbutton template validate.
   *
   * @param array<string, mixed> $props
   *   The props passed to the component.
   */
  #[DataProvider('validPropsProvider')]
  public function testValidProps(array $props): void {
    $definition = Yaml::parseFile(dirname(__DIR__, 3) . '/components/dropdown/dropdown.component.yml');

    $value = Validator::arrayToObjectRecursive($props);
    $schema = Validator::arrayToObjectRecursive($definition['props']);
    $validator = new Validator();
    $validator->validate($value, $schema, Constraint::CHECK_MODE_TYPE_CAST);
    self::assertSame([], $validator->getErrors());
  }

  /**
   * Provides props as links--dropbutton.html.twig passes them.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The test cases.
   */
  public static function validPropsProvider(): array {
    return [
      // Dropbutton links are keyed by operation, and "links|slice(1)" keeps
      // these keys.
      'items keyed by operation' => [
        [
          'items' => [
            'edit' => ['title' => 'Edit'],
            'delete' => ['title' => 'Delete'],
          ],
        ],
      ],
      'items as a list' => [
        ['items' => [['title' => 'Edit']]],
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
