# Controlled Stripe Connect checkout in DDEV

Order **5** is an unpaid order for buyer **2**, created through the auction order manager from sold settlement **5** (auction **11**), with agreement **6**. Merchandise is $24.98, the merchandise commission is $2.50, and seller merchandise proceeds are $22.48. Checkout can add shipping or tax. Keep orders 3 and 4 out of this browser test.

## Prepare the test endpoint

1. In WSL, start a Stripe CLI listener authenticated to the same **test platform account** as the marketplace gateway. Keep it running through return and reconciliation.

   ```sh
   stripe listen --events payment_intent.succeeded --forward-to https://plant-marketplace.ddev.site/payment/notify/marketplace_stripe_test
   ```

2. In the existing ignored `web/sites/default/settings.local.php`, add the following temporary PHP statements. Enter the listener's signing secret privately in place of the placeholder. Preserve the existing settings. Use the CLI listener secret for CLI forwarding. A Dashboard endpoint has its own signing secret.

   ```php
   $config['marketplace_connect.settings']['gateway_id'] = 'marketplace_stripe_test';
   $config['marketplace_connect.settings']['payment_routing_enabled'] = TRUE;
   $config['commerce_payment.commerce_payment_gateway.marketplace_stripe_test']['status'] = TRUE;
   $config['commerce_payment.commerce_payment_gateway.marketplace_stripe_test']['configuration']['webhook_signing_secret'] = 'REPLACE_PRIVATELY';
   ```

3. Run `ddev drush cr`. Run the following read-only preflight from the repository root. Expect a single gateway, test mode, and a configured signing secret.

   ```sh
   ddev drush php:eval '$m=\Drupal::entityTypeManager(); $o=$m->getStorage("commerce_order")->load(5); foreach ($m->getStorage("commerce_payment_gateway")->loadMultipleForOrder($o) as $g) { $p=$g->getPlugin(); echo $g->id()." ".$p->getMode()." signed=".(int)(bool)$p->getWebhookSigningSecret().PHP_EOL; }'
   ```

## Browser and approval point

1. Sign in as user 2 at `https://plant-marketplace.ddev.site`. Open `/checkout/5` directly. Auction orders use the settlement winner's checkout access.
2. Enter a test shipping address and select an offered shipping rate if required. Choose the card option. Continue to review. Check the merchandise amount, shipping, tax and total. Refresh review once.
3. Run the following read-only check. Expect exactly one active reservation, with the same intent before and after refresh. Buyer total is in cents. Seller proceeds should equal 2248 cents plus seller shipping. The commission should remain 250 cents.

   ```sh
   ddev drush sql:query 'SELECT id, status, gateway_id, payment_intent_id, buyer_total, seller_proceeds FROM marketplace_connect_payment_attempt WHERE order_id=5'
   ```

4. **Stop before submitting payment and obtain explicit approval for order 5 and the displayed total.** If review is blocked or totals differ, leave the order and reservation intact for investigation.
5. After approval, use test card `4242 4242 4242 4242`, a future expiry, any three-digit CVC, and a test billing postal code. Submit **once**. Expect the native checkout completion page. Record the event ID and the listener's HTTP result. A 503 requests retry. If the browser fails after confirmation, inspect the existing intent and payment before taking another action.

## Verify the result

- Refresh the completion page and revisit the original browser return in the buyer session. Treat return URLs as sensitive. With a registered test webhook endpoint, resend the **same** success event using Stripe's delivery history. A CLI-forwarded listener is local and does not have a Dashboard resend button. Do not substitute a newly triggered payment event for a replay.
- Verify exactly one completed Commerce payment, a settled reservation, fulfillment and zero balance.

  ```sh
  ddev drush php:eval '$m=\Drupal::entityTypeManager(); $o=$m->getStorage("commerce_order")->loadUnchanged(5); echo $o->getState()->getId()." ".$o->getBalance().PHP_EOL; foreach ($m->getStorage("commerce_payment")->loadMultipleByOrder($o) as $p) {echo $p->id()." ".$p->getState()->getId()." ".$p->getAmount()." ".$p->getPaymentGatewayId().PHP_EOL;}'
  ddev drush sql:query 'SELECT id, status, buyer_total, seller_proceeds FROM marketplace_connect_payment_attempt WHERE order_id=5'
  ```

- In Stripe test mode, verify the charge, seller destination, transfer amount, and fee on the balance transaction. Run the existing reconciliation worker and check the latest snapshot for agreement 6. Expect `matched` and `livemode=0`.

  ```sh
  ddev drush queue:run marketplace_finance_reconciliation
  ddev drush sql:query 'SELECT commerce_payment_id, stripe_received, stripe_fee, reconciliation_status, livemode FROM marketplace_finance_payment_snapshot WHERE transaction_id=6 ORDER BY id DESC LIMIT 1'
  ```

- After completing verification, stop the listener, remove the four temporary override statements, and run `ddev drush cr`. Retain the order, reservation, payment, transfer and reconciliation records. If a delivery is still pending, keep its identifiers and restore the same test endpoint configuration for retry.
