<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\fir_bookings\BookingLinksTrait;
use Drupal\fir_bookings\Service\Authorizations;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Drupal\fir_bookings\Service\ControllerIdentity;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The public schedule and the controller's own dashboard.
 */
final class BookingPages extends ControllerBase {

  use BookingLinksTrait;

  public function __construct(
    private readonly BookingManager $manager,
    private readonly Stations $stations,
    private readonly ControllerIdentity $identity,
    private readonly Authorizations $authorizations,
    private readonly Compliance $compliance,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('fir_bookings.manager'),
      $container->get('fir_bookings.stations'),
      $container->get('fir_bookings.identity'),
      $container->get('fir_bookings.authorizations'),
      $container->get('fir_bookings.compliance'),
    );
  }

  /**
   * Access check: staff, or the controller who owns the booking.
   */
  public function manageAccess(AccountInterface $account, int|string $booking_id): AccessResultInterface {
    $booking = $this->manager->load((int) $booking_id);
    return AccessResult::allowedIf($booking && $this->manager->canManage($booking, $account))->setCacheMaxAge(0);
  }

  /**
   * Shows all upcoming bookings.
   */
  public function schedule(): array {
    $this->manager->sync();
    $rows = [];
    foreach ($this->manager->loadUpcoming() as $booking) {
      $row = $this->publicRow($booking);
      $row['links'] = $this->manager->canManage($booking, $this->currentUser())
        ? $this->links($booking, 'fir_bookings.schedule')
        : [];
      $rows[] = $row;
    }
    return [
      'clock' => ['#theme' => 'fir_bookings_clock'],
      'schedule' => [
        '#theme' => 'fir_bookings_schedule',
        '#rows' => $rows,
        '#book_url' => Url::fromRoute('fir_bookings.book'),
        '#dashboard_url' => Url::fromRoute('fir_bookings.my_bookings'),
      ],
      '#attached' => ['library' => ['fir_bookings/clock', 'fir_bookings/booking_form', 'core/drupal.dialog.ajax']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Provides the public schedule to the homepage live operations card.
   */
  public function upcomingData(): JsonResponse {
    $this->manager->sync();
    $bookings = array_map($this->publicRow(...), $this->manager->loadUpcoming());
    $response = new JsonResponse(['bookings' => $bookings]);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Shows the current controller's bookings, record and resources.
   */
  public function myBookings(): array {
    $user = $this->entityTypeManager()->getStorage('user')->load($this->currentUser()->id());
    $cid = $this->identity->getCid($user);
    if ($cid === NULL) {
      return [
        '#markup' => $this->t('Your account has no VATSIM CID, so your bookings cannot be shown.'),
        '#cache' => ['max-age' => 0],
      ];
    }
    $config = $this->config('fir_bookings.settings');
    $authorization = $this->authorizations->loadActive($cid);
    $history = $this->compliance->history($cid, 100);
    return [
      '#theme' => 'fir_bookings_dashboard',
      '#name' => $this->identity->getName($user) ?? $user->getDisplayName(),
      '#cid' => $cid,
      '#authorization' => $authorization ? [
        'type' => $authorization->type,
        'expires' => $authorization->expires ? gmdate('F j, Y H:i\z', (int) $authorization->expires) : NULL,
        'positions' => array_map($this->stations->displayName(...), $authorization->positions),
      ] : NULL,
      '#stats' => $this->compliance->stats($history),
      '#compliance_history' => array_map(fn(object $record): array => [
        'callsign' => $this->stations->displayName($record->callsign),
        'status' => Compliance::labels()[$record->status] ?? $record->status,
        'start' => $record->start_time === NULL ? NULL : (int) $record->start_time,
        'end' => $record->end_time === NULL ? NULL : (int) $record->end_time,
        'checked_at' => (int) $record->checked_at,
        'online' => Compliance::describeOnline($record),
      ], $history),
      '#upcoming' => array_map(fn(object $booking): array => $this->row($booking) + [
        'links' => $this->links($booking, 'fir_bookings.my_bookings'),
      ], $this->manager->loadUpcomingByCid($cid)),
      '#past' => array_map($this->row(...), $this->manager->loadPastByCid($cid)),
      '#resources' => $config->get('resources_enabled') ? $this->resources($config->get('resources') ?? []) : [],
      '#fir_names' => implode(' / ', $this->stations->subdivisions()),
      '#book_url' => Url::fromRoute('fir_bookings.book'),
      '#attached' => ['library' => ['fir_bookings/dashboard', 'fir_bookings/booking_form', 'core/drupal.dialog.ajax']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Returns the template variables of a booking.
   */
  private function row(object $booking): array {
    return [
      'callsign' => $this->stations->displayName($booking->callsign),
      'start' => (int) $booking->start_time,
      'end' => (int) $booking->end_time,
      'hours' => number_format(($booking->end_time - $booking->start_time) / 3600, 1),
    ];
  }

  /**
   * Returns only the information shown on the public schedule.
   */
  private function publicRow(object $booking): array {
    $row = $this->row($booking);
    // The public only sees first names, never a controller's CID.
    $row['controller'] = $booking->controller_name ? strtok($booking->controller_name, ' ') : (string) $this->t('Unknown');
    return $row;
  }

  /**
   * Returns renderable Edit and Cancel links.
   */
  private function links(object $booking, string $return_route): array {
    return array_map(
      fn(array $link): array => [
        '#type' => 'link',
        '#title' => $link['title'],
        '#url' => $link['url'],
        '#attributes' => $link['attributes'],
      ],
      $this->bookingLinks($booking, $return_route),
    );
  }

  /**
   * Returns the resources that have a URL.
   */
  private function resources(array $resources): array {
    $resources = array_filter($resources, fn(array $resource): bool => !empty($resource['url']));
    return array_map(fn(array $resource): array => [
      'url' => str_starts_with($resource['url'], '/') ? Url::fromUserInput($resource['url']) : Url::fromUri($resource['url']),
    ] + $resource, $resources);
  }

}
