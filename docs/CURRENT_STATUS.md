# Plant Marketplace — Development Handoff

## December 31, 2026 seller operations and label rehearsal

- `f465e3d` adds the optional [sandbox label module](shipping-labels.md). `c415c87` adds private package presets at /seller/sales/packages. No real postage, dispatch, financial adjustment or external communication occurs on confirmation. Three final targeted label kernel cases passed 309 assertions with 78 deprecations.
- `22b7de5` adds /seller/sales/report and /seller/sales/report.csv. Two fulfillment cases passed 282 assertions with 81 deprecations. One mocked lifecycle case passed 140 assertions with 83 deprecations, including loss of verified transfer status on discrepancy. One enrollment and seller browser journey passed 62 assertions with 87 deprecations. These runs overlap the full suite.
- `2020282` limits the synthetic tax zone to the quoted postal code. `380270a` adds a [reproducible proxy sale](marketplace-deployment.md) with one USD 26 manual fixture payment. A 375 px Chromium test observed overlapping label confirmations returning 303 and a completed read-only 200, one purchased simulation, two byte-identical no-store PDFs, a separate dispatch control and the expected CSV totals. A buyer was denied access. The signed Stripe event and the separate hosted browser blocker are recorded in the [payment handoff](payment-reliability-handoff.md).
- The initial 202-test run produced 4,319 assertions, 17 container errors and 100 deprecations. All errors were missing marketplace_order.sales in the payment kernel fixture. `71a21ab` loads the actual dependency chain. Two targeted cases passed 137 assertions with 77 deprecations. The corrected pre-preset run passed 202 tests and 5,441 assertions in 17m32s with 103 deprecations including three extra Canvas notices on the Standard host.
- Final application checkpoint `c415c87` passed **202 tests and 5,465 assertions** in 17m03s with **100 deprecations** and zero errors, failures, skipped or risky tests. The isolated PHP 8.4.18 suite used the marketplace_test database. Custom modules, config/sync and composer.lock compared equal to the test copy. All 220 module PHP, install and module files, both PHP rehearsal scripts, five custom JS files, the Node smoke script and shell scripts passed syntax checks. Composer validation and Git whitespace checks passed.
- A fresh deployment at `c415c87` completed two imports, zero drift before fixtures, database updates, the seven-schema preflight, two public 200s and 21 private 403s. The optional module installed cleanly. The earlier rehearsal upgraded to the preset code with no pending updates and passed preflight again. The final browser harness at `6bf8ef7` additionally proved explicit manual dispatch, correct buyer tracking, reprint after dispatch and one buyer shipment notice after two collection passes. It used captured local mail with delivery disabled. No carrier, bank, Shopify or historical settlement activity was initiated.
- See [operations and capacity results](marketplace-operations.md) and [private beta gates](private-beta-checklist.md). Next, complete interactive hosted setup on a separate sandbox deployment with a distinct test identity and isolated settings. Avoid reusing the synthetic seller or a retained site's customer idempotency namespace.

## December 31, 2026 Restricted Commerce deployment

On feat/stripe-connect, `0cce125` supersedes the previous empty Commerce rehearsal. The [deployment script](marketplace-deployment.md) ran from a committed tree in an independent DDEV project with the locked dependencies. Standard install, two imports, database update, cache rebuild, zero pre-fixture drift, provisioning and both preflight checks passed. Seven module schemas validated. Anonymous requests returned two public 200s and nineteen private 403s without redirects. Existing retained data was untouched. See the payment handoff for the narrower Stripe result.

## December 30, 2026 auction development

Recovered clean `feat/stripe-connect` at `e09f077`. The retained site, historical settlements 1, 9, 10 and 12, registration policy, Stripe endpoints and all processing switches remain unchanged. The disposable project uses the committed lockfile and isolated marketplace_test database. See [payment prerequisites and combined shipping](payment-reliability-handoff.md#december-30-2026-acceptance-boundary).

- `788fc0f` orders the 100-watch batch and 50-delivery batch by active auction deadline with stable ties. Grower grouping is unchanged. Inspect urgent_due and oldest_due_seconds with `ddev drush marketplace:notice-status --format=json`. Six delivery tests passed with 424 assertions and 78 deprecations including a 101-watch fixture. The first batch test invoked multiple workers through the existing mail callback. Single-pass measurement now isolates one dispatcher while separate tests retain reentrancy.
- `1ac0b58` adds `GET /auction-status?ids=1,2` for up to 50 public auction IDs. Responses are private and non-storable. Buyer position and winner links are separate from public fields. Configure marketplace_auction.settings poll_seconds (20 by default, minimum 5). The last two minutes use five seconds. Hidden tabs pause. Expiry asks the server, which alone determines settlement. The bid history remains a page-load snapshot. The form preserves typed amounts, with the minimum updated separately. Live browser and buyer authorization checks passed 2 tests with 83 assertions and 87 deprecations. A mobile Chromium fixture used mocked network responses to verify batched countdowns, retained focus and amount, retry and closure. It did not contact Stripe.

Discovery and seller details are available on /auctions, /seller/auctions/create and the edit and detail pages. Optional plant data stays blank on existing lots. The database plan for the active deadline query changed from a status scan with filesort to a range on marketplace_open_deadline on the empty upgrade copy. This measures the plan only. The directory remains limited to open listings since scheduled pages are private. Updates 11011–11013 applied on the disposable Drupal site. Discovery and seller creation checks passed 2 tests with 69 assertions and 87 deprecations.

### Current application checkpoint

The current implementation is `54cb0d3`. Changes are on `feat/stripe-connect`. No retained installation updates, worker runs, public registration changes, real mail, Stripe transactions or Shopify changes were made.

- `2b5ec09` added search, filters, sorting and optional seller details. For a shareable directory example, use `/auctions?plant_form=Rooted%20cutting&window=ending&sort=low`. Search uses bounded SQL results with escaped substring matching. Upcoming auctions remain private under the existing access policy. User-entered plant descriptions, classifications and quantities are protected after bidding.
- `e36a33f` added Duplicate as draft and Relist as draft under `/seller/auctions/{id}/manage`. The confirmation form is at `/seller/auctions/{id}/copy`. It copies a limited field list with existing media references. Review the photos before publishing. The draft has no bids, order, settlement or authorization. Sold lots and closed lots without an unsold settlement are ineligible. Three copy, ownership, settlement and seller browser cases passed with 102 assertions and 87 deprecations.
- `62517f3` registered participating bidders from new accepted bids, including immediate proxy losses. Final-hour preferences cover both watches and bidding. Overlapping relationships share a single event. Unwatching removes the watch reason. A participating buyer can turn off the shared ending preference. Losing bidders and growers with canceled or unsold auctions receive outcomes. Payment and fulfillment reminders are one-time notices measured from the initial action notice. Set `marketplace_notifications.settings` keys `payment_reminder_hours` and `shipment_reminder_hours` to positive whole hours to opt in on a disposable site. Both default to zero. Existing eligibility is checked at delivery. No reminder retries a charge. Six local cases passed with 485 assertions and 84 deprecations.
- `bb51da8` added the unread count to the account menu in the existing header. Do not also place the separate indicator unless a second count is wanted. The payment operations page at `/admin/commerce/marketplace-payments` now shows time since the last job change, a paged list with stage filters, urgent and oldest pending notices, and permission-gated moderation links. Two browser tests passed with 58 assertions and 83 deprecations.
- `01a723d` added optional US exclusions when bid enrollment is enforced. Sellers select regions from Drupal Address. The seller's choices are shipping terms, with no determination of regulatory compliance. Existing auctions default to no exclusions. Restricted listings require a verified bid even if enforcement later switches off. The bid quote, shipment rates, winner review and settlement payment checks enforce eligibility. Combined shipping remains out of scope for the current financial model. The three targeted runs passed 3 tests / 203 assertions, 3 / 223 and 2 / 69 respectively, with 91, 83 and 0 deprecations. These runs overlap.
- `54cb0d3` added responsive directory controls, mobile table layout, preloaded seller accounts and delayed settlement checks. Three cases passed with 72 assertions and 4 deprecations. Two mobile Chromium sessions used a separate fresh auction-only Drupal SQLite site with test mail capture. Each loaded 25 rows from 26 listings. A typed proxy maximum and focus survived the competing bid. The USD 10 opening progressed to USD 15 with two bids and correct outbid status. Five local 25-listing JSON requests took 225, 187, 106, 127 and 119 ms. These timings do not establish production capacity. A separate direct auction extended, showed disabled bidding while awaiting settlement, and showed the correct winner and loser after isolated cron. The temporary browser server was stopped. These listings had no payment processing.

### Deployment checks

Use the locked dependencies and run database updates followed by cache rebuild on a disposable site. Auction schema 11014 and notifications 11005 applied successfully. Composer validation, 208 PHP lint checks, JS syntax, all seven marketplace settings schemas, and the active container passed. There are no pending database updates or outstanding auction entity schema changes. Run the no-redirect smoke check from the repository with the disposable project running.

```sh
docker exec -i -u 1000:1000 ddev-pm-beta-recovery-web bash <scripts/check-marketplace-access.sh
```

The script requires a public login response of 200 before checking 19 private paths for direct 403 responses. The disposable Commerce site passed twice. Its seller readiness check refused fixture publication with no configured test gateway. That site has no auction, bid, settlement or order rows. It contains a disposable fixture grower and test accounts. The separate SQLite site exercised bidding without enabling Connect. Keep those environments isolated.

A blind full sync import is unsafe. The export targets Standard, the rehearsal site uses Minimal with a different UUID, and the export omits commerce_tax, marketplace_autopay and marketplace_notifications. It has an auction checkout flow and a test payment element gateway but no exported tax type or configured marketplace destination gateway. Reconcile the deployment profile and module set before import. Store and tax fixtures still need explicit provisioning.

### December 30 final verification and next milestone

At `54cb0d3`, the fixed-copy custom suite passed **199 tests and 5,111 assertions** with **100 deprecations**, zero failures, errors, skipped or risky tests in 10m52s. The final custom directory and composer.lock matched the repository. This run used the locked PHP 8.4.18 / Drupal 11.4.14 / PHPUnit 11.5.58 stack and dedicated marketplace_test database with the disposable web endpoint. Use the isolated PHPUnit procedure below. No prior-session counts or overlapping targeted checks are included. During development the oversized ID test initially encoded its query string as a path and received 404. The corrected request confirmed 400. A mobile fixture exposed a stale enabled submit button on a terminal response. The behavior now checks both auction state and viewer access.

**Next milestone.** Build a disposable, configuration-compatible Commerce deployment with the vetted roles, checkout flow, tax module and fixture, published USD store, and dedicated test-mode Connect gateway. Verify its test seller before publishing. Run interactive hosted setup, replacement, withdrawal and same-intent recovery with signed Commerce delivery per the payment handoff. Preserve the manual gate on historical settlements. Follow-up work includes public scheduling policy, rapid bid mail grouping, handling-day-aware overdue shipment reporting, concurrent relationship and moderation tests, provider styling and higher-volume latency testing. Storefront page caching stays disabled because anonymous feedback previously went stale and the storefront also contains time-sensitive listings. The earlier deployment and verification sections below are historical.

## December 29, 2026 private beta

Started clean at `2bb211e` on `feat/stripe-connect`. The retained Drupal site remains restricted. Leave the unmapped settlements 1, 9, 10 and 12 untouched. Do not run delayed jobs on the retained database.

- `32ba885` adds the buyer checklist at `/account/marketplace?auction=ID` and opt-in assignment of the limited buyer role after core mail verification. Keep `user.settings:register` at `admin_only` for restricted enrollment. For manual approval use core visitor registration requiring approval, mail verification and an explicit buyer role grant. Self-service requires `visitors`, `verify_mail`, the vetted exported buyer role and `marketplace_auction.settings:verified_buyer_registration` (default false). Only the core email link login for a matching pending registration can assign the role. Seller approval remains separate. The checklist links back to the auction. Bid confirmation and payment authorization still occur separately.
- `10a640b` records [authenticated sandbox recovery and inbound events](payment-reliability-handoff.md#december-29-2026-sandbox-authentication-and-listener). Hosted card fields did not appear. Repeat setup and replacement interactively on a disposable Commerce site, withdraw consent, and verify scoped webhook delivery through Commerce including replay and local reconciliation.
- `c94baf1` adds account links for `/account/watchlist`, `/account/growers`, `/account/notifications` and preferences at `/account/notifications/preferences`. Enable marketplace_notifications on a clean deployment with outbound delivery disabled. Place the optional unread block in the header if desired. Watch or remove from auction pages and follow or unfollow on storefronts. Only the owner can change a relationship. New events have separate read and transport states. Older rows with unknown timestamps are excluded from history. In-app reminders default on for saved relationships. Optional engagement email requires both personal opt-in and site delivery. Use Drupal Mail Manager with local capture in development. No external mail provider was installed.
- Use frequent cron on the disposable deployment for the final-hour reminder window. Collection considers 100 candidates per subscription type per pass. Watch reminders use one event per auction and grower updates group openings over 24 hours. Verify backlog latency before beta. No hard delivery deadline is guaranteed.
- `28e3117` adds `/account/messages`, linked from the account overview and seller dashboard. An approved buyer can contact a grower on an open auction. After close, the winning buyer can continue in the same conversation through My auction wins when the sale maps to their order. Other threads retain readable history while participants and the seller remain active. Messages are plain text with a 2,000-character limit and a ten-send limit per five minutes per sender. The first unread message triggers a generic notice. The participant can permanently stop replies in that thread or report it. Only grant `moderate marketplace conversations` to trusted staff. Reported threads have read-only inspection at `/admin/reports/marketplace-conversations`.
- `265d8bb` adds one immutable 1–5 star rating per shipped, paid auction order. The review form at `/account/auction-wins/{sale}/review` derives the seller from the mapped sale and order owner. New reviews await a decision at `/admin/reports/marketplace-reviews` with the restricted `moderate marketplace reviews` permission. Moderators cannot decide on their own transactions. Storefronts display anonymous reviews, month, verified indicator, average and count. Reporting flags the review without taking it down. Hidden and rejected reviews are excluded. Storefront page caching is disabled to prevent stale public feedback.

### December 29 verification

Deployment rehearsal on the isolated minimal installation applied auction 11010, notifications 11003 and 11004, and order 11002. Run `ddev drush updatedb -y` and `ddev drush cr` on a disposable deployment before smoke testing. No pending updates remained. All seven marketplace settings schemas validated and the new services resolved. Anonymous HTTP checks returned 403 for ten account, thread, review and moderation routes. Composer validation passed, as did lint for 200 custom PHP, module and install files. The minimal site has no configured USD store, tax destinations or buyer role. Its worker, registration, enrollment, charging and delivery controls remain restricted. Keep the restricted settings during configuration import. The locked test stack uses Drupal 11.4.14, PHP 8.4.18 and PHPUnit 11.5.58. The retained installation is still on 11.4.10.

The first fixed-copy run at `c94baf1` passed 188 tests with 4,582 assertions and 100 deprecations. Subsequent messaging checks passed 2 tests with 128 assertions and 80 deprecations. The review and fulfillment checks passed 3 tests with 281 assertions and 85 deprecations. These are overlapping checks. Initial test iterations exposed a merge key bug, a stale anonymous storefront page after publication and incorrect superuser and storefront permission fixtures. A cache class namespace typo also failed two kernel cases before correction. The final review browser check verifies anonymous publication and removal.

**Current implementation `5c388ed`.** The complete run at `265d8bb` had 191 tests, 4,766 assertions, 100 deprecations and one error. My auction wins included link objects in the shipment status list. The fix separates grower actions into their own column. The proxy winner test now verifies both actions and retains its tracking assertion. Three affected cases passed with 393 assertions and 85 deprecations.

The final fixed copy passed **191 tests and 4,769 assertions** in 10m39s with 100 deprecations, zero errors, failures, skips and risky tests. Custom file checksums and composer.lock matched the repository. The final run used a separate directory inside the disposable DDEV web container, five loopback PHP server workers, and the dedicated `marketplace_test` database. The listener was stopped. To reproduce in an isolated project, install the locked dependencies including dev, set `SIMPLETEST_DB` to the dedicated empty test database, `SIMPLETEST_BASE_URL` to its multi-worker web endpoint, and `BROWSERTEST_OUTPUT_DIRECTORY` to a writable temporary directory. Run `vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom` inside that web container. Local tests use Stripe fixtures and captured mail. See the separate December 29 sandbox evidence.

**Next milestone.** Complete an interactive hosted Stripe setup, replacement and withdrawal on an isolated configured Commerce copy. Route signed test events through that gateway and verify one local completed payment, one transfer, finance reconciliation and fulfillment eligibility. Keep external email disabled. Outstanding work includes participant ending and outcome alerts, unpaid and shipment reminders, overdue-age reporting, moderation retention and escalation policy, high-volume queue and concurrent submission tests, header block placement, branded provider testing and a full configuration import rehearsal. No policy for reversing unpaid wins or uncertain reservations has been approved.

## December 28, 2026 recovery and acceptance

Branch `feat/stripe-connect` started four local commits ahead of `cfa335a`. The implementation through `d4d0805` includes seller dashboard links and a browser path from photo upload through readiness-gated publication to private bid authorization. Sellers can filter their own sales by checkout, fulfillment or completion. Address changes now prompt buyers to renew setup. The winner worker refreshes the seller destination before confirming, counts lost confirmation responses and blocks checkout on conflicting decline evidence. The operations page and readiness command show due work, unlinked test sellers, zero-balance fulfillment backlog, finance queue size and notice timing. The new cron test runs the queue worker and captures delivery through shipment. A winner browser test checks checkout denial during verification and access after decline or required authentication. The seller approval view declares its table class for Drupal 11.

**External evidence.** The real Stripe test-mode worker charge at `701fafb` collected USD 26, transferred USD 23 and reconciled. A separate real test decline at `85e66d5` recovered on the original intent. Its temporary probe raised an error on a missing optional field. Read-only Stripe checks confirmed one failed and one paid charge, with one transfer. Hosted Checkout completion, buyer interaction and webhook signatures were simulated. See the [sandbox evidence and rehearsal procedure](payment-reliability-handoff.md#december-28-2026-sandbox-acceptance).

**Retained environment.** Drupal 11.4.10 still bootstraps. Routing is off, the worker UUID is empty, and autopay and notifications are uninstalled. The retained container predates the settlement report service, so the read-only Drush status command needs a cache rebuild there. A read-only query confirmed unmapped sales 1, 9, 10 and 12. No retained cache rebuild, updates, cron, order processing or gateway configuration changes were performed. Keep these sales isolated pending an explicit disposition.

**Fresh installation.** On an empty separate DDEV database, Drupal 11.4.14 minimal installed. Drush's first enable preflight could not autoload Commerce Stripe's requirements class. On a fresh disposable installation only, load and check it before enabling dependent modules as follows. Existing sites with Commerce Stripe installed can skip the first command.

```sh
ddev drush php:eval '$path=\Drupal::service("extension.list.module")->getPath("commerce_stripe"); require_once $path."/src/Install/Requirements/CommerceStripeRequirements.php"; if (\Drupal\commerce_stripe\Install\Requirements\CommerceStripeRequirements::getRequirements()) throw new RuntimeException("Stripe requirements failed"); \Drupal::service("module_installer")->install(["commerce_stripe"]);'
ddev drush en marketplace_autopay marketplace_notifications marketplace_seller_dashboard -y
ddev drush cr
ddev drush updatedb:status
```

The cache rebuild succeeded, no updates were pending and all seven marketplace settings objects validated. This minimal site lacks the exported buyer role, store, checkout and tax configuration. Rehearse the full deployment configuration and upgrade hooks on a deployment copy. Assign the buyer and seller roles only through approved enrollment. Registration remains admin-only. Enrollment, bid enforcement, automatic charging, routing and notification delivery default off.

### Development operations

Inspect without creating orders, sending notices or calling Stripe. The combined commands require the corresponding modules and an up-to-date container.

```sh
ddev drush marketplace:readiness --format=json
ddev drush marketplace:settlement-status --format=json
ddev drush marketplace:autopay-status --format=json
ddev drush marketplace:notice-status --format=json
ddev drush queue:list --format=json
```

On the **empty disposable project only**, verify zero historical sales, payment and notice records and local-only mail before running `ddev drush cron`. On the fresh site cron updated the worker timestamp and left queues empty. For a disposable auction, repeat cron across closing, handoff, preparation, the review deadline and reconciliation. Check that due jobs fall and the latest reconciliation matches before dispatch. Zero balance alone does not permit shipping. A stale sending timestamp needs transport investigation. Do not requeue uncertain sends or reconfirm an unresolved intent. Keep the settlement worker paused everywhere with historical backlog.

### Verification checkpoint

The complete fixed-copy run at `e058695` passed **183 tests and 4,336 assertions** with 100 deprecations on PHP 8.4.18, Drupal 11.4.14 and PHPUnit 11.5.58. The two tests added during that run and the updated seller approval test passed together at `d4d0805` (3 tests, 147 assertions, 91 deprecations). The approval test overlaps the full run, giving 185 distinct passing tests. PHPUnit used the isolated `marketplace_test` database and disposable nginx/PHP-FPM endpoint. All ordinary regression tests use simulated Stripe transport. The separate external runs are described above.

Fresh-site anonymous HTTP requests to payment settings, wins, bids, seller sales, seller dashboard and payment operations each returned 403. Checked the active service container, queue list and both status commands. The installed schema versions are auction 11009, order 11001, autopay 11001 and notifications 11002. No retained-site migration was attempted.

The previous full log had 177 tests and 3,838 assertions. The initial browser baseline reproduced the incomplete seller fixture failure (2 tests, 43 assertions, 1 failure). Supplying the exported authenticated role's public file permission corrected it. A first full run mixed a new constructor with the prior service definition during a sync (178 tests, 3,917 assertions, 1 error). The consistent worker kernel rerun passed 25 tests and 2,048 assertions. An initial seller filter test kept the self-registered buyer session, fixed by explicitly logging out before switching to the seller. The combined operations, address, proxy and navigation checks passed 4 tests and 223 assertions.

The scheduled mail and queue test passed 96 assertions, the recovery browser test passed 14 assertions, and the updated seller approval view passed 37 assertions without the previous Views class deprecation. All 181 custom PHP, module and install files passed lint. Composer validation passed.

**Next milestone.** On an isolated deployment copy exercise hosted setup, replacement, SCA and genuine signed delivery against an isolated Stripe listener. Verify end-user recovery in the actual payment element. Before beta, confirm destination tax coverage, private enrollment and seller onboarding policy, cron cadence, mail transport, escalation ownership and historical sale disposition. Live processing remains unsupported.

## Private beta recovery, December 22, 2026

Recovered the interrupted implementation on `feat/stripe-connect` at `cfa335a`. The December 15 entry below is historical. Saved-card enrollment, bid authorization, automatic winner processing, guarded notice delivery and owned addresses were already committed before recovery.

The operations page at `/admin/commerce/marketplace-payments` and `marketplace:readiness --format=json` use local reporting services. A read-only operator can inspect backlog, worker configuration and unresolved payments. The isolated regression uncovered a paid shipment blocked by Drupal render attributes on its address. The comparison now preserves the actual postal fields. See the payment handoff for fresh verification.

## Historical automatic winner payment notes, December 15, 2026

The beta payment model is a saved test card, bid-specific consent and a configurable winner review period, initially 60 minutes from preparation of the order. The winner may pay in checkout immediately. At expiry, the worker may confirm only the authorized settlement winner's payment. A change of destination, revoked consent, or shipping or tax above the amount authorized at the winning price requires buyer review. The sale remains the winner's. Sellers buy postage and record tracking through the existing fulfillment form.

The working tree on `feat/stripe-connect` contains the optional autopay module, seller flat shipping, private bid confirmation and the first worker implementation. The separate notification module and operations changes are also in progress. The module export enables neither optional module. Enrollment, bid enforcement and automatic confirmation each default off. The proposed tax estimate configuration contains no rates. The retained site has received no updates, cron runs, gateway changes or new test payments in this session.

The last verified commit is `3e8fcd2`. Its **historical** patched-suite result was 131 tests and 1,925 assertions. Local installed dependencies still identify Drupal 11.4.10 while the lockfile specifies 11.4.14. The new work has no runtime regression result. DDEV cannot access its Docker socket, the host has no PHP CLI, and the managed checkout mounts Git metadata read-only. Runtime acceptance and a verified feature-branch commit remain outstanding. The payment handoff contains the disposable test commands and acceptance gates. [Automatic winner payment handoff](payment-reliability-handoff.md#automatic-winner-payment-development)

## Dependency verification, December 13, 2026

Composer reported 37 advisories across 13 packages in the previous lockfile. The updated lock stays on Drupal 11.4, advances core from 11.4.10 to 11.4.14 and updates 19 packages in total. The regenerated lock passes `composer validate` and `composer audit --locked`. A clean, separate installation passed the production platform requirements on PHP 8.4.18. [Drupal security advisories](https://www.drupal.org/security)

The full custom suite on the patched installation passed 131 tests and 1,925 assertions with 94 deprecations. The browser tests used nginx/PHP-FPM and all database fixtures used the isolated test database. Read-only discovery on the retained site found the finance queue using Drupal’s database backend, with zero items and a 30-second cron budget.

Deploy these versions from the committed lockfile. The existing DDEV installation was preserved for the retained payment evidence. Rehearse the dependency install, database updates and cache rebuild on a deployment copy before applying them to the target site. Keep the settlement worker paused until the historical pending sales have been reviewed.

## Launch decisions and operator checks, December 13, 2026

| Area | Verified behavior | Remaining launch decision or check |
| --- | --- | --- |
| Enrollment and account access | Registration is admin-only with email verification enabled. Buyer bidding and seller approval have separate permissions. The account and fulfillment suites exercise owner, outsider and suspended accounts. | Assign trusted enrollment and seller-review operators and verify email delivery through the deployment mail service. Public enrollment needs explicit approval. |
| Winner payment deadline | A sold auction produces a checkout for its winner. Auction end and soft-close times govern bidding. The order workflow has no winner payment expiry. | Decide when the payment clock starts, the notice schedule, late or in-flight payment handling and the disposition of an unpaid win before automating expiry or relisting. |
| Shipment and order management | The winning buyer can see order and shipment status. The active owning seller can enter carrier and tracking details. Dispatch requires a paid balance covered by completed payments. | Assign an operator for shipping exceptions and post-dispatch corrections. |
| Payment and payout readiness | Seller publication checks connected-account readiness. Payment recovery checks the original intent and reservation and requires an authorized operator. | Confirm production seller eligibility, recovery operator mapping and escalation ownership. Refund execution and activation of live payments require separate approval. |
| Settlement operations | Drush reports pending IDs, last failed IDs, worker readiness and overdue auctions. Cron retries eligible work. | Approve disposition of settlements 1, 9, 10 and 12, choose a scheduler cadence, assign an alert recipient and verify alert delivery before worker activation. |

## Buyer and seller accounts, December 10, 2026

The account menu exposes bid history, settled wins and seller applications according to route access. Wins lead to the winner's draft checkout or placed order details. Sellers with the sales permission and an active profile can manage their own settled sales. The fulfillment workflow checks collected payment balances and the actor before dispatch.

Registration remains admin-only in the export and the running DDEV site. Email verification is enabled. The authenticated role can view auctions and its own orders. Bidding and applying require additional permissions supplied by the marketplace buyer role. Assign that role through the existing trusted account administration process. Public enrollment and automatic buyer-role assignment require owner approval.

A buyer can submit a single pending seller application at `/seller/apply`. Administrators review it at `/admin/marketplace/sellers`. Approval grants the buyer and seller roles to the active owner. Suspension revokes the seller role and preserves buyer access. The admin status filter now uses the seller field's configured options. Seller payment setup requires both the permission and an active profile. Publishing requires a ready connected account with details submitted, payouts enabled, active transfers and no disabling reason. Seller approval alone leaves that check in effect.

Isolated functional tests exercised admin-only and visitor policies, test-mail capture with verification enabled, bidding permission, pending application restrictions, authorized approval, suspension, and payment-page access. Deliverability from the production mail system and the production seller payout policy remain launch decisions. The current integration supports US test onboarding.

## Deployment and monitoring

Deploy the reviewed configuration for the buyer and seller account menus, the seller role, carrier choices and the administrator's seller view. Rebuild Drupal caches as part of deployment. Keep `payment_routing_enabled` off. The signed duplicate and independent HTTP completion tests run on disposable orders with a local Stripe transport.

Run `ddev drush marketplace:settlement-status --format=json` for a read-only operational report. It shows last cron time, the request-triggered cron interval in seconds, opening and closing backlog, oldest overdue close, worker and store readiness, unmapped sales and the last batch results. Times are Unix timestamps. The first 25 pending IDs identify **settlements**. A null last batch means that no batch has recorded telemetry yet. Use the Drupal logs for failures from earlier runs.

The December 13 read-only local check found the published USD store, an unset worker, zero due opens or closes, and four sold settlements awaiting order handoff (1, 9, 10, 12). Request-triggered cron was disabled locally. The repository exports a three-hour interval. The last recorded cron was December 11 at 04:13 UTC. An external launch scheduler and its cadence still need confirmation.

Before launch, assign an operator, set up an external scheduler to run `vendor/bin/drush --uri=<site-url> cron` for the intended site, and verify repeated successful runs. Choose the interval to meet the promised end-of-auction and checkout-availability timing. Allow for the handoff running on a subsequent cron invocation. Watch last cron age, oldest overdue close and the number of pending sold settlements against that interval. Check worker and store readiness whenever pending sales grow.

Review historical pending IDs before enabling the worker. Configure `marketplace_order.settings.store_uuid` for the published USD store and `worker_uuid` for a dedicated active non-superuser with the `marketplace_order_worker` role. Each handoff run attempts up to 25 unmapped sales. Auction lifecycle runs page independently through up to 100 due opens and 100 due closes. Full batches advance past failed records and wrap for retry. Emptying the worker UUID pauses future order creation.

For a failure, match the auction or settlement ID in the status report to the `marketplace_auction` or `marketplace_order` log channel. Inspect the winning bid, seller, currency, store configuration and worker permissions. Correct the verified cause and let cron retry. Verify the order mapping, winner and financial agreement before directing the buyer to checkout. Escalate inconsistent historical bid or financial evidence to the operator who owns it. The payment handoff describes separate payment-status and recovery procedures. [Payment reliability handoff](payment-reliability-handoff.md)

Settlement handoff uses the order module’s cron hook. Finance reconciliation uses the separate `marketplace_finance_reconciliation` queue with a 30-second cron budget. Its worker delays transient failures for five minutes within the item's retry window. Review the finance log and payment status for a persistent mismatch. Running site cron can advance both auction and financial work.

On December 13 the status command was discoverable through Drush help and executed against DDEV. Isolated tests held an auction row lock from a second database connection, observed a failed close and retried after release. The auction closed once. Handoff tests exercised an invalid store, then a successful retry that produced one mapped order and financial agreement. The full custom functional, kernel and unit suites passed on the existing installation (130 tests, 1,901 assertions, 95 deprecations). All 152 custom PHP, module and install files passed PHP lint.

## Auction marketplace checkpoint, December 8, 2026

The main checkout started clean on `feat/stripe-connect` at `1de28d9`, aligned with its local origin tracking ref. The separate `feat/auction-experience` worktree was clean at `22ac53b`. Since that older checkpoint, `fa448e4` closed the native gateway fallback and `1de28d9` recorded a successful sandbox checkout for order 7. The earlier storefront notes below are historical.

| Journey | Implemented at the checkpoint | Launch work |
| --- | --- | --- |
| Auction winner | Lifecycle and settlement services close auctions and verify the winning bid. The order manager serializes conversion, creates the Commerce order and invokes the financial agreement hook in the same transaction. | The missing handoff was between those services and the winner. An operator had to create the order and supply the checkout URL. |
| Seller | Application, approval, seller profile, dashboard, listing creation, editing, scheduling, cancellation and bid-sensitive term locks exist. Commerce supports shipments and the fulfillment order state. | Expose paid sales, shipping details, shipment entry and fulfillment status to the owning seller. Verify that another seller cannot read or act on the order. |
| Buyer | Drupal accounts, bidder permissions, direct and proxy bidding, soft close, private bid maxima, winner checkout access and Commerce order history exist. | The exported registration policy is admin-only. Decide how buyers join and receive bidding permission. Exercise registration through order history with ordinary accounts. |
| Payments and operations | Order 7 reached fulfillment with one completed test payment, a genuine forwarded success returning HTTP 200, and a matched transfer and fee. Recovery, reservation guards, reconciliation retries and audited refund proposals exist. | Verify independent overlapping completion requests, explicit duplicate delivery and temporary configuration cleanup. Refund execution and live payment support remain separate implementation and policy work. |
| Administration | Seller approval, admin auction and Commerce order views, finance reporting, commission settings and permission-gated recovery commands exist. | Verify an operator can identify and resolve a failed settlement handoff and a retained payment attempt using the intended privileges. Assign operational ownership before launch. |

Order 6 is a retained example of the historical native gateway fallback. Its intended seller transfer did not occur. Preserve that evidence and handle any accounting disposition separately. The payment handoff records fixture IDs, amounts and recovery procedures. [Payment reliability handoff](payment-reliability-handoff.md)

## Earlier storefront checkpoint

## Project
Drupal 11 marketplace for plants, seeds, fruits, and gardening products.

## Stack
- Drupal 11 + DDEV
- Custom theme: web/themes/custom/marketplace
- Drupal Canvas for visual page building
- Single Directory Components (SDC)
- Shopify integration / Shopify Collective
- Initial checkout through Shopify
- Future: botanical relationships, vendors, Stripe Connect

## Current Progress
- Drupal and DDEV running locally.
- Custom marketplace theme active.
- Design tokens, base styles, and global styles created.
- Canvas hero component working on homepage.
- Header SDC created and rendering Drupal's Header region.
- Branding, Main navigation, and Account menu blocks rendering.
- Twig development mode enabled locally.

## Architecture Decisions
- Keep one Drupal Header region.
- Keep Header as an SDC.
- Drupal Block Layout manages header content and block order.
- Header SDC manages visual presentation and behavior.
- Avoid unnecessary region/block templates.
- Avoid hardcoding block positions or navigation links.
- Keep component CSS/JS inside its component directory.
- Use Canvas for storefront page composition.

## Current Files
- templates/page.html.twig
- components/header/header.twig
- components/header/header.component.yml
- components/header/header.css
- components/header/header.js
- css/tokens.css
- css/base.css
- css/global.css

## Next Steps
1. Polish header styling and responsiveness.
2. Configure actual storefront navigation in Drupal.
3. Build shop/product listing pages.
4. Display Shopify products through Drupal.
5. Connect product purchase actions to Shopify checkout.

## Development Notes
- Twig caching disabled locally.
- CSS/JS aggregation should be disabled for development.
- Twig/CSS edits generally need only browser refresh.
- YAML/component discovery changes may require ddev drush cr.
- No npm watch/build pipeline currently configured.

## Important
Prioritize getting the storefront selling.
Avoid overengineering.
Work incrementally, explaining architecture when needed.
