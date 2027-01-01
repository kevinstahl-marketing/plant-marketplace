<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Accept only signed, newer observations for the original purchased tracker. */
final class TrackingController implements ContainerInjectionInterface {

  public function __construct(private readonly Connection $db, #[\SensitiveParameter] private readonly string $secret) {}

  public static function create(ContainerInterface $container): static {
    $secret = getenv('RR_LABEL_PROVIDER') === 'easypost_test' ? getenv('RR_EASYPOST_WEBHOOK_SECRET') : '';
    return new static($container->get('database'), (string) $secret);
  }

  public function receive(Request $request): Response {
    if (!preg_match('/^[ -~]{24,256}$/D', $this->secret)) {
      return new Response('', 503);
    }
    $raw = $request->getContent();
    if (strlen($raw) > 1048576) {
      return new Response('', 413);
    }
    $expected = 'hmac-sha256-hex=' . hash_hmac('sha256', $raw, $this->secret);
    if (!hash_equals($expected, (string) $request->headers->get('X-Hmac-Signature'))) {
      return new Response('', 403);
    }
    $event = json_decode($raw, TRUE, 32);
    $tracker = $event['result'] ?? NULL;
    if (!is_array($tracker) || ($event['mode'] ?? '') !== 'test' || ($tracker['mode'] ?? '') !== 'test'
      || ($event['description'] ?? '') !== 'tracker.updated' || ($tracker['object'] ?? '') !== 'Tracker') {
      return new Response('', 204);
    }
    foreach (['id' => 'trk_', 'shipment_id' => 'shp_', 'tracking_code' => '', 'updated_at' => ''] as $key => $prefix) {
      if (!is_string($tracker[$key] ?? NULL) || !$tracker[$key] || !str_starts_with($tracker[$key], $prefix)) {
        return new Response('', 400);
      }
    }
    $status = $tracker['status'] ?? '';
    $id = $event['id'] ?? '';
    if (!is_string($id) || !preg_match('/^evt_[A-Za-z0-9]{1,56}$/D', $id)
      || !in_array($status, ['unknown', 'pre_transit', 'in_transit', 'out_for_delivery', 'delivered', 'available_for_pickup', 'return_to_sender', 'failure', 'cancelled', 'error'], TRUE)
      || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $tracker['updated_at'])) {
      return new Response('', 400);
    }
    $time = strtotime($tracker['updated_at']);
    if (!$time || $time > time() + 300) {
      return new Response('', 400);
    }
    $this->db->update('marketplace_label')->fields([
      'tracking_event' => $id, 'tracking_status' => $status, 'tracking_time' => $time,
    ])->condition('tracker', $tracker['id'])->condition('remote_id', $tracker['shipment_id'])
      ->condition('tracking', $tracker['tracking_code'])->condition('tracking_time', $time, '<')
      ->condition('tracking_event', $id, '<>')->condition('state', 'refunded', '<>')->execute();
    return new Response('', 204);
  }

}
