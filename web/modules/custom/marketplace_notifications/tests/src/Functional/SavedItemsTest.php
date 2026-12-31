<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_notifications\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_notifications')]
#[RunTestsInSeparateProcesses]
final class SavedItemsTest extends BrowserTestBase {

  protected static $modules = ['marketplace_notifications', 'block'];
  protected $defaultTheme = 'stark';

  public function testPrivateSubscriptionsAndInbox(): void {
    $this->drupalPlaceBlock('system_menu_block:account');
    $owner = $this->drupalCreateUser();
    $permissions = ['view marketplace auctions', 'view marketplace sellers'];
    $buyer = $this->drupalCreateUser($permissions);
    $other = $this->drupalCreateUser($permissions);
    $seller = Seller::create(['name' => 'Orchid grower', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $auction = Auction::create([
      'title' => 'Alpine orchid', 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
      'status' => Auction::STATUS_OPEN, 'starting_price' => 1500, 'bid_increment' => 100,
      'starts_at' => time() - 60, 'ends_at' => time() + 1800,
    ]);
    $auction->save();
    $id = (int) $auction->id();
    $assert = $this->assertSession();
    $db = $this->container->get('database');
    $count = fn () => (int) $db->select('marketplace_subscription')->countQuery()->execute()->fetchField();
    foreach (['account/watchlist', 'account/growers', 'account/notifications', "account/saved/watch/$id/add"] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->drupalLogin($buyer);
    $this->drupalGet('auctions');
    $this->clickLink('Watch auction');
    $assert->hiddenFieldExists('form_token');
    self::assertSame(0, $count());
    $this->submitForm([], 'Confirm');
    $assert->linkExists('Alpine orchid');
    $this->clickLink('Alpine orchid');
    $assert->linkExists('Remove from watchlist');
    $this->drupalGet("account/saved/watch/$id/add");
    $this->submitForm([], 'Confirm');
    self::assertSame(1, $count());
    $this->drupalGet('growers/' . $seller->id());
    $this->clickLink('Follow grower');
    $this->submitForm([], 'Confirm');
    $assert->linkExists('Orchid grower');
    self::assertSame(2, $count());
    $listing = $auction->createDuplicate();
    $listing->set('title', 'New orchid')->set('starts_at', time())->save();
    $cron = fn () => $this->container->get('module_handler')->invoke('marketplace_notifications', 'cron');
    $cron();
    $cron();
    $this->drupalGet('account/notifications');
    $assert->pageTextContains('2 unread notifications');
    $assert->linkExists('Notifications (2 unread)');
    $assert->linkExists('An auction you watch or bid on ends soon');
    $assert->linkExists('A grower you follow has new auctions');
    $assert->responseNotContains('event_key');
    $this->submitForm([], 'Mark read');
    $assert->pageTextContains('1 unread notification');
    $this->submitForm([], 'Mark this page read');
    $assert->pageTextContains('0 unread notifications');
    self::assertEquals(2, $db->select('marketplace_notice', 'n')->condition('uid', $buyer->id())->condition('status', 'pending')->countQuery()->execute()->fetchField());
    $this->clickLink('Notification preferences');
    $this->submitForm(['ending' => FALSE], 'Save preferences');
    $assert->linkNotExists('An auction you watch or bid on ends soon');
    $this->drupalLogin($other);
    $this->drupalGet('account/notifications');
    $assert->pageTextContains('You have no notifications yet.');
    $assert->linkExists('Notifications (0 unread)');
    $this->drupalGet('account/watchlist');
    $assert->linkNotExists('Alpine orchid');
    $this->drupalGet("account/saved/watch/$id/remove");
    $this->submitForm([], 'Confirm');
    self::assertSame(2, $count());
    $this->drupalLogin($buyer);
    $this->drupalGet('account/watchlist');
    $this->clickLink('Remove from watchlist');
    $this->submitForm([], 'Confirm');
    self::assertSame(1, $count());
    $this->drupalGet('account/growers');
    $this->clickLink('Unfollow grower');
    $this->submitForm([], 'Confirm');
    self::assertSame(0, $count());
    $draft = $auction->createDuplicate();
    $draft->set('status', Auction::STATUS_DRAFT)->save();
    $this->drupalGet('account/saved/watch/' . $draft->id() . '/add');
    $assert->statusCodeEquals(403);
  }

}
