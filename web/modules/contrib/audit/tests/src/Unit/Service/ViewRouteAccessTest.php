<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\Service\ViewRouteAccess;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Route;

/**
 * Unit tests for the ViewRouteAccess service.
 *
 * @coversDefaultClass \Drupal\audit\Service\ViewRouteAccess
 * @group audit
 */
#[Group('audit')]
class ViewRouteAccessTest extends UnitTestCase {

  /**
   * Tests the requirements a route adds to a view display.
   *
   * @param string|null $route_name
   *   The route serving the display, as stored in views.view_route_names.
   * @param array<string, string>|null $requirements
   *   The route requirements, or NULL if the route does not exist.
   * @param array<string, string> $expected
   *   The expected added requirements.
   *
   * @covers ::getAddedRequirements
   * @dataProvider addedRequirementsProvider
   */
  #[DataProvider('addedRequirementsProvider')]
  public function testGetAddedRequirements(?string $route_name, ?array $requirements, array $expected): void {
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->with('views.view_route_names')
      ->willReturn($route_name === NULL ? [] : ['my_view.page_1' => $route_name]);
    // A stub: the route provider is not called when no route serves the view.
    $route_provider = $this->createStub(RouteProviderInterface::class);
    $route_provider->method('getRouteByName')
      ->willReturnCallback(function (string $name) use ($route_name, $requirements): Route {
        if ($requirements === NULL || $name !== $route_name) {
          throw new RouteNotFoundException();
        }
        return new Route('/path', [], $requirements);
      });

    $service = new ViewRouteAccess($state, $route_provider);

    $this->assertSame($expected, $service->getAddedRequirements('my_view', 'page_1'));
  }

  /**
   * Data provider for testGetAddedRequirements().
   *
   * @return array<string, array{string|null, array<string, string>|null, array<string, string>}>
   *   The route name, its requirements and the added requirements.
   */
  public static function addedRequirementsProvider(): array {
    return [
      'no route' => [NULL, [], []],
      'missing route' => ['view.my_view.page_1', NULL, []],
      'view route with its own access' => [
        'view.my_view.page_1',
        ['_access' => 'TRUE', '_format' => 'html'],
        [],
      ],
      'view route with a permission' => [
        'view.my_view.page_1',
        ['_permission' => 'access content'],
        [],
      ],
      'view route with an added custom access' => [
        'view.my_view.page_1',
        ['_permission' => 'access content', '_custom_access' => 'scheduler.access_check::access'],
        ['_custom_access' => 'scheduler.access_check::access'],
      ],
      'replacing route with entity access' => [
        'entity.commerce_promotion_coupon.collection',
        ['_format' => 'html', '_entity_access' => 'commerce_promotion.update'],
        ['_entity_access' => 'commerce_promotion.update'],
      ],
      'route taken over by the view' => [
        'entity.taxonomy_term.canonical',
        ['_permission' => 'access content', 'taxonomy_term' => '\d+'],
        [],
      ],
    ];
  }

}
