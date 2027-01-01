# Auction payment development handoff

## Commercial rehearsal at 9a154b1 (January 1, 2027 UTC)

A temporary isolated kernel probe passed 1 test, 114 assertions and 81 deprecations. It used fresh test customers, the existing authorized sandbox grower and genuine Stripe API requests through an in-memory test-only transport. No credentials were saved. The two Checkout session responses were simulated for each setup. Customer, SetupIntent, saved method retrieval, account readiness, PaymentIntent, transfer and reconciliation used genuine test API responses. This is separate from the normal mocked suite.

- Two fixture buyers used saved US addresses and accepted enrollment. The winner `cus_VukP9PQspBKCEK` replaced the initial card with a distinct saved method, withdrew consent, lost access to quotes, then enrolled again via `seti_1UsuucGzePuXAsNn22QgGPJx`. The proxy maxima were USD 19 and 40. The winning price was USD 20.
- The Drupal worker respected the review deadline and a competing lock. Repeated processing resulted in one local payment, one agreement and one settlement mapping. Stripe test intent `pi_3UsuugGzePuXAsNn0rvwP8Ot` yielded one paid charge `ch_3UsuugGzePuXAsNn0aUUxOdr`, independently checked by listing charges for the intent. The USD 26 total included USD 5 shipping and USD 1 tax.
- Transfer `tr_3UsuugGzePuXAsNn0AqE1cyR` to `acct_1Uh1ZMGZ6otFM0JJ` was USD 23 including shipping. USD 2 commission and USD 1 tax remained before a USD 1.05 fee on `txn_3UsuugGzePuXAsNn0ocWNR4H`. The remaining USD 1.95 includes tax. Matching reconciliation twice enabled shipment and the expected notices were recorded without external delivery.
- A temporary CLI listener received genuine event `evt_3UsuugGzePuXAsNn0QgpwGwX`. Original signed bytes were passed to the Commerce gateway onNotify method after local payment. HTTP responses were 200, 200 on captured replay and 400 on an invalid signature. No remote endpoint changed. Concurrent live browser return remains unverified.
- Standalone 390 × 844 Chromium 161.0.8219.4 showed the test indicator, zero visible inputs and no Card option after 25 seconds, with an aborted hCaptcha request. The cause remains unconfirmed. No challenge bypass. Hosted enrollment and browser authentication recovery still require the interactive rehearsal below.

## December 31, 2026 final verification

At `c415c87` all 202 custom tests passed with 5,465 assertions and 100 deprecations. The Commerce deployment rehearsal and optional Chromium dispatch check at `6bf8ef7` used a manual fixture payment. A USD 20.00 auction, USD 5.00 shipping and USD 1.00 tax produced a single USD 26.00 local payment and one agreement. The report showed USD 2.00 commission, USD 18.00 merchandise proceeds and zero verified transfers, with verification pending. No automatic jobs or external transfers were created. Manual dispatch, buyer tracking and notice deduplication passed. This does not change earlier real winner-payment evidence.

## December 31, 2026 Sandbox signature rehearsal

A temporary test-mode Stripe CLI listener received genuine successful standalone SetupIntents. The first delivery for `seti_1Usu2tGzePuXAsNnK2tlBOIL` returned 503 because kernel settings initialization cleared the in-memory signing configuration. Booting the kernel before supplying the temporary signing secret resolved this.

Stripe test-mode `seti_1Usu3HGzePuXAsNnnifWWqaf` succeeded. The listener relayed the original body and signature of `evt_1Usu3IGzePuXAsNnr8We0tfi` through a local HTTP relay into a Drupal kernel POST at `/payment/notify/marketplace_stripe_test`. The Commerce gateway returned 200, the same captured delivery replayed locally returned 200, and an invalid signature returned 400. The relay allowed only a fresh fixture marker and livemode false. No endpoint edits, credentials stored in configuration, hosted interaction or new charges. The gateway intentionally ignores this event after verification. This establishes signature handling only.

A separate hosted test with a prefilled non-deliverable fixture email for `cus_VujhtsSswAcNVn` reached Stripe Checkout in Chromium 161.0.8219.4. It showed the test indicator and no visible inputs or Card option after 15 seconds. An hCaptcha request aborted. No challenge was bypassed and no completion was observed. This standalone session was outside Drupal. The documented test connected account still reported submitted details, enabled payouts and active transfers on a read-only CLI lookup. A local parcel test replayed a reduced account observation against a fixture platform. The repeatable sale script uses fully simulated account responses and a manual test payment.

The disposable gateway has no API keys and remains disabled. Complete the supported interactive browser step below on a key-configured isolated session with a test-ready seller. Use a fresh bound PaymentIntent for overlapping browser and signed payment completion, then check one payment, one destination transfer, one agreement, matched fees and fulfillment. The standalone setup does not satisfy hosted enrollment, replacement, withdrawal or recovery acceptance.

## December 30, 2026 acceptance boundary

The locked disposable deployment has zero Commerce stores, zero payment gateways, no auctions, no published USD store, and disabled enrollment, charging, settlement worker and mail delivery. Registration remains admin-only. The enrollment request already specifies hosted setup mode, USD, card only, a customer and HTTPS Checkout host validation. The earlier missing card fields cannot be attributed to a missing card payment option from this evidence. No new external payment, listener or real hosted completion was attempted. The isolated setup/replacement, proxy winner and concurrent completion tests passed 3 tests and 225 assertions with 90 deprecations using local transports.

Use the [sandbox rehearsal](#next-sandbox-rehearsal) on a disposable configured site. In an interactive supported browser with JavaScript and cookies available, start a **fresh** session from the buyer payment page. Check that the hosted origin and test indicator are correct. Complete any legitimate browser challenge manually. If fields remain missing, record only browser version, frame origins and failed request status codes, without session URLs, payloads or secrets. Stop at an unresolved challenge. On return verify the customer and SetupIntent binding, replace through the same page and withdraw consent. Confirm that a new enforced bid fails until fresh consent and auction-specific confirmation. Then run the authentication-required recovery and duplicate delivery checks below.

Combined shipping remains a product decision. Keep separate orders, payment allocations, quotes and shipments. A future opt-in could group packing by seller, destination and dispatch window after each order independently clears fulfillment checks. Link the shared parcel and tracking to every participating order, keep auditable item allocation and reject mixed destination or handling terms. Any shipping discount needs a separate approved pricing and consent design before bidding. Do not change existing authorizations, agreements or refunds.

The completed application checkpoint `54cb0d3` passed 199 isolated tests and 5,111 assertions with 100 deprecations. Local Stripe fixtures verified declines, authentication-required recovery, confirmation ambiguity, scheduled reconciliation and shipping. The December 30 Chromium direct and proxy runs were auction-only. No additional genuine Stripe acceptance is claimed. The disposable Commerce deployment correctly refused publication for a fixture seller without a verified payment account. Its gateway, store and tax configuration must be provisioned separately before hosted acceptance.

US exclusions are optional, empty on upgrade and checked at quote, transactional bid authorization, winner preparation and Commerce shipping-rate calculation. Without enrollment, restricted bids fail closed. Both time-based reminder settings default to zero and are independent of payment retries. The reminder tests checked that the Stripe request list stayed unchanged. See [the final verification and next milestone](CURRENT_STATUS.md#december-30-final-verification-and-next-milestone).

## December 29, 2026 sandbox authentication and listener

The disposable Chromium and Stripe CLI probe used a validated test key and a loopback-only receiver. It verified Stripe CLI forwarding signatures and timestamps in memory and matched the test customer and unique fixture metadata. No remote endpoints were changed. The listener was stopped. The test account was `acct_1SrUgdGzePuXAsNn`.

- Hosted setup created a real test Checkout session for `cus_VtzmGQmSYbwb9N`. The hosted page loaded Stripe frames, but even after 45 seconds it exposed the Link email field and no card entry fields. An hCaptcha request was aborted. The session stayed open. The cause of the missing card fields is unconfirmed. Hosted setup, replacement and consent withdrawal in the real Drupal journey remain open.
- Independent API setup `seti_1UsBnfGzePuXAsNnvxKzgS0K` succeeded. The listener verified `evt_1UsBnfGzePuXAsNnP5CFMiXU`. A second setup with the [Stripe always-authenticate test method](https://docs.stripe.com/testing) returned requires_action. Chromium completed the genuine Stripe test ACS challenge. Retrieval showed `seti_1UsBtLGzePuXAsNnnI3e36uy` succeeded with `pm_1UsBtLGzePuXAsNnRNxLFHVz` attached to the same customer. The listener verified `evt_1UsBtwGzePuXAsNnVmiTv5Hm`.
- Standalone off-session intent `pi_3UsBuTGzePuXAsNn0IwlTWRu` returned authentication_required and requires_payment_method. After a read confirmed zero received and the expected customer and allocation, an on-session confirmation on that original intent returned requires_action. Chromium completed the test challenge. The listener verified payment_failed `evt_3UsBuTGzePuXAsNn0lhE16zj`, requires_action `evt_3UsBuTGzePuXAsNn0APFLGsP` and succeeded `evt_3UsBuTGzePuXAsNn0MfPgt8o`.
- Expected and observed USD 26.00 captured, USD 23.00 transferred to `acct_1Uh1ZMGZ6otFM0JJ`, USD 3.00 retained before fees. Charge `ch_3UsBuTGzePuXAsNn0Nnm0JtB`, transfer `tr_3UsBuTGzePuXAsNn0fM57hAM`, balance transaction `txn_3UsBuTGzePuXAsNn0Xc4hyYV`. Actual fee USD 1.44. A fresh read returned exactly one successful charge with one transfer and no charge for the initial authentication failure.

This probe exercised Stripe directly. It did not create a Commerce order, determine a marketplace commission or verify Drupal payment placement. The signed inbound events reached the isolated receiver, not the Commerce webhook handler. The separate Drupal baseline passed 5 tests and 287 assertions with 91 deprecations using local Stripe transports. It covered overlapping HTTP return and webhook requests, setup replacement, winner recovery access, a response lost after confirmation, and scheduled reconciliation through dispatch. Complete the next rehearsal below with an interactive hosted session and scoped delivery to the disposable Commerce gateway.

### December 29 application verification

Implementation `5c388ed` passed the complete isolated suite with 191 tests, 4,769 assertions and 100 deprecations. The proxy winner test retains the simulated reconciliation, dispatch and tracking checks and verifies the two buyer actions after shipment. Conversations check the mapped order and winner for closed auction contact. Reviews require an owned completed auction order, retained payment coverage through the fulfillment guard and shipped parcels. Neither feature grants checkout access or initiates payment. These tests use local fixtures. The genuine Stripe objects above remain separate evidence. See [the deployment and regression handoff](CURRENT_STATUS.md#december-29-verification).

## December 28, 2026 sandbox acceptance

At `701fafb` the disposable Drupal 11.4.14 kernel ran the proxy auction on the isolated PHPUnit database. Two buyers authorized maxima of USD 19 and 40. The lifecycle closed at USD 20 and the order cron hook handed off one win. The fixture advanced the worker clock through the 60 minute review. The retained site stayed on Drupal 11.4.10 with payment routing off and its marketplace gateway disabled. No retained jobs or customer mail ran.

| Evidence | Result |
| --- | --- |
| Winning test customer | `cus_VtZi64ZCKcHTDY` |
| Successful off-session SetupIntent and saved card | `seti_1UrmYpGzePuXAsNnSrehes7z`, `pm_1UrmYpGzePuXAsNn3ISpVAby` |
| Worker PaymentIntent and captured charge | `pi_3UrmYtGzePuXAsNn0Dcvcy9n`, `ch_3UrmYtGzePuXAsNn0FYUZXw1` |
| Expected and received | USD 26.00 including 5.00 shipping and 1.00 tax |
| Destination and transfer | `acct_1Uh1ZMGZ6otFM0JJ`, `tr_3UrmYtGzePuXAsNn0dFxdu1p` |
| Expected and observed seller proceeds | USD 18.00 merchandise plus 5.00 shipping, transferred 23.00 |
| Platform allocation | USD 2.00 commission plus 1.00 tax retained through transfer amount |
| Balance transaction | `txn_3UrmYtGzePuXAsNn0ZsvCtYo`, Stripe fee 1.05 and charge net 24.95 before transfer. The transport fixture's 0.90 fee is synthetic. |
| Success event | `evt_3UrmYtGzePuXAsNn0kkxjBbX` retrieved from Stripe, locally signed twice, gateway HTTP 200 both times |
| Local observations | One Commerce payment after replay, fulfillment state, reconciliation matched twice, shipment permission granted only after match |

**Limits.** The temporary kernel probe used real test-mode Stripe API calls for Customers, off-session SetupIntents using Stripe's test method fixture, saved method retrieval, payment creation, binding, confirmation and observations. It simulated the hosted Checkout session around each setup. Hosted UI completion requires an interactive test checkout. The signature used an ephemeral local secret. External delivery to an isolated listener remains open. No remote endpoint was changed. The acceptance test ran 97 assertions with 81 deprecations and one PHPUnit risky flag from printing the sanitized object trace. The first probe stopped before intent creation because its guard expected a boolean where the Stripe transport encodes false as text. A separate fresh fixture produced the recorded charge. A subsequent read-only retrieval verified the test customer, captured charge, amounts, destination and fee. The temporary test credential was removed. The separate decline run below exercised the hardened worker.

### Separate decline and recovery at 85e66d5

A second disposable proxy sale used Stripe's [decline after attaching test method](https://docs.stripe.com/testing). The sandbox customer `cus_VtZsX6rAuQ2wZf` enrolled through SetupIntent `seti_1UrmiWGzePuXAsNndEhzw8Xf` with saved method `pm_1UrmiWGzePuXAsNn3ckhtQax`. The hosted session wrapper was again simulated. The revised worker received an actual test-mode card decline on `pi_3UrmicGzePuXAsNn1MGfTXXZ` and changed to manual recovery. The failed charge `ch_3UrmicGzePuXAsNn1D6eH2oX` had no transfer. The buyer gateway reused that same intent. After checking the definitive failure and zero received amount, the probe simulated the buyer's on-session submission with a different Stripe test method through the API. Stripe captured `ch_3UrmicGzePuXAsNn1QcWqReY`. The intent received USD 26.00 with USD 2.00 commission metadata. Transfer `tr_3UrmicGzePuXAsNn1pOtyxPx` sent USD 23.00 to the same test destination. The local reconciliation trace matched with a USD 1.05 Stripe fee on `txn_3UrmicGzePuXAsNn1snJjn9T`. The retrieved event was `evt_3UrmicGzePuXAsNn13cbQhxi`.

This is diagnostic evidence. PHPUnit reported an error because the temporary probe accessed the absent transfer property on the failed charge. No probe assertions are counted. An independent read-only retrieval using optional-field handling confirmed one failed charge without a transfer and one successful charge with the expected transfer. No payment was replayed to resolve the diagnostic. Browser submission through Stripe's hosted payment UI and genuine inbound event delivery still need acceptance.

### Next sandbox rehearsal

1. Use the disposable project instructions below. Keep the retained site's gateway, routing, worker and cron settings untouched. Use a new empty disposable database and site UUID with no historical orders, captured mail and no automatic scheduler. Use test keys through local secret overrides and validate the platform and the seller's test account mapping with the existing client provider. Abort on any live object, wrong destination, missing binding or unexpected amount.
2. Mirror the setup in `WinnerLifecycleTest::testProxyWinner` on the disposable site. Use the dedicated marketplace gateway in test mode, a published USD store, a dedicated worker, active seller, two test buyers and matching WI tax rule and estimate at 5% excluding shipping. Limit payment routing, enrollment, bid enforcement and automatic payment to this database. Use an isolated signed webhook listener with a fresh secret. Never forward unfiltered historical events to a retained route.
3. Complete hosted setup for both disposable buyers via `/account/auction-payment` with explicit consent, then verify the saved methods. Publish a USD 15 proxy listing with USD 1 increment and USD 5 US shipping. Confirm the two maxima above. Run disposable site cron at close, after handoff, and after the review window. Check the reports and the original Stripe intent before any further processing. Stop on uncertain submission and use retrieval only.
4. Compare against the amounts above and the actual Stripe balance transaction. Verify the delivered Stripe signature, repeat delivery of the same event only to this disposable gateway, check for one order, payment, agreement and transfer, and verify dispatch and notices. Remove temporary credentials and forwarding afterwards. Never replay this recorded sale.

## December 22 recovery checkpoint

Tested a disposable DDEV web project with the committed lockfile (Drupal 11.4.14, PHP 8.4.18), nginx/PHP-FPM, the existing isolated `marketplace_test` database and local Stripe transports. The initial autopay and seller baseline ran 44 tests and 1,735 assertions with one failure. A paid proxy winner could not ship after matched reconciliation because rendering the address added a Drupal field attribute. With the fix, the proxy winner, operations access and buyer navigation tests passed 3 tests and 135 assertions with 92 dependency deprecations.

The retained site bootstrapped on Drupal 11.4.10. Read-only checks showed test mode, routing off, no settlement worker, admin-only registration and request-triggered cron disabled. Pending settlement IDs were 1, 9, 10 and 12. No retained jobs were run. The dated commands and acceptance gates below describe earlier checkpoints.

## Automatic winner payment development

The December 15 working tree introduces a test-only path for new, explicitly authorized bids. Manual checkout is available during review and for recovery. Historical order mappings alone cannot create an automatic charge job. Prior checkout instructions below describe retained evidence and the original manual path.

| Boundary | Current implementation |
| --- | --- |
| Enrollment | The signed-in bidder selects an owned Commerce billing profile and uses the default eligible shipping profile. Stripe Checkout setup mode collects the card. A server retrieval checks the hosted session, test platform, buyer, customer, successful off-session SetupIntent, attached card and expiration. The private consent row records the exact text, acceptance time, verification and withdrawal. New consent supersedes the old consent. Existing bids retain the consent they used. |
| Bid | The server quotes the seller's flat shipping charge for an eligible country and a configured destination tax estimate. A second submission confirms the maximum bid and estimated total. The bid transaction records the destination, billing address, consent, amount and terms. Private offers remain private. |
| Handoff | A sold settlement, its mapped order and its winner's opted-in bid identify one review record. Preparing the order copies its billing and shipping details, rates a single parcel through Commerce and refreshes taxes. The review clock starts after successful preparation. Missing eligibility or pricing sends the win to buyer review. |
| Initiation | Manual checkout and the worker arbitrate the review record before using the existing payment coordinator. The worker checks component limits at the final public price. It confirms the bound intent using a separate confirmation key derived from the same reservation. The original completion and reconciliation services remain responsible for the local payment and fulfillment transition. |
| Changes and interruptions | Replacing the card, withdrawing consent or modifying the saved address requires fresh authorization. An in-flight confirmation retains its intent. Observation retrieves the original payment and never releases a reservation based on elapsed time. Investigate a retained confirmation with the existing payment-status command and Stripe test records. |

### Disposable verification commands

Use a **separate DDEV project and database** with the working tree copied in, an independently installed locked dependency tree, a concurrently served nginx/PHP-FPM endpoint, test mail collection and Stripe fixture transports. Never point these commands at the retained site. The test database name below is reserved for PHPUnit. From the root of that disposable project run:

```sh
ddev composer install
ddev exec php -v
ddev exec composer show drupal/core
ddev exec bash -c 'find web/modules/custom -type f \( -name "*.php" -o -name "*.module" -o -name "*.install" \) -print0 | xargs -0 -n1 php -l'
ddev mysql -e 'CREATE DATABASE IF NOT EXISTS marketplace_test; GRANT ALL ON marketplace_test.* TO "db"@"%";'
ddev exec mkdir -p /tmp/marketplace-browser-output
ddev exec env SIMPLETEST_DB=mysql://db:db@db/marketplace_test SIMPLETEST_BASE_URL=http://web BROWSERTEST_OUTPUT_DIRECTORY=/tmp/marketplace-browser-output vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/marketplace_autopay/tests
ddev exec env SIMPLETEST_DB=mysql://db:db@db/marketplace_test SIMPLETEST_BASE_URL=http://web BROWSERTEST_OUTPUT_DIRECTORY=/tmp/marketplace-browser-output vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/marketplace_order/tests
ddev exec env SIMPLETEST_DB=mysql://db:db@db/marketplace_test SIMPLETEST_BASE_URL=http://web BROWSERTEST_OUTPUT_DIRECTORY=/tmp/marketplace-browser-output vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom
git diff --check
```

On a disposable installed copy with the baseline config, rehearse `ddev drush updatedb -y`, `ddev drush en marketplace_autopay -y` and `ddev drush cr`. Confirm Commerce Tax and the seller flat shipping method are installed. Each approved beta destination needs an estimate entry with country, administrative area, postal code, tax type machine name, integer basis points and a shipping-tax flag. Configure and verify actual Commerce tax rules separately. An empty tax result cannot establish a zero rate. Exercise a zero-rated destination with an explicit computed zero adjustment. Retain the closed enrollment and disabled routing defaults on the retained site.

**Verification gates before activation.** Exercise hosted setup, replacement and withdrawal with a local Stripe transport. Exercise direct and proxy competition, price a sale below its proxy maximum and verify the window from prepared-order availability. Advance cron across the boundary, overlap it with immediate checkout and replay the worker and signed success notification. Inspect a single payment, agreement, transfer, reconciliation and eligible seller shipment. Rehearse decline, required authentication, a crash before confirmation, ambiguous remote success, tax/rate changes and buyer recovery. Complete notification and operator acceptance after this financial slice passes. Real grower eligibility, tax coverage, delivery monitoring, operator identity and deployment secrets need deployment-owner verification before beta.

## December 13 independent-request verification

Commerce releases its update lock when it saves the paid balance. The return and notification handlers now reacquire that lock before taking the placement row lock. The browser test follows the winner’s checkout link, overlaps both HTTP requests and forces a retryable 503 by holding the payment lock. After release, the identical signed request returns 200. The payment, settlement mapping, agreement and attempt rows and the snapshot and refund proposal counts match before and after both deliveries. Four isolated runs passed with 40 assertions each using a local fixture transport.

Run the overlap suite against a concurrently served site. For DDEV, point `SIMPLETEST_BASE_URL` at the web service and `SIMPLETEST_DB` at the separate `marketplace_test` database. In a clean patched build, PHP’s built-in development server intermittently returned 500 because the test lock timed out waiting for a second HTTP worker. Under nginx/PHP-FPM, three consecutive targeted runs observed contention, redirected the buyer and passed all 40 assertions. Keep the lock assertion enabled so a serialized HTTP run fails visibly.

A December 13 read-only check found one stored payment each for orders 6 and 7. Order 7 still has a settled reservation, matched reconciliation, a 3,250-cent observed transfer and a 121-cent fee. Effective mode was test, routing and the dedicated gateway were disabled, the temporary listener file and documented local override markers were absent, and the host and web container had no Stripe process.

## Current acceptance status, December 10, 2026

Order 7 is retained paid evidence. The preflight and submission instructions further down describe the historical acceptance window. Order 7 received a genuine Stripe-forwarded success, independently verified transfer and matched reconciliation on December 7. The December 10 read-only status check still showed payment 6, settled reservation 112, 3,500 buyer cents, 3,250 observed transfer cents and a 121-cent fee.

The new `ConcurrentCompletionTest` drives the authenticated Commerce return and signed notification endpoints concurrently on separate HTTP connections to an isolated Drupal site. A test-only lock backend holds the return until the notification actually contends for its order lock. The Stripe transport serves fixture retrievals locally. The browser completes checkout. The first notification can succeed or receive a retryable 503 during placement. Redelivery of the identical signed payload must return 200. The test compares the payment, reservation, settlement mapping and agreement rows, and snapshot and refund proposal counts before and after replay. It also verifies zero balance, completed checkout and buyer access to placed order details.

The independent-request and duplicate-delivery regression gates now have local HTTP coverage. A second Stripe-originated delivery of the historical event remains unobserved. DDEV's effective configuration is test mode, routing off, with the dedicated gateway disabled. The temporary listener file was absent, the local settings contained none of the documented listener override markers, and no Stripe CLI process was present on the host or in the web container. These checks used local records only.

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

## Winner order handoff, December 8, 2026

The order module now includes a cron handoff for closed sales. It picks up existing and new sold settlements without an order mapping, in settlement ID order, up to 25 per run. It calls the existing order manager, which locks the settlement and records the mapping and financial agreement in one transaction. The job skips mapped fixtures, including order 7. Each failed settlement is logged on the `marketplace_order` channel. Later runs advance through the backlog and revisit failures when the scan wraps. The trusted manual procedure above is still available.

To activate the handoff on an installation, set `marketplace_order.settings.worker_uuid` to the UUID of a dedicated, active Drupal account with the existing `marketplace_order_worker` role and verify `store_uuid` identifies the intended Commerce store. An empty worker UUID disables the handoff. Both the install default and the repository export leave it empty. Cron uses the worker only while preparing orders and restores the calling account afterward. Activation will process outstanding eligible historical settlements as well as future sales. Check the pending backlog before setting the worker.

The account menu links to **My auction wins** at `/account/auction-wins`. A sold settlement appears under its winner while the order is pending. Once the mapped order is ready, the winner can open Commerce checkout for a draft or order details for a placed order, subject to the existing route access checks. The account page does not initiate a payment. Continue using the dedicated gateway preflight before any sandbox payment acceptance exercise.

### Verification

The new `SettlementHandoffTest` exercises auction closure, the disabled and unauthorized worker paths, a failed store lookup and retry, repeat processing, the commission split, winner checkout discovery and outsider exclusion. Run it against the separate test database from the project root.

```sh
ddev exec env SIMPLETEST_DB=mysql://db:db@db/marketplace_test vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/marketplace_order/tests
```

DDEV verification on December 8 used the separate marketplace_test database. The handoff kernel test initially lacked the Commerce Shipping field storage. Installing the module configuration in the test fixture fixed the failure. The rerun passed 1 test and 86 assertions. Auction unit and kernel suites passed 57 tests and 574 assertions. Connect and finance passed 66 tests and 924 assertions. PHPUnit reported 76 deprecations in the order run and 72 in the Connect and finance run. Both Git whitespace checks passed. The worker remains disabled by default. These runs did not submit a payment or exercise a browser.

## Seller fulfillment, December 8, 2026

The account menu links active sellers with `manage own marketplace sales` to `/seller/sales`. Both the list and the individual sale resolve ownership through the sold settlement and its order mapping. The seller can see payment and order state before payment. Once Commerce shows a paid auction order in fulfillment, the seller can view its shipping destination, select the parcel and carrier, and enter tracking.

Checkout normally prepares the shipment. Dispatch reuses it, including its shipping method and charges. For a paid order missing a shipment, the seller enters the confirmed shipping address and Commerce packs the order. An orphan shipment or an ambiguous pack requires operator review. Dispatch updates one parcel under the Commerce order lock and completes the order once every parcel has shipped. The winner can see carrier, tracking and status in My auction wins. The workflow guards also check payment before the native ship and fulfill transitions.

The configuration export grants the seller role the new permission and supplies the carrier list in `marketplace_order.fulfillment`. Include these changes in the normal configuration deployment and rebuild Drupal caches. The carrier records who transported the parcel, independently of the rate purchased during checkout.

DDEV order kernel verification passed 3 tests and 273 assertions, including the seller form, two active sellers, direct route and service authorization, unpaid and duplicate dispatch, shipment creation and reuse, buyer tracking and unchanged totals and agreement. PHPUnit reported 80 deprecations. A read-only runtime check confirmed Connect test mode with payment routing off. All shipment mutations used isolated test orders.

## Buyer journey and fulfillment authorization, December 10, 2026

The previously interrupted buyer browser run had passed. The account history now includes direct bids and private proxy participation. It shows the bidder's position while open, waits for settlement at expiry, and reads the winner from the recorded settlement. My auction wins links to authorized checkout or placed order details and the buyer's Commerce order history. Shipment dispatch requires completed local payment balances and authorized access to the sale or native Commerce update access. Generated browser output is ignored.

The isolated DDEV regression run passed 128 tests and 1,821 assertions, with 93 deprecations. Browser coverage included registration under a disposable visitor policy, role-gated bidding and account navigation. Kernel tests covered winner-only checkout, placed order details, cross-seller transition denial and both shipment form submission paths.

## Operational follow-up

Before activating settlement handoff, use `marketplace:settlement-status --format=json` to review the historical backlog and worker status. The status command reads local state and does not run cron. After correcting a failed handoff, verify its mapped order and financial agreement. For a payment retry, retain the original reservation and intent identity. An overlapping HTTP 503 signals that delivery needs retry. Verify the resulting payment count and reconciliation using `marketplace:payment-status`. Scheduler setup, local backlog and log channels are documented in the [deployment and monitoring notes](CURRENT_STATUS.md#deployment-and-monitoring).
