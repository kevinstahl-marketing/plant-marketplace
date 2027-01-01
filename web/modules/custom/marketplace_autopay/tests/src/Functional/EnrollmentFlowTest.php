<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Functional;

use Drupal\Core\Config\FileStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\commerce_order\Entity\{Order, OrderItem, OrderItemType, OrderType};
use Drupal\commerce_price\Price;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Drupal\marketplace_auction\Entity\Bid;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\commerce_tax\Entity\TaxType;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\marketplace_setup_test\SetupTransport;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Stripe\ApiRequestor;

#[Group('marketplace_autopay')]
#[RunTestsInSeparateProcesses]
final class EnrollmentFlowTest extends BrowserTestBase {

  use StoreCreationTrait;
  use \Drupal\Tests\media\Traits\MediaTypeCreationTrait;

  protected static $modules = ['marketplace_setup_test', 'marketplace_seller_dashboard'];
  protected $defaultTheme = 'stark';

  protected function tearDown(): void {
    ApiRequestor::setHttpClient(NULL);
    parent::tearDown();
  }

  public function testReadOnlyOperationsAccess(): void {
    $path = 'admin/commerce/marketplace-payments';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['place marketplace bids', 'manage own marketplace sales']));
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $operator = $this->drupalCreateUser(['view marketplace payment operations']);
    self::assertFalse($operator->hasPermission('recover marketplace payments'));
    $this->drupalLogin($operator);
    $db = $this->container->get('database');
    $row = [
      'order_id' => 42, 'settlement_id' => 51, 'terms_id' => 61, 'window_minutes' => 60,
      'changed' => time() - 86400, 'status' => 'confirming', 'reason' => 'unknown_outcome', 'due' => 0, 'intent_id' => 'pi_private',
    ];
    $db->insert('marketplace_autopay_review')->fields($row)->execute();
    Seller::create(['name' => 'Test nursery', 'user_id' => $operator->id(), 'status' => Seller::STATUS_ACTIVE])->save();
    $queue = $this->container->get('queue')->get('marketplace_finance_reconciliation');
    $queue->createItem(['payment_id' => 42]);
    $report = $this->container->get('marketplace_autopay.winner_report')->status();
    self::assertSame(1, $report['active_sellers_without_test_account']);
    self::assertSame(1, $report['due_jobs']);
    self::assertSame(1, $report['finance_queue_items']);
    $this->drupalGet($path);
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Worker and enrollment checks');
    $assert->pageTextContains('unknown_outcome');
    $assert->pageTextContains('Reconciliation queue items');
    $assert->pageTextContains('Active sellers without a linked test account');
    self::assertSame(1, $queue->numberOfItems());
    $assert->pageTextContains('retrieve_only');
    $assert->pageTextContains('1 day');
    $assert->linkNotExists('Moderate grower reviews');
    $this->drupalGet($path, ['query' => ['stage' => 'manual']]);
    $assert->pageTextContains('No outstanding winner jobs.');
    $this->drupalGet($path, ['query' => ['stage' => 'confirming']]);
    $assert->pageTextContains('retrieve_only');
    $assert->responseNotContains('pi_private');
    $after = $db->select('marketplace_autopay_review', 'r')->fields('r')->execute()->fetchAssoc();
    self::assertEquals($row, array_intersect_key($after, $row));
    $assert->pageTextContains('Pending settlement IDs');
    $assert->linkNotExists('Review marketplace finances');
    $this->drupalLogout();
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $assert->responseNotContains('unknown_outcome');
  }

  public function testWinnerRecoveryAccess(): void {
    $permissions = ['view own commerce_order', 'access checkout', 'view marketplace auctions'];
    $buyer = $this->drupalCreateUser($permissions);
    OrderType::create(['id' => 'auction_order', 'label' => 'Fixture', 'workflow' => 'order_default'])->save();
    OrderItemType::create(['id' => 'auction_purchase', 'label' => 'Fixture', 'orderType' => 'auction_order'])->save();
    $item = OrderItem::create(['type' => 'auction_purchase', 'quantity' => 1, 'unit_price' => new Price('10', 'USD')]);
    $item->save();
    $order = Order::create(['type' => 'auction_order', 'store_id' => $this->createStore(mail: 'test@example.com'),
      'uid' => $buyer->id(), 'order_items' => [$item],
      'checkout_flow' => 'default', 'checkout_step' => 'order_information']);
    $order->save();
    $id = (int) $order->id();
    $owner = $this->drupalCreateUser();
    $seller = Seller::create(['user_id' => $owner->id(), 'name' => 'Nursery', 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $auction = Auction::create(['title' => 'Sale fixture', 'status' => Auction::STATUS_CLOSED,
      'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(), 'current_price' => 1000,
      'starts_at' => time() - 600, 'ends_at' => time() - 60]);
    $auction->save();
    $bid = Bid::create(['auction_id' => $auction->id(), 'bidder_id' => $buyer->id(), 'amount' => 1000]);
    $bid->save();
    $settlement = AuctionSettlement::create(['auction_id' => $auction->id(), 'seller_profile_id' => $seller->id(),
      'winning_bid_id' => $bid->id(), 'final_price' => 1000,
      'winner_id' => $buyer->id(), 'outcome' => 'sold', 'settled_at' => time()]);
    $settlement->save();
    $db = $this->container->get('database');
    $db->insert('marketplace_order_settlement')->fields(['settlement_id' => $settlement->id(),
      'order_id' => $id, 'order_item_id' => $item->id(), 'created' => time()])->execute();
    $db->insert('marketplace_autopay_review')->fields([
      'order_id' => $id, 'settlement_id' => $settlement->id(), 'terms_id' => 1,
      'window_minutes' => 60, 'status' => 'review', 'review_until' => time() + 3600,
      'due' => time() + 3600, 'intent_id' => 'pi_private',
    ])->execute();
    $path = 'account/auction-wins';
    $assert = $this->assertSession();
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->drupalGet($path);
    $assert->pageTextNotContains('Sale fixture');
    $this->drupalGet("checkout/$id");
    $assert->statusCodeEquals(403);

    $this->drupalLogin($buyer);
    $this->drupalGet($path);
    $assert->pageTextContains('Review your order total of $10.00');
    $assert->linkExists('Continue to checkout');
    foreach ([
      ['initiating', '', 'Payment is being verified'],
      ['confirming', 'unknown_outcome', 'Payment is being verified'],
      ['exception', 'verification_mismatch', 'Payment needs investigation'],
      ['manual', 'authentication_required', 'Your bank needs you to authenticate'],
      ['manual', 'declined', 'Your test card was declined'],
    ] as [$stage, $reason, $message]) {
      $db->update('marketplace_autopay_review')->fields(['status' => $stage, 'reason' => $reason])
        ->condition('order_id', $id)->execute();
      $this->drupalGet($path);
      $assert->pageTextContains($message);
      $assert->responseNotContains('pi_private');
      if ($stage === 'manual') {
        $assert->linkExists('Continue to checkout');
      }
      else {
        $assert->linkNotExists('Continue to checkout');
        $this->drupalGet("checkout/$id");
        $assert->statusCodeEquals(403);
      }
    }
    $this->clickLink('Continue to checkout');
    $assert->statusCodeEquals(200);
    $assert->addressMatches("~/checkout/$id(?:/|$)~");
  }

  public function testOwnerSetupAndPrivateConfirmation(): void {
    (new SetupTransport())->install();
    $sync = new FileStorage(dirname(\Drupal::root()) . '/config/sync');
    Role::create($sync->read('user.role.marketplace_buyer'))->save();
    $buyer = $this->drupalCreateUser(['access checkout']);
    $buyer->addRole('marketplace_buyer')->save();
    $other = $this->drupalCreateUser(['view marketplace auctions']);
    $store = $this->createStore(mail: 'fixture@example.com');
    $this->config('marketplace_order.settings')->set('store_uuid', $store->uuid())->save();
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)->set('gateway_id', 'fixture')->save();
    PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Test', 'plugin' => 'marketplace_stripe', 'status' => TRUE,
      'configuration' => ['mode' => 'test', 'payment_method_usage' => 'single_use',
        'secret_key' => 'sk_test_fixture', 'publishable_key' => 'pk_test_fixture'],
    ])->save();
    $assert = $this->assertSession();
    $path = 'account/auction-payment';
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalLogin($other);
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalLogin($buyer);
    $this->drupalGet($path);
    $assert->pageTextContains('New test card setups are currently unavailable');
    $this->config('marketplace_autopay.settings')->set('enrollment_enabled', TRUE)
      ->set('require_bid_enrollment', TRUE)->set('automatic_charge_enabled', TRUE)->save();
    $this->drupalGet($path);
    $assert->pageTextContains('Save a default shipping address');
    $this->clickLink('Manage default shipping address');
    $this->clickLink('Add address');
    $address = [
      'given_name' => 'Casey', 'family_name' => 'Buyer', 'address_line1' => '100 Main St',
      'locality' => 'Madison', 'administrative_area' => 'WI', 'postal_code' => '53703',
    ];
    $fields = [];
    foreach ($address as $key => $value) {
      $fields["address[0][address][$key]"] = $value;
    }
    $this->submitForm($fields, 'Save');
    $assert->pageTextContains('100 Main St');
    $profile = $this->container->get('commerce_order.address_book')->load($buyer, 'customer');
    self::assertNotNull($profile);
    $this->drupalGet($path);
    $this->submitForm(['billing' => $profile->id()], 'Set up test card at Stripe');
    $assert->pageTextContains('Consent is required');
    // Start in-process so the browser cannot follow a hosted Stripe redirect.
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo($buyer);
    try {
      $this->container->get('marketplace_autopay.enrollment')->start(TRUE, (int) $profile->id());
    }
    finally {
      $switcher->switchBack();
    }
    $this->drupalGet($path);
    $this->submitForm([], 'Verify completed Stripe setup');
    $assert->pageTextContains('Card verified');
    $this->submitForm([], 'Check saved card with Stripe');
    $assert->pageTextContains('Your saved card is still attached');
    $assert->buttonExists('Replace test card at Stripe');
    $assert->responseNotContains('pm_fixture');
    $assert->responseNotContains('cus_fixture');
    $this->createMediaType('image', ['id' => 'image']);
    Role::create($sync->read('user.role.marketplace_seller'))->save();
    $seller = $this->drupalCreateUser(['access content', 'view media']);
    $seller->addRole('marketplace_seller')->save();
    $grower = Seller::create(['name' => 'Grower', 'user_id' => $seller->id(), 'status' => Seller::STATUS_ACTIVE]);
    $grower->save();
    $db = $this->container->get('database');
    $this->drupalLogin($seller);
    $this->drupalGet('seller/dashboard');
    $assert->linkExists('Payment setup');
    $assert->linkExists('Manage sales and shipments');
    $this->clickLink('Manage sales and shipments');
    $this->clickLink('Sales report');
    $assert->statusCodeEquals(200);
    $assert->linkExists('Download summary CSV');
    $assert->pageTextContains('Paid sales awaiting transfer verification');
    $this->clickLink('Previous month');
    $assert->statusCodeEquals(200);
    $this->drupalGet('seller/sales/report.csv', ['query' => ['period' => 'custom', 'from' => '=1+1', 'to' => '2026-12-31']]);
    $assert->statusCodeEquals(400);
    $this->drupalGet('seller/dashboard');
    $this->clickLink('Create auction');
    $this->submitForm([
      'title' => 'Seedling', 'description' => 'Rooted seedling',
      'plant[plant_form]' => 'Seedling', 'plant[cultivar]' => 'Blue Hill', 'plant[lot_quantity]' => '2',
      'files[photos_0_file]' => \Drupal::root() . '/core/tests/fixtures/files/image-1.png',
      'photos[0][alt]' => 'Seedling leaves', 'starting_price' => '15.00',
      'shipping[pounds]' => 1, 'shipping[length]' => 6, 'shipping[width]' => 4,
      'shipping[height]' => 4, 'shipping[flat_rate]' => '5.00', 'shipping[destinations][]' => ['US'], 'shipping[excluded_us_regions][]' => ['CA'],
    ], 'Save as draft');
    $assert->pageTextContains('Your auction has been saved as a draft.');
    $listings = $this->container->get('entity_type.manager')->getStorage('marketplace_auction')->loadByProperties(['title' => 'Seedling']);
    self::assertCount(1, $listings);
    $auction = reset($listings);
    self::assertSame(Auction::STATUS_DRAFT, $auction->get('status')->value);
    $this->drupalGet('seller/auctions/' . $auction->id() . '/manage');
    $this->clickLink('Duplicate as draft');
    $assert->hiddenFieldExists('form_token');
    $this->submitForm([], 'Confirm');
    $assert->fieldValueEquals('plant[cultivar]', 'Blue Hill');
    $assert->pageTextContains('Draft created.');
    $publish = 'seller/auctions/' . $auction->id() . '/publish';
    $this->drupalGet($publish);
    $this->submitForm([], 'Confirm publication');
    $assert->pageTextContains('Complete your payment account setup');
    $db->insert('marketplace_connect_account')->fields([
      'seller_id' => $grower->id(), 'mode' => 'test', 'country' => 'US', 'platform_account_id' => 'acct_platform',
      'stripe_account_id' => 'acct_grower', 'creation_key' => 'fixture', 'created' => time(), 'changed' => time(),
    ])->execute();
    $this->drupalGet($publish);
    $this->submitForm([], 'Confirm publication');
    $assert->pageTextContains('Auction successfully published.');
    $bidPath = 'auctions/' . $auction->id();
    $this->drupalGet($bidPath);
    $assert->pageTextContains('You own this auction.');
    $assert->pageTextContains('Cultivar or variety · Blue Hill');
    $assert->pageTextContains('Quantity included · 2');
    $this->drupalLogin($buyer);
    $this->drupalGet('auctions');
    $this->clickLink('Seedling');
    $this->clickLink('Check bidding requirements');
    $assert->pageTextContains('A tax estimate is unavailable');
    $this->clickLink('Return to Seedling');
    $assert->pageTextContains('Flat shipping USD 5.00');
    $assert->pageTextContains('Ships to US');
    $assert->pageTextContains('Seller does not ship to these US regions · CA');
    $excluded = $auction->createDuplicate();
    $excluded->set('title', 'Excluded destination')->set('status', 'open')->set('excluded_us_regions', 'WI')->save();
    $this->drupalGet('auctions/' . $excluded->id());
    $this->submitForm(['amount' => '40.00'], 'Review bid and charges');
    $assert->pageTextContains('The seller does not ship to your US region.');
    $this->drupalGet($bidPath);
    $assert->pageTextContains('Handling time of 2 business days');
    $this->submitForm(['amount' => '40.00'], 'Review bid and charges');
    $assert->pageTextContains('A tax estimate is unavailable');
    TaxType::create(['id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'custom', 'status' => TRUE])->save();
    $this->config('marketplace_autopay.settings')->set('tax_estimates', [[
      'country' => 'US', 'region' => 'WI', 'postal_code' => '53703',
      'tax_type' => 'fixture', 'basis_points' => 500, 'tax_shipping' => FALSE,
    ]])->save();
    $this->drupalGet($bidPath);
    $this->submitForm(['amount' => '40.00'], 'Review bid and charges');
    $assert->pageTextContains('USD 47.00');
    $assert->pageTextContains('100 Main St');
    $assert->pageTextContains('60 minutes');
    self::assertEquals(0, $db->select('marketplace_autopay_bid_terms')->countQuery()->execute()->fetchField());
    $this->submitForm([], 'Confirm bid and authorize winner payment');
    $assert->pageTextContains('Your private maximum of $40.00 was accepted');
    self::assertEquals(1, $db->select('marketplace_autopay_bid_terms')->countQuery()->execute()->fetchField());
    $this->drupalLogin($other);
    $this->drupalGet($bidPath);
    $assert->pageTextNotContains('40.00');
    $assert->pageTextNotContains('100 Main St');
    $this->drupalGet('user/' . $buyer->id() . '/address-book');
    $assert->statusCodeEquals(403);
    $profile->get('address')->address_line1 = '200 Main St';
    $profile->save();
    $this->drupalLogin($buyer);
    $this->drupalGet($path);
    $assert->pageTextContains('Address verification required');
    $assert->pageTextNotContains('Card verified');
    $assert->buttonExists('Replace test card at Stripe');
    $assert->buttonExists('Withdraw automatic payment consent');
    $this->drupalGet($bidPath);
    $this->submitForm(['amount' => '50.00'], 'Review bid and charges');
    $assert->pageTextContains('Verify the card and default shipping address');
    self::assertEquals(1, $db->select('marketplace_autopay_bid_terms')->countQuery()->execute()->fetchField());
    $buyer->removeRole('marketplace_buyer')->save();
    $this->config('marketplace_autopay.settings')->set('enrollment_enabled', FALSE)->save();
    $this->drupalLogin($buyer);
    $this->drupalGet($path);
    $this->submitForm([], 'Withdraw automatic payment consent');
    $assert->pageTextContains('Automatic payment consent withdrawn');
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    self::assertSame('revoked', $db->select('marketplace_autopay_consent', 'c')->fields('c', ['status'])->execute()->fetchField());
  }

}
