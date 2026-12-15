<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Finds the access requirements of the route that serves a view display.
 *
 * A view page display gets a "view.VIEW.DISPLAY" route whose access comes
 * from the view's access plugin, but modules can add requirements to it
 * (scheduler adds a _custom_access check) or serve the path with their own
 * route (commerce_promotion serves the coupons view through an entity
 * collection route with _entity_access). The views.view_route_names state
 * maps each display to the route that actually serves it.
 */
class ViewRouteAccess {

  /**
   * Requirements that a view's own route gets from Views and its access plugin.
   */
  protected const VIEW_REQUIREMENTS = ['_access', '_permission', '_role', '_format', '_method'];

  public function __construct(
    protected StateInterface $state,
    protected RouteProviderInterface $routeProvider,
  ) {}

  /**
   * Returns the access requirements a route adds to a view display.
   *
   * @param string $view_id
   *   The view ID.
   * @param string $display_id
   *   The display ID.
   *
   * @return array<string, string>
   *   Access requirements of the route other than the ones Views sets from
   *   the access plugin, keyed by requirement name. Empty when the route
   *   adds none or the display has no route.
   */
  public function getAddedRequirements(string $view_id, string $display_id): array {
    $route_names = $this->state->get('views.view_route_names', []);
    $route_name = is_array($route_names) ? ($route_names[$view_id . '.' . $display_id] ?? NULL) : NULL;
    if (!is_string($route_name)) {
      return [];
    }
    try {
      $route = $this->routeProvider->getRouteByName($route_name);
    }
    catch (RouteNotFoundException) {
      return [];
    }

    // Views sets _access, _permission or _role from the display's access
    // plugin, also on a route the view takes over (taxonomy term pages).
    // Keys without a leading underscore are path parameter patterns.
    $requirements = array_filter(
      $route->getRequirements(),
      static fn (string $key): bool => str_starts_with($key, '_') && !in_array($key, self::VIEW_REQUIREMENTS, TRUE),
      ARRAY_FILTER_USE_KEY,
    );
    return array_map('strval', $requirements);
  }

}
