<?php

namespace Drupal\viewsreference\Plugin\ViewsReferenceSetting;

use Drupal\Component\Plugin\PluginBase;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\ViewExecutable;
use Drupal\viewsreference\Attribute\ViewsReferenceSetting;
use Drupal\viewsreference\Plugin\ViewsReferenceSettingInterface;

/**
 * The views reference setting limit results plugin.
 *
 * @internal
 */
#[ViewsReferenceSetting(
  id: 'limit',
  label: new TranslatableMarkup('Limit results'),
  default_value: '',
)]
class ViewsReferenceLimit extends PluginBase implements ViewsReferenceSettingInterface {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function alterFormField(array &$form_field) {
    $form_field['#title'] = $this->t('Items per page');
    $form_field['#type'] = 'number';
    $form_field['#weight'] = 25;
    $form_field['#min'] = 0;
  }

  /**
   * {@inheritdoc}
   */
  public function alterView(ViewExecutable $view, $value) {
    if (is_numeric($value) && $value >= 0) {
      $value = (int) $value;
      $view->setItemsPerPage($value);
      // Attachments that inherit the pager read the display option.
      $pager = $view->display_handler->getOption('pager');
      $pager['options']['items_per_page'] = $value;
      $view->display_handler->setOption('pager', $pager);
    }
  }

}
