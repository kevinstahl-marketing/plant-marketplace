# Disposable Commerce rehearsal

Run `scripts/rehearse-marketplace.sh` from the Git checkout with Docker and DDEV available. It uses committed HEAD, a new temporary directory and a random DDEV project with its own empty database. Record the printed directory. Never run the installation or UUID adjustment against an existing deployment.

Standard must install first. The script aligns the new site's UUID with sync, imports the export, applies updates, rebuilds caches and imports again for Canvas-generated configuration. Require zero drift before fixtures. Browser-triggered cron is disabled in the export. Arrange reviewed scheduling before any real rollout.

The fixture overlay intentionally changes active configuration. It provides a US store matching the exported UUID, an $8 fallback method, synthetic 5% tax and a matching estimate for WI 53703, a disabled keyless marketplace gateway and an unbound worker. The front page points to /auctions. Mail is captured locally. Registration remains restricted. No seller has been granted artificial payment readiness. Do not reimport sync over fixtures or export these settings back to the repository.

In the printed directory run `ddev drush php:script scripts/marketplace-preflight.php` and `ddev exec bash scripts/check-marketplace-access.sh` to recheck settings and anonymous access. Use `ddev drush updatedb:status` before updates. For rollback stop the disposable project with `ddev stop` and rehearse again from a checkout of the prior commit. For non-disposable upgrades require matched code, database and file backups, review the configuration diff and test restore in isolation first.
