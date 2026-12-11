# Carousel API: frontend integration guide

**Audience:** dashboard frontend developers building the home page carousel (Store design) screens.
**Basis:**
- `app/Http/Controllers/api/Admin/CarouselController.php`;
- `app/Http/Resources/CarouselResource.php`;
- `app/Models/Carousel.php`;
- the tenant `carousels` table;
- the routes in `routes/api.php`, as listed by `php artisan route:list --path=carousels`.

The route spellings are the registered ones (`get-crousel`, `add-crousel`). Do not correct them.

> **Read the "Known limitations" section first.**
> - `get-single/{id}` is registered but has no controller method: it always fails.
> - `update-carousel/{id}` ignores `{id}` and matches slides by `order`.
> - Validation errors are returned as HTTP 500, not 422.

---

## 1. Base URL and endpoints

All five routes are in the dashboard group: `/api/dashboard/...`.

| # | Method | Full path | Controller action |
|---|---|---|---|
| 1 | GET | `/api/dashboard/carousels/get-crousel` | `index` |
| 2 | GET | `/api/dashboard/carousels/get-single/{id}` | `show`, **missing** (see §8) |
| 3 | POST | `/api/dashboard/carousels/add-crousel` | `store` |
| 4 | POST | `/api/dashboard/carousels/update-carousel/{id}` | `update` |
| 5 | DELETE | `/api/dashboard/carousels/delete-carousel/{id}` | `destroy` |

Full URL: `{API_HOST}/api/dashboard/carousels/...`, for example `https://api.example.com/api/dashboard/carousels/get-crousel`.

Related, but not part of this guide: the storefront reads the same list without dashboard authentication through `GET /api/web/carousels/get-crousel`. `GET /api/web/carousels/get-single/{id}` also exists and has the same missing-method problem.

## 2. Headers, authentication and permission

Every dashboard request passes this middleware:
- group: `store.hash`, `tenant.database`, `auth:sanctum`;
- carousel routes: `store.hash`, `tenant.dashboard`, `permission:store_design`.

| Header | Required | Value |
|---|---|---|
| `Authorization` | yes | `Bearer <dashboard login token>` (Sanctum) |
| `X-Store-Hash` | yes | The store hash: `store-` followed by 12 lowercase letters or digits, e.g. `store-abcdefghijkl` |
| `Accept` | yes | `application/json` (so errors come back as JSON) |
| `Content-Type` | depends on endpoint | `multipart/form-data` when uploading images (let the browser set it with the boundary), otherwise `application/json` |

**Permission:** the user needs the `store_design` permission for this store. The store owner has every permission automatically.

**Store isolation:** every query is limited to the store resolved from `X-Store-Hash`. A slide of another store is never read, changed or deleted.

Access errors are returned before the controller runs:

| HTTP | Body | Cause |
|---|---|---|
| 400 | `{"success": false, "message": "The store-hash header is required."}` | `X-Store-Hash` missing |
| 400 | `{"success": false, "message": "The store-hash format is invalid."}` | Wrong format |
| 404 | `{"success": false, "message": "Store not found."}` | Unknown store hash |
| 400 | `{"status": false, "message": "A valid X-Store-Hash header is required."}` | Dashboard tenant check |
| 401 | `{"status": false, "message": "Unauthenticated."}` | Missing or invalid token |
| 403 | `{"status": false, "message": "Unauthorized dashboard access."}` | Token can't access this store's dashboard |
| 403 | `{"status": false, "message": "You do not have access to this resource."}` | A customer account |
| 403 | `{"status": false, "message": "Your account is inactive for this store."}` | Staff account inactive in this store |
| 403 | `{"status": false, "message": "You do not have permission to access this resource."}` | No `store_design` permission |

Note that the store-hash middleware answers with `success`, while the others use `status`.

## 3. Slide object (response)

Every endpoint that returns slides uses `CarouselResource`:

| Key | Type | Source column | Notes |
|---|---|---|---|
| `id` | integer | `id` | Slide ID. |
| `heading` | string \| null | `heading` (varchar 255) | |
| `text` | string \| null | `text` (text) | |
| `buttonText` | string \| null | `button_text` (varchar 255) | |
| `link` | string \| null | `link` (varchar 255) | Any string; it isn't checked to be a URL. |
| `altText` | string \| null | `alt_text` (varchar 255) | |
| `image` | string \| null | `image_url` (text) | Full URL of the uploaded image (store-scoped persistent storage, S3). `null` when no image was uploaded. |
| `order` | integer \| null | `order` (int) | Display position. It's also the key `update-carousel` uses to find a slide. |

Slides have no `createdAt`, `updatedAt` or `storeId` in responses.

---

## 4. GET `/api/dashboard/carousels/get-crousel` (list)

Returns every slide of the store, sorted by `order` ascending, without pagination.

| Query parameter | Type | Required | Default | Notes |
|---|---|---|---|---|
| `swapInterval` | integer | no | `5` | **Echoed back only** in `settings.swapInterval`. It isn't stored anywhere (see §8). |

**200:**
```json
{
  "status": true,
  "message": "Carousel items retrieved successfully",
  "settings": { "swapInterval": 5 },
  "slides": [
    {
      "id": 12,
      "heading": "Summer sale",
      "text": "Up to 50% off",
      "buttonText": "Shop now",
      "link": "/sale",
      "altText": "Summer sale banner",
      "image": "https://<storage-host>/.../carousel_images/<file>.jpg",
      "order": 1
    }
  ]
}
```

With no slides, `slides` is `[]`.

**Errors:**
- **400:** `{"status": false, "message": "Store not selected or token invalid."}`
- **500:** `{"status": false, "message": "Failed to retrieve carousels", "error": "<exception message>"}`

```bash
curl -X GET "https://api.example.com/api/dashboard/carousels/get-crousel?swapInterval=5" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-Store-Hash: store-abcdefghijkl" \
  -H "Accept: application/json"
```

## 5. GET `/api/dashboard/carousels/get-single/{id}` (one slide): currently not working

The route is registered and points to `CarouselController@show`, but **the controller has no `show` method**. Every call fails with HTTP 500:
- `APP_DEBUG=false`: Laravel's generic `{"message": "Server Error"}`.
- `APP_DEBUG=true`: the exception message, `Method App\Http\Controllers\api\Admin\CarouselController::show does not exist.`

No success response exists. Until the backend adds the method, **load the list (§4) and pick the slide by `id` in the frontend.**

```bash
curl -X GET "https://api.example.com/api/dashboard/carousels/get-single/12" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-Store-Hash: store-abcdefghijkl" \
  -H "Accept: application/json"
# -> 500 (see above)
```

## 6. POST `/api/dashboard/carousels/add-crousel` (create)

Creates one slide per entry of `slides`. Every entry always creates a new row; nothing is matched or updated.

### Request

Use `multipart/form-data` whenever a slide has an image. Without images, a JSON body with the same structure also works.

| Field | Type | Required | Validation | Saved as |
|---|---|---|---|---|
| `slides` | array | yes, in practice | none. Missing or empty creates nothing and still returns 201. | |
| `slides[i][heading]` | string | no | `nullable\|string` | `heading` |
| `slides[i][text]` | string | no | `nullable\|string` | `text` |
| `slides[i][buttonText]` | string | no | `nullable\|string` | `button_text` |
| `slides[i][link]` | string | no | `nullable\|string` | `link` |
| `slides[i][altText]` | string | no | `nullable\|string` | `alt_text` |
| `slides[i][order]` | integer | no | `nullable\|integer` | `order`. Omitted: saved as `null`. |
| `slides[i][image]` | file | no | **none** (type and size aren't checked) | Uploaded; its URL is saved as `image_url` and returned as `image` |
| `settings[swapInterval]` | integer | no | none | **Not saved.** Echoed back (default `5`). |

Rules:
- **String length:** the database limits `heading`, `buttonText`, `link` and `altText` to 255 characters, but the API doesn't validate length. Enforce at most 255 in the form; a longer value fails as a 500 (§8).
- **Image file:** the backend accepts any uploaded file. Restrict uploads in the form, for example to `image/jpeg`, `image/png` and `image/webp`, with a size limit.
- **Keys:** use the camelCase keys. `button_text` and `alt_text` are ignored.

### Response 201
```json
{
  "status": true,
  "message": "Carousel slides created successfully",
  "settings": { "swapInterval": 5 },
  "slides": [
    {
      "id": 13,
      "heading": "New arrivals",
      "text": "Fresh stock every week",
      "buttonText": "Browse",
      "link": "/new",
      "altText": "New arrivals banner",
      "image": "https://<storage-host>/.../carousel_images/<file>.png",
      "order": 2
    }
  ]
}
```

### Errors
- **400:** `{"status": false, "message": "Store not selected or token invalid."}`
- **500, invalid field:** for example a non-integer `order`.
  ```json
  {"status": false, "message": "Failed to create carousel slides", "error": "The order field must be an integer."}
  ```
  Validation runs per slide, and there's no transaction. Slides before the invalid one are already saved, so reload the list after an error.
- **500, upload failure:** `{"status": false, "message": "Failed to create carousel slides", "error": "<message>"}`

```bash
curl -X POST "https://api.example.com/api/dashboard/carousels/add-crousel" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-Store-Hash: store-abcdefghijkl" \
  -H "Accept: application/json" \
  -F "slides[0][heading]=New arrivals" \
  -F "slides[0][text]=Fresh stock every week" \
  -F "slides[0][buttonText]=Browse" \
  -F "slides[0][link]=/new" \
  -F "slides[0][altText]=New arrivals banner" \
  -F "slides[0][order]=2" \
  -F "slides[0][image]=@./new-arrivals.png" \
  -F "settings[swapInterval]=5"
```

## 7. POST `/api/dashboard/carousels/update-carousel/{id}` (update)

**`{id}` is required in the URL but not used.** Slides are matched by their **`order`** value, within this store:
- **Matched:** the entry has an `order`, and a slide with that `order` exists. The **first** such slide is updated.
  - A field that's omitted or `null` **keeps its current value**. A field can't be cleared through this endpoint.
  - A new `slides[i][image]` file replaces the image, and the old file is queued for removal. Without a file, the image is kept.
- **Not matched:** the entry has no `order`, or no slide has that `order`. **A new slide is created.**
- **Not deleted:** slides you don't send are left as they are.
- **No re-ordering by id:** an `id` inside a slide entry is ignored, so you can't move an existing slide to a new position. Changing `order` creates a new slide; to re-order, delete and re-create.

### Request
The same fields as create (§6), multipart when images are sent, plus `settings[swapInterval]` (echoed only). Send the full set of slides the form shows, each with its current `order`.

### Response 200
```json
{
  "status": true,
  "message": "Carousel slides updated successfully",
  "settings": { "swapInterval": 5 },
  "slides": [
    { "id": 12, "heading": "Summer sale - last days", "text": "Up to 50% off", "buttonText": "Shop now",
      "link": "/sale", "altText": "Summer sale banner", "image": "https://<storage-host>/.../carousel_images/<file>.jpg", "order": 1 }
  ]
}
```

`slides` lists every entry processed, both updated and newly created, in request order.

### Errors
- **400:** `{"status": false, "message": "Store not selected or token invalid."}`
- **500:** `{"status": false, "message": "Failed to update carousel slides", "error": "<validation or exception message>"}`. Entries before the failing one are already saved.

```bash
curl -X POST "https://api.example.com/api/dashboard/carousels/update-carousel/12" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-Store-Hash: store-abcdefghijkl" \
  -H "Accept: application/json" \
  -F "slides[0][order]=1" \
  -F "slides[0][heading]=Summer sale - last days" \
  -F "slides[0][image]=@./summer-v2.jpg" \
  -F "settings[swapInterval]=6"
```

## 8. DELETE `/api/dashboard/carousels/delete-carousel/{id}` (delete)

`{id}` is one slide ID or a **comma-separated list** of IDs, for example `12` or `12,13,15`. Only slides of this store are deleted; IDs of other stores or unknown IDs are ignored. Each deleted slide's image is queued for removal from storage, and the deletion is recorded in the store's staff log.

**200:**
```json
{"status": true, "message": "Carousel items deleted successfully"}
```

**Errors:**
- **404:** `{"status": false, "message": "No matching carousel items found"}`, when none of the IDs belong to this store.
- **400:** `{"status": false, "message": "Store not selected or token invalid."}`
- **500:** `{"status": false, "message": "Failed to delete carousel items", "error": "<message>"}`

```bash
curl -X DELETE "https://api.example.com/api/dashboard/carousels/delete-carousel/12,13" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-Store-Hash: store-abcdefghijkl" \
  -H "Accept: application/json"
```

## 9. Known limitations (current backend behaviour)

1. **`get-single/{id}` always fails:** HTTP 500, because `CarouselController::show` doesn't exist. Use the list instead.
2. **Validation errors are HTTP 500, not 422:** the controller catches the validation exception and returns `{"status": false, "message": "Failed to ...", "error": "<first validation message>"}`. Show `error` to the user, and validate in the form.
3. **No transaction:** in create and update, slides processed before a failing slide stay saved.
4. **`update-carousel/{id}` ignores `{id}`:** matching is by `order`, so:
   - two slides with the same `order` can't be told apart (the first one is updated);
   - a field can't be cleared;
   - a slide can't be moved to a new `order`, because that creates a new slide.
   Give every slide a unique `order`.
5. **`swapInterval` is never stored:** responses echo the value sent, or `5`. Keep the setting elsewhere, or treat 5 seconds as fixed.
6. **No image validation:** any file type and size is accepted. Validate in the browser.
7. **The list has no pagination.**

## 10. TypeScript examples

```ts
const API = `${import.meta.env.VITE_API_URL}/api/dashboard/carousels`;

export interface CarouselSlide {
  id: number;
  heading: string | null;
  text: string | null;
  buttonText: string | null;
  link: string | null;
  altText: string | null;
  image: string | null;
  order: number | null;
}

export interface CarouselResponse {
  status: boolean;
  message: string;
  settings: { swapInterval: number };
  slides: CarouselSlide[];
}

export interface SlideInput {
  heading?: string; text?: string; buttonText?: string; link?: string; altText?: string;
  order?: number;      // required to update an existing slide (matched by order)
  image?: File;        // optional new image
}

function headers(token: string, storeHash: string): HeadersInit {
  // No Content-Type: the browser sets it (with the multipart boundary) for FormData.
  return { Authorization: `Bearer ${token}`, 'X-Store-Hash': storeHash, Accept: 'application/json' };
}

async function parse<T>(res: Response): Promise<T> {
  const body = await res.json().catch(() => ({}));
  if (!res.ok || body.status === false || body.success === false) {
    // Validation errors arrive as 500 with { status: false, message, error }.
    throw new Error(body.error ?? body.message ?? `HTTP ${res.status}`);
  }
  return body as T;
}

function slidesForm(slides: SlideInput[], swapInterval?: number): FormData {
  const form = new FormData();
  slides.forEach((slide, i) => {
    (['heading', 'text', 'buttonText', 'link', 'altText'] as const).forEach((key) => {
      if (slide[key] !== undefined) form.append(`slides[${i}][${key}]`, slide[key] as string);
    });
    if (slide.order !== undefined) form.append(`slides[${i}][order]`, String(slide.order));
    if (slide.image) form.append(`slides[${i}][image]`, slide.image);
  });
  if (swapInterval !== undefined) form.append('settings[swapInterval]', String(swapInterval));
  return form;
}

export const carouselApi = {
  list: (token: string, storeHash: string, swapInterval = 5) =>
    fetch(`${API}/get-crousel?swapInterval=${swapInterval}`, { headers: headers(token, storeHash) })
      .then((r) => parse<CarouselResponse>(r)),

  // get-single/{id} currently returns 500 (no show method): read from the list.
  get: async (token: string, storeHash: string, id: number) =>
    (await carouselApi.list(token, storeHash)).slides.find((s) => s.id === id) ?? null,

  create: (token: string, storeHash: string, slides: SlideInput[], swapInterval?: number) =>
    fetch(`${API}/add-crousel`, { method: 'POST', headers: headers(token, storeHash), body: slidesForm(slides, swapInterval) })
      .then((r) => parse<CarouselResponse>(r)),

  // {id} is required by the route but ignored; slides are matched by `order`.
  update: (token: string, storeHash: string, anyId: number, slides: SlideInput[], swapInterval?: number) =>
    fetch(`${API}/update-carousel/${anyId}`, { method: 'POST', headers: headers(token, storeHash), body: slidesForm(slides, swapInterval) })
      .then((r) => parse<CarouselResponse>(r)),

  remove: (token: string, storeHash: string, ids: number[]) =>
    fetch(`${API}/delete-carousel/${ids.join(',')}`, { method: 'DELETE', headers: headers(token, storeHash) })
      .then((r) => parse<{ status: boolean; message: string }>(r)),
};
```

## 11. Recommended frontend flow

1. **List:** call `get-crousel` on page load. Render `slides` in their returned order, ascending `order`.
2. **Create:** assign the next unused `order` (the highest `order` + 1), then call `add-crousel` with the slide and its image.
3. **Edit:** send the edited slide to `update-carousel/{anySlideId}` with its **current, unchanged `order`**. Include `image` only when a new file was chosen.
   - Clearing a field isn't supported.
   - To change a slide's position, delete it and create it again with the new `order`.
4. **Delete:** confirm with the user, then call `delete-carousel/{id}`, or pass several IDs separated by commas.
5. **After every write:** reload the list with `get-crousel`. Partial saves are possible after an error (§9.3), so the list is the source of truth.
6. **Display:** use `get-crousel` directly. Do not call `get-single/{id}` (§5).

## 12. Verification

All five endpoints were checked against `CarouselController`, `CarouselResource`, the `Carousel` model, the `carousels` table columns, the image upload service (`PersistentMedia::store`) and the middleware listed in §2. No Form Request classes are used; validation is inline in the controller. The frontend source isn't in this workspace, so existing frontend usage could not be checked.
