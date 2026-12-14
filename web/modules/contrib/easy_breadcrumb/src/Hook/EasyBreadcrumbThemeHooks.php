<?php

declare(strict_types=1);

namespace Drupal\easy_breadcrumb\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\easy_breadcrumb\EasyBreadcrumbStructuredDataJsonLd;

/**
 * Theme hook implementations for Easy Breadcrumb.
 */
final class EasyBreadcrumbThemeHooks {

  public function __construct(
    private readonly EasyBreadcrumbStructuredDataJsonLd $structuredDataJsonLd,
  ) {}

  /**
   * Implements hook_preprocess_HOOK() for block templates.
   *
   * Attaches the breadcrumb as JSON-LD structured data to the system
   * breadcrumb block.
   */
  #[Hook('preprocess_block')]
  public function preprocessBlock(array &$variables): void {
    if ($variables['plugin_id'] != 'system_breadcrumb_block') {
      return;
    }

    if ($json_ld = $this->structuredDataJsonLd->value()) {
      $variables['#attached']['html_head'][] = [
        [
          '#tag' => 'script',
          '#attributes' => ['type' => 'application/ld+json'],
          '#value' => $json_ld,
        ],
        'easy_breadcrumb_structured_data_json_ld',
      ];
    }
  }

}
