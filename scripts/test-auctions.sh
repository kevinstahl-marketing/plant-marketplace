#!/usr/bin/env bash

set -euo pipefail

cd "$(dirname "$0")/.."

TEST_ROOT=web/modules/custom/marketplace_auction/tests/src

ddev exec mkdir -p /tmp/marketplace-browser-output

export TEST_DB=mysql://db:db@db/marketplace_test

for suite in Unit Kernel; do
  echo "=== AUCTION $suite TESTS ==="

  ddev exec env \
    SIMPLETEST_DB="$TEST_DB" \
    BROWSERTEST_OUTPUT_DIRECTORY=/tmp/marketplace-browser-output \
    vendor/bin/phpunit \
    -c web/core/phpunit.xml.dist \
    "$TEST_ROOT/$suite"
done

git diff --check

echo "All auction tests passed."
