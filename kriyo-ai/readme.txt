=== Kriyo AI ===
Contributors: kriyo-ai
Tags: publishing, rest-api, woocommerce
Requires at least: 6.6
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A scoped, administrator-controlled publishing connection for WordPress and simple WooCommerce products.

== Installation ==
Upload the ZIP, activate on an individual site, and open Kriyo AI in wp-admin.
Both connection and publishing switches start OFF. Enable the connection, select content and a real publishing account, save, and generate a once-visible key. Send it only in HTTPS Authorization headers. Enable publishing separately when ready.

== Permissions ==
Connection OFF blocks external operations. Publishing OFF allows authorized discovery and reads but blocks all content/media writes. Publishing ON allows immediate authorized publication; there is no approval queue or replay queue.
WooCommerce appears only when active and requires explicit enablement. Inventory needs its own permission. No orders, customers, payment or refund access is provided.

== Deactivation and uninstall ==
Deactivation invalidates the connection. Reactivation requires reconnecting. Uninstall removes plugin-owned options, audit/rate tables and receipts; website content, products and media remain.

== Limitations ==
No existing Superagento pairing in phase 1. One connection per site. No network activation. Standard REST-enabled public types only. Draft/publish statuses; no delete. Non-downloadable simple products only. No arbitrary metadata, authors or remote file fetches. MySQL GET_LOCK and HTTPS required. Maximum 10,000 permanent mutation receipts; new writes stop at that limit rather than losing deduplication history.

== Changelog ==
= 1.0.0 =
Initial site-local API, scoped connection, admin interface, content/media adapter and opt-in WooCommerce product adapter.
