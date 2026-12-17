<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the item-list template of the starterkit.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class StarterkitItemListTemplateTest extends RadixKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'radix_starterkit_test'];

  /**
   * Tests a titled list with a list style.
   */
  public function testTitledListStyle(): void {
    $build = [
      '#theme' => 'item_list',
      '#title' => 'Errors',
      '#items' => ['Name', 'Email'],
      '#context' => ['list_style' => 'comma-list'],
    ];
    $output = $this->renderItemList($build);

    // The list style class of core is added, like in core's template.
    self::assertStringContainsString('<ul class="item-list__comma-list">', $output);
    // The heading component does not write into the list's attributes.
    self::assertStringNotContainsString('<ul data-component-id', $output);
    self::assertStringContainsString('Errors', $output);
    self::assertStringContainsString('<li>Name</li><li>Email</li>', $output);
    // Core's library styles the list style class.
    self::assertContains('core/drupal.item-list', $build['#attached']['library']);
  }

  /**
   * Tests that the classes of the list and its items are kept.
   */
  public function testAttributesPassThrough(): void {
    $items = [];
    foreach (['Name', 'Email'] as $value) {
      $items[] = [
        '#markup' => $value,
        '#wrapper_attributes' => ['class' => ['nav-link']],
      ];
    }
    $build = [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => ['nav', 'nav-pills']],
    ];
    $output = $this->renderItemList($build);

    self::assertStringContainsString('<ul class="nav nav-pills">', $output);
    self::assertStringContainsString('<li class="nav-link">Name</li>', $output);
  }

  /**
   * Renders an item list with whitespace between tags removed.
   *
   * @param array<string|int, mixed> $build
   *   The render array. It receives the bubbled metadata.
   *
   * @return string
   *   The rendered markup.
   */
  private function renderItemList(array &$build): string {
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);
    return preg_replace('/>\s+</', '><', $output) ?? '';
  }

}
