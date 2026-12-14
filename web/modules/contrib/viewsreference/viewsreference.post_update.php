<?php

/**
 * @file
 * Post update functions for the viewsreference module.
 */

use Drupal\Core\Config\Entity\ConfigEntityUpdater;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Remove unchecked options from views reference field settings.
 */
function viewsreference_post_update_clean_field_settings(?array &$sandbox = NULL): ?TranslatableMarkup {
  return \Drupal::classResolver(ConfigEntityUpdater::class)->update($sandbox, 'field_config', function (FieldConfigInterface $field): bool {
    if ($field->getType() !== 'viewsreference') {
      return FALSE;
    }
    $changed = FALSE;
    foreach (['plugin_types', 'preselect_views', 'enabled_settings'] as $setting_name) {
      $old_values = $field->getSetting($setting_name);
      if (!is_array($old_values)) {
        continue;
      }
      $new_values = array_filter($old_values);
      if ($setting_name === 'enabled_settings') {
        // Older releases stored TRUE or 1 instead of the plugin ID.
        foreach ($new_values as $plugin_id => $value) {
          if ($value === TRUE || is_numeric($value)) {
            $new_values[$plugin_id] = (string) $plugin_id;
          }
        }
      }
      if ($new_values !== $old_values) {
        $field->setSetting($setting_name, $new_values);
        $changed = TRUE;
      }
    }
    return $changed;
  }, TRUE);
}

/**
 * Remove unchecked display plugins from views reference formatter settings.
 */
function viewsreference_post_update_clean_formatter_settings(?array &$sandbox = NULL): ?TranslatableMarkup {
  return \Drupal::classResolver(ConfigEntityUpdater::class)->update($sandbox, 'entity_view_display', function (EntityViewDisplayInterface $display): bool {
    $changed = FALSE;
    $formatter_ids = ['viewsreference_formatter', 'viewsreference_lazy_formatter'];
    $components = $display->get('content');
    foreach ($components as $field_name => $component) {
      $is_views_reference_formatter = in_array($component['type'] ?? NULL, $formatter_ids, TRUE);
      $old_values = $component['settings']['plugin_types'] ?? NULL;
      if (!$is_views_reference_formatter || !is_array($old_values)) {
        continue;
      }
      $new_values = array_filter($old_values);
      if ($new_values !== $old_values) {
        $components[$field_name]['settings']['plugin_types'] = $new_values;
        $changed = TRUE;
      }
    }
    if ($changed) {
      // Not setComponent(), which adds a block on Layout Builder displays.
      $display->set('content', $components);
    }
    return $changed;
  }, TRUE);
}
