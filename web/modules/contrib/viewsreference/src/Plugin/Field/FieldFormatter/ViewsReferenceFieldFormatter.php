<?php

namespace Drupal\viewsreference\Plugin\Field\FieldFormatter;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\ContextualLinksHelper;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use Drupal\viewsreference\Plugin\Field\FieldType\ViewsReferenceItem;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Field formatter for Viewsreference Field.
 *
 * @internal
 */
#[FieldFormatter(
  id: 'viewsreference_formatter',
  label: new TranslatableMarkup('Views reference'),
  field_types: ['viewsreference'],
)]
class ViewsReferenceFieldFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public function __construct($plugin_id, $plugin_definition, FieldDefinitionInterface $field_definition, array $settings, $label, $view_mode, array $third_party_settings, protected ?ContextualLinksHelper $contextualLinksHelper = NULL) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @phpstan-ignore-next-line */
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      // ContextualLinksHelper was added to Views in Drupal core 11.4; the
      // service is absent on older cores this module still supports.
      $container->has(ContextualLinksHelper::class) ? $container->get(ContextualLinksHelper::class) : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings() {
    $options = parent::defaultSettings();
    // Deprecated: never restricted display types, the field setting does.
    // @todo Remove in 3.x; kept so existing config stays valid.
    $options['plugin_types'] = ['block'];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $elements = [];

    // Get the information for the parent entity and field to allow
    // customizing the view / view results.
    $parent_entity_type = $items->getEntity()->getEntityTypeId();
    $parent_entity_id = $items->getEntity()->id();
    $parent_field_name = $items->getFieldDefinition()->getName();
    $parent_revision_id = NULL;
    if ($items->getEntity() instanceof RevisionableInterface) {
      $parent_revision_id = $items->getEntity()->getRevisionId();
    }

    $cacheability = new CacheableMetadata();

    foreach ($items as $delta => $item) {
      $view_name = $item->getValue()['target_id'];
      $display_id = $item->getValue()['display_id'] ?? '';
      // Since no JS creating a node is a multi-step, it is possible that
      // no display ID has yet been selected.
      if (!$display_id) {
        continue;
      }
      $view = Views::getView($view_name);

      // Add an extra check because the view could have been deleted.
      if (!$view instanceof ViewExecutable) {
        continue;
      }

      $view->setDisplay($display_id);

      // Only the cache metadata is needed when access is denied.
      if (!$view->access($display_id)) {
        $cacheability = $cacheability->merge($view->display_handler->getCacheMetadata())->addCacheTags($view->getCacheTags());
        continue;
      }

      $enabled_settings = array_filter($this->getFieldSetting('enabled_settings') ?? []);
      $data = ViewsReferenceItem::unserializeData($item->getValue()['data'] ?? NULL);

      // Add properties to the view so our hook_views_pre_build() implementation
      // can alter the view. This is pretty hacky, but we need this to fix ajax
      // behaviour in views. The hook_views_pre_build() needs to know if the
      // view was part of a viewsreference field or not.
      $view->element['#viewsreference'] = [
        'data' => $data,
        'enabled_settings' => $enabled_settings,
        'parent_entity_type' => $parent_entity_type,
        'parent_entity_id' => $parent_entity_id,
        'parent_entity_langcode' => $langcode,
        'parent_field_name' => $parent_field_name,
        'parent_revision_id' => $parent_revision_id,
        'field_item_delta' => $delta,
      ];

      $view->preExecute();
      $view->execute($display_id);

      // Exposed form handler.
      /** @var \Drupal\views\Plugin\views\exposed_form\ExposedFormPluginBase $exposed_form_handler */
      $exposed_form_handler = $view->display_handler->getPlugin('exposed_form');
      $render_array = $view->buildRenderable($display_id, $view->args, FALSE);

      // Show view if there are results, empty behavior defined, exposed
      // widgets, or a header or footer set to appear despite no results.
      if (!empty($view->result) || !empty($view->empty) || ($exposed_form_handler?->options['input_required'] ?? FALSE) || !empty($view->exposed_widgets) || !empty($view->header) || !empty($view->footer)) {
        // Add a custom template if the title is available.
        $title = $view->getTitle();
        if (!empty($title) && !empty($enabled_settings['title']) && !empty($data['title'])) {
          // If the title contains tokens, we need to render the view to
          // populate the rowTokens.
          if (mb_strpos($title, '{{') !== FALSE) {
            $view->render();
            $title = $view->getTitle();
          }
          $render_array['title'] = [
            '#theme' => $view->buildThemeFunctions('viewsreference__view_title'),
            '#title' => $title,
            '#view' => $view,
          ];
        }

        // ContextualLinksHelper::addLinks() needs the following information
        // in the render array in order to attach the contextual links to
        // the view.
        $render_array['#view_id'] = $view->storage->id();
        $render_array['#view_display_show_admin_links'] = $view->getShowAdminLinks();
        $render_array['#view_display_plugin_id'] = $view->getDisplay()->getPluginId();
        $plugin_id = $render_array['#view_display_plugin_id'];
        $location = in_array($plugin_id, ['block', 'page', 'view']) ? $plugin_id : 'view';
        $this->contextualLinksHelper?->addLinks($render_array, $location, $display_id);

        $elements[$delta]['contents'] = $render_array;
      }
      else {
        // We should always add the cache metadata.
        $elements[$delta]['contents']['#cache'] = $render_array['#cache'];
      }

      // Collect cache metadata of the fully processed view, even if no results.
      // The View build render method can return an array or null. We can
      // only generate cacheable metadata from an array.
      if (is_array($render_array)) {
        $cacheable_metadata = CacheableMetadata::createFromRenderArray($render_array);
        $cacheability = $cacheability->merge($cacheable_metadata);
      }
    }

    $cacheability->applyTo($elements);

    return $elements;
  }

}
