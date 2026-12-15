<?php

declare(strict_types=1);

namespace Drupal\audit\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hook implementations of the Audit module: component definitions.
 */
class AuditThemeHooks {

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      // Collapsible section with title, score, and counters.
      'audit_section' => [
        'variables' => [
          'title' => '',
          'content' => NULL,
          'open' => FALSE,
          'severity' => NULL,
          'description' => NULL,
          'score' => NULL,
          'counters' => NULL,
          'file_types' => NULL,
        ],
        'template' => 'audit-section',
      ],
      // Unified data table with consistent styling.
      'audit_table' => [
        'variables' => [
          'headers' => [],
          'rows' => [],
          'empty' => NULL,
          'caption' => NULL,
        ],
        'template' => 'audit-table',
      ],
      // Code block with line numbers and syntax highlighting.
      'audit_code' => [
        'variables' => [
          'lines' => [],
          'highlight_line' => NULL,
          'severity' => 'error',
          'language' => NULL,
        ],
        'template' => 'audit-code',
      ],
      // Score circle (Lighthouse style).
      'audit_score' => [
        'variables' => [
          'score' => 0,
          'label' => '',
          'size' => 'large',
        ],
        'template' => 'audit-score',
      ],
      // Factor card with score and description.
      'audit_factor' => [
        'variables' => [
          'score' => 0,
          'label' => '',
          'description' => '',
          'badges' => [],
        ],
        'template' => 'audit-factor',
      ],
      // List item with icon, name, and optional description.
      'audit_item' => [
        'variables' => [
          'icon' => NULL,
          'label' => '',
          'machine_name' => NULL,
          'description' => NULL,
          'severity' => NULL,
        ],
        'template' => 'audit-item',
      ],
      // Status/info/warning/error message.
      'audit_message' => [
        'variables' => [
          'message' => '',
          'type' => 'info',
        ],
        'template' => 'audit-message',
      ],
      // Collapsible issue item for audit results.
      'audit_issue' => [
        'variables' => [
          'severity' => NULL,
          'code' => '',
          'label' => '',
          'file' => '',
          'line' => NULL,
          'description' => NULL,
          'code_snippet' => NULL,
          'tags' => [],
          'fixable' => FALSE,
          'custom_data' => [],
        ],
        'template' => 'audit-issue',
      ],
      // Explanation of an issue: problem, solution, examples, details.
      'audit_explanation' => [
        'variables' => [
          'sections' => [],
        ],
        'template' => 'audit-explanation',
      ],
      // Container for a list of audit issues.
      'audit_issue_list' => [
        'variables' => [
          'issues' => [],
          'empty' => NULL,
          'custom_filters' => NULL,
        ],
        'template' => 'audit-issue-list',
      ],
      // DruScan integration promotional banner.
      'audit_druscan_banner' => [
        'variables' => [
          'settings_url' => '',
          'druscan_url' => 'https://druscan.com',
        ],
        'template' => 'audit-druscan-banner',
      ],
    ];
  }

}
