<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Renders every Radix component with prop validation enabled.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class ComponentRenderTest extends RadixKernelTestBase {

  /**
   * Tests that all components render without and with empty optional props.
   *
   * Every optional prop has to accept NULL, as the templates fall back to
   * their defaults for it.
   */
  public function testComponentsRender(): void {
    $definitions = array_filter(
      $this->container->get('plugin.manager.sdc')->getDefinitions(),
      static fn(array $definition): bool => $definition['provider'] === 'radix',
    );
    self::assertNotEmpty($definitions);

    $errors = [];
    foreach ($definitions as $id => $definition) {
      $properties = $definition['props']['properties'] ?? [];
      // Required props get their default or first allowed value.
      $required = [];
      foreach ($definition['props']['required'] ?? [] as $name) {
        $required[$name] = $properties[$name]['default'] ?? $properties[$name]['enum'][0] ?? NULL;
      }
      $optional = array_diff_key($properties, $required);
      $cases = [
        'without props' => $required,
        'with NULL props' => $required + array_fill_keys(array_keys($optional), NULL),
      ];
      foreach ($cases as $case => $props) {
        $build = [
          '#type' => 'component',
          '#component' => $id,
          '#props' => $props,
        ];
        try {
          $this->renderBuild($build);
        }
        catch (\Throwable $e) {
          $errors[] = sprintf('%s (%s): %s', $id, $case, $e->getMessage());
        }
      }
    }
    self::assertSame([], $errors);
  }

}
