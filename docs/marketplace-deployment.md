# Disposable Commerce rehearsal

Run `scripts/rehearse-marketplace.sh` from the Git checkout with Docker and DDEV available. It uses committed HEAD, a new temporary directory and a random DDEV project with its own empty database. Record the printed directory. Never run the installation or UUID adjustment against an existing deployment.

Standard must install first. The script aligns the new site's UUID with sync, imports the export, applies updates, rebuilds caches and imports again for Canvas-generated configuration. Require zero drift before fixtures. Browser-triggered cron is disabled in the export. Arrange reviewed scheduling before any real rollout.

The fixture overlay intentionally changes active configuration. It provides a US store matching the exported UUID, an $8 fallback method, synthetic 5% tax and a matching estimate for WI 53703, a disabled keyless marketplace gateway and an unbound worker. The front page points to /auctions. Mail is captured locally. Registration remains restricted. No seller has been granted artificial payment readiness. Do not reimport sync over fixtures or export these settings back to the repository.

In the printed directory run `ddev drush php:script scripts/marketplace-preflight.php` and `ddev exec bash scripts/check-marketplace-access.sh` to recheck settings and anonymous access. Use `ddev drush updatedb:status` before updates. For rollback stop the disposable project with `ddev stop` and rehearse again from a checkout of the prior commit. For non-disposable upgrades require matched code, database and file backups, review the configuration diff and test restore in isolation first.

## Optional simulated sale and browser acceptance

In a **fresh** rehearsal directory created by the script, run the following once.

```sh
ddev drush en marketplace_labels -y
ddev drush php:script scripts/rehearse-sale.php local-fixture
ddev drush php:script scripts/marketplace-preflight.php
node scripts/check-labels.cjs "$(sed -n 's/^name: //p' .ddev/config.yaml)"
```

The last command requires Playwright and its Chromium browser available to Node on the Docker host. It pins the disposable hostname to loopback. Keep debug logging off to protect short-lived sign-in URLs. Only the first pass submits competing confirmations. Later checks verify the existing document and sale.

The sale script refuses existing sellers, auctions, connected accounts, settlements, payments or orders. It creates three fixture users with exported roles. Its process-local Stripe transport accepts two simulated account reads. It uses the normal publication and bidding services, waits for closure, invokes the worker for the new settlement twice, validates one agreement and checks tax and shipping through winner pricing. It completes one manual test payment. No real payment, Connect transfer, bid enrollment, automatic payment job or shipping purchase occurs. Do not repurpose this site for external Stripe acceptance. If interrupted, use another fresh deployment.

To finish this fixture once, append `--dispatch-fixture` to the Node command. The script requires one mapped order with a completed manual fixture payment and no Connect attempts or automatic jobs. It runs the sale notice collector twice before and after dispatch with delivery disabled, confirms the label alone produced no shipment notice, explicitly submits the shipment form with disposable tracking, verifies buyer visibility and checks the original seller PDF remains identical. The order will be completed. Use a fresh rehearsal to test pre-dispatch controls again.
