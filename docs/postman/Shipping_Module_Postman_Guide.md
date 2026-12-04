# Shipping Module Postman Guide

Import both `Shipping_Module.postman_collection.json` and
`Shipping_Module.postman_environment.json` into Postman, then select the
`Shipping Module - Local Test` environment. The files are under
`docs/postman/`.

## Variables and access

Set these against an isolated non-production store:

- `base_url`: Laravel API origin, for example `http://localhost:8000`.
- `store_hash`: trusted store hash for the tenant under test.
- `auth_token`: dashboard Sanctum bearer token with `manage_shipping`; product
  and order administration requests also require their route permissions.
- `session_id`: guest storefront cart session that already has products.
- `zone_id`, `shipping_method_id`, `free_shipping_method_id`, and
  `pickup_method_id`: IDs returned by the zone/method list or create routes.
- `product_id`: existing tenant product; `currency` and `currency_id`: the
  store's enabled currency code and database ID.
- `calculated_amount`: set from the order-calculate response before placing a
  test COD order.
- `fedex_test_*`: optional test-only credentials. Do not export an environment
  populated with credentials.

Dashboard requests inherit Bearer auth and send `X-Store-Hash`. Storefront
requests deliberately opt out of bearer auth and send `X-Store-Hash` plus
`X-Session-ID`; use an authenticated customer token instead for customer-cart
testing. The collection contains no real credentials, store identifiers,
customers, or production URLs.

## Recommended execution order

1. **Origin:** run `Get shipping origin`; configure the origin with `Save
   shipping origin` if needed.
2. **Zone:** run `List zones`. Create a test zone only if its country/state/ZIP
   is not already assigned. `Create country zone - single fixed fee` stores a
   fixed shared fee and captures `zone_id`; change the create body to
   `handlingFeeAmountType: "percentage"` for the percentage workflow. Existing
   conflicts return 422.
3. **Methods:** run `List methods for zone`; use the existing zone defaults for
   `free_shipping` and `pickup_in_store`. Create a flat-rate or weight method
   if needed. The create request captures `shipping_method_id`.
4. **Fee mode:** use `Set zone single percentage fee` for a shared surcharge,
   `Set per-method zone mode` to use each method's fee, or `Disable shared zone
   fee` to turn off the zone surcharge. Set individual method fees with `Set
   method fee - percentage`; fixed fees use `handlingFeeAmountType: "fixed"`.
   In per-method/none mode method settings are independent. A single shared
   zone fee takes precedence and is not stacked with method fees.
5. **Free shipping/Pickup:** set `free_shipping_method_id` and
   `pickup_method_id` from the method list. Configure the free minimum and
   eligibility flags. Set Pickup `handlingFeeAmount`; Pickup is fixed-only,
   ignores zone fees, and is zero when its amount is zero. Disabled methods
   are omitted from rates.
6. **Product shipping:** set `product_id`, then use `Update product shipping
   flags` for `freeShipping` or `fixedShippingCost`. These are product
   configuration values, not separate shipping-group/origin endpoints; no
   shipping-group API route was found in this repository.
7. **Rates:** use `Storefront rates from current cart` for a real test cart or
   `Dashboard quote (POST package preview)` for a package preview. GET variants
   are included too. Rate tests check non-negative `total_charge` and verify
   `shippingCharge + handlingFee = total_charge` when separate display is on.
8. **Cart selection:** save the selected method with `Save selected rate to
   cart`, then inspect or remove it. The server re-quotes; the amount supplied
   by a client is not authoritative.
9. **Order calculation:** run single-address or multi-address calculation.
   Single-address calculation stores the resulting `data.amount` in
   `calculated_amount`.
10. **Order placement:** `Place order - test store only` can create a real
    application order. Run it only in a disposable test store after verifying
    the selected method, products, amount, and COD setup. It does not invoke a
    real card charge in the provided COD example.

## Coverage and caveats

The collection uses routes actually defined in `routes/api.php`: dashboard
origin, zone, method and FedEx configuration; dashboard and storefront rate
retrieval; cart rate save/read/remove; order calculate/place; the product
shipping fields; and the coupon method selector. FedEx test-connection and
quote calls reach the provider and must only use an approved sandbox account.
Delete zone/method, disconnect FedEx, toggle, and place-order requests mutate
state; use test data.

Public rate responses retain legacy `total_charge` as the final payable
shipping amount and add `shippingCharge`, `handlingFee`, and
`showHandlingFeeSeparately`. When separate display is false, the full amount
is `shippingCharge` and `handlingFee` is zero. The detailed breakdown is kept
with order shipping snapshots, not exposed in the rate response. Checkout and
order endpoints re-quote from the server's products and current shipping
settings; never use an amount from the Postman request as proof of a charge.

The new tenant migration
`2026_12_04_000001_add_method_handling_fee_fields.php` adds method-level fee
columns and backfills existing shared `per_method` zone configuration to
eligible methods. It has not been executed against production as part of this
work. A rollback after merchants configure different method fees drops the
new columns and loses those method-specific values; preserve/export them
before any rollback.
