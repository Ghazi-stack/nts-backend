# Social media links: frontend integration

Storefront > Social media links, modelled on BigCommerce
(`/manage/storefront-manager/social`).

## How it works

- There are 9 fixed networks, in this catalog order: `twitter`, `facebook`,
  `pinterest`, `youtube`, `instagram`, `linkedin`, `tumblr`, `stumbleupon`, `rss`.
- Each network has a `url` and a `position`.
  - `position` 1..6 means the icon is **live on the storefront** (BigCommerce's
    "Live on your storefront" area, "Maximum 6 icons").
  - `position: null` means it only sits under **Available networks**.
- At most 6 links can be live. A live link must have a URL.
- Live positions are renumbered 1..n on save, so the frontend may send any
  increasing numbers (for example the index of each icon after a drag and drop).
  If two live links share a position, catalog order decides.
- URLs must be full `http://` or `https://` links (max 2048 characters).
  Surrounding spaces are trimmed. An empty string or `null` clears the URL.

## Dashboard

Headers and auth are the same as the other dashboard storefront endpoints
(Logo, Carousel). Permission: `store_design`. Saves are recorded in the
staff action log as "Social media links".

### GET `/api/dashboard/social-media-links`

```json
{
  "status": true,
  "message": "Social media links retrieved successfully",
  "data": {
    "maxLiveLinks": 6,
    "links": [
      { "network": "facebook",  "name": "Facebook",  "url": "https://facebook.com/shop",  "position": 1,    "isLive": true },
      { "network": "instagram", "name": "Instagram", "url": "https://instagram.com/shop", "position": 2,    "isLive": true },
      { "network": "twitter",   "name": "Twitter",   "url": null,                         "position": null, "isLive": false }
    ]
  }
}
```

`links` always has all 9 networks: live links first (by position), then the
rest in catalog order.

### PUT `/api/dashboard/social-media-links`

```json
{
  "links": [
    { "network": "facebook",  "url": "https://facebook.com/shop",  "position": 1 },
    { "network": "instagram", "url": "https://instagram.com/shop", "position": 2 },
    { "network": "youtube",   "url": "https://youtube.com/@shop",  "position": null }
  ]
}
```

| Field | Rules |
|---|---|
| `links` | required, array, 1 to 9 items |
| `links.*.network` | required, one of the 9 keys, no duplicates |
| `links.*.url` | optional; `null`/`""` clears it; otherwise an http(s) URL |
| `links.*.position` | optional; `null` = not live; otherwise an integer 1..6 |

- Only the networks you send change. Omitted networks keep their saved URL and
  position. Inside a link, an omitted `url` or `position` key also keeps its
  saved value. The simplest client sends all 9 networks on every save, as the
  BigCommerce form does.
- The response is the same as GET, with the saved state.

Errors (`422`):

```json
{
  "status": false,
  "message": "Validation failed",
  "errors": {
    "links.1.url": ["Enter a full link starting with http:// or https://."],
    "links": ["At most 6 social media links can be live on the storefront."]
  }
}
```

Other messages: `Unknown social network.`, `"<Network> is live on the
storefront, so it needs a URL."` (keyed `links.N.url` for a submitted network,
`links` otherwise).

## Storefront

### GET `/api/web/social-media-links`

Store resolution is the same as the other `/api/web` endpoints. Returns only
live links that have a URL, in display order:

```json
{
  "status": true,
  "message": "Social media links retrieved successfully",
  "data": [
    { "network": "facebook",  "name": "Facebook",  "url": "https://facebook.com/shop",  "position": 1 },
    { "network": "instagram", "name": "Instagram", "url": "https://instagram.com/shop", "position": 2 }
  ]
}
```

Use `network` to choose the icon. `data` is `[]` when nothing is live.

## Database

Tenant table `social_media_links` (`store_id`, `network`, `url`, `position`),
unique on (`store_id`, `network`). Migration:
`database/migrations/tenant/2026_12_10_000002_create_social_media_links_table.php`.
Run tenant migrations for existing stores before using the endpoints.
