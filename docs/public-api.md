# PHP API

Custom Availability Messages for WooCommerce exposes a read-only function for integrations that need the effective time to dispatch a product.

```php
\PiotrPesta\CustomAvailabilityMessages\get_effective_lead_time(
    int|\WC_Product $product,
    ?string $state = null
): ?array;
```

Call the function after `woocommerce_init`, with an active and supported WooCommerce installation. Pass a persisted product ID or a current `WC_Product` object. Use the variation ID or object to resolve a variation. Omitting `$state` uses the current presentation state of that object. Pass `instock`, `lowstock`, `onbackorder` or `outofstock` to resolve another state explicitly. An invalid ID, an unsaved object, an unsupported state or an early call returns `null`.

```php
$getter = '\PiotrPesta\CustomAvailabilityMessages\get_effective_lead_time';
if ( is_callable( $getter ) ) {
    $lead = $getter( $variation );
    if ( $lead && 'configured' === $lead['status'] ) {
        $minimum = $lead['min'];
        $maximum = $lead['max'];
        $unit    = $lead['unit'];
    }
}
```

| Key | Value |
| --- | --- |
| `product_id` | ID of the resolved product or variation |
| `state` | Requested or current presentation state |
| `resolved_state` | State used for the result. A low-stock rule can fall back to `instock`. |
| `status` | `configured` for a numeric value, `blocked` for an explicit No lead time rule, or `unset` when the search found no rule |
| `min`, `max` | Non-negative integers for `configured`, otherwise `null`. A single value uses the same minimum and maximum. Zero is valid. |
| `unit` | `hours`, `calendar_days` or `business_days` for `configured`, otherwise `null` |
| `source` | `variation`, `product`, `category`, `ancestor_category` or `global`. An unset result has a `null` source. |
| `source_id` | ID of the source, or the current site ID for `global`. An unset result has a `null` ID. |

Rules resolve from variation to product, assigned categories, category ancestors and global settings. Eligible categories are sorted by descending priority, descending depth and ascending ID. A missing `lowstock` rule searches the entire `instock` hierarchy. An explicit No lead time rule stops that search. Hiding a stock message leaves the separate lead-time rule available.

The value represents time until dispatch. The caller interprets business days, cutoffs, holidays and carrier transit time for its own integration. Consumers should handle `null`, `unset` and `blocked`, and may ignore additional keys added in compatible releases. The function has been available since 0.3.0.
