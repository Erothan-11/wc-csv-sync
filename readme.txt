=== CSV Sync for WooCommerce ===
Tags: woocommerce, csv, import, stock, price
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 11.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Update price, sale price, stock and status of existing products from a supplier CSV, with a preview, background batches, a report and revert.

== Description ==

CSV Sync is for the recurring "here is this week's price and stock list" file from a distributor. It only updates products that already exist, only the fields you allow, and shows every change before anything is written.

* Upload a file or paste the text.
* Detects UTF-8, UTF-8 with BOM, UTF-16 and Windows-1252, and the `;` `,` tab or `|` separator.
* Reads decimal commas (12,50 and 1.234,50).
* Finds products by SKU, or by EAN/GTIN using the WooCommerce GTIN field (9.2+) and a fallback meta key such as `_barcode`.
* Fields: regular price, sale price, stock quantity, stock status, product status.
* Options: only lower stock, ignore empty cells, skip products in some categories, remove the sale price in some categories.
* Preview with current and new values and counts of products not found, duplicates, invalid numbers and other skipped rows.
* Applies in background batches with Action Scheduler.
* Downloadable CSV report for every run.
* Stores the previous value of every changed field and can revert the last run. Values changed after the run are left alone and reported.
* WP-CLI: `wp csv-sync preview`, `apply`, `revert`, `runs`, `report`.
* Never creates or deletes products. All writes go through the WooCommerce product API.
* Spanish translation included. Compatible with HPOS.

== Installation ==

1. Upload the `wc-csv-sync` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate the plugin. Two tables are created for runs and their changes.
3. Go to WooCommerce > CSV Sync.

== Frequently Asked Questions ==

= Will it create the products that are not in my store? =

No. Rows that do not match a product are listed as "Not found" in the preview and the report.

= My EAN codes show up as 8.41E+12. =

The spreadsheet converted the column to a number. Format the column as text and export again. These rows are flagged in the preview.

= Can I undo an import? =

Yes, the most recent applied run can be reverted from its page or with `wp csv-sync revert`. To undo an older run, revert the newer ones first.

= How do I run it from cron? =

`wp csv-sync apply /path/to/file.csv --map=sku:SKU,price:PVP,stock:Stock --only-lower-stock --yes`

== Changelog ==

= 1.0.0 =
* First release.
