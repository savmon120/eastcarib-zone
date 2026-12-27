<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\fir_bookings\Exception\BookingException;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets a controller book a station.
 */
final class BookingForm extends BookingFormBase {

  /**
   * The compliance service, for the minimum time online.
   */
  private Compliance $compliance;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->compliance = $container->get('fir_bookings.compliance');
    return $form;
  }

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
    $form['#attributes']['class'][] = 'fir-desk';
    $form['#attributes']['class'][] = 'fir-book';
    $form['head'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['fir-desk__head']],
      'text' => [
        '#type' => 'container',
        'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Book a slot'), '#attributes' => ['class' => ['fir-desk__title']]],
        'meta' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => $this->t('All times are UTC (Zulu) unless you switch the clock to Local.'), '#attributes' => ['class' => ['fir-desk__meta']]],
      ],
      'schedule' => [
        '#type' => 'link',
        '#title' => $this->t('View schedule'),
        '#url' => Url::fromRoute('fir_bookings.schedule'),
        '#attributes' => ['class' => ['btn', 'btn-outline-primary']],
      ],
    ];
    $form['clock'] = ['#theme' => 'fir_bookings_clock'];

    $form['layout'] = ['#type' => 'container', '#attributes' => ['class' => ['fir-book__layout']]];
    $panel = [
      '#type' => 'container',
      '#attributes' => ['class' => ['fir-panel', 'fir-book__panel']],
      'head' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['fir-panel__head']],
        'title' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('Position and time'), '#attributes' => ['class' => ['fir-panel__title']]],
      ],
      'body' => ['#type' => 'container', '#attributes' => ['class' => ['fir-panel__body', 'fir-book__fields']]],
    ];
    $panel['body']['callsign'] = [
      '#type' => 'select',
      '#title' => $this->t('Station'),
      '#required' => TRUE,
      '#options' => $this->stations->options(),
      '#empty_option' => $this->t('- Select a station -'),
    ];
    // The shared fields are added to the form itself, which also sets the
    // form attributes the booking script needs, and then moved into the panel.
    // Values are not nested, so validation still finds them by name.
    $this->addTimeFields($form);
    foreach (['start_date', 'start_time', 'end_date', 'end_time'] as $name) {
      $panel['body'][$name] = $form[$name];
      unset($form[$name]);
    }
    $panel['body']['preview'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => ['class' => ['fir-preview'], 'data-fir-preview' => '', 'hidden' => 'hidden', 'aria-live' => 'polite'],
    ];
    $panel['body']['actions'] = ['#type' => 'actions'];
    $panel['body']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Book slot'),
      '#button_type' => 'primary',
    ];
    $form['layout']['panel'] = $panel;
    $form['layout']['rules'] = $this->rules();
    return $form;
  }

  /**
   * Returns the booking rules, taken from the current settings.
   */
  private function rules(): array {
    $notice = BookingManager::describeDuration($this->manager->minNotice());
    $items = [
      $this->t('Book at least @notice ahead. You can change or cancel a booking until then.', ['@notice' => $notice]),
      $this->t('Sessions last at least @length.', ['@length' => BookingManager::describeDuration($this->manager->minLength())]),
    ];
    if ($this->manager->maxAdvance()) {
      $items[] = $this->t('You can book up to @max ahead.', ['@max' => BookingManager::describeDuration($this->manager->maxAdvance())]);
    }
    $items[] = $this->t('You can book stations in your own FIR, up to your rating. Visitors and solo certifications can book the positions they are authorized for.');
    $items[] = $this->t('Log in within 15 minutes of the start and stay online for at least @percent% of the booking, or it counts as a no-show.', ['@percent' => $this->compliance->minOnline()]);
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['fir-panel', 'fir-book__rules']],
      'head' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['fir-panel__head']],
        'title' => ['#type' => 'html_tag', '#tag' => 'h3', '#value' => $this->t('Before you book'), '#attributes' => ['class' => ['fir-panel__title']]],
      ],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['fir-panel__body']],
        'list' => ['#theme' => 'item_list', '#items' => $items, '#attributes' => ['class' => ['fir-book__list']]],
      ],
    ];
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
