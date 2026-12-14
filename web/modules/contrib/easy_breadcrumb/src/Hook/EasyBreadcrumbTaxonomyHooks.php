<?php

declare(strict_types=1);

namespace Drupal\easy_breadcrumb\Hook;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\easy_breadcrumb\EasyBreadcrumbConstants;
use Drupal\taxonomy\TermInterface;

/**
 * Taxonomy hook implementations for Easy Breadcrumb.
 */
final class EasyBreadcrumbTaxonomyHooks {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_update() for taxonomy terms.
   *
   * If the TERM_HIERARCHY configuration option is set, then expire the
   * breadcrumb cache for all child terms.
   */
  #[Hook('taxonomy_term_update')]
  public function taxonomyTermUpdate(TermInterface $term): void {
    $config = $this->configFactory->get(EasyBreadcrumbConstants::MODULE_SETTINGS);
    if (!$config->get(EasyBreadcrumbConstants::TERM_HIERARCHY)) {
      return;
    }

    /** @var \Drupal\taxonomy\TermStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $tags = [];
    foreach ($storage->loadTree($term->bundle(), $term->id()) as $tree_term) {
      $tags[] = 'easy_breadcrumb:taxonomy_term:' . $tree_term->tid;
    }

    if ($tags) {
      $this->cacheTagsInvalidator->invalidateTags($tags);
    }
  }

}
