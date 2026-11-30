<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Site\Settings;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Receives signed Stripe Connect account events.
 */
final class ConnectWebhookController extends ControllerBase {

  public function receive(Request $request): JsonResponse {
    $secret = (string) Settings::get(
      'marketplace_connect_webhook_secret',
      ''
    );

    if (!str_starts_with($secret, 'whsec_')) {
      return new JsonResponse([
        'error' => 'Webhook unavailable.',
      ], 503);
    }

    $signature = $request->headers->get('Stripe-Signature', '');

    try {
      $event = Webhook::constructEvent(
        $request->getContent(),
        $signature,
        $secret,
        300,
      );
    }
    catch (\UnexpectedValueException | SignatureVerificationException $exception) {
      return new JsonResponse([
        'error' => 'Invalid webhook.',
      ], 400);
    }

    if ($event->livemode !== FALSE) {
      return new JsonResponse([
        'error' => 'Unsupported environment.',
      ], 400);
    }

    if ($event->type !== 'account.updated') {
      return new JsonResponse(['received' => TRUE]);
    }

    $accountId = (string) ($event->account ?? '');
    $objectId = (string) ($event->data->object->id ?? '');

    if (!str_starts_with($accountId, 'acct_')
      || $accountId !== $objectId) {
      return new JsonResponse([
        'error' => 'Invalid account event.',
      ], 400);
    }

    try {
      \Drupal::service('marketplace_connect.event_processor')
        ->processAccountUpdate(
          (string) $event->id,
          $accountId,
        );
    }
    catch (\Exception $exception) {
      \Drupal::logger('marketplace_connect')->error(
        'Connected account synchronization failed for event @event.',
        ['@event' => (string) $event->id],
      );

      // Stripe can retry unsuccessful deliveries.
      return new JsonResponse([
        'error' => 'Synchronization failed.',
      ], 503);
    }

    return new JsonResponse(['received' => TRUE]);
  }

}
