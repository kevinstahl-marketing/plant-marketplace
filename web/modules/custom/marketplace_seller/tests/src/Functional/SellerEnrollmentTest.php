<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_seller\Functional;

use Drupal\Core\Config\FileStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_seller')]
#[RunTestsInSeparateProcesses]
final class SellerEnrollmentTest extends BrowserTestBase {

  use \Drupal\Core\Test\AssertMailTrait;

  protected static $modules = ['marketplace_auction', 'marketplace_connect', 'marketplace_order', 'marketplace_notifications'];
  protected $defaultTheme = 'stark';

  public function testApplicationAndApproval(): void {
    $sync = new FileStorage(dirname(\Drupal::root()) . '/config/sync');
    foreach (['marketplace_buyer', 'marketplace_seller'] as $id) {
      Role::create($sync->read('user.role.' . $id))->save();
    }
    $this->container->get('entity_type.manager')->getStorage('view')
      ->create($sync->read('views.view.marketplace_admin_sellers'))->save();
    $this->container->get('router.builder')->rebuild();
    $assert = $this->assertSession();
    $this->config('user.settings')->set('register', 'visitors')->set('verify_mail', TRUE)->save();
    $this->drupalGet('user/register');
    $name = $this->randomMachineName();
    $this->submitForm(['name' => $name, 'mail' => $name . '@example.com'], 'Create new account');
    $users = $this->container->get('entity_type.manager')->getStorage('user');
    $accounts = $users->loadByProperties(['name' => $name]);
    $new = reset($accounts);
    self::assertNotFalse($new);
    self::assertFalse($new->hasRole('marketplace_buyer'));
    self::assertFalse($new->hasRole('marketplace_seller'));
    self::assertNotEmpty($this->getMails(['to' => $new->getEmail()]));
    $this->drupalGet('seller/apply');
    $assert->statusCodeEquals(403);

    $buyer = $this->drupalCreateUser();
    $buyer->addRole('marketplace_buyer');
    $buyer->save();
    $this->drupalLogin($buyer);
    $this->drupalGet('seller/apply');
    $this->submitForm(['name' => 'Nursery', 'location' => 'Portland',
      'description' => 'Plants', 'shipping_policy' => 'Domestic'], 'Submit application');
    $seller = $this->container->get('marketplace_seller.manager')->getSellerForUser((int) $buyer->id());
    self::assertSame('pending', $seller->get('status')->value);
    self::assertFalse($users->loadUnchanged($buyer->id())->hasRole('marketplace_seller'));
    $edit = 'admin/marketplace/sellers/' . $seller->id() . '/edit';
    foreach ([$edit, 'seller/payments', 'seller/sales', 'seller/profile'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $admin = $this->drupalCreateUser(['administer marketplace sellers']);
    $this->drupalLogin($admin);
    $this->drupalGet($edit);
    $this->submitForm(['status' => 'active'], 'Save seller');
    $assert->statusCodeEquals(200);
    $events = fn () => $this->container->get('database')->select('marketplace_notice', 'n')
      ->fields('n', ['kind'])->orderBy('kind')->execute()->fetchCol();
    self::assertSame(['applied', 'approved'], $events());
    $other = $this->drupalCreateUser();
    $pending = \Drupal\marketplace_seller\Entity\Seller::create([
      'name' => 'Another nursery', 'user_id' => $other->id(), 'status' => 'pending',
      'location' => 'Portland', 'description' => 'Plants', 'shipping_policy' => 'Domestic',
    ]);
    $pending->save();
    $this->drupalGet('admin/marketplace/sellers/' . $pending->id() . '/edit');
    $this->submitForm(['status' => 'rejected'], 'Save seller');
    self::assertFalse($users->loadUnchanged($other->id())->hasRole('marketplace_seller'));
    self::assertSame(['applied', 'applied', 'approved', 'rejected'], $events());
    $this->drupalGet('admin/marketplace/sellers', ['query' => ['status' => 'active']]);
    $assert->pageTextContains('Nursery');
    self::assertTrue($users->loadUnchanged($buyer->id())->hasRole('marketplace_seller'));
    $this->drupalLogin($buyer);
    $this->drupalGet('seller/apply');
    $assert->pageTextContains('Your application was approved');
    $assert->linkExists('Review payment setup');
    $assert->linkExists('Create an auction');
    $this->drupalGet('seller/payments');
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Payment account setup is currently unavailable.');
    $this->drupalGet('seller/sales');
    $assert->statusCodeEquals(200);
    $this->drupalLogin($admin);
    $this->drupalGet($edit);
    $this->submitForm(['status' => 'suspended'], 'Save seller');
    $actual = $users->loadUnchanged($buyer->id());
    self::assertFalse($actual->hasRole('marketplace_seller'));
    self::assertTrue($actual->hasRole('marketplace_buyer'));
    $this->drupalLogin($buyer);
    $this->drupalGet('seller/apply');
    $assert->pageTextContains('Selling is unavailable');
    $assert->linkNotExists('Create an auction');
    $this->drupalGet('seller/payments');
    $assert->statusCodeEquals(403);
  }

}
