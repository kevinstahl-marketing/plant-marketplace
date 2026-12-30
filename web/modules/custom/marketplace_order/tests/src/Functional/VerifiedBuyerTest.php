<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Functional;

use Drupal\Core\Config\FileStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\OneTimeAuthentication;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
final class VerifiedBuyerTest extends BrowserTestBase {

  protected static $modules = ['marketplace_order'];
  protected $defaultTheme = 'stark';

  public function testVerifiedOnly(): void {
    $assert = $this->assertSession();
    $this->drupalGet('account/marketplace');
    $assert->statusCodeEquals(403);
    $sync = new FileStorage(dirname(\Drupal::root()) . '/config/sync');
    $role = Role::create($sync->read('user.role.marketplace_buyer'));
    $role->save();
    $config = $this->config('marketplace_auction.settings');
    self::assertFalse($config->get('verified_buyer_registration'));
    $this->config('user.settings')->set('register', 'visitors')->set('verify_mail', TRUE)->save();
    $users = $this->container->get('entity_type.manager')->getStorage('user');
    foreach (['manual', 'verified', 'unsafe'] as $mode) {
      $config->set('verified_buyer_registration', $mode !== 'manual')->save();
      if ($mode === 'unsafe') {
        $role->grantPermission('administer users')->save();
      }
      $this->drupalGet('user/register');
      $name = $this->randomMachineName();
      $this->submitForm(['name' => $name, 'mail' => $name . '@example.com'], 'Create new account');
      $accounts = $users->loadByProperties(['name' => $name]);
      $buyer = reset($accounts);
      self::assertFalse($buyer->hasRole('marketplace_buyer'));
      $this->drupalGet($this->container->get(OneTimeAuthentication::class)->generateOneTimeLoginUrl($buyer, immediate: TRUE));
      $this->drupalGet('account/marketplace');
      $assert->statusCodeEquals(200);
      $buyer = $users->loadUnchanged($buyer->id());
      self::assertSame($mode === 'verified', $buyer->hasRole('marketplace_buyer'));
      self::assertFalse($buyer->hasPermission('administer users'));
      self::assertFalse($buyer->hasRole('marketplace_seller'));
      $assert->pageTextContains($mode === 'verified' ? 'account checks passed' : 'Buyer approval is required');
      $this->drupalLogout();
    }
  }

}
