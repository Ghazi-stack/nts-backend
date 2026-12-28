# Database architecture and domain map

## Connections and ownership

| Connection | Purpose in code | Typical data |
|---|---|---|
| `central` | Platform identity and store registry; explicit in `Store`, `CentralUser`, `Role`, `Permission`, and registry services | platform users, stores/registry, store memberships, roles/permissions, plans/subscriptions, staff Sanctum tokens, staff password resets, failed jobs |
| `tenant` | Runtime store-specific application database; database name and credentials are set per request | tenant users and roles, customer profiles, tenant Sanctum tokens/reset tokens, carts, orders, payments, shipping, settings, jobs, staff logs |
| `provisioner` | Administrative MySQL connection used to create tenant databases and DB users | DDL only |
| `mysql` (default legacy) | Existing/legacy source database and default connection outside tenant-scoped middleware | legacy application data used by `TenantDataMigrator` |

Connection names do not imply IDs are interchangeable. Central registry ID and legacy tenant `store_id` are explicitly bridged through `legacy_store_id`; onboarding code uses both in different contexts. Review every relation/query where IDs cross connections.

## Migration layout

- `database/migrations/central`: platform account, plan/subscription, two-factor/staff auth and central permission/membership schema.
- `database/migrations/tenant`: consolidated tenant schema plus incremental tenant-specific settings/payment/shipping/order updates. `TenantSchemaInstaller` invokes Artisan migrate against this path and connection.
- `database/migrations` root: historical/default schema plus legacy store conversion and later central registry changes. It is not equivalent to a clean tenant installation.
- `database/seeders`: permission, tenant role, shipping, payment method/currency, and transactional email template defaults.

For production execution use the isolated commands documented in [MIGRATION-DEPLOYMENT.md](MIGRATION-DEPLOYMENT.md). Central migration history is `central.migrations`; tenant migration history is `tenant.tenant_migrations`, with legacy tenant `migrations` records copied and retained. The raw generic `migrate` and destructive reset/rollback commands are blocked by the CLI kernel. Tenant schemas retain their existing `users`, `customers`, `roles`, tenant `personal_access_tokens`, and `password_reset_tokens` tables and relationships. Central and tenant copies of similarly named tables serve separate authentication contexts; see [AUTHENTICATION.md](AUTHENTICATION.md).

The tenant installer verifies the live target database before and after migration. The provisioning pipeline seeds tenant defaults then selectively copies legacy rows. `TenantDataMigrator` selects rows with the legacy store ID, expands related rows through conventional `*_id` links, intersects source/target columns, batches inserts, disables FK checks during copy, excludes platform tables, and stops if selected target tables already contain rows. It also deduplicates nonempty product SKUs. This is a custom import, not a general-purpose migration framework.

## Tenant domain tables (representative)

- Catalog/content: `products`, `categories`, `category_product`, `brands`, `product_images`, `product_identifiers`, `product_contents`, `product_seo`, `product_extra`, `product_filters`, `web_pages`, `blog_posts`, `banners`, `carousels`, `logos`, `redirects`.
- Customer/storefront: `users`, `customers`, `roles`, tenant `personal_access_tokens`, tenant `password_reset_tokens`, `customer_addresses`, `saved_addresses`, `carts`, `cart_shipping_rates`, `wishlists`, `reviews`, `visitor_sessions`, `customer_messages`, `newsletters`.
- Sales: `orders`, `order_items`, `payments`, `order_calculations`, `order_cart_item_products`, `coupon_code`, `coupon_usages`, `promotions`, `manual_discounts`, `return_requests`, `shipments`, `order_notes`, `order_timelines`, checkout form data.
- Operations/configuration: `store_settings`, `url_settings`, `localization_settings`, `inventory_settings`, order/return/comment/promotion settings, payment methods/providers/webhook endpoints, shipping zones/methods/FedEx configuration and quote logs, email templates/phrases, scripts, logs.

This list is based on migrations and model files, not a guarantee that every listed table has complete CRUD or production use. No dedicated product variant model/table appeared in the inspected model inventory. Inventory is represented through product fields/settings; there is no evident stock movement ledger.

## Model connection behavior

Most tenant models rely on Laravel's default connection rather than declaring `$connection = 'tenant'`; correctness therefore depends on request middleware changing the default connection before model access. `Store`, `CentralUser`, `Role`, `Permission`, and dashboard `PersonalAccessToken` records use central. `User` retains its request-aware tenant connection behavior, while `Customer` and commerce models use tenant storage. The custom `PersonalAccessToken::findToken` dispatches dashboard paths to central token storage and storefront paths to the tenant `personal_access_tokens` table, requiring resolved tenant context for storefront tokens. Console jobs and non-HTTP code must explicitly resolve/configure the tenant before using tenant models.

## Schema and operations risks

- Root, central and tenant migration directories represent different deployment histories; applying the wrong path/connection could create or mutate the wrong schema.
- Root migration filenames include duplicate-looking table creation and malformed-looking extensions (for example `*.php.php`); inspect migration status and Laravel discovery behavior before changing deployment processes.
- `TenantDataMigrator` heuristically infers relationships from conventional `*_id` names and shared schema columns. Verify copied table counts and relationships for each legacy dataset; nonconventional relationships may be omitted or unrelated global rows may be copied when referenced.
- Cross-database onboarding is not atomic. Partial DDL/import can remain when a later step fails, although a store is only marked active after successful completion.
- Historical `store_id` values, registry IDs, user IDs and product/order IDs must not be assumed equal across central and tenant databases.
- Tenant commerce tables use their existing foreign keys and `user_id`/`customer_id` relationships. Do not merge these identity namespaces or assume tenant and central IDs are interchangeable.
- Queue failure storage remains selected by `QUEUE_FAILED_DRIVER` and `DB_CONNECTION` through `config/queue.php`; the central schema now owns `failed_jobs`, but production routing must be verified against deployed environment values before changing it so existing failed-job records remain accessible. `jobs` is central-owned too (`database/migrations/central/2026_12_11_000001_create_jobs_table.php`); the `database` queue uses `QUEUE_DB_CONNECTION` (default `central`).
