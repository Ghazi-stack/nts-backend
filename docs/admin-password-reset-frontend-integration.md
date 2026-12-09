# Admin (dashboard) password reset: store context

The same central user (email) can belong to several stores. A password reset
is therefore always for **one store**: the email is branded for that store,
the reset link carries that store, and the token works only through that
store's reset flow. The store is never inferred from the email address.

Users, memberships (`store_user`) and reset tokens stay in `platform_central`.

## 1. Forgot password

`POST /api/admin/forgot-password`

Name the requesting store in either of these ways. If both are sent, they
must name the same store:

| Where | Key |
|---|---|
| Header | `X-Store-Hash` |
| Body | `storeHash` |

```json
{ "email": "admin@example.com", "storeHash": "store-abc123def456" }
```

Response (unchanged, always the same, to prevent user enumeration):

```json
{ "status": true, "message": "If an account exists for this email, a password reset link has been sent." }
```

- Store named, user owns it or is an active member: email branded for that
  store (sender name, store name, store URL), token bound to that store.
- Store named but unknown, inactive, or the user is not a member (or is an
  inactive member): the same generic response, **no email, no token change**.
- No store named: the email is branded with the user's own store, **for
  branding only**: the first active store they own, else the first active
  store they belong to ("Our Store" when they have none). The token is bound
  to no store and the link carries no `storeHash`, so it works only through a
  reset that also names no store.

### Frontend dependency

Before login the dashboard does not know the store hash: `/api/auth/login`
returns the user's stores only after login. To send branded, store-scoped
reset emails, the forgot-password page must get the store from somewhere the
user came from, for example a store-specific link to the dashboard such as
`https://dashboard.example.com/forgot-password?storeHash=store-abc123def456`
(from the store's storefront, an earlier reset email, or a store-specific
login URL). Without it, the email is branded with the user's own store (see
above), but the token is not store-scoped: the backend never guesses a store
for the token.

The store is read only from `X-Store-Hash` or `storeHash`. A snake_case
`store_hash` field is not read: such a request names no store.

## 2. Reset link

```
{DASHBOARD_URL}/forgot-password?token=TOKEN&email=EMAIL&storeHash=STORE_HASH
```

`storeHash` is present only when the request named a store. All parameters
are URL-encoded (`first+last@example.com` → `first%2Blast%40example.com`).

The same link (same page, store-bound token, `storeHash`) is in the **Store
Access** email sent when a store owner adds a staff user, or gives an existing
user access to a store: it is for the store access was granted to.

`DASHBOARD_URL` is `config('app.dashboard_url')`. The dashboard is shared by
all stores; there is no per-store dashboard URL in the central `stores`
table, so the store is carried by `storeHash`.

The store link in the email (`storePath`, the logo/name link) is the store's
central `stores.base_url`. A value saved without a scheme (`store.com`) is
sent as `https://store.com`. A store with no `base_url` gets no link (`#`);
another store's URL is never used.

## 3. Reset password

`POST /api/admin/reset-password`

Read `storeHash` from the link and send it back, either as the
`X-Store-Hash` header or in the body as `storeHash`:

```json
{
  "email": "admin@example.com",
  "token": "TOKEN",
  "storeHash": "store-abc123def456",
  "password": "new-password",
  "password_confirmation": "new-password"
}
```

Responses are unchanged:

| Status | message |
|---|---|
| 200 | `Password reset successfully.` |
| 400 | `Invalid reset request.` (no token for the email) |
| 400 | `Invalid or expired token.` (wrong token, token for another store, store mismatch, or no longer a member) |
| 400 | `Reset link has expired.` (older than 60 minutes) |

A token issued for one store is rejected through any other store, and through
a reset that names no store. The confirmation email is branded for the store
the reset went through (unbranded when none).

## Compatibility

- Links sent before this change (no `storeHash`, token not bound to a store)
  still work through a reset that names no store, until they expire (60
  minutes). They are rejected through a store's flow.
- A user has one active reset token: a newer request (through any store)
  replaces the previous token, so only the latest link works.
