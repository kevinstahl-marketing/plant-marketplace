# Controlled Stripe Connect checkout in DDEV

Order **5 is paid and reconciled**. Preserve it, paid order 4 and unpaid regression order 3. Every new browser test needs a fresh sold auction and an unpaid order belonging to its winner. Record the auction, settlement, agreement, buyer and order IDs before starting. See the [payment handoff](payment-reliability-handoff.md) for order creation and recovery.

## Prepare a fresh checkout

1. Use an isolated DDEV test environment with a test platform and onboarded test seller. Set the shell variable `ORDER_ID` to the new numeric Commerce order ID. Run `ddev drush marketplace:payment-status "$ORDER_ID" --format=json`. Expect a draft order with zero payments. Check the sale price, commission agreement and expected seller proceeds.
2. Start the listener for that same test platform in a private terminal. Keep its signing secret out of logs, tickets and Git.

   ```sh
   stripe listen --events payment_intent.succeeded --forward-to https://plant-marketplace.ddev.site/payment/notify/marketplace_stripe_test
   ```

3. Have the environment owner supply the current listener signing secret to the marketplace gateway through the private configuration mechanism. For the isolated checkout window, the effective marketplace gateway ID must be `marketplace_stripe_test`, routing enabled and that gateway active in test mode. Keep shared and exported routing defaults disabled. If the isolated configuration is unavailable, stop here.
4. After any scoped configuration change, rebuild caches. Substitute the fresh order ID for `12345` in this preflight. Expect only the marketplace gateway, in test mode, with a configured signing secret.

   ```sh
   ddev drush cr
   ddev drush php:eval '$m=\Drupal::entityTypeManager(); $o=$m->getStorage("commerce_order")->load(12345); foreach ($m->getStorage("commerce_payment_gateway")->loadMultipleForOrder($o) as $g) { $p=$g->getPlugin(); echo $g->id()." ".$p->getMode()." signed=".(int)(bool)$p->getWebhookSigningSecret().PHP_EOL; }'
   ```

## Browser verification

1. Sign in as the settlement winner at `https://plant-marketplace.ddev.site`. Open `/checkout/<ORDER_ID>`. Enter a test shipping address, select shipping and the card option, and continue to review. Check merchandise, shipping, tax, commission and seller proceeds against this order's agreement.
2. Run the following command before and after refreshing review. Substitute the same fresh order ID. Expect one active reservation with the same intent and amounts both times.

   ```sh
   ddev drush sql:query 'SELECT id, status, gateway_id, payment_intent_id, buyer_total, seller_proceeds FROM marketplace_connect_payment_attempt WHERE order_id=12345'
   ```

3. **Stop before confirming payment. Obtain explicit approval for this order and the displayed total.** After approval, use test card `4242 4242 4242 4242`, future expiry, three-digit CVC and test billing postal code. Submit once. Record the native checkout result, genuine event ID and listener HTTP response. Keep the return URL private. If confirmation is ambiguous, use the recovery procedure before retrying.
4. Run `ddev drush marketplace:payment-status "$ORDER_ID" --format=json`. Verify fulfillment, one completed payment, a settled reservation and zero balance. To check payment state and balance directly, substitute the fresh order ID below.

   ```sh
   ddev drush php:eval '$m=\Drupal::entityTypeManager(); $o=$m->getStorage("commerce_order")->loadUnchanged(12345); echo $o->getBalance().PHP_EOL; foreach ($m->getStorage("commerce_payment")->loadMultipleByOrder($o) as $p) {echo $p->id()." ".$p->getState()->getId()." ".$p->getAmount().PHP_EOL;}'
   ```

5. In the test platform's records verify the charge, destination, actual transfer and processing fee. To take a scoped reconciliation observation, substitute the **new Commerce payment ID** in `ddev drush php:eval '\Drupal::service("marketplace_finance.stripe_reconciliation")->reconcile(12345);'`. Run payment-status again. Expect matched reconciliation and observed transfer and fee equal to Stripe's amounts.
6. Check the genuine forwarded delivery returned HTTP 200. A 400 requires checking the endpoint and listener secret. For a retryable 503, retain the original event for redelivery. Where a registered test endpoint supports redelivery, resend that same event and revisit the buyer return. Check the payment ID and settled reservation remain identical. Record locally signed replays separately from Stripe-originated deliveries.
7. Stop the listener, remove the temporary isolated overrides and rebuild caches. Retain the new financial records and any pending delivery IDs. A successful browser return alone leaves genuine webhook delivery unverified.
