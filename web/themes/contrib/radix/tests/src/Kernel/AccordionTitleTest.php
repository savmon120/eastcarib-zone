<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the accordion component with a title.
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class AccordionTitleTest extends RadixKernelTestBase {

  /**
   * Tests that the accordion renders with and without a title and link.
   *
   * @param array<string, mixed> $props
   *   Extra accordion props.
   */
  #[DataProvider('providerTitle')]
  public function testTitle(array $props): void {
    $html = $this->renderBuild([
      '#type' => 'component',
      '#component' => 'radix:accordion',
      '#props' => $props + [
        'id' => 'acc',
        'items' => [['title' => 'One', 'content' => 'Content one']],
      ],
    ]);
    self::assertStringContainsString('Content one', $html);
    if (isset($props['title'])) {
      self::assertStringContainsString($props['title'], $html);
    }
  }

  /**
   * Data provider.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   The test cases.
   */
  public static function providerTitle(): array {
    return [
      'no title' => [[]],
      'title, no link' => [['title' => 'Accordion title']],
      'title, empty link' => [['title' => 'Accordion title', 'title_link' => '']],
      'title with link' => [['title' => 'Accordion title', 'title_link' => 'https://example.com']],
    ];
  }

}
