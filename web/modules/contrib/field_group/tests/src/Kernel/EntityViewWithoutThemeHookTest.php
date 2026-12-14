<?php

namespace Drupal\Tests\field_group\Kernel;

/**
 * Tests field groups on entity types without a theme hook.
 *
 * Without a theme hook, there is no preprocess function to build the groups
 * in, so they are built when the entity view is altered.
 *
 * @group field_group
 */
class EntityViewWithoutThemeHookTest extends FieldGroupKernelTestBase {

  /**
   * Tests that fields are nested in their groups.
   */
  public function testGroupsAreRendered(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_outer',
      'label' => 'Outer',
      'children' => ['group_inner', 'field_test_1'],
      'format_type' => 'details',
      'format_settings' => ['id' => 'outer', 'open' => TRUE],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_inner',
      'label' => 'Inner',
      'parent' => 'group_outer',
      'children' => ['field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'inner'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_empty',
      'label' => 'Empty',
      'children' => ['field_test_3'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'empty'],
    ]);
    $output = $this->renderEntity($this->createTestEntity(['field_test_3' => NULL]));

    $this->assertStringNotContainsString('<article class="entity-test">', $output);
    $outer = $this->cssSelect('details#outer');
    $this->assertCount(1, $outer);
    $this->assertStringContainsString('field_test_1 value', $outer[0]->asXML());
    $inner = $this->cssSelect('details#outer div.inner');
    $this->assertCount(1, $inner);
    $this->assertStringContainsString('field_test_2 value', $inner[0]->asXML());
    $this->assertCount(0, $this->cssSelect('.empty'));
    // Each field is only rendered once.
    $this->assertSame(1, substr_count($output, 'field_test_1 value'));
    $this->assertSame(1, substr_count($output, 'field_test_2 value'));
  }

}
