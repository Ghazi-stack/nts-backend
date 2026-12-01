# Central and tenant authentication contexts

## Existing identities and ownership

| Context | Model | Storage |
| --- | --- | --- |
| Platform users, store owners, and staff | `CentralUser` | Central `users`, `personal_access_tokens`, `password_reset_tokens`, `roles`, `permissions`, `store_user`, and `user_permissions` |
| Storefront login identity | `User` | Tenant `users`, tenant `personal_access_tokens`, and tenant `password_reset_tokens` |
| Customer profile | `Customer` | Tenant `customers`, linked through the existing `users.customer_id` / `Customer::user()` relationship |

Central and tenant databases intentionally contain some tables with the same names. The request context determines which connection is used. `CentralUser` and platform access-control models explicitly use `central`. `User` retains its existing request-aware connection behavior and uses `tenant` when the tenant middleware has resolved a store. `Customer` remains an Eloquent domain model, not a Sanctum principal.

## Request routing

- `/api/user/login` authenticates the central platform user and issues a central token.
- `/api/customer-login` resolves `X-Store-Hash`, connects that tenant, and authenticates a tenant `User` with the customer role. The user profile remains the linked `Customer` record.
- Customer registration, login-as-customer, password reset, magic links, and customer profile resources retain the existing tenant `User` identity and `User`–`Customer` relationship.
- Dashboard registration and authorization use `CentralUser`, central membership/permission tables, and central tokens.
- `PersonalAccessToken::findToken` resolves `/api/dashboard/*` against central token storage and `/api/web/*` plus `/api/user/logout` against the resolved tenant token storage. Storefront token lookup fails closed without tenant context.
- Central password resets use the central broker. Tenant user password resets use the existing tenant `users` provider and `password_reset_tokens` table after tenant resolution.

## Schema preservation

Tenant `users`, `customers`, `roles`, `personal_access_tokens`, and `password_reset_tokens` remain part of the tenant schema where they existed. Existing `users.customer_id`, commerce foreign keys, primary keys, indexes, carts, orders, quotes, and address relationships are preserved. The central schema separately retains its platform users and access-control tables.

No customer token table, customer reset-token table, legacy user-ID mapping, or customer-auth credential copy is used. Tenant provisioning continues to create the tenant role defaults. This implementation does not move customer records or credentials between tenant tables.

## Isolation boundaries

Tenant user IDs and central user IDs are database-local and must not be compared as if globally unique. Dashboard authorization checks central stores and memberships. Storefront requests connect the tenant before user, customer, cart, order, quote, or address access. Use the existing guarded central and tenant migration commands; do not apply a migration path to the wrong connection. See [MIGRATION-DEPLOYMENT.md](MIGRATION-DEPLOYMENT.md).
