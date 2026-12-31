# Storefront issues: API guide

These are the API notes for the 53 points in the "Storefront issues" sheet, written for whoever is working on the storefront and the dashboard. For each point you'll find which endpoint to call, where it goes, and a sample request and response. Some points don't need an API at all, and those are in a table at the end.

## Before you start

Every request needs the `X-Store-Hash` header. Dashboard calls also need `Authorization: Bearer <admin token>`, and calls made for a customer need that customer's token.

New request and response keys are all in camelCase. The samples below are cut short to keep them readable, so you will see more fields in the real responses.

None of the backend changes are live until we deploy. For wish lists, the migration `2026_12_26_000002_create_customer_wishlists_tables` also has to run on every store.

## STF-001: Product URLs and redirects

A product's current URL is never redirected now. If someone opens an old URL they land on the current one, no matter how many times it has changed since.

### `GET /api/web/check-redirect`

**Where to bind:** Call this in `src/middleware.ts` (it goes through `lib/api/redirect.ts`) before the page renders.

Request:

```http
GET /api/web/check-redirect?path=/intel-bxg4001-desktop-processor-pentium-g640-280ghz-500gts-dmi-3mb-l3-cache-socket-fclga1155/
```

Response:

```json
200  send a 301 to "redirect"
{
  "redirect": "/intel-bxg4001-desktop-processor-pentium-g640-2-80ghz-5-00gt-s-dmi-3mb-l3-cache-socket-fclga1155",
  "entity_type": "product"
}

200  live URL, or nothing to redirect: render the page
{ "redirect": null }
```

### `GET /api/web/products/get-product-by-url/{path}`

**Where to bind:** This is the product page itself, `(store)/[slug]/page.tsx`. You can pass the product URL or the SKU, and upper or lower case doesn't matter.

Request:

```http
GET /api/web/products/get-product-by-url/BXG507
```

Response:

```json
200  (main fields)
{
  "status": true,
  "data": {
    "id": 95437,
    "sku": "BXG507",
    "productUrl": "/bxg507-desktop-processor-pentium-g640-2-80ghz-5-00gt-s-dmi-3mb-l3-cache-socket-fclga1155"
  }
}
```

Please use `redirect` exactly as it comes back. The odd nested URL in the QA report came from joining it to the current path.

## STF-002, STF-004: New web pages open on the storefront

New pages were being saved as hidden because the form never sends `isPageVisible`, so they gave a 404 on the storefront. The backend now treats a new page as visible unless you say otherwise, which is what BigCommerce does.

### `POST /api/dashboard/webpages/create-page`

**Where to bind:** The Save button on Storefront > Web Pages > Create a Web Page.

Request:

```json
{
  "pageName": "QA Test Page",
  "pageType": "1",
  "pageContent": "<p>Hello</p>",
  "showInNavigation": true,
  "restrictToCustomersOnly": false
}
```

Response:

```json
201
{
  "status": true,
  "message": "Web page created successfully",
  "data": {
    "id": 40,
    "pageName": "QA Test Page",
    "pageUrl": "/qa-test-page/",
    "slugWithUrl": "/qa-test-page/",
    "pageContent": "<p>Hello</p>",
    "isPageVisible": true
  }
}

422
{
  "status": false,
  "message": "The page name has already been taken.",
  "errors": { "pageName": ["The page name has already been taken."] }
}
```

### `GET /api/web/webpages/page-by-url`

**Where to bind:** The storefront's catch-all page, `(store)/[slug]/page.tsx`. At the moment it loads 100 pages and looks for a matching URL in the browser. This call fetches the one page you need, and it also handles pages that are only for signed-in customers.

Request:

```http
GET /api/web/webpages/page-by-url?url=/about-us/
X-Store-Hash: store-xxxxxxxxxxxx
Authorization: Bearer <customer token>   (only when signed in)
```

Response:

```json
200
{
  "status": true,
  "message": "Web page retrieved successfully",
  "requiresLogin": false,
  "data": {
    "id": 29,
    "pageName": "About Us",
    "pageUrl": "/about-us/",
    "slugWithUrl": "/about-us/",
    "pageTitle": null,
    "pageContent": "<p>...</p>",
    "rawHtml": null,
    "metaDescription": null,
    "restrictToCustomersOnly": false,
    "showInNavigation": true,
    "isPageVisible": true
  }
}

404  hidden or unknown page
{ "status": false, "message": "Web page not found" }

403  "Restrict to customers only" page opened by a guest
{
  "status": false,
  "message": "Please sign in to view this page.",
  "requiresLogin": true,
  "data": { "pageName": "Dealers", "pageUrl": "/dealers/" }
}
```

You only need to send `isPageVisible: false` when the page should start out hidden. Pages that were created before this fix are still hidden, so someone has to switch them on from the list (see STF-006).

## STF-006: Web page visibility switch

In BigCommerce the visibility tick is in the page list and not in the form, so we kept it there too. The dashboard list already uses this call and it worked when we tried it in the browser. There is nothing left to build here.

### `PUT /api/dashboard/webpages/update-navigation/{id}`

**Where to bind:** The Visible column in the Web Pages list. Send only the switch that was changed.

Request:

```http
PUT /api/dashboard/webpages/update-navigation/39
{ "isPageVisible": true }
```

Response:

```json
200
{
  "status": true,
  "message": "Navigation visibility updated successfully",
  "data": { "id": 39, "pageName": "Hello", "isPageVisible": true, "showInNavigation": false }
}
```

`showInNavigation` can be changed with the same call.

## STF-007: Product structured data (JSON-LD)

The product response now includes two JSON-LD objects that are ready to print. The price follows the store currency and its decimals, and `aggregateRating` is left out if the product has no reviews, since Google complains about empty ratings.

### `GET /api/web/products/get-product-by-url/{path}`

**Where to bind:** In `(store)/[slug]/page.tsx`, print `schema` and `breadcrumbSchema` as two separate `application/ld+json` scripts. They can go in as they are, no need to add or rename anything. The page prints `schema` today but not `breadcrumbSchema`.

Request:

```http
GET /api/web/products/get-product-by-url/BXG507
```

Response:

```json
200  (the two objects)
{
  "data": {
    "schema": {
      "@context": "https://schema.org/",
      "@type": "Product",
      "name": "BXG507 Desktop Processor",
      "sku": "BXG507",
      "url": "https://www.example.com/bxg507-desktop-processor",
      "offers": {
        "@type": "Offer",
        "priceCurrency": "USD",
        "price": "79.65",
        "availability": "https://schema.org/InStock",
        "url": "https://www.example.com/bxg507-desktop-processor"
      }
    },
    "breadcrumbSchema": {
      "@context": "https://schema.org/",
      "@type": "BreadcrumbList",
      "itemListElement": [
        { "@type": "ListItem", "position": 1,
          "item": { "@id": "https://www.example.com/", "name": "Home" } },
        { "@type": "ListItem", "position": 2,
          "item": { "@id": "https://www.example.com/processors/", "name": "Processors" } }
      ]
    }
  }
}
```

The URLs in here use the domain saved on the store record, so check that it is the live domain before going to production.

## STF-008: One canonical URL per page

BigCommerce also opens a page whatever the letter case, so we don't need to block those URLs. What it does have is one canonical link per page, and that is the part we are missing.

### `GET /api/web/products/get-product-by-url/{path}`

**Where to bind:** In `generateMetadata` for product pages, use the store domain followed by `productUrl`.

Request:

```http
GET /api/web/products/get-product-by-url/bxg507
```

Response:

```json
{ "data": { "productUrl": "/bxg507-desktop-processor" } }
```

### `GET /api/web/webpages/page-by-url`

**Where to bind:** Same thing for web pages, but with `pageUrl`.

Request:

```http
GET /api/web/webpages/page-by-url?url=/ABOUT-US
```

Response:

```json
{ "data": { "pageUrl": "/about-us/" } }
```

## STF-009: Home page title and social tags

The home page title and description are already available from the API, the storefront just isn't using them. BigCommerce doesn't put Open Graph tags on its home page, so those would be an extra on our side.

### `GET /api/web/store-setting/get-website-seo`

**Where to bind:** In `generateMetadata` for the home page. Use the title for both `title` and `og:title`, and the description for `description` and `og:description`.

Request:

```http
GET /api/web/store-setting/get-website-seo
```

Response:

```json
200
{
  "status": true,
  "data": {
    "homePageTitle": "Computer, PC & Server Parts - IT Hardware Online",
    "metaKeywords": "NETWORK ADAPTERS, POWER SUPPLY, HARD DRIVE",
    "metaDescription": "Find high-performance PC, computer & server parts.",
    "wwwRedirect": "redirect-www-to-no-www"
  }
}
```

## STF-010, STF-039: Brand names

This one is data, not code. The API returns the brands the way they were saved, and the weekday and product-style names are test brands somebody added.

### `GET /api/web/brands/brands`

**Where to bind:** Already connected on the /brands page and in the footer.

Request:

```http
GET /api/web/brands/brands
```

Response:

```json
200
{
  "status": true,
  "message": "Brands retrieved successfully",
  "data": [
    { "brand": { "id": 25, "name": "APC", "slug": "apc", "productsCount": 12 } }
  ]
}
```

To clean it up, rename or delete those brands in Products > Brands.

## STF-017: Page URL from the page name

The page URL is built from the page name using the pattern in Settings > URL Structure. If a page, product or category already has that URL, a number is added to the end.

### `GET /api/dashboard/webpages/generate-url`

**Where to bind:** The Create a Web Page form. The form already fills in the URL by itself, so this call is optional. The reason to use it is that it also checks whether the URL is taken. If you do add it, call it when the user leaves the Page Name field, and stop once they have typed their own URL.

Request:

```http
GET /api/dashboard/webpages/generate-url?pageName=QA%20Test%20Page&parentPage=36

pageName    required
parentPage  optional, id of the parent page
pageId      optional, id of the page being edited
```

Response:

```json
200
{
  "status": true,
  "message": "Page URL generated successfully",
  "data": { "slugWithUrl": "/qa-test-page/" }
}
```

Leaving `slugWithUrl` empty is fine as well, the backend creates the same URL when the page is saved.

## STF-018, STF-041: Home page carousel

The API could already delete a slide, but the dashboard has no button for it. Also, the hero on the storefront home page isn't reading the carousel at all yet, which is why changes don't show up there.

### `DELETE /api/dashboard/carousels/delete-carousel/{id}`

**Where to bind:** Add a delete icon to each saved slide on the Home Page Carousel screen. BigCommerce uses a red X.

Request:

```http
DELETE /api/dashboard/carousels/delete-carousel/19
```

Response:

```json
{ "status": true, "message": "Carousel items deleted successfully" }
```

### `POST /api/dashboard/carousels/update-carousel/{id}`

**Where to bind:** The Save button on the same screen, if you prefer to remove slides and save everything together. Text, button and image are all optional.

Request:

```json
{
  "removeSlideIds": [20],
  "settings": { "swapInterval": 5 }
}
```

Response:

```json
200
{ "status": true, "settings": { "swapInterval": 5 }, "slides": [ { "id": 19, "heading": "Server Upgrades" } ] }
```

### `GET /api/web/carousels/get-carousel`

**Where to bind:** The hero slider on the home page. If a slide has no image, show just its text.

Request:

```http
GET /api/web/carousels/get-carousel
```

Response:

```json
200
{
  "status": true,
  "message": "Carousel items retrieved successfully",
  "settings": { "swapInterval": 5 },
  "slides": [
    {
      "id": 19,
      "heading": "Server Upgrades",
      "text": "Hello",
      "buttonText": "SHOP NOW",
      "link": "#",
      "altText": "Slide 1",
      "image": "https://cdn.example.com/carousel_images/slide.png",
      "order": null
    }
  ]
}
```

## STF-020: Wish lists

We didn't have this feature, so the backend for it is new. A signed-in customer can have as many lists as they like and give each one a name. Lists are private to begin with, and once a customer shares one, anybody with the link can open it.

### `GET /api/web/wishlists`

**Where to bind:** My Account > Wish Lists. BigCommerce shows four columns there: Name, Items, Shared and Action. On a product page, add `productId` to the call and you'll also see which lists already contain that product.

Request:

```http
GET /api/web/wishlists?productId=95437&page=1&perPage=20
Authorization: Bearer <customer token>
```

Response:

```json
200
{
  "status": true,
  "data": [ {
    "id": 7,
    "name": "My Wish List",
    "isPublic": false,
    "itemCount": 1,
    "shareToken": null,
    "shareUrl": null,
    "containsProduct": true
  } ],
  "pagination": { "total": 1, "count": 1, "perPage": 20, "currentPage": 1, "totalPages": 1 }
}
```

### `POST /api/web/wishlists/items`

**Where to bind:** The Add to Wish List button on the product page. If you don't send `wishlistId`, the product goes into the customer's first list. If they have none, we create one called "My Wish List".

Request:

```json
{ "productId": 95437, "wishlistId": 7 }
```

Response:

```json
201  added   (200 when it is already in the list)
{
  "status": true,
  "message": "Product added to your wish list",
  "data": {
    "itemId": 31,
    "productId": 95437,
    "wishlist": { "id": 7, "name": "My Wish List", "isPublic": false, "itemCount": 1 }
  }
}
```

### `POST /api/web/wishlists`

**Where to bind:** The New Wish List form. It is also used for "Create New Wish List" on the product page, and there you should send `productId` too.

Request:

```json
{ "name": "Office", "isPublic": true, "productId": 95437 }
```

Response:

```json
201
{
  "status": true,
  "message": "Wish list created successfully",
  "data": {
    "id": 8,
    "name": "Office",
    "isPublic": true,
    "itemCount": 1,
    "shareToken": "0b0e0d0a-5c1f-4a53-9a58-6f0b7a2f9c11",
    "shareUrl": "https://www.example.com/wishlist/0b0e0d0a-5c1f-4a53-9a58-6f0b7a2f9c11"
  }
}
```

### `GET /api/web/wishlists/{id}`

**Where to bind:** The page for a single list, as its owner sees it. `product` has the same fields as a product card, so you can reuse that component.

Request:

```http
GET /api/web/wishlists/8?page=1&perPage=20
```

Response:

```json
200
{
  "status": true,
  "data": {
    "id": 8,
    "name": "Office",
    "canEdit": true,
    "items": [ {
      "itemId": 32,
      "addedAt": "2026-12-26T10:05:00.000000Z",
      "product": { "id": 95437, "name": "BXG507 Desktop Processor", "productUrl": "/bxg507-desktop-processor" }
    } ]
  },
  "pagination": { "total": 1, "count": 1, "perPage": 20, "currentPage": 1, "totalPages": 1 }
}
```

### `GET /api/web/wishlists/shared/{shareToken}`

**Where to bind:** `(store)/wishlist/[id]/page.tsx`, which is showing sample data right now. Visitors don't have to sign in. `canEdit` comes back false, so hide the Remove button.

Request:

```http
GET /api/web/wishlists/shared/0b0e0d0a-5c1f-4a53-9a58-6f0b7a2f9c11
```

Response:

```json
200
{ "status": true, "data": { "name": "Office", "itemCount": 1, "canEdit": false, "items": [] } }

404  private or unknown list
{ "status": false, "message": "Wish list not found." }
```

### `PUT /api/web/wishlists/{id}`

**Where to bind:** The edit form, with the name and the "Share Wish List?" checkbox.

Request:

```json
{ "name": "Office parts", "isPublic": false }
```

Response:

```json
{ "status": true, "message": "Wish list updated successfully", "data": { "id": 8, "name": "Office parts", "isPublic": false, "shareUrl": null } }
```

### `DELETE /api/web/wishlists/{id}/items/{itemId}`

**Where to bind:** The Remove button on an item.

Request:

```http
DELETE /api/web/wishlists/8/items/32
```

Response:

```json
{ "status": true, "message": "Product removed from your wish list" }
```

### `DELETE /api/web/wishlists/{id}`

**Where to bind:** The Delete button on a list. For Delete All, call `DELETE /api/web/wishlists` without an id.

Request:

```http
DELETE /api/web/wishlists/8
```

Response:

```json
{ "status": true, "message": "Wish list deleted successfully" }
```

The whole feature depends on Settings > Display > Enable Wishlist. While that is off, every call returns 403, so read `display.enableWishlist` from `GET /api/web/store-setting/get-store-setting` and hide the button and the account page.

Guests get a 401, so send them to the sign-in page. If you get a 503, the wish list migration hasn't been run on that store yet.

## STF-021, STF-035, STF-047: Search

These three points all belong to the search page, and the API already returns what they need. The one thing we added is that it now accepts `search_query`, because that is the name BigCommerce uses in its URL.

### `GET /api/web/search`

**Where to bind:** The `/advanced-search` page.

Request:

```http
GET /api/web/search?search_query=processor&page=1&perPage=12&sortBy=PRICE%20ASC&categories=722&brands[]=25

search_query  the term (q, search and keyword also work)
sortBy        FEATURED, NEWEST, BEST SELLING, A TO Z, Z TO A, PRICE ASC, PRICE DESC
```

Response:

```json
200
{
  "status": true,
  "data": {
    "products": {
      "count": 1035,
      "items": [ { "id": 168060, "name": "Intel BXG4019 Desktop Processor", "sku": "BXG4019" } ],
      "pagination": { "total": 1035, "perPage": 12, "currentPage": 1, "lastPage": 87 }
    },
    "categories": { "count": 1, "items": [ { "id": 741, "name": "Uncategorized", "slug": "uncategorized-4" } ] },
    "brands": { "count": 1, "items": [ { "id": 47, "name": "MON", "productsCount": 1 } ] },
    "filteringEnabled": false,
    "filters": []
  }
}
```

For STF-021, move `categories`, `brands` and `filters` into a sidebar next to the products. For STF-035, take the number from `products.count` and write "1 result" when there is only one.

STF-047 is about losing the search term on refresh. Keep it in the page URL, something like `/advanced-search?search_query=processor&page=2`, and read it from there when the page loads.

## STF-022: Product specifications

BigCommerce uses custom fields for the specification rows. Our product API returns them too, they just aren't shown on the page.

### `GET /api/web/products/get-product-by-url/{path}`

**Where to bind:** A Specifications table under the description on the product page. Leave it out if `customFields` is empty.

Request:

```http
GET /api/web/products/get-product-by-url/BXG507
```

Response:

```json
200  (these fields)
{
  "data": {
    "customFields": { "Socket": "FCLGA1155", "Clock speed": "2.80 GHz" },
    "categoryHierarchy": [
      { "id": 722, "name": "Storage Devices", "slug": "storage-devices" },
      { "id": 723, "name": "External Hard Drives", "slug": "external-hard-drives" }
    ]
  }
}
```

BXG507, the product in the report, has no custom fields and sits in External Hard Drives by mistake. Both need fixing in the product editor.

## STF-026, STF-050: Coupon in cart and checkout

When the code is wrong, the API returns a 404 with a message. The page ignores that message, so it looks like nothing happened.

### `POST /api/web/coupons/apply-couponcode`

**Where to bind:** The Promo field at checkout (`couponSlice.ts`) and the Add Coupon button on the cart page. Show `message` under the field for any 4xx response.

Request:

```json
{
  "couponCode": "SAVE10",
  "cart": [ { "productId": 95437, "quantity": 1 } ],
  "currencyId": 1
}
```

Response:

```json
200
{
  "status": true,
  "message": "Coupon is valid.",
  "data": { "id": 12, "couponCode": "SAVE10", "discountType": "percentage_discount", "discountAmount": "10.00" }
}

404
{ "status": false, "message": "Invalid coupon code" }

400
{ "status": false, "message": "This coupon has expired." }
```

## STF-027, STF-042: Delete a web page

Our layout is the same as BigCommerce here. Its row menu only has Edit and Preview, and you delete pages by ticking them and clicking the bin. If you still want Delete in the row menu, this call works for a single page as well.

### `DELETE /api/dashboard/webpages/delete/{ids}`

**Where to bind:** The bin button on the Web Pages list. For more than one page, separate the ids with commas.

Request:

```http
DELETE /api/dashboard/webpages/delete/39,40
```

Response:

```json
{ "status": true, "message": "Web pages deleted successfully" }
```

## STF-028: create-page response

After creating a page, `pageUrl` now returns the URL that was actually saved. `pageContent` returns whatever you sent. For a raw HTML page, look in `rawHtml` instead.

### `POST /api/dashboard/webpages/create-page`

**Where to bind:** The Save button on Storefront > Web Pages > Create a Web Page.

Request:

```json
{
  "pageName": "QA Test Page",
  "pageType": "1",
  "pageContent": "<p>Hello</p>",
  "showInNavigation": true,
  "restrictToCustomersOnly": false
}
```

Response:

```json
201
{
  "status": true,
  "message": "Web page created successfully",
  "data": {
    "id": 40,
    "pageName": "QA Test Page",
    "pageUrl": "/qa-test-page/",
    "slugWithUrl": "/qa-test-page/",
    "pageContent": "<p>Hello</p>",
    "isPageVisible": true
  }
}

422
{
  "status": false,
  "message": "The page name has already been taken.",
  "errors": { "pageName": ["The page name has already been taken."] }
}
```

## STF-030, STF-031: Category page size and paging

Paging and page size both work in the API already. It returns 12 products by default, but the storefront is asking for 10.

### `GET /api/web/categories/category-filter`

**Where to bind:** Category pages. Offer 12, 24 and 36, and keep both values in the page URL so that refresh and the back button work, for example `/accessories?page=2&pageSize=24`.

Request:

```http
GET /api/web/categories/category-filter?categoryIds=722&page=2&pageSize=24&sortBy=featured
```

Response:

```json
200
{
  "status": true,
  "message": "Filtered products retrieved successfully",
  "data": [ { "id": 168045, "name": "BXG16177 Desktop Processor", "sku": "BXG16177" } ],
  "pagination": { "total": 37, "page": 2, "pageSize": 24, "lastPage": 2 }
}
```

Each product also has the stock fields of `get-product-by-url`, with the same values:

```json
{
  "trackInventory": true,
  "currentStock": 20,
  "availableToSell": 20,
  "availableOnHand": 20,
  "availableForBackorder": 0,
  "unlimitedBackorder": false,
  "canBackorder": false,
  "backorderMessage": null,
  "availabilityText": null
}
```

`availableToSell` is always sent: null means no limit, 0 means sold out, and a number is the most a shopper can buy.

## STF-032: Quantity limits

BigCommerce doesn't limit the quantity field unless the product has a purchase limit. Our API returns the minimum and the maximum, and stock is checked when the customer clicks Add to Cart.

### `GET /api/web/products/get-product-by-url/{path}`

**Where to bind:** The quantity field on the product page. Set `min` and `max` from these two values, but only if they aren't null.

Request:

```http
GET /api/web/products/get-product-by-url/BXG507
```

Response:

```json
{
  "data": {
    "minPurchaseQuantity": null,
    "maxPurchaseQuantity": null,
    "availableToSell": null,
    "currentStock": 1000
  }
}
```

`availableToSell` is null when there is no stock limit, for example when backorders are allowed.

## STF-038: Contact details

The contact page has fixed text in it. It should show the store profile, although the profile for this store is still empty.

### `GET /api/web/store/profile`

**Where to bind:** The `/contact-us` page and the footer. If a value is null, hide that line.

Request:

```http
GET /api/web/store/profile
```

Response:

```json
200
{
  "status": true,
  "message": "Store profile retrieved successfully.",
  "data": {
    "name": "New Town Spares",
    "storeAddress": null,
    "storeAddressFull": null,
    "addressType": null,
    "email": null,
    "phone": null
  }
}
```

Someone also needs to enter the UK address, email and phone number in Settings > Store Profile.

## STF-043: Script name in the delete message

The name is in the response as `scriptName`, but the delete dialog is reading a different key.

### `GET /api/dashboard/scripts/get-script`

**Where to bind:** The delete dialog in Script Manager.

Request:

```http
GET /api/dashboard/scripts/get-script
```

Response:

```json
{ "status": true, "script": [ { "id": 5, "scriptName": "Chat widget" } ] }
```

## STF-046: Compare products

This is new as well, and it follows the BigCommerce compare page (`/compare/365/327/289`).

### `GET /api/web/products/compare`

**Where to bind:** You'll need a Compare checkbox on the product cards and a page such as `/compare/95437/168045`. The selected ids can stay in the browser, the backend doesn't store them.

Request:

```http
GET /api/web/products/compare?ids=95437,168045
```

Response:

```json
200  products come back in the order of ids
{
  "status": true,
  "data": {
    "count": 2,
    "showRating": true,
    "products": [ {
      "id": 95437,
      "name": "BXG507 Desktop Processor",
      "productUrl": "/bxg507-desktop-processor",
      "price": "79.65",
      "msrp": "90.00",
      "brand": { "id": 1, "name": "Intel" },
      "image": [],
      "hasOptions": false,
      "summary": "The first 250 characters of the description...",
      "availabilityText": "In Stock",
      "averageRating": 4.5,
      "reviewCount": 2,
      "customFields": { "Socket": "FCLGA1155" }
    } ]
  }
}

403  setting is off
{ "status": false, "message": "Product comparisons are not enabled for this store." }
```

It depends on Settings > Display > Enable Product Comparisons. Hide the checkbox when `display.enableProductComparisons` is off.

On BigCommerce the rows go in this order: image, brand, name, price, description, rating, availability, other details (that's `customFields`), and then the cart button and a remove icon. You can send up to 20 products at once. Hidden products are skipped.

## STF-048: Blog

Two things changed in the backend. Editing a post no longer changes its URL unless you change the title, and drafts can't be opened on the storefront any more.

### `GET /api/web/blogs/blog-posts`

**Where to bind:** The `/blogs` page. Please redirect `/blog` to it too.

Request:

```http
GET /api/web/blogs/blog-posts?page=1&perPage=10
```

Response:

```json
200
{
  "status": true,
  "message": "Published blog posts retrieved successfully",
  "data": [ { "id": 41, "title": "New", "slug": "new-6af72edea150c", "isDraft": false } ],
  "pagination": { "total": 1, "count": 1, "perPage": 10, "currentPage": 1, "totalPages": 1 }
}
```

### `GET /api/web/blogs/blog-posts/{slug}`

**Where to bind:** The page for a single post, `/blogs/[id]`.

Request:

```http
GET /api/web/blogs/blog-posts/new-6af72edea150c
```

Response:

```json
200
{ "status": true, "data": { "id": 41, "title": "New", "slug": "new-6af72edea150c", "body": "<p>...</p>" } }

404  draft or unknown post
{ "status": false, "message": "Blog post not found" }
```

The posts still have to be written and published from the dashboard. The noindex tag and the page title are set in the storefront code.

### Blog like BigCommerce (31 December 2026)

The blog now works the way it does on BigCommerce (Storefront > Blog), as checked on the live BigCommerce store. Everything is additive: the old endpoints and keys still work. One change in behaviour: **a post's URL no longer changes when its title changes.** It changes only when the Post URL is edited, as on BigCommerce. The section above is out of date on this point.

The store needs tenant migration `2026_12_31_000001_add_blog_publishing_and_settings`. Until it has run, `publishedAt` falls back to `createdAt` and Blog Settings can be read (defaults) but not saved (409).

**Dashboard (`/api/dashboard/blogs/...`, permission `blog`)**

| BigCommerce | Endpoint and keys |
|---|---|
| Published tab: Title, Author, Published on, Options | `GET get-blog`, show `title`, `author`, `publishedAt`. Newest publication first |
| Draft tab: Title, Author, Last saved | `GET draft-blogs`, show `lastSavedAt`. Last saved first |
| New post: Save Draft / Publish | `POST add-blog` with `isDraft: true` or `false` |
| Edit: Update / Unpublish | `POST update-blog/{id}`. Unpublish is `isDraft: true`, Publish is `isDraft: false` |
| Options > Delete | `DELETE delete-blog/{id}` |
| Options > View | Open `url` on the storefront |
| Title (required), Body (required) | `title`, `body`. Missing returns 422 with `errors.title` / `errors.body` |
| Author, Tags, Summary thumbnail image | `author`, `tags` (send a list `["News","Sale"]`; "a, b" text still works), `thumbnail` (file) |
| SEO: Post URL, Meta description | `postUrl` (optional: empty makes `/blog/{title}/`, a repeat gets `-2`), `metaDescription`. A URL in use returns 422 `errors.postUrl` |
| Edit page: Publication Date | `publishedAt` (`YYYY-MM-DD`). Publishing without one dates the post today |
| "If the Post URL changes: Create a redirect / Do not create a redirect this time" | `createRedirect: true` (default) or `false` with the new `postUrl` |
| Blog visibility toggle (list page) | `POST settings` with only `{ "isVisible": false }` |
| Blog Settings page | `GET settings`, `POST settings`: `blogTitle` (required), `blogDescription`, `blogUrl`, `excludeStoreName`, `disqusEnabled`, `disqusShortname` (required when Disqus is on) |

New keys on every post: `url` (storefront address), `tagList` (tags as a list), `summary` (body as plain text, up to 250 characters), `isPublished`, `publishedAt`, `lastSavedAt`.

**Storefront (`/api/web/blogs/...`)**

| Page | Endpoint |
|---|---|
| Blog title, description, list URL, Disqus | `GET settings`. Put the list page at `blogUrl` (BigCommerce: "Blog URL"; posts stay at `/blog/{post}/`) and show `blogTitle` as its heading. Show "Blog" in the menu and footer only while `isVisible` is true |
| Blog list | `GET blog-posts?page=1&perPage=10`. Each item: `thumbnail`, `title` (link to `url`), "Posted by `author` on `publishedAt`", `summary` |
| Tag page (`/blog/tag/{tag}/`) | `GET blog-posts?tag=News` (case-insensitive). Make each of `tagList` a link to it |
| Single post | `GET post-by-url?url=/blog/hello-my-first-blog/` (or `blog-posts/{slug}`). Show breadcrumb Home > Blog > title, title, "Posted by … on …", image, `body`, share icons (Facebook, Email, Print, X, Pinterest), and Disqus when `disqusEnabled` |
| Page title | Post title + store name, or only the post title when `excludeStoreName` is true |
| Blog hidden | Every storefront blog endpoint returns 404 `"The blog is not available."` |
| Old Post URL | The redirect resolver already sends visitors to the new URL |

## Points that need no API

| Point | What to do |
| --- | --- |
| STF-003 | Controls need an outline that you can see when tabbing through the page (`:focus-visible`). |
| STF-005 | The dashboard `token` cookie should be set by the server, with HttpOnly, Secure and SameSite. |
| STF-011 | Every input needs a label, or an aria-label if there's no room for one. |
| STF-012 | The home page has no h1. Add one. |
| STF-013 | The orange on the buttons is too light. Darken it until the contrast is at least 4.5:1. |
| STF-014 | Covered by STF-012. |
| STF-015 | Add an aria-label to the search box and the quantity fields. |
| STF-016 | Links that are only an icon need an aria-label. |
| STF-019 | Use at least 16px for input text on mobile. |
| STF-023 | Show a message such as "First Name is required" under each empty field and set aria-invalid. BigCommerce does this check in the page as well. |
| STF-024 | Add autocomplete to the address fields. BigCommerce uses given-name, family-name, organization, tel, address-line1, address-line2, address-level2, address-level1, postal-code and country. |
| STF-025 | The two controls in the report need labels. |
| STF-029 | Not a bug. BigCommerce has the same link in its carousel builder. |
| STF-033 | Put noindex on the /auth pages and take them out of the storefront's own sitemap file. |
| STF-034 | This is test content. The real descriptions have to be entered in the product editor. |
| STF-036 | Add a "Skip to main content" link, like the one on BigCommerce. |
| STF-037 | There should be only one header and one footer landmark on the page. |
| STF-040 | Covered by STF-036. |
| STF-044 | The small icon links and quantity buttons are hard to tap. Make them about 44px. |
| STF-045 | Add the security headers in both Next.js apps, and set `poweredByHeader: false` in the dashboard. |
| STF-049 | BigCommerce does the same, its checkout also preselects the visitor's country. |
| STF-051 | Fields with errors need aria-invalid and aria-describedby. |
| STF-052 | The store name appears twice in the title on the blog and sign-in pages. It should be there once. |
| STF-053 | Same on BigCommerce, where /login, /register and /account also return 404. If you'd like them to work, redirect them to /auth/login and /auth/signup. |
