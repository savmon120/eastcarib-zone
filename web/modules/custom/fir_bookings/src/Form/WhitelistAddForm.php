<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Service\Authorizations;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds a visitor or solo certification.
 */
final class WhitelistAddForm extends FormBase {

  public function __construct(
    private readonly Authorizations $authorizations,
    private readonly Stations $stations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('fir_bookings.authorizations'), $container->get('fir_bookings.stations'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_whitelist_add';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['cid'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Controller CID'),
      '#required' => TRUE,
      '#maxlength' => 10,
      '#size' => 12,
    ];
    $form['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Authorization type'),
      '#options' => ['visitor' => $this->t('Visitor'), 'solo' => $this->t('Solo certification')],
      '#default_value' => 'visitor',
      '#required' => TRUE,
      'visitor' => ['#description' => $this->t('For controllers from other divisions or subdivisions. They can only book the positions selected below.')],
      'solo' => ['#description' => $this->t('For local controllers. Adds positions above their rating to the ones they can already book.')],
    ];
    $form['positions'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Authorized positions'),
      '#options' => $this->stations->options(),
      '#description' => $this->t('For a visitor, leave all unchecked to allow every position. A solo certification needs at least one.'),
    ];
    $form['notes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Notes'),
      '#rows' => 3,
    ];
    $form['expires'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Expires (UTC)'),
      '#date_timezone' => 'UTC',
      '#date_increment' => 60,
      '#description' => $this->t('Required for solo certifications. Leave empty for permanent visitor access.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add authorization'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $cid = trim($form_state->getValue('cid'));
    if (!preg_match('/^\d{5,10}$/', $cid)) {
      $form_state->setErrorByName('cid', $this->t('Enter a valid CID.'));
    }
    elseif ($this->authorizations->loadActive($cid)) {
      $form_state->setErrorByName('cid', $this->t('This controller already has an active authorization. Remove it before adding a new one.'));
    }
    if ($form_state->getValue('type') === 'solo') {
      if (!$form_state->getValue('expires') instanceof DrupalDateTime) {
        $form_state->setErrorByName('expires', $this->t('Solo certifications must have an expiration date.'));
      }
      if (!array_filter($form_state->getValue('positions'))) {
        $form_state->setErrorByName('positions', $this->t('Select at least one position for a solo certification.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $expires = $form_state->getValue('expires');
    $this->authorizations->save(
      trim($form_state->getValue('cid')),
      $form_state->getValue('type'),
      array_values(array_filter($form_state->getValue('positions'))),
      $form_state->getValue('notes'),
      $expires instanceof DrupalDateTime ? $expires->getTimestamp() : NULL,
      (int) $this->currentUser()->id(),
    );
    $this->messenger()->addStatus($this->t('Authorization added.'));
    $form_state->setRedirect('fir_bookings.whitelist');
  }

}
