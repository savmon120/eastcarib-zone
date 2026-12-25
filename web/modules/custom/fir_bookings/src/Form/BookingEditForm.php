<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Exception\BookingException;

/**
 * Changes the times of a booking.
 */
final class BookingEditForm extends BookingFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_booking_edit';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string $booking_id = 0): array {
    // The route's access check has already confirmed the booking exists.
    $booking = $this->manager->load((int) $booking_id);
    $form_state->set('booking_id', $booking->id);
    $form['station'] = [
      '#type' => 'item',
      '#title' => $this->t('Station'),
      '#plain_text' => $this->stations->displayName($booking->callsign),
    ];
    $this->addTimeFields($form, (int) $booking->start_time, (int) $booking->end_time);
    $form['#attributes']['data-fir-utc-only'] = '';
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save changes'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $booking = $this->manager->load((int) $form_state->get('booking_id'));
    try {
      if (!$booking) {
        throw new BookingException('Booking not found.');
      }
      $this->manager->update($booking, $this->currentUser(), $form_state->get('start'), $form_state->get('end'));
      $this->messenger()->addStatus($this->t('Booking updated successfully.'));
      $form_state->setRedirect('fir_bookings.schedule');
    }
    catch (BookingException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRebuild((bool) $booking);
    }
  }

}
