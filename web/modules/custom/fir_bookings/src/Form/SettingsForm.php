<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\fir_bookings\Exception\BookingException;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Drupal\fir_bookings\Service\Stations;
use Drupal\fir_bookings\Service\VatsimClient;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures the VATSIM connection, FIRs and stations.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The VATSIM client.
   */
  protected VatsimClient $client;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->state = $container->get('state');
    $form->client = $container->get('fir_bookings.vatsim_client');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['fir_bookings.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('fir_bookings.settings');
    $in_settings_file = (bool) Settings::get('fir_bookings_api_key');

    $form['api'] = ['#type' => 'details', '#title' => $this->t('VATSIM API'), '#open' => TRUE];
    $form['api']['api_key'] = [
      '#type' => 'password',
      '#title' => $this->t('API key'),
      '#disabled' => $in_settings_file,
      '#maxlength' => 255,
      '#description' => match (TRUE) {
        $in_settings_file => $this->t('Set in settings.php.'),
        $this->client->hasApiKey() => $this->t('A key is saved. Leave empty to keep it.'),
        default => $this->t('No key is saved yet. The key is kept out of exported configuration.'),
      },
    ];
    $form['api']['service_cid'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Service account CID'),
      '#default_value' => $config->get('service_cid'),
      '#size' => 12,
      '#maxlength' => 10,
      '#description' => $this->t("Registers every booking at VATSIM under this CID. Leave empty to use each controller's own CID."),
    ];
    $form['api']['test'] = [
      '#type' => 'submit',
      '#value' => $this->t('Test connection'),
      '#submit' => ['::testConnection'],
      '#limit_validation_errors' => [],
    ];

    $form['fir'] = ['#type' => 'details', '#title' => $this->t('FIRs and stations'), '#open' => TRUE];
    $form['fir']['division'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Division'),
      '#default_value' => $config->get('division'),
      '#required' => TRUE,
      '#size' => 8,
      '#maxlength' => 10,
    ];
    $form['fir']['subdivisions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('FIR subdivisions'),
      '#default_value' => $this->toLines($config->get('subdivisions') ?? [], 'code', 'name'),
      '#required' => TRUE,
      '#rows' => 3,
      '#description' => $this->t('One per line as CODE|Name, for example CUR|Curaçao. The first one is the default for stations.'),
    ];
    $form['fir']['stations'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Available stations'),
      '#default_value' => $this->toLines($config->get('stations') ?? [], 'callsign', 'subdivision'),
      '#required' => TRUE,
      '#rows' => 14,
      '#description' => $this->t('One per line as CALLSIGN or CALLSIGN|SUBDIVISION, for example TTPP_TWR|PIA. Controllers must belong to the subdivision of the station they book. Minimum ratings: DEL/GND/RMP = S1, TWR = S2, APP/DEP = S3, CTR/FSS = C1.'),
    ];

    $form['rules'] = ['#type' => 'details', '#title' => $this->t('Booking rules'), '#open' => TRUE];
    $form['rules']['min_notice'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum notice (minutes)'),
      '#default_value' => $config->get('min_notice') ?? BookingManager::DEFAULT_NOTICE,
      '#min' => BookingManager::NOTICE_FLOOR,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('How long before it starts a booking must be made, and the last moment a controller can change it. At least @floor minutes, because compliance checks expect the booking to exist before it starts. 120 = 2 hours.', ['@floor' => BookingManager::NOTICE_FLOOR]),
    ];
    $form['rules']['min_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum booking length (minutes)'),
      '#default_value' => $config->get('min_length') ?? BookingManager::DEFAULT_LENGTH,
      '#min' => 15,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('60 = 1 hour.'),
    ];
    $form['rules']['max_advance_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum days ahead'),
      '#default_value' => $config->get('max_advance_days') ?? 0,
      '#min' => 0,
      '#max' => 730,
      '#step' => 1,
      '#required' => TRUE,
      '#description' => $this->t('How far ahead a booking may start. 0 means no limit.'),
    ];

    $form['compliance'] = ['#type' => 'details', '#title' => $this->t('Compliance'), '#open' => TRUE];
    $form['compliance']['min_online_percent'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum time online (% of the booking)'),
      '#default_value' => $config->get('min_online_percent') ?? Compliance::DEFAULT_MIN_ONLINE,
      '#min' => 0,
      '#max' => 100,
      '#step' => 1,
      '#required' => TRUE,
      '#field_suffix' => '%',
      '#description' => $this->t('A controller online for less than this share of their booking is recorded as a no-show. Otherwise the booking counts as early, on time or late, depending on when they logged in. The outcome is decided once the booking has ended. Changing this does not change bookings that were already decided.'),
    ];

    $form['advanced'] = ['#type' => 'details', '#title' => $this->t('Advanced')];
    $fields = [
      'cid_field' => [$this->t('User CID field'), $this->t('Machine name of the user field holding the VATSIM CID. If it is missing or empty, a numeric username is used. Only user administrators can edit this field.')],
      'first_name_field' => [$this->t('User first name field'), NULL],
      'last_name_field' => [$this->t('User last name field'), NULL],
    ];
    foreach ($fields as $name => [$title, $description]) {
      $form['advanced'][$name] = [
        '#type' => 'textfield',
        '#title' => $title,
        '#description' => $description,
        '#default_value' => $config->get($name),
      ];
    }
    foreach (['api_base' => $this->t('Bookings API URL'), 'member_api_base' => $this->t('Member API URL'), 'data_feed_url' => $this->t('Live data feed URL')] as $name => $title) {
      $form['advanced'][$name] = [
        '#type' => 'url',
        '#title' => $title,
        '#default_value' => $config->get($name),
        '#required' => TRUE,
      ];
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $service_cid = trim((string) $form_state->getValue('service_cid'));
    if ($service_cid !== '' && !preg_match('/^\d{5,10}$/', $service_cid)) {
      $form_state->setErrorByName('service_cid', $this->t('Enter a valid CID.'));
    }

    $subdivisions = [];
    foreach ($this->fromLines((string) $form_state->getValue('subdivisions')) as [$code, $name]) {
      $code = strtoupper($code);
      $subdivisions[$code] = ['code' => $code, 'name' => $name ?: $code];
    }
    $form_state->set('subdivisions', array_values($subdivisions));

    $stations = [];
    foreach ($this->fromLines((string) $form_state->getValue('stations')) as [$callsign, $code]) {
      $callsign = strtoupper($callsign);
      $code = strtoupper($code) ?: (string) array_key_first($subdivisions);
      if (!preg_match(Stations::CALLSIGN_PATTERN, $callsign)) {
        $form_state->setErrorByName('stations', $this->t('%callsign is not a valid station callsign.', ['%callsign' => $callsign]));
      }
      elseif (!isset($subdivisions[$code])) {
        $form_state->setErrorByName('stations', $this->t('%callsign uses the unknown subdivision %code.', ['%callsign' => $callsign, '%code' => $code]));
      }
      $stations[$callsign] = ['callsign' => $callsign, 'subdivision' => $code];
    }
    $form_state->set('stations', array_values($stations));
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('fir_bookings.settings')
      ->set('division', strtoupper(trim($form_state->getValue('division'))))
      ->set('subdivisions', $form_state->get('subdivisions'))
      ->set('stations', $form_state->get('stations'));
    foreach (['service_cid', 'cid_field', 'first_name_field', 'last_name_field', 'api_base', 'member_api_base', 'data_feed_url'] as $name) {
      $config->set($name, trim((string) $form_state->getValue($name)));
    }
    foreach (['min_notice', 'min_length', 'max_advance_days', 'min_online_percent'] as $name) {
      $config->set($name, (int) $form_state->getValue($name));
    }
    $config->save();
    if (($key = trim((string) $form_state->getValue('api_key'))) !== '') {
      $this->state->set('fir_bookings.api_key', $key);
    }
    parent::submitForm($form, $form_state);
  }

  /**
   * Checks the saved API key against each configured subdivision.
   */
  public function testConnection(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('fir_bookings.settings');
    try {
      foreach ($config->get('subdivisions') as $subdivision) {
        $count = count($this->client->listBookings($config->get('division'), $subdivision['code']));
        $this->messenger()->addStatus($this->t('Connected. @name has @count bookings at VATSIM.', ['@name' => $subdivision['name'], '@count' => $count]));
      }
    }
    catch (BookingException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Formats records as "first|second" lines.
   */
  private function toLines(array $records, string $first, string $second): string {
    return implode("\n", array_map(fn(array $record): string => $record[$first] . '|' . $record[$second], $records));
  }

  /**
   * Splits "first|second" lines into pairs.
   */
  private function fromLines(string $text): array {
    $lines = array_filter(array_map('trim', preg_split('/\R/', $text)), 'strlen');
    return array_map(fn(string $line): array => array_map('trim', array_pad(explode('|', $line, 2), 2, '')), $lines);
  }

}
