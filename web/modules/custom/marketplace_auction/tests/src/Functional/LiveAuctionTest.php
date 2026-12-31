<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_auction\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_auction')]
#[RunTestsInSeparateProcesses]
final class LiveAuctionTest extends BrowserTestBase {

  protected static $modules = ['marketplace_auction'];
  protected $defaultTheme = 'stark';

  public function testDiscovery(): void {
    $owner = $this->drupalCreateUser();
    $seller = Seller::create(['name' => 'Garden', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $permissions = ['view marketplace auctions', 'place marketplace bids'];
    $buyer = $this->drupalCreateUser($permissions);
    $other = $this->drupalCreateUser($permissions);
    $auction = Auction::create([
      'title' => 'Specimen', 'cultivar' => 'Blue Hill', 'plant_form' => 'Rooted cutting', 'plant_category' => 'Tropicals', 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
      'status' => 'open', 'starting_price' => 1000, 'bid_increment' => 100, 'bidding_mode' => 'proxy',
      'starts_at' => time() - 60, 'ends_at' => time() + 90, 'soft_close_window' => 120, 'soft_close_extension' => 180,
    ]);
    $auction->save();
    $draft = $auction->createDuplicate();
    $draft->set('status', 'draft')->save();
    $id = $auction->id();
    $assert = $this->assertSession();
    $draft->set('title', 'Hidden garden')->save();
    $second = $auction->createDuplicate();
    $second->set('title', 'Sapling')->set('cultivar', 'Early')->set('starting_price', 1501)
      ->set('plant_form', 'Seedling')->set('description', ['value' => 'Bright flowers', 'format' => 'plain_text'])->save();
    $this->drupalLogin($buyer);
    $this->drupalGet('auctions');
    $assert->linkExists('Specimen');
    $assert->linkExists('Sapling');
    $assert->linkNotExists('Hidden garden');
    $this->submitForm(['search' => 'Blue Hill', 'plant_form' => 'Rooted cutting', 'max' => '10.00'], 'Find auctions');
    $assert->linkExists('Specimen');
    $assert->linkNotExists('Sapling');
    $assert->fieldValueEquals('search', 'Blue Hill');
    $this->clickLink('Clear filters');
    $assert->linkExists('Sapling');
    $this->drupalGet('auctions', ['query' => ['search' => 'flowers', 'grower' => 'Garden', 'min' => '15.01', 'bids' => 'no']]);
    $assert->linkExists('Sapling');
    $assert->linkNotExists('Specimen');
    $this->drupalGet('auctions', ['query' => ['sort' => 'high']]);
    $page = $this->getSession()->getPage()->getText();
    self::assertLessThan(strpos($page, 'Specimen'), strpos($page, 'Sapling'));
    $this->drupalGet('auctions', ['query' => ['max' => '9.99']]);
    $assert->pageTextContains('No open auctions match');
    $this->drupalGet('auctions', ['query' => ['min' => '10', 'max' => '3']]);
    $assert->pageTextContains('Minimum price must not exceed');
    $owner->block()->save();
    $this->drupalGet('auctions');
    $assert->linkNotExists('Specimen');
    $assert->linkNotExists('Sapling');
  }

  public function testLivePrivacyAndCompetition(): void {
    $owner = $this->drupalCreateUser();
    $seller = Seller::create(['name' => 'Garden', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $permissions = ['view marketplace auctions', 'place marketplace bids'];
    $buyer = $this->drupalCreateUser($permissions);
    $other = $this->drupalCreateUser($permissions);
    $auction = Auction::create([
      'title' => 'Specimen', 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
      'status' => 'open', 'starting_price' => 1000, 'bid_increment' => 100, 'bidding_mode' => 'proxy',
      'starts_at' => time() - 60, 'ends_at' => time() + 90, 'soft_close_window' => 120, 'soft_close_extension' => 180,
    ]);
    $auction->save();
    $draft = $auction->createDuplicate();
    $draft->set('status', 'draft')->save();
    $id = $auction->id();
    $assert = $this->assertSession();
    $fetch = function () use ($id, $draft) {
      $this->drupalGet('auction-status', ['query' => ['ids' => $id . ',' . $draft->id()]]);
      return json_decode($this->getSession()->getPage()->getContent(), TRUE);
    };
    $fetch();
    $assert->statusCodeEquals(403);
    \Drupal\user\Entity\Role::load('anonymous')->grantPermission('view marketplace auctions')->save();
    $initial = $fetch();
    $assert->statusCodeEquals(200);
    $assert->responseHeaderContains('Cache-Control', 'no-store');
    self::assertSame([], $initial['viewer']);
    self::assertSame([(int) $id], array_keys($initial['auctions']));
    $this->drupalGet('auction-status', ['query' => ['ids' => implode(',', range(1, 51))]]);
    $assert->statusCodeEquals(400);
    $this->drupalLogin($buyer);
    $this->drupalGet("auctions/$id");
    $assert->elementExists('css', '[data-live-auction]');
    $this->submitForm(['amount' => '58.73'], 'Submit maximum bid');
    $first = $fetch();
    self::assertSame('leading', $first['viewer'][$id]['position']);
    self::assertGreaterThan($initial['auctions'][$id]['ends'], $first['auctions'][$id]['ends']);
    $this->drupalLogin($other);
    $this->drupalGet("auctions/$id");
    $this->submitForm(['amount' => '14.00'], 'Submit maximum bid');
    $second = $fetch();
    self::assertSame('outbid', $second['viewer'][$id]['position']);
    self::assertSame(1500, $second['auctions'][$id]['price']);
    self::assertSame(1600, $second['auctions'][$id]['minimum']);
    self::assertSame(['position' => 'outbid', 'bidAccess' => TRUE], $second['viewer'][$id]);
    self::assertSame(['state', 'ends', 'extensions', 'price', 'minimum', 'bids'], array_keys($second['auctions'][$id]));
    $this->drupalLogout();
    self::assertSame([], $fetch()['viewer']);
  }

}
