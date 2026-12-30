<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Functional;

use Drupal\marketplace_seller\Entity\Seller;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
final class ReviewModerationTest extends BrowserTestBase {

  protected static $modules = ['marketplace_order'];
  protected $defaultTheme = 'stark';

  public function testPublicAndModeratorViews(): void {
    foreach (['anonymous', 'authenticated'] as $role) {
      \Drupal\user\Entity\Role::load($role)->grantPermission('view marketplace sellers')->save();
    }
    $owner = $this->drupalCreateUser();
    $buyer = $this->drupalCreateUser();
    $moderator = $this->drupalCreateUser(['moderate marketplace reviews']);
    $seller = Seller::create(['name' => 'Orchid grower', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $store = 'growers/' . $seller->id();
    $admin = 'admin/reports/marketplace-reviews';
    $assert = $this->assertSession();
    // SellerFulfillmentTest covers creation from actual shipped Commerce orders.
    $id = $this->container->get('database')->insert('marketplace_review')->fields([
      'order_id' => 100, 'buyer' => $buyer->id(), 'profile' => $seller->id(), 'seller' => $owner->id(),
      'rating' => 4, 'body' => 'Healthy <b>orchid</b>', 'created' => time(), 'changed' => time(), 'status' => 'pending',
    ])->execute();
    $this->drupalGet($store);
    $assert->pageTextNotContains('Healthy');
    $this->drupalLogin($buyer);
    $this->drupalGet('account/auction-wins/100/review');
    $assert->statusCodeEquals(403);
    $this->drupalGet($admin);
    $assert->statusCodeEquals(403);
    $this->drupalLogin($moderator);
    $this->drupalGet($admin);
    $assert->pageTextContains('pending');
    $this->drupalGet("$admin/$id");
    $assert->hiddenFieldExists('form_token');
    $this->submitForm(['decision' => 'published'], 'Apply decision');
    $this->drupalLogout();
    $this->drupalGet($store);
    $assert->pageTextContains('4.0/5');
    $assert->responseContains('Healthy &lt;b&gt;orchid&lt;/b&gt;');
    $assert->responseNotContains($buyer->getEmail());
    $assert->linkNotExists('Report review');
    $this->drupalLogin($owner);
    $this->drupalGet($store);
    $this->clickLink('Report review');
    $this->submitForm([], 'Report to moderators');
    $this->drupalGet("$admin/$id");
    $assert->statusCodeEquals(403);
    $this->drupalLogin($moderator);
    $this->drupalGet("$admin/$id");
    $assert->pageTextContains('reported');
    $this->submitForm(['decision' => 'hidden'], 'Apply decision');
    $this->drupalGet($store);
    $assert->pageTextNotContains('Healthy');
    $assert->pageTextNotContains('4.0/5');
    $this->drupalLogout();
    $this->drupalGet($store);
    $assert->pageTextNotContains('Healthy');
  }

}
