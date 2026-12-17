<?php

namespace Drupal\radix\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for radix.
 */
class MenuHooks {

  /**
   * Implements hook_preprocess_menu().
   *
   * @phpstan-param array<string, mixed> $variables
   */
  #[Hook('preprocess_menu')]
  public static function preprocessMenu(array &$variables, string $hook): void {
    // No changes for menu toolbar.
    if ($hook == 'menu__toolbar') {
      return;
    }

    $current_uri = \Drupal::request()->getRequestUri();

    foreach ($variables['items'] as $key => $item) {
      if (!isset($item['url']) || !is_object($item['url'])) {
        continue;
      }

      // Core marks active links by route only, so links that differ just by
      // query string need the current URI. Only these menus vary by URL.
      if (!$item['url']->isExternal() && $item['url']->getOption('query')) {
        $variables['#cache']['contexts'][] = 'url.path';
        $variables['#cache']['contexts'][] = 'url.query_args';
        if ($item['url']->toString() === $current_uri) {
          $variables['items'][$key]['in_active_trail'] = TRUE;
        }
      }

      if ($item['url']->isRouted() && $item['url']->getRouteName() === '<nolink>') {
        $variables['items'][$key]['attributes']->addClass('navbar-text');
      }
    }
  }

}
