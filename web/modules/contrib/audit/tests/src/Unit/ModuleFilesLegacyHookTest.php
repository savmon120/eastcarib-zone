<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards that every function in a .module file is a #[LegacyHook] shim.
 *
 * Drupal 12 flags a .module file as deprecated when it holds any function
 * without #[LegacyHook]. Pure PHP reflection, so this is a Unit test.
 *
 * @group audit
 */
#[Group('audit')]
class ModuleFilesLegacyHookTest extends UnitTestCase {

  /**
   * Tests no .module file holds a function without a legacy hook attribute.
   */
  public function testEveryModuleFunctionIsLegacyHook(): void {
    $root = dirname(__DIR__, 3);
    $files = array_merge(
      glob($root . '/*.module') ?: [],
      glob($root . '/modules/*/*.module') ?: [],
      glob($root . '/tests/modules/*/*.module') ?: [],
      glob($root . '/modules/*/tests/modules/*/*.module') ?: [],
    );
    $relative = array_map(static fn (string $file): string => substr($file, strlen($root) + 1), $files);
    $this->assertContains('audit.module', $relative);
    $this->assertContains('modules/audit_config_checks/audit_config_checks.module', $relative);
    $this->assertContains('modules/audit_health_check/audit_health_check.module', $relative);

    $allowed = [
      'Drupal\Core\Hook\Attribute\LegacyHook',
      'Drupal\Core\Hook\Attribute\LegacyRequirementsHook',
    ];
    $inspected = 0;
    $failures = [];
    foreach ($files as $file) {
      require_once $file;
      $real_path = realpath($file);
      foreach (get_defined_functions()['user'] as $name) {
        $reflection = new \ReflectionFunction($name);
        if ($reflection->getFileName() !== $real_path) {
          continue;
        }
        $inspected++;
        $names = array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->getName(), $reflection->getAttributes());
        if (array_intersect($names, $allowed) === []) {
          $failures[] = "$name() in $file has no #[LegacyHook] attribute";
        }
      }
    }

    $this->assertGreaterThan(0, $inspected);
    $this->assertSame([], $failures, implode("\n", $failures));
  }

}
