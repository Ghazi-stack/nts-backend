# Order notifications: frontend integration

Settings › Order notifications, as in BigCommerce. Routes are under `/api/dashboard/order-notifications`, need the `manage_order_settings` permission and the `X-Store-Hash` header, and use camelCase keys.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/settings` | The store's settings, or `data: null` when never saved |
| POST | `/settings` | Create or update the settings |
| POST | `/test-notification` | Send a test email to the saved address(es) |

### POST `/settings`

```json
{
  "emailEnabled": true,
  "emailAddress": "orders@shop.com, owner@shop.com",
  "notifyOnStatuses": ["Shipped", "Completed"]
}
```

- `emailEnabled`: the "Email Message" notification method. Defaults to `true` when it is not sent, as before.
- `emailAddress`: required only while `emailEnabled` is true. As in BigCommerce it may hold several addresses separated by commas, and every one must be valid (otherwise 422). It is saved trimmed, without duplicates (`a@x.com,b@y.com`). When `emailEnabled` is false and the field is blank, the saved address is kept, so turning the method on again still shows it.
- `notifyOnStatuses`: the order statuses that email the customer ("Email customers when").

Returns 201 on first save, 200 on update, 422 with `errors` on invalid input.

## What the settings do

- **Email Message on:** when a customer places an order, the new-order email goes to every address in `emailAddress`.
- **Email customers when:** when an order's status changes to a checked status, the customer is emailed. The admin copy goes to the store's Administrator's Email.
- A store that never saved these settings keeps its earlier behaviour (a fixed list of statuses on the dashboard status update).
