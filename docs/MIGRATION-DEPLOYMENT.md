# Central and tenant migration deployment

This repository has separate central and tenant schema histories. Do not use a raw Laravel migration command to deploy application migrations.

## Database ownership

The `central` connection points to the platform registry database (production name: `platform_central`). The central migration path is `database/migrations/central`; it owns the platform copies of:

`failed_jobs`, `migrations`, `password_reset_tokens`, `permissions`, `personal_access_tokens`, `plans`, `roles`, `store_subscriptions`, `store_user`, `stores`, `user_permissions`, and `users`.

The `tenant` connection is dynamically configured for one store. Its migration path is `database/migrations/tenant`; ecommerce data, tenant settings, and existing tenant authentication tables belong there. Tenant migration history is kept in `tenant_migrations` in each tenant database. On existing databases, the runner copies unseen rows from the old tenant `migrations` table into `tenant_migrations` and leaves the original table and rows intact.

Tenant schemas include tenant `users`, `customers`, `roles`, `personal_access_tokens`, and `password_reset_tokens` tables alongside commerce data. These are separate database-local copies from central platform authentication tables. The existing `users.customer_id` relationship and tenant commerce foreign keys are preserved. No authentication data is copied between `users` and `customers` by this architecture correction.

`database/migrations` at the repository root is a historical mixed path. Some root migrations explicitly target `central`, while others use the selected/default connection. The generic `migrate` command is guarded and rejects the root path so that this mixed history cannot be applied accidentally.

## Supported commands

| Command | Target | Behavior |
| --- | --- | --- |
| `php artisan app:migrate-central` | Central only | Runs `database/migrations/central` on `central`, with migration history in central `migrations`. Prompts before running in production. |
| `php artisan app:migrate-central --force` | Central only | Same scope, skips Laravel's production confirmation prompt. Use only in an approved deployment job. |
| `php artisan app:migrate-all-tenants` | All active tenants | Reads active central store registry rows, resolves each tenant connection, migrates the tenant path, and disconnects after every store. |
| `php artisan app:migrate-all-tenants --tenant=<central-store-id>` | One active tenant | Same flow restricted to a central registry store ID. Inactive stores are skipped. |
| `php artisan tenant:provision <central-store-id> --confirm` | One new tenant | Creates the tenant DB/user through the existing provisioner, installs tenant migrations, seeds tenant defaults, imports legacy data if applicable, and activates after success. The command also prompts for confirmation. |
| `php artisan tenant:provision <central-store-id> --dry-run` | Read/preview | Previews the existing legacy data import; it does not provision or migrate. |
| `php artisan currencies:ensure-default-usd [--tenant=<central-store-id>]` | All stores (or one) | Gives each active store whose tenant `currencies` table has no currency for its store ID (`stores.legacy_store_id`) the default USD currency. Stores with any currency are unchanged; inactive or unprovisioned stores are skipped; a failing store does not stop the others. Safe to rerun. |

Raw `php artisan migrate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `migrate:install`, and `db:wipe` are blocked by the application CLI kernel. Do not bypass the application commands by invoking vendor migration internals or manually setting safety flags.

## Deployment sequence for existing installations

1. Back up central and tenant databases and review deployed migration status. Confirm the runtime `central` connection points to `platform_central` and each resolved `tenant` connection points to its registered tenant database.
2. Deploy the code and run `php artisan app:migrate-central` once. Review the printed database name and migration output before confirming. The command has no tenant migration path.
3. Run `php artisan app:migrate-all-tenants --tenant=<central-store-id>` on a canary active store and verify the tenant schema/history. Then run `php artisan app:migrate-all-tenants` for the remaining active stores.
4. Check failures and rerun only failed tenant IDs with `--tenant`. Central and each tenant are independent migration units; this is not one cross-database transaction.
   `app:migrate-all-tenants` also ensures the default USD currency for each migrated store (one existence check; existing currencies are never changed). A currency failure is reported as a warning and does not fail the migration: rerun `php artisan currencies:ensure-default-usd --tenant=<central-store-id>` for that store.
5. Run the Stripe currency backfill separately only after reviewing its dry-run report. Neither central nor tenant migrations invoke the backfill or update existing Stripe credentials/account connections.

Do not run `tenant:provision` for an existing active store. It is for a pending store that has no tenant database.

## History, reruns, and recovery

Central migrations use the standard `migrations` table on `central`. Each tenant uses `tenant_migrations`. For an existing tenant that has a `migrations` table, migration records are copied if absent; no history row or old table is deleted. Re-running migration commands is safe under Laravel's migration repository because already-recorded files are skipped. A failed tenant remains eligible for an operator retry; successful stores are not rolled back when a different store fails.

The tenant history bootstrap checks that a MySQL tenant target does not resolve to the central database by matching database name, host, and port. Provisioning and the all-tenant command also use the established tenant connection resolver and purge/disconnect the tenant connection between stores.

## Existing misplaced tables

Do not automatically drop or move tables found in the wrong database. First inventory table contents, migration records, foreign keys, grants, and application reads. Preserve backups and prepare a separately reviewed copy/verification/rollback plan. The current schema may contain tenant-context tables with the same names as central tables; classify them by their data and consumers, not by table name alone. Existing tenant `failed_jobs` tables are retained; the revised consolidated schema no longer creates that table for newly provisioned tenants.

## Stripe currency migration order

`2026_11_30_000002_create_central_stripe_currency_accounts_table.php` is under the central path and references central `stores.id`. `2026_11_30_000003_create_store_stripe_currency_connections_table.php` is under the tenant path and adds tenant payment account snapshots. Run the central command first, then the tenant command(s). These migrations do not modify legacy USD credentials. The separate `stripe:backfill-currency-connections` command is the only backfill operation; inspect its dry run before any write run.

The central and tenant databases cannot share an atomic DDL transaction. If deployment fails partway, keep already-applied migration records and data, fix the underlying issue, and retry the affected scope. Do not use a destructive rollback/reset as recovery.

## Authentication rollout notes

1. Run the central migration command before application code that uses central user roles, staff tokens, and reset storage.
2. This authentication correction adds no migration or data backfill. It preserves the existing tenant `users`, `customers`, `roles`, `personal_access_tokens`, `password_reset_tokens`, relationships, and commerce foreign keys.
3. Verify central login/token lookup and tenant customer login/token lookup on a canary using the existing request routes. Cart, checkout, quote, order, and customer-address records continue using their existing tenant `User` and `Customer` relationships.
4. `config/queue.php` currently selects failed-job storage through `DB_CONNECTION` (default `mysql`), whereas the central migration creates central `failed_jobs`. Confirm the deployed connection and existing failed-job location before changing routing. Do not switch it to central until old failed-job records have an approved preservation/access plan. `jobs` stays on the currently configured queue connection and is not moved by these migrations.

No authentication migration copies records between tenant `users` and `customers`. Central and tenant authentication use separate database connections and existing token tables; the central/tenant Stripe migrations remain unrelated.

## Default USD currency

Every store gets one default currency in its tenant `currencies` table:

| Column | Value |
| --- | --- |
| `store_id` | The store's `stores.legacy_store_id` (never `stores.id`) |
| `code` / `name` / `symbol` | `USD` / `US Dollars` / `$` (left) |
| `decimal_token` / `thousands_token` / `decimal_places` | `.` / `,` / `2` |
| `exchange_rate` / `rate_source` / `rate_updated_at` | `1.000000` / `manual` / time of creation |
| `is_default` / `is_transactional` / `auto_update` / `enabled` | `1` / `1` / `0` / `1` |
| `default_for_countries` | `["US"]` |

- **New stores:** `tenant:provision` creates it after the tenant schema and the legacy data import (the importer refuses non-empty tables; a store whose legacy data has currencies keeps them). The store is not activated if it cannot be created.
- **Existing stores:** created by `app:migrate-all-tenants` during the normal deployment, or on demand:

```
php artisan currencies:ensure-default-usd
php artisan currencies:ensure-default-usd --tenant=<central-store-id>
```

A store that already has any currency (enabled or not) is never changed. Reruns and concurrent runs never add a second USD row (`unique(store_id, code)`). No scheduled job is needed.
