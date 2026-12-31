<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_auction\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Exception\BidRejectedException;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the auction bidding engine.
 */
#[Group('marketplace_auction')]
#[RunTestsInSeparateProcesses]
final class BidManagerTest extends KernelTestBase {

  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'options',
    'datetime',
    'file',
    'image',
    'media',
    'views',
    'marketplace_seller',
    'marketplace_auction',
  ];

  private int $clockTime;

  private Auction $auction;
  private User $sellerAccount;
  private User $bidderA;
  private User $bidderB;

  protected function setUp(): void {
    parent::setUp();

    // Replace the real clock with a controllable test clock.
    $this->clockTime = time();

    $clock = $this->createMock(TimeInterface::class);

    $clock->method('getCurrentTime')
      ->willReturnCallback(fn (): int => $this->clockTime);

    $clock->method('getRequestTime')
      ->willReturnCallback(fn (): int => $this->clockTime);

    $clock->method('getCurrentMicroTime')
      ->willReturnCallback(fn (): float => (float) $this->clockTime);

    $clock->method('getRequestMicroTime')
      ->willReturnCallback(fn (): float => (float) $this->clockTime);

    $this->container->set('datetime.time', $clock);


    $this->installSchema('user', ['users_data']);
    $this->installSchema('file', ['file_usage']);

    $this->installSchema(
      'marketplace_auction',
      ['marketplace_proxy_bid'],
    );

    foreach ([
      'user',
      'file',
      'media',
      'marketplace_seller',
      'marketplace_auction',
      'marketplace_bid',
      'marketplace_auction_settlement',
    ] as $entityType) {
      $this->installEntitySchema($entityType);
    }

    $this->installConfig(['system', 'user', 'filter']);

    User::create([
      'name' => 'test_admin',
      'status' => 1,
    ])->save();

    $role = Role::create([
      'id' => 'test_bidder',
      'label' => 'Test bidder',
    ]);

    $role->grantPermission('place marketplace bids');
    $role->save();

    $this->sellerAccount = $this->createAccount('seller');
    $this->bidderA = $this->createAccount('bidder_a');
    $this->bidderB = $this->createAccount('bidder_b');

    $seller = Seller::create([
      'user_id' => $this->sellerAccount->id(),
      'name' => 'Test Nursery',
      'status' => Seller::STATUS_ACTIVE,
    ]);

    $seller->save();

    $now = \Drupal::time()->getCurrentTime();

    $this->auction = Auction::create([
      'title' => 'Test Monstera',
      'seller_id' => $this->sellerAccount->id(),
      'seller_profile_id' => $seller->id(),
      'status' => Auction::STATUS_OPEN,
      'currency' => 'USD',
      'starting_price' => 2500,
      'bid_increment' => 100,
      'current_price' => 0,
      'bid_count' => 0,
      'starts_at' => $now - 60,
      'ends_at' => $now + 3600,
    ]);

    $this->auction->save();
  }

  private function createAccount(string $name): User {
    $user = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => ['test_bidder'],
    ]);

    $user->save();

    return $user;
  }

  private function placeBid(User $bidder, int $amount): void {
    \Drupal::service('marketplace_auction.bid_manager')
      ->placeBid(
        (int) $this->auction->id(),
        (int) $bidder->id(),
        $amount,
      );
  }

  private function reloadAuction(): Auction {
    $storage = \Drupal::entityTypeManager()
      ->getStorage('marketplace_auction');

    $storage->resetCache([$this->auction->id()]);

    return $storage->load($this->auction->id());
  }

  public function testBuyerAccountDiscovery(): void {
    $role = Role::load('test_bidder');
    $role->grantPermission('view marketplace auctions')->save();
    $this->container->get('router.builder')->rebuild();
    $controller = new \Drupal\marketplace_auction\Controller\AuctionController();
    $account = $this->container->get('current_user');
    $account->setAccount(new \Drupal\Core\Session\AnonymousUserSession());
    $this->config('user.settings')->set('register', 'admin_only')->save();
    $links = $controller->view($this->auction)['notice']['#items'];
    self::assertCount(1, $links);
    self::assertSame('user.login', $links[0]->getUrl()->getRouteName());
    self::assertSame('/auctions/' . $this->auction->id(), $links[0]->getUrl()->getOption('query')['destination']);
    $this->config('user.settings')->set('register', 'visitors')->save();
    $links = $controller->view($this->auction)['notice']['#items'];
    self::assertSame('user.register', $links[1]->getUrl()->getRouteName());

    $this->placeBid($this->bidderA, 2500);
    $direct = $this->auction->id();
    $proxy = $this->auction->createDuplicate();
    $proxy->set('bidding_mode', Auction::MODE_PROXY)->save();
    $this->auction = $proxy;
    $this->placeBid($this->bidderB, 10000);
    $this->placeBid($this->bidderA, 6000);
    $bids = new \Drupal\marketplace_auction\Controller\BuyerBidsController();
    $account->setAccount($this->bidderA);
    $live = new \Drupal\marketplace_auction\Controller\LiveController();
    $snapshot = fn () => json_decode($live->status(\Symfony\Component\HttpFoundation\Request::create(
      '/auction-status', 'GET', ['ids' => $direct . ',' . $proxy->id()]))->getContent(), TRUE);
    self::assertSame('leading', $snapshot()['viewer'][$direct]['position']);
    self::assertSame('outbid', $snapshot()['viewer'][$proxy->id()]['position']);
    $rows = $bids->listing()['bids']['#rows'];
    self::assertCount(2, $rows);
    self::assertSame('Outbid', (string) $rows[0][1]['data']);
    self::assertSame('Leading', (string) $rows[1][1]['data']);
    self::assertEquals($direct, $rows[1][0]->getUrl()->getRouteParameters()['marketplace_auction']);
    $account->setAccount($this->bidderB);
    self::assertCount(1, $bids->listing()['bids']['#rows']);
    $this->clockTime += 7200;
    self::assertSame('pending', $snapshot()['auctions'][$proxy->id()]['state']);
    self::assertFalse($snapshot()['viewer'][$proxy->id()]['bidAccess']);
    self::assertSame('closed', $this->container->get('marketplace_auction.lifecycle')->processAuction((int) $proxy->id()));
    self::assertSame('sold', $snapshot()['auctions'][$proxy->id()]['state']);
    self::assertSame('won', $snapshot()['viewer'][$proxy->id()]['position']);
    self::assertSame('Won', (string) $bids->listing()['bids']['#rows'][0][1]['data']);
    $account->setAccount($this->bidderA);
    self::assertSame('Lost', (string) $bids->listing()['bids']['#rows'][0][1]['data']);
    $account->setAccount($this->sellerAccount);
    self::assertSame([], $bids->listing()['bids']['#rows']);
  }

  public function testCopyHasNoBidsOrSale(): void {
    Role::load('test_bidder')->grantPermission('create marketplace auctions')->grantPermission('edit own marketplace auctions')->save();
    $manager = $this->container->get('marketplace_auction.management');
    $actor = $this->container->get('current_user');
    $this->auction->set('cultivar', 'Blue Hill')->save();
    $this->placeBid($this->bidderA, 2500);
    $actor->setAccount($this->sellerAccount);
    $copy = $manager->copyDraft((int) $this->auction->id());
    self::assertNotEquals($this->auction->id(), $copy->id());
    self::assertSame('draft', $copy->get('status')->value);
    self::assertSame('Blue Hill', $copy->get('cultivar')->value);
    self::assertSame(0, (int) $copy->get('bid_count')->value);
    self::assertTrue($copy->get('leading_bid_id')->isEmpty());
    self::assertSame(1, (int) $this->reloadAuction()->get('bid_count')->value);
    $this->clockTime += 7200;
    self::assertSame('closed', $this->processLifecycle());
    self::assertFalse($manager->canCopy($this->reloadAuction()));
    $actor->setAccount($this->bidderA);
    $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
    $manager->copyDraft((int) $copy->id());
  }

  public function testRegionRestrictionsNeedEnrollment(): void {
    $listing = $this->auction->createDuplicate();
    $listing->set('excluded_us_regions', 'WI')->save();
    $this->auction = $listing;
    $this->expectException(\Drupal\marketplace_auction\Exception\BidRejectedException::class);
    $this->expectExceptionMessage('verified shipping destination');
    $this->placeBid($this->bidderA, 2500);
  }

  public function testValidBidding(): void {
    $this->placeBid($this->bidderA, 2500);
    $this->placeBid($this->bidderB, 2600);

    $auction = $this->reloadAuction();

    $this->assertSame(
      2600,
      (int) $auction->get('current_price')->value,
    );

    $this->assertSame(
      2,
      (int) $auction->get('bid_count')->value,
    );

    $this->assertSame(2700, $auction->getMinimumBid());

    $leadingBid = $auction->get('leading_bid_id')->entity;

    $this->assertSame(
      (int) $this->bidderB->id(),
      (int) $leadingBid->get('bidder_id')->target_id,
    );
  }

  public function testBelowStartingPrice(): void {
    $this->expectException(BidRejectedException::class);
    $this->placeBid($this->bidderA, 2400);
  }

  public function testSellerCannotBid(): void {
    $this->expectException(BidRejectedException::class);
    $this->placeBid($this->sellerAccount, 2500);
  }

  public function testRejectedBidPreservesState(): void {
    $this->placeBid($this->bidderA, 2500);

    try {
      $this->placeBid($this->bidderB, 2550);
      $this->fail('Invalid bid was accepted.');
    }
    catch (BidRejectedException) {
      $auction = $this->reloadAuction();

      $this->assertSame(
        2500,
        (int) $auction->get('current_price')->value,
      );

      $this->assertSame(
        1,
        (int) $auction->get('bid_count')->value,
      );

      $count = \Drupal::entityQuery('marketplace_bid')
        ->accessCheck(FALSE)
        ->condition('auction_id', $auction->id())
        ->count()
        ->execute();

      $this->assertSame(1, (int) $count);
    }
  }


  /**
   * Creates a fresh auction fixture with committed terms.
   */
  private function replaceAuctionFixture(array $values): Auction {
    $auction = $this->reloadAuction();

    $this->assertSame(
      0,
      (int) $auction->get('bid_count')->value,
      'Fixtures must be configured before bidding.',
    );

    $replacement = $auction->createDuplicate();

    foreach ($values as $field => $value) {
      $replacement->set($field, $value);
    }

    $replacement->save();
    $this->auction = $replacement;

    return $replacement;
  }

  private function enableProxyBidding(): void {
    $this->replaceAuctionFixture([
      'bidding_mode' => Auction::MODE_PROXY,
    ]);
  }

  public function testProxyCompetition(): void {
    $this->enableProxyBidding();

    $this->placeBid($this->bidderA, 10000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      2500,
      (int) $auction->get('current_price')->value,
    );

    $this->placeBid($this->bidderB, 6000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      6100,
      (int) $auction->get('current_price')->value,
    );

    $this->assertSame(
      (int) $this->bidderA->id(),
      (int) $auction->get('leading_bid_id')->entity
        ->get('bidder_id')->target_id,
    );

    $this->placeBid($this->bidderB, 15000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      10100,
      (int) $auction->get('current_price')->value,
    );

    $this->assertSame(
      (int) $this->bidderB->id(),
      (int) $auction->get('leading_bid_id')->entity
        ->get('bidder_id')->target_id,
    );

    $this->assertSame(
      3,
      (int) $auction->get('bid_count')->value,
    );
  }

  public function testPrivateMaximumIncrease(): void {
    $this->enableProxyBidding();

    $this->placeBid($this->bidderA, 10000);
    $this->placeBid($this->bidderB, 6000);

    $before = $this->reloadAuction();
    $leadingId = (int) $before->get('leading_bid_id')->target_id;

    $this->placeBid($this->bidderA, 15000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      6100,
      (int) $auction->get('current_price')->value,
    );

    $this->assertSame(
      2,
      (int) $auction->get('bid_count')->value,
    );

    $this->assertSame(
      $leadingId,
      (int) $auction->get('leading_bid_id')->target_id,
    );

    $repository = \Drupal::service(
      'marketplace_auction.proxy_bid_repository'
    );

    $offer = $repository->getOffer(
      (int) $auction->id(),
      (int) $this->bidderA->id(),
    );

    $this->assertSame(15000, $offer['maximum']);
  }

  public function testProxyTie(): void {
    $this->enableProxyBidding();

    $this->placeBid($this->bidderA, 10000);
    $this->placeBid($this->bidderB, 10000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      10000,
      (int) $auction->get('current_price')->value,
    );

    $this->assertSame(
      (int) $this->bidderA->id(),
      (int) $auction->get('leading_bid_id')->entity
        ->get('bidder_id')->target_id,
    );
  }

  public function testProxyMaximumCannotDecrease(): void {
    $this->enableProxyBidding();

    $this->placeBid($this->bidderA, 10000);

    $this->expectException(BidRejectedException::class);

    $this->placeBid($this->bidderA, 9000);
  }

  public function testRejectedProxyBidPreservesStorage(): void {
    $this->enableProxyBidding();

    $this->placeBid($this->bidderA, 10000);

    try {
      $this->placeBid($this->bidderB, 2550);
      $this->fail('Invalid proxy bid was accepted.');
    }
    catch (BidRejectedException) {
      $repository = \Drupal::service(
        'marketplace_auction.proxy_bid_repository'
      );

      $this->assertCount(
        1,
        $repository->getOffers((int) $this->auction->id()),
      );

      $auction = $this->reloadAuction();

      $this->assertSame(
        2500,
        (int) $auction->get('current_price')->value,
      );

      $this->assertSame(
        1,
        (int) $auction->get('bid_count')->value,
      );
    }
  }



  /**
   * Configures the test auction's closing policy.
   */
  private function configureSoftClose(
    int $remaining,
    int $window = 120,
    int $extension = 120,
  ): int {
    $now = \Drupal::time()->getCurrentTime();
    $ends = $now + $remaining;

    $this->replaceAuctionFixture([
      'starts_at' => $now - 600,
      'ends_at' => $ends,
      'original_ends_at' => $ends,
      'soft_close_window' => $window,
      'soft_close_extension' => $extension,
      'extension_count' => 0,
    ]);

    return $ends;
  }

  public function testSoftCloseExtendsDeadline(): void {
    $original = $this->configureSoftClose(60);

    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();

    $this->assertGreaterThan(
      $original,
      (int) $auction->get('ends_at')->value,
    );

    $this->assertSame(
      $original,
      (int) $auction->get('original_ends_at')->value,
    );

    $this->assertSame(
      1,
      (int) $auction->get('extension_count')->value,
    );
  }

  public function testSoftCloseOutsideWindow(): void {
    $original = $this->configureSoftClose(600);

    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();

    $this->assertSame(
      $original,
      (int) $auction->get('ends_at')->value,
    );

    $this->assertSame(
      0,
      (int) $auction->get('extension_count')->value,
    );
  }

  public function testPrivateMaximumDoesNotExtendDeadline(): void {
    $this->enableProxyBidding();
    $original = $this->configureSoftClose(600);

    $this->placeBid($this->bidderA, 10000);

    // Advance time without modifying the committed auction.
    $this->clockTime += 540;

    $this->placeBid($this->bidderA, 15000);

    $auction = $this->reloadAuction();

    $this->assertSame(
      $original,
      (int) $auction->get('ends_at')->value,
    );

    $this->assertSame(
      0,
      (int) $auction->get('extension_count')->value,
    );

    $this->assertSame(
      2500,
      (int) $auction->get('current_price')->value,
    );
  }

  public function testDisabledSoftClose(): void {
    $original = $this->configureSoftClose(60, 0, 0);

    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();

    $this->assertSame(
      $original,
      (int) $auction->get('ends_at')->value,
    );

    $this->assertSame(
      0,
      (int) $auction->get('extension_count')->value,
    );
  }

  public function testExpiredAuctionCannotBeExtended(): void {
    $original = $this->configureSoftClose(-10);

    try {
      $this->placeBid($this->bidderA, 2500);
      $this->fail('An expired auction accepted a bid.');
    }
    catch (\Drupal\marketplace_auction\Exception\BidRejectedException $e) {
      $auction = $this->reloadAuction();

      $this->assertSame(
        $original,
        (int) $auction->get('ends_at')->value,
      );

      $this->assertSame(
        0,
        (int) $auction->get('bid_count')->value,
      );

      $this->assertSame(
        0,
        (int) $auction->get('extension_count')->value,
      );
    }
  }


  public function testCommittedTermsAreImmutable(): void {
    $this->configureSoftClose(600);
    $this->placeBid($this->bidderA, 2500);

    $changes = [
      'title' => 'Different plant',
      'description' => [
        'value' => 'Changed specimen',
        'format' => 'plain_text',
      ],
      'images' => [['target_id' => 999]],
      'seller_id' => $this->bidderB->id(),
      'seller_profile_id' => 999,
      'starting_price' => 100,
      'bid_increment' => 500,
      'bidding_mode' => Auction::MODE_PROXY,
      'currency' => 'EUR',
      'starts_at' => $this->clockTime - 1200,
      'original_ends_at' => $this->clockTime + 900,
      'soft_close_window' => 300,
      'soft_close_extension' => 300,
      'flat_shipping_cents' => 500,
      'shipping_destinations' => 'US',
      'excluded_us_regions' => 'CA',
      'cultivar' => 'New cultivar',
      'plant_form' => 'Seeds',
      'lot_quantity' => '8',
      'shipping_notes' => 'New instructions',
    ];

    foreach ($changes as $field => $value) {
      $auction = $this->reloadAuction();
      $before = $auction->get($field)->getValue();

      $auction->set($field, $value);

      try {
        $auction->save();
        $this->fail("Protected field $field was modified.");
      }
      catch (\Drupal\Core\Entity\EntityStorageException $e) {
        $this->assertTrue(
          str_contains(
            $e->getMessage(),
            sprintf('Auction field "%s" cannot change after bidding begins.', $field),
          )
          || str_contains(
            $e->getMessage(),
            sprintf('Published auction field "%s" is locked.', $field),
          ),
          $e->getMessage(),
        );
      }

      $this->assertSame(
        $before,
        $this->reloadAuction()->get($field)->getValue(),
      );
    }
  }

  public function testDeadlineCannotBeShortened(): void {
    $original = $this->configureSoftClose(600);

    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();
    $auction->set('ends_at', $original - 100);

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $this->expectExceptionMessage(
      'deadline cannot be shortened',
    );

    $auction->save();
  }

  public function testCurrentPriceCannotDecrease(): void {
    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();
    $auction->set('current_price', 100);

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $this->expectExceptionMessage(
      'current auction price cannot decrease',
    );

    $auction->save();
  }

  public function testBidCountCannotDecrease(): void {
    $this->placeBid($this->bidderA, 2500);

    $auction = $this->reloadAuction();
    $auction->set('bid_count', 0);

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $this->expectExceptionMessage(
      'bid count cannot decrease',
    );

    $auction->save();
  }

  public function testDraftTermsAreEditable(): void {
    $auction = $this->replaceAuctionFixture([
      'status' => Auction::STATUS_DRAFT,
    ]);

    $auction->set('title', 'Updated Monstera');
    $auction->set('starting_price', 3000);
    $auction->set('bidding_mode', Auction::MODE_PROXY);
    $auction->save();

    $auction = $this->reloadAuction();

    $this->assertSame('Updated Monstera', $auction->label());
    $this->assertSame(
      3000,
      (int) $auction->get('starting_price')->value,
    );
    $this->assertSame(
      Auction::MODE_PROXY,
      $auction->get('bidding_mode')->value,
    );
  }

  public function testLiveContentEditableBeforeBidding(): void {
    $auction = $this->reloadAuction();

    $auction->set('title', 'Updated Monstera');
    $auction->save();

    $this->assertSame(
      'Updated Monstera',
      $this->reloadAuction()->label(),
    );
  }

  public function testPublishedCommercialTermsAreLocked(): void {
    $changes = [
      'starting_price' => 3000,
      'bid_increment' => 500,
      'bidding_mode' => Auction::MODE_PROXY,
      'currency' => 'EUR',
      'starts_at' => $this->clockTime - 1200,
      'soft_close_window' => 300,
      'package_weight_g' => 900,
      'handling_days' => 7,
    ];

    foreach ($changes as $field => $value) {
      $auction = $this->reloadAuction();
      $before = $auction->get($field)->getValue();

      $auction->set($field, $value);

      try {
        $auction->save();
        $this->fail("Published field $field was modified.");
      }
      catch (\Drupal\Core\Entity\EntityStorageException $e) {
        $this->assertStringContainsString(
          sprintf('Published auction field "%s" is locked.', $field),
          $e->getMessage(),
        );
      }

      $this->assertSame(
        $before,
        $this->reloadAuction()->get($field)->getValue(),
      );
    }
  }

  public function testScheduledTermsLockAtStartTime(): void {
    $auction = $this->replaceAuctionFixture([
      'status' => Auction::STATUS_SCHEDULED,
      'starts_at' => $this->clockTime + 60,
    ]);

    $auction->set('starting_price', 3000);
    $auction->save();

    $this->assertSame(
      3000,
      (int) $this->reloadAuction()->get('starting_price')->value,
    );

    // Terms become locked even if cron has not opened the auction.
    $this->clockTime += 60;

    $auction = $this->reloadAuction();
    $auction->set('starting_price', 4000);

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $this->expectExceptionMessage(
      'Published auction field "starting_price" is locked.',
    );

    $auction->save();
  }


  /**
   * Processes the current test auction.
   */
  private function processLifecycle(): string {
    return \Drupal::service('marketplace_auction.lifecycle')
      ->processAuction((int) $this->auction->id());
  }

  /**
   * Retrieves the current auction's settlement.
   */
  private function getSettlement(): ?\Drupal\marketplace_auction\Entity\AuctionSettlement {
    return \Drupal::service('marketplace_auction.settlement_manager')
      ->getSettlement((int) $this->auction->id());
  }

  public function testBatchContinuesAfterInvalidAuction(): void {
    $valid = $this->auction->createDuplicate();
    $valid->set('ends_at', $this->clockTime + 3601);
    $valid->save();
    // Simulate a damaged legacy auction with bids but no leading bid.
    $this->container->get('database')->update('marketplace_auction')
      ->fields(['bid_count' => 1])->condition('id', $this->auction->id())->execute();
    $this->clockTime += 3602;
    $lifecycle = $this->container->get('marketplace_auction.lifecycle');
    $lifecycle->processDueAuctions(1);
    self::assertSame([(int) $this->auction->id()], \Drupal::state()->get('marketplace_auction.last_batch')['failed_ids']);
    $result = $lifecycle->processDueAuctions(1);
    self::assertSame(1, $result['closed']);
    $lifecycle->processDueAuctions(1);
    $lifecycle->processDueAuctions(1);
    self::assertSame([(int) $this->auction->id()], \Drupal::state()->get('marketplace_auction.last_batch')['failed_ids']);
    self::assertNull($this->getSettlement());
    self::assertSame('open', $this->reloadAuction()->get('status')->value);
    self::assertNotNull($this->container->get('marketplace_auction.settlement_manager')->getSettlement((int) $valid->id()));
  }

  public function testScheduledClosureRetriesAfterConcurrentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'mysql') {
      self::markTestSkipped('Requires the MySQL row-lock timeout used by DDEV.');
    }
    $auction = $this->replaceAuctionFixture([
      'status' => Auction::STATUS_SCHEDULED, 'starts_at' => $this->clockTime + 10,
      'ends_at' => $this->clockTime + 100,
    ]);
    $lifecycle = $this->container->get('marketplace_auction.lifecycle');
    self::assertSame(0, $lifecycle->processDueAuctions()['opened']);
    $this->clockTime += 10;
    self::assertSame(1, $lifecycle->processDueAuctions()['opened']);
    $this->placeBid($this->bidderA, 2500);
    $this->clockTime = (int) $this->reloadAuction()->get('ends_at')->value + 1;

    // Hold the same auction row as a separate bidding or closure request.
    $peerKey = 'auction_lock_fixture';
    \Drupal\Core\Database\Database::addConnectionInfo($peerKey, 'default', $db->getConnectionOptions());
    $peer = \Drupal\Core\Database\Database::getConnection('default', $peerKey);
    $timeout = (int) $db->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchField();
    $tx = $peer->startTransaction();
    try {
      $peer->select('marketplace_auction', 'a')->fields('a', ['id'])
        ->condition('id', $auction->id())->forUpdate()->execute()->fetchField();
      $db->query('SET SESSION innodb_lock_wait_timeout = 1');
      self::assertSame(0, $lifecycle->processDueAuctions()['closed']);
      self::assertContains((int) $auction->id(), \Drupal::state()->get('marketplace_auction.last_batch')['failed_ids']);
      self::assertNull($this->getSettlement());
    }
    finally {
      unset($tx);
      $db->query('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
      \Drupal\Core\Database\Database::removeConnection($peerKey);
    }
    self::assertSame(1, $lifecycle->processDueAuctions()['closed']);
    $settlement = $this->getSettlement();
    self::assertTrue($settlement->isSold());
    self::assertEquals($this->bidderA->id(), $settlement->get('winner_id')->target_id);
    self::assertSame(0, $lifecycle->processDueAuctions()['closed']);
    self::assertEquals($settlement->id(), $this->getSettlement()->id());
  }

  public function testSoldAuctionSettlement(): void {
    $this->configureSoftClose(600);

    $this->placeBid($this->bidderA, 2500);
    $this->placeBid($this->bidderB, 3000);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $settlement = $this->getSettlement();

    $this->assertNotNull($settlement);
    $this->assertTrue($settlement->isSold());

    $this->assertSame(
      (int) $this->bidderB->id(),
      (int) $settlement->get('winner_id')->target_id,
    );

    $this->assertSame(
      3000,
      (int) $settlement->get('final_price')->value,
    );

    $auction = $this->reloadAuction();

    $this->assertSame(
      Auction::STATUS_CLOSED,
      $auction->get('status')->value,
    );

    $this->assertSame(
      (int) $auction->get('leading_bid_id')->target_id,
      (int) $settlement->get('winning_bid_id')->target_id,
    );
  }

  public function testUnsoldAuctionSettlement(): void {
    $this->configureSoftClose(600);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $settlement = $this->getSettlement();

    $this->assertNotNull($settlement);
    $this->assertFalse($settlement->isSold());
    Role::load('test_bidder')->grantPermission('create marketplace auctions')->grantPermission('edit own marketplace auctions')->save();
    $this->container->get('current_user')->setAccount($this->sellerAccount);
    $draft = $this->container->get('marketplace_auction.management')->copyDraft((int) $this->auction->id());
    self::assertSame('draft', $draft->get('status')->value);
    self::assertNotEquals($this->auction->id(), $draft->id());

    $this->assertSame(
      'unsold',
      $settlement->get('outcome')->value,
    );

    $this->assertTrue(
      $settlement->get('winner_id')->isEmpty(),
    );

    $this->assertSame(
      0,
      (int) $settlement->get('final_price')->value,
    );
  }

  public function testSettlementIsIdempotent(): void {
    $this->configureSoftClose(600);
    $this->placeBid($this->bidderA, 2500);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $firstId = $this->getSettlement()->id();

    $this->assertSame('unchanged', $this->processLifecycle());
    $this->assertSame('unchanged', $this->processLifecycle());

    $this->assertSame(
      $firstId,
      $this->getSettlement()->id(),
    );

    $count = \Drupal::entityQuery('marketplace_auction_settlement')
      ->accessCheck(FALSE)
      ->condition('auction_id', $this->auction->id())
      ->count()
      ->execute();

    $this->assertSame(1, (int) $count);
  }

  public function testProxySettlementUsesPublicPrice(): void {
    $this->enableProxyBidding();
    $this->configureSoftClose(600);

    $this->placeBid($this->bidderA, 10000);
    $this->placeBid($this->bidderB, 6000);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $settlement = $this->getSettlement();

    $this->assertTrue($settlement->isSold());

    $this->assertSame(
      (int) $this->bidderA->id(),
      (int) $settlement->get('winner_id')->target_id,
    );

    // Charge the public winning price, not the private maximum.
    $this->assertSame(
      6100,
      (int) $settlement->get('final_price')->value,
    );
  }

  public function testSettlementRespectsExtendedDeadline(): void {
    $this->configureSoftClose(60);

    $this->placeBid($this->bidderA, 2500);

    // Original deadline has arrived, but soft close extended it.
    $this->clockTime += 60;

    $this->assertSame('unchanged', $this->processLifecycle());
    $this->assertNull($this->getSettlement());

    // Effective closing time has now arrived.
    $this->clockTime += 60;

    $this->assertSame('closed', $this->processLifecycle());
    $this->assertNotNull($this->getSettlement());
  }

  public function testSettlementCannotBeModified(): void {
    $this->configureSoftClose(600);
    $this->placeBid($this->bidderA, 2500);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $settlement = $this->getSettlement();

    $settlement->set('final_price', 100);

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $this->expectExceptionMessage(
      'settlement records cannot be modified',
    );

    $settlement->save();
  }

  public function testSettlementDatabaseUniqueness(): void {
    $this->configureSoftClose(600);
    $this->placeBid($this->bidderA, 2500);

    $this->clockTime += 600;

    $this->assertSame('closed', $this->processLifecycle());

    $duplicate = $this->getSettlement()->createDuplicate();

    $this->expectException(
      \Drupal\Core\Entity\EntityStorageException::class,
    );

    $duplicate->save();
  }

}
