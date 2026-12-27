<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Bookable stations, the FIR each belongs to, and their rating requirements.
 */
final class Stations {

  /**
   * Callsign format: anything ending in a known position suffix.
   */
  public const CALLSIGN_PATTERN = '/^[A-Z0-9_-]{1,16}_(RMP|DEL|GND|TWR|APP|DEP|CTR|FSS)$/';

  /**
   * VATSIM rating names by ID.
   */
  public const RATINGS = [2 => 'S1', 3 => 'S2', 4 => 'S3', 5 => 'C1'];

  /**
   * Minimum rating ID by position suffix.
   */
  private const REQUIRED_RATING = [
    'DEL' => 2, 'GND' => 2, 'RMP' => 2,
    'TWR' => 3,
    'APP' => 4, 'DEP' => 4,
    'CTR' => 5, 'FSS' => 5,
  ];

  /**
   * Sort order of positions within an airport.
   */
  private const SORT = [
    'DEL' => 1, 'GND' => 2, 'RMP' => 2, 'TWR' => 3,
    'APP' => 4, 'DEP' => 4, 'CTR' => 5, 'FSS' => 5,
  ];

  /**
   * Stations booked under one callsign but displayed as another.
   */
  private const DISPLAY = ['TNCA_GND' => 'TNCA_RMP'];

  public function __construct(private readonly ConfigFactoryInterface $configFactory) {}

  /**
   * Returns subdivision codes keyed by station callsign, sorted for display.
   */
  public function all(): array {
    $stations = array_column(
      $this->configFactory->get('fir_bookings.settings')->get('stations') ?? [],
      'subdivision',
      'callsign',
    );
    uksort($stations, function (string $a, string $b): int {
      return [strtok($a, '_'), self::SORT[$this->suffix($a)] ?? 99, $a]
        <=> [strtok($b, '_'), self::SORT[$this->suffix($b)] ?? 99, $b];
    });
    return $stations;
  }

  /**
   * Returns display names keyed by callsign, for select and checkbox elements.
   */
  public function options(): array {
    $callsigns = array_keys($this->all());
    return array_combine($callsigns, array_map($this->displayName(...), $callsigns));
  }

  /**
   * Returns subdivision names keyed by code.
   */
  public function subdivisions(): array {
    return array_column($this->configFactory->get('fir_bookings.settings')->get('subdivisions') ?? [], 'name', 'code');
  }

  /**
   * Returns the callsign shown to people.
   */
  public function displayName(string $callsign): string {
    return self::DISPLAY[$callsign] ?? $callsign;
  }

  /**
   * Returns the airport or FIR part of a callsign, such as TNCA.
   */
  public function airport(string $callsign): string {
    return strtoupper((string) strtok($callsign, '_'));
  }

  /**
   * Returns the position suffix, such as TWR.
   */
  public function suffix(string $callsign): string {
    return strtoupper(substr((string) strrchr($callsign, '_'), 1));
  }

  /**
   * Returns the minimum VATSIM rating ID for a station.
   */
  public function requiredRating(string $callsign): int {
    return self::REQUIRED_RATING[$this->suffix($callsign)] ?? 2;
  }

}
