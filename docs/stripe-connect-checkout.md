# Controlled Stripe Connect checkout in DDEV

Order **5 is paid and reconciled**. Order **6** is also paid through native Stripe. Preserve both, paid order 4 and unpaid regression order 3. Every new browser test needs a fresh sold auction and an unpaid order belonging to its winner. Record the auction, settlement, agreement, buyer and order IDs before starting. See the [payment handoff](payment-reliability-handoff.md) for order creation and recovery.

## Prepare a fresh checkout

1. Use an isolated DDEV test environment with a test platform and onboarded test seller. Set the shell variable `ORDER_ID` to the new numeric Commerce order ID. Run `ddev drush marketplace:payment-status "$ORDER_ID" --format=json`. Expect a draft order with zero payments. Check the sale price, commission agreement and expected seller proceeds.
2. In the isolated DDEV project, use the same authenticated **test** Stripe CLI profile for both commands below. The first command pipes the CLI signing secret into a private file in the web container. The second keeps the listener running and redacts its secret from terminal output. The container and user names below are for this DDEV project.

   ```sh
   set -o pipefail
   stripe listen --print-secret | docker exec -i -u work ddev-plant-marketplace-web sh -c 'umask 077; mkdir -p "$HOME/.marketplace-checkout"; cat > "$HOME/.marketplace-checkout/listener-secret"'
   stripe listen --events payment_intent.succeeded --forward-to https://plant-marketplace.ddev.site/payment/notify/marketplace_stripe_test 2>&1 | sed -u -E 's/whsec_[[:alnum:]_]+/[redacted]/g'
   ```

3. Have the environment owner supply the current listener signing secret to the marketplace gateway through the private configuration mechanism. For the isolated checkout window, the effective marketplace gateway ID must be `marketplace_stripe_test`, routing enabled and that gateway active in test mode. Keep shared and exported routing defaults disabled. If the isolated configuration is unavailable, stop here.
   For this isolated site the operator can use the following temporary statements in the existing ignored local settings file. Remove the block after the test window.

   ```php
   $listener_file = '/home/work/.marketplace-checkout/listener-secret';
   $listener_secret = is_readable($listener_file) ? trim(file_get_contents($listener_file)) : '';
   if (preg_match('/^whsec_[A-Za-z0-9]+$/D', $listener_secret)) {
     $config['marketplace_connect.settings']['gateway_id'] = 'marketplace_stripe_test';
     $config['marketplace_connect.settings']['payment_routing_enabled'] = TRUE;
     $config['commerce_payment.commerce_payment_gateway.marketplace_stripe_test']['status'] = TRUE;
     $config['commerce_payment.commerce_payment_gateway.marketplace_stripe_test']['configuration']['webhook_signing_secret'] = $listener_secret;
   }
   unset($listener_secret, $listener_file);
   ```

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
7. Stop the listener, remove the temporary isolated overrides, delete the test listener file with `ddev exec rm -f /home/work/.marketplace-checkout/listener-secret`, and rebuild caches. Retain the new financial records and any pending delivery IDs. A successful browser return alone leaves genuine webhook delivery unverified.
