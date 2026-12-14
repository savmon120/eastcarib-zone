<?php

namespace Drupal\Tests\field_group\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;

/**
 * Tests the post update that removes stale format settings of field groups.
 *
 * @group field_group
 */
class RemoveStaleFormatSettingsUpdateTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'field_group',
    'system',
    'user',
  ];

  /**
   * The displays are set up with settings that do not match their schema.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Tests that stale settings are removed and valid settings are kept.
   */
  public function testRemoveStaleFormatSettings(): void {
    $group = [
      'children' => [],
      'label' => 'Group',
      'parent_name' => '',
      'region' => 'content',
      'weight' => 0,
    ];

    // A tab that was a "Tabs" group before, and a details group that was an
    // "HTML element" before.
    EntityFormDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ])
      ->setThirdPartySetting('field_group', 'group_tab', [
        'format_type' => 'tab',
        'format_settings' => [
          'classes' => 'kept-class',
          'formatter' => 'open',
          'direction' => 'horizontal',
          'width_breakpoint' => 640,
        ],
      ] + $group)
      ->setThirdPartySetting('field_group', 'group_details', [
        'format_type' => 'details',
        'format_settings' => [
          'id' => 'kept-id',
          'open' => TRUE,
          'element' => 'div',
          'effect' => 'none',
          'speed' => 'fast',
        ],
      ] + $group)
      // A format type that does not exist is left alone.
      ->setThirdPartySetting('field_group', 'group_unknown', [
        'format_type' => 'does_not_exist',
        'format_settings' => ['custom' => 'kept'],
      ] + $group)
      ->save();

    // A "Details sidebar" group changed to "Details" loses its weight.
    EntityViewDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ])
      ->setThirdPartySetting('field_group', 'group_details', [
        'format_type' => 'details',
        'format_settings' => [
          'label' => 'Details',
          'open' => FALSE,
          'weight' => 5,
        ],
      ] + $group)
      ->save();

    $this->runPostUpdates();

    $form_groups = EntityFormDisplay::load('entity_test.entity_test.default')->getThirdPartySettings('field_group');
    $this->assertSame([
      'classes' => 'kept-class',
      'formatter' => 'open',
    ], $form_groups['group_tab']['format_settings']);
    $this->assertSame([
      'id' => 'kept-id',
      'open' => TRUE,
    ], $form_groups['group_details']['format_settings']);
    $this->assertSame(['custom' => 'kept'], $form_groups['group_unknown']['format_settings']);

    $view_groups = EntityViewDisplay::load('entity_test.entity_test.default')->getThirdPartySettings('field_group');
    $this->assertSame([
      'label' => 'Details',
      'open' => FALSE,
    ], $view_groups['group_details']['format_settings']);
    $this->assertConfigSchemaByName('core.entity_view_display.entity_test.entity_test.default');
  }

  /**
   * Runs the post update functions that remove stale format settings.
   */
  protected function runPostUpdates(): void {
    $this->container->get('module_handler')->loadInclude('field_group', 'php', 'field_group.post_update');
    foreach (['form_displays', 'view_displays'] as $suffix) {
      $sandbox = [];
      do {
        ('field_group_post_update_remove_stale_format_settings_' . $suffix)($sandbox);
      } while (($sandbox['#finished'] ?? 1) < 1);
    }
  }

}
