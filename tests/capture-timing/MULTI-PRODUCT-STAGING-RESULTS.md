# DEV-6611 six-product staging checkout benchmark

On November 26, 2026, I placed 12 guest Data Import orders through the WooCommerce storefront on `woo-staging.do.taxcloud.net`. Each cart contained six distinct $10 test products, one unit of each. I added the products through the storefront, entered billing details, used Cash on Delivery, and clicked **Place order**. The browser timer started at that click and stopped when the **Order received** page was ready. Orders used a dedicated TaxCloud Test connection.

## Checkout timings

| Packages | Products per package | Orders per setting | Scheduling off, median | Scheduling on, median | Median time saved |
|---|---|---:|---:|---:|---:|
| 1 | 6 | 2 | 4,780.5 ms | 3,655.5 ms | 1,125 ms (23.5%) |
| 2 | 3 + 3 | 2 | 4,902 ms | 4,125 ms | 777 ms (15.9%) |
| 3 | 2 + 2 + 2 | 2 | 5,856.5 ms | 3,879.5 ms | 1,977 ms (33.8%) |

Each comparison used the same products and address. Distinct origins determined the package count. The staging helper scoped the v8.4.23 synchronous baseline and DEV-6611 background build to the test session. I reversed the order of the comparisons on the second pass. Two checkouts per setting make these directional estimates.

## Individual checkouts

| Packages | Scheduling off (order, time) | Scheduling on (order, time) |
|---|---|---|
| 1 | #2664, 5,562 ms · #2675, 3,999 ms | #2665, 4,110 ms · #2674, 3,201 ms |
| 2 | #2666, 5,046 ms · #2673, 4,758 ms | #2667, 4,415 ms · #2672, 3,835 ms |
| 3 | #2668, 5,400 ms · #2671, 6,313 ms | #2669, 3,450 ms · #2670, 4,309 ms |

WooCommerce recorded six product lines and the expected package count for all 12 orders. TaxCloud confirmed capture for all 12. The benchmark checkout rejected a cart with one duplicate quantity before creating an order. I corrected the quantity and measured the successful checkout.

I closed the staging session, discarded its credentials, returned the temporary pages and products to draft, and deactivated the helper. I verified that staging's TaxCloud 8.4.21 plugin was active.
