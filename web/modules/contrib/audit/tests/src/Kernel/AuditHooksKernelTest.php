<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\audit\Service\AuditCronScheduler;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the hooks of the base module: theme, preprocess, cron, help, tabs.
 *
 * Hook dispatch and rendering need the container, so this is a Kernel test.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditHooksKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
  ];

  /**
   * Tests the theme registry holds the 11 audit theme hooks.
   */
  public function testThemeRegistry(): void {
    $expected = [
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
      'audit_table' => [
        'variables' => [
          'headers' => [],
          'rows' => [],
          'empty' => NULL,
          'caption' => NULL,
        ],
        'template' => 'audit-table',
      ],
      'audit_code' => [
        'variables' => [
          'lines' => [],
          'highlight_line' => NULL,
          'severity' => 'error',
          'language' => NULL,
        ],
        'template' => 'audit-code',
      ],
      'audit_score' => [
        'variables' => [
          'score' => 0,
          'label' => '',
          'size' => 'large',
        ],
        'template' => 'audit-score',
      ],
      'audit_factor' => [
        'variables' => [
          'score' => 0,
          'label' => '',
          'description' => '',
          'badges' => [],
        ],
        'template' => 'audit-factor',
      ],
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
      'audit_message' => [
        'variables' => [
          'message' => '',
          'type' => 'info',
        ],
        'template' => 'audit-message',
      ],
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
      'audit_explanation' => [
        'variables' => [
          'sections' => [],
        ],
        'template' => 'audit-explanation',
      ],
      'audit_issue_list' => [
        'variables' => [
          'issues' => [],
          'empty' => NULL,
          'custom_filters' => NULL,
        ],
        'template' => 'audit-issue-list',
      ],
      'audit_druscan_banner' => [
        'variables' => [
          'settings_url' => '',
          'druscan_url' => 'https://druscan.com',
        ],
        'template' => 'audit-druscan-banner',
      ],
    ];

    $registry = \Drupal::service('theme.registry')->get();
    foreach ($expected as $hook => $definition) {
      $this->assertArrayHasKey($hook, $registry);
      $this->assertSame($definition['variables'], $registry[$hook]['variables'], $hook);
      $this->assertSame($definition['template'], $registry[$hook]['template'], $hook);
    }
  }

  /**
   * Tests the score circle color state and ring opacity over a grid of scores.
   */
  public function testScoreRendering(): void {
    $grid = [
      [-5, 'negative', '1'],
      [0, 'poor', '1'],
      [25, 'poor', '0.72'],
      [49, 'poor', '0.45'],
      [50, 'average', '1'],
      [70, 'average', '0.72'],
      [89, 'average', '0.45'],
      [90, 'good', '0.45'],
      [96, 'good', '0.78'],
      [100, 'good', '1'],
    ];

    foreach ($grid as [$score, $state, $opacity]) {
      $build = [
        '#theme' => 'audit_score',
        '#score' => $score,
        '#label' => 'L',
        '#size' => 'large',
      ];
      $output = (string) \Drupal::service('renderer')->renderRoot($build);
      $this->assertStringContainsString('audit-score--' . $state, $output, "state for $score");
      $this->assertStringContainsString('stroke-opacity="' . $opacity . '"', $output, "opacity for $score");
    }
  }

  /**
   * Tests the factor card color state over a sample of scores.
   */
  public function testFactorRendering(): void {
    $grid = [
      [-5, 'negative'],
      [25, 'poor'],
      [70, 'average'],
      [96, 'good'],
    ];

    foreach ($grid as [$score, $state]) {
      $build = [
        '#theme' => 'audit_factor',
        '#score' => $score,
        '#label' => 'L',
        '#description' => 'D',
        '#badges' => [],
      ];
      $output = (string) \Drupal::service('renderer')->renderRoot($build);
      $this->assertStringContainsString('audit-factor--' . $state, $output, "state for $score");
    }
  }

  /**
   * Tests hook_cron() delegates to the cron scheduler.
   *
   * A mock expectation is the only observable here: the whole behavior of the
   * hook is the delegation.
   */
  public function testCronDelegatesToScheduler(): void {
    $scheduler = $this->createMock(AuditCronScheduler::class);
    $scheduler->expects($this->once())->method('run');
    $this->container->set('audit.cron_scheduler', $scheduler);

    \Drupal::moduleHandler()->invoke('audit', 'cron');
  }

  /**
   * Tests hook_help() answers only for the module help route.
   */
  public function testHelp(): void {
    $help = \Drupal::moduleHandler()->invoke('audit', 'help', ['help.page.audit', \Drupal::routeMatch()]);
    $this->assertStringContainsString('The Audit module provides tools for auditing', (string) $help);

    $other = \Drupal::moduleHandler()->invoke('audit', 'help', ['other.route', \Drupal::routeMatch()]);
    $this->assertNull($other);
  }

  /**
   * Tests the detail page local task is hidden from the primary tabs.
   */
  public function testMenuLocalTasksAlter(): void {
    $data = ['tabs' => [0 => ['audit.reports.detail' => 'a', 'audit.reports' => 'b']]];
    $route_name = 'audit.reports';

    \Drupal::moduleHandler()->alter('menu_local_tasks', $data, $route_name);

    $this->assertSame(['audit.reports' => 'b'], $data['tabs'][0]);
  }

}
