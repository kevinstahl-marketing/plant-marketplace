#!/usr/bin/env bash
# Build from the committed tree only. Never reuse a DDEV database.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
dest=$(mktemp -d /tmp/rr-commerce-XXXXXXXX)
name=rr-commerce-$(openssl rand -hex 6)
echo "Disposable checkout $dest ($name)"
git archive HEAD | tar -x -C "$dest"
cd "$dest"
sed -i "s/^name: .*/name: $name/" .ddev/config.yaml
grep -qx "name: $name" .ddev/config.yaml
ddev start
ddev composer install --no-interaction --prefer-dist
[[ "$(ddev exec printenv DDEV_PROJECT)" == "$name" ]]
[[ "$(ddev mysql -Nse 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')" == 0 ]]
ddev drush site:install standard -q -y --account-pass="$(openssl rand -hex 32)" >/dev/null
ddev exec mkdir -p -m 700 /var/www/html/private
chmod u+w web/sites/default/settings.php
cat >>web/sites/default/settings.php <<'PHP'

$settings['file_private_path'] = '/var/www/html/private';
$settings['config_sync_directory'] = '../config/sync';
$config['system.mail']['interface']['default'] = 'test_mail_collector';
$config['automated_cron.settings']['interval'] = 0;
PHP
ddev drush php:eval '
if (!preg_match("/^rr-commerce-[a-f0-9]{12}$/D", getenv("DDEV_PROJECT")) ||
  \Drupal::installProfile() !== "standard" || \Drupal::moduleHandler()->moduleExists("commerce") ||
  \Drupal::entityTypeManager()->getStorage("user")->getQuery()->accessCheck(FALSE)->count()->execute() > 2) {
  throw new RuntimeException("Expected a fresh Standard installation.");
}
\Drupal::configFactory()->getEditable("system.site")->set("uuid", \Drupal::service("config.storage.sync")->read("system.site")["uuid"])->save();'
ddev drush config:import -y
ddev drush updatedb -y --no-cache-clear
ddev drush cache:rebuild
# A second import removes Canvas folders generated while enabling modules.
ddev drush config:import -y
drift=$(ddev drush config:status --format=list)
[[ -z "$drift" ]] || { echo "$drift"; exit 1; }
ddev drush php:eval '
$path = realpath(\Drupal\Core\Site\Settings::get("file_private_path"));
if (!$path || !is_writable($path) || str_starts_with($path . "/", DRUPAL_ROOT . "/")) {
  throw new RuntimeException("Expected writable private storage outside the web root.");
}'
ddev drush php:script scripts/marketplace-preflight.php provision
ddev drush php:script scripts/marketplace-preflight.php
ddev exec bash scripts/check-marketplace-access.sh
