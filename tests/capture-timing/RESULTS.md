# DEV-6611 LocalWP timing results

The November 24, 2026 study used WordPress 7.1.5, WooCommerce 11.3.0 with HPOS, Action Scheduler 4.1.0, and PHP CGI 8.3.8. Both modes called the real TaxCloud V3 API through dedicated Test connections. The synchronous baseline used TaxCloud for WooCommerce 8.4.23 (`9662433`). The background comparison used the DEV-6611 implementation at `ca857db`.

Processing measures the Store API checkout request that places the order. Completed measures a separate Orders REST API status update. Every sample used a fresh order with two equally priced units split across one or two origins. Wall times include the local PHP request and shutdown. The timing harness ran up to four samples concurrently and randomized the order of groups within each repetition.

Percentiles use successful attempts. Failures and timeouts remain in the sample counts. For fresh Data Import packages, an HTTP 404 from the existence check is expected and the upload follows it. Capture API counts cover HTTP calls during `do_capture()`.

The background worker ran in a separate PHP process immediately after each purchase or status update. The confirmation interval includes that worker run. A store’s normal Action Scheduler polling interval and queue backlog add to this interval.

## Synchronous baseline

| Mode | Trigger | Packages | Capture | OK / attempted | Failures (timeouts) | Request median ms | Request p95 ms | Added request median ms | Capture median ms | Capture p95 ms | Capture API calls |
|---|---|---:|---|---:|---:|---:|---:|---:|---:|---:|---:|
| import | completed | 1 | off | 50 / 50 | 0 (0) | 1,834.34 | 4,097.38 | — | 0.03 | 0.10 | 0 |
| import | completed | 1 | on | 50 / 50 | 0 (0) | 4,094.79 | 6,443.35 | 2,260.45 | 2,437.06 | 2,782.25 | 100 |
| import | completed | 2 | off | 50 / 50 | 0 (0) | 1,738.41 | 3,402.15 | — | 0.03 | 0.05 | 0 |
| import | completed | 2 | on | 49 / 50 | 1 (1) | 6,254.81 | 8,321.24 | 4,516.41 | 4,537.91 | 5,056.52 | 199 |
| import | processing | 1 | off | 50 / 50 | 0 (0) | 2,083.86 | 5,125.80 | — | 0.03 | 0.07 | 0 |
| import | processing | 1 | on | 50 / 50 | 0 (0) | 4,448.70 | 6,777.20 | 2,364.85 | 2,399.65 | 2,696.20 | 100 |
| import | processing | 2 | off | 50 / 50 | 0 (0) | 1,833.26 | 5,065.48 | — | 0.02 | 0.06 | 0 |
| import | processing | 2 | on | 50 / 50 | 0 (0) | 6,557.01 | 10,015.17 | 4,723.75 | 4,461.15 | 5,934.62 | 201 |
| realtime | completed | 1 | off | 50 / 50 | 0 (0) | 1,682.83 | 6,049.30 | — | 0.03 | 0.12 | 0 |
| realtime | completed | 1 | on | 50 / 50 | 0 (0) | 2,817.42 | 4,263.31 | 1,134.59 | 1,248.88 | 1,423.64 | 50 |
| realtime | completed | 2 | off | 49 / 50 | 1 (0) | 1,635.00 | 4,158.15 | — | 0.03 | 0.15 | 0 |
| realtime | completed | 2 | on | 50 / 50 | 0 (0) | 4,116.20 | 6,078.33 | 2,481.20 | 2,305.78 | 2,769.17 | 100 |
| realtime | processing | 1 | off | 50 / 50 | 0 (0) | 5,463.33 | 6,712.49 | — | 0.04 | 0.13 | 0 |
| realtime | processing | 1 | on | 50 / 50 | 0 (0) | 6,519.04 | 8,890.82 | 1,055.71 | 1,042.25 | 1,375.98 | 50 |
| realtime | processing | 2 | off | 49 / 50 | 1 (0) | 8,825.26 | 12,395.57 | — | 0.04 | 0.17 | 0 |
| realtime | processing | 2 | on | 50 / 50 | 0 (0) | 10,945.34 | 13,694.46 | 2,120.09 | 2,183.19 | 2,603.02 | 100 |

| Capture API operation | HTTP status | Calls | Median ms | p95 ms |
|---|---:|---:|---:|---:|
| import · GET /orders/{id} | 404 | 299 | 1,159.77 | 1,336.43 |
| import · GET /orders/{id} | http_request_failed | 1 | 1,857.16 | 1,857.16 |
| import · POST /api/v3/auth/token | 200 | 1 | 1,468.21 | 1,468.21 |
| import · POST /orders | 201 | 299 | 1,212.90 | 1,320.36 |
| realtime · POST /carts/orders | 201 | 300 | 1,176.32 | 1,371.79 |

Two Real Time checkouts failed with a WooCommerce payment-processing error while capture was off. One Data Import Completed sample with two packages timed out during a TaxCloud existence check. The split order had already submitted its first package before the timeout.

## Data Import with background capture

| Trigger | Packages | OK / attempted | Failures (timeouts) | Sync request median ms | Deferred request median ms | Deferred request p95 ms | Median ms removed | Trigger capture calls | Confirmation median ms | Confirmation p95 ms |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| processing | 1 | 50 / 50 | 0 (0) | 4,448.70 | 1,522.67 | 1,900.76 | 2,926.03 | 0 | 3,894.86 | 5,770.82 |
| processing | 2 | 50 / 50 | 0 (0) | 6,557.01 | 1,535.68 | 1,940.76 | 5,021.33 | 0 | 6,114.61 | 8,823.34 |
| completed | 1 | 50 / 50 | 0 (0) | 4,094.79 | 1,400.52 | 2,083.41 | 2,694.27 | 0 | 3,712.33 | 5,272.96 |
| completed | 2 | 50 / 50 | 0 (0) | 6,254.81 | 1,329.45 | 2,336.96 | 4,925.36 | 0 | 5,753.46 | 8,938.76 |

| Worker API operation | HTTP status | Calls | Median ms | p95 ms |
|---|---:|---:|---:|---:|
| GET /orders/{id} | 404 | 300 | 1,126.43 | 1,952.90 |
| POST /api/v3/auth/token | 200 | 1 | 1,782.39 | 1,782.39 |
| POST /orders | 201 | 300 | 1,179.34 | 2,044.06 |
