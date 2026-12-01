# DEV-6611 checkout timing before and after scheduling

I reran the WooCommerce staging checkout on November 28, 2026 (Asia/Dhaka) with Data Import, automatic capture, and the **Processing** trigger. I used Cash on Delivery so WooCommerce reached Processing in the request that submitted checkout. Every cart contained six distinct virtual test products, one unit each. Both settings used the same instrumented DEV-6611 build (`ac4a044`) and dedicated TaxCloud Test connection. Only the background capture setting varied within each pair.

## Place order to receipt

| TaxCloud packages | Products per package | Before, direct capture | After, scheduled capture | Median time saved |
|---|---|---:|---:|---:|
| 1 | 6 | 3,755.5 ms | 3,138 ms | 617.5 ms (16.4%) |
| 2 | 3 + 3 | 3,853.5 ms | 2,948 ms | 905.5 ms (23.5%) |
| 3 | 2 + 2 + 2 | 4,644.5 ms | 2,916 ms | 1,728.5 ms (37.2%) |

Each median uses two checkout runs per setting. A browser timer measured from the shopper's **Place order** click until the **Order received** page was ready. This small sample includes ordinary staging and browser variation.

## TaxCloud wait in the checkout request

| Packages | Direct calls per checkout | Median direct TaxCloud HTTP wait | Scheduled calls per checkout | Median reduction in checkout PHP time |
|---|---:|---:|---:|---:|
| 1 | 2 | 469.75 ms | 0 | 508.75 ms |
| 2 | 4 | 930.25 ms | 0 | 970.25 ms |
| 3 | 6 | 1,461.85 ms | 0 | 1,048.50 ms |

The direct path waited for a package existence check and an upload per package. The scheduled path made zero TaxCloud HTTP calls in the checkout request. WooCommerce reached Processing and TaxCloud confirmed the expected package count for all 12 included orders.

## Individual checkouts

| Packages | Direct capture (order, receipt time) | Scheduled capture (order, receipt time) |
|---|---|---|
| 1 | #2829, 3,290 ms · #2841, 4,221 ms | #2830, 2,884 ms · #2840, 3,392 ms |
| 2 | #2839, 3,496 ms · #2842, 4,211 ms | #2838, 3,259 ms · #2843, 2,637 ms |
| 3 | #2836, 4,315 ms · #2845, 4,974 ms | #2837, 3,730 ms · #2844, 2,102 ms |

Order #2828 warmed the connection and was excluded. Four setup orders (#2831–2834) were excluded because their test products used a single origin. I corrected the origin assignments and verified the confirmed package counts before including split-cart results. I closed the staging session and deactivated the temporary timing helper after verification.
