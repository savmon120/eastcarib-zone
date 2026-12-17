<?php

declare(strict_types=1);

namespace Drupal\Tests\radix\Kernel;

use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the active links and cache contexts of menus.
 *
 * @see \Drupal\radix\Hook\MenuHooks::preprocessMenu()
 */
#[Group('radix')]
#[RunTestsInSeparateProcesses]
final class MenuActiveLinkTest extends RadixKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter', 'radix_starterkit_test'];

  /**
   * Menus without query string links don't vary by URL.
   */
  public function testMenuWithoutQueryLinks(): void {
    $build = $this->menuBuild([
      'one' => Url::fromRoute('<front>'),
      'two' => Url::fromUserInput('/foo'),
    ]);
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('two', $output);
    $this->assertNotContains('url.path', $build['#cache']['contexts']);
    $this->assertNotContains('url.query_args', $build['#cache']['contexts']);
  }

  /**
   * Only the link matching the current query string is active.
   */
  public function testMenuWithQueryLinks(): void {
    $requestStack = $this->container->get('request_stack');
    $request = Request::create('/foo?type=a');
    $request->setSession($requestStack->getSession());
    $requestStack->push($request);

    $build = $this->menuBuild([
      'a' => Url::fromUserInput('/foo', ['query' => ['type' => 'a']]),
      'b' => Url::fromUserInput('/foo', ['query' => ['type' => 'b']]),
    ]);
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertContains('url.path', $build['#cache']['contexts']);
    $this->assertContains('url.query_args', $build['#cache']['contexts']);

    $this->setRawContent($output);
    $links = [];
    foreach ($this->cssSelect('a') as $link) {
      $links[(string) $link] = (string) $link['class'];
    }
    $this->assertSame(['a', 'b'], array_keys($links));
    $this->assertContains('active', explode(' ', $links['a']));
    $this->assertNotContains('active', explode(' ', $links['b']));
  }

  /**
   * Builds a main menu render array.
   *
   * @param array<string, \Drupal\Core\Url> $urls
   *   The link URLs, keyed by title.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function menuBuild(array $urls): array {
    $items = [];
    foreach ($urls as $title => $url) {
      $items[$title] = [
        'title' => $title,
        'url' => $url,
        'attributes' => new Attribute(),
        'below' => [],
        'in_active_trail' => FALSE,
        'is_expanded' => FALSE,
        'is_collapsed' => FALSE,
      ];
    }
    return [
      '#theme' => 'menu__main',
      '#menu_name' => 'main',
      '#items' => $items,
    ];
  }

}
