<?php

declare(strict_types=1);

namespace Drupal\Tests\easy_breadcrumb\Kernel;

use Drupal\Core\Routing\NullRouteMatch;
use Drupal\easy_breadcrumb\EasyBreadcrumbConstants;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Easy Breadcrumb hook implementations.
 *
 * The hooks are invoked through the module handler, so that the test covers
 * the hook classes on Drupal 11 and later, and the procedural functions that
 * call them on Drupal 10.
 *
 * @group easy_breadcrumb
 */
#[Group('easy_breadcrumb')]
#[RunTestsInSeparateProcesses]
final class EasyBreadcrumbHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'easy_breadcrumb',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * Tests hook_help() without the Filter and Markdown modules.
   */
  public function testHelp(): void {
    $module_handler = $this->container->get('module_handler');
    $route_match = new NullRouteMatch();

    $help = (string) $module_handler->invoke('easy_breadcrumb', 'help', ['help.page.easy_breadcrumb', $route_match]);
    $this->assertStringStartsWith('<pre>', $help);
    $this->assertStringContainsString('Easy Breadcrumb', $help);
    $this->assertStringContainsString('https://www.drupal.org/docs/contributed-modules/easy-breadcrumb', $help);

    $this->assertNull($module_handler->invoke('easy_breadcrumb', 'help', ['help.page.system', $route_match]));
  }

  /**
   * Tests that updating a term invalidates the cache tags of its children.
   */
  public function testTaxonomyTermUpdate(): void {
    // The description field of a term needs the Filter module on Drupal 12.
    $this->enableModules(['filter']);
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('user');
    $this->installConfig(['easy_breadcrumb']);

    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $parent = Term::create(['vid' => 'tags', 'name' => 'Parent']);
    $parent->save();
    $child = Term::create(['vid' => 'tags', 'name' => 'Child', 'parent' => $parent->id()]);
    $child->save();

    $tags = ['easy_breadcrumb:taxonomy_term:' . $child->id()];
    $checksum = $this->container->get('cache_tags.invalidator.checksum');

    // Nothing is invalidated while the term hierarchy option is disabled.
    $before = $checksum->getCurrentChecksum($tags);
    $parent->setName('Parent, renamed')->save();
    $this->assertSame($before, $checksum->getCurrentChecksum($tags));

    $this->config(EasyBreadcrumbConstants::MODULE_SETTINGS)
      ->set(EasyBreadcrumbConstants::TERM_HIERARCHY, TRUE)
      ->save();
    $parent->setName('Parent, renamed again')->save();
    $this->assertNotSame($before, $checksum->getCurrentChecksum($tags));
  }

}
