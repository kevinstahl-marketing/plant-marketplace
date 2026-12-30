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
final class ConversationTest extends BrowserTestBase {

  protected static $modules = ['marketplace_notifications'];
  protected $defaultTheme = 'stark';

  public function testPrivateMessages(): void {
    $owner = $this->drupalCreateUser();
    $permissions = ['view marketplace auctions', 'view marketplace sellers', 'place marketplace bids'];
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
    $count = fn () => (int) $db->select('marketplace_message')->countQuery()->execute()->fetchField();
    $this->drupalGet("account/messages/auction/$id");
    $assert->statusCodeEquals(403);
    $this->drupalLogin($buyer);
    $this->drupalGet("auctions/$id");
    $this->clickLink('Contact grower');
    $assert->hiddenFieldExists('form_token');
    $nonce = $assert->hiddenFieldExists('nonce')->getValue();
    $this->submitForm(['body' => 'Is it <script>rooted</script>?'], 'Send message');
    $assert->responseContains('&lt;script&gt;rooted&lt;/script&gt;');
    $assert->responseNotContains('<script>rooted</script>');
    $thread = $db->select('marketplace_thread')->fields('marketplace_thread', ['id'])->execute()->fetchField();
    $path = "account/messages/$thread";
    $assert->hiddenFieldExists('nonce')->setValue($nonce);
    $this->submitForm(['body' => 'Replay'], 'Send message');
    self::assertSame(1, $count());
    $this->drupalLogin($other);
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalGet('admin/reports/marketplace-conversations');
    $assert->statusCodeEquals(403);
    $this->drupalLogin($owner);
    $this->drupalGet("account/messages/auction/$id");
    $assert->statusCodeEquals(403);
    $this->drupalGet('account/messages');
    $assert->pageTextContains('1 unread message');
    $this->drupalGet('account/notifications');
    $assert->pageTextNotContains('rooted');
    $this->clickLink('New marketplace message');
    $this->submitForm([], 'Mark displayed messages read');
    $this->submitForm(['body' => 'Yes, it is.'], 'Send message');
    self::assertSame(2, $count());
    $this->drupalGet('account/messages');
    $assert->pageTextContains('0 unread messages');
    $moderator = $this->drupalCreateUser(['moderate marketplace conversations']);
    $this->drupalLogin($moderator);
    $this->drupalGet("admin/reports/marketplace-conversations/$thread");
    $assert->statusCodeEquals(403);
    $this->drupalLogin($buyer);
    $this->drupalGet($path);
    $assert->pageTextContains('Yes, it is.');
    $this->submitForm([], 'Report conversation to moderators');
    $this->submitForm([], 'Permanently block replies');
    $assert->buttonNotExists('Send message');
    $this->drupalLogin($moderator);
    $this->drupalGet("admin/reports/marketplace-conversations/$thread");
    $assert->pageTextContains('Yes, it is.');
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalLogin($owner);
    $this->drupalGet($path);
    $assert->buttonNotExists('Send message');
    $buyer->block()->save();
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
  }

}
