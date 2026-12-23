<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared start and end fields for booking forms.
 *
 * Submitted values are always UTC. JavaScript lets controllers enter local
 * times and converts them before submission.
 */
abstract class BookingFormBase extends FormBase {

  final public function __construct(
    protected readonly BookingManager $manager,
    protected readonly Stations $stations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('fir_bookings.manager'), $container->get('fir_bookings.stations'));
  }

  /**
   * Adds the date and time fields.
   */
  protected function addTimeFields(array &$form, ?int $start = NULL, ?int $end = NULL): void {
    $labels = [
      'start' => [$this->t('Start date (Zulu / UTC)'), $this->t('Start time (Zulu / UTC)')],
      'end' => [$this->t('End date (Zulu / UTC)'), $this->t('End time (Zulu / UTC)')],
    ];
    foreach (['start' => $start, 'end' => $end] as $key => $timestamp) {
      $form[$key . '_date'] = [
        '#type' => 'date',
        '#title' => $labels[$key][0],
        '#required' => TRUE,
        '#default_value' => $timestamp ? gmdate('Y-m-d', $timestamp) : '',
        '#attributes' => ['min' => gmdate('Y-m-d')],
      ];
      $form[$key . '_time'] = [
        '#type' => 'select',
        '#title' => $labels[$key][1],
        '#required' => TRUE,
        '#options' => $this->timeOptions($timestamp),
        '#empty_option' => $this->t('- Select time -'),
        '#default_value' => $timestamp ? gmdate('H:i', $timestamp) : NULL,
      ];
    }
    $form['start_date']['#description'] = $this->t('Must be at least 2 hours from now.');
    $form['#attributes']['data-fir-booking-form'] = '';
    $form['#attributes']['class'][] = 'fir-booking-form';
    $form['#attached']['library'][] = 'fir_bookings/booking_form';
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    foreach (['start', 'end'] as $key) {
      $value = $form_state->getValue($key . '_date') . ' ' . $form_state->getValue($key . '_time');
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new \DateTimeZone('UTC'));
      if (!$date || $date->format('Y-m-d H:i') !== $value) {
        $form_state->setErrorByName($key . '_date', $this->t('Enter a valid date and time.'));
        continue;
      }
      $form_state->set($key, $date->getTimestamp());
    }
  }

  /**
   * Returns 15-minute steps, plus the current value if it falls between them.
   */
  private function timeOptions(?int $timestamp): array {
    $times = $timestamp ? [gmdate('H:i', $timestamp)] : [];
    for ($minutes = 0; $minutes < 1440; $minutes += 15) {
      $times[] = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
    $times = array_unique($times);
    sort($times);
    return array_combine($times, $times);
  }

}
