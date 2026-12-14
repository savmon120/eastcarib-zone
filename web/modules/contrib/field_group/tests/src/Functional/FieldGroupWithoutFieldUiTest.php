<?php

namespace Drupal\Tests\field_group\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;

/**
 * Test field_group without field_ui.
 *
 * @group field_group
 */
class FieldGroupWithoutFieldUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field_group', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Test that local actions show up without field ui enabled.
   */
  public function testLocalActions() {
    // Local actions of field_group should not depend on field_ui.
    // @see https://www.drupal.org/node/2719569
    $this->placeBlock('local_actions_block', ['id' => 'local_actions_block']);
    $this->drupalGet(Url::fromRoute('user.login'));
  }

  /**
   * The field_group/field_ui library must not hard-depend on field_ui.
   *
   * @see https://www.drupal.org/project/field_group/issues/3521275
   */
  public function testFieldUiLibraryHasNoFieldUiDependency() {
    $this->assertFalse(
      \Drupal::moduleHandler()->moduleExists('field_ui'),
      'field_ui must not be installed for this test.'
    );
    $library = \Drupal::service('library.discovery')
      ->getLibraryByName('field_group', 'field_ui');
    $this->assertIsArray($library, 'The field_group/field_ui library is discoverable.');
    $dependencies = $library['dependencies'] ?? [];
    $this->assertNotContains(
      'field_ui/drupal.field_ui',
      $dependencies,
      'field_group/field_ui must not depend on field_ui/drupal.field_ui when field_ui is not installed.'
    );
  }

}
