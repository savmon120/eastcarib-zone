<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;

/**
 * Tests rendering field groups on displays with a field layout.
 *
 * The test module provides a theme hook for the test entities, so the groups
 * are built in the preprocess function.
 *
 * @group field_group
 */
class FieldLayoutRenderTest extends FieldGroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The field_layout module was removed from Drupal core 12.
    if (!$this->container->get('extension.list.module')->exists('field_layout')) {
      $this->markTestSkipped('The field_layout module is not available.');
    }
    $this->enableModules(['layout_discovery', 'field_layout', 'field_group_kernel_test']);

    // Use a layout with several regions.
    $display = EntityViewDisplay::load('entity_test.entity_test.default');
    $display->setThirdPartySetting('field_layout', 'id', 'layout_twocol');
    $display->setThirdPartySetting('field_layout', 'settings', ['label' => '']);
    foreach (['field_test_1' => 'first', 'field_test_2' => 'first', 'field_test_3' => 'second'] as $field_name => $region) {
      $component = $display->getComponent($field_name);
      $component['region'] = $region;
      $display->setComponent($field_name, $component);
    }
    $display->save();

    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_outer',
      'label' => 'Outer',
      'region' => 'first',
      'children' => ['field_test_1', 'group_inner'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'outer'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_inner',
      'label' => 'Inner',
      'region' => 'first',
      'parent' => 'group_outer',
      'children' => ['field_test_2'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'inner'],
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_second',
      'label' => 'Second',
      'region' => 'second',
      'children' => ['field_test_3'],
      'format_type' => 'html_element',
      'format_settings' => ['classes' => 'second'],
    ]);
  }

  /**
   * Asserts that the groups are rendered in their regions.
   *
   * @param string $output
   *   The rendered entity.
   */
  protected function assertGroupsInRegions(string $output): void {
    $outer = $this->cssSelect('.layout__region--first > div.outer');
    $this->assertCount(1, $outer);
    $this->assertStringContainsString('field_test_1 value', $outer[0]->asXML());
    $inner = $this->cssSelect('.layout__region--first > div.outer > div.inner');
    $this->assertCount(1, $inner);
    $this->assertStringContainsString('field_test_2 value', $inner[0]->asXML());
    $second = $this->cssSelect('.layout__region--second > div.second');
    $this->assertCount(1, $second);
    $this->assertStringContainsString('field_test_3 value', $second[0]->asXML());

    // Each field is only rendered once.
    foreach ($this->fieldNames as $field_name) {
      $this->assertSame(1, substr_count($output, $field_name . ' value'), "$field_name is rendered once.");
    }
  }

  /**
   * Tests that the groups are rendered in the regions of the layout.
   */
  public function testGroupsInRegions(): void {
    $output = $this->renderEntity($this->createTestEntity());
    $this->assertStringContainsString('<article class="entity-test">', $output);
    $this->assertGroupsInRegions($output);
  }

}
