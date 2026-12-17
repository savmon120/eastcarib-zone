<?php

declare(strict_types=1);

namespace Drupal\radix_starterkit_test\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * A form with the common form elements.
 */
final class ElementsForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'radix_starterkit_test_elements';
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = ['one' => 'One', 'two' => 'Two'];
    $form['textfield'] = [
      '#type' => 'textfield',
      '#title' => 'Textfield',
      '#description' => 'Description',
      '#required' => TRUE,
    ];
    $form['textarea'] = [
      '#type' => 'textarea',
      '#title' => 'Textarea',
    ];
    $form['select'] = [
      '#type' => 'select',
      '#title' => 'Select',
      '#options' => $options,
      '#empty_option' => '- None -',
    ];
    $form['checkbox'] = [
      '#type' => 'checkbox',
      '#title' => 'Checkbox',
    ];
    $form['checkboxes'] = [
      '#type' => 'checkboxes',
      '#title' => 'Checkboxes',
      '#options' => $options,
    ];
    $form['radios'] = [
      '#type' => 'radios',
      '#title' => 'Radios',
      '#options' => $options,
      '#default_value' => 'one',
    ];
    $form['fieldset'] = [
      '#type' => 'fieldset',
      '#title' => 'Fieldset',
      '#description' => 'Description',
      'email' => [
        '#type' => 'email',
        '#title' => 'Email',
      ],
    ];
    $form['details'] = [
      '#type' => 'details',
      '#title' => 'Details',
      '#open' => TRUE,
      'number' => [
        '#type' => 'number',
        '#title' => 'Number',
      ],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Save',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

}
