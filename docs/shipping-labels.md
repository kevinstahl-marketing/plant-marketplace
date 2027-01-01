# Sandbox shipping labels

Enable optional `marketplace_labels` only on a disposable site after config import. Run `ddev drush updatedb -y` and rebuild caches on upgrades. Update 11001 preserves existing labels and starts an empty expense history. Back up the database before updating. It contains private PDFs and seller origins.

## Rehearsal

Local simulation is the default. No network or credentials are needed. Use /seller/sales/packages to save three package presets and /seller/sales/origin for a US ship-from and return address. Use synthetic data only. The Drupal address element and adapter check format. Deliverability and carrier eligibility remain unverified.

From /seller/sales select a paid order with a US checkout shipment, enter packed weight and dimensions, compare rates and explicitly confirm the selected service. Quotes last ten minutes. A changed address or new quote requires another confirmation. Each parcel has one durable claim. Review failed, interrupted and uncertain operations at /admin/commerce/marketplace-labels. Never repeat an ambiguous purchase. Reprint through the original seller page. PDFs are owner protected and may contain full addresses. Sandbox tracking never dispatches an order. Use the separate manual dispatch form with valid tracking only after physical handoff.

## External contract

We chose [EasyPost shipments](https://docs.easypost.com/docs/shipments) for its shipment reference, rate selection, PDF and tracker in one workflow and [refund status](https://docs.easypost.com/docs/shipments/shipping-refund) on that same resource. [Shippo testing](https://docs.goshippo.com/guides/testing) also supports label rehearsals but simulated refund success alone cannot demonstrate pending or rejected outcomes. Neither carrier availability, reliability nor commercial cost was measured. Compare actual account pricing, insurance, adjustments, per-grower origin terms and support before a live decision.

After local preflight, inject runtime variables into an isolated web environment through its secret manager. Never put values in config exports or logs.

- `RR_LABEL_PROVIDER=easypost_test` with `RR_EASYPOST_TEST_KEY` restricted to EZTK test keys enables external quotes. This shares both addresses with EasyPost. Only USPS and UPS test rates in USD are presented.
- `RR_EASYPOST_TEST_BUY=1` separately permits confirmed test buys. An unexpected response, unsupported document host or missing PDF needs manual verification by shipment ID and operation reference.
- `RR_EASYPOST_TEST_REFUND=1` permits one confirmed unused-label request before dispatch. Refresh checks status without repeating the request. A request or unknown outcome blocks downloads. Rejection restores access. Confirmed credit disables reprinting. No second label on that parcel.
- Configure a separate HTTPS test [webhook](https://docs.easypost.com/docs/webhooks) posting to /marketplace-labels/easypost/tracking with a random printable ASCII signing secret of 24–256 characters in `RR_EASYPOST_WEBHOOK_SECRET`. Preserve raw bytes and X-Hmac-Signature. Only matching newer signed test tracker updates change seller status. Equal-second events are ignored. Check provider state manually after a missed update. Remove overrides after testing.

## Accounting and limits

/seller/sales/postage separates providers and shows stage history and net nominal test cost. Purchase records the selected rate once. Confirmed refund records the opposite amount once. Unknown cost stays blank. Compare the base shipment rate with initial postage separately from net buyer shipping after adjustments. Neither value changes commissions, transfers, payouts, tax or buyer agreements. No seller deduction. No automatic buyer refund.

HTTP contract fixtures only. No provider credentials were available. Verify real test PDF host, rate shape, tracking signatures, refund transitions and invoices before relying on this adapter. Live operations have no implementation. Funding policy, carrier adjustments, partial credits, retention and secure email delivery remain open.
