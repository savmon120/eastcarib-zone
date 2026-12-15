<?php

declare(strict_types=1);

namespace Drupal\audit\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions for the score color band and ring opacity.
 *
 * Computed in Twig functions, not in preprocess hooks, so the audit_score and
 * audit_factor templates behave the same on every supported core version.
 * Dependency-free on purpose: Twig loads every extension on each request.
 */
class AuditTwigExtension extends AbstractExtension {

  /**
   * {@inheritdoc}
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('audit_score_color', [$this, 'scoreColorState']),
      new TwigFunction('audit_score_opacity', [$this, 'scoreOpacity']),
    ];
  }

  /**
   * Maps a numeric score to its Lighthouse-style color state.
   *
   * Single source of truth for the score → color-band mapping shared by the
   * audit_score and audit_factor components. The concrete colors for each state
   * live in css/audit-admin.css (.audit-score--{state} and
   * .audit-factor--{state}).
   *
   * @param int|float|string|null $score
   *   The score value (0–100, can be negative); NULL counts as 0.
   *
   * @return string
   *   One of: 'negative', 'good', 'average', 'poor'.
   */
  public function scoreColorState(int|float|string|null $score): string {
    $score = (float) ($score ?? 0);
    return match (TRUE) {
      $score < 0 => 'negative',
      $score >= 90 => 'good',
      $score >= 50 => 'average',
      default => 'poor',
    };
  }

  /**
   * Maps a score to its intra-band ring opacity (0.45 → 1.0).
   *
   * Single source of truth for the opacity ramp of the score circle. The solid
   * end (1.0) anchors at each band's "most characteristic" score: 100 for good,
   * and the band's lower edge for average / poor. Keeps the ring intensity
   * identical to the project's custom score components.
   *
   * @param int|float|string|null $score
   *   The score value (0–100, can be negative); NULL counts as 0.
   *
   * @return float
   *   A fill/stroke opacity between 0.45 and 1.0.
   */
  public function scoreOpacity(int|float|string|null $score): float {
    $score = (float) ($score ?? 0);
    // Negative scores are painted flat (solid black).
    if ($score < 0) {
      return 1.0;
    }
    $green = 90;
    $amber = 50;
    if ($score >= $green) {
      $min = $green;
      $max = 100;
      $inverted = FALSE;
    }
    elseif ($score >= $amber) {
      $min = $amber;
      $max = $green - 1;
      $inverted = TRUE;
    }
    else {
      $min = 0;
      $max = $amber - 1;
      $inverted = TRUE;
    }
    if ($max <= $min) {
      return 1.0;
    }
    $ratio = ($score - $min) / ($max - $min);
    if ($inverted) {
      $ratio = 1 - $ratio;
    }
    return round(0.45 + $ratio * (1 - 0.45), 2);
  }

}
