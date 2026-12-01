# DEV-6611 Stripe test-card checkout benchmark

I measured six guest Data Import checkouts on WooCommerce staging on November 27–28, 2026 (Asia/Dhaka). Each cart contained six distinct $10 virtual test products, one unit each. Each pair used the same products and billing address. The shopper clicked **Place order** with the Stripe Visa test card selected in USD. The browser timer stopped when the **Order received** page was ready.

## Place order to receipt

| Packages | Products per package | Scheduling off | Scheduling on | Change with scheduling on |
|---|---|---:|---:|---:|
| 1 | 6 | 6,494 ms (#2797) | 7,669 ms (#2798) | +1,175 ms |
| 2 | 3 + 3 | 5,689 ms (#2765) | 7,363 ms (#2766) | +1,674 ms |
| 3 | 2 + 2 + 2 | 6,683 ms (#2795) | 7,681 ms (#2796) | +998 ms |

WooCommerce recorded a successful Stripe test payment on all six orders. TaxCloud confirmed every expected package on the dedicated Test connection. Stripe's webhook triggered TaxCloud capture in a separate request for all six orders, so capture ran outside the shopper's checkout path even with scheduling off. With one checkout per setting and package layout, the measured differences do not establish a checkout speedup or slowdown caused by scheduling.

## Benchmark scope

The temporary helper routed webhook-triggered capture through the benchmark's Test connection and recorded the trigger request and confirmed package count. Three earlier receipts (#2761, #2762, and #2763) were excluded because their captures could not be verified on that connection. Order #2763 also finished with one saved package instead of the expected two. After the first session expired, I opened a fresh session for the one- and three-package pairs. I closed that session and deactivated the helper after verifying the six included orders.
