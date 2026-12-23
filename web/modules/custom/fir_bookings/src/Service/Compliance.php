<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Checks whether controllers logged in for their bookings.
 */
final class Compliance {

  /**
   * Seconds either side of the start that count as on time.
   */
  private const GRACE = 900;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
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
   * Returns a booking's status according to the live data feed.
   */
  public function liveStatus(object $booking): string {
    $online = $this->client->getOnlineControllers();
    if ($online === NULL) {
      return 'unknown';
    }
    foreach ($online as $controller) {
      if ($controller['cid'] === (string) $booking->cid && $controller['callsign'] === $booking->callsign) {
        return match (TRUE) {
          $controller['logon'] < $booking->start_time - self::GRACE => 'early',
          $controller['logon'] > $booking->start_time + self::GRACE => 'late',
          default => 'on_time',
        };
      }
    }
    return $this->time->getCurrentTime() >= $booking->start_time ? 'no_show' : 'not_logged_in';
  }

  /**
   * Returns statuses for display, keyed by booking ID.
   *
   * Finished bookings use their recorded history: the live feed can no longer
   * tell whether the controller attended.
   */
  public function statuses(array $bookings): array {
    $now = $this->time->getCurrentTime();
    $statuses = $ended = [];
    foreach ($bookings as $booking) {
      if ($booking->end_time < $now) {
        $ended[] = $booking->id;
        $statuses[$booking->id] = 'unknown';
      }
      else {
        $statuses[$booking->id] = $booking->cid === '' ? 'unknown' : $this->liveStatus($booking);
      }
    }
    if ($ended) {
      $history = $this->database->select('fir_bookings_compliance', 'c')
        ->fields('c', ['booking_id', 'status'])
        ->condition('booking_id', $ended, 'IN')
        ->orderBy('checked_at')
        ->orderBy('id')
        ->execute();
      foreach ($history as $record) {
        $statuses[$record->booking_id] = $record->status;
      }
    }
    return $statuses;
  }

  /**
   * Records a status in the compliance history.
   */
  public function record(object $booking, string $status): void {
    $this->database->insert('fir_bookings_compliance')->fields([
      'booking_id' => $booking->id,
      'cid' => $booking->cid,
      'callsign' => $booking->callsign,
      'status' => $status,
      'checked_at' => $this->time->getCurrentTime(),
    ])->execute();
    $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
  }

  /**
   * Checks bookings starting within 30 minutes either side of now.
   */
  public function checkCurrentBookings(): void {
    $now = $this->time->getCurrentTime();
    $bookings = $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->condition('start_time', [$now - 1800, $now + 1800], 'BETWEEN')
      ->condition('cid', '', '<>')
      ->execute()
      ->fetchAllAssoc('id');
    if (!$bookings) {
      return;
    }
    // One record per 15 minutes, less a minute of slack for cron jitter.
    $recent = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c', ['booking_id'])
      ->condition('booking_id', array_keys($bookings), 'IN')
      ->condition('checked_at', $now - 840, '>')
      ->execute()
      ->fetchCol();
    foreach (array_diff_key($bookings, array_flip($recent)) as $booking) {
      $status = $this->liveStatus($booking);
      if ($now >= $booking->start_time || in_array($status, ['early', 'on_time'], TRUE)) {
        $this->record($booking, $status);
      }
    }
  }

  /**
   * Returns a controller's most recent compliance records.
   */
  public function history(string $cid, int $limit = 50): array {
    return $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c')
      ->condition('cid', $cid)
      ->orderBy('checked_at', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();
  }

  /**
   * Counts records by status and adds the total and on-time percentage.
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

}
