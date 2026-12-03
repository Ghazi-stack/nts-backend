# CLAUDE.md

Read `AGENTS.md` first. It holds the project's master instructions: architecture, tenant isolation, safe workflow and compatibility rules. This file adds permanent rules on top of it. Where the two overlap, follow both.

## Naming Convention Rules

These rules are mandatory. They apply to all future development, whenever you create or modify any method, function, controller, service, or API integration, not only to the task that introduced them.

1. All newly created PHP methods and functions must use camelCase.
2. All new variables and function parameters must use camelCase.
3. All API request keys must use camelCase.
4. All API response keys must use camelCase.
5. All new JSON payload properties must use camelCase.
6. All new shipping-related properties, parameters and data structures must use camelCase.
7. Never introduce new snake_case naming in application-level code or API contracts.
8. Database table names, database column names, SQL references, and existing database operations must keep their current naming conventions. Do not rename columns or tables to match these rules.
9. When mapping between API data and database fields, use explicit transformations. Never change the database schema to do it.
10. Follow these rules whenever you create or modify any method, function, controller, service, or API integration.

### How to apply them

- **API boundary mapping.** Use `App\Support\ApiCase`:
  - `ApiCase::camelInput($request->all())` converts legacy snake_case request keys to camelCase before validation.
  - Validate the camelCase keys, so validation errors are keyed in camelCase.
  - `ApiCase::toColumns($validated, $map)` maps camelCase fields to snake_case columns. `$map` is an explicit `camelCase => column` list.
  - `ApiCase::toCamel($modelOrArray)` converts response keys to camelCase at any depth. It changes only lowercase snake_case keys; codes such as `FEDEX_GROUND` are kept.
  - The Shipping controllers in `app/Http/Controllers/api/FedEx/` are the reference implementation.
- **Database code stays snake_case.** Eloquent `$fillable` and `$casts`, `where()`/`orderBy()` column names, migrations and raw SQL keep the existing column names.
- **Enum values are data, not keys.** Stored values such as `flat_rate`, `per_order` and `rest_of_world` must not be renamed. Renaming them would change stored data.
- **Internal service contracts.** When a service's array shape is shared with other modules (for example `ShippingRateService` output, which `OrderController` reads), keep that shape. Convert keys at the HTTP boundary instead.
- **Existing API contracts.** Changing keys that clients already use is an API contract change (`AGENTS.md` §12–13). Do it only with explicit approval, keep accepting the old request keys where possible, and document the change in the module's `docs/*-frontend-integration.md`.
