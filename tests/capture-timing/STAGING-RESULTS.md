# DEV-6611 staging timing results

The study ran on `woo-staging.do.taxcloud.net` on November 24, 2026, using WooCommerce 11.2.1 and two dedicated TaxCloud V3 Test connections. A temporary staging helper loaded the v8.4.23 baseline (`9662433`) or the DEV-6611 candidate (`ca857db`) only for authenticated benchmark requests. Regular staging traffic continued to use the installed v8.4.21 plugin and saved integration settings.

Processing measures the WooCommerce Store API checkout request with offline payment. Completed measures a separate staging REST request that changes an already-placed order to Completed through WooCommerce. The one-package cart contained two units of one product. The two-package cart contained two equally priced products assigned to separate origins. The driver interleaved groups, used fresh orders, and ran up to four samples concurrently.

Request times are client wall times and include network transit. The `do_capture()` and TaxCloud HTTP timings are server measurements. Percentiles use successful attempts with failures retained in their group totals. An HTTP 404 for a fresh package existence check is expected before a Data Import order is created.

The background worker used a separate request to run the scheduled action immediately. The confirmation times therefore measure the trigger-to-confirmation interval with an immediate runner. Normal WP-Cron polling and production queue load add to that interval.

The first pilot found a staging fixture issue with product origin assignment. It was corrected before the measured run. The corrected pilot passed all 20 groups and is included in the sample totals below.

## Synchronous baseline

| Mode | Trigger | Packages | Capture | OK / attempted | Failures (timeouts) | Request median ms | Request p95 ms | Added request median ms | Capture median ms | Capture p95 ms | Capture API calls |
|---|---|---:|---|---:|---:|---:|---:|---:|---:|---:|---:|
| import | completed | 1 | off | 50 / 50 | 0 (0) | 1,385.54 | 1,823.37 | — | 0.03 | 0.06 | 0 |
| import | completed | 1 | on | 50 / 50 | 0 (0) | 1,961.91 | 2,352.10 | 576.37 | 544.20 | 723.39 | 100 |
| import | completed | 2 | off | 50 / 50 | 0 (0) | 1,428.91 | 1,646.99 | — | 0.03 | 0.11 | 0 |
| import | completed | 2 | on | 48 / 50 | 2 (0) | 2,498.26 | 2,861.65 | 1,069.35 | 1,052.21 | 1,423.40 | 192 |
| import | processing | 1 | off | 50 / 50 | 0 (0) | 2,315.87 | 3,097.54 | — | 0.03 | 0.10 | 0 |
| import | processing | 1 | on | 50 / 50 | 0 (0) | 2,874.39 | 3,779.20 | 558.52 | 571.03 | 764.00 | 100 |
| import | processing | 2 | off | 49 / 50 | 1 (0) | 2,501.04 | 3,560.51 | — | 0.03 | 0.17 | 0 |
| import | processing | 2 | on | 50 / 50 | 0 (0) | 3,582.90 | 4,375.09 | 1,081.86 | 1,076.88 | 1,330.77 | 201 |
| realtime | completed | 1 | off | 50 / 50 | 0 (0) | 1,431.48 | 1,802.88 | — | 0.05 | 0.09 | 0 |
| realtime | completed | 1 | on | 50 / 50 | 0 (0) | 1,766.16 | 2,082.74 | 334.68 | 314.12 | 442.08 | 50 |
| realtime | completed | 2 | off | 50 / 50 | 0 (0) | 1,410.17 | 1,661.61 | — | 0.05 | 0.08 | 0 |
| realtime | completed | 2 | on | 50 / 50 | 0 (0) | 2,031.54 | 2,555.66 | 621.36 | 585.76 | 846.54 | 100 |
| realtime | processing | 1 | off | 49 / 50 | 1 (0) | 2,599.64 | 3,188.59 | — | 0.06 | 0.11 | 0 |
| realtime | processing | 1 | on | 50 / 50 | 0 (0) | 2,935.73 | 3,554.84 | 336.09 | 293.22 | 417.06 | 50 |
| realtime | processing | 2 | off | 50 / 50 | 0 (0) | 2,969.96 | 3,675.56 | — | 0.06 | 0.09 | 0 |
| realtime | processing | 2 | on | 50 / 50 | 0 (0) | 3,676.21 | 4,633.64 | 706.25 | 564.67 | 772.35 | 100 |

| Capture API operation | HTTP status | Calls | Median ms | p95 ms |
|---|---:|---:|---:|---:|
| import · GET /orders/{id} | 404 | 296 | 221.34 | 365.12 |
| import · POST /api/v3/auth/token | 200 | 1 | 381.12 | 381.12 |
| import · POST /orders | 201 | 296 | 256.44 | 363.25 |
| realtime · POST /carts/orders | 201 | 300 | 271.93 | 401.69 |

2 failed sample(s) · /wc/store/v1/cart/add-item transport error (ConnectionResetError)

2 failed sample(s) · /wc/store/v1/checkout transport error (ConnectionResetError)

## Data Import with background capture

| Trigger | Packages | OK / attempted | Failures (timeouts) | Sync request median ms | Deferred request median ms | Deferred request p95 ms | Median ms removed | Trigger capture calls | Confirmation median ms | Confirmation p95 ms |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| processing | 1 | 50 / 50 | 0 (0) | 2,874.39 | 2,360.77 | 3,211.74 | 513.62 | 0 | 2,224.96 | 2,539.45 |
| processing | 2 | 50 / 50 | 0 (0) | 3,582.90 | 2,528.34 | 3,023.50 | 1,054.56 | 0 | 2,772.84 | 3,435.89 |
| completed | 1 | 50 / 50 | 0 (0) | 1,961.91 | 1,453.34 | 1,851.27 | 508.58 | 0 | 1,991.52 | 3,044.20 |
| completed | 2 | 49 / 50 | 1 (0) | 2,498.26 | 1,434.02 | 1,747.99 | 1,064.23 | 0 | 2,509.12 | 2,919.45 |

| Worker API operation | HTTP status | Calls | Median ms | p95 ms |
|---|---:|---:|---:|---:|
| GET /orders/{id} | 404 | 298 | 219.96 | 327.83 |
| POST /orders | 201 | 298 | 255.90 | 360.93 |

The staging connection reset during one Completed status request, before the driver could start its worker. All 199 successful background samples confirmed capture for their 298 packages. The triggering requests made zero TaxCloud calls.

## Staging cleanup

Verified the saved **Captured** status in WooCommerce for [two-package test order 1624](https://woo-staging.do.taxcloud.net/wp-admin/admin.php?page=wc-orders&action=edit&id=1624). After the run, Scheduled Actions showed no pending background capture jobs. The benchmark session was closed, its temporary credentials discarded, and the helper deactivated. The original TaxCloud v8.4.21 plugin was active at the final check. Synthetic test orders remain available for inspection.
