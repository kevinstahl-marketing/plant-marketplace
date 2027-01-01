# Marketplace operations

Use read-only inspection first. Inspect a disposable DDEV site from its own directory.

```sh
ddev drush marketplace:readiness --format=json
ddev drush marketplace:settlement-status --format=json
ddev drush marketplace:autopay-status --format=json
ddev drush marketplace:notice-status --format=json
ddev drush queue:list --format=json
ddev drush updatedb:status
```

- Inspect /admin/commerce/marketplace-payments for settlement backlog, charging stages, age, exceptions and notice delays. The retained unmapped settlements 1, 9, 10 and 12 remain excluded from all processing. Leave the worker UUID empty and do not use broad cron there.
- Review /admin/commerce/marketplace-finance for reconciliation evidence. A pending confirmation requires an observation of the original intent. Never release its reservation or submit another confirmation based on a timeout. Keep refunds, reversals and payout decisions separate.
- With the optional sandbox label module, grant only designated staff **Review marketplace label operations**. /admin/commerce/marketplace-labels shows operation identifiers and timestamps for pending, failed and uncertain requests oldest first. The permission grants no download or retry.
- Review failed or ambiguous mail delivery before any resend. Keep external delivery disabled in rehearsals. Inspect /admin/reports/marketplace-conversations and /admin/reports/marketplace-reviews under the corresponding moderation permissions.

## Interpreting seller reports

Open /seller/sales and follow Sales report. The page and /seller/sales/report.csv require an active seller with sales permission. The default is 30 calendar days including today in UTC. Choose today, seven days, this month, previous month or a custom inclusive range of at most 366 days. CSV columns contain dates and numbers only. Monetary columns use USD.

The cohort is selected by agreement creation date. Current unpaid balances, fulfillment and completion states can change as payments arrive. Paid sales count non-canceled fulfillment and completed orders with positive totals and a cleared Commerce balance. Merchandise excludes shipping and tax. Shipment rates use stored base amounts. Transfer and refund totals reflect matched, unreversed transfer observations from single-payment histories across the cohort. An unresolved, inconsistent or multi-payment history needs further review. This summary does not establish settlement availability, bank payout, label cost or net profitability. Only the independent fulfillment checks authorize shipping.

## December 31 disposable capacity sample

The isolated growth run added 200 synthetic active growers, ten open auctions each, 1,000 watches and 200 bids. The site also contained one simulated completed payment. Publishing used an in-memory test account transport. The first fixture attempt hit the unique account creation key constraint. The corrected fixture used a distinct identity for each grower. No provider calls, broad cron or external mail.

Seven measured local HTTP GETs after one warmup per route, sequentially during regression testing, returned 200 with expected fixture data. Times include Drupal and the local web server.

| Anonymous request | Median ms | Maximum ms |
| --- | ---: | ---: |
| /auctions | 177.27 | 330.28 |
| /auctions?search=plant%2017 | 116.89 | 137.25 |
| /auction-status with one ID | 21.52 | 27.24 |
| /auction-status with 50 IDs | 30.90 | 43.90 |

A separate controller probe reset entity caches between samples. Drupal logged five queries per anonymous poll and seven for an authenticated bidder at 1, 25 and 50 IDs. The 25-row directory used 14 anonymous or 15 buyer queries. Seller totals used 14 queries with one sale. Peak PHP allocation in that probe was 28 MiB. MariaDB EXPLAIN used a temporary sort for deadline ordering, joining through seller IDs despite an available deadline index. Recheck with larger catalogs before adding indexes.

The subscription collector recorded 100, then 100, then zero new final-hour notices in 186.8, 135.2 and 13.6 ms. Delivery stayed off. These are small local observations. High concurrency, long bid histories, multiple simultaneous closes, dispatch conflicts, sustained throughput and carrier reliability remain unmeasured.
