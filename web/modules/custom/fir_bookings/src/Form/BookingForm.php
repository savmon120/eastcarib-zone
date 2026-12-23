<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Exception\BookingException;

/**
 * Lets a controller book a station.
 */
final class BookingForm extends BookingFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_booking';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['clock'] = ['#theme' => 'fir_bookings_clock'];
    $form['callsign'] = [
      '#type' => 'select',
      '#title' => $this->t('Station'),
      '#required' => TRUE,
      '#options' => $this->stations->options(),
      '#empty_option' => $this->t('- Select -'),
    ];
    $this->addTimeFields($form);
    $form['preview'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => ['class' => ['fir-preview'], 'data-fir-preview' => '', 'hidden' => 'hidden', 'aria-live' => 'polite'],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Book'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $this->manager->create(
        $this->currentUser(),
        $form_state->getValue('callsign'),
        $form_state->get('start'),
        $form_state->get('end'),
      );
      $this->messenger()->addStatus($this->t('Booking saved successfully.'));
      $form_state->setRedirect('fir_bookings.schedule');
    }
    catch (BookingException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild();
    }
  }

}
