<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the close button component.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class CloseButtonComponentTest extends RadixKernelTestBase {

  /**
   * Renders the close button component with the given props.
   *
   * @param array<string, mixed> $props
   *   The component props.
   *
   * @return string
   *   The rendered HTML.
   */
  protected function renderCloseButton(array $props): string {
    return $this->renderBuild([
      '#type' => 'component',
      '#component' => 'radix:close-button',
      '#props' => $props,
    ]);
  }

  /**
   * Tests that a disabled close button renders a disabled button.
   */
  public function testDisabled(): void {
    $output = $this->renderCloseButton(['disabled' => TRUE]);

    self::assertMatchesRegularExpression('/<button\b[^>]*\sdisabled\b[^>]*>/', $output);
    self::assertMatchesRegularExpression('/<button\b[^>]*class="[^"]*\bbtn-close\b[^"]*\bdisabled\b/', $output);
  }

  /**
   * Tests that an enabled close button is not disabled.
   */
  public function testEnabled(): void {
    foreach ([['disabled' => FALSE], ['disabled' => NULL], []] as $props) {
      $output = $this->renderCloseButton($props);

      self::assertStringContainsString('btn-close', $output);
      self::assertDoesNotMatchRegularExpression('/<button\b[^>]*\sdisabled\b/', $output);
    }
  }

}
