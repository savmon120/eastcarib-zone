<?php

namespace Drupal\Tests\field_group\Functional;

use Drupal\Core\Entity\Entity\EntityFormMode;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Tests\BrowserTestBase;

/**
 * Tests for managing display of entities.
 *
 * @group field_group
 */
class ManageDisplayTest extends BrowserTestBase {

  use FieldGroupTestTrait;
  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'field_ui', 'field_group'];

  /**
   * Content type id.
   *
   * @var string
   */
  protected $type;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    // Create test user.
    $admin_user = $this->drupalCreateUser([
      'access content',
      'administer content types',
      'administer node fields',
      'administer node form display',
      'administer node display',
      'bypass node access',
    ]);
    $this->drupalLogin($admin_user);

    // Create content type, with underscores.
    $type_name = 'll4ma_test';
    $type = $this->drupalCreateContentType([
      'name' => $type_name,
      'type' => $type_name,
    ]);
    $this->type = $type->id();

  }

  /**
   * Test the creation a group on the article content type.
   */
  public function testCreateGroup() {
    // Create random group name.
    $group_label = $this->randomString(8);
    $group_name_input = mb_strtolower($this->randomMachineName());
    $group_name = 'group_' . $group_name_input;
    $group_formatter = 'details';

    // Setup new group.
    $group = [
      'group_formatter' => $group_formatter,
      'label' => $group_label,
    ];

    $add_form_display = 'admin/structure/types/manage/' . $this->type . '/form-display/add-group';
    $this->drupalGet($add_form_display);
    $this->submitForm($group, 'Save and continue');
    $this->assertSession()->pageTextContains('Machine-readable name field is required.');

    // Add required field to form.
    $group['group_name'] = $group_name_input;

    // Add new group on the 'Manage form display' page.
    $this->drupalGet($add_form_display);
    $this->submitForm($group, 'Save and continue');
    $this->submitForm([], 'Create group');

    $this->assertSession()->responseContains($this->t('New group %label successfully created.', ['%label' => $group_label]));

    // Test if group is in the $groups array.
    $groupEntity = field_group_load_field_group($group_name, 'node', $this->type, 'form', 'default');
    $this->assertNotNull($groupEntity, 'Group entity was loaded');

    // Test if region key is set.
    $this->assertEquals('hidden', $groupEntity->region);

    // Add new group on the 'Manage display' page.
    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/display/add-group');
    $this->submitForm($group, 'Save and continue');
    $this->submitForm([], 'Create group');

    $this->assertSession()->responseContains($this->t('New group %label successfully created.', ['%label' => $group_label]));

    // Test if group is in the $groups array.
    $loaded_group = field_group_load_field_group($group_name, 'node', $this->type, 'view', 'default');
    $this->assertNotNull($loaded_group, 'Group was loaded');
  }

  /**
   * Test creating a group on a non-default form mode and view mode.
   */
  public function testCreateGroupOnNonDefaultMode() {
    $display_repository = \Drupal::service('entity_display.repository');

    // Create a custom form mode and enable it for the bundle.
    EntityFormMode::create([
      'id' => 'node.beta',
      'targetEntityType' => 'node',
      'label' => 'Beta',
    ])->save();
    $display_repository->getFormDisplay('node', $this->type, 'beta')->save();

    // Create a custom view mode and enable it for the bundle.
    EntityViewMode::create([
      'id' => 'node.gamma',
      'targetEntityType' => 'node',
      'label' => 'Gamma',
    ])->save();
    $display_repository->getViewDisplay('node', $this->type, 'gamma')->save();

    $group = [
      'group_formatter' => 'details',
      'label' => $this->randomString(8),
      'group_name' => mb_strtolower($this->randomMachineName()),
    ];
    $group_name = 'group_' . $group['group_name'];

    // Add a group on the custom form mode.
    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display/beta/add-group');
    $this->submitForm($group, 'Save and continue');
    $this->submitForm([], 'Create group');

    // The group must exist on the form mode it was created on, not on the
    // default form mode.
    $loaded_group = field_group_load_field_group($group_name, 'node', $this->type, 'form', 'beta');
    $this->assertNotNull($loaded_group, 'Group was created on the current form mode');
    $loaded_group = field_group_load_field_group($group_name, 'node', $this->type, 'form', 'default');
    $this->assertNull($loaded_group, 'Group was not added to the default form mode');

    // Add a group on the custom view mode.
    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/display/gamma/add-group');
    $this->submitForm($group, 'Save and continue');
    $this->submitForm([], 'Create group');

    // The group must exist on the view mode it was created on, not on the
    // default view mode.
    $loaded_group = field_group_load_field_group($group_name, 'node', $this->type, 'view', 'gamma');
    $this->assertNotNull($loaded_group, 'Group was created on the current view mode');
    $loaded_group = field_group_load_field_group($group_name, 'node', $this->type, 'view', 'default');
    $this->assertNull($loaded_group, 'Group was not added to the default view mode');
  }

  /**
   * Delete a group.
   */
  public function testDeleteGroup() {
    $data = [
      'format_type' => 'fieldset',
      'label' => 'testing',
    ];

    $group = $this->createGroup('node', $this->type, 'form', 'default', $data);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display/' . $group->group_name . '/delete');
    $this->submitForm([], 'Delete');
    $this->assertSession()->responseContains($this->t('The group %label has been deleted from the %type content type.', [
      '%label' => $group->label,
      '%type' => $this->type,
    ]));

    // Test that group is not in the $groups array.
    \Drupal::entityTypeManager()
      ->getStorage('entity_form_display')
      ->resetCache();
    $loaded_group = field_group_load_field_group($group->group_name, 'node', $this->type, 'form', 'default');
    $this->assertNull($loaded_group, 'Group not found after deleting');

    $group = $this->createGroup('node', $this->type, 'view', 'default', $data);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/display/' . $group->group_name . '/delete');
    $this->submitForm([], 'Delete');
    $this->assertSession()->responseContains($this->t('The group %label has been deleted from the %type content type.', [
      '%label' => $group->label,
      '%type' => $this->type,
    ]));

    // Test that group is not in the $groups array.
    \Drupal::entityTypeManager()
      ->getStorage('entity_view_display')
      ->resetCache();
    $loaded_group = field_group_load_field_group($group->group_name, 'node', $this->type, 'view', 'default');
    $this->assertNull($loaded_group, 'Group not found after deleting');
  }

  /**
   * Nest a field underneath a group.
   */
  public function testNestField() {
    $data = [
      'format_type' => 'fieldset',
    ];

    $group = $this->createGroup('node', $this->type, 'form', 'default', $data);

    $edit = [
      'fields[body][parent]' => $group->group_name,
    ];
    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display');
    $this->submitForm($edit, 'Save');
    $this->assertSession()->responseContains('Your settings have been saved.');

    $group = field_group_load_field_group($group->group_name, 'node', $this->type, 'form', 'default');
    $this->assertTrue(in_array('body', $group->children), $this->t('Body is a child of %group', ['%group' => $group->group_name]));
  }

  /**
   * Changing a group's format drops settings only the old format has.
   *
   * Tabs have a direction and a width breakpoint, a single tab has neither,
   * and its config schema does not allow them. Switching from one to the
   * other must not carry them over, or the display no longer matches its
   * schema.
   */
  public function testChangeFormatTypeDropsStaleSettings() {
    $group = $this->createGroup('node', $this->type, 'form', 'default', [
      'format_type' => 'tabs',
      'format_settings' => [
        'direction' => 'horizontal',
        'width_breakpoint' => 800,
        'classes' => 'kept-class',
      ],
    ]);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display');
    $this->submitForm([
      'fields[' . $group->group_name . '][format][type]' => 'tab',
    ], 'Save');
    $this->assertSession()->responseContains('Your settings have been saved.');

    \Drupal::cache()->invalidate('field_groups');
    $group = field_group_load_field_group($group->group_name, 'node', $this->type, 'form', 'default');
    $this->assertSame('tab', $group->format_type);
    $this->assertArrayNotHasKey('direction', $group->format_settings);
    $this->assertArrayNotHasKey('width_breakpoint', $group->format_settings);
    // Settings both formats share are kept, and the new format's own
    // settings get their defaults.
    $this->assertSame('kept-class', $group->format_settings['classes']);
    $this->assertSame('closed', $group->format_settings['formatter']);

    // The same for the case reported in #3173867: an HTML element changed to
    // details must not keep "element", "effect" and "speed".
    $group = $this->createGroup('node', $this->type, 'form', 'default', [
      'format_type' => 'html_element',
    ]);
    $this->assertArrayHasKey('effect', $group->format_settings);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display');
    $this->submitForm([
      'fields[' . $group->group_name . '][format][type]' => 'details',
    ], 'Save');
    $this->assertSession()->responseContains('Your settings have been saved.');

    \Drupal::cache()->invalidate('field_groups');
    $group = field_group_load_field_group($group->group_name, 'node', $this->type, 'form', 'default');
    $this->assertSame('details', $group->format_type);
    $this->assertArrayNotHasKey('element', $group->format_settings);
    $this->assertArrayNotHasKey('effect', $group->format_settings);
    $this->assertArrayNotHasKey('speed', $group->format_settings);
    $this->assertArrayHasKey('open', $group->format_settings);
  }

}
