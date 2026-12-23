<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\fir_bookings\Service\Authorizations;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Extends or renews an authorization.
 */
final class WhitelistRenewForm extends FormBase {

  public function __construct(private readonly Authorizations $authorizations) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('fir_bookings.authorizations'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_whitelist_renew';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string $authorization_id = 0): array {
    $authorization = $this->authorizations->load((int) $authorization_id) ?? throw new NotFoundHttpException();
    $form_state->set('authorization_id', (int) $authorization->id);
    $solo = $authorization->type === 'solo';
    $form['controller'] = [
      '#type' => 'item',
      '#title' => $this->t('Controller'),
      '#plain_text' => trim($authorization->controller_name . ' ' . $authorization->cid),
    ];
    $form['expires'] = [
      '#type' => 'datetime',
      '#title' => $this->t('New expiration (UTC)'),
      '#date_timezone' => 'UTC',
      '#date_increment' => 60,
      '#required' => $solo,
      '#default_value' => $authorization->expires ? DrupalDateTime::createFromTimestamp((int) $authorization->expires, 'UTC') : NULL,
      '#description' => $solo ? $this->t('Solo certifications must have an expiration date.') : $this->t('Leave empty for permanent access.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Update expiration'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $expires = $form_state->getValue('expires');
    $this->authorizations->setExpiry(
      $form_state->get('authorization_id'),
      $expires instanceof DrupalDateTime ? $expires->getTimestamp() : NULL,
    );
    $this->messenger()->addStatus($this->t('Expiration updated.'));
    $form_state->setRedirect('fir_bookings.whitelist');
  }

}
