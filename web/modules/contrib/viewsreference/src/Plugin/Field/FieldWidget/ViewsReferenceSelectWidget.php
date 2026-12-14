<?php

namespace Drupal\viewsreference\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldWidget\OptionsSelectWidget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Plugin implementation of the 'options_select' widget.
 *
 * @internal
 */
#[FieldWidget(
  id: 'viewsreference_select',
  label: new TranslatableMarkup('Views reference select list'),
  description: new TranslatableMarkup('An autocomplete views select list field.'),
  field_types: ['viewsreference'],
)]
class ViewsReferenceSelectWidget extends OptionsSelectWidget {

  use ViewsReferenceTrait;

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $select_element['target_id'] = parent::formElement($items, $delta, $element, $form, $form_state);
    $select_element = $this->fieldElement($items, $delta, $select_element, $form, $form_state);
    $select_element['target_id']['#multiple'] = FALSE;
    return $select_element;
  }

  /**
   * {@inheritdoc}
   */
  public function errorElement(array $element, ConstraintViolationInterface $error, array $form, FormStateInterface $form_state) {
    $property_path_array = explode('.', $error->getPropertyPath());
    if (isset($element['display_id']) && ($property_path_array[1] ?? NULL) === 'display_id') {
      return $element['display_id'];
    }
    return parent::errorElement($element, $error, $form, $form_state);
  }

}
