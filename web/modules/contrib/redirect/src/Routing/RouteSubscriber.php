<?php

namespace Drupal\redirect\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Modify core routes to support redirect.
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    if ($route = $collection->get('image.style_public')) {
      $route->setDefault('_disable_route_normalizer', TRUE);
    }
    if ($route = $collection->get('image.style_private')) {
      $route->setDefault('_disable_route_normalizer', TRUE);
    }
    if ($route = $collection->get('system.files')) {
      $route->setDefault('_disable_route_normalizer', TRUE);
    }
    if ($route = $collection->get('system.js_asset')) {
      $route->setDefault('_disable_route_normalizer', TRUE);
    }
    if ($route = $collection->get('system.css_asset')) {
      $route->setDefault('_disable_route_normalizer', TRUE);
    }

    // @todo Move the alias to redirect.routing.yml once the module requires
    //   Drupal 11.2 or later.
    if ($route = $collection->get('entity.redirect.add_form')) {
      if (version_compare(\Drupal::VERSION, '11.2', '>=')) {
        $collection->addAlias('redirect.add', 'entity.redirect.add_form')
          ->setDeprecated('drupal/redirect', '8.x-1.14', 'The "%alias_id%" route is deprecated in redirect:8.x-1.14 and will be removed from redirect:2.0.0. Use the "entity.redirect.add_form" route instead. See https://www.drupal.org/node/3632541');
      }
      else {
        // Route aliases need Drupal 11.2, so older cores get a copy instead.
        $collection->add('redirect.add', clone $route);
      }
    }
  }

}
