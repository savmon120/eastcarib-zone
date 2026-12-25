<?php

declare(strict_types=1);

namespace Drupal\fir_bookings\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Maps Drupal accounts to VATSIM CIDs and controller names.
 */
final class ControllerIdentity {

  /**
   * Users already looked up in this request, keyed by CID.
   */
  private array $users = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the account's CID, or NULL if it has none.
   *
   * Uses the configured user field, then a username that is itself a CID. It
   * never falls back to the Drupal user ID, which could be someone else's CID.
   */
  public function getCid(AccountInterface $account): ?string {
    if ($account->isAnonymous()) {
      return NULL;
    }
    $user = $account instanceof UserInterface ? $account : $this->entityTypeManager->getStorage('user')->load($account->id());
    if (!$user) {
      return NULL;
    }
    foreach ([$this->fieldValue($user, 'cid_field'), $user->getAccountName()] as $value) {
      if (preg_match('/^\d{5,10}$/', $value)) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * Returns the controller's first and last name, or NULL if unknown.
   */
  public function getName(UserInterface $user): ?string {
    $name = trim($this->fieldValue($user, 'first_name_field') . ' ' . $this->fieldValue($user, 'last_name_field'));
    return $name === '' ? NULL : $name;
  }

  /**
   * Returns the name of the site member with this CID, or NULL.
   */
  public function getNameByCid(string $cid): ?string {
    if ($cid === '') {
      return NULL;
    }
    if (!array_key_exists($cid, $this->users)) {
      $storage = $this->entityTypeManager->getStorage('user');
      $field = (string) $this->configFactory->get('fir_bookings.settings')->get('cid_field');
      $matches = isset($this->entityFieldManager->getFieldStorageDefinitions('user')[$field])
        ? $storage->loadByProperties([$field => $cid])
        : [];
      $matches = $matches ?: $storage->loadByProperties(['name' => $cid]);
      $this->users[$cid] = reset($matches) ?: NULL;
    }
    return $this->users[$cid] ? $this->getName($this->users[$cid]) : NULL;
  }

  /**
   * Reads the user field named by a setting.
   */
  private function fieldValue(UserInterface $user, string $setting): string {
    $field = (string) $this->configFactory->get('fir_bookings.settings')->get($setting);
    return $field !== '' && $user->hasField($field) ? trim((string) $user->get($field)->value) : '';
  }

}
