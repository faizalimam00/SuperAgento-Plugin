# Kriyo AI

Kriyo AI lets an authorized client such as Nudge discover and publish content on a WordPress website. The site administrator chooses the publishing account, available content and permissions. The plugin also supports image uploads and an optional WooCommerce simple-product adapter.

## Version

| Item | Value |
| --- | --- |
| Plugin version | **1.0.0** |
| API schema | **1.0** |
| Plugin directory / slug | `kriyo-ai` |
| REST namespace | `kriyo-ai/v1` |
| PHP namespace | `KriyoAI` |
| Minimum WordPress / PHP | WordPress **6.6** / PHP **8.1** |
| License | GPL-2.0-or-later |
| WordPress upload ZIP | `dist/kriyo-ai-1.0.0.zip` |

The version is declared in `kriyo-ai/kriyo-ai.php` and `kriyo-ai/readme.txt`, shown in the plugin's Settings screen, and returned by `/site`. Nudge's phase-2 integration is separate application code; it does not change this plugin's version or API contract. This README update does not change the runtime plugin or require a new ZIP.

## How it works

```text
WordPress administrator chooses permissions and generates a connection key
    ↓
Nudge stores the key in its backend vault and discovers the site's permissions
    ↓
The user configures a WordPress workflow node and explicitly runs its action
    ↓
Kriyo checks the key, current permissions, revision and operation receipt
    ↓
WordPress saves the content and returns its ID, actual status and permalink
```

WordPress stores only the connection key's hash. Every request checks the publishing user's current WordPress capabilities, the key's scopes, enabled content types and global switches. Keys work only on Kriyo routes; they cannot sign in to wp-admin or authenticate the core `/wp/v2` API.

There is **no per-post approval queue**. With publishing enabled, an authorized publish request takes effect immediately. Saving configuration or connecting a client does not publish anything.

## Install

1. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**.
2. Select `dist/kriyo-ai-1.0.0.zip`, install it, and activate it on the individual site.
3. Open **Kriyo AI** in the WordPress admin menu.

Alternatively, copy the `kriyo-ai` directory into `wp-content/plugins/` and activate it. Do not upload the entire Nudge repository.

The host needs HTTPS with a valid certificate, MySQL/MariaDB with `GET_LOCK`, writable uploads and a supported WordPress image editor. Network activation is unsupported; multisite installations must activate and configure the plugin separately on each site.

## Setup and first publication

### In WordPress

1. In **Overview**, turn **Enable Kriyo connection** ON and save.
2. In **Content permissions**, select posts and any pages or compatible custom types you want to allow, then save. Careers/jobs appear only if a real compatible type exists.
3. In **Connection**, select an existing publishing account. For ordinary posts, select `discover`, `content:read` and `content:write`. Add `media:write` if images will be uploaded. Save these choices.
4. In **Overview**, turn **Allow publishing** ON and save when ready to permit writes.
5. In **Connection**, click **Generate connection key** and securely copy the once-visible key.
6. In **Settings → Site diagnostics**, copy the **API endpoint**. This is different from the home-page **Site URL** copied on the Connection screen.

Typical endpoint:

```text
https://site.example/wp-json/kriyo-ai/v1
```

For a WordPress subdirectory or plain permalinks, copy the exact endpoint shown by the plugin, for example:

```text
https://site.example/blog/wp-json/kriyo-ai/v1
https://site.example/blog/?rest_route=/kriyo-ai/v1
```

Never append a key to the URL. Generating another key immediately revokes the previous one. Expanding content types or scopes requires saving those permissions and generating a replacement key; changing the publishing account also requires reconnecting.

### In Nudge, when the phase-2 integration is installed

1. Open **Connections → WordPress · Kriyo AI**.
2. Enter a connection name, the exact **API endpoint**, and the connection key. Click **Test and connect**. No WordPress.com OAuth application or developer credentials are needed.
3. Add a **WordPress** node to a workflow. Select the website and a discovered content type, such as Posts (`post`).
4. Choose **Create and publish**, enter a title and body, and optionally select real categories/tags or provide an attachment ID.
5. Click **Post to WordPress** for literal node values, or explicitly run the workflow when values come from earlier nodes.
6. Inspect the **Output result** for the actual WordPress ID, status and permalink, then check the content on the site.

For an unpublished first attempt, choose **Create draft**. Saving or clicking Done only saves configuration. The phase-2 Nudge integration is still undergoing verification; its availability and QA status depend on the Nudge installation, not the plugin ZIP.

## Switches and connection management

Both switches start **OFF**.

| Setting | OFF | ON |
| --- | --- | --- |
| Enable Kriyo connection | Blocks every external Kriyo API operation; local settings remain accessible | Allows requests to be checked against the key and permissions |
| Allow publishing | Allows permitted discovery/reads, but blocks all content, product and media writes | Allows permitted writes, including immediate publication |

Turning a switch back on never automatically replays previous requests. After permission changes, a client must refresh discovery and review its configuration before starting new work.

There is one active key per WordPress site. Nudge can store multiple websites as separate connections. Use Nudge's explicit organization-sharing control where appropriate; generating separate plugin keys for multiple users would revoke the earlier key.

To stop access immediately, use **Connection → Revoke key** in WordPress. Disconnecting a site in Nudge removes Nudge's access locally; it does not remotely revoke the WordPress key.

## Admin screens

| Screen | Purpose |
| --- | --- |
| Overview | Connection health, last successful request, connection and publishing switches |
| Connection | Publishing account, scopes, key generation/rotation and revocation |
| Content permissions | Select compatible posts, pages and custom content types |
| Integrations | Enable the WooCommerce adapter and optional inventory permission when WooCommerce is active |
| Activity | Recent redacted site events and object IDs; up to 200 events from the last 30 days |
| Settings | HTTPS/account diagnostics, exact API endpoint, revision, version and removal guidance |

## WooCommerce

WooCommerce settings appear only while WooCommerce is active, including network-active installations. Kriyo never activates another plugin automatically.

1. Activate WooCommerce yourself if the site uses it.
2. Open **Kriyo AI → Integrations**, turn **Enable product connection** ON and save.
3. Add `products:read` and `products:write` in Connection scopes, save and generate a replacement key. Update the key in Nudge and review the refreshed node permissions.
4. Select the discovered product resource in Nudge. Supported mutations are for non-downloadable **simple products**: name, descriptions, SKU, decimal-string prices, product categories/tags and images.

Inventory fields additionally require **Allow inventory changes** and `inventory:write`. Other product types can be discovered/read where permitted, but cannot be edited by this adapter. Orders, customers, payments and refunds are outside this version.

## Files and folders

```text
nudge_plugin/
├── kriyo-ai/                    The directory installed in WordPress
│   ├── kriyo-ai.php             Plugin header/version, bootstrap and hooks
│   ├── uninstall.php           Removes plugin-owned data; retains site content
│   ├── branding.json          Display name, logo path and service URL
│   ├── readme.txt             WordPress package metadata and changelog
│   ├── LICENSE                GPL license
│   ├── assets/
│   │   ├── admin.css          Scoped wp-admin styles
│   │   ├── admin.js           Settings, switches, key dialog and copy controls
│   │   └── logo.svg           Local logo
│   └── includes/
│       ├── class-config.php   Settings, branding, credentials and dependencies
│       ├── class-store.php    Tables, locks, rate limits, receipts and activity
│       ├── class-access.php   Authentication, scopes and permission checks
│       ├── class-catalog.php  Site/type/taxonomy discovery and revisions
│       ├── class-content.php  Content reads/writes and validated image uploads
│       ├── class-products.php WooCommerce CRUD adapter and product validation
│       ├── class-api.php      REST routes, request dispatch and deduplication
│       └── class-admin.php    Admin screens and protected local settings actions
├── docs/
│   ├── API.md                 API behavior, permissions and recovery contract
│   ├── openapi.json           OpenAPI 3.1 contract
│   └── examples/post.json     Example publication payload
├── dist/                      Generated releases; ignored by Git
│   ├── kriyo-ai-1.0.0.zip     Installable WordPress ZIP
│   └── SHA256SUMS             Release checksum
├── README.md                  This guide
├── SECURITY.md                Security reporting guidance
└── .gitignore                 Plugin/documentation allowlist
```

The plugin has no npm or Composer runtime dependencies and no runtime CDN dependencies. Its JavaScript and CSS are already included; no asset build is required. Nudge's backend/frontend and its restored disposable test harness live outside this distribution.

Use **`nudge_plugin` as the root of the standalone GitHub repository**. Its `.gitignore` includes the runtime plugin and essential documentation while excluding ZIP releases, databases, secrets, dependencies and test tools. It does not untrack files already committed or change the parent Nudge repository's tracking rules.

## API contract and limits

See [API documentation](docs/API.md), [OpenAPI contract](docs/openapi.json) and [example payload](docs/examples/post.json) for exact routes and fields. Credentials travel only in HTTPS `Authorization: Bearer …` headers. Every write requires JSON, `X-Kriyo-Revision` and a durable `Idempotency-Key`.

- Supports permitted content reads, create/update/publish, taxonomy discovery and image upload. No public delete route, arbitrary authors, arbitrary metadata, taxonomy creation or remote image fetching.
- Images: JPEG, PNG or WebP; decoded maximum **5 MiB**, request maximum **8 MiB**, maximum **8000 pixels per dimension** and **16 million pixels**.
- Rates: **120 reads / 30 writes per credential per minute**. Collection results are paginated, up to 100 items per page.
- Up to **10,000 permanent mutation receipts per site**. At capacity, HTTP 507 stops new writes instead of discarding duplicate protection. Reconnecting is not a workaround.
- Retrying a timed-out write must reuse its exact request and idempotency key. `kriyo_outcome_unknown` requires checking the content/Activity and reconciling; never blindly publish again with a new key.
- A stale configuration revision requires refresh and explicit review. There is no automatic recovery or approval queue and no exactly-once delivery guarantee.

## Troubleshooting

| Symptom | Check |
| --- | --- |
| Nudge cannot reach WordPress over verified HTTPS | Use the API endpoint from Settings. Check that the backend can reach the host on HTTPS and that its certificate/chain is valid. This is a transport error, not confirmation that the key is wrong. |
| Request redirects | Copy the final canonical HTTPS endpoint. Nudge does not forward a key through redirects. |
| Key rejected | Confirm the connection switch is ON and the key has not been rotated, revoked or invalidated by deactivation. |
| Discovery works but writes fail | Check Allow publishing, issued scopes, selected types and the publishing account's current capabilities. |
| Page, career type or products missing | Check that the real type/dependency exists, is compatible and is explicitly enabled. Expanded access needs a replacement key. |
| Permissions changed / stale revision | Refresh the connection in Nudge and review the node's permissions before new work. |
| Stale revision persists after refresh / cached API response | Exclude Kriyo API URLs from the site's page/CDN cache and purge the old entries. A cache can keep returning an older permission revision even when WordPress settings are correct. See the LiteSpeed steps below. |
| Unknown write outcome | Check the returned object ID if available, then WordPress content and Activity. Do not create a replacement publication blindly. |

Production Nudge connections require publicly reachable HTTPS endpoints. Local/private destinations are blocked; the disposable local QA fixture has a narrowly scoped test-only exception.

### LiteSpeed Cache

Kriyo's authenticated API must not be page-cached. With LiteSpeed's **Cache REST
API** enabled, a site may serve older API responses even when they carry
`Cache-Control: no-store`. During manual integration testing, `/site` returned
revision 9 while another discovery route returned revision 11, both with
`X-LiteSpeed-Cache: hit`.

In **LiteSpeed Cache → Cache → Excludes → Do Not Cache URIs**, preserve existing
entries and add these as separate lines:

```text
/wp-json/kriyo-ai/v1
rest_route=/kriyo-ai/v1
```

Save, then use **LiteSpeed Cache → Toolbox → Purge All - LSCache** to remove the
old responses. This clears cache entries, not website content; pages rebuild their
cache when requested. The rules exclude Kriyo paths while retaining other page
caching. Apply equivalent exclusions at any CDN/host cache layer too. These are
site-administrator settings; Kriyo does not change another plugin's configuration.

In Nudge, choose **Refresh permissions**, review the available permissions, then
**Use current permissions** before starting a new intentional run. Refreshing
does not replay earlier work. See [LiteSpeed's cache exclusion guidance](https://docs.litespeedtech.com/lscache/lscwp/cache/#excludes-tab).

## Branding

Display branding lives in `kriyo-ai/branding.json` and can be overridden through the `kriyo_ai_brand` filter. When renaming a distribution, also update its WordPress header/readme display labels. Keep the plugin slug `kriyo-ai`, PHP namespace `KriyoAI`, storage keys and REST namespace `kriyo-ai/v1` stable.

## Package, deactivate and uninstall

From `nudge_plugin`, package only the installable directory:

```sh
mkdir -p dist
zip -r dist/kriyo-ai-1.0.0.zip kriyo-ai -x '*.DS_Store' '*/__MACOSX/*'
shasum -a 256 dist/kriyo-ai-1.0.0.zip > dist/SHA256SUMS
```

The ZIP must contain `kriyo-ai/kriyo-ai.php`, without an extra repository directory. Releases are ignored by Git; attach a ZIP to a GitHub Release or upload it directly to WordPress.

**Deactivation** invalidates the connection and stops external operations. Reactivation requires a new key. Published content remains.

**Uninstall** removes plugin-owned settings, credentials and tables, including receipts. It retains website content, products and media. Reinstalling therefore starts a new receipt history and requires reconnection; do not use uninstall/reinstall to retry an uncertain publication.

## Verification status

The phase-1 handoff recorded 116 local API/lifecycle/multisite/package checks and three browser scenarios, using WordPress 7.1.2, WooCommerce 11.1.1, PHP 8.4.11 and MySQL 9.5.0. These are historical plugin results, not evidence that the new Nudge integration has passed end-to-end testing.

As of **2026-09-23**, the phase-2 Nudge verification is paused for manual review at the user's request. Remaining integration, production-build and browser checks must be completed separately. Neither this README update nor the existing ZIP establishes compatibility with every production host.
# SuperAgento-Plugin
