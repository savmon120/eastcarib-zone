<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Form;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures the resource links on the controller dashboard.
 */
final class ResourcesForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'fir_bookings_resources';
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
    $form['resources_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the resources section on the controller dashboard'),
      '#default_value' => $config->get('resources_enabled'),
    ];
    $form['resources'] = [
      '#type' => 'table',
      '#header' => [$this->t('Icon'), $this->t('Title'), $this->t('URL'), $this->t('Description')],
      '#caption' => $this->t('Leave the URL empty to hide a resource. Use a path such as /sops or a full URL.'),
    ];
    foreach ($config->get('resources') ?? [] as $key => $resource) {
      $titles = ['icon' => $this->t('Icon'), 'title' => $this->t('Title'), 'url' => $this->t('URL'), 'description' => $this->t('Description')];
      foreach ($titles as $property => $title) {
        $form['resources'][$key][$property] = [
          '#type' => 'textfield',
          '#title' => $title,
          '#title_display' => 'invisible',
          '#default_value' => $resource[$property] ?? '',
          '#size' => $property === 'icon' ? 4 : 30,
          '#maxlength' => 255,
        ];
      }
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    foreach ($form_state->getValue('resources') ?: [] as $key => $resource) {
      $url = trim($resource['url']);
      $internal = str_starts_with($url, '/') && !str_starts_with($url, '//') && UrlHelper::isValid($url);
      $external = preg_match('#^https?://#i', $url) && UrlHelper::isValid($url, TRUE);
      if ($url !== '' && !$internal && !$external) {
        $form_state->setErrorByName("resources][$key][url", $this->t('Enter a path starting with / or a full http(s) URL.'));
      }
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('fir_bookings.settings')
      ->set('resources_enabled', (bool) $form_state->getValue('resources_enabled'))
      ->set('resources', array_map(fn(array $resource): array => array_map('trim', $resource), $form_state->getValue('resources') ?: []))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
