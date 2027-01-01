<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;

/** Exercises the provider boundary without network access or valid postage. */
final class LocalProvider implements LabelProvider {

  public function rates(ShippingSpecification $package, array $destination, array $origin, string $operation): array {
    $volume = $package->lengthMm * $package->widthMm * $package->heightMm;
    $units = (int) ceil(max($package->weightGrams, $volume / 5000) / 500);
    return ['provider' => 'local', 'rates' => ['Ground' => 400 + 75 * $units, 'Express' => 900 + 120 * $units]];
  }

  public function purchase(string $operation, string $service, int $cents, array $quote, array $destination): ?array {
    if (!in_array($service, ['Ground', 'Express'], TRUE)) {
      return NULL;
    }
    $tracking = 'DEMO-' . strtoupper(substr(hash('sha256', $operation), 0, 16));
    // Only fixed ASCII and generated references enter this 4 x 6 inch document.
    $stream = "BT /F1 15 Tf 18 390 Td (SANDBOX - NO POSTAGE) Tj 0 -34 Td ($service) Tj 0 -24 Td ($tracking) Tj ET\n";
    $objects = [
      '<< /Type /Catalog /Pages 2 0 R >>',
      '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
      '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 288 432] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
      '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
      '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
      $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
      $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $pdf .= $xref . "trailer\n<< /Root 1 0 R /Size 6 >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
    return compact('tracking', 'pdf');
  }

}
