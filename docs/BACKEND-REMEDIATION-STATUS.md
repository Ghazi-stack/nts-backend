# Backend remediation status (2026-12-03, updated after ECOMAPI hardening round)

This is a continuation snapshot based on the attached audit PDF, the current
worktree, inspected call sites, and tests run in this session. “Partial” means
the cited mitigation exists but the full PDF acceptance criteria have not
been proven. No production database, S3 bucket, environment, or AWS resource
was inspected or changed. Store membership remains deferred.

## Ecommerce API findings

| Finding | Status | Current evidence / remaining gap |
|---|---|---|
| ECOMAPI-01 | Fixed | Staff cannot grant or keep permissions they lack (403); an account shared with other stores can only change its own email. Tests in UserPermissionsTest. Staff invitation flows were not separately tested. |
| ECOMAPI-02 | Partial | Dashboard tenant/permission middleware changes and tests exist; payment/localization/permission route-by-route deny-by-default coverage remains. |
| ECOMAPI-03 | Open | No complete privacy audit of contact, newsletter, shipment, order detail, and shopper order routes was completed. |
| ECOMAPI-04 | Open | Customer-ID self-service and public admin customer route ownership were not comprehensively verified. |
| ECOMAPI-05 | Partial | Checkout, express create/update and dashboard ignore client discounts/manual discounts; draft manual discount comes from the stored draft; unknown products and unmatched shipping methods return 422; payment amount is the server total. MySQL tests pass. Taxes are not re-derived (no tax engine exists). |
| ECOMAPI-06 | Not listed | The supplied PDF skips ECOMAPI-06; no source finding was provided to audit. |
| ECOMAPI-07 | Partial | Tenant history normalization and provisioning fixture updates are covered by MySQL 8.4 provisioning/runtime tests (3 passed). A full CI gate and deployment migration history are not independently verified. |
| ECOMAPI-08 | Fixed | Stock is reserved with a conditional UPDATE inside the order transaction (storefront and both dashboard paths); 422 and rollback when stock is gone; untracked products unchanged. MySQL tests pass. |
| ECOMAPI-09 | Partial | Tenant-aware queue middleware and lifecycle tests exist; selected MySQL 8.4 tenant lifecycle/provisioning tests passed (3 tests). Full multi-job/worker runtime coverage remains. |
| ECOMAPI-10 | Partial | Product and review cache keys are versioned per store (ProductCache) and importer caches are per run. FedEx quote caches were not changed. |
| ECOMAPI-11 | Partial | Permission reads no longer fall back to the legacy store ID (400 without a valid X-Store-Hash); admin branding uses the legacy ID only. Full central-write audit not done. |
| ECOMAPI-12 | Fixed | Shopper `user()` relations on 10 tenant models are pinned to the tenant connection; dashboard customer creation writes to tenant. TenantUserRelationsTest. |
| ECOMAPI-13 | Fixed | SafeImageFetcher: http/https only, public IPs only (DNS pinned), no redirects to internal hosts, TLS verified, 10 MB and image/* limits, extension allowlist, local legacy paths confined to public/product_images. Used by import, queued image job and product controller. EcommerceAuditHardeningTest. |
| ECOMAPI-14 | Fixed | Platform and Connect webhooks: payment must belong to the store, final payments are never reopened, fulfilled orders never move, currency mismatch is ignored, unknown intents are retried only when recent and store-owned; ledger with advisory lock and claim fencing. Tests pass (sqlite + MySQL). |
| ECOMAPI-15 | Open | Anonymous registration throttling/verification and queued provisioning acceptance were not verified. |
| ECOMAPI-16 | Partial | Storefront draft delete is scoped to the signed-in shopper (MySQL test). Notes and returns not re-audited. |
| ECOMAPI-17 | Partial | Permission middleware exists and tests pass; every staff route still needs a route-level permission matrix. |
| ECOMAPI-18 | Partial | Customer and admin forgot-password return one generic response (no account enumeration). Login/OTP/coupon rate limits and trusted proxy ranges were not changed. |
| ECOMAPI-19 | Partial | Refund of an authorized, uncaptured payment now voids the intent instead of failing (MySQL test). Partial refund ledger/restock is not implemented (blocked: needs product decision). |
| ECOMAPI-20 | Fixed | Payment idempotency keys include store, owner (shopper/email/staff), payment method, amount and currency; reuse by another owner returns 409. MySQL test. |
| ECOMAPI-21 | Open | Multi-destination totals still need explicit per-order allocation verification. |
| ECOMAPI-22 | Open | Float arithmetic and universal `* 100` remain in active payment paths; currency exponent support is not implemented here. |
| ECOMAPI-23 | Partial | Coupon usage limits are re-checked under row locks inside the order transaction; usage updates are coupon-scoped. No redemption ledger table or concurrent-process test. |
| ECOMAPI-24 | Fixed | SanitizeServerErrorResponses (api group) removes line/file/trace/sql keys from 5xx JSON and replaces internal-looking message/error texts when APP_DEBUG is off; user-safe texts (card declines) are kept. Tests (sqlite + MySQL checkout). |
| ECOMAPI-25 | Fixed | Admin copy recipients come from `mail.admin_notification_address`; sends are skipped when it is not set. No developer-email fallback remains. |
| ECOMAPI-26 | Fixed | Return-policy URL uses the store `base_url` (or null); mail from-address default is generic; no shared storefront fallback. |
| ECOMAPI-27 | Blocked | Tracked `database/migrations.zip`, `database/migrations/tenant.zip`, `scripts/geonames-cities.zip` need `git rm --cached` (approval required). |
| ECOMAPI-28 | Fixed | `tenant:provision` only prompts when interactive and declining fails the command. TenantOperationsCommandsTest. |
| ECOMAPI-29 | Fixed | `seed:transactional-emails` seeds active stores through their own tenant credentials, never falls back to the registry ID, and fails when any store fails. TenantOperationsCommandsTest. |
| ECOMAPI-30 | Partial | Per-request tenant logs are debug level and the login log has no email. Log retention/CloudWatch not changed (infrastructure). |
| ECOMAPI-31 | Open | No S3 debug route was found, but `/check-redirect` routes remain in `routes/api.php`; dependencies were not confirmed, so none were removed. |
| ECOMAPI-32 | Partial | Sanctum tokens expire (default 1440 min) and all tokens are revoked on password reset. CORS origins/credentials are env-driven but default to current behaviour; production values need approval. |
| ECOMAPI-33 | Partial | Full MySQL 8.4 suite ran once (73/78); the 5 failures were fixed and rerun individually (all pass). No CI gate configured. |
| ECOMAPI-34 | Open | Controllers contain substantial legacy/commented duplicate code; no cleanup was attempted without reference analysis. |
| ECOMAPI-35 | Partial | Active S3 writes were moved to trusted `{legacy_store_id}/{folder}/...` keys and safe queued cleanup was added; old root keys remain read-compatible and intentionally are not deleted or copied. |
| ECOMAPI-36 | Partial | The two migration ZIPs are tracked; no `debug/` or `test_images/` directory was present at repository root. Their production S3 contents cannot be classified without an approved inventory. |
| ECOMAPI-37 | Partial | Central-user resource changes exist in the worktree; all auth response paths and OTP field redaction were not exhaustively verified. |
| ECOMAPI-38 | Fixed | No `env()` calls remain in app/ or routes/ (tenant credentials key, Stripe key, S3 URL, mail recipients moved to config). |
| ECOMAPI-39 | Blocked | Provisioning recovery/cleanup touches real databases; not implemented without approval. |
| ECOMAPI-40 | Fixed | Product, image and review saves bump a per-store cache version, so every price/stock/image path invalidates product caches. Test in EcommerceAuditHardeningTest. |

## Runtime findings

| Finding | Status | Evidence / remaining gap |
|---|---|---|
| RT-01/02 | Partial | Bulk redirect jobs use tenant middleware; MySQL tenant lifecycle validation had mixed results, with focused rerun pending. |
| RT-03 | Partial | Product import controller/command call sites pass store hash and legacy identity; focused progress test fixture was corrected. |
| RT-04 | Partial | Redirect jobs use store hash and tenant resolution; dispatch-site test validation remains. |
| RT-05 | Partial | Importer tracks imported/skipped/failed row outcomes; endpoint requires a store-scoped UUID key. The MySQL progress test used an obsolete unscoped key and was corrected. |
| RT-06 | Partial | `PasswordResetSuccessMail` handles central users in current code; MySQL integration assertion remains to be rerun. |
| RT-07 | Verified in code | API root no longer performs tenant logo lookup; no tenant context is needed there. |
| RT-08 | Fixed | Importer brand/category caches are per instance, not static, so one job cannot reuse another store's IDs. |
| RT-09 | Reported fixed | The PDF says server storage ownership was fixed. This task did not inspect or alter production filesystem permissions. |
| Prior RT-10/11/14/18/19 claims | Needs source mapping | Earlier continuation notes say these fixes were made, but their exact finding text is not included in the supplied PDF; they were not remapped or independently validated. |

## This session’s focused changes

- Checkout and express checkout resolve shipping from server rates and ignore
  client shipping amounts. The express update endpoint no longer requires a
  client amount. Existing clients must send `method_id`/`methodId` and a
  destination; multi-destination requests need a method and destination per
  allocation.
- Stripe webhook claims now use a tenant-connection MySQL advisory lock to
  prevent concurrent handlers and permit a new handler to fence/recover an
  unprocessed claim after the prior connection exits. Database state guards
  remain in place.
- Active S3 writes use the trusted central store registry’s `legacy_store_id`.
  Cleanup skips legacy/foreign paths, checks remaining DB references, runs on
  the `imports` queue, and retries. S3 object migration and deletion are not
  performed.
- Tenant migration history copied from the legacy table strips a trailing
  `.php` from migration names; the original history table remains unchanged.
- `Product Code/SKU` aliases and import retry progress have focused tests.
- Abandoned-cart reminders no longer use a shared Vercel fallback; missing per-store storefront URLs are logged and skipped.

## Test status and blockers

The focused SQLite suite passed during final verification:

```text
php artisan test --compact tests/Feature/TenantMigrationHistoryTest.php tests/Feature/CheckoutShippingQuoteServiceTest.php tests/Feature/StoreScopedMediaTest.php tests/Feature/QueueConfigurationTest.php tests/Feature/ProductImportHeaderNormalizationTest.php tests/Feature/TenantShippingMigrationTest.php tests/Feature/ShippingZonesModuleTest.php
60 passed, 472 assertions
```

Selected MySQL 8.4 verification completed:

```text
Stripe checkout/webhook selection: 7 passed, 74 assertions
Tenant schema/runtime/provisioning selection: 3 passed, 106 assertions
```

An earlier full Stripe test-class run had failures before its test fixtures
were corrected. The selected rerun covers the affected checkout and webhook
paths; the full class and full suite were not rerun after the final edits.
No application migrations were run against production or any shared database.

Queue deployment requires an asynchronous backend and supervised workers for
`imports` and `default`; see [QUEUE-OPERATIONS.md](QUEUE-OPERATIONS.md).

## ECOMAPI hardening round: verification

- Default suite: `php artisan test` - 384 passed, 78 skipped (MySQL group), 0 failed.
- MySQL 8.4 (`php artisan test --group=mysql`, run once): 73 passed, 5 failed. Fixed and rerun individually, all pass:
  sanitizer kept the safe `error` key (2 checkout tests); draft-delete test now authenticates as the owner;
  CartShippingRateMethodIdTest updated for the required `method_id`, and `country` (ISO-2) is accepted when `countryCode` is absent.
- The full MySQL suite was not rerun after those three small fixes.
