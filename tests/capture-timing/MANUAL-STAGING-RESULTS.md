# DEV-6611 manual storefront benchmark

On November 25, 2026 (Asia/Dhaka), I placed 11 measured guest orders on `woo-staging.do.taxcloud.net` through the storefront. I opened the product page, clicked **Add to cart**, reviewed the cart, filled in the guest billing fields, selected the available **Cash on delivery** option, and clicked **Place order**. I verified each order against its WooCommerce record and the TaxCloud capture status. The staging server displayed November 24 because its clock uses a different time zone.

## Results

| Data Import cart | Orders per mode | Synchronous checkout | Background checkout | Median shopper time saved | Median PHP time saved |
|---|---:|---:|---:|---:|---:|
| One package | 3 | 3,427 ms | 3,369 ms | 58 ms | 280 ms |
| Two packages | 2 | 3,422 ms | 2,233 ms | 1,189 ms | 1,150 ms |

Checkout time runs from clicking **Place order** to the confirmation page becoming ready in the browser. PHP time covers the server request that submits checkout, including its shutdown hooks. The small sample shows a shopper-visible difference for split orders. One-package browser times varied substantially and the 58 ms difference is too small to separate from that variation in this run.

All 11 measured orders reached **Processing** in WooCommerce and **Captured** in TaxCloud. Each background checkout made zero TaxCloud calls. Five background jobs reached TaxCloud in **3.68–56.56 seconds** from the Processing trigger, with a **28.10-second median**. Four ran through Action Scheduler’s async runner and one through WP-Cron.

## Individual orders

| Order | Mode | Packages | Browser checkout ms | PHP checkout ms | Synchronous capture ms | TaxCloud calls during checkout | Queue wait ms | Trigger to capture ms | Queue runner |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| 2627 | Data Import synchronous | 1 | 3,427 | 1,721 | 562 | 2 | — | — | — |
| 2628 | Data Import background | 1 | 4,464 | 1,836 | — | 0 | 55,740 | 56,559 | Async Request |
| 2629 | Data Import synchronous | 1 | 3,110 | 1,363 | 491 | 2 | — | — | — |
| 2630 | Data Import background | 1 | 3,369 | 1,102 | — | 0 | 4,881 | 5,641 | Async Request |
| 2631 | Data Import synchronous | 1 | 3,776 | 1,613 | 565 | 2 | — | — | — |
| 2632 | Data Import background | 1 | 3,215 | 1,333 | — | 0 | 27,309 | 28,099 | Async Request |
| 2633 | Data Import synchronous | 2 | 3,156 | 2,045 | 969 | 4 | — | — | — |
| 2634 | Data Import background | 2 | 2,050 | 1,027 | — | 0 | 2,313 | 3,682 | Async Request |
| 2635 | Data Import synchronous | 2 | 3,687 | 2,539 | 1,167 | 4 | — | — | — |
| 2636 | Data Import background | 2 | 2,416 | 1,258 | — | 0 | 33,320 | 34,682 | WP-Cron |
| 2637 | Real Time reference | 1 | 4,068 | 1,636 | 333 | 1 | — | — | — |

## Test scope

- All purchases used the WooCommerce Classic cart and checkout. Each matched pair used the same test products, billing address, browser, and payment method. The split cart used one item from each of two origins. Real Time was a single reference checkout.
- The comparison measures the shopper’s checkout and the resulting **Processing** trigger. The [larger API benchmark](STAGING-RESULTS.md) covers the separate **Completed** trigger and uses a different timing method.
- The staging helper scoped the v8.4.23 baseline, DEV-6611 build, and TaxCloud Test profiles to this session. A normal Action Scheduler job dispatched each background upload through a staging-only loopback request to keep its Test connection isolated. The trigger-to-capture measurements include that extra hop. No one ran the measured jobs manually.
- Two setup orders, 2624 and 2625, verified capture while I adjusted the timer to the staging confirmation template. They are excluded from the browser comparison.
- After verifying capture, I closed the benchmark session, discarded temporary credentials, deactivated the helper, and moved the temporary cart and checkout pages to Trash. Scheduled Actions showed zero pending benchmark jobs. The original staging TaxCloud 8.4.21 installation was active on the final check.
