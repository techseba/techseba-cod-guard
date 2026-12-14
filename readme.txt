=== Techseba COD Guard for WooCommerce ===
Contributors: techseba
Tags: woocommerce, cash on delivery, cod, fake order, bangladesh
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reduce fake cash-on-delivery orders in Bangladeshi WooCommerce stores: mobile number validation, duplicate detection, phone blocklist and risk notes.

== Description ==

Cash on delivery is how most customers in Bangladesh shop online — and fake or impulse COD orders are how many stores lose money on returned parcels. **Techseba COD Guard for WooCommerce** helps you spot risky orders before you dispatch them.

**What it does**

* **Bangladeshi mobile number validation** — checkout requires a valid 11-digit mobile number starting with 01. Bengali digits (০-৯), spaces, dashes and +880 prefixes are accepted and normalized automatically, so real customers are never blocked by formatting.
* **Duplicate order detection** — if the same phone number orders again within a window you choose (24 hours by default), the order is flagged for review, or blocked at checkout if you prefer.
* **Phone blocklist** — add numbers that repeatedly place fake orders and their orders are refused at checkout.
* **Order risk note** — every new order gets a note showing how many previous orders that phone number has placed and how many were cancelled or failed, plus a Low / Medium / High risk badge in the admin order list.

**Works with both checkouts**

Validation runs on the classic (shortcode) checkout and on the block checkout through the WooCommerce Store API. The plugin is compatible with High-Performance Order Storage (HPOS).

**Private by design**

Every check runs on your own site against your own orders. No customer data is sent to any external server, ever.

**Settings**

Go to **WooCommerce → COD Guard** to turn each feature on or off, set the duplicate window, choose flag-or-block, and manage your blocklist. The settings page also shows a summary of today: total orders, orders flagged as possible duplicates, high-risk orders, and how many numbers are on your blocklist.

== Installation ==

1. Install and activate WooCommerce if you have not already.
2. Upload the plugin through **Plugins → Add New → Upload Plugin**, or unzip it into `/wp-content/plugins/`.
3. Activate **Techseba COD Guard for WooCommerce**.
4. Open **WooCommerce → COD Guard** and adjust the settings to your store.

== Frequently Asked Questions ==

= Does it work with the block checkout? =

Yes. Phone validation, the blocklist and duplicate blocking all run on the block checkout via the Store API, as well as on the classic checkout.

= Will real customers be blocked by number formatting? =

No. Bengali digits, spaces, dashes, brackets and +880 / 880 prefixes are normalized before validation, so ০১৭১২-৩৪৫৬৭৮ and +880 1712 345678 are both accepted as 01712345678.

= What counts as a duplicate order? =

A new order from a phone number that already placed an order within your chosen window (24 hours by default), excluding cancelled and failed orders. You can either flag such orders for review or block them at checkout.

= How is the risk level calculated? =

From the phone number's own history in your store: two or more previous cancelled/failed orders is High risk; one cancelled/failed order, or a duplicate within the window, is Medium; otherwise Low.

= Does the plugin send data anywhere? =

No. There are no external requests, no tracking and no third-party services. Everything is checked locally against your own orders.

= What happens when I uninstall? =

The plugin settings are removed. Order notes and risk badges already saved on past orders remain, as they are part of your order history.

== Screenshots ==

1. COD Guard settings page under the WooCommerce menu, with today's order summary.
2. Risk badge and duplicate flag in the admin order list.
3. Risk note on an individual order.

== Changelog ==

= 1.1.0 =
* New: redesigned settings page with Techseba branding, card-based sections and toggle switches.
* New: today's summary on the settings page — total orders, flagged possible duplicates, high-risk orders and blocklist size (read from your own orders, HPOS compatible).
* No changes to checkout checks or saved settings; existing settings carry over as-is.

= 1.0.1 =
* Fix: text domain aligned with the plugin slug (techseba-cod-guard-for-woocommerce) for WordPress.org i18n.

= 1.0.0 =
* Initial release: Bangladeshi mobile validation (classic + block checkout), duplicate order detection with flag/block modes, phone blocklist, order risk notes and order-list risk badges. HPOS compatible.
