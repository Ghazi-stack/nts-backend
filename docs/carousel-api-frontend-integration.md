# Carousel API: frontend integration guide

**Audience:** dashboard frontend developers building the home page carousel screens (Store design), and storefront developers who display it.

**Basis:** the current backend:
- `app/Http/Controllers/api/Admin/CarouselController.php`;
- `app/Http/Resources/CarouselResource.php`;
- `app/Models/Carousel.php` and `app/Models/CarouselSetting.php`;
- the `carousels` and `carousel_settings` tenant tables;
- `routes/api.php`.

## 0. What changed (read this first)

| Before | Now |
|---|---|
| `GET …/get-crousel`, `POST …/add-crousel` | **`GET …/get-carousel`, `POST …/add-carousel`**. The old spellings were removed and now return 404, on the dashboard **and the storefront** (`/api/web/carousels/get-crousel` → `/api/web/carousels/get-carousel`). |
| `get-single/{id}` always returned 500 (no controller method) | Returns the slide, or 404. |
| `swapInterval` only echoed back | **Saved per store** and returned by every endpoint. The `swapInterval` query parameter of the list is no longer used. |
| `update-carousel/{id}` ignored `{id}` and matched slides by `order` | `{id}` must be one of the store's slides. Slides are identified by **`id`**. You can add, remove and reorder slides, and clear fields. |
| Create returned only the new slides | Create and update return **the whole carousel** (settings and every slide). |
| Validation errors returned HTTP 500 | **HTTP 422** with an `errors` object. |
| No image checks; partial saves on error | Images are checked (type and size), and every write is one transaction. |
| `500` responses carried an `error` with internal details | `500` returns only `status` and `message`; details are logged. |

The slide object keeps the same keys: `id`, `heading`, `text`, `buttonText`, `link`, `altText`, `image`, `order`.

---

## 1. Model

- **One carousel per store.** The carousel is the store's ordered list of slides plus its settings.
- **Slides** are identified by `id`. Their position is `order`: 1 for the first slide, then 2, 3 and so on.
- **Order renumbering:** after every create, update or delete, `order` is renumbered 1…n with no gaps and no duplicates.
- **Settings:** `swapInterval`, the seconds between slides. The default is 5 while a store has never saved one.

## 2. Endpoints

| # | Method | URL | Purpose |
|---|---|---|---|
| 1 | GET | `/api/dashboard/carousels/get-carousel` | The carousel: settings and all slides |
| 2 | GET | `/api/dashboard/carousels/get-single/{id}` | One slide (by slide ID) and the settings |
| 3 | POST | `/api/dashboard/carousels/add-carousel` | Add slides and save settings |
| 4 | POST | `/api/dashboard/carousels/update-carousel/{id}` | Edit, add, remove and reorder slides; save settings |
| 5 | DELETE | `/api/dashboard/carousels/delete-carousel/{id}` | Delete one slide, or a comma-separated list |

The storefront (public, read only, `X-Store-Hash` only) has the same responses as 1 and 2:
- `GET /api/web/carousels/get-carousel`
- `GET /api/web/carousels/get-single/{id}`

## 3. Headers, authentication and permission (dashboard)

| Header | Value |
|---|---|
| `Authorization` | `Bearer <dashboard login token>` |
| `X-Store-Hash` | `store-` followed by 12 lowercase letters or digits |
| `Accept` | `application/json` |
| `Content-Type` | `multipart/form-data` (let the browser set it from `FormData`) when uploading images; `application/json` otherwise |

The user needs the **`store_design`** permission in this store. The store owner always has it.

Every read and write is limited to the store of `X-Store-Hash`. Slide IDs of another store are treated as not found (404) or invalid (422), and are never changed.

| HTTP | Body | When |
|---|---|---|
| 400 | `{"success": false, "message": "The store-hash header is required."}` (or `"The store-hash format is invalid."`) | Missing or bad `X-Store-Hash` |
| 401 | `{"status": false, "message": "Unauthenticated."}` (or Laravel's `{"message": "Unauthenticated."}`) | Missing or invalid token |
| 403 | `{"status": false, "message": "You do not have permission to access this resource."}` | No `store_design` permission |
| 403 | `{"status": false, "message": "Unauthorized dashboard access."}` / `"Your account is inactive for this store."` | The token can't use this store |

## 4. Slide and settings objects

```json
{
  "id": 12,
  "heading": "Summer sale",
  "text": "Up to 50% off",
  "buttonText": "Shop now",
  "link": "/sale",
  "altText": "Summer sale banner",
  "image": "https://<storage-host>/<path>/carousel_images/<file>.jpg",
  "order": 1
}
```

- `image` is the full URL of the uploaded image, or `null`.
- Text fields are strings or `null`.
- `id` and `order` are integers.
- `settings` is `{ "swapInterval": <integer seconds> }`.

## 5. Response formats

**Success (list, create, update):**
```json
{
  "status": true,
  "message": "Carousel items retrieved successfully",
  "settings": { "swapInterval": 8 },
  "slides": [ { "id": 31, "heading": "New", "text": null, "buttonText": null, "link": null, "altText": null, "image": null, "order": 1 },
              { "id": 12, "heading": "Summer sale", "text": "Up to 50% off", "buttonText": "Shop now", "link": "/sale", "altText": "Summer sale banner", "image": "https://…/carousel_images/a.jpg", "order": 2 } ]
}
```

`slides` is every slide of the store, sorted by `order`. With no slides it is `[]`, and `settings.swapInterval` is the saved value or `5`.

| Endpoint | HTTP | `message` |
|---|---|---|
| get-carousel | 200 | `Carousel items retrieved successfully` |
| add-carousel | **201** | `Carousel slides created successfully` |
| update-carousel | 200 | `Carousel slides updated successfully` |

**Single slide (get-single):**
```json
{ "status": true, "message": "Carousel item retrieved successfully", "settings": { "swapInterval": 8 },
  "slide": { "id": 12, "heading": "Summer sale", "text": "Up to 50% off", "buttonText": "Shop now", "link": "/sale", "altText": "Summer sale banner", "image": "https://…", "order": 2 } }
```

**Delete:**
```json
{ "status": true, "message": "Carousel items deleted successfully" }
```

**Errors:**

| HTTP | Body | When |
|---|---|---|
| 422 | `{"status": false, "message": "<first error>", "errors": {"slides.0.image": ["The slides.0.image field must be an image."], …}}` | Invalid input (§7) |
| 404 | `{"status": false, "message": "Carousel item not found."}` | get-single / update-carousel: `{id}` is not one of this store's slides |
| 404 | `{"status": false, "message": "No matching carousel items found"}` | delete-carousel: none of the IDs are this store's |
| 400 | `{"status": false, "message": "Store not selected or token invalid."}` | No store context |
| 500 | `{"status": false, "message": "Failed to create carousel slides"}`, or `"Failed to update carousel slides"`, `"Failed to delete carousel items"`, `"Failed to retrieve carousels"`, `"Failed to retrieve the carousel item"` | Unexpected error. It's logged on the server, and nothing was saved. |

## 6. Requests

### 6.1 GET `get-carousel`
No parameters.

### 6.2 GET `get-single/{id}`
`{id}` is a slide ID.

### 6.3 POST `add-carousel`
Adds every entry of `slides` as a new slide and saves `settings.swapInterval` when it's sent. Everything runs in one transaction: if any slide fails, nothing is saved.

Send `multipart/form-data` when there are images. A JSON body with the same keys also works when there are no images.

| Field | Required | Rule |
|---|---|---|
| `slides` | **yes** | Array with at least 1 entry |
| `slides[i][heading]` | no | string, max 255 |
| `slides[i][text]` | no | string, max 65,535 |
| `slides[i][buttonText]` | no | string, max 255 |
| `slides[i][link]` | no | string, max 255 (not checked as a URL) |
| `slides[i][altText]` | no | string, max 255 |
| `slides[i][order]` | no | integer ≥ 0: the position to insert at (1 = first). Omitted: after the last slide. |
| `slides[i][image]` | no | file; image of type jpg, jpeg, png, gif or webp; **max 5 MB** (5120 KB) |
| `settings[swapInterval]` | no | integer 1–600 (seconds). Omitted: the saved value is kept. |

Text values are trimmed, and an empty text is saved as `null`.

### 6.4 POST `update-carousel/{id}`
`{id}` must be one of this store's slides; otherwise the response is 404. Everything in the request is applied in one transaction, and the response is the whole carousel.

| Field | Meaning |
|---|---|
| `heading`, `text`, `buttonText`, `link`, `altText`, `order`, `image`, `removeImage` (top level) | Edit **slide `{id}`**. Same rules as the `slides[i][…]` fields below. |
| `slides[i][id]` | An existing slide of this store: that slide is edited. **Omit `id` to add a new slide.** An ID of another store or an unknown ID returns 422 (`slides.i.id`). |
| `slides[i][heading]`, `[text]`, `[buttonText]`, `[link]`, `[altText]` | Same rules as in create. |
| `slides[i][order]` | integer ≥ 0: move the slide to that position (1 = first). |
| `slides[i][image]` | A new image file: replaces the slide's image. |
| `slides[i][removeImage]` | `1` (form data) or `true` (JSON): removes the slide's image (no new file). `0` / omitted: no change. |
| `removeSlideIds[]` | IDs of slides to delete (this store's only; otherwise 422 `removeSlideIds.i`). |
| `settings[swapInterval]` | integer 1–600: saved. |

How the fields apply when editing a slide:

| What you send | Result |
|---|---|
| Field **not sent** | Unchanged |
| Field sent **empty** (`""`) or `null` | **Cleared** (saved as `null`) |
| Field sent with a value | Set |
| No new `image` file | The current image is kept |
| A new `image` file | Replaces the image. The old file is deleted from storage after the change is saved. |
| `removeImage=1` | Removes the image. The file is deleted after the change is saved. |

Reordering:
- Each slide sent with an `order` is placed at that position.
- The other slides keep their relative order around it.
- Afterwards, all positions are renumbered 1…n.
- To set the full order explicitly, send every slide's `id` with its new `order` (1…n).

Slides that aren't mentioned in the request are unchanged; they're never deleted implicitly.

### 6.5 DELETE `delete-carousel/{id}`
`{id}` is one slide ID or a comma-separated list (`12,13,15`). Only this store's slides are deleted; IDs of other stores are ignored. Their images are deleted from storage after the deletion is saved, and the remaining slides are renumbered 1…n.

## 7. Validation (422)

422 is returned when:
- `slides` is missing or empty (add-carousel);
- a text field is not a string, or is too long;
- `order` is not an integer, or is negative;
- `image` is not an image file, isn't one of jpg/jpeg/png/gif/webp, or is larger than 5 MB;
- `swapInterval` is not an integer from 1 to 600;
- `removeImage` is not a boolean (form data: `1`/`0`; JSON: `true`/`false`/`1`/`0`);
- `slides[i][id]` or `removeSlideIds[i]` is not one of this store's slides.

Nothing is saved when validation fails. Field keys in `errors` follow the request: `slides.0.image`, `settings.swapInterval`, `removeSlideIds.1`, and so on.

## 8. cURL

```bash
H=(-H "Authorization: Bearer $TOKEN" -H "X-Store-Hash: store-abcdefghijkl" -H "Accept: application/json")
API=https://api.example.com/api/dashboard/carousels

# List
curl "${H[@]}" "$API/get-carousel"

# One slide
curl "${H[@]}" "$API/get-single/12"

# Create two slides with images, and save the interval
curl "${H[@]}" -X POST "$API/add-carousel" \
  -F "settings[swapInterval]=8" \
  -F "slides[0][heading]=Summer sale" -F "slides[0][text]=Up to 50% off" \
  -F "slides[0][buttonText]=Shop now" -F "slides[0][link]=/sale" -F "slides[0][altText]=Summer sale banner" \
  -F "slides[0][image]=@./summer.jpg" \
  -F "slides[1][heading]=New arrivals" -F "slides[1][image]=@./new.png"

# Update: edit slide 12 (clear its text, move it to position 3), replace slide 13's image,
# add a slide at position 1, delete slide 15, change the interval
curl "${H[@]}" -X POST "$API/update-carousel/12" \
  -F "settings[swapInterval]=10" \
  -F "slides[0][id]=12" -F "slides[0][heading]=Summer sale - last days" -F "slides[0][text]=" -F "slides[0][order]=3" \
  -F "slides[1][id]=13" -F "slides[1][image]=@./new-v2.png" \
  -F "slides[2][heading]=Flash deal" -F "slides[2][order]=1" \
  -F "removeSlideIds[]=15"

# Update only slide 12 (top-level fields) and remove its image
curl "${H[@]}" -X POST "$API/update-carousel/12" -F "buttonText=Buy now" -F "removeImage=1"

# Delete one slide, or several
curl "${H[@]}" -X DELETE "$API/delete-carousel/12"
curl "${H[@]}" -X DELETE "$API/delete-carousel/13,14"

# Storefront (no login)
curl -H "X-Store-Hash: store-abcdefghijkl" -H "Accept: application/json" https://api.example.com/api/web/carousels/get-carousel
```

## 9. TypeScript

```ts
const API = `${import.meta.env.VITE_API_URL}/api/dashboard/carousels`;

export interface CarouselSlide {
  id: number; heading: string | null; text: string | null; buttonText: string | null;
  link: string | null; altText: string | null; image: string | null; order: number;
}
export interface Carousel { status: true; message: string; settings: { swapInterval: number }; slides: CarouselSlide[] }
export interface ApiError { status: false; message: string; errors?: Record<string, string[]> }

/** A slide to save: with `id` = edit that slide, without = new slide. */
export interface SlideInput {
  id?: number;
  heading?: string | null; text?: string | null; buttonText?: string | null; link?: string | null; altText?: string | null;
  order?: number;          // position, 1 = first
  image?: File;            // new image (jpg/png/gif/webp, max 5 MB)
  removeImage?: boolean;   // remove the current image
}

const headers = (token: string, storeHash: string): HeadersInit =>
  ({ Authorization: `Bearer ${token}`, 'X-Store-Hash': storeHash, Accept: 'application/json' });

async function parse<T>(res: Response): Promise<T> {
  const body = await res.json();
  if (!res.ok || body.status === false || body.success === false) throw body as ApiError; // 422: body.errors per field
  return body as T;
}

function toForm(slides: SlideInput[], opts: { swapInterval?: number; removeSlideIds?: number[] } = {}): FormData {
  const form = new FormData();
  slides.forEach((s, i) => {
    if (s.id !== undefined) form.append(`slides[${i}][id]`, String(s.id));
    (['heading', 'text', 'buttonText', 'link', 'altText'] as const).forEach((key) => {
      // undefined = unchanged; null or '' = clear
      if (s[key] !== undefined) form.append(`slides[${i}][${key}]`, s[key] ?? '');
    });
    if (s.order !== undefined) form.append(`slides[${i}][order]`, String(s.order));
    if (s.image) form.append(`slides[${i}][image]`, s.image);
    if (s.removeImage) form.append(`slides[${i}][removeImage]`, '1');
  });
  if (opts.swapInterval !== undefined) form.append('settings[swapInterval]', String(opts.swapInterval));
  (opts.removeSlideIds ?? []).forEach((id) => form.append('removeSlideIds[]', String(id)));
  return form;
}

export const carouselApi = {
  list: (t: string, h: string) => fetch(`${API}/get-carousel`, { headers: headers(t, h) }).then(parse<Carousel>),
  get: (t: string, h: string, id: number) =>
    fetch(`${API}/get-single/${id}`, { headers: headers(t, h) })
      .then(parse<{ status: true; message: string; settings: { swapInterval: number }; slide: CarouselSlide }>),
  create: (t: string, h: string, slides: SlideInput[], swapInterval?: number) =>
    fetch(`${API}/add-carousel`, { method: 'POST', headers: headers(t, h), body: toForm(slides, { swapInterval }) }).then(parse<Carousel>),
  /** `anchorId`: any existing slide of the carousel (e.g. the one being edited). */
  update: (t: string, h: string, anchorId: number, slides: SlideInput[], opts: { swapInterval?: number; removeSlideIds?: number[] } = {}) =>
    fetch(`${API}/update-carousel/${anchorId}`, { method: 'POST', headers: headers(t, h), body: toForm(slides, opts) }).then(parse<Carousel>),
  remove: (t: string, h: string, ids: number[]) =>
    fetch(`${API}/delete-carousel/${ids.join(',')}`, { method: 'DELETE', headers: headers(t, h) })
      .then(parse<{ status: true; message: string }>),
};
```

## 10. Recommended frontend flow

1. **Load:** `get-carousel`. Render `slides` as returned, already sorted by `order`, and show `settings.swapInterval`.
2. **Add slides:**
   - with no slides yet: use `add-carousel`;
   - otherwise: use `add-carousel`, or `update-carousel/{anyId}` with entries that have no `id`.
3. **Edit (one save for the whole form):** call `update-carousel/{anyExistingId}` with:
   - every edited slide, with its `id` and only the fields that changed (send `""` to clear a field);
   - new slides, without `id`;
   - `removeSlideIds[]` for slides the user deleted;
   - `order` for every slide if the user reordered them (1…n);
   - `settings[swapInterval]`.
4. **Delete from the list:** `delete-carousel/{id}`, or `delete-carousel/{id1,id2}`.
5. **After every write:** replace the local state with the response's `slides` and `settings`. On create and update they're the whole carousel, with the final IDs, positions and image URLs.
6. **Errors:** on 422, show `errors[field][0]` next to the field: `slides.{i}.{field}`, `settings.swapInterval` or `removeSlideIds.{i}`. A 422 or 500 means nothing was saved.

## 11. Notes and limitations

- **Old route spellings:** `get-crousel` and `add-crousel` no longer exist (404). The storefront must call `/api/web/carousels/get-carousel`.
- **One carousel per store:** there's no carousel ID. `{id}` in `get-single`, `update-carousel` and `delete-carousel` is a **slide** ID.
- **Pagination:** the list isn't paginated. It returns all of the store's slides.
- **Image cleanup:** a replaced or removed image is deleted from storage after the change is committed, through the queued media-cleanup job. Every upload gets its own storage key, so a deleted file is never used by another slide.
- **Order renumbering:** `order` values are renumbered 1…n after every change. Slides saved earlier with duplicate positions get distinct positions on the first change.
