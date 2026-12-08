<?php

/**
 * @file
 * Hooks provided by the Views Reference Field module.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the views reference setting plugin definitions.
 *
 * @param array $definitions
 *   The plugin definitions, keyed by plugin ID. Each definition has the keys
 *   'id', 'label', 'default_value', 'class' and 'provider'.
 *
 * @see \Drupal\viewsreference\Plugin\ViewsReferenceSettingManager
 * @see \Drupal\viewsreference\Attribute\ViewsReferenceSetting
 */
function hook_viewsreference_viewsreference_setting_info_alter(array &$definitions) {
  // Change the label of the setting provided by this module.
  if (isset($definitions['limit'])) {
    $definitions['limit']['label'] = t('Number of items');
  }
}

/**
 * @} End of "addtogroup hooks".
 */
