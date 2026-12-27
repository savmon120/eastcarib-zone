<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Filters the staff list of bookings.
 *
 * The filters are kept in the query string, so filtered lists can be shared
 * and the pager keeps them.
 */
final class BookingFilterForm extends FormBase {

  /**
   * Names of the filters, in the order of the query string.
   */
  public const FILTERS = ['airport', 'callsign', 'controller', 'status'];

  public function __construct(
    private readonly BookingManager $manager,
    private readonly Stations $stations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('fir_bookings.manager'),
      $container->get('fir_bookings.stations'),
    );
  }

  /**
   * Returns the valid filters in a request, keyed by name.
   */
  public static function filters(Request $request): array {
    $filters = [];
    $airport = strtoupper(trim((string) $request->query->get('airport', '')));
    if (preg_match('/^[A-Z0-9-]{2,16}$/', $airport)) {
      $filters['airport'] = $airport;
    }
    $callsign = strtoupper(trim((string) $request->query->get('callsign', '')));
    if (preg_match(Stations::CALLSIGN_PATTERN, $callsign)) {
      $filters['callsign'] = $callsign;
    }
    $controller = mb_substr(trim((string) $request->query->get('controller', '')), 0, 64);
    if ($controller !== '') {
      $filters['controller'] = $controller;
    }
    $status = (string) $request->query->get('status', '');
    if (isset(Compliance::labels()[$status])) {
      $filters['status'] = $status;
    }
    return $filters;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_filter';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $filters = self::filters($this->getRequest());
    $callsigns = array_unique([...array_keys($this->stations->all()), ...$this->manager->bookedCallsigns()]);
    sort($callsigns);
    $airports = array_unique(array_map($this->stations->airport(...), $callsigns));
    sort($airports);

    $form['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'clearfix']],
    ];
    $form['filters']['airport'] = [
      '#type' => 'select',
      '#title' => $this->t('Airport'),
      '#options' => array_combine($airports, $airports),
      '#empty_option' => $this->t('- Any -'),
      '#default_value' => $filters['airport'] ?? '',
    ];
    $form['filters']['callsign'] = [
      '#type' => 'select',
      '#title' => $this->t('Callsign'),
      '#options' => array_combine($callsigns, array_map($this->stations->displayName(...), $callsigns)),
      '#empty_option' => $this->t('- Any -'),
      '#default_value' => $filters['callsign'] ?? '',
    ];
    $form['filters']['controller'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Controller'),
      '#placeholder' => $this->t('Name or CID'),
      '#size' => 20,
      '#maxlength' => 64,
      '#default_value' => $filters['controller'] ?? '',
    ];
    $form['filters']['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => Compliance::labels(),
      '#empty_option' => $this->t('- Any -'),
      '#default_value' => $filters['status'] ?? '',
    ];
    $form['filters']['actions'] = ['#type' => 'actions'];
    $form['filters']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filter'),
    ];
    if ($filters) {
      $form['filters']['actions']['reset'] = [
        '#type' => 'submit',
        '#value' => $this->t('Reset'),
        '#submit' => ['::resetForm'],
        '#limit_validation_errors' => [],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $query = [];
    foreach (self::FILTERS as $name) {
      $value = trim((string) $form_state->getValue($name));
      if ($value !== '') {
        $query[$name] = $value;
      }
    }
    $form_state->setRedirect('fir_bookings.admin', [], ['query' => $query]);
  }

  /**
   * Clears the filters.
   */
  public function resetForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirect('fir_bookings.admin');
  }

}
