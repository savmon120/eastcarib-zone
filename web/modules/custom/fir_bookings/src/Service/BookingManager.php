<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\fir_bookings\Exception\BookingException;
use Psr\Log\LoggerInterface;

/**
 * Creates, changes, cancels and synchronises bookings.
 *
 * VATSIM is always changed first; the local table only mirrors it.
 */
final class BookingManager {

  /**
   * Default minimum notice before a booking starts, in minutes.
   */
  public const DEFAULT_NOTICE = 120;

  /**
   * Shortest notice that can be configured, in minutes.
   *
   * Compliance checks assume a booking exists before it starts.
   */
  public const NOTICE_FLOOR = 15;

  /**
   * Default minimum booking length, in minutes.
   */
  public const DEFAULT_LENGTH = 60;

  /**
   * Seconds between synchronisations with VATSIM.
   */
  private const SYNC_INTERVAL = 60;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly VatsimClient $client,
    private readonly Stations $stations,
    private readonly ControllerIdentity $identity,
    private readonly Authorizations $authorizations,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Loads a booking.
   */
  public function load(int $id): ?object {
    return $this->database->select('fir_bookings_booking', 'b')->fields('b')->condition('id', $id)->execute()->fetchObject() ?: NULL;
  }

  /**
   * Loads all bookings that have not ended.
   */
  public function loadUpcoming(): array {
    return $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->condition('end_time', $this->time->getCurrentTime(), '>=')
      ->orderBy('start_time')
      ->execute()
      ->fetchAll();
  }

  /**
   * Loads a controller's upcoming bookings.
   */
  public function loadUpcomingByCid(string $cid): array {
    return array_values(array_filter($this->loadUpcoming(), fn(object $booking): bool => $this->ownerCid($booking) === $cid));
  }

  /**
   * Loads a controller's ten most recent past bookings.
   */
  public function loadPastByCid(string $cid): array {
    return $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->condition(
        $this->database->condition('OR')
          ->condition('cid', $cid)
          ->condition(
            $this->database->condition('AND')
              ->condition('cid', '')
              ->condition('api_cid', $cid),
          ),
      )
      ->condition('end_time', $this->time->getCurrentTime(), '<')
      ->orderBy('start_time', 'DESC')
      ->range(0, 10)
      ->execute()
      ->fetchAll();
  }

  /**
   * Loads one page of bookings, latest first.
   *
   * @param int $limit
   * @param array $filters
   */
  public function loadPage(int $limit = 50, array $filters = []): array {
    return $this->filteredQuery($filters)
      ->extend(PagerSelectExtender::class)
      ->limit($limit)
      ->execute()
      ->fetchAll();
  }

  /**
   * Loads every booking that matches the filters, latest first.
   */
  public function loadFiltered(array $filters): array {
    return $this->filteredQuery($filters)->execute()->fetchAll();
  }

  /**
   * Returns every callsign that has been booked.
   */
  public function bookedCallsigns(): array {
    return $this->database->select('fir_bookings_booking', 'b')
      ->fields('b', ['callsign'])
      ->distinct()
      ->execute()
      ->fetchCol();
  }

  /**
   * Builds a query for bookings, latest first.
   *
   * @param array $filters
   */
  private function filteredQuery(array $filters): SelectInterface {
    $query = $this->database->select('fir_bookings_booking', 'b')
      ->fields('b')
      ->orderBy('b.start_time', 'DESC')
      ->orderBy('b.id', 'DESC');
    if (($filters['airport'] ?? '') !== '') {
      $query->condition('b.callsign', $this->database->escapeLike($filters['airport'] . '_') . '%', 'LIKE');
    }
    if (($filters['callsign'] ?? '') !== '') {
      $query->condition('b.callsign', $filters['callsign']);
    }
    if (($controller = $filters['controller'] ?? '') !== '') {
      $match = $query->orConditionGroup()
        ->condition('b.controller_name', '%' . $this->database->escapeLike($controller) . '%', 'LIKE');
      if (ctype_digit($controller)) {
        // The same rule as ownerCid().
        $match->condition('b.cid', $controller)
          ->condition($query->andConditionGroup()->condition('b.cid', '')->condition('b.api_cid', $controller));
      }
      $query->condition($match);
    }
    return $query;
  }

  /**
   * Returns the CID that owns a booking, or an empty string if unknown.
   *
   * Bookings made outside this site only have the CID held by VATSIM. That is
   * the controller's own, unless it is this site's service account.
   */
  public function ownerCid(object $booking): string {
    if ($booking->cid !== '') {
      return $booking->cid;
    }
    return $booking->api_cid === $this->setting('service_cid') ? '' : $booking->api_cid;
  }

  /**
   * Returns the earliest permitted booking start time.
   */
  public function minimumStartTime(): int {
    return $this->time->getCurrentTime() + $this->minNotice();
  }

  /**
   * Returns the minimum notice before a booking starts, in seconds.
   */
  public function minNotice(): int {
    return max(self::NOTICE_FLOOR, $this->wholeNumber('min_notice', self::DEFAULT_NOTICE)) * 60;
  }

  /**
   * Returns the minimum booking length, in seconds.
   */
  public function minLength(): int {
    return max(1, $this->wholeNumber('min_length', self::DEFAULT_LENGTH)) * 60;
  }

  /**
   * Returns how far ahead a booking may start, in seconds. 0 means no limit.
   */
  public function maxAdvance(): int {
    return max(0, $this->wholeNumber('max_advance_days', 0)) * 86400;
  }

  /**
   * Describes a number of seconds, for example "2 hours" or "90 minutes".
   */
  public static function describeDuration(int $seconds): string {
    if ($seconds % 86400 === 0) {
      $days = intdiv($seconds, 86400);
      return $days . ($days === 1 ? ' day' : ' days');
    }
    if ($seconds % 3600 === 0) {
      $hours = intdiv($seconds, 3600);
      return $hours . ($hours === 1 ? ' hour' : ' hours');
    }
    $minutes = intdiv($seconds, 60);
    return $minutes . ($minutes === 1 ? ' minute' : ' minutes');
  }

  /**
   * Whether an account may edit or cancel a booking.
   */
  public function canManage(object $booking, AccountInterface $account): bool {
    if ($account->hasPermission('administer atc bookings')) {
      return TRUE;
    }
    $cid = $this->identity->getCid($account);
    return $cid !== NULL && $cid === $this->ownerCid($booking);
  }

  /**
   * Books a station for the given account.
   */
  public function create(AccountInterface $account, string $callsign, int $start, int $end): void {
    $cid = $this->identity->getCid($account);
    if ($cid === NULL) {
      throw new BookingException('Your account has no VATSIM CID.');
    }
    $subdivision = $this->stations->all()[$callsign] ?? NULL;
    if ($subdivision === NULL) {
      throw new BookingException('That station is not available for booking.');
    }
    $this->validateTimes($start, $end);
    $this->validateEligibility($cid, $callsign, $subdivision);

    $this->withStationLock($callsign, function () use ($cid, $callsign, $subdivision, $start, $end): void {
      $this->validateNoOverlap($callsign, $start, $end);
      $fields = [
        'callsign' => $callsign,
        'type' => 'booking',
        'division' => $this->setting('division'),
        'subdivision' => $subdivision,
      ];
      $api_cid = $this->setting('service_cid') ?: $cid;
      $external_id = $this->client->createBooking($fields + [
        'cid' => (int) $api_cid,
        'start' => gmdate('Y-m-d H:i:s', $start),
        'end' => gmdate('Y-m-d H:i:s', $end),
      ]);
      // Merge: a sync may have imported the booking already.
      $this->database->merge('fir_bookings_booking')
        ->key('external_id', $external_id)
        ->fields($fields + [
          'cid' => $cid,
          'api_cid' => $api_cid,
          'start_time' => $start,
          'end_time' => $end,
          'controller_name' => $this->identity->getNameByCid($cid),
        ])
        ->execute();
    });
  }

  /**
   * Changes the times of a booking.
   */
  public function update(object $booking, AccountInterface $account, int $start, int $end): void {
    if (!$this->canManage($booking, $account)) {
      throw new BookingException('You can only edit your own bookings.');
    }
    if (!$booking->external_id) {
      throw new BookingException('This booking has no VATSIM booking ID.');
    }
    $this->validateTimes($start, $end);
    // Staff may move any booking, for events for example.
    if (!$account->hasPermission('administer atc bookings')) {
      if ($booking->start_time < $this->minimumStartTime()) {
        throw new BookingException(sprintf('Bookings can only be changed until %s before they start.', self::describeDuration($this->minNotice())));
      }
      $this->validateEligibility($this->ownerCid($booking), $booking->callsign, $booking->subdivision);
    }

    $this->withStationLock($booking->callsign, function () use ($booking, $start, $end): void {
      $this->validateNoOverlap($booking->callsign, $start, $end, (int) $booking->id);
      $this->client->updateBooking((int) $booking->external_id, [
        'callsign' => $booking->callsign,
        'cid' => (int) $booking->api_cid,
        'type' => $booking->type,
        'start' => gmdate('Y-m-d H:i:s', $start),
        'end' => gmdate('Y-m-d H:i:s', $end),
        'division' => $booking->division,
        'subdivision' => $booking->subdivision,
      ]);
      $this->database->update('fir_bookings_booking')
        ->fields(['start_time' => $start, 'end_time' => $end])
        ->condition('id', $booking->id)
        ->execute();
    });
  }

  /**
   * Cancels a booking. Its compliance history is kept.
   */
  public function cancel(object $booking, AccountInterface $account): void {
    if (!$this->canManage($booking, $account)) {
      throw new BookingException('You can only cancel your own bookings.');
    }
    if (!$booking->external_id) {
      throw new BookingException('This booking has no VATSIM booking ID.');
    }
    $this->client->deleteBooking((int) $booking->external_id, (int) $booking->api_cid);
    $this->database->delete('fir_bookings_booking')->condition('id', $booking->id)->execute();
    $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
  }

  /**
   * Imports bookings from VATSIM, at most once a minute.
   */
  public function sync(): void {
    $now = $this->time->getCurrentTime();
    if (!$this->client->hasApiKey()
      || $now - (int) $this->state->get('fir_bookings.last_sync', 0) < self::SYNC_INTERVAL
      || !$this->lock->acquire('fir_bookings_sync', 60)) {
      return;
    }
    // Set first, so an unreachable API does not slow every page view.
    $this->state->set('fir_bookings.last_sync', $now);
    try {
      foreach (array_keys($this->stations->subdivisions()) as $subdivision) {
        foreach ($this->client->listBookings($this->setting('division'), (string) $subdivision) as $item) {
          $this->import($item, (string) $subdivision);
        }
      }
      $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
    }
    catch (BookingException $e) {
      $this->logger->warning('Booking sync stopped: @message', ['@message' => $e->getMessage()]);
    }
    finally {
      $this->lock->release('fir_bookings_sync');
    }
  }

  /**
   * Stores one booking from the API without changing its local owner.
   */
  private function import(array $item, string $subdivision): void {
    $external_id = (int) ($item['id'] ?? 0);
    $start = strtotime(($item['start'] ?? '') . ' UTC');
    $end = strtotime(($item['end'] ?? '') . ' UTC');
    if (!$external_id || empty($item['callsign']) || !$start || !$end) {
      return;
    }
    $fields = [
      'api_cid' => (string) ($item['cid'] ?? ''),
      'callsign' => mb_substr((string) $item['callsign'], 0, 20),
      'type' => mb_substr((string) ($item['type'] ?? 'booking'), 0, 20),
      'start_time' => $start,
      'end_time' => $end,
      'division' => (string) ($item['division'] ?? $this->setting('division')),
      'subdivision' => (string) ($item['subdivision'] ?? $subdivision),
    ];
    $known_cid = (string) $this->database->select('fir_bookings_booking', 'b')
      ->fields('b', ['cid'])
      ->condition('external_id', $external_id)
      ->execute()
      ->fetchField();
    $name = $this->identity->getNameByCid($this->ownerCid((object) ['cid' => $known_cid, 'api_cid' => $fields['api_cid']]));
    if ($name !== NULL) {
      $fields['controller_name'] = $name;
    }
    $this->database->merge('fir_bookings_booking')->key('external_id', $external_id)->fields($fields)->execute();
  }

  /**
   * Checks notice and length.
   */
  private function validateTimes(int $start, int $end): void {
    if ($start < $this->minimumStartTime()) {
      throw new BookingException(sprintf('Start time must be at least %s from now.', self::describeDuration($this->minNotice())));
    }
    if ($this->maxAdvance() && $start > $this->time->getCurrentTime() + $this->maxAdvance()) {
      throw new BookingException(sprintf('Bookings can only start up to %s from now.', self::describeDuration($this->maxAdvance())));
    }
    if ($end < $start + $this->minLength()) {
      throw new BookingException(sprintf('End time must be at least %s after start time.', self::describeDuration($this->minLength())));
    }
  }

  /**
   * Checks that no other booking of the station intersects the period.
   */
  private function validateNoOverlap(string $callsign, int $start, int $end, int $ignore_id = 0): void {
    $overlaps = $this->database->select('fir_bookings_booking', 'b')
      ->condition('callsign', $callsign)
      ->condition('end_time', $start, '>')
      ->condition('start_time', $end, '<')
      ->condition('id', $ignore_id, '<>')
      ->countQuery()
      ->execute()
      ->fetchField();
    if ($overlaps) {
      throw new BookingException('Booking overlaps with an existing one.');
    }
  }

  /**
   * Checks division, subdivision, rating and whitelist rules.
   */
  private function validateEligibility(string $cid, string $callsign, string $subdivision): void {
    $authorization = $this->authorizations->loadActive($cid);
    if ($this->authorizations->covers($authorization, $callsign)) {
      // Covers visitors, and solo certifications beyond the member's rating.
      return;
    }
    if ($authorization?->type === 'visitor') {
      throw new BookingException('You are not authorized to book this position. Visitors may only book explicitly authorized positions.');
    }
    $member = $this->client->getMember($cid);
    if (($member['division_id'] ?? '') !== $this->setting('division')) {
      throw new BookingException('You must be in the VATCAR division to book a position.');
    }
    if (($member['subdivision_id'] ?? '') !== $subdivision) {
      $name = $this->stations->subdivisions()[$subdivision] ?? $subdivision;
      throw new BookingException("You must be in the $name subdivision to book this position.");
    }
    $required = $this->stations->requiredRating($callsign);
    if ((int) ($member['rating'] ?? 0) < $required) {
      throw new BookingException(sprintf('You need at least %s rating to book %s positions.', Stations::RATINGS[$required], $this->stations->suffix($callsign)));
    }
  }

  /**
   * Runs a change while no other request can change the same station.
   */
  private function withStationLock(string $callsign, callable $change): void {
    $name = 'fir_bookings:' . $callsign;
    if (!$this->lock->acquire($name, 60)) {
      $this->lock->wait($name, 20);
      if (!$this->lock->acquire($name, 60)) {
        throw new BookingException('Someone else is booking this station right now. Please try again.');
      }
    }
    try {
      $change();
      $this->cacheTagsInvalidator->invalidateTags(['fir_bookings']);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Returns a string setting.
   */
  private function setting(string $name): string {
    return (string) $this->configFactory->get('fir_bookings.settings')->get($name);
  }

  /**
   * Returns a whole-number setting, or the default if it is not saved yet.
   */
  private function wholeNumber(string $name, int $default): int {
    $value = $this->configFactory->get('fir_bookings.settings')->get($name);
    return $value === NULL || $value === '' ? $default : (int) $value;
  }

}
