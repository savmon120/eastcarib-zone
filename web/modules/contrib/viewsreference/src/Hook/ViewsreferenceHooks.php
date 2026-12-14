<?php

namespace Drupal\viewsreference\Hook;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\viewsreference\ViewsReferenceCompressionInterface;
use Drupal\viewsreference\ViewsReferenceSettingsHash;
use Drupal\views\ViewExecutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for viewsreference.
 */
class ViewsreferenceHooks {

  public function __construct(
    protected readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'extension.list.module')]
    protected readonly ModuleExtensionList $moduleExtensionList,
    protected readonly RendererInterface $renderer,
    #[Autowire(service: 'viewsreference.compression')]
    protected readonly ViewsReferenceCompressionInterface $compression,
    #[Autowire(service: 'plugin.manager.viewsreference.setting')]
    protected readonly PluginManagerInterface $settingManager,
    #[Autowire(service: 'viewsreference.settings_hash')]
    protected readonly ViewsReferenceSettingsHash $settingsHash,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help($route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.viewsreference') {
      return NULL;
    }
    $output = file_get_contents($this->moduleExtensionList->getPath('viewsreference') . '/README.md');
    if ($this->moduleHandler->moduleExists('markdown')) {
      return Xss::filterAdmin($this->moduleHandler->invoke('markdown', 'filter', ['process', 0, -1, $output]));
    }
    return '<h3>Viewsreference README</h3><pre>' . Html::escape($output) . '</pre>';
  }

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme($existing, $type, $theme, $path): array {
    return [
      'viewsreference__view_title' => [
        'template' => 'viewsreference--view-title',
        'render element' => 'variables',
        'initial preprocess' => static::class . ':preprocessViewTitle',
      ],
      'viewsreference__lazy_builder_loading' => [
        'template' => 'viewsreference--lazy-builder-loading',
        'render element' => 'variables',
      ],
    ];
  }

  /**
   * Prepares variables for the viewsreference__view_title template.
   */
  public function preprocessViewTitle(array &$variables): void {
    $variables['title'] = ['#markup' => $variables['variables']['#title']];
    if (!empty($variables['variables']['#view'])) {
      $this->renderer->addCacheableDependency($variables, $variables['variables']['#view']->storage);
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK().
   */
  #[Hook('theme_suggestions_viewsreference__view_title')]
  public function themeSuggestionsViewTitle(array $variables): array {
    if (!empty($variables['variables']['#view']) && $variables['variables']['#view'] instanceof ViewExecutable) {
      return $variables['variables']['#view']->buildThemeFunctions('viewsreference__view_title');
    }
    return [];
  }

  /**
   * Implements hook_options_list_alter().
   */
  #[Hook('options_list_alter')]
  public function optionsListAlter(array &$options, array $context): void {
    if (!isset($context['fieldDefinition']) || $context['fieldDefinition']->getType() !== 'viewsreference') {
      return;
    }
    // Older configs may still store unchecked views as 0.
    $preselect_views = array_filter($context['fieldDefinition']->getSetting('preselect_views') ?? []);
    if (empty($preselect_views)) {
      return;
    }
    $preselect_views['_none'] = '_none';
    $options = array_intersect_key($options, $preselect_views);
  }

  /**
   * Implements hook_views_pre_view().
   */
  #[Hook('views_pre_view')]
  public function viewsPreView(ViewExecutable $view, $display_id, array &$args): void {
    // Request settings belong only to the view the AJAX controller renders,
    // the only one with a DOM ID at this point. Skip attachments, embedded
    // views and views with their own settings. They need a valid hash for this
    // display.
    // @see \Drupal\views\Controller\ViewAjaxController::ajaxView()
    // @see \Drupal\viewsreference\EventSubscriber\ViewsReferenceAjaxRequestSubscriber::REQUEST_ATTRIBUTE
    $request_settings = [];
    if (!isset($view->element['#viewsreference']) && !empty($view->dom_id)) {
      $request_settings = $view->getRequest()->attributes->get('_viewsreference', []);
    }
    if (!empty($request_settings)) {
      $request_settings = $this->settingsHash->verify($request_settings, $view, (string) $display_id);
    }

    if (!isset($view->element['#viewsreference']) && empty($request_settings)) {
      return;
    }

    if (!empty($request_settings)) {
      $view->element['#viewsreference'] = $request_settings;
      // For ajax views we reset all handlers and make the view initialize
      // again to allow changes from the settings plugins. Only reset when the
      // view has not yet been built: hook_views_pre_view fires a second time
      // during View::preRenderViewElement() → executeDisplay() and at that
      // point the view is already built. Resetting handlers then clears the
      // relationship aliases that were set during build(), breaking
      // relationship-based fields.
      if (empty($view->built)) {
        $view->display_handler->handlers = [];
        $view->inited = FALSE;
      }
    }

    // Decompress the Views Reference settings.
    $view->element['#viewsreference'] = $this->compression->uncompress($view->element['#viewsreference'], $view);

    // Let all settings plugins alter the view.
    $plugin_definitions = $this->settingManager->getDefinitions();
    if (isset($view->element['#viewsreference']['enabled_settings'])) {
      foreach ($view->element['#viewsreference']['enabled_settings'] as $enabled_setting) {
        if (!empty($plugin_definitions[$enabled_setting])) {
          $plugin_definition = $plugin_definitions[$enabled_setting];
          /** @var \Drupal\viewsreference\Plugin\ViewsReferenceSettingInterface $plugin_instance */
          $plugin_instance = $this->settingManager->createInstance($plugin_definition['id']);
          $value = $view->element['#viewsreference']['data'][$plugin_definition['id']] ?? $plugin_definition['default_value'];
          $plugin_instance->alterView($view, $value);
        }
      }
    }
  }

  /**
   * Implements hook_views_pre_render().
   */
  #[Hook('views_pre_render', order: Order::Last)]
  public function viewsPreRender($view) {
    // If using AJAX, forward the viewsreference data and settings in the
    // request.
    if (isset($view->element['#viewsreference']) && $view->ajaxEnabled() && empty($view->is_attachment) && empty($view->live_preview)) {
      // Compress the Views Reference settings to reduce the risk of 414 errors.
      // @see https://www.drupal.org/node/3396530.
      // Sign the settings so the AJAX request can only apply them to this view
      // and display, unchanged.
      $settings = $this->compression->compress($view->element['#viewsreference'], $view);
      $view->element['#attached']['drupalSettings']['views']['ajaxViews']['views_dom_id:' . $view->dom_id]['viewsreference'] = $this->settingsHash->sign($settings, $view, (string) $view->current_display);
    }
    return $view;
  }

}
