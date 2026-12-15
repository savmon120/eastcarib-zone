<?php

declare(strict_types=1);

namespace Drupal\audit_config_checks;

use Drupal\Core\Cache\CacheableMetadata;

/**
 * The outcome of a configuration checks run.
 *
 * Holds every evaluated check, not only the ones that went wrong, so the
 * audit report can render the full picture while the block filters it down
 * to what needs attention. Carries its own cacheability so every consumer
 * bubbles the same cache tags without knowing which objects were inspected.
 */
final class ConfigChecksSummary {

  /**
   * The expected value matches the environment.
   */
  public const STATUS_PASSED = 'passed';

  /**
   * The value exists on this environment but differs from the expected one.
   */
  public const STATUS_FAILED = 'failed';

  /**
   * The value does not exist here, so the expectation cannot be verified.
   */
  public const STATUS_MISSING = 'missing';

  /**
   * How much a missing value earns, relative to a passing check.
   *
   * An expectation pointing at a value that does not exist here is a defect
   * in the expectation itself, so it cannot score full marks; it is not as
   * bad as a value that is actively wrong either, so it earns half.
   */
  public const MISSING_WEIGHT = 0.5;

  /**
   * Constructs a ConfigChecksSummary.
   *
   * @param array<int, array<string, mixed>> $results
   *   Every evaluated check, in the order they are configured. Each entry
   *   holds 'status' (a STATUS_* constant), 'label', 'expected', 'actual'
   *   and 'detail'; all but status are strings or translatable markup.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The cache metadata of every source the run depended on.
   */
  public function __construct(
    public readonly array $results,
    public readonly CacheableMetadata $cacheability,
  ) {}

  /**
   * Returns the checks whose value differs from the expected one.
   *
   * @return array<int, array<string, mixed>>
   *   The failing checks.
   */
  public function failures(): array {
    return $this->filterByStatus(self::STATUS_FAILED);
  }

  /**
   * Returns the checks whose value does not exist on this environment.
   *
   * @return array<int, array<string, mixed>>
   *   The checks that could not be evaluated.
   */
  public function missing(): array {
    return $this->filterByStatus(self::STATUS_MISSING);
  }

  /**
   * Returns the number of checks that match the expected value.
   *
   * @return int
   *   The number of passing checks.
   */
  public function passed(): int {
    return count($this->filterByStatus(self::STATUS_PASSED));
  }

  /**
   * Returns the number of declared checks.
   *
   * @return int
   *   The number of checks that ran.
   */
  public function total(): int {
    return count($this->results);
  }

  /**
   * Returns the score of the run, as a percentage.
   *
   * Every check is worth one point: passing earns it in full, failing earns
   * nothing, missing earns MISSING_WEIGHT. A run with no checks scores 100:
   * there is nothing declared to violate.
   *
   * @return int
   *   The score, from 0 to 100.
   */
  public function score(): int {
    $total = $this->total();
    if ($total === 0) {
      return 100;
    }
    $earned = $this->passed() + count($this->missing()) * self::MISSING_WEIGHT;

    return (int) round($earned / $total * 100);
  }

  /**
   * Returns the severity of the run, for styling and messages.
   *
   * @return string
   *   'error' when something differs, 'warning' when values are only
   *   missing, 'success' when everything matches.
   */
  public function status(): string {
    if ($this->failures() !== []) {
      return 'error';
    }

    return $this->missing() !== [] ? 'warning' : 'success';
  }

  /**
   * Returns the results holding a given status.
   *
   * @param string $status
   *   One of the STATUS_* constants.
   *
   * @return array<int, array<string, mixed>>
   *   The matching results.
   */
  private function filterByStatus(string $status): array {
    return array_values(array_filter(
      $this->results,
      static fn (array $result): bool => $result['status'] === $status,
    ));
  }

}
