<?php

declare(strict_types=1);

namespace Drupal\Tests\redirect\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\redirect\RedirectChecker;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests the redirect logic.
 *
 * @group redirect
 */
#[Group('redirect')]
class RedirectCheckerTest extends UnitTestCase {

  /**
   * Tests the can redirect check.
   */
  public function testCanRedirect() {

    $config = ['redirect.settings' => ['ignore_admin_path' => FALSE, 'access_check' => TRUE]];

    $state = $this->createMock('Drupal\Core\State\StateInterface');
    $state->expects($this->atLeastOnce())
      ->method('get')
      ->with('system.maintenance_mode')
      ->willReturn(FALSE);
    $access = $this->createStub('Drupal\Core\Access\AccessManager');
    $account = $this->createStub('Drupal\Core\Session\AccountInterface');
    $route_provider = $this->createStub('Drupal\Core\Routing\RouteProviderInterface');

    $route = new Route('/example');
    $route_provider
      ->method('getRouteByName')
      ->willReturn($route);

    $access
      ->method('checkNamedRoute')
      ->willReturnMap([
        ['denied_route', [], $account, FALSE, FALSE],
        ['allowed_route', [], $account, FALSE, TRUE],
      ]);

    $checker = new RedirectChecker($this->getConfigFactoryStub($config), $state, $access, $account, $route_provider);

    // All fine - we can redirect.
    $request = $this->getRequest('index.php', 'GET');
    $this->assertTrue($checker->canRedirect($request), 'Can redirect');

    // The script name is not index.php.
    $request = $this->getRequest('statistics.php', 'GET');
    $this->assertFalse($checker->canRedirect($request), 'Cannot redirect script name not index.php');

    // The request method is not GET.
    $request = $this->getRequest('index.php', 'POST');
    $this->assertFalse($checker->canRedirect($request), 'Cannot redirect other than GET method');

    // Route access check, deny access.
    $request = $this->getRequest('index.php', 'GET');
    $this->assertFalse($checker->canRedirect($request, 'denied_route'), 'Can not redirect');

    // Route access check, allow access.
    $request = $this->getRequest('index.php', 'GET');
    $this->assertTrue($checker->canRedirect($request, 'allowed_route'), 'Can redirect');

    // Check destination parameter.
    $request = $this->getRequest('index.php', 'GET', [], ['destination' => 'paradise']);
    $this->assertFalse($checker->canRedirect($request), 'Cannot redirect');

    // Maintenance mode is on.
    $state = $this->createMock('Drupal\Core\State\StateInterface');
    $state->expects($this->any())
      ->method('get')
      ->with('system.maintenance_mode')
      ->willReturn(TRUE);

    $checker = new RedirectChecker($this->getConfigFactoryStub($config), $state, $access, $account, $route_provider);

    $request = $this->getRequest('index.php', 'GET');
    $this->assertFalse($checker->canRedirect($request), 'Cannot redirect if maintenance mode is on');

    // Maintenance mode is on, but user has access to view site in maintenance mode.
    $accountWithMaintenanceModeAccess = $this->createMock('Drupal\Core\Session\AccountInterface');
    $accountWithMaintenanceModeAccess->expects($this->any())
      ->method('hasPermission')
      ->with('access site in maintenance mode')
      ->willReturn(TRUE);

    $checker = new RedirectChecker($this->getConfigFactoryStub($config), $state, $access, $accountWithMaintenanceModeAccess, $route_provider);

    $request = $this->getRequest('index.php', 'GET');
    $this->assertTrue($checker->canRedirect($request), 'Redirect should have worked, user has maintenance mode access.');

    // We are at a admin path.
    $state = $this->createMock('Drupal\Core\State\StateInterface');
    $state->expects($this->any())
      ->method('get')
      ->with('system.maintenance_mode')
      ->willReturn(FALSE);

    // $checker = new RedirectChecker($this->getConfigFactoryStub($config), $state);
    //
    // $route = $this->getMockBuilder('Symfony\Component\Routing\Route')->disableOriginalConstructor()->getMock();
    // $route->expects($this->any())
    // ->method('getOption')
    // ->with('_admin_route')
    // ->will($this->returnValue('system.admin_config_search'));
    //
    // $request = $this->getRequestStub('index.php', 'GET', array(RouteObjectInterface::ROUTE_OBJECT => $route));
    // $this->assertFalse($checker->canRedirect($request), 'Cannot redirect if we are requesting a admin path');
    //
    // // We are at admin path with ignore_admin_path set to TRUE.
    // $config['redirect.settings']['ignore_admin_path'] = TRUE;
    // $checker = new RedirectChecker($this->getConfigFactoryStub($config), $state);
    //
    // $request = $this->getRequestStub('index.php', 'GET',
    // array(RouteObjectInterface::ROUTE_OBJECT => $route));
    // $this->assertTrue($checker->canRedirect($request), 'Can redirect a admin with ignore_admin_path set to TRUE');
  }

  /**
   * Builds the request object.
   *
   * @param string $script_name
   *   The result of the getScriptName() method.
   * @param string $method
   *   The request method.
   * @param array $attributes
   *   Attributes to be passed into request->attributes.
   * @param array $query
   *   Query parameter to be passed into request->query.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   Request object.
   */
  protected function getRequest($script_name, $method, array $attributes = [], array $query = []): Request {
    $request = Request::create('/', $method);
    $request->server->set('SCRIPT_NAME', $script_name);
    $request->query->replace($query);
    $request->attributes->replace($attributes);

    return $request;
  }

}
