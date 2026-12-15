<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

/**
 * Weighted average of score factors, shared by the score services.
 */
trait WeightedScoreTrait {

  /**
   * Calculates the weighted average score from factors.
   *
   * @param array<string, array<string, mixed>> $factors
   *   The factors array with 'score' and 'weight' for each factor.
   *
   * @return int
   *   The weighted average score (0-100).
   */
  protected function weightedAverage(array $factors): int {
    if (empty($factors)) {
      return 0;
    }

    $total_weight = 0;
    $weighted_sum = 0;

    foreach ($factors as $factor) {
      $score = $factor['score'] ?? 0;
      $weight = $factor['weight'] ?? 1;
      $weighted_sum += $score * $weight;
      $total_weight += $weight;
    }

    if ($total_weight === 0) {
      return 0;
    }

    return (int) round($weighted_sum / $total_weight);
  }

}
