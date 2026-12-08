# Auction payment development handoff

## Retained fixtures and evidence

| Order | Purpose | Retained evidence |
| --- | --- | --- |
| 3 | Unpaid regression fixture | Keep available for read-only regression checks. |
| 4 | First settled test payment | Payment 3, reservation 94, agreement 5. Buyer 1500 cents, seller 1350, commission 150, fee 74. Fulfillment, zero balance, matched. |
| 5 | Verified browser checkout | Auction 11, sold settlement 5, winner 2, agreement 6, payment 4, reservation 111. Merchandise 2498 cents, shipping 1000, buyer 3498, seller 3248, commission 250, fee 121, platform remainder 129. Fulfillment, zero balance, matched. |

The order 5 transfer was independently verified through Stripe CLI during the original test. Its historical snapshot predates the transfer observation fields, so payment-status can show an empty observed transfer. Preserve the original snapshot. The first forwarded delivery returned 400 on a signing-secret mismatch. Two locally signed replays of the genuine success event returned 200 after configuration was corrected, with one payment retained. A genuine forwarded 200 and overlapping browser and webhook requests on independent server connections still require a fresh controlled test.

## Order 6 paid through native Stripe

Auction 17, sold settlement 11, agreement 7 and winning buyer 6 map to order 6. The browser submission used the native test gateway `stripe_test` while marketplace routing was disabled. Order 6 reached fulfillment and checkout completion with zero balance and exactly one completed $35.00 payment, Commerce payment 5. There is no marketplace reservation or reconciliation snapshot. A read-only Stripe retrieval matched the Commerce payment to a succeeded test intent for 3500 USD cents, with no destination on the intent and no transfer on the charge. The balance transaction showed a 132-cent fee and 3368 cents net. Agreement 7 records a 250-cent commission. The intended 3250-cent seller transfer did not occur on this charge.

Preserve order 6 as a paid native-gateway fixture. Use a fresh sold auction and unpaid order for the next Connect checkout. Verify that the effective order-specific gateway list contains only the signed marketplace test gateway before opening checkout. A genuine forwarded marketplace completion remains outstanding.

The previous broad suite completed with 124 passing tests and 1,479 assertions. The broad rerun after migrating the reconciliation queue attribute passed the same 124 tests and 1,479 assertions, with 74 deprecations and 12 PHPUnit metadata deprecations. After converting custom test group metadata to attributes, the affected Connect and finance suites passed 64 tests and 809 assertions, with 72 dependency deprecations and zero PHPUnit deprecations. All 108 custom PHP files passed lint. Drush status and recovery help bootstrapped normally, and the unmapped CLI operator was denied recovery. The regression coverage includes duplicate delivery, lock contention and refund proposals using isolated fixtures. The overlap test uses two lock owners and a PHP Fiber within one process. Independent simultaneous HTTP requests, a genuine Stripe-forwarded 200, and a matched post-payment snapshot with the new transfer fields remain acceptance gates.

## Pending acceptance fixture

Auction 18 closed as sold settlement 13. Agreement 8 maps it to draft order 7 for winning buyer 7 and seller profile 1. The initial preflight found no payment or reservation. Merchandise is 2500 cents, commission 250 cents and seller merchandise proceeds 2250 cents. With the $10 test shipping rate and zero tax, review should reserve 3500 cents for the buyer and 3250 cents for the seller. Use this existing unpaid fixture when resuming.

Before the local override was applied, preflight on order 7 returned zero gateways. After the temporary private override and cache rebuild, Commerce offered exactly `marketplace_stripe_test`. Connect and the gateway were in test mode, routing was enabled, the active signing secret matched the private file, one test listener targeted the correct endpoint, and the winner had checkout access. No reservation or payment existed at that check. Keep the one-time login private and stop at browser review for order-specific approval.

All new auction payments require the available dedicated test gateway. Disabling routing removes auction payment options. The native Stripe review pane and server initiation paths enforce the same boundary on stale selections. Already-issued browser secrets can remain usable at Stripe, so preserve in-flight records. Native settlement requires an existing local intent belonging to the order and gateway, a matching remote amount and currency, and an already submitted or authorized intent. Marketplace returns and signed webhooks retain their reservation-based completion path. Ordinary Commerce orders continue using native gateways.

After approved submission, record the listener HTTP response, payment, transfer, fee and reconciliation snapshot. Verify concurrency on isolated fixtures, then remove the marked order 7 block from the ignored local settings file, remove the temporary listener file, stop the listener and confirm routing is off. The successful preflight alone does not establish a forwarded 200 or payment completion.

## Sold auction to checkout

Auction lifecycle processing closes eligible auctions and settlement records the sale. A batch failure is logged against its auction ID and processing continues with other candidates. Inspect persistent failures before retrying. A closed, sold settlement needs an explicit order handoff. In the existing trusted order-management context invoke `marketplace_order.auction_order_manager->createOrder($settlementId)` using the **settlement ID**. The service locks the settlement, validates the closed auction, winner, seller, price and store, and creates or retrieves its mapped Commerce order. The order-ready hook records its financial agreement within the transaction. Use an authorized operator with store reference access if preparing a fixture through a bootstrapped Drupal shell.

Verify the mapping in `marketplace_order_settlement` and the agreement in `marketplace_finance_transaction` for the new order, then hand its checkout URL to the winning buyer. Follow the [fresh-order browser procedure](stripe-connect-checkout.md).

## Interrupted checkout

- A preparing reservation pins the gateway, agreement, allocation and idempotency identity. After a timeout or ambiguous response, retain it. Independently identify the existing test intent from the platform records using its reservation metadata before issuing recovery. Escalate ambiguous or multiple matches.
- An active reservation identifies a verified intent. A decline can leave the intent awaiting a new payment method. An abandoned session can resume against a reusable intent. An elapsed time alone is insufficient evidence for release.
- For success, completion verifies gateway ownership, remote charge and financial terms, serializes local completion, and settles the reservation. A bound success on an otherwise unattached draft order can restore the missing attachment. Conflicting markers, changed allocations or a different gateway require investigation.
- A verified cancellation can release a matching reservation. Processing, uncertain API responses and incomplete verification retain protection. A retry after contention uses the original identity. New payment routing can remain disabled throughout explicit recovery.

## Operator commands

From the DDEV project use the following commands, replacing each shell variable with the independently identified test record.

```sh
ddev drush marketplace:payment-status "$ORDER_ID" --format=json
ddev drush marketplace:recover-payment "$ORDER_ID" "$INTENT_ID"
ddev drush marketplace:payment-status "$ORDER_ID" --format=json
```

Status reads local records only. Recovery is an explicit local financial mutation and uses Stripe retrievals. It checks the reservation and test gateway, verifies the known intent and records success, releases a verified canceled attempt, or reports the retained state. Compare the resulting reservation, payment count and latest reconciliation. Inspect the marketplace_connect log for order ID, Drupal actor, effective OS UID and outcome. After a transient failure, repeat against the same order and intent.

Grant the restricted Drupal permission `recover marketplace payments` only to a designated active operator. Drush normally boots anonymously. For an authorized deployment, the site owner can map a trusted effective OS UID to the operator's Drupal UID in private site settings, for example `$settings['marketplace_connect.recovery_operators'][1005] = 42;`. These IDs are examples. Check the effective identity inside the Drush container with `ddev exec id -u`. Anyone sharing that OS identity would inherit the mapping. Leave it unmapped on shared shells unless everyone with that access is authorized. This milestone supplies no mapping.

## Reconciliation and queues

Payment saves schedule reconciliation. Cron scans eligible test payments in payment ID order, at most 50 per batch, and resumes after its cursor when the previous queue drains. After the last page it waits an hour before starting a new sweep. A worker failure is logged and retries the same queue item with a five-minute delay inside a fifteen-minute window. An exhausted item leaves the queue and the payment remains eligible for a later scan. A persistent backlog can delay scanning. Monitor queue depth, worker error logs and the latest observation for the affected payment. A matched historic snapshot is evidence as of its observation time. Use the scoped reconciliation procedure in the checkout runbook for a fresh test payment.

## Refund decisions before execution

The local proposal service reserves explicit component amounts against a reconciled, unrefunded test payment and records the actor, reason, request UUID and snapshot. Multiple partial proposals share the original component limits. Withdrawal preserves the audit record. Execution remains disabled.

| Decision | Alternatives and consequence | Recommended decision process |
| --- | --- | --- |
| Merchandise, shipping and tax | Line-specific and proportional allocation produce different partial refunds and rounding residuals. Shipping eligibility depends on fulfillment. | Approve line-level rules, a rounding rule for the final partial refund and tax treatment before execution. |
| Seller reversals and commission | Reversing the full seller share, a proportion, or an explicit concession changes who funds the refund. | Require an explicit balanced allocation and caps against the actual transfer and original commission. |
| Processing fees | Platform absorption and seller recovery produce different net proceeds. | Agree responsibility for nonreturned fees and record actual fee observations separately. |
| Disputes and negative balances | Automatic recovery exposes sellers to debits. Platform funding exposes the marketplace to loss. | Define liability, reserves, insufficient-funds handling and escalation with finance before automation. |
| Authorization and retries | One operator is simpler. Independent approval reduces error on irreversible operations. | Decide approval thresholds and separation of duties. Require durable external operation IDs, same-key retries and reconciliation of ambiguous results before enabling execution. |

The next verification milestone is one explicitly approved fresh checkout with genuine Stripe forwarding, followed by independent-request overlap and unchanged financial counts. Keep transfer observation and refund proposals on isolated fixtures. Routing stays disabled by default.

## Successful Stripe Connect acceptance test — 2026-12-07

Order 7 completed a controlled Stripe Connect sandbox checkout.

- Auction: 18
- Settlement: 13
- Financial agreement: 8
- Buyer: 7
- Commerce order: 7
- Commerce payment: 6
- Payment reservation: 112
- Gateway: marketplace_stripe_test
- Merchandise: 2500 cents
- Shipping: 1000 cents
- Tax: 0 cents
- Buyer payment: 3500 cents
- Seller transfer: 3250 cents
- Gross platform commission: 250 cents
- Stripe processing fee: 121 cents
- Net platform revenue: 129 cents

Verified:
- Review refresh reused the same reservation and PaymentIntent.
- Stripe confirmed test mode and the intended destination.
- Browser checkout completed successfully.
- Genuine Stripe payment_intent.succeeded delivery returned HTTP 200.
- Commerce recorded exactly one completed payment.
- Order reached fulfillment with zero outstanding balance.
- Payment reservation settled.
- Stripe transfer was independently verified.
- No transfer reversal occurred.
- Financial reconciliation matched the observed transfer and fee.
- Stripe balance transaction was pending availability.

Remaining acceptance work:
- Independent overlapping-request concurrency verification.
- Explicit duplicate-delivery acceptance verification.
- Confirm temporary local configuration cleanup.
- Actual refund execution remains intentionally deferred.
- Production readiness and deployment remain separate milestones.

Preserve order 7 and all associated financial records.
Do not reuse it for a fresh payment test.
