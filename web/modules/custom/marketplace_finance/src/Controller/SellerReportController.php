<?php

declare(strict_types=1);

namespace Drupal\marketplace_finance\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\marketplace_finance\Service\SellerReport;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class SellerReportController extends ControllerBase {

  public function __construct(private readonly SellerReport $reports) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_finance.seller_report'));
  }

  private function data(Request $request): array {
    [$from, $to] = $this->reports->period($request->query->getString('period', '30'),
      $request->query->getString('from'), $request->query->getString('to'));
    $data = ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
    foreach ($this->reports->totals($from, $to) as $field => $value) {
      $data[$field] = in_array($field, ['outstanding', 'sales', 'awaiting_verification'], TRUE)
        ? $value : ($value === NULL ? '' : number_format($value / 100, 2, '.', ''));
    }
    return $data;
  }

  public function overview(Request $request): array {
    $data = $this->data($request);
    $range = ['period' => 'custom', 'from' => $data['from'], 'to' => $data['to']];
    $links = [Link::createFromRoute($this->t('All sales'), 'marketplace_order.sales')];
    foreach (['today' => $this->t('Today'), 'week' => $this->t('Last 7 days'), '30' => $this->t('Last 30 days'), 'month' => $this->t('This month'), 'previous' => $this->t('Previous month')] as $period => $label) {
      $links[] = Link::createFromRoute($label, 'marketplace_finance.seller_report', [], ['query' => compact('period')]);
    }
    $links[] = Link::createFromRoute($this->t('Download summary CSV'), 'marketplace_finance.seller_csv', [], ['query' => $range]);
    $rows = [];
    foreach ([
      'outstanding' => $this->t('Orders with outstanding balances'),
      'sales' => $this->t('Paid sales'),
      'merchandise_amount' => $this->t('Gross merchandise'),
      'average' => $this->t('Average selling price'),
      'commission_amount' => $this->t('Marketplace commission'),
      'seller_proceeds' => $this->t('Seller merchandise proceeds'),
      'shipment_rates' => $this->t('Recorded shipment rates'),
      'verified_transfers' => $this->t('Verified transfers'),
      'observed_refunds' => $this->t('Refunds on verified transfers'),
      'awaiting_verification' => $this->t('Paid sales awaiting transfer verification'),
    ] as $field => $label) {
      $rows[] = [$label, $data[$field] === '' ? '—' : $data[$field]];
    }
    return [
      '#cache' => ['max-age' => 0, 'contexts' => ['user', 'url.query_args']],
      'links' => ['#theme' => 'item_list', '#items' => $links],
      'range' => [
        '#type' => 'inline_template',
        '#template' => '<form method="get"><input type="hidden" name="period" value="custom"><label>{{ "From"|t }} <input type="date" required name="from" value="{{ from }}"></label> <label>{{ "Through"|t }} <input type="date" required name="to" value="{{ to }}"></label> <button type="submit">{{ "Apply dates"|t }}</button></form>',
        '#context' => $range,
      ],
      'notes' => ['#plain_text' => $this->t('By agreement date (UTC), inclusive. Paid sales use the current Commerce balance and fulfillment status. Shipment rates exclude adjustments. Verified transfers and refunds use the latest matched Stripe observations across the period’s agreements. Bank payouts and available balances are unknown.')],
      'totals' => ['#type' => 'table', '#rows' => $rows, '#header' => [$this->t('Measure'), $this->t('Count or USD')]],
    ];
  }

  public function csv(Request $request): Response {
    // Only canonical dates, fixed column names and formatted numbers enter CSV.
    $data = $this->data($request);
    $stream = fopen('php://temp', 'w+');
    fputcsv($stream, array_keys($data), escape: '');
    fputcsv($stream, array_values($data), escape: '');
    rewind($stream);
    $content = stream_get_contents($stream);
    fclose($stream);
    return new Response($content, 200, [
      'Content-Type' => 'text/csv; charset=UTF-8',
      'Content-Disposition' => 'attachment; filename="sales-usd.csv"',
      'Cache-Control' => 'private, no-store',
      'X-Content-Type-Options' => 'nosniff',
    ]);
  }

}
