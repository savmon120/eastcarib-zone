<?php

namespace Drupal\field_group_kernel_test\Plugin\field_group\FieldGroupFormatter;

use Drupal\field_group\FieldGroupFormatterBase;

/**
 * A test formatter that only supports the "view" context.
 *
 * @FieldGroupFormatter(
 *   id = "field_group_view_only_test",
 *   label = @Translation("View only test formatter"),
 *   description = @Translation("Test formatter only available on displays."),
 *   supported_contexts = {
 *     "view",
 *   }
 * )
 */
class ViewOnlyTestFormatter extends FieldGroupFormatterBase {

  /**
   * {@inheritdoc}
   */
  public function preRender(&$element, $render_array) {
    parent::preRender($element, $render_array);
    $element += [
      '#type' => 'container',
      '#attributes' => ['class' => ['view-only-test-formatter']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultContextSettings($context) {
    return [
      'test_setting' => 'default value',
    ] + parent::defaultContextSettings($context);
  }

}
