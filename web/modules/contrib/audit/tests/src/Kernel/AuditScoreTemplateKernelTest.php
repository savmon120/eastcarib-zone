<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the color and opacity wiring of the score and factor templates.
 *
 * Needs Twig and the container, so this is a Kernel test.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditScoreTemplateKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
  ];

  /**
   * Tests the factor ring opacity comes from the Twig function.
   */
  public function testFactorRingOpacity(): void {
    foreach ([96 => '0.78', 25 => '0.72'] as $score => $opacity) {
      $build = [
        '#theme' => 'audit_factor',
        '#score' => $score,
        '#label' => 'L',
        '#description' => 'D',
        '#badges' => [],
      ];
      $output = (string) \Drupal::service('renderer')->renderRoot($build);

      $this->assertStringContainsString('stroke-opacity="' . $opacity . '"', $output, 'Score ' . $score);
    }
  }

  /**
   * Tests that variables set by a preprocess function win in both templates.
   */
  public function testPreprocessValuesWin(): void {
    $twig = \Drupal::service('twig');

    $score = $twig->load('@audit/audit-score.html.twig')->render([
      'score' => 96,
      'label' => '',
      'size' => 'large',
      'color' => 'poor',
      'ring_opacity' => 0.5,
    ]);
    $this->assertStringContainsString('audit-score--poor', $score);
    $this->assertStringContainsString('stroke-opacity="0.5"', $score);
    $this->assertStringNotContainsString('audit-score--good', $score);

    $factor = $twig->load('@audit/audit-factor.html.twig')->render([
      'score' => 96,
      'label' => 'L',
      'description' => '',
      'badges' => [],
      'color' => 'poor',
      'ring_opacity' => 0.5,
    ]);
    $this->assertStringContainsString('audit-factor--poor', $factor);
    $this->assertStringContainsString('stroke-opacity="0.5"', $factor);
    $this->assertStringNotContainsString('audit-factor--good', $factor);
  }

}
