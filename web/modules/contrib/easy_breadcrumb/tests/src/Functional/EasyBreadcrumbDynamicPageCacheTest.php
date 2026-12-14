<?php

declare(strict_types=1);

namespace Drupal\Tests\easy_breadcrumb\Functional;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the dynamic page cache while using Easy Breadcrumb.
 *
 * @group easy_breadcrumb
 */
#[Group('easy_breadcrumb')]
#[RunTestsInSeparateProcesses]
class EasyBreadcrumbDynamicPageCacheTest extends EasyBreadcrumbBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['easy_breadcrumb', 'block', 'dynamic_page_cache'];

  /**
   * Tests dynamic cache with Mercury theme and exception pages.
   */
  public function testDynamicPageCacheWithMercury(): void {
    // Mercury requires Drupal 11.3 or later.
    $themes = $this->container->get('extension.list.theme');
    if (version_compare(\Drupal::VERSION, '11.3', '<')) {
      $this->markTestSkipped('The Mercury theme requires Drupal 11.3 or later.');
    }

    // A theme can only be installed if the modules it depends on are
    // installed. For example, Mercury 1.0.5 depends on the CVA module.
    $mercury = $themes->get('mercury');
    if ($mercury->module_dependencies) {
      $this->container->get('module_installer')->install(array_keys($mercury->module_dependencies));
      $this->rebuildContainer();
    }
    $this->container->get('theme_installer')->install(['mercury']);
    $this->container->get('config.factory')->getEditable('system.theme')
      ->set('default', 'mercury')
      ->save();

    // Visit a 404 page to warm the cache_dynamic_page_cache table.
    $this->drupalGet('/test-404-page-1');
    $this->assertSession()->statusCodeEquals(404);

    // The table row count for cache_dynamic_page_cache before visiting a second
    // 404 page.
    $tableRowCountBefore = \Drupal::database()
      ->select('cache_dynamic_page_cache')
      ->countQuery()
      ->execute()
      ->fetchField();

    // Visit a second 404 page.
    $this->drupalGet('/test-404-page-2');
    $this->assertSession()->statusCodeEquals(404);

    // The table row count for cache_dynamic_page_cache after visiting a second
    // 404 page.
    $tableRowCountAfter = \Drupal::database()
      ->select('cache_dynamic_page_cache')
      ->countQuery()
      ->execute()
      ->fetchField();

    // Assert that the cache_dynamic_page_cache has not grown.
    $this->assertEquals($tableRowCountBefore, $tableRowCountAfter);
  }

}
