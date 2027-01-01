<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;

final class LabelOperations extends ControllerBase {

  public function report(): array {
    $records = \Drupal::database()->select('marketplace_label', 'l')
      ->fields('l', ['order_id', 'parcel', 'operation', 'state', 'changed'])
      ->condition('state', ['pending', 'failed', 'uncertain'], 'IN')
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
