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
 */
final class Compliance {

  /**
   * Seconds either side of the start that count as on time.
   */
  private const GRACE = 900;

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
        $statuses[$booking->id] = $this->controllerCid($booking) === '' ? 'unknown' : $this->liveStatus($booking);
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
      'cid' => $this->controllerCid($booking),
      'callsign' => $booking->callsign,
      'status' => $status,
      'checked_at' => $this->time->getCurrentTime(),
    ])->execute();
    $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
  }

  /**
   * Checks upcoming and active bookings, including delayed cron runs.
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
    // One record per 15 minutes, less a minute of slack for cron jitter.
    $recent = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c', ['booking_id'])
      ->condition('booking_id', array_keys($bookings), 'IN')
      ->condition('checked_at', $now - 840, '>')
      ->execute()
      ->fetchCol();
    $attendance = $this->database->select('fir_bookings_compliance', 'c')
      ->fields('c', ['booking_id', 'status', 'checked_at'])
      ->condition('booking_id', array_keys($bookings), 'IN')
      ->condition('status', ['early', 'on_time', 'late', 'no_show'], 'IN')
      ->execute();
    $observed_attendance = $no_show_recorded = [];
    foreach ($attendance as $record) {
      $booking = $bookings[$record->booking_id];
      if ($record->checked_at >= $booking->start_time - self::GRACE) {
        if ($record->status === 'no_show') {
          $no_show_recorded[$record->booking_id] = TRUE;
        }
        else {
          $observed_attendance[$record->booking_id] = TRUE;
        }
      }
    }
    foreach (array_diff_key($bookings, array_flip($recent)) as $booking) {
      $status = $this->liveStatus($booking);
      if (in_array($status, ['early', 'on_time', 'late', 'no_show'], TRUE)) {
        if ($status === 'no_show' && (isset($observed_attendance[$booking->id]) || isset($no_show_recorded[$booking->id]))) {
          continue;
        }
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
