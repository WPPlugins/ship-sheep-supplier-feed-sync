=== Ship Sheep Supplier Feed Sync for WooCommerce ===
Contributors: dropsheep
Tags: dropshipping, woocommerce, supplier, product import, stock sync
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to a dropshipping supplier's CSV or XML feed: browse the catalog, create products in bulk and keep stock and prices in sync.

== Description ==

Ship Sheep connects your WooCommerce store to a dropshipping supplier that publishes its products in a **CSV or XML feed**. Pick the products you want from the supplier's catalog, create them in your store in a few clicks, and let Ship Sheep keep stock and prices up to date every day.

= What you can do with Ship Sheep =

* **Connect one supplier** with a CSV or XML feed (URL, with optional authentication: user and password, token, header or URL parameter). Ready-made settings for **vidaXL** and **Google Shopping feeds**, plus a custom connection for any other CSV or XML file.
* **Map the columns on screen**: test the connection, see real values from the feed and choose which column is the name, EAN, cost, RRP, stock, brand, images and category. Common column names are recognized automatically.
* **Browse the supplier catalog** inside WordPress, with search and filters by brand, category, stock and price. Products already in your store are marked.
* **Create products in bulk**: simple products with title, description, images, brand, EAN (GTIN), SKU and category, created in the background so you can keep working.
* **Map supplier categories** to your store categories by name, with automatic suggestions.
* **Sync stock and prices once a day**, plus a "Sync now" button. Every change is logged, and a preview shows what the next sync would do before it touches anything.
* **Simple pricing**: cost price + your margin, converted to your store VAT, with price rounding (for example ending in ,99).
* **Setup wizard** that takes you from zero to your first products in a few minutes.
* **Translation ready**: translations come from translate.wordpress.org, and each user can pick any installed language for the plugin screens.

= Need more? The Pro version =

Ship Sheep is free and fully functional for one supplier. When your store grows, [the Pro version](https://infinityplugins.com/ship-sheep/?utm_source=shipsheep&utm_medium=readme) adds:

* **Unlimited suppliers**, and the same product (EAN) from several suppliers shown once, always sold at the **cheapest price**, with automatic switching when one runs out of stock.
* **API / JSON sources** and ready-made connections for **AliExpress, Shopify stores, BrandsGateway and Wholesale2B**.
* **Variable products** (sizes, colors) with their variations.
* **Hourly stock sync** and protection against incomplete feeds and abnormal price jumps.
* **Advanced pricing**: supplier RRP converted to your VAT, margin per supplier and per category, minimum margin and final adjustment.
* **Automatic translation** of product names and descriptions (DeepL or Azure).
* Categories by supplier ID, product status at the supplier (active, sold out, discontinued), orders grouped by supplier, WP-CLI, automatic updates and email support.

Upgrading keeps everything: the Pro version uses the same supplier, products and settings, and deactivates the Lite version for you.

= External services =

Ship Sheep does not send any data to us or to any other service of ours. It only connects to the addresses **you** enter:

* **Your supplier's feed URL** (CSV or XML). The plugin downloads the file you configured, when you test the connection, update the catalog, or when the daily sync runs. If you enter credentials for the feed (user and password, token, header or URL parameter), they are sent only to that URL. What is collected and how it is used is governed by your supplier's own terms and privacy policy.
* **Product image URLs** listed in that feed. The catalog screen shows these images directly from the supplier's address, and they are downloaded into your Media Library when you create products.

Links to infinityplugins.com in the admin screens are ordinary links: nothing is loaded from that site unless you click them.

== Installation ==

1. Install and activate **WooCommerce**.
2. Install Ship Sheep from **Plugins → Add New** (search for "Ship Sheep") or upload the zip, then activate it.
3. Open **Ship Sheep** in the admin menu. The setup wizard asks for your supplier's feed URL, tests it and suggests the columns.
4. Go to **Ship Sheep → Catalog**, select products and click **Create in store**.

The daily sync runs with WooCommerce's Action Scheduler. For reliable timing on low-traffic sites, set up a real server cron job that calls `wp-cron.php`.

== Frequently Asked Questions ==

= Which suppliers work with Ship Sheep? =

Any supplier that gives you a product file in CSV or XML at a fixed URL. vidaXL and Google Shopping (Merchant Center) feeds are pre-configured; for others, use the custom connection and map the columns on screen.

= Is Ship Sheep affiliated with vidaXL, Google or WooCommerce? =

No. vidaXL, Google, Google Shopping, Merchant Center and WooCommerce are trademarks of their respective owners. Ship Sheep only reads feeds in their public formats and is not affiliated with or endorsed by them.

= Can I connect more than one supplier? =

Ship Sheep connects one supplier. Several suppliers, with the cheapest price chosen automatically for products sold by more than one, are part of the Pro version.

= Does it create variable products? =

Ship Sheep creates simple products. Products with variants (sizes, colors) are marked in the catalog; creating them as variable products is part of the Pro version.

= How often are stock and prices updated? =

Once a day, at the time you choose, and whenever you click "Sync now". The Pro version can update stock every hour.

= Does Ship Sheep send orders to the supplier? =

No. Orders stay in WooCommerce and you place them with your supplier as you do today.

= What happens if I upgrade to the Pro version? =

Install and activate the Pro version. It uses the same supplier, products, category mapping and settings, and deactivates Ship Sheep automatically. You can then delete the Lite version; your data stays.

= What is removed when I delete the plugin? =

Deleting Ship Sheep always removes its scheduled tasks. Its supplier, catalog and settings are removed only if you tick "Delete Ship Sheep's suppliers, catalog and settings" in the Dashboard first. Products created in your store are always kept. If the Pro version is installed, no data is removed, because both use the same data.

== Screenshots ==

1. Setup wizard: connect the supplier feed and test it.
2. Column mapping with real values from the feed.
3. Supplier catalog with filters, ready to create products in bulk.
4. Prices: cost + margin, store VAT and rounding.
5. Sync preview and change log.
6. Lite vs Pro comparison.

== Changelog ==

= 1.0.4 =
* Fixed: the catalog selection bar showed "selecionados" instead of the translated "selected".
* Fixed: Pro feature lists showed two check marks per line.
* Fixed: some screen reader labels in the catalog were not translated.

= 1.0.3 =
* Author and plugin links now point to Infinity Plugins (infinityplugins.com), the owner of Ship Sheep.

= 1.0.2 =
* Renamed to Ship Sheep Supplier Feed Sync for WooCommerce (new slug: ship-sheep-supplier-feed-sync).

= 1.0.1 =
* Review fixes: escaping, sanitization, nonces, prefixes, private storage folder.

= 1.0.0 =
* First release on WordPress.org.

== Upgrade Notice ==

= 1.0.4 =
Small interface fixes in the catalog and the Pro feature lists.

= 1.0.3 =
Author details updated.

= 1.0.2 =
New plugin name.

= 1.0.1 =
Review fixes.

= 1.0.0 =
First release.
