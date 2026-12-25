<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\fir_bookings\Exception\BookingException;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms cancelling a booking.
 */
final class BookingCancelForm extends ConfirmFormBase {

  /**
   * The booking being cancelled.
   */
  private object $booking;

  public function __construct(
    private readonly BookingManager $manager,
    private readonly Stations $stations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('fir_bookings.manager'), $container->get('fir_bookings.stations'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_booking_cancel';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string $booking_id = 0): array {
    $this->booking = $this->manager->load((int) $booking_id);
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Cancel the @callsign booking?', ['@callsign' => $this->stations->displayName($this->booking->callsign)]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('@start to @end. The booking is also removed from VATSIM. This cannot be undone.', [
      '@start' => gmdate('d-m-Y H:i\z', (int) $this->booking->start_time),
      '@end' => gmdate('d-m-Y H:i\z', (int) $this->booking->end_time),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Cancel booking');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText(): TranslatableMarkup {
    return $this->t('Keep booking');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('fir_bookings.schedule');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $this->manager->cancel($this->booking, $this->currentUser());
      $this->messenger()->addStatus($this->t('Booking cancelled.'));
    }
    catch (BookingException $e) {
      $this->messenger()->addError($e->getMessage());
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
