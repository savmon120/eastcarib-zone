<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_config_checks\Unit;

use Drupal\audit_config_checks\ConfigChecksSummary;
use Drupal\audit_config_checks\Service\ConfigChecksRunner;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the value normalization and the summary value object.
 *
 * @group audit
 * @coversDefaultClass \Drupal\audit_config_checks\Service\ConfigChecksRunner
 */
#[Group('audit')]
class ConfigChecksSummaryTest extends UnitTestCase {

  /**
   * Tests the canonical representation of actual configuration values.
   *
   * @dataProvider providerActualValues
   */
  #[DataProvider('providerActualValues')]
  public function testNormalizeValue(mixed $value, string $expected): void {
    $this->assertSame($expected, ConfigChecksRunner::normalizeValue($value));
  }

  /**
   * Data provider for testNormalizeValue().
   *
   * @return array<string, array{mixed, string}>
   *   Test cases of raw value and canonical representation.
   */
  public static function providerActualValues(): array {
    return [
      'null' => [NULL, 'null'],
      'true' => [TRUE, 'true'],
      'false' => [FALSE, 'false'],
      'integer' => [21600, '21600'],
      'string' => ['hide', 'hide'],
      'padded string' => ['  hide  ', 'hide'],
      'list' => [['a', 'b'], '["a","b"]'],
    ];
  }

  /**
   * Tests the canonical representation of administrator input.
   *
   * @dataProvider providerExpectedValues
   */
  #[DataProvider('providerExpectedValues')]
  public function testNormalizeExpectedValue(string $value, string $expected): void {
    $this->assertSame($expected, ConfigChecksRunner::normalizeExpectedValue($value));
  }

  /**
   * Data provider for testNormalizeExpectedValue().
   *
   * @return array<string, array{string, string}>
   *   Test cases of typed value and canonical representation.
   */
  public static function providerExpectedValues(): array {
    return [
      'boolean literals are case-insensitive' => ['TRUE', 'true'],
      'null literal is case-insensitive' => ['Null', 'null'],
      'other values keep their case' => ['Hide', 'Hide'],
      'surrounding space is ignored' => [' hide ', 'hide'],
    ];
  }

  /**
   * Tests the counters over a run holding every status.
   */
  public function testCounters(): void {
    $summary = new ConfigChecksSummary(
      [
        self::checkResult(ConfigChecksSummary::STATUS_PASSED),
        self::checkResult(ConfigChecksSummary::STATUS_PASSED),
        self::checkResult(ConfigChecksSummary::STATUS_FAILED),
        self::checkResult(ConfigChecksSummary::STATUS_MISSING),
      ],
      new CacheableMetadata(),
    );

    $this->assertSame(2, $summary->passed());
    $this->assertCount(1, $summary->failures());
    $this->assertCount(1, $summary->missing());
    $this->assertSame(4, $summary->total());
    $this->assertSame('error', $summary->status());
  }

  /**
   * Tests the scoring formula.
   *
   * A passing check earns one point, a failing one none and a missing one
   * half: score = (passed + 0.5 * missing) / total * 100.
   *
   * @param int $passed
   *   The number of passing checks.
   * @param int $failed
   *   The number of failing checks.
   * @param int $missing
   *   The number of checks whose value does not exist.
   * @param int $expected
   *   The expected score.
   *
   * @dataProvider providerScores
   */
  #[DataProvider('providerScores')]
  public function testScore(int $passed, int $failed, int $missing, int $expected): void {
    $results = array_merge(
      array_fill(0, $passed, self::checkResult(ConfigChecksSummary::STATUS_PASSED)),
      array_fill(0, $failed, self::checkResult(ConfigChecksSummary::STATUS_FAILED)),
      array_fill(0, $missing, self::checkResult(ConfigChecksSummary::STATUS_MISSING)),
    );

    $summary = new ConfigChecksSummary($results, new CacheableMetadata());

    $this->assertSame($expected, $summary->score());
  }

  /**
   * Data provider for testScore().
   *
   * @return array<string, array{int, int, int, int}>
   *   Test cases of passed, failed and missing counts, and the score.
   */
  public static function providerScores(): array {
    return [
      'nothing declared scores full marks' => [0, 0, 0, 100],
      'everything passes' => [10, 0, 0, 100],
      'everything fails' => [0, 10, 0, 0],
      'a hundred missing values score half' => [0, 0, 100, 50],
      'half the checks fail' => [50, 50, 0, 50],
      'a missing value is half a failure' => [0, 50, 50, 25],
      'mixed run rounds to the nearest point' => [2, 1, 1, 63],
      'a single missing check' => [0, 0, 1, 50],
    ];
  }

  /**
   * Tests that missing values alone downgrade the run to a warning.
   *
   * @param array<int, string> $statuses
   *   The status of each check in the run.
   * @param string $expected
   *   The expected overall status.
   *
   * @dataProvider providerStatuses
   */
  #[DataProvider('providerStatuses')]
  public function testOverallStatus(array $statuses, string $expected): void {
    $results = array_map(static fn (string $status): array => self::checkResult($status), $statuses);

    $this->assertSame($expected, (new ConfigChecksSummary($results, new CacheableMetadata()))->status());
  }

  /**
   * Data provider for testOverallStatus().
   *
   * @return array<string, array{array<int, string>, string}>
   *   Test cases of check statuses and the resulting overall status.
   */
  public static function providerStatuses(): array {
    return [
      'nothing configured' => [[], 'success'],
      'everything matches' => [[ConfigChecksSummary::STATUS_PASSED], 'success'],
      'only missing values' => [[ConfigChecksSummary::STATUS_PASSED, ConfigChecksSummary::STATUS_MISSING], 'warning'],
      'a differing value wins over a missing one' => [
        [ConfigChecksSummary::STATUS_MISSING, ConfigChecksSummary::STATUS_FAILED],
        'error',
      ],
    ];
  }

  /**
   * Builds a check result with the given status.
   *
   * @param string $status
   *   One of the ConfigChecksSummary::STATUS_* constants.
   *
   * @return array<string, mixed>
   *   The check result.
   */
  protected static function checkResult(string $status): array {
    return [
      'status' => $status,
      'label' => new TranslatableMarkup('system.logging: error_level'),
      'expected' => 'hide',
      'actual' => 'verbose',
      'detail' => new TranslatableMarkup('Expected hide, found verbose.'),
    ];
  }

}
