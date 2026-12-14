<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;

/**
 * Tests the procedural API for saving, loading and deleting field groups.
 *
 * @group field_group
 */
class FieldGroupApiTest extends FieldGroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field_group_kernel_test',
  ];

  /**
   * Tests saving and loading groups on existing displays.
   */
  public function testSaveAndLoad(): void {
    $group = $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_details',
      'label' => 'Details group',
      'weight' => 5,
      'children' => ['field_test_1', 'field_test_2'],
      'format_type' => 'details',
      'format_settings' => [
        'label' => 'Should not be stored',
        'open' => TRUE,
      ],
    ]);

    // The group is stored as third party setting on the display, without
    // the keys that are derived from the display itself.
    $display = EntityViewDisplay::load('entity_test.entity_test.default');
    $stored = $display->getThirdPartySetting('field_group', 'group_details');
    $this->assertSame(['field_test_1', 'field_test_2'], $stored['children']);
    $this->assertSame('Details group', $stored['label']);
    $this->assertSame('details', $stored['format_type']);
    $this->assertTrue($stored['format_settings']['open']);
    foreach (['group_name', 'entity_type', 'bundle', 'mode', 'context'] as $key) {
      $this->assertArrayNotHasKey($key, $stored);
    }
    $this->assertArrayNotHasKey('label', $stored['format_settings']);
    $this->assertContains('field_group', $display->getDependencies()['module']);

    // Loading the group adds the display information again.
    $loaded = field_group_load_field_group('group_details', 'entity_test', 'entity_test', 'view', 'default');
    $this->assertSame('group_details', $loaded->group_name);
    $this->assertSame('entity_test', $loaded->entity_type);
    $this->assertSame('entity_test', $loaded->bundle);
    $this->assertSame('view', $loaded->context);
    $this->assertSame('default', $loaded->mode);
    $this->assertSame($group->children, $loaded->children);

    $this->assertTrue(field_group_exists('group_details', 'entity_test', 'entity_test', 'view', 'default'));
    $this->assertFalse(field_group_exists('group_details', 'entity_test', 'entity_test', 'form', 'default'));
    $this->assertFalse(field_group_exists('group_missing', 'entity_test', 'entity_test', 'view', 'default'));
    $this->assertNull(field_group_load_field_group('group_missing', 'entity_test', 'entity_test', 'view', 'default'));

    // Updating the group overwrites the stored settings.
    $loaded->label = 'Changed label';
    $loaded->children = ['field_test_3'];
    field_group_group_save($loaded);
    $reloaded = field_group_load_field_group('group_details', 'entity_test', 'entity_test', 'view', 'default');
    $this->assertSame('Changed label', $reloaded->label);
    $this->assertSame(['field_test_3'], $reloaded->children);
    $this->assertCount(1, field_group_info_groups('entity_test', 'entity_test', 'view', 'default'));
  }

  /**
   * Tests that saving a group creates a missing display.
   */
  public function testSaveCreatesMissingDisplay(): void {
    $this->assertNull(EntityViewDisplay::load('entity_test.entity_test.full'));
    $this->assertNull(EntityFormDisplay::load('entity_test.entity_test.compact'));
    $this->assertSame([], field_group_info_groups('entity_test', 'entity_test', 'view', 'full'));
    $this->assertSame([], field_group_info_groups('entity_test', 'entity_test', 'form', 'compact'));

    $this->createGroup('entity_test', 'entity_test', 'view', 'full', [
      'group_name' => 'group_view',
      'label' => 'View group',
      'format_type' => 'fieldset',
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'compact', [
      'group_name' => 'group_form',
      'label' => 'Form group',
      'format_type' => 'fieldset',
    ]);

    $view_display = EntityViewDisplay::load('entity_test.entity_test.full');
    $this->assertNotNull($view_display);
    $this->assertTrue($view_display->status());
    $this->assertNotNull($view_display->getThirdPartySetting('field_group', 'group_view'));

    $form_display = EntityFormDisplay::load('entity_test.entity_test.compact');
    $this->assertNotNull($form_display);
    $this->assertTrue($form_display->status());
    $this->assertNotNull($form_display->getThirdPartySetting('field_group', 'group_form'));

    // Groups are stored per context and mode.
    $this->assertSame(['group_view'], array_keys(field_group_info_groups('entity_test', 'entity_test', 'view', 'full')));
    $this->assertSame(['group_form'], array_keys(field_group_info_groups('entity_test', 'entity_test', 'form', 'compact')));
    $this->assertSame([], field_group_info_groups('entity_test', 'entity_test', 'view', 'default'));
    $this->assertSame([], field_group_info_groups('entity_test', 'entity_test', 'form', 'default'));
  }

  /**
   * Tests saving a group on a display object that is passed in.
   */
  public function testSaveOnGivenDisplay(): void {
    $display = EntityViewDisplay::load('entity_test.entity_test.default');
    $group = (object) [
      'group_name' => 'group_given',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'context' => 'view',
      'children' => [],
      'parent_name' => '',
      'weight' => 0,
      'label' => 'Given display',
      'format_type' => 'html_element',
      'format_settings' => [],
      'region' => 'content',
    ];
    $returned = field_group_group_save($group, $display);
    $this->assertSame($display, $returned);
    $this->assertTrue(field_group_exists('group_given', 'entity_test', 'entity_test', 'view', 'default'));
  }

  /**
   * Tests deleting groups.
   */
  public function testDelete(): void {
    $first = $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_first',
      'label' => 'First',
      'format_type' => 'details',
    ]);
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_second',
      'label' => 'Second',
      'format_type' => 'details',
    ]);

    field_group_delete_field_group($first);

    $this->assertFalse(field_group_exists('group_first', 'entity_test', 'entity_test', 'form', 'default'));
    $this->assertTrue(field_group_exists('group_second', 'entity_test', 'entity_test', 'form', 'default'));
    $this->assertSame(['group_first'], $this->container->get('state')->get('field_group_kernel_test.deleted_groups'));

    // Deleting a group of a display that doesn't exist only invokes the hook.
    $missing = clone $first;
    $missing->mode = 'compact';
    field_group_delete_field_group($missing);
    $this->assertNull(EntityFormDisplay::load('entity_test.entity_test.compact'));
    $this->assertSame(['group_first', 'group_first'], $this->container->get('state')->get('field_group_kernel_test.deleted_groups'));
  }

  /**
   * Tests that groups are removed from the display with the module.
   */
  public function testUninstall(): void {
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_uninstall',
      'label' => 'Uninstall',
      'format_type' => 'fieldset',
    ]);
    $this->container->get('module_installer')->uninstall(['field_group']);

    $display = EntityViewDisplay::load('entity_test.entity_test.default');
    $this->assertSame([], $display->getThirdPartySettings('field_group'));
    $this->assertNotContains('field_group', $display->getDependencies()['module'] ?? []);
  }

  /**
   * Tests hook_field_info_max_weight().
   */
  public function testFieldInfoMaxWeight(): void {
    $this->assertNull(field_group_field_info_max_weight('entity_test', 'entity_test', 'view', 'default'));

    foreach (['group_a' => 3, 'group_b' => 12, 'group_c' => -4] as $name => $weight) {
      $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
        'group_name' => $name,
        'label' => $name,
        'weight' => $weight,
        'format_type' => 'fieldset',
      ]);
    }
    $this->assertSame(12, field_group_field_info_max_weight('entity_test', 'entity_test', 'view', 'default'));
    $this->assertNull(field_group_field_info_max_weight('entity_test', 'entity_test', 'form', 'default'));

    // The display picks up the group weight for new components.
    $display = EntityViewDisplay::load('entity_test.entity_test.default');
    $this->assertSame(12, $display->getHighestWeight());
  }

  /**
   * Tests attaching the group information to a build.
   */
  public function testAttachGroups(): void {
    $parent = $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_parent',
      'label' => 'Parent',
      'children' => ['group_child', 'field_test_1'],
      'format_type' => 'fieldset',
    ]);
    $this->createGroup('entity_test', 'entity_test', 'view', 'default', [
      'group_name' => 'group_child',
      'label' => 'Child',
      'parent' => $parent->group_name,
      'children' => ['field_test_2'],
      'format_type' => 'fieldset',
    ]);

    $build = [];
    field_group_attach_groups($build, [
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'display_context' => 'view',
      'mode' => 'default',
    ]);
    $this->assertSame(['group_parent', 'group_child'], array_keys($build['#fieldgroups']));
    $this->assertSame([
      'group_child' => 'group_parent',
      'field_test_1' => 'group_parent',
      'field_test_2' => 'group_child',
    ], $build['#group_children']);
    $this->assertSame('entity_test', $build['#entity_type']);

    // Builds with a custom mode, e.g. from Layout Builder, are not changed.
    $build = [];
    field_group_attach_groups($build, [
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'display_context' => 'view',
      'mode' => '_custom',
    ]);
    $this->assertSame([], $build);
  }

  /**
   * Tests the content element key and its alter hook.
   */
  public function testContentElementKey(): void {
    $this->assertSame('content', field_group_get_content_element_key());
    $this->assertSame('content', field_group_get_content_element_key('node'));
  }

  /**
   * Tests the integration with the conditional_fields module.
   */
  public function testConditionalFieldsHooks(): void {
    $this->createGroup('entity_test', 'entity_test', 'form', 'default', [
      'group_name' => 'group_conditional',
      'label' => 'Conditional',
      'children' => ['field_test_1', 'field_test_2'],
      'format_type' => 'fieldset',
    ]);
    // Groups on other modes are ignored.
    $this->createGroup('entity_test', 'entity_test', 'form', 'compact', [
      'group_name' => 'group_other_mode',
      'label' => 'Other mode',
      'format_type' => 'fieldset',
    ]);

    $this->assertSame(['group_conditional' => 'Conditional'], field_group_conditional_fields('entity_test', 'entity_test'));
    $this->assertSame(['group_conditional' => ['field_test_1', 'field_test_2']], field_group_conditional_fields_children('entity_test', 'entity_test'));
  }

  /**
   * Tests the settings key used for the JavaScript settings.
   */
  public function testSettingsKey(): void {
    $group = (object) ['format_type' => 'tabs', 'format_settings' => ['direction' => 'horizontal']];
    $this->assertSame('tabshorizontal', field_group_get_settings_key($group));
    $group = (object) ['format_type' => 'details', 'format_settings' => []];
    $this->assertSame('details', field_group_get_settings_key($group));
  }

}
