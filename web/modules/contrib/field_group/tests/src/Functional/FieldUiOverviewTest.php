<?php

namespace Drupal\Tests\field_group\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Tests arranging field groups on the "Manage display" screens.
 *
 * Moving rows with drag and drop sets the parent, weight and region values of
 * the rows, so these values are submitted directly here.
 *
 * @group field_group
 */
class FieldUiOverviewTest extends BrowserTestBase {

  use FieldGroupTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'field_ui', 'field_group'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The content type ID.
   *
   * @var string
   */
  protected string $type = 'fg_test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalCreateContentType(['type' => $this->type, 'name' => 'Field group test']);
    $this->drupalLogin($this->drupalCreateUser([
      'administer content types',
      'administer node fields',
      'administer node form display',
      'administer node display',
    ]));
  }

  /**
   * Loads a group with fresh data from the storage.
   *
   * @param string $group_name
   *   The group name.
   * @param string $context
   *   The context, "form" or "view".
   *
   * @return object|null
   *   The group, or NULL if it doesn't exist.
   */
  protected function loadGroup(string $group_name, string $context = 'form'): ?object {
    $storage = $context === 'form' ? 'entity_form_display' : 'entity_view_display';
    $this->container->get('config.factory')->reset();
    \Drupal::entityTypeManager()->getStorage($storage)->resetCache();
    return field_group_load_field_group($group_name, 'node', $this->type, $context, 'default');
  }

  /**
   * Tests moving fields and groups into and out of groups.
   */
  public function testNestAndUnnest(): void {
    $this->createGroup('node', $this->type, 'form', 'default', [
      'group_name' => 'group_outer',
      'label' => 'Outer',
      'format_type' => 'fieldset',
    ]);
    $this->createGroup('node', $this->type, 'form', 'default', [
      'group_name' => 'group_inner',
      'label' => 'Inner',
      'format_type' => 'details',
    ]);
    $path = 'admin/structure/types/manage/' . $this->type . '/form-display';

    // Move a field and a group into the outer group, and a field into the
    // inner group.
    $this->drupalGet($path);
    $this->submitForm([
      'fields[group_inner][parent]' => 'group_outer',
      'fields[group_inner][weight]' => 3,
      'fields[title][parent]' => 'group_outer',
      'fields[body][parent]' => 'group_inner',
      'fields[group_outer][weight]' => 7,
    ], 'Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');

    $outer = $this->loadGroup('group_outer');
    $inner = $this->loadGroup('group_inner');
    $this->assertEqualsCanonicalizing(['group_inner', 'title'], $outer->children);
    $this->assertSame('', $outer->parent_name);
    $this->assertEquals(7, $outer->weight);
    $this->assertSame(['body'], $inner->children);
    $this->assertSame('group_outer', $inner->parent_name);
    $this->assertEquals(3, $inner->weight);

    // The form shows the saved parents.
    $this->drupalGet($path);
    $this->assertTrue($this->assertSession()->optionExists('fields[group_inner][parent]', 'group_outer')->isSelected());
    $this->assertTrue($this->assertSession()->optionExists('fields[title][parent]', 'group_outer')->isSelected());
    $this->assertTrue($this->assertSession()->optionExists('fields[body][parent]', 'group_inner')->isSelected());
    // A group cannot be its own parent.
    $this->assertSession()->optionNotExists('fields[group_outer][parent]', 'group_outer');

    // Move everything back to the top level.
    $this->submitForm([
      'fields[group_inner][parent]' => '',
      'fields[title][parent]' => '',
      'fields[body][parent]' => '',
    ], 'Save');

    $outer = $this->loadGroup('group_outer');
    $inner = $this->loadGroup('group_inner');
    $this->assertSame([], $outer->children);
    $this->assertSame([], $inner->children);
    $this->assertSame('', $inner->parent_name);
  }

  /**
   * Tests moving a group to the disabled region and back.
   */
  public function testDisableAndEnableGroup(): void {
    $this->createGroup('node', $this->type, 'view', 'default', [
      'group_name' => 'group_toggle',
      'label' => 'Toggle',
      'format_type' => 'fieldset',
      'children' => ['body'],
    ]);
    $path = 'admin/structure/types/manage/' . $this->type . '/display/default';

    $this->drupalGet($path);
    $this->submitForm(['fields[group_toggle][region]' => 'hidden'], 'Save');
    $group = $this->loadGroup('group_toggle', 'view');
    $this->assertSame('hidden', $group->region);
    $this->assertSame(['body'], $group->children);

    $this->drupalGet($path);
    $this->assertTrue($this->assertSession()->optionExists('fields[group_toggle][region]', 'hidden')->isSelected());
    $this->submitForm(['fields[group_toggle][region]' => 'content'], 'Save');
    $group = $this->loadGroup('group_toggle', 'view');
    $this->assertSame('content', $group->region);
    $this->assertSame(['body'], $group->children);
  }

  /**
   * Tests changing the format type of a group.
   */
  public function testChangeFormatType(): void {
    $this->createGroup('node', $this->type, 'form', 'default', [
      'group_name' => 'group_format',
      'label' => 'Format',
      'format_type' => 'fieldset',
      'format_settings' => ['classes' => 'kept-class'],
    ]);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display');
    $this->submitForm(['fields[group_format][format][type]' => 'details'], 'Save');

    $group = $this->loadGroup('group_format');
    $this->assertSame('details', $group->format_type);
    $this->assertSame('kept-class', $group->format_settings['classes']);
    // The default settings of the new format are added.
    $this->assertArrayHasKey('open', $group->format_settings);
  }

  /**
   * Tests editing the settings of a group.
   */
  public function testEditSettings(): void {
    $this->createGroup('node', $this->type, 'view', 'default', [
      'group_name' => 'group_settings',
      'label' => 'Settings',
      'format_type' => 'html_element',
    ]);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/display/default');
    $this->submitForm([], 'group_settings_group_settings_edit');
    $prefix = 'fields[group_settings][settings_edit_form][settings]';
    $this->assertSession()->fieldValueEquals($prefix . '[element]', 'div');

    // Invalid IDs and classes are rejected.
    $this->submitForm([
      $prefix . '[id]' => 'invalid id',
      $prefix . '[classes]' => 'invalid"class',
    ], 'Update');
    $this->assertSession()->pageTextContains('The id must include only letters, numbers, underscores and dashes.');
    $this->assertSession()->pageTextContains('The css class must include only letters, numbers, underscores and dashes.');

    // Invalid tag names are rejected.
    $this->submitForm([
      $prefix . '[element]' => 'div class',
      $prefix . '[label_element]' => 'h2>',
    ], 'Update');
    $this->assertSession()->pageTextContains('Element must be a valid HTML element name, e.g. div or h3.');
    $this->assertSession()->pageTextContains('Label element must be a valid HTML element name, e.g. div or h3.');

    $this->submitForm([
      $prefix . '[label]' => 'Changed label',
      $prefix . '[element]' => 'section',
      $prefix . '[label_element]' => 'h3',
      $prefix . '[id]' => 'valid-id',
      $prefix . '[classes]' => 'class-one class-two',
    ], 'Update');
    // The summary shows the new settings before they are saved.
    $this->assertSession()->pageTextContains('Element: section');
    $this->assertSession()->pageTextContains('Extra CSS classes: class-one class-two');
    $this->assertSame('div', $this->loadGroup('group_settings', 'view')->format_settings['element']);

    $this->submitForm([], 'Save');
    $group = $this->loadGroup('group_settings', 'view');
    $this->assertSame('Changed label', $group->label);
    $this->assertSame('section', $group->format_settings['element']);
    $this->assertSame('valid-id', $group->format_settings['id']);
    $this->assertSame('class-one class-two', $group->format_settings['classes']);
    $this->assertArrayNotHasKey('label', $group->format_settings);
  }

  /**
   * Tests the warning for tabs without a tabs parent.
   */
  public function testTabParentWarning(): void {
    $this->createGroup('node', $this->type, 'view', 'default', [
      'group_name' => 'group_tab',
      'label' => 'Tab',
      'format_type' => 'tab',
    ]);
    $path = 'admin/structure/types/manage/' . $this->type . '/display/default';
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('Each tab element needs to have a parent tabs group element.');

    $this->createGroup('node', $this->type, 'view', 'default', [
      'group_name' => 'group_tabs',
      'label' => 'Tabs',
      'format_type' => 'tabs',
    ]);
    $message = 'Each tab element needs to have a parent tabs group element.';
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains($message);

    // The warning is gone right after saving the new parent.
    $this->submitForm(['fields[group_tab][parent]' => 'group_tabs'], 'Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');
    $this->assertSession()->pageTextNotContains($message);
    $this->drupalGet($path);
    $this->assertSession()->pageTextNotContains($message);

    // Changing the format of the parent shows the warning right after saving.
    $this->submitForm(['fields[group_tabs][format][type]' => 'fieldset'], 'Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');
    $this->assertSession()->pageTextContains($message);

    // Removing the parent as well.
    $this->submitForm([
      'fields[group_tabs][format][type]' => 'tabs',
      'fields[group_tab][parent]' => '',
    ], 'Save');
    $this->assertSession()->pageTextContains($message);
  }

}
