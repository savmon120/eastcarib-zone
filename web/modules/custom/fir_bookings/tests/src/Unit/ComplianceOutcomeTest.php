<?php

declare(strict_types=1);

namespace Drupal\Tests\fir_bookings\Unit;

use Drupal\fir_bookings\Service\Compliance;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests how the outcome of a booking is decided from its checks.
 */
#[Group('fir_bookings')]
final class ComplianceOutcomeTest extends TestCase {

  private const START = 1735725600;

  private const END = self::START + 3600;

  /**
   * A no-show check followed by a late login counts once, as late.
   */
  public function testNoShowThenLateCountsOnceAsLate(): void {
    $outcome = $this->decide([
      [-10, 'not_logged_in'],
      [16, 'no_show'],
      [22, 'late'],
      [37, 'late'],
      [52, 'late'],
    ]);
    self::assertSame(['status' => 'late', 'seconds' => 38 * 60], $outcome);
  }

  /**
   * A late login for less than the minimum time is a no-show.
   */
  public function testShortLateLoginIsNoShow(): void {
    $outcome = $this->decide([[16, 'no_show'], [31, 'no_show'], [46, 'late']]);
    self::assertSame(['status' => 'no_show', 'seconds' => 14 * 60], $outcome);
  }

  /**
   * Logging in on time and leaving soon after is a no-show.
   */
  public function testOnTimeButLeftEarlyIsNoShow(): void {
    $outcome = $this->decide([
      [-10, 'on_time'],
      [5, 'on_time'],
      [20, 'no_show'],
      [35, 'no_show'],
      [50, 'no_show'],
    ]);
    self::assertSame(['status' => 'no_show', 'seconds' => 20 * 60], $outcome);
  }

  /**
   * Repeated online checks give one outcome for the whole booking.
   */
  public function testRepeatedChecksGiveOneOutcome(): void {
    $outcome = $this->decide([[-10, 'on_time'], [5, 'on_time'], [20, 'on_time'], [35, 'on_time'], [50, 'on_time']]);
    self::assertSame(['status' => 'on_time', 'seconds' => 3600], $outcome);
  }

  /**
   * A reconnect looks like a late login, but the first status is kept.
   */
  public function testReconnectKeepsFirstStatus(): void {
    $outcome = $this->decide([[2, 'on_time'], [17, 'late'], [32, 'late'], [47, 'late']]);
    self::assertSame(['status' => 'on_time', 'seconds' => 58 * 60], $outcome);
  }

  /**
   * An early login counts as early.
   */
  public function testEarlyLogin(): void {
    $outcome = $this->decide([[-25, 'early'], [-10, 'early'], [5, 'early'], [20, 'early'], [35, 'early'], [50, 'early']]);
    self::assertSame(['status' => 'early', 'seconds' => 3600], $outcome);
  }

  /**
   * Time online before the start does not count.
   */
  public function testOnlineOnlyBeforeStartIsNoShow(): void {
    $outcome = $this->decide([[-25, 'early'], [-10, 'not_logged_in'], [16, 'no_show'], [31, 'no_show']]);
    self::assertSame(['status' => 'no_show', 'seconds' => 0], $outcome);
  }

  /**
   * A controller who never logs in is a no-show.
   */
  public function testNeverOnlineIsNoShow(): void {
    $outcome = $this->decide([[-10, 'not_logged_in'], [16, 'no_show'], [31, 'no_show'], [46, 'no_show']]);
    self::assertSame(['status' => 'no_show', 'seconds' => 0], $outcome);
  }

  /**
   * Checks where the live feed could not be read are skipped.
   */
  public function testUnknownChecksAreIgnored(): void {
    $outcome = $this->decide([[2, 'on_time'], [17, 'unknown'], [32, 'on_time'], [47, 'on_time']]);
    self::assertSame(['status' => 'on_time', 'seconds' => 58 * 60], $outcome);
  }

  /**
   * Checks after the end do not add time online.
   */
  public function testChecksAfterEndAreIgnored(): void {
    $outcome = $this->decide([[16, 'no_show'], [31, 'no_show'], [46, 'no_show'], [65, 'late']]);
    self::assertSame(['status' => 'no_show', 'seconds' => 0], $outcome);
  }

  /**
   * Checks are sorted by time, whatever order they are given in.
   */
  public function testChecksAreSorted(): void {
    $outcome = $this->decide([[35, 'late'], [20, 'late'], [5, 'no_show'], [50, 'late']]);
    self::assertSame(['status' => 'late', 'seconds' => 40 * 60], $outcome);
  }

  /**
   * Exactly the minimum share of the booking is enough.
   */
  public function testMinimumIsInclusive(): void {
    $checks = [[5, 'no_show'], [30, 'late'], [45, 'late']];
    self::assertSame('late', $this->decide($checks, 50)['status']);
    self::assertSame('no_show', $this->decide($checks, 51)['status']);
  }

  /**
   * The statistics count each outcome once.
   */
  public function testStatsCountOutcomes(): void {
    $compliance = (new \ReflectionClass(Compliance::class))->newInstanceWithoutConstructor();
    $history = array_map(fn(string $status): object => (object) ['status' => $status], ['late', 'on_time', 'on_time', 'no_show']);
    $stats = $compliance->stats($history);
    self::assertSame(1, $stats['late']);
    self::assertSame(2, $stats['on_time']);
    self::assertSame(1, $stats['no_show']);
    self::assertSame(4, $stats['total']);
    self::assertSame(50, $stats['rate']);
  }

  /**
   * Decides a one-hour booking from checks given in minutes from the start.
   */
  private function decide(array $checks, int $min_online = 50): array {
    $checks = array_map(fn(array $check): array => [
      'checked_at' => self::START + $check[0] * 60,
      'status' => $check[1],
    ], $checks);
    return Compliance::decide($checks, self::START, self::END, $min_online);
  }

}
