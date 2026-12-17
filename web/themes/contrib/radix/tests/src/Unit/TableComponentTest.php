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
 * Tests the props schema of the table component.
 *
 * Validates against the component's JSON schema directly, like
 * ComponentValidator does. Drupal core before 11.5 implicitly added the
 * "object" type to every prop, which would hide schema errors here.
 */
#[Group('radix')]
final class TableComponentTest extends UnitTestCase {

  /**
   * Tests that the header shapes provided by core pass validation.
   *
   * @param array<string, mixed> $props
   *   The props passed to the component.
   */
  #[DataProvider('validPropsProvider')]
  public function testValidProps(array $props): void {
    $definition = Yaml::parseFile(dirname(__DIR__, 3) . '/components/table/table.component.yml');

    $value = Validator::arrayToObjectRecursive($props);
    $schema = Validator::arrayToObjectRecursive($definition['props']);
    $validator = new Validator();
    $validator->validate($value, $schema, Constraint::CHECK_MODE_TYPE_CAST);
    self::assertSame([], $validator->getErrors());
  }

  /**
   * Provides props as template_preprocess_table() passes them.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The test cases.
   */
  public static function validPropsProvider(): array {
    return [
      // template_preprocess_table() keeps the keys of the header, e.g. of
      // sortable tables.
      'header keyed by column' => [
        [
          'header' => [
            'name' => ['content' => 'Name', 'tag' => 'th'],
            'value' => ['content' => 'Value', 'tag' => 'th'],
          ],
        ],
      ],
      'header as a list' => [
        ['header' => [['content' => 'Name', 'tag' => 'th']]],
      ],
      'empty header' => [
        ['header' => []],
      ],
      'no header' => [
        ['header' => NULL],
      ],
    ];
  }

}
