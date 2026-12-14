<?php

/**
 * @file
 * Post update functions for Field Group.
 */

use Drupal\Core\Config\Entity\ConfigEntityUpdater;
use Drupal\Core\Entity\Display\EntityDisplayInterface;

/**
 * Assign a region to Field Groups.
 */
function field_group_post_update_0001() {
  foreach (['entity_form_display', 'entity_view_display'] as $entity_type) {
    foreach (\Drupal::entityTypeManager()->getStorage($entity_type)->loadMultiple() as $display) {
      /** @var \Drupal\Core\Entity\Display\EntityDisplayInterface $display */
      if (in_array('field_group', $display->getThirdPartyProviders())) {
        $updated = FALSE;

        // Take Display Suite regions into account.
        $has_ds = FALSE;
        $ds_regions = [];
        if ($entity_type == 'entity_view_display' && in_array('ds', $display->getThirdPartyProviders())) {
          $ds = $display->getThirdPartySettings('ds');
          if (!empty($ds['regions'])) {
            foreach ($ds['regions'] as $region_name => $region_fields) {
              foreach ($region_fields as $field_name) {
                $has_ds = TRUE;
                $ds_regions[$field_name] = $region_name;
              }
            }
          }
        }

        $field_groups = $display->getThirdPartySettings('field_group');
        foreach ($field_groups as $group_name => $data) {
          if (!isset($data['region'])) {
            $region = 'content';
            if ($has_ds) {
              $region = 'hidden';
              if (isset($ds_regions[$group_name])) {
                $region = $ds_regions[$group_name];
              }
            }
            $data['region'] = $region;
            $display->setThirdPartySetting('field_group', $group_name, $data);
            $updated = TRUE;
          }
        }
        if ($updated) {
          $display->save();
        }
      }
    }
  }
}

/**
 * Remove stale format settings from field groups in entity form displays.
 */
function field_group_post_update_remove_stale_format_settings_form_displays(array &$sandbox): void {
  \Drupal::classResolver(ConfigEntityUpdater::class)
    ->update($sandbox, 'entity_form_display', fn (EntityDisplayInterface $display): bool => _field_group_remove_stale_format_settings($display, 'form'));
}

/**
 * Remove stale format settings from field groups in entity view displays.
 */
function field_group_post_update_remove_stale_format_settings_view_displays(array &$sandbox): void {
  \Drupal::classResolver(ConfigEntityUpdater::class)
    ->update($sandbox, 'entity_view_display', fn (EntityDisplayInterface $display): bool => _field_group_remove_stale_format_settings($display, 'view'));
}

/**
 * Removes format settings that the format type of a group does not have.
 *
 * Changing the format type of a group used to keep the settings of the
 * previous format type, which are not part of the config schema of the new
 * one. A setting is kept if it is in the config schema or in the default
 * settings of the format type. Groups whose format type does not exist
 * anymore or has no config schema are left alone.
 *
 * @param \Drupal\Core\Entity\Display\EntityDisplayInterface $display
 *   The entity display.
 * @param string $context
 *   The context of the display, "form" or "view".
 *
 * @return bool
 *   TRUE if settings were removed and the display needs to be saved.
 *
 * @internal
 */
function _field_group_remove_stale_format_settings(EntityDisplayInterface $display, string $context): bool {
  $formatter_manager = \Drupal::service('plugin.manager.field_group.formatters');
  $typed_config = \Drupal::service('config.typed');
  $changed = FALSE;

  foreach ($display->getThirdPartySettings('field_group') as $group_name => $group) {
    if (empty($group['format_type']) || empty($group['format_settings']) || !is_array($group['format_settings'])) {
      continue;
    }
    $schema_name = 'field_group.field_group_formatter_plugin.' . $group['format_type'];
    if (!$formatter_manager->hasDefinition($group['format_type']) || !$typed_config->hasConfigSchema($schema_name)) {
      continue;
    }

    $allowed = ($typed_config->getDefinition($schema_name)['mapping'] ?? []) + $formatter_manager->getDefaultSettings($group['format_type'], $context);
    $format_settings = array_intersect_key($group['format_settings'], $allowed);
    if ($format_settings !== $group['format_settings']) {
      $group['format_settings'] = $format_settings;
      $display->setThirdPartySetting('field_group', $group_name, $group);
      $changed = TRUE;
    }
  }

  return $changed;
}
