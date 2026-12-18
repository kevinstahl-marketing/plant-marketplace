<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_autopay\Service\SetupVerification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('marketplace_autopay')]
final class SetupVerificationTest extends UnitTestCase {

  #[DataProvider('cases')]
  public function testOwnershipAndReadiness(?string $part, array $changes): void {
    $record = ['site' => 'fixture', 'uid' => 12, 'session_id' => 'cs_a', 'customer_id' => 'cus_a'];
    $objects = [
      'session' => ['id' => 'cs_a', 'customer' => 'cus_a', 'status' => 'complete',
        'client_reference_id' => '12', 'livemode' => FALSE, 'mode' => 'setup', 'setup_intent' => 'seti_a'],
      'intent' => ['id' => 'seti_a', 'customer' => 'cus_a', 'status' => 'succeeded',
        'metadata' => ['marketplace_buyer_id' => '12', 'marketplace_site' => 'fixture'], 'livemode' => FALSE,
        'usage' => 'off_session', 'payment_method' => 'pm_a'],
      'method' => ['id' => 'pm_a', 'customer' => 'cus_a', 'type' => 'card', 'livemode' => FALSE,
        'card' => ['exp_year' => 2027, 'exp_month' => 1]],
    ];
    if ($part !== NULL) {
      $objects[$part] = $changes + $objects[$part];
      $this->expectException(\DomainException::class);
    }
    SetupVerification::verify($record, $objects['session'], $objects['intent'], $objects['method'], strtotime('2027-01-31 UTC'));
    self::assertNull($part);
  }

  public static function cases(): iterable {
    yield 'valid through expiration month' => [NULL, []];
    foreach (['session', 'intent', 'method'] as $part) {
      yield "$part customer mismatch" => [$part, ['customer' => 'cus_b']];
      yield "$part live object" => [$part, ['livemode' => TRUE]];
    }
    yield 'foreign session' => ['session', ['id' => 'cs_b']];
    yield 'foreign account' => ['session', ['client_reference_id' => '13']];
    yield 'incomplete setup' => ['session', ['status' => 'open']];
    yield 'payment session' => ['session', ['mode' => 'payment']];
    yield 'wrong setup intent' => ['intent', ['id' => 'seti_b']];
    yield 'wrong usage' => ['intent', ['usage' => 'on_session']];
    yield 'action required' => ['intent', ['status' => 'requires_action']];
    yield 'foreign metadata' => ['intent', ['metadata' => ['marketplace_buyer_id' => '13']]];
    yield 'foreign site' => ['intent', ['metadata' => ['marketplace_buyer_id' => '12', 'marketplace_site' => 'other']]];
    yield 'substituted card' => ['method', ['id' => 'pm_b']];
    yield 'detached card' => ['method', ['customer' => NULL]];
    yield 'non-card' => ['method', ['type' => 'link']];
    yield 'expired card' => ['method', ['card' => ['exp_year' => 2026, 'exp_month' => 12]]];
  }

}
