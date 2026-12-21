# CSV Sync for WooCommerce

![PHP](https://img.shields.io/badge/PHP-7.4+-777BB4?style=flat-square&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.0+-21759B?style=flat-square&logo=wordpress&logoColor=white)
![WooCommerce](https://img.shields.io/badge/WooCommerce-7.0+-96588A?style=flat-square&logo=woocommerce&logoColor=white)
![License: GPL v2](https://img.shields.io/badge/License-GPLv2-blue?style=flat-square)

Updates the price, sale price, stock and status of existing WooCommerce products from a supplier CSV. You see every change before it happens, it is applied in background batches, and the last run can be reverted.

**Author:** Fran Rudes ([@Erothan-11](https://github.com/Erothan-11))

---

## Why this exists

We sell miniatures and paints across several WooCommerce stores. Distributors send price and stock updates as spreadsheets, each with its own columns, separators and decimal commas, and the stock CSV importer kept overwriting things we did not want touched: sale prices on fixed-price books, stock we had already sold in the shop, products we had set aside. I wanted a tool that only changes the fields I pick, shows me the exact before and after first, never creates products, and lets me undo the whole thing when a supplier file turns out to be wrong.

## Features

- Upload a file or paste the CSV text
- Encoding detection: UTF-8, UTF-8 with BOM, UTF-16 (Excel "Unicode text") and Windows-1252 (Excel "CSV")
- Separator detection: `;`, `,`, tab and `|`
- Decimal comma support (`12,50`, `1.234,50`), with auto, comma or dot mode
- Products found by SKU, or by EAN/GTIN/UPC/ISBN using WooCommerce's own field (9.2+) with a fallback meta key (default `_barcode`); short numeric codes are also tried with leading zeros
- Column mapping guessed from the header (`SKU`, `Referencia`, `EAN`, `PVP`, `Precio`, `Stock`, `Cantidad`...)
- Choose which fields may change: regular price, sale price, stock quantity, stock status, product status
- Options:
  - only lower stock (never raise quantities)
  - ignore empty cells (or treat an empty sale price as "remove the sale")
  - do not touch products in these categories (subcategories included)
  - remove the sale price for products in these categories (for example fixed-price books)
- Preview with counts and a table of current vs new values, plus every row that will not be applied and why: not found, duplicated in the file, shared by several products, invalid number, excluded category, sale price not below regular price, stock not managed, variable parent
- Apply in batches through Action Scheduler (bundled with WooCommerce), so large files do not hit PHP time limits
- All writes go through the WooCommerce product objects (`set_regular_price()`, `set_stock_quantity()`... then `save()`), so lookups, caches, variation sync and hooks run as usual
- Change log per run: the value each field had at apply time is stored, and **Revert this run** puts it back. A field that changed after the run (for example stock that dropped because of an order) is left alone and reported
- Report per run, downloadable as CSV (UTF-8 with BOM, formula-like cells escaped)
- Never creates or deletes products
- WP-CLI commands for preview, apply, revert, runs and report
- Spanish (es_ES) translation included; HPOS compatible

## Requirements

- WordPress 6.0+
- WooCommerce 7.0+ (tested up to 11.4); EAN lookup in the core GTIN field needs 9.2+
- PHP 7.4+
- A user with the `manage_woocommerce` capability

## Installation

```bash
cd wp-content/plugins
git clone https://github.com/Erothan-11/wc-csv-sync.git
wp plugin activate wc-csv-sync
```

Activation creates two tables, `{prefix}wccs_runs` and `{prefix}wccs_items`.

## Usage

### Admin

1. **WooCommerce > CSV Sync**, choose the file (or paste the text) and continue.
2. Check the detected encoding and separator, pick the identifier column and the columns for each field, tick the fields that may change and set the options.
3. **Build preview**. Nothing has been written yet. Filter the table by result, download the report if you want to check it in a spreadsheet, or go back and change the mapping.
4. **Apply**. Batches of 25 products run in the background; the page refreshes until the run is done.
5. If something is wrong, **Revert this run**. Runs revert newest first.

### WP-CLI

```
wp csv-sync preview <file> --map=<field:Column,...> [--match=sku|gtin] [--fields=<list>]
                    [--only-lower-stock] [--[no-]ignore-empty] [--exclude-cat=<slugs>]
                    [--no-sale-cat=<slugs>] [--decimal=auto|comma|dot] [--delimiter=auto|;|,|tab]
                    [--gtin-meta=<key>] [--all] [--limit=<n>] [--format=table|csv|json]
wp csv-sync apply [<file>] [--run=<id>] [same options as preview] [--async] [--yes]
wp csv-sync revert [--run=<id>] [--async] [--yes]
wp csv-sync runs [--format=table|csv|json]
wp csv-sync report <run> [--output=<file>]
```

`--map` fields: `sku`, `gtin` (or `ean`), `price`, `sale_price` (or `sale`), `stock`, `stock_status`, `status`. The column is the header text (case-insensitive) or its 1-based position.

`apply` with a file previews and applies in one step, synchronously unless `--async` is given.

### Examples

Preview a distributor file with `;` separators and decimal commas:

```bash
wp csv-sync preview distributor-2026-12.csv --map=sku:SKU,price:PVP,stock:Stock
```

Prices and stock by EAN, never raising stock, leaving the "Clearance" category alone:

```bash
wp csv-sync apply supplier.csv --map=gtin:EAN,price:Precio,stock:Cantidad \
    --only-lower-stock --exclude-cat=clearance --yes
```

Books keep a fixed price, so remove any sale price on them while updating the rest:

```bash
wp csv-sync apply prices.csv --map=sku:Ref,price:PVP,sale:Oferta --no-sale-cat=books --yes
```

Undo the last run and keep the report:

```bash
wp csv-sync revert --yes
wp csv-sync report 12 --output=run-12.csv
```

### Sample Output

Preview of the test file used during development (trimmed):

```
$ wp csv-sync preview t1.csv --map=sku:SKU,price:PVP,sale:Oferta,stock:Stock,status:Estado \
      --exclude-cat=excluded --no-sale-cat=books --only-lower-stock
File: t1.csv  encoding: UTF-8 BOM  delimiter: ;  columns: SKU | Descripción | PVP | Oferta | Stock | Estado
Summary: rows=14 matched=10 products=6 change=9 unchanged=6 skipped=3 invalid=4 not_found=1 duplicate=2 ambiguous=0 excluded=1
line  identifier  product  field           current  new      state      note
2     SKU-IN      10       regular_price   12.50    13.95    change
2     SKU-IN      10       stock_quantity  50       40       change
3     SKU-LOW     11       sale_price      3.95     3.50     change
4     SKU-OUT     13       regular_price   20       1020.00  change
4     SKU-OUT     13       stock_quantity  0        12       skipped    Only lower stock is allowed
5     SKU-BOOK    17       sale_price      22.50             change     Category rule: no sale price
6     SKU-EXC     18                                         excluded   Product is in an excluded category
7     SKU-NOPE                                               not_found  No product with this identifier
8     SKU-UNM     12       stock_quantity           5        skipped    Stock management is off for this product
9     SKU-BAR                                                duplicate  Identifier appears in 2 rows; none of them is applied
11    SKU-THR     16       regular_price   10       abc      invalid    Not a number
11    SKU-THR     16       stock_quantity  8        2,5      invalid    Stock must be a whole number
13    VAR-LOW     22       regular_price            15       skipped    Variable and grouped products have no price of their own; use the variation SKUs
14                                                           invalid    Empty identifier
15    SKU-HID     15       sale_price               12       invalid    Sale price is not lower than the regular price
15    SKU-HID     15       status          publish  draft    change
Success: Preview saved as run #1. Apply it with: wp csv-sync apply --run=1
```

## How Values Are Read

| Input | Read as |
|---|---|
| `12,50` `12.50` `12,5 €` | 12.50 |
| `1.234,50` `1,234.50` | 1234.50 |
| `1.234.567` | 1234567 |
| `1,234` (auto mode) | 1.234 (single comma is a decimal; set "Dot" if your file uses comma thousands) |
| `8.41E+12` in an EAN column | rejected: the spreadsheet turned the code into a float |
| `instock`, `in stock`, `1`, `yes`, `en stock` | stock status `instock` (also `outofstock`, `onbackorder`, `agotado`, `bajo pedido`...) |
| `publish`, `draft`, `pending`, `private`, `borrador`... | product status |

Rows whose identifier appears more than once in the file are all skipped, since there is no way to tell which one is right. Stock status is only changed on products that do not manage stock; for the rest WooCommerce derives it from the quantity.

## Hooks

| Hook | Type | Use |
|---|---|---|
| `wccs_batch_size` | filter | Products saved per Action Scheduler action (default 25) |
| `wccs_run_finished` | action | `( $run_id, $mode )` after an apply or revert finishes, for example to purge a page cache |

## How It Was Tested

On WordPress 7.2 with WooCommerce 11.4.1 (SQLite), PHP 8.3, `WP_DEBUG` on, with simple and variable products, products with GTIN in the core field and in `_barcode`, and two products sharing a barcode:

- `;` separated file with UTF-8 BOM, CRLF and decimal commas; `,` separated Windows-1252 file matched by EAN; tab separated UTF-8 file; pasted text
- Apply changed exactly the planned fields of the planned products; a product snapshot before and after showed the other 16 untouched
- Revert restored every field, and left a stock value that had been changed after the run, reporting it as a conflict
- Apply through Action Scheduler with a batch size of 1 chained the batches until the run was done
- Admin flow via HTTP: upload, mapping, preview, apply, report download, revert; requests with a bad nonce or from a subscriber got 403
- No entries in `debug.log`; PHPCS (WordPress and PHPCompatibilityWP 7.4+) reports no errors or warnings

## Limitations

- Existing products only: no creation, no deletion, no images, descriptions or attributes.
- The preview is built in a single request. Files with tens of thousands of rows are better previewed with WP-CLI.
- Revert is newest-first: to undo an older run, revert the newer ones first. The 30 most recent runs are kept.
- Changing a sale price does not touch scheduled sale dates.
- Stock is only written for products (or variations) that manage their own stock; variations that inherit stock from the parent are skipped.
- Prices are stored as given (after decimal normalization); taxes and rounding follow your WooCommerce settings.

## License

This project is licensed under the [GNU General Public License v2.0 or later](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html).

```
Copyright (c) 2026 Fran Rudes (@Erothan-11)
SPDX-License-Identifier: GPL-2.0-or-later
```
