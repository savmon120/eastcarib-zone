<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Checks whether controllers logged in for their bookings.
 *
 * While a booking runs, cron records what the live feed shows about every 15
 * minutes. These checks are a log. Once the booking has ended, one final
 * record decides its outcome, and only final records count in the history
 * and statistics.
 */
final class Compliance {

  /**
   * Default share of the booking a controller must be online for, in percent.
   */
  public const DEFAULT_MIN_ONLINE = 50;

  /**
   * Seconds either side of the start that count as on time.
   */
  private const GRACE = 900;

  /**
   * Seconds between checks of one booking, less a minute for cron jitter.
   */
  private const CHECK_INTERVAL = 840;

  /**
   * Statuses that mean the controller was online at a check.
   */
  private const ONLINE = ['early', 'on_time', 'late'];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly VatsimClient $client,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Returns status labels keyed by status.
   */
  public static function labels(): array {
    return [
      'on_time' => new TranslatableMarkup('On time'),
      'early' => new TranslatableMarkup('Early'),
      'late' => new TranslatableMarkup('Late'),
      'no_show' => new TranslatableMarkup('No show'),
      'not_logged_in' => new TranslatableMarkup('Not logged in'),
      'unknown' => new TranslatableMarkup('Unknown'),
    ];
  }

  /**
   * Decides the outcome of a booking from its checks.
   *
   * Each check is taken to hold until the next one. The outcome is the status
   * of the first check that found the controller online during the booking,
   * provided they were online for the required share of it. Otherwise it is a
   * no-show.
   *
   * @param array $checks
   *   Checks in the order they were made, each with checked_at and status.
   * @param int $start
   *   Start of the booking.
   * @param int $end
   *   End of the booking.
   * @param int $min_online
   *   Required share of the booking, in percent.
   *
   * @return array
   *   The status, and the seconds online during the booking.
   */
  public static function decide(array $checks, int $start, int $end, int $min_online): array {
    $checks = array_values(array_filter(
      $checks,
      fn(array $check): bool => $check['status'] !== 'unknown' && (int) $check['checked_at'] <= $end,
    ));
    usort($checks, fn(array $a, array $b): int => (int) $a['checked_at'] <=> (int) $b['checked_at']);
    $online = 0;
    $first = NULL;
    foreach ($checks as $i => $check) {
      if (!in_array($check['status'], self::ONLINE, TRUE)) {
        continue;
      }
      $from = max($start, (int) $check['checked_at']);
      $until = min($end, (int) ($checks[$i + 1]['checked_at'] ?? $end));
      if ($until > $from) {
        $online += $until - $from;
        $first ??= $check['status'];
      }
    }
    $attended = $first !== NULL && $online * 100 >= max(1, $end - $start) * $min_online;
    return ['status' => $attended ? $first : 'no_show', 'seconds' => $online];
  }

  /**
   * Returns the share of a booking a controller must be online for.
   */
  public function minOnline(): int {
    $value = $this->configFactory->get('fir_bookings.settings')->get('min_online_percent');
    return $value === NULL || $value === '' ? self::DEFAULT_MIN_ONLINE : max(0, min(100, (int) $value));
  }

  /**
   * Returns a booking's status according to the live data feed.
   */
  public function liveStatus(object $booking): string {
    $cid = $this->controllerCid($booking);
    if ($cid === '') {
      return 'unknown';
    }
    $online = $this->client->getOnlineControllers();
    if ($online === NULL) {
      return 'unknown';
    }
    foreach ($online as $controller) {
      if ($controller['cid'] === $cid && $controller['callsign'] === $booking->callsign) {
        return match (TRUE) {
          $controller['logon'] < $booking->start_time - self::GRACE => 'early',
          $controller['logon'] > $booking->start_time + self::GRACE => 'late',
          default => 'on_time',
        };
      }
    }
    return $this->time->getCurrentTime() >= $booking->start_time + self::GRACE ? 'no_show' : 'not_logged_in';
  }

  /**
   * Returns statuses for display, keyed by booking ID.
   *
   * Finished bookings use their outcome: the live feed can no longer tell
   * whether the controller attended. Until cron has recorded it, the outcome
   * is worked out from the checks.
   */
  public function statuses(array $bookings): array {
    $now = $this->time->getCurrentTime();
    $statuses = $ended = [];
    foreach ($bookings as $booking) {
      if ($booking->end_time < $now) {
        $ended[$booking->id] = $booking;
        $statuses[$booking->id] = 'unknown';
      }
      else {
        $statuses[$booking->id] = $this->controllerCid($booking) === '' ? 'unknown' : $this->liveStatus($booking);
      }
    }
    if ($ended) {
      [$checks, $outcomes] = $this->loadRecords(array_keys($ended));
      foreach ($ended as $id => $booking) {
        if (isset($outcomes[$id])) {
          $statuses[$id] = $outcomes[$id]->status;
        }
        elseif (isset($checks[$id])) {
          $statuses[$id] = self::decide($checks[$id], (int) $booking->start_time, (int) $booking->end_time, $this->minOnline())['status'];
        }
      }
    }
    return $statuses;
  }

  /**
   * Records a check in the compliance log.
   */
  public function record(object $booking, string $status): void {
    $this->database->insert('fir_bookings_compliance')->fields([
      'booking_id' => $booking->id,
      'cid' => $this->controllerCid($booking),
      'callsign' => $booking->callsign,
      'status' => $status,
      'checked_at' => $this->time->getCurrentTime(),
    ])->execute();
    $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
  }

  /**
   * Checks upcoming and active bookings, including delayed cron runs.
   *
   * Offline checks are recorded too, so the time online can be worked out.
   */
  public function checkCurrentBookings(): void {
    $now = $this->time->getCurrentTime();
    $bookings = $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->condition('start_time', $now + 1800, '<=')
      ->condition('end_time', $now, '>=')
      ->execute()
      ->fetchAllAssoc('id');
    $bookings = array_filter($bookings, fn(object $booking): bool => $this->controllerCid($booking) !== '');
    if (!$bookings) {
      return;
    }
    $recent = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c', ['booking_id'])
      ->condition('booking_id', array_keys($bookings), 'IN')
      ->condition('checked_at', $now - self::CHECK_INTERVAL, '>')
      ->execute()
      ->fetchCol();
    foreach (array_diff_key($bookings, array_flip($recent)) as $booking) {
      $status = $this->liveStatus($booking);
      if ($status !== 'unknown') {
        $this->record($booking, $status);
      }
    }
  }

  /**
   * Records the outcome of every ended booking that has checks but no outcome.
   *
   * Bookings cancelled before they ended have no outcome and do not count.
   *
   * @return int
   *   The number of outcomes recorded.
   */
  public function recordOutcomes(): int {
    $checks = $this->database->select('fir_bookings_compliance', 'c')
      ->where('[c].[booking_id] = [b].[id]')
      ->condition('c.final', 0);
    $checks->addExpression('1');
    $outcome = $this->database->select('fir_bookings_compliance', 'o')
      ->where('[o].[booking_id] = [b].[id]')
      ->condition('o.final', 1);
    $outcome->addExpression('1');
    $now = $this->time->getCurrentTime();
    $bookings = $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->condition('b.end_time', $now, '<')
      ->exists($checks)
      ->notExists($outcome)
      ->execute()
      ->fetchAllAssoc('id');
    if (!$bookings) {
      return 0;
    }
    $records = $this->loadRecords(array_keys($bookings))[0];
    $min_online = $this->minOnline();
    $insert = $this->database->insert('fir_bookings_compliance')
      ->fields(['booking_id', 'cid', 'callsign', 'status', 'checked_at', 'final', 'online_seconds']);
    foreach ($bookings as $id => $booking) {
      $outcome = self::decide($records[$id], (int) $booking->start_time, (int) $booking->end_time, $min_online);
      $insert->values([
        'booking_id' => $id,
        'cid' => end($records[$id])['cid'],
        'callsign' => $booking->callsign,
        'status' => $outcome['status'],
        'checked_at' => $now,
        'final' => 1,
        'online_seconds' => $outcome['seconds'],
      ]);
    }
    $insert->execute();
    $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
    return count($bookings);
  }

  /**
   * Returns a controller's most recent booking outcomes.
   *
   * Each record has the booking's start_time and end_time, or NULL for both if
   * the booking no longer exists.
   */
  public function history(string $cid, int $limit = 50): array {
    $query = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c')
      ->condition('c.cid', $cid)
      ->condition('c.final', 1)
      ->orderBy('c.checked_at', 'DESC')
      ->orderBy('c.id', 'DESC')
      ->range(0, $limit);
    $query->leftJoin('fir_bookings_booking', 'b', '[b].[id] = [c].[booking_id]');
    $query->fields('b', ['start_time', 'end_time']);
    return $query->execute()->fetchAll();
  }

  /**
   * Counts outcomes by status and adds the total and on-time percentage.
   */
  public function stats(array $history): array {
    $stats = array_merge(
      array_fill_keys(array_keys(self::labels()), 0),
      array_count_values(array_column($history, 'status')),
    );
    $stats['total'] = count($history);
    $stats['rate'] = $history ? (int) round($stats['on_time'] / count($history) * 100) : 0;
    return $stats;
  }

  /**
   * Describes the time online of an outcome, for example "45 of 60 min".
   */
  public static function describeOnline(object $record): TranslatableMarkup {
    $online = intdiv((int) $record->online_seconds, 60);
    if ($record->start_time === NULL) {
      return new TranslatableMarkup('@online min', ['@online' => $online]);
    }
    return new TranslatableMarkup('@online of @length min', [
      '@online' => $online,
      '@length' => intdiv((int) $record->end_time - (int) $record->start_time, 60),
    ]);
  }

  /**
   * Loads the checks and outcomes of bookings.
   *
   * @return array
   *   Checks as arrays grouped by booking ID, in the order they were made, and
   *   outcomes keyed by booking ID.
   */
  private function loadRecords(array $booking_ids): array {
    $records = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c', ['booking_id', 'cid', 'status', 'checked_at', 'final'])
      ->condition('booking_id', $booking_ids, 'IN')
      ->orderBy('checked_at')
      ->orderBy('id')
      ->execute();
    $checks = $outcomes = [];
    foreach ($records as $record) {
      if ($record->final) {
        $outcomes[$record->booking_id] = $record;
      }
      else {
        $checks[$record->booking_id][] = (array) $record;
      }
    }
    return [$checks, $outcomes];
  }

  /**
   * Returns the controller CID, excluding bookings owned by the service account.
   */
  private function controllerCid(object $booking): string {
    if ((string) ($booking->cid ?? '') !== '') {
      return (string) $booking->cid;
    }
    $api_cid = (string) ($booking->api_cid ?? '');
    $service_cid = (string) $this->configFactory->get('fir_bookings.settings')->get('service_cid');
    return $api_cid === $service_cid ? '' : $api_cid;
  }

}
