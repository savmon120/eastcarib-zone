<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\fir_bookings\BookingLinksTrait;
use Drupal\fir_bookings\Form\BookingFilterForm;
use Drupal\fir_bookings\Service\Authorizations;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Drupal\fir_bookings\Service\ControllerIdentity;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * FIR staff pages.
 */
final class AdminPages extends ControllerBase {

  use BookingLinksTrait;

  /**
   * Bookings per page of the staff list.
   */
  private const PAGE_SIZE = 50;

  public function __construct(
    private readonly BookingManager $manager,
    private readonly Stations $stations,
    private readonly ControllerIdentity $identity,
    private readonly Authorizations $authorizations,
    private readonly Compliance $compliance,
    private readonly PagerManagerInterface $pagerManager,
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
      $container->get('pager.manager'),
    );
  }

  /**
   * Access check for staff who can view booking compliance history.
   */
  public function bookingsAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf(
      $account->hasPermission('administer atc bookings') || $account->hasPermission('view atc booking compliance'),
    )->cachePerPermissions();
  }

  /**
   * Access check for an individual controller's compliance history.
   */
  public function complianceAccess(AccountInterface $account, int|string $cid): AccessResultInterface {
    return $this->bookingsAccess($account);
  }

  /**
   * Lists bookings with their login status, optionally filtered.
   */
  public function bookings(Request $request): array {
    $this->manager->sync();
    $filters = BookingFilterForm::filters($request);
    if (isset($filters['status'])) {
      $bookings = $this->manager->loadFiltered($filters);
      $statuses = $this->compliance->statuses($bookings);
      $bookings = array_values(array_filter($bookings, fn(object $booking): bool => $statuses[$booking->id] === $filters['status']));
      $page = $this->pagerManager->createPager(count($bookings), self::PAGE_SIZE)->getCurrentPage();
      $bookings = array_slice($bookings, $page * self::PAGE_SIZE, self::PAGE_SIZE);
    }
    else {
      $bookings = $this->manager->loadPage(self::PAGE_SIZE, $filters);
      $statuses = $this->compliance->statuses($bookings);
    }
    // Edit, Cancel and Record status return to this page as it is now.
    $return_query = array_intersect_key($request->query->all(), array_flip([...BookingFilterForm::FILTERS, 'page']));
    $now = time();
    $rows = [];
    foreach ($bookings as $booking) {
      $links = $this->bookingLinks($booking, 'fir_bookings.admin', $return_query);
      $cid = $this->manager->ownerCid($booking);
      if ($cid !== '') {
        if ($booking->end_time >= $now && $this->currentUser()->hasPermission('administer atc bookings')) {
          $links['record'] = [
            'title' => $this->t('Record status'),
            'url' => Url::fromRoute('fir_bookings.record_status', ['booking_id' => $booking->id], [
              'query' => ['destination' => Url::fromRoute('fir_bookings.admin', [], ['query' => $return_query])->toString()],
            ]),
          ];
        }
        $links['compliance'] = $this->dialogLink($this->t('View compliance'), 'fir_bookings.compliance', ['cid' => $cid]);
      }
      $rows[] = [
        $this->stations->displayName($booking->callsign),
        $this->t('@name (@cid)', [
          '@name' => $booking->controller_name ?: $this->t('Unknown'),
          '@cid' => $this->manager->ownerCid($booking) ?: $this->t('no CID'),
        ]),
        gmdate('d-m-Y H:i\z', (int) $booking->start_time),
        gmdate('d-m-Y H:i\z', (int) $booking->end_time),
        ['data' => $this->status($statuses[$booking->id])],
        ['data' => ['#type' => 'operations', '#links' => $links]],
      ];
    }
    return [
      'filters' => $this->formBuilder()->getForm(BookingFilterForm::class),
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Callsign'), $this->t('Controller'), $this->t('Start'), $this->t('End'), $this->t('Status'), $this->t('Actions')],
        '#rows' => $rows,
        '#empty' => $filters ? $this->t('No bookings match these filters.') : $this->t('No bookings found.'),
      ],
      'pager' => ['#type' => 'pager'],
      '#attached' => ['library' => ['fir_bookings/styles', 'fir_bookings/booking_form', 'core/drupal.dialog.ajax']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Records the current status of a booking.
   */
  public function recordStatus(int|string $booking_id): RedirectResponse {
    $booking = $this->manager->load((int) $booking_id) ?? throw new NotFoundHttpException();
    $cid = $this->manager->ownerCid($booking);
    if ($cid === '' || $booking->end_time < time()) {
      $this->messenger()->addWarning($this->t('The status of this booking can no longer be checked.'));
    }
    else {
      $status = $this->compliance->liveStatus($booking);
      $this->compliance->record($booking, $status);
      $this->messenger()->addStatus($this->t('Recorded @callsign as: @status', [
        '@callsign' => $this->stations->displayName($booking->callsign),
        '@status' => Compliance::labels()[$status],
      ]));
    }
    return $this->redirect('fir_bookings.admin');
  }

  /**
   * Title callback for the compliance page.
   */
  public function complianceTitle(string $cid): TranslatableMarkup {
    return $this->t('Compliance: @name (@cid)', ['@name' => $this->identity->getNameByCid($cid) ?? $this->t('Unknown'), '@cid' => $cid]);
  }

  /**
   * Shows a controller's compliance history.
   */
  public function compliance(string $cid): array {
    $history = $this->compliance->history($cid);
    $stats = $this->compliance->stats($history);
    $labels = Compliance::labels();
    $summary = array_intersect_key($labels, array_flip(['on_time', 'early', 'late', 'no_show']));
    return [
      'stats' => [
        '#type' => 'table',
        '#header' => [...array_values($summary), $this->t('Total bookings')],
        '#rows' => [[...array_map(fn(string $status): int => $stats[$status], array_keys($summary)), $stats['total']]],
        '#access' => (bool) $history,
      ],
      'history' => [
        '#type' => 'table',
        '#header' => [$this->t('Callsign'), $this->t('Booking'), $this->t('Status'), $this->t('Time online')],
        '#rows' => array_map(fn(object $record): array => [
          $this->stations->displayName($record->callsign),
          $record->start_time === NULL
            ? $this->t('Ended before @time', ['@time' => gmdate('d-m-Y H:i\z', (int) $record->checked_at)])
            : gmdate('d-m-Y H:i', (int) $record->start_time) . ' - ' . gmdate('H:i\z', (int) $record->end_time),
          ['data' => $this->status($record->status)],
          Compliance::describeOnline($record),
        ], $history),
        '#empty' => $this->t('No compliance history found for this controller. Each booking is recorded once it has ended.'),
      ],
      '#attached' => ['library' => ['fir_bookings/styles']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Lists visitors and solo certifications.
   */
  public function whitelist(): array {
    $authorizations = $this->authorizations->loadAll();
    $staff = $this->entityTypeManager()->getStorage('user')->loadMultiple(array_unique(array_column($authorizations, 'added_by')));
    $rows = [];
    foreach ($authorizations as $authorization) {
      $expired = $this->authorizations->isExpired($authorization);
      $parameters = ['authorization_id' => $authorization->id];
      $rows[] = [
        $authorization->cid,
        $authorization->controller_name ?: $this->t('Not logged in yet'),
        $authorization->type === 'solo' ? $this->t('Solo') : $this->t('Visitor'),
        $authorization->positions ? implode(', ', array_map($this->stations->displayName(...), $authorization->positions)) : $this->t('All positions'),
        $authorization->notes,
        isset($staff[$authorization->added_by]) ? $staff[$authorization->added_by]->getDisplayName() : $this->t('Unknown'),
        gmdate('d-m-Y H:i\z', (int) $authorization->created),
        $authorization->expires ? gmdate('d-m-Y H:i\z', (int) $authorization->expires) : $this->t('Never'),
        $expired ? $this->t('Expired') : $this->t('Active'),
        [
          'data' => [
            '#type' => 'operations',
            '#links' => [
              'renew' => [
                'title' => $expired ? $this->t('Renew') : $this->t('Extend'),
                'url' => Url::fromRoute('fir_bookings.whitelist_renew', $parameters),
              ],
              'remove' => [
                'title' => $this->t('Remove'),
                'url' => Url::fromRoute('fir_bookings.whitelist_remove', $parameters),
              ],
            ],
          ],
        ],
      ];
    }
    return [
      '#type' => 'table',
      '#header' => [
        $this->t('CID'), $this->t('Name'), $this->t('Type'), $this->t('Authorized positions'), $this->t('Notes'),
        $this->t('Added by'), $this->t('Date added'), $this->t('Expires'), $this->t('Status'), $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No authorizations configured.'),
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Returns a coloured status label.
   */
  private function status(string $status): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => Compliance::labels()[$status] ?? $status,
      '#attributes' => ['class' => ['fir-status', 'fir-status--' . str_replace('_', '-', $status)]],
    ];
  }

}
