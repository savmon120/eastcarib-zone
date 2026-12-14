<?php

namespace Drupal\viewsreference\Plugin\ViewsReferenceSetting;

use Drupal\Component\Plugin\PluginBase;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\ViewExecutable;
use Drupal\viewsreference\Attribute\ViewsReferenceSetting;
use Drupal\viewsreference\Plugin\ViewsReferenceSettingInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The views reference setting pager plugin.
 *
 * @internal
 */
#[ViewsReferenceSetting(
  id: 'pager',
  label: new TranslatableMarkup('Pagination'),
  default_value: '',
)]
class ViewsReferencePager extends PluginBase implements ViewsReferenceSettingInterface, ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected PluginManagerInterface $pagerManager) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @phpstan-ignore-next-line */
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('plugin.manager.views.pager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function alterFormField(array &$form_field) {
    $form_field['#type'] = 'select';
    $form_field['#options'] = [
      '' => $this->t('Default settings'),
      'full' => $this->t('Full pager'),
      'mini' => $this->t('Mini pager'),
      'some' => $this->t('Hide pager (display a fixed number of items)'),
      'none' => $this->t('Hide pager (display all items)'),
    ];
    $form_field['#weight'] = 35;
  }

  /**
   * {@inheritdoc}
   */
  public function alterView(ViewExecutable $view, $value) {
    // Stored values are not validated by the form, so skip unknown pagers.
    if (!empty($value) && is_string($value) && $this->pagerManager->hasDefinition($value)) {
      $pager = $view->display_handler->getOption('pager');
      $pager['type'] = $value;
      $view->display_handler->setOption('pager', $pager);
    }
  }

}
