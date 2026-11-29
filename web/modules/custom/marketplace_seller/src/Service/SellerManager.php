<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\marketplace_seller\Entity\Seller;

/**
 * Resolves marketplace seller profiles and eligibility.
 */
final class SellerManager {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the unique seller profile belonging to a user.
   */
  public function getSellerForUser(int $userId): ?Seller {
    if ($userId <= 0) {
      return NULL;
    }

    $storage = $this->entityTypeManager
      ->getStorage('marketplace_seller');

    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user_id', $userId)
      ->range(0, 2)
      ->execute();

    if (count($ids) !== 1) {
      return NULL;
    }

    $seller = $storage->load(reset($ids));

    return $seller instanceof Seller ? $seller : NULL;
  }

  /**
   * Returns an active seller belonging to an active user.
   */
  public function getActiveSellerForUser(int $userId): ?Seller {
    $seller = $this->getSellerForUser($userId);

    if (!$seller || !$seller->isActive()) {
      return NULL;
    }

    $account = $this->entityTypeManager
      ->getStorage('user')
      ->load($userId);

    if (!$account || !$account->isActive()) {
      return NULL;
    }

    return $seller;
  }


  /**
   * Creates a pending seller application for an eligible account.
   */
  public function apply(
    \Drupal\Core\Session\AccountInterface $account,
    string $name,
    string $description,
    string $location,
    string $shippingPolicy,
  ): Seller {

    if (
      !$account->isAuthenticated()
      || !$account->hasPermission('create marketplace seller profile')
    ) {
      throw new \DomainException(
        'This account cannot apply to become a seller.'
      );
    }

    $uid = (int) $account->id();
    $name = trim($name);
    $location = trim($location);
    $description = trim($description);
    $shippingPolicy = trim($shippingPolicy);

    if ($name === '' || mb_strlen($name) > 255) {
      throw new \DomainException('Enter a valid store name.');
    }

    if ($location === '' || mb_strlen($location) > 255) {
      throw new \DomainException('Enter a valid public location.');
    }

    if (
      mb_strlen($description) > 20000
      || mb_strlen($shippingPolicy) > 20000
    ) {
      throw new \DomainException('Application text is too long.');
    }

    $database = \Drupal::database();
    $transaction = $database->startTransaction();

    $storage = $this->entityTypeManager
      ->getStorage('marketplace_seller');

    try {
      $exists = $database->select('users', 'u')
        ->fields('u', ['uid'])
        ->condition('uid', $uid)
        ->forUpdate()
        ->execute()
        ->fetchField();

      if (!$exists) {
        throw new \DomainException('Account not found.');
      }

      $userStorage = $this->entityTypeManager
        ->getStorage('user');

      $userStorage->resetCache([$uid]);
      $user = $userStorage->load($uid);

      if (!$user || !$user->isActive()) {
        throw new \DomainException(
          'An active account is required.'
        );
      }

      $count = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('user_id', $uid)
        ->count()
        ->execute();

      if ($count > 0) {
        throw new \DomainException(
          'This account already has a seller profile.'
        );
      }

      $seller = $storage->create([
        'user_id' => $uid,
        'name' => $name,
        'description' => $description,
        'location' => $location,
        'shipping_policy' => $shippingPolicy,
        'status' => Seller::STATUS_PENDING,
      ]);

      $violations = $seller->validate();

      if (count($violations) > 0) {
        throw new \DomainException(
          (string) $violations->get(0)->getMessage()
        );
      }

      $seller->save();

      unset($transaction);

      return $seller;
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }

      $storage->resetCache();

      throw $exception;
    }
  }


  /**
   * Updates the public profile of an active seller.
   */
  public function updateOwnProfile(
    \Drupal\Core\Session\AccountInterface $account,
    string $name,
    string $description,
    string $location,
    string $shippingPolicy,
  ): Seller {

    if (
      !$account->isAuthenticated()
      || !$account->hasPermission('edit own marketplace seller profile')
    ) {
      throw new \DomainException('Profile editing is unavailable.');
    }

    $name = trim($name);
    $description = trim($description);
    $location = trim($location);
    $shippingPolicy = trim($shippingPolicy);

    if ($name === '' || mb_strlen($name) > 255) {
      throw new \DomainException('Enter a valid store name.');
    }

    if ($location === '' || mb_strlen($location) > 255) {
      throw new \DomainException('Enter a valid public location.');
    }

    if (
      mb_strlen($description) > 20000
      || mb_strlen($shippingPolicy) > 20000
    ) {
      throw new \DomainException('Profile text is too long.');
    }

    $uid = (int) $account->id();
    $seller = $this->getActiveSellerForUser($uid);

    if (!$seller) {
      throw new \DomainException('An active seller profile is required.');
    }

    $id = (int) $seller->id();
    $storage = $this->entityTypeManager
      ->getStorage('marketplace_seller');

    $database = \Drupal::database();
    $transaction = $database->startTransaction();

    try {
      $exists = $database->select('marketplace_seller', 's')
        ->fields('s', ['id'])
        ->condition('id', $id)
        ->forUpdate()
        ->execute()
        ->fetchField();

      $storage->resetCache([$id]);

      $seller = $this->getActiveSellerForUser($uid);

      if (
        !$exists
        || !$seller
        || (int) $seller->id() !== $id
        || $seller->getUserId() !== $uid
      ) {
        throw new \DomainException('Seller profile is unavailable.');
      }

      $seller->set('name', $name);
      $seller->set('description', $description);
      $seller->set('location', $location);
      $seller->set('shipping_policy', $shippingPolicy);

      $violations = $seller->validate();

      if (count($violations) > 0) {
        throw new \DomainException(
          (string) $violations->get(0)->getMessage()
        );
      }

      $seller->save();

      unset($transaction);

      return $seller;
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }

      $storage->resetCache([$id]);

      throw $exception;
    }
  }

}
