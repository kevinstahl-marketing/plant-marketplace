<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
final class BuyerJourneyTest extends BrowserTestBase {

  protected static $modules = ['marketplace_order'];

  protected $defaultTheme = 'stark';

  public function testBuyerNavigation(): void {
    user_role_grant_permissions('anonymous', ['view marketplace auctions']);
    user_role_grant_permissions('authenticated', ['view marketplace auctions', 'view own commerce_order']);
    $owner = $this->drupalCreateUser(['manage own marketplace sales']);
    $seller = Seller::create(['name' => 'Nursery', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $auction = Auction::create([
      'title' => 'Seedling', 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
      'status' => Auction::STATUS_OPEN, 'starting_price' => 1500, 'bid_increment' => 100,
      'starts_at' => time() - 60, 'ends_at' => time() + 3600,
    ]);
    $auction->save();
    $path = 'auctions/' . $auction->id();
    $this->config('user.settings')->set('register', 'admin_only')->save();
    $draft = $auction->createDuplicate();
    $draft->set('title', 'Unpublished specimen')->set('status', Auction::STATUS_DRAFT)->save();
    $this->drupalGet('auctions');
    $assert = $this->assertSession();
    $assert->linkExists('Seedling');
    $assert->pageTextContains('USD 15.00');
    $assert->pageTextNotContains('Unpublished specimen');
    $this->clickLink('Seedling');
    $assert->addressEquals($path);
    $assert->linkExists('Log in to bid');
    $assert->linkNotExists('Create an account');

    // Exercise visitor enrollment only on this disposable site.
    $this->config('user.settings')->set('register', 'visitors')->set('verify_mail', FALSE)->save();
    $this->drupalGet($path);
    $this->clickLink('Create an account');
    $name = $this->randomMachineName();
    $password = $this->randomMachineName(24);
    $this->submitForm([
      'name' => $name, 'mail' => $name . '@example.com',
      'pass[pass1]' => $password, 'pass[pass2]' => $password,
    ], 'Create new account');
    $assert->addressEquals($path);
    $assert->pageTextContains('Your account needs bidding permission');
    $this->drupalGet('account/auction-bids');
    $assert->pageTextContains('You have no auction bids.');
    $this->clickLink('My auction wins');
    $assert->pageTextContains('You have no settled auction wins.');
    $this->clickLink('My order history');
    $assert->statusCodeEquals(200);

    $accounts = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => $name]);
    $account = reset($accounts);
    $role = Role::create(['id' => 'fixture_bidder', 'label' => 'Fixture bidder']);
    $role->grantPermission('place marketplace bids')->save();
    $account->addRole($role->id());
    $account->save();
    $this->drupalGet($path);
    $this->submitForm(['amount' => '15.00'], 'Place bid');
    $this->drupalGet('account/auction-bids');
    $assert->linkExists('Seedling');
    $this->clickLink('Seedling');
    $assert->addressEquals($path);
    $this->drupalGet('seller/sales');
    $assert->statusCodeEquals(403);
    $this->drupalGet('seller/sales', ['query' => ['state' => 'fulfillment']]);
    $assert->statusCodeEquals(403);
    $this->drupalLogout();
    $this->drupalLogin($owner);
    $this->drupalGet('seller/sales');
    $this->clickLink('Awaiting fulfillment');
    $assert->pageTextContains('No sales in this view.');
    $this->clickLink('Completed sales');
    $assert->linkExists('All sales');
    $this->drupalGet('seller/sales', ['query' => ['state' => 'unknown']]);
    $assert->statusCodeEquals(404);
  }

}
