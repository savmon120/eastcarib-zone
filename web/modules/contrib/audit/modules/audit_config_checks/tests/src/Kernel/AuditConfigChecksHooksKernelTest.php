<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the hooks of the config checks module that run without Navigation.
 *
 * The block alter hook is pinned by ConfigChecksBlockKernelTest and the
 * Navigation placement by the functional ConfigChecksUiTest.
 *
 * @group audit_config_checks
 * @runTestsInSeparateProcesses
 */
#[Group('audit_config_checks')]
#[RunTestsInSeparateProcesses]
class AuditConfigChecksHooksKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_config_checks',
  ];

  /**
   * Tests hook_help() answers only for the module help route.
   */
  public function testHelp(): void {
    $route_match = \Drupal::routeMatch();
    $help = \Drupal::moduleHandler()->invoke('audit_config_checks', 'help', [
      'help.page.audit_config_checks',
      $route_match,
    ]);
    $this->assertStringContainsString('Audit Config Checks compares configuration values', (string) $help);

    $other = \Drupal::moduleHandler()->invoke('audit_config_checks', 'help', ['other.route', $route_match]);
    $this->assertNull($other);
  }

  /**
   * Tests hook_modules_installed() leaves the Navigation layout alone.
   */
  public function testModulesInstalledWithoutNavigation(): void {
    $arguments = [['audit_config_checks'], FALSE];
    \Drupal::moduleHandler()->invoke('audit_config_checks', 'modules_installed', $arguments);

    $this->assertTrue($this->config('navigation.block_layout')->isNew());
  }

}
