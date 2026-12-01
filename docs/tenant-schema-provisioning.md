# Tenant Schema Provisioning

How a new store's tenant database gets its schema, the MySQL 8 foreign-key failure fixed on 2026-12-01, the final schema, and how to verify it.

## 1. Provisioning flow

`php artisan tenant:provision {store_id} --confirm`, or the registration flow in `AuthController`, calls `App\Services\TenantProvisioningService::provisionDatabase()`. That method runs these steps in order:

1. It claims the central `stores` row: `pending` becomes `provisioning`. It records the generated `tenant_<id>_<random>` database name and the `tn_<random>` MySQL user, with the password encrypted by `TenantCredentialCrypt`.
2. Through the `provisioner` connection, it creates the database (`utf8mb4_unicode_ci`) and the user, then grants the user privileges on that database only.
3. It points the `tenant` connection at the new database. `TenantSchemaInstaller::install()` then calls `TenantMigrationRunner::migrateCurrentTenant()`, which runs `migrate --database=tenant --path=database/migrations/tenant`. History is written to `tenant_migrations`; see `TenantMigrationHistory`.
4. Seeders run: `TenantRoleSeeder`, `PaymentMethodsSeeder($tenantStoreId)` and `PaymentMethodsCurrencyBackfillSeeder($tenantStoreId)`.
5. `TenantDataMigrator::migrateStoreData()` imports legacy rows. A new store has no `legacy_store_id`, so nothing is imported.
6. The store is set to `active`. If anything fails, the store becomes `provisioning_failed` and the database and user are kept for recovery.

The first tenant migration, `2026_10_20_000002_create_consolidated_tenant_schema.php`, builds the whole ecommerce schema from a structure-only SQL dump. Each statement is stored as a base64 blob and runs in file order:

1. `CREATE TABLE` for 59 tables. Columns only, no keys.
2. `ALTER TABLE … ADD PRIMARY KEY / ADD UNIQUE KEY / ADD KEY` for every table.
3. `ALTER TABLE … MODIFY id … AUTO_INCREMENT`.
4. `ALTER TABLE … ADD CONSTRAINT … FOREIGN KEY` for every foreign key.

A foreign key is valid only if the referenced table already has a primary or unique key on the referenced column. That holds only if step 4 runs after step 2.

## 2. The failure (MySQL 8.4)

```
2026_10_20_000002_create_consolidated_tenant_schema
SQLSTATE[HY000]: General error: 6125 Missing unique key for constraint
'carts_product_id_foreign' in referenced table 'products'
```

### Root cause

In step 2, the blocks for **`carts`**, **`checkout_form_data`** and **`reviews`** contained foreign-key constraints instead of the tables' primary key and indexes:

```sql
ALTER TABLE `carts`
  ADD CONSTRAINT `carts_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `carts_user_id_foreign`    FOREIGN KEY (`user_id`)    REFERENCES `users` (`id`)    ON DELETE CASCADE;
```

Step 2 runs alphabetically, so `carts` ran before `products` and `users` had their primary keys. MySQL 8.4 rejects that with error 6125, because `restrict_fk_on_non_standard_key` is on by default. MySQL 8.0 and MariaDB reject it with error 1822. `products.id` itself was defined correctly: same type (`bigint unsigned`), InnoDB, primary key added in step 2. It just did not exist yet when the constraint ran.

The same mistake caused three more defects that would have failed the migration right after the first:

| Defect | Effect on a fresh database |
| --- | --- |
| `carts`, `checkout_form_data`, `reviews` had **no primary key** | Step 3 `MODIFY id … AUTO_INCREMENT` fails: "there can be only one auto column and it must be defined as a key". |
| `carts_product_id_foreign` and `reviews_product_id_foreign` were declared **twice** (steps 2 and 4) | The second declaration fails as a duplicate constraint name (errno 121). |
| `carts_user_id_foreign`, `reviews_user_id_foreign`, `checkout_form_data_user_id_foreign` existed **only in step 2** | Moving them without re-adding them in step 4 would have silently dropped them. |
| `checkout_form_data` and `order_timelines` had no `ENGINE` clause, but take part in foreign keys | They depend on the server default being InnoDB. On another engine the foreign keys would not be enforced. |

The MySQL integration test base, `tests/Support/MysqlIntegrationTestCase.php`, had hidden this. It replayed the file statement by statement, skipped duplicates, and added the missing primary keys itself, under a "KNOWN DEFECT (not fixed here)" comment. Real provisioning has no such workaround.

A full audit of all 188 statements found no other table without a primary key, no other duplicate or early foreign key, and no foreign key to the central `stores` table.

## 3. The fix

Only `database/migrations/tenant/2026_10_20_000002_create_consolidated_tenant_schema.php` changed. The edit touches 7 statement blobs and adds 1. The decoded SQL diff contains only these changes:

| Step | Table | Before | After |
| --- | --- | --- | --- |
| 1 | `checkout_form_data`, `order_timelines` | `) ;` | `) ENGINE=InnoDB;` |
| 2 | `carts` | 2 × `ADD CONSTRAINT` | `ADD PRIMARY KEY (id)`, `KEY carts_user_id_foreign (user_id)`, `KEY carts_product_id_foreign (product_id)` |
| 2 | `checkout_form_data` | 1 × `ADD CONSTRAINT` | `ADD PRIMARY KEY (id)`, `KEY checkout_form_data_store_id_foreign (store_id)`, `KEY checkout_form_data_user_id_foreign (user_id)`, `KEY checkout_form_data_session_id_index (session_id)`: the indexes created by `2026_06_30_201813_create_checkout_form_data_table.php` |
| 2 | `reviews` | 2 × `ADD CONSTRAINT` | `ADD PRIMARY KEY (id)`, `KEY reviews_user_id_foreign (user_id)`, `KEY reviews_product_id_foreign (product_id)` |
| 4 | `carts` | `carts_product_id_foreign` | `carts_product_id_foreign` + `carts_user_id_foreign` |
| 4 | `checkout_form_data` | (none) | `checkout_form_data_user_id_foreign` (new statement after `categories`) |
| 4 | `reviews` | `reviews_product_id_foreign` | `reviews_product_id_foreign` + `reviews_user_id_foreign` |

Every foreign key keeps its original name, columns and `ON DELETE` rule. No foreign key was removed. `users`, `customers` and the authentication tables are unchanged.

## 4. Final tenant schema: keys

- Every base table has a primary key: the 59 consolidated tables plus every table created by later tenant migrations. `password_reset_tokens` uses `email` as its key. Every other table uses `id`, and those `id` columns are `bigint unsigned AUTO_INCREMENT`.
- Every foreign key runs after the primary key of both its own table and the referenced table exists.

Foreign keys in a fresh tenant (13):

| Constraint | Column | References | ON DELETE |
| --- | --- | --- | --- |
| `carts_product_id_foreign` | `carts.product_id` | `products.id` | CASCADE |
| `carts_user_id_foreign` | `carts.user_id` | `users.id` | CASCADE |
| `categories_parent_id_foreign` | `categories.parent_id` | `categories.id` | CASCADE |
| `checkout_form_data_user_id_foreign` | `checkout_form_data.user_id` | `users.id` | SET NULL |
| `coupon_usages_coupon_id_foreign` | `coupon_usages.coupon_id` | `coupon_code.id` | CASCADE |
| `customer_addresses_customer_id_foreign` | `customer_addresses.customer_id` | `customers.id` | CASCADE |
| `fedex_configurations_shipping_method_id_foreign` | `fedex_configurations.shipping_method_id` | `shipping_methods.id` | CASCADE |
| `fedex_quote_logs_fedex_configuration_id_foreign` | `fedex_quote_logs.fedex_configuration_id` | `fedex_configurations.id` | CASCADE |
| `order_timelines_order_id_foreign` | `order_timelines.order_id` | `orders.id` | CASCADE |
| `product_extra_product_id_foreign` | `product_extra.product_id` | `products.id` | CASCADE |
| `reviews_product_id_foreign` | `reviews.product_id` | `products.id` | CASCADE |
| `reviews_user_id_foreign` | `reviews.user_id` | `users.id` | CASCADE |
| `transactional_email_phrases_template_id_foreign` | `transactional_email_phrases.template_id` | `transactional_email_templates.id` | CASCADE (from `2026_10_23_000010`) |

Foreign keys to the central `stores` table are intentionally absent; the `store_id` columns and their indexes remain. The tenant schema keeps all of its unique keys, including `products_store_id_sku_unique`, `users_email_store_unique`, `coupon_code_store_code_unique`, `payments.stripe_session_id`, `personal_access_tokens_token_unique` and `url_settings_store_id_entity_type_unique`.

Five tables without foreign keys still have no `ENGINE` clause and use the server default, which is InnoDB on MySQL 8: `banners`, `cart_shipping_rates`, `saved_addresses`, `staff_logs`, `store_settings`. They were left unchanged.

## 5. Compatibility with existing tenants

- Existing tenants already have `2026_10_20_000002_create_consolidated_tenant_schema` in `tenant_migrations` (or legacy `migrations`), so Laravel never runs it again. The fix changes nothing in their databases. It only affects databases provisioned from now on.
- The edit adds no migration, so `tenant:migrate-all` has nothing new to apply.
- A store that failed provisioning with this error is `provisioning_failed`, with a partly built tenant database kept for recovery. DDL is not transactional, so tables created before the failure remain. Re-running the migration against that database fails with "table already exists". Recovery is an operational step that needs separate review: drop the retained database and user, reset the registry row to `pending` with `tenant_database = NULL`, then provision again.
- This fix does not check whether any existing tenant database lacks the `carts`, `checkout_form_data` or `reviews` primary keys or foreign keys, which could happen if it was built some other way. Adding them to live tenants would need a separate, reviewed migration.

## 6. Regression tests

| Test | Needs | Covers |
| --- | --- | --- |
| `tests/Unit/ConsolidatedTenantSchemaStructureTest.php` (8 tests) | nothing; runs in the normal suite | Every table has a primary key. carts, checkout_form_data and reviews have their primary key and indexes, with no foreign key in their index statement. `AUTO_INCREMENT` only after the primary key. **Every foreign key after the referenced primary key (the 6125 condition).** No duplicate foreign keys. The exact set of 12 foreign keys with their delete rules. InnoDB on tables in foreign keys. No foreign key to `stores`. |
| `tests/Feature/Mysql/TenantSchemaProvisioningTest.php` (`@group mysql`) | a disposable MySQL 8 server | A fresh tenant built by the real `TenantMigrationRunner`: every table has a primary key, all tables are InnoDB, exactly the 13 foreign keys, the key unique indexes, and every tenant migration recorded. Foreign keys enforced on carts, reviews and checkout_form_data: reject, cascade, set null. **The real `TenantProvisioningService::provisionDatabase()` run twice**: two independent active tenants, the same checks on each, an index-for-index match with the runner-built tenant, and seeders scoped to each store. Created `tenant_*` databases and `tn_*` users are dropped afterwards. |
| `tests/Support/MysqlIntegrationTestCase.php` | n/a | The statement-replay and test-only primary-key workaround was removed, so the MySQL tests now install the schema through the same runner as production. |

Without a database server, the unit test fails 6 of 8 on the old migration and passes 8 of 8 on the fixed one.

The CI workflow `.github/workflows/ci.yml` runs the tenant migrations on an empty `mysql:8.4` service and blocks deploys when they fail. That step was the one reporting error 6125.

### Running the MySQL 8 verification

Use a disposable MySQL 8 server only. The tests drop and recreate `nts_test_*` databases, and create and drop `tenant_*` databases and `tn_*` users.

```bash
docker run -d --name nts-mysql8 -e MYSQL_ROOT_PASSWORD=test -p 127.0.0.1:33384:3306 mysql:8.4
NTS_MYSQL_TEST_PORT=33384 NTS_MYSQL_TEST_PASSWORD=test php artisan test --group=mysql
```

## 7. Verification status (2026-12-01)

| Check | Status |
| --- | --- |
| Decoded SQL diff contains only the changes in section 3 | Done |
| Static schema audit: primary keys, foreign key order, duplicates | Done, passes |
| `ConsolidatedTenantSchemaStructureTest` | 8/8 pass. The old migration fails 6/8. |
| Full `php artisan test` | 196 passed, 21 skipped (MySQL group, no server configured). 1 failed: `ExampleTest`, which needs a central DB on the default connection; unrelated to this change. |
| **Fresh tenant migrations on MySQL 8, both provisioned tenants, seeders** | **NOT DONE.** No MySQL 8 server was available locally (XAMPP ships MariaDB 10.4, no Docker). Starting a downloaded MySQL 8.4.6 server was blocked by the permission settings in the session. Run the commands in section 6 or the CI workflow to complete it. |
