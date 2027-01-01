#!/usr/bin/env bash
# Run inside the disposable web container. Never pass a credential or a remote URL.
set -euo pipefail
if [[ "${DDEV_PROJECT:-}" != pm-beta-recovery && ! "${DDEV_PROJECT:-}" =~ ^rr-commerce-[a-f0-9]{2,12}$ ]]; then
  echo "Run in a rehearsal DDEV container." >&2
  exit 2
fi
check_status() {
  local path="$1" expected="$2" actual
  actual=$(curl --disable --silent --show-error --max-time 15 --max-redirs 0 \
    --noproxy '*' --output /dev/null --write-out '%{http_code}' "http://web/$path")
  printf '%s  /%s\n' "$actual" "$path"
  [[ "$actual" == "$expected" ]]
}
check_status user/login 200
check_status auctions 200
for path in account/marketplace account/auction-bids account/auction-wins \
  account/auction-payment account/notifications account/notifications/preferences \
  account/watchlist account/growers account/messages account/messages/1 \
  account/auction-wins/1/review account/reviews/1/report \
  seller/dashboard seller/auctions seller/auctions/create seller/sales seller/sales/report seller/sales/report.csv \
  admin/reports/marketplace-reviews admin/reports/marketplace-conversations \
  admin/commerce/marketplace-payments; do
  check_status "$path" 403
done
