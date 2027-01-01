// Optional Playwright smoke test for the one-sale disposable rehearsal.
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const project = process.argv[2];
assert.match(project, /^rr-commerce-[a-f0-9]{12}$/);
const base = 'http://' + project + '.ddev.site';
const path = '/seller/sales/1/label/1';

function drush(...args) {
  return execFileSync('docker', [
    'exec', '-u', '1000:1000', 'ddev-' + project + '-web', 'vendor/bin/drush', ...args,
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

async function login(browser, role) {
  const page = await browser.newPage({ viewport: { width: 375, height: 750 } });
  const url = drush('user:login', '--no-browser', '--name=parcel_' + role, '--uri=' + base);
  assert.equal(new URL(url).origin, base);
  await page.goto(url);
  return page;
}

async function sellerChecks(page) {
  await page.goto(base + '/seller/sales');
  await page.getByRole('link', { name: 'Saved packages', exact: true }).click();
  const field = key => page.locator('input[name="packages[1][' + key + ']"]');
  if (!await field('name').inputValue()) {
    for (const [key, value] of Object.entries({ name: 'Parcel fixture', pounds: '1', ounces: '0', length: '6', width: '5', height: '4' })) {
      await field(key).fill(value);
    }
    await page.getByRole('button', { name: 'Save packages' }).click();
    await page.getByText('Saved packages updated.').first().waitFor();
  }
  await page.reload();
  assert.equal(await field('name').inputValue(), 'Parcel fixture');
  const sale = await page.goto(base + '/seller/sales/1');
  assert.equal(sale.status(), 200);
  await page.getByRole('link', { name: /sandbox.*label/i }).first().click();
  if (!await page.getByText('Download or reprint PDF').count()) {
    for (const [field, value] of Object.entries({ pounds: '1', ounces: '0', length: '6', width: '5', height: '4' })) {
      assert.equal(await page.locator('input[name=' + field + ']').inputValue(), value);
    }
    await page.getByRole('button', { name: 'Compare new rates' }).click();
    await page.getByLabel(/Ground/).first().check();
    await page.locator('input[name=confirm]').check();
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));

    // Submit the same authenticated, CSRF-protected quote twice in parallel.
    let duplicate;
    await page.route(base + path, async route => {
      const req = route.request();
      if (req.method() === 'POST' && !duplicate) {
        duplicate = page.request.post(base + path, {
          headers: { 'content-type': req.headers()['content-type'] },
          data: req.postDataBuffer(),
          maxRedirects: 0,
        });
      }
      await route.continue();
    });
    const primary = page.waitForResponse(response =>
      response.url() === base + path && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Confirm simulated label purchase' }).click();
    const responses = await Promise.all([primary, duplicate]);
    console.log('Confirmation responses', responses.map(response => response.status()));
    let redirects = 0;
    for (const response of responses) {
      if ([302, 303].includes(response.status())) {
        assert.equal(new URL(response.headers().location, base).pathname, path);
        redirects++;
      }
      else {
        // A late POST can render the read-only result if the first one finished.
        assert.equal(response.status(), 200);
        const pageText = await response.text();
        assert(pageText.includes('Download or reprint PDF'));
        assert(!pageText.includes('Confirm simulated label purchase'));
      }
    }
    assert(redirects >= 1);
    await page.reload();
    console.log('Submitted overlapping label confirmations.');
  }
  await page.getByText('Download or reprint PDF').waitFor();
  const documents = [];
  for (let i = 0; i < 2; i++) {
    const response = await page.request.get(base + path + '/download');
    assert.equal(response.status(), 200);
    assert.match(response.headers()['cache-control'], /no-store/);
    documents.push(await response.body());
  }
  assert(documents[0].equals(documents[1]) && documents[0].includes('NO POSTAGE'));
  await page.goto(base + '/seller/sales/1');
  assert(await page.getByRole('button', { name: 'Mark as shipped' }).count());
  await page.goto(base + '/seller/sales/report');
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  assert(await page.getByText('Paid sales awaiting transfer verification').count());
  const csv = await page.request.get(base + '/seller/sales/report.csv');
  assert.equal(csv.status(), 200);
  const values = (await csv.text()).trim().split('\n')[1].split(',');
  assert.deepEqual(values.slice(2), ['0', '1', '20.00', '2.00', '18.00', '20.00', '5.00', '0.00', '0.00', '1']);
  console.log('Private reprints, pending dispatch, mobile widths and USD summary passed.');
}

function collectFixtureNotices() {
  // A single disposable order, local-only mail and no queued financial work.
  assert.equal(drush('sqlq', 'SELECT COUNT(*) FROM marketplace_order_settlement'), '1');
  assert.equal(drush('sqlq', 'SELECT COUNT(*) FROM marketplace_autopay_review'), '0');
  drush('php:eval', `
    if (Drupal::config('marketplace_notifications.settings')->get('delivery_enabled') !== FALSE ||
      Drupal::config('system.mail')->get('interface.default') !== 'test_mail_collector') {
      throw new RuntimeException();
    }
    $delivery = Drupal::service('marketplace_notifications.delivery');
    $delivery->collectSales();
    $delivery->collectSales();
  `);
}

async function dispatchFixture(seller, buyer) {
  const tracking = 'DISPOSABLE-TRACK-31';
  assert.equal(drush('sqlq', "SELECT COUNT(*) FROM commerce_payment WHERE order_id=1 AND payment_gateway='manual_fixture' AND state='completed'"), '1');
  assert.equal(drush('sqlq', 'SELECT COUNT(*) FROM marketplace_connect_payment_attempt'), '0');
  collectFixtureNotices();
  assert.equal(drush('sqlq', "SELECT COUNT(*) FROM marketplace_notice WHERE kind='fulfill'"), '1');
  assert.equal(drush('sqlq', "SELECT COUNT(*) FROM marketplace_notice WHERE kind='shipped'"), '0');
  const before = await seller.request.get(base + path + '/download');
  assert.equal(before.status(), 200);
  await buyer.goto(base + '/account/auction-wins');
  assert.equal(await buyer.getByText(tracking, { exact: false }).count(), 0);
  await seller.goto(base + '/seller/sales/1');
  await seller.locator('select[name=parcel]').selectOption('1');
  await seller.locator('select[name="carrier"]').selectOption('UPS');
  await seller.locator('input[name="tracking"]').fill(tracking);
  await seller.getByRole('button', { name: 'Mark as shipped' }).click();
  await seller.getByText('Shipment recorded.').first().waitFor();
  assert.equal(await seller.getByRole('button', { name: 'Mark as shipped' }).count(), 0);
  await buyer.reload();
  await buyer.getByText('UPS ' + tracking, { exact: false }).first().waitFor();
  const after = await seller.request.get(base + path + '/download');
  assert.equal(after.status(), 200);
  assert((await before.body()).equals(await after.body()));
  assert.equal(drush('sqlq', "SELECT COUNT(*) FROM commerce_order WHERE order_id=1 AND state='completed'"), '1');
  assert.equal(drush('sqlq', 'SELECT COUNT(*) FROM marketplace_finance_transaction'), '1');
  collectFixtureNotices();
  assert.equal(drush('sqlq', "SELECT COUNT(*) FROM marketplace_notice n INNER JOIN commerce_order o ON o.order_id=n.subject_id AND n.uid=o.uid WHERE n.kind='shipped'"), '1');
  console.log('Separate manual dispatch, buyer tracking, deduplicated notices and post-dispatch reprint passed.');
}

async function run() {
  drush('php:script', 'scripts/marketplace-preflight.php');
  const browser = await chromium.launch({
    args: ['--no-proxy-server', '--host-resolver-rules=MAP ' + project + '.ddev.site 127.0.0.1'],
  });
  try {
    const seller = await login(browser, 'seller');
    await sellerChecks(seller);
    const buyer = await login(browser, 'buyer');
    for (const route of [path, path + '/download', '/seller/sales/packages', '/seller/sales/report', '/seller/sales/report.csv']) {
      const response = await buyer.request.get(base + route, { maxRedirects: 0 });
      assert.equal(response.status(), 403);
    }
    assert.equal(drush('sqlq', "SELECT COUNT(*) FROM marketplace_label WHERE parcel=1 AND state='purchased'"), '1');
    console.log('Buyer access denied on five routes. One purchased simulation recorded.');
    if (process.argv[3] === '--dispatch-fixture') {
      await dispatchFixture(seller, buyer);
    }
  }
  finally {
    await browser.close();
  }
}

run().catch(error => {
  // Browser and subprocess diagnostics may contain ephemeral login URLs.
  console.error('Step', error.stack.match(/check-labels[.]cjs:[0-9]+/)?.[0]);
  console.error('Disposable label smoke check failed.', error.name, error.code || '', error.message.match(/net::ERR_[A-Z_]+/)?.[0] || '');
  process.exitCode = 1;
});
