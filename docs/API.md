# Phase 2 integration contract

Base URL: the site's `rest_url('kriyo-ai/v1')`, normally `https://site.example/wp-json/kriyo-ai/v1`. The local admin displays the actual endpoint. On sites using plain permalinks, use WordPress's `?rest_route=/kriyo-ai/v1/...` form. Neither key nor any secret belongs in that query string.

Send `Authorization: Bearer <connection-key>` over HTTPS. This key is valid only for Kriyo's routes. It does not authenticate `/wp/v2`, wp-admin, AJAX settings or other plugins. This release supplies the WordPress API; no Nudge server pairing exists yet.

Every operation checks the current site switches, live credential, issued scopes, current scopes, enabled/issued types and the bound account’s current object capabilities. The two switches have independent meanings: connection OFF rejects all operations; publishing OFF rejects every mutation but permits authorized discovery/read.

## Routes

| Route | Methods | Scope |
|---|---|---|
| `/site` | GET | discover |
| `/types` | GET | discover |
| `/types/{type}/taxonomies` | GET | discover |
| `/types/{type}/taxonomies/{taxonomy}/terms` | GET | discover |
| `/content/{type}` | GET / POST | content:read / content:write |
| `/content/{type}/{id}` | GET / PATCH | content:read / content:write |
| `/content/{type}/{id}/publish` | POST | content:write |
| `/media` | POST | media:write |
| `/products/schema` | GET | discover + account product access |
| `/products/taxonomies` | GET | products:read |
| `/products/taxonomies/{taxonomy}/terms` | GET | products:read |
| `/products` | GET / POST | products:read / products:write |
| `/products/{id}` | GET / PATCH | products:read / products:write |
| `/products/{id}/publish` | POST | products:write |

Collection requests use `page` (1–100000) and `per_page` (1–100, default 20). Responses provide `items`, `page`, `per_page`, `total`, `total_pages`. Product list/read can return unsupported product types; consult `mutable_types` before enabling editing controls. There is no DELETE route.

Discovery returns `schema_version`, `plugin_version`, `configuration_revision`, identity/timezone, enabled modules and limits. Per-type discovery lists exact supported fields, statuses and assignable taxonomies. Safe public scalar registered fields are schema descriptions marked `writable:false, adapter_required:true`; no plugin-specific data is fabricated. Custom controllers, private/non-REST types and generic products are excluded.

## Mutation headers and examples

All writes—including PATCH and media upload—require:

```http
Authorization: Bearer <key-from-secret-storage>
Content-Type: application/json
X-Kriyo-Revision: <configuration_revision-from-site-discovery>
Idempotency-Key: <persisted-unique-operation-UUID>
```

Create and immediately publish a post (`POST /content/post`):

```json
{"title":"A new chapter","body":"<p>Our latest update.</p>","excerpt":"An update from our team.","slug":"a-new-chapter","status":"publish","taxonomies":{"category":[12],"post_tag":[18]},"featured_image":42}
```

IDs above are examples, not built-in terms/media. Discover actual terms and upload/select an editable attachment first. Create requires `title`; omitted status defaults to `draft`. PATCH accepts any supported subset, preserving omitted values. `featured_image:0` removes the image. An empty term array clears that taxonomy. `{}` is the only valid body for `/publish`.

Upload an image (`POST /media`):

```json
{"filename":"team-photo.png","mime_type":"image/png","data":"<base64-encoded-image-bytes>"}
```

Only JPEG/PNG/WebP. Maximum decoded 5 MiB, 8 MiB request body, 8000 pixels per dimension and 16 million pixels. Extension, claimed MIME, detected MIME and image parser must agree. WordPress re-encodes the accepted image. No external URLs, SVG, GIF, arbitrary file formats, paths or object-ID input.

Create a simple product (`POST /products`):

```json
{"type":"simple","name":"Mint notebook","description":"<p>A thoughtful everyday notebook.</p>","sku":"NOTE-MINT-01","regular_price":"25.00","sale_price":"20.00","currency":"USD","category_ids":[9],"tag_ids":[],"image_ids":[42],"status":"publish"}
```

Use the store's discovered currency/precision. Prices are decimal strings; empty clears a price. Sale requires and cannot exceed regular. Category/tag IDs must belong to product taxonomies. The first image is featured; subsequent images form the gallery. An empty image array clears both. Optional `manage_stock` (boolean), `stock_quantity` (integer 0–100000000), and `stock_status` (`instock`, `outofstock`, `onbackorder`) require both the inventory switch and `inventory:write` in the issued/current scopes.

Success returns ID, actual type/status and permalink; upload returns attachment ID, URL and MIME. Create/upload return 201; updates/publish return 200. Strings use UTF-8 byte limits. HTML is sanitized with WordPress allowlists, registered shortcodes and HTML comments are removed, and no arbitrary metadata or author is accepted.

## Idempotency and recovery

Persist the operation UUID, exact method/path/body and configuration revision **before** sending. A site-wide unique receipt reserves the key while a MySQL advisory lock serializes mutations. The canonical payload fingerprint includes the credential generation, method and route. Reusing a key for a different request (including a different credential generation) returns 409. A completed identical request returns the original result with `Idempotency-Replayed:true`; read the returned ID to obtain its current state.

Permissions are rechecked before replay. A configuration change returns 409 `kriyo_stale_configuration`; refresh discovery, show the new permissions to the caller, and explicitly decide whether to resubmit. The plugin does not replay anything when switches are reenabled; connecting clients must follow the same rule.

Timeouts do **not** prove failure. Retry the same request/key to obtain its receipt. A pending/uncertain receipt returns `kriyo_outcome_unknown` and never executes again. It may include `data.object_id` when that ID was captured. If WordPress saved an object before throwing and before returning its ID, that field can be zero. An administrator must inspect the site content list and Activity, match the intended operation, and reconcile the client to the existing ID. Do not edit receipt rows or use a new key blindly. If the administrator establishes that no object exists, the user can explicitly initiate a new logical operation with a new UUID. There is no automatic recovery queue.

Receipts retain their fingerprint/outcome permanently, bounded by 10,000 entries per site. At capacity, 507 refuses new writes; completed receipts can still be read/replayed under current permissions. This protects against duplicates at the expense of a deliberate v1 capacity limit. Deactivation retains receipts; uninstall removes them, so reinstall starts a new deduplication domain and requires reconnection.

## Errors

WordPress error format: `{"code":"kriyo_…","message":"Actionable explanation","data":{"status":403}}`. Malformed JSON may be rejected by core as `rest_invalid_json` before plugin dispatch. 401 invalid/missing key; 403 switches/scope/capability/type/dependency; 404 missing or wrong-type object; 409 stale config/key conflict/uncertainty; 413 body limit; 415 image or content type; 422 unsupported product mutation; 429 rate limit; 503 lock/receipt unavailable; 507 receipt capacity. Never log request headers, raw keys or uploaded bodies.

Limits: 120 reads and 30 writes per credential per minute; invalid credentials are also bounded per salted client-IP hash. Rate and lock responses from dispatch carry Retry-After. Retry with the same idempotency key, never a newly generated key merely because a request timed out. Site/proxy-level denial-of-service protection remains the host's responsibility.

## Connecting a client

Use `docs/openapi.json` to implement your phase-2 client. The `docs/examples/post.json` file is a minimal publication payload. A connecting client must validate HTTPS certificates, keep the bearer credential in trusted secret storage, refuse credential forwarding on redirects, and persist the logical request's idempotency key before sending a write.

The development reference client and test harness have been removed from this distribution. No runtime script or build tool is required by the plugin. The contract and request examples above remain the integration reference.
