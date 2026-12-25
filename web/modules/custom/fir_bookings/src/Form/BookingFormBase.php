<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Render\Element\Select;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shared start and end fields for booking forms.
 *
 * Submitted values are always UTC. JavaScript lets controllers enter local
 * times and converts them before submission.
 */
abstract class BookingFormBase extends FormBase implements TrustedCallbackInterface {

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
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['hideEarlyTimes'];
  }

  /**
   * Hides times before the earliest allowed moment when the form is rendered.
   *
   * This only affects what is displayed. The full list stays in #options so
   * that a later date can still be submitted with any time of day, and the
   * rules are enforced again on validation.
   */
  public static function hideEarlyTimes(array $element): array {
    if (isset($element['#fir_date'], $element['#fir_earliest']) && is_array($element['#options'])) {
      foreach ($element['#options'] as $time => $label) {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $element['#fir_date'] . ' ' . $time, new \DateTimeZone('UTC'));
        if ($at && $at->getTimestamp() < $element['#fir_earliest']) {
          unset($element['#options'][$time]);
        }
      }
    }
    return $element;
  }

  /**
   * Adds the date and time fields.
   */
  protected function addTimeFields(array &$form, ?int $start = NULL, ?int $end = NULL): void {
    $labels = [
      'start' => [$this->t('Start date (Zulu / UTC)'), $this->t('Start time (Zulu / UTC)')],
      'end' => [$this->t('End date (Zulu / UTC)'), $this->t('End time (Zulu / UTC)')],
    ];
    $minimum_start = $this->manager->minimumStartTime();
    $earliest = [
      'start' => $minimum_start,
      'end' => max($start ?? 0, $minimum_start) + BookingManager::MIN_LENGTH,
    ];
    foreach (['start' => $start, 'end' => $end] as $key => $timestamp) {
      $all_times = $this->timeOptions($timestamp);
      $minimum_date = gmdate('Y-m-d', $key === 'start' ? $minimum_start : time());
      $form[$key . '_date'] = [
        '#type' => 'date',
        '#title' => $labels[$key][0],
        '#required' => TRUE,
        '#default_value' => $timestamp ? gmdate('Y-m-d', $timestamp) : '',
        '#attributes' => ['min' => $minimum_date],
      ];
      $form[$key . '_time'] = [
        '#type' => 'select',
        '#title' => $labels[$key][1],
        '#required' => TRUE,
        '#options' => $all_times,
        '#empty_option' => $this->t('- Select time -'),
        '#default_value' => $timestamp ? gmdate('H:i', $timestamp) : NULL,
        '#attributes' => ['data-fir-all-times' => json_encode(array_values($all_times))],
      ];
      if ($timestamp) {
        $form[$key . '_time']['#pre_render'] = [
          [Select::class, 'preRenderSelect'],
          [self::class, 'hideEarlyTimes'],
        ];
        $form[$key . '_time']['#fir_date'] = gmdate('Y-m-d', $timestamp);
        $form[$key . '_time']['#fir_earliest'] = $earliest[$key];
      }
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
      if ($key === 'start' && $date->getTimestamp() < $this->manager->minimumStartTime()) {
        $form_state->setErrorByName('start_time', $this->t('Start time must be at least 2 hours from now.'));
      }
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
