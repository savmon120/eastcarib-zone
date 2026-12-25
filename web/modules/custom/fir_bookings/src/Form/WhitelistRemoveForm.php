<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\fir_bookings\Service\Authorizations;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms removing an authorization.
 */
final class WhitelistRemoveForm extends ConfirmFormBase {

  /**
   * The authorization being removed.
   */
  private object $authorization;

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
    return 'fir_bookings_whitelist_remove';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string $authorization_id = 0): array {
    $this->authorization = $this->authorizations->load((int) $authorization_id) ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Remove @cid from the whitelist?', ['@cid' => $this->authorization->cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('fir_bookings.whitelist');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Remove');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->authorizations->delete((int) $this->authorization->id);
    $this->messenger()->addStatus($this->t('Authorization removed.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
