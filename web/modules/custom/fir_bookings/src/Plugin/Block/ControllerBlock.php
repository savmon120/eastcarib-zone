<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\fir_bookings\Service\BookingManager;
use Drupal\fir_bookings\Service\Compliance;
use Drupal\fir_bookings\Service\ControllerIdentity;
use Drupal\fir_bookings\Service\Stations;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows a controller's next booking and on-time record.
 */
#[Block(
  id: 'fir_bookings_controller',
  admin_label: new TranslatableMarkup('My ATC Bookings'),
  category: new TranslatableMarkup('FIR Bookings'),
)]
final class ControllerBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly AccountInterface $currentUser,
    private readonly BookingManager $manager,
    private readonly Stations $stations,
    private readonly ControllerIdentity $identity,
    private readonly Compliance $compliance,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('current_user'),
      $container->get('fir_bookings.manager'),
      $container->get('fir_bookings.stations'),
      $container->get('fir_bookings.identity'),
      $container->get('fir_bookings.compliance'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $cache = ['contexts' => ['user'], 'tags' => ['fir_bookings', 'user:' . $this->currentUser->id()]];
    if ($this->currentUser->isAnonymous()) {
      return ['#markup' => $this->t('Log in to view your bookings.'), '#cache' => $cache];
    }
    if (!$this->currentUser->hasPermission('book atc stations')) {
      return ['#cache' => $cache];
    }
    $cid = $this->identity->getCid($this->currentUser);
    if ($cid === NULL) {
      return ['#markup' => $this->t('Unable to determine your CID.'), '#cache' => $cache];
    }
    $now = time();
    // The booking in progress, or else the next one.
    $upcoming = $this->manager->loadUpcomingByCid($cid);
    $next = reset($upcoming);
    return [
      '#theme' => 'fir_bookings_widget',
      '#next' => $next ? [
        'callsign' => $this->stations->displayName($next->callsign),
        'start' => (int) $next->start_time,
        'end' => (int) $next->end_time,
      ] : NULL,
      '#stats' => $this->compliance->stats($this->compliance->history($cid, 100)),
      '#book_url' => Url::fromRoute('fir_bookings.book'),
      '#dashboard_url' => Url::fromRoute('fir_bookings.my_bookings'),
      // The countdown script from the dashboard.
      '#attached' => ['library' => ['fir_bookings/dashboard']],
      // Expires once the booking shown has ended. Changes to bookings clear
      // it through the fir_bookings cache tag.
      '#cache' => $cache + ($next ? ['max-age' => max(1, $next->end_time - $now)] : []),
    ];
  }

}
