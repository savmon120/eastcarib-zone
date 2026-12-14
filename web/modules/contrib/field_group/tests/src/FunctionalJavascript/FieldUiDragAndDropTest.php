<?php

namespace Drupal\Tests\field_group\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\field_group\Functional\FieldGroupTestTrait;

/**
 * Tests arranging fields and groups with drag and drop in the Field UI.
 *
 * The rows are moved with the keyboard, which uses the same tabledrag code
 * as dragging them with the mouse.
 *
 * @group field_group
 */
class FieldUiDragAndDropTest extends WebDriverTestBase {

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
  protected string $type = 'fg_drag_test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalCreateContentType(['type' => $this->type, 'name' => 'Drag test']);
    $this->drupalLogin($this->drupalCreateUser([
      'administer content types',
      'administer node fields',
      'administer node form display',
      'administer node display',
    ]));
  }

  /**
   * Moves a table row with the keyboard.
   *
   * @param string $row_id
   *   The ID of the table row.
   * @param string $arrow
   *   The arrow key: "left", "right", "up" or "down".
   */
  protected function moveRow(string $row_id, string $arrow): void {
    $keys = ['left' => 37, 'up' => 38, 'right' => 39, 'down' => 40];
    $handle = $this->getRow($row_id)->find('css', 'a.tabledrag-handle');
    $this->assertNotNull($handle);
    $handle->focus();
    $handle->keyDown($keys[$arrow]);
    $handle->keyUp($keys[$arrow]);
    $handle->blur();
  }

  /**
   * Gets a table row of the overview.
   *
   * @param string $row_id
   *   The ID of the table row.
   *
   * @return \Behat\Mink\Element\NodeElement
   *   The table row.
   */
  protected function getRow(string $row_id): NodeElement {
    $row = $this->getSession()->getPage()->find('css', 'table#field-display-overview tr#' . $row_id);
    $this->assertNotNull($row, "Row $row_id exists.");
    return $row;
  }

  /**
   * Waits until a select element of the overview has the given value.
   *
   * @param string $name
   *   The name of the select element.
   * @param string $value
   *   The expected value.
   */
  protected function waitForValue(string $name, string $value): void {
    $this->assertTrue($this->hasValue($name, $value, 5), "Field $name has value '$value'.");
  }

  /**
   * Checks whether a select element of the overview has the given value.
   *
   * The Ajax update after a region change replaces the rows of the table, so
   * an element found before can become stale. Look it up again until the
   * timeout.
   *
   * @param string $name
   *   The name of the select element.
   * @param string $value
   *   The expected value.
   * @param int $timeout
   *   The timeout in seconds.
   *
   * @return bool
   *   TRUE if the element has the value before the timeout.
   */
  protected function hasValue(string $name, string $value, int $timeout): bool {
    $page = $this->getSession()->getPage();
    return (bool) $page->waitFor($timeout, function () use ($page, $name, $value) {
      try {
        $field = $page->findField($name);
        return $field && $field->getValue() === $value;
      }
      catch (\Exception) {
        return FALSE;
      }
    });
  }

  /**
   * Moves the group row with the keyboard until it is in the given region.
   *
   * @param string $arrow
   *   The arrow key: "up" or "down".
   * @param string $region
   *   The region the group has to end up in.
   */
  protected function moveGroupToRegion(string $arrow, string $region): void {
    for ($i = 0; $i < 5 && !$this->hasValue('fields[group_drag][region]', $region, 1); $i++) {
      $this->moveRow('group-drag', $arrow);
    }
    $this->waitForValue('fields[group_drag][region]', $region);
    // The region change refreshes the rows with Ajax. Wait for it, so the rows
    // are not replaced while the test looks at them.
    $this->assertSession()->assertWaitOnAjaxRequest();
  }

  /**
   * Loads the test group with fresh data from the storage.
   *
   * @param string $context
   *   The context, "form" or "view".
   *
   * @return object|null
   *   The group.
   */
  protected function loadGroup(string $context): ?object {
    $this->container->get('config.factory')->reset();
    \Drupal::entityTypeManager()->getStorage('entity_' . $context . '_display')->resetCache();
    return field_group_load_field_group('group_drag', 'node', $this->type, $context, 'default');
  }

  /**
   * Tests dragging a field into a group and out again.
   */
  public function testDragFieldIntoGroup(): void {
    // Place the body field right below the group.
    EntityFormDisplay::load('node.' . $this->type . '.default')
      ->setComponent('body', ['type' => 'text_textarea_with_summary', 'weight' => 101])
      ->save();
    $this->createGroup('node', $this->type, 'form', 'default', [
      'group_name' => 'group_drag',
      'label' => 'Drag target',
      'weight' => 100,
      'format_type' => 'details',
    ]);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/form-display');
    $this->assertSame('', $this->getSession()->getPage()->findField('fields[body][parent]')->getValue());

    // Indent the body row below the group.
    $this->moveRow('body', 'right');
    $this->waitForValue('fields[body][parent]', 'group_drag');
    $this->assertSession()->waitForText('You have unsaved changes.');
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');

    $group = $this->loadGroup('form');
    $this->assertSame(['body'], $group->children);

    // Outdent the body row again.
    $this->moveRow('body', 'left');
    $this->waitForValue('fields[body][parent]', '');
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');

    $group = $this->loadGroup('form');
    $this->assertSame([], $group->children);
  }

  /**
   * Tests dragging a group with its children to the disabled region and back.
   */
  public function testDragGroupToDisabledRegion(): void {
    EntityViewDisplay::load('node.' . $this->type . '.default')
      ->setComponent('body', ['type' => 'text_default', 'weight' => 101])
      ->save();
    $this->createGroup('node', $this->type, 'view', 'default', [
      'group_name' => 'group_drag',
      'label' => 'Drag group',
      'weight' => 100,
      'children' => ['body'],
      'format_type' => 'fieldset',
    ]);

    $this->drupalGet('admin/structure/types/manage/' . $this->type . '/display/default');
    $this->assertSame('group_drag', $this->getSession()->getPage()->findField('fields[body][parent]')->getValue());

    // Move the group down below the "Disabled" region header. The group and
    // its child are the last rows of the "Content" region.
    $page = $this->getSession()->getPage();
    $this->moveGroupToRegion('down', 'hidden');
    // The child moves with the group.
    $this->waitForValue('fields[body][region]', 'hidden');
    $this->waitForValue('fields[body][parent]', 'group_drag');
    $page->pressButton('Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');

    $group = $this->loadGroup('view');
    $this->assertSame('hidden', $group->region);
    $this->assertSame(['body'], $group->children);

    // Move the group back to the "Content" region.
    $this->moveGroupToRegion('up', 'content');
    $this->waitForValue('fields[body][region]', 'content');
    $page->pressButton('Save');
    $this->assertSession()->pageTextContains('Your settings have been saved.');

    $group = $this->loadGroup('view');
    $this->assertSame('content', $group->region);
    $this->assertSame(['body'], $group->children);
    $this->assertNotNull(EntityViewDisplay::load('node.' . $this->type . '.default')->getComponent('body'));
  }

}
