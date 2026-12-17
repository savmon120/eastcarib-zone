<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Theme\Component\ComponentValidator;
use Drupal\KernelTests\KernelTestBase;

/**
 * Base class for kernel tests rendering with Radix as the default theme.
 *
 * Component props are validated like on Drupal 11.5 and later.
 *
 * @see \Drupal\Tests\radix\Kernel\StrictComponentValidator
 */
abstract class RadixKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition(ComponentValidator::class)->setClass(StrictComponentValidator::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['radix']);
    $this->config('system.theme')->set('default', 'radix')->save();
  }

  /**
   * Renders a render array.
   *
   * @param array<string|int, mixed> $build
   *   The render array.
   *
   * @return string
   *   The rendered HTML.
   */
  protected function renderBuild(array $build): string {
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
