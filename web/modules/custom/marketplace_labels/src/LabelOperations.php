<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;

final class LabelOperations extends ControllerBase {

  /** Each monetary observation is counted once, independently of the sale. */
  public function expenses(): array {
    $seller = \Drupal::service('marketplace_order.sales')->sellerId($this->currentUser());
    if (!$seller) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
    }
    $query = \Drupal::database()->select('marketplace_label_entry', 'e');
    $query->condition('e.seller_id', $seller);
    $totals = clone $query;
    $totals->fields('e', ['provider'])->groupBy('e.provider');
    $totals->addExpression('SUM(CASE WHEN e.expense > 0 THEN e.expense ELSE 0 END)', 'gross');
    $totals->addExpression('SUM(CASE WHEN e.expense < 0 THEN -e.expense ELSE 0 END)', 'refunds');
    $money = static fn ($value) => $value === NULL ? '—' : number_format((int) $value / 100, 2);
    $summary = [];
    foreach ($totals->execute() as $row) {
      $summary[] = [$row->provider, $money($row->gross), $money($row->refunds), $money($row->gross - $row->refunds)];
    }
    $query->join('marketplace_label', 'l', 'e.operation = l.operation AND e.order_id = l.order_id AND e.seller_id = l.seller_id');
    $entries = $query->fields('e', ['order_id', 'stage', 'expense', 'created', 'provider'])
      ->fields('l', ['collected', 'parcel'])
      ->orderBy('e.created', 'DESC')->orderBy('e.operation')->orderBy('e.stage')
      ->extend(PagerSelectExtender::class)->limit(25)->execute();
    $rows = [];
    foreach ($entries as $entry) {
      $rate = $entry->stage === 'purchased' ? $entry->collected : NULL;
      $rows[] = [
        gmdate('Y-m-d H:i:s', (int) $entry->created),
        \Drupal\Core\Link::createFromRoute($this->t('Order @id', ['@id' => $entry->order_id]),
          'marketplace_labels.prepare', ['sale' => $entry->order_id, 'parcel' => $entry->parcel]),
        $entry->provider, $entry->stage, $money($rate), $money($entry->expense),
        $rate === NULL ? '—' : $money($rate - $entry->expense),
      ];
    }
    return [
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      'intro' => ['#plain_text' => $this->t('Test USD only. Shipment rates exclude adjustments. No seller deductions or buyer refunds. Unconfirmed costs remain blank. History begins when expense recording was installed.')],
      'summary' => [
        '#type' => 'table', '#rows' => $summary,
        '#header' => [$this->t('Provider'), $this->t('Purchased'), $this->t('Refunded'), $this->t('Net test cost')],
        '#empty' => $this->t('No sandbox postage recorded.'),
      ],
      'entries' => [
        '#type' => 'table', '#rows' => $rows,
        '#header' => [$this->t('Time (UTC)'), $this->t('Sale'), $this->t('Provider'), $this->t('Stage'), $this->t('Shipment rate'), $this->t('Expense change'), $this->t('Rate less initial cost')],
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

  public function report(): array {
    $records = \Drupal::database()->select('marketplace_label', 'l')
      ->fields('l', ['order_id', 'parcel', 'operation', 'state', 'changed'])
      ->condition('state', ['pending', 'failed', 'uncertain', 'refund_requested', 'refund_uncertain', 'refund_pending', 'refund_rejected'], 'IN')
      ->orderBy('changed')->orderBy('parcel')
      ->extend(PagerSelectExtender::class)->limit(25)->execute();
    $rows = [];
    foreach ($records as $row) {
      $rows[] = [$row->order_id, $row->parcel, $row->operation, $row->state, gmdate('Y-m-d H:i:s', (int) $row->changed)];
    }
    return [
      '#cache' => ['max-age' => 0],
      'warning' => ['#plain_text' => $this->t('Check each operation with the provider before taking action. Never repeat an uncertain purchase.')],
      'records' => [
        '#type' => 'table', '#rows' => $rows, '#empty' => $this->t('No label requests require review.'),
        '#header' => [$this->t('Order'), $this->t('Parcel'), $this->t('Operation'), $this->t('Status'), $this->t('Updated (UTC)')],
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
