<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * The controller whitelist: visitors and solo certifications.
 *
 * An authorization without positions covers every position.
 */
final class Authorizations {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ControllerIdentity $identity,
  ) {}

  /**
   * Loads an authorization with its positions.
   */
  public function load(int $id): ?object {
    return $this->loadBy('id', $id);
  }

  /**
   * Loads a controller's authorization if it has not expired.
   */
  public function loadActive(string $cid): ?object {
    $authorization = $this->loadBy('cid', $cid);
    return $authorization && !$this->isExpired($authorization) ? $authorization : NULL;
  }

  /**
   * Loads every authorization, newest first.
   */
  public function loadAll(): array {
    $rows = $this->database->select('fir_bookings_authorization', 'a')
      ->fields('a')
      ->orderBy('created', 'DESC')
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAllAssoc('id');
    foreach ($rows as $row) {
      $row->positions = [];
    }
    if ($rows) {
      $positions = $this->database->select('fir_bookings_position', 'p')->fields('p')->orderBy('callsign')->execute();
      foreach ($positions as $position) {
        if (isset($rows[$position->authorization_id])) {
          $rows[$position->authorization_id]->positions[] = $position->callsign;
        }
      }
    }
    return $rows;
  }

  /**
   * Whether an authorization has expired.
   */
  public function isExpired(object $authorization): bool {
    return $authorization->expires !== NULL && $authorization->expires <= $this->time->getCurrentTime();
  }

  /**
   * Whether an authorization covers a position.
   */
  public function covers(?object $authorization, string $callsign): bool {
    return $authorization && (!$authorization->positions || in_array($callsign, $authorization->positions, TRUE));
  }

  /**
   * Adds an authorization, replacing any previous one for the same CID.
   */
  public function save(string $cid, string $type, array $positions, string $notes, ?int $expires, int $added_by): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->merge('fir_bookings_authorization')
        ->key('cid', $cid)
        ->fields([
          'type' => $type,
          'notes' => $notes,
          'added_by' => $added_by,
          'created' => $this->time->getCurrentTime(),
          'expires' => $expires,
          'controller_name' => $this->identity->getNameByCid($cid),
        ])
        ->execute();
      $id = $this->loadBy('cid', $cid)->id;
      $this->database->delete('fir_bookings_position')->condition('authorization_id', $id)->execute();
      foreach (array_unique($positions) as $callsign) {
        $this->database->insert('fir_bookings_position')
          ->fields(['authorization_id' => $id, 'callsign' => $callsign])
          ->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Changes the expiry time; NULL makes the authorization permanent.
   */
  public function setExpiry(int $id, ?int $expires): void {
    $this->database->update('fir_bookings_authorization')->fields(['expires' => $expires])->condition('id', $id)->execute();
  }

  /**
   * Updates the stored name of a whitelisted controller.
   */
  public function updateName(string $cid, string $name): void {
    $this->database->update('fir_bookings_authorization')->fields(['controller_name' => $name])->condition('cid', $cid)->execute();
  }

  /**
   * Removes an authorization and its positions.
   */
  public function delete(int $id): void {
    $this->database->delete('fir_bookings_position')->condition('authorization_id', $id)->execute();
    $this->database->delete('fir_bookings_authorization')->condition('id', $id)->execute();
  }

  /**
   * Loads an authorization by a unique column.
   */
  private function loadBy(string $column, int|string $value): ?object {
    $row = $this->database->select('fir_bookings_authorization', 'a')->fields('a')->condition($column, $value)->execute()->fetchObject();
    if (!$row) {
      return NULL;
    }
    $row->positions = $this->database->select('fir_bookings_position', 'p')
      ->fields('p', ['callsign'])
      ->condition('authorization_id', $row->id)
      ->orderBy('callsign')
      ->execute()
      ->fetchCol();
    return $row;
  }

}
