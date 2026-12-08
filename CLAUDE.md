# FisHotel Batch Manager

WordPress plugin for managing marine fish batches, supplier sourcing (North Star Aquatics, SDC), customer requests, and hotel program features.

## GitHub Auto-Updater Pattern (No Releases Required)

This plugin updates instantly from `main` branch pushes — no GitHub Releases needed. The key difference from plugins that require manual releases:

### How it works (`includes/class-updater.php`)

1. **Reads the raw plugin header directly from GitHub's `main` branch** — not from the GitHub Releases API. It fetches `https://raw.githubusercontent.com/{owner}/{repo}/main/{plugin-file}.php` and parses the `Version: X.X.X` header.

2. **Compares against the locally installed version.** If GitHub's version is higher, it injects update data into WordPress's `update_plugins` transient.

3. **Downloads the zip from `main` branch** — uses `https://github.com/{owner}/{repo}/archive/refs/heads/main.zip` as the package URL, not a release asset.

4. **Fixes the extracted folder name** — GitHub zips extract to `{Repo}-main/` but WordPress expects the plugin's folder name. The `upgrader_source_selection` filter renames it.

5. **Cache-busts GitHub's CDN** — appends `?nocache={timestamp}` to the raw URL and sends `Cache-Control: no-cache` headers so updates are visible immediately after push.

6. **Caches the remote version for 1 hour** via a transient to avoid hammering GitHub on every admin page load.

7. **Force-check URL** — visiting any admin page with `?fishotel_force_update_check=1` clears all caches and re-checks immediately.

### Why other plugins break

Plugins that use the GitHub **Releases API** (`/repos/{owner}/{repo}/releases/latest`) require you to create a tagged release on GitHub before WordPress sees the update. The pattern above skips releases entirely by reading the raw file from `main`.

### Critical details to replicate

- The `Version:` header in the main plugin file **must be bumped** on every push, or WordPress won't see a difference.
- The `github_zip_url` must point to `/archive/refs/heads/main.zip` (not a release asset).
- The `fix_folder_name` filter is essential — without it WordPress extracts to the wrong directory and the plugin breaks.
- The updater class is instantiated at the bottom of the main plugin file: `new FisHotel_GitHub_Updater( __FILE__ );`

### Template for other plugins

```php
class My_GitHub_Updater {
    private $plugin_slug;
    private $plugin_file;
    private $github_raw_url = 'https://raw.githubusercontent.com/OWNER/REPO/main/PLUGIN-FILE.php';
    private $github_zip_url = 'https://github.com/OWNER/REPO/archive/refs/heads/main.zip';
    private $transient_key  = 'my_plugin_updater_version';
    private $cache_seconds  = 3600;

    public function __construct( $plugin_file ) {
        $this->plugin_file = $plugin_file;
        $this->plugin_slug = plugin_basename( $plugin_file );
        add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_for_update' ] );
        add_filter( 'plugins_api',                           [ $this, 'plugin_info' ], 10, 3 );
        add_filter( 'upgrader_source_selection',             [ $this, 'fix_folder_name' ], 10, 4 );
    }

    // ... (copy from includes/class-updater.php)
}
```

## Architecture

- **Main file:** `fishotel-batch-manager.php` — plugin header, class definition, trait composition, hook registration
- **Traits:** All functionality lives in traits under `includes/`:
  - `class-admin.php` — Admin pages, menus, post types, settings
  - `class-northstar.php` — North Star Aquatics + SDC sourcing integrations
  - `class-ajax.php` — AJAX handlers
  - `class-woocommerce.php` — WooCommerce integration
  - `class-shortcodes.php` — Frontend shortcodes
  - `class-hotel-program.php` — Hotel program features
  - `class-casino.php` / `class-arcade.php` — Gamification. 10.41: the Arcade page (`fishotel-arcade`) asks for `manage_options` like every other Group Orders page (it asked for `read`, so a Shop Manager saw a Group Orders menu holding only Arcade)
  - `class-helpers.php` — Utility functions
  - `class-us-dates.php` — `FisHotel_US_Dates` (10.38, pure, standalone static class): the ONE way a date is shown to a person — `show( 'YYYY-MM-DD' )` gives `MM-DD-YY` (11-27-26), `show_datetime()` keeps the time part, `parse()` reads typed text month first (`MM-DD-YY`, `MM/DD/YY`, `MM-DD-YYYY`, `M/D/YY`, still `YYYY-MM-DD`; two-digit year = 20YY) and returns `null` for an impossible date (`refusal()` has the sentence). Browser twin: `assists/us-dates.js` (`window.FisHotelUSDates`, loaded with `fishotel_enqueue_us_dates()` on a page whose script shows a date). **Stored and sent values never change**: order meta, options, form values, AJAX fields, file names and sort keys stay `YYYY-MM-DD`; every date entry is a native `<input type="date">` (never a typed text box or a `prompt()`). Dates already in words ("Friday, November 27") stay in words. A date is a calendar day: the helpers move digits as text and never build a timestamp
  - `class-delivery-rules.php` — Delivery-date rules (standalone class, `fishotel_delivery_rules()`). 10.39: a `kind` setting (`delivery` / `pickup`) that only changes the sentences, and `set_clock()` / `clock_now()` (a test holds "now")
  - `class-holidays.php` — `FisHotel_Holidays` (10.39): the UPS holidays closed by rule every year (2026 list: New Year's Day, Memorial Day, Independence Day, Labor Day, Thanksgiving, Christmas; a Sunday Jan 1 / Jul 4 / Dec 25 also closes the Monday; Christmas Eve and New Year's Eve closed by default; Easter listed; the day after Thanksgiving listed but open), each one tick box, a master tick box (on) and "also close delivery the day after a day UPS does not collect" (on; delivery only — the box ships the day before, `FisHotel_Ship_Day::ship_date_for()`). Its block on the Delivery page has the heading id `fishotel-holidays` and the owner's Blocked Dates block `fishotel-blocked-dates` (10.41; the Local pickup block has `fishotel-local-pickup`): the FisHotel Misc "Where is it?" box links to them as `admin.php?page=fishotel-shipping#fishotel-holidays` — keep these ids. It filters the VALUE of `fishotel_shipping_blacklist` (`option_` / `default_option_`) so every reader (checkout, theme's date change, ...) gets the closed delivery dates of today → look-ahead + 31 days; what is STORED stays the owner's own list (`blocked_raw()` / `save_blocked_raw()`, used by the Delivery page). Orders already placed for a closed day are only listed (`orders_on_closed_days()`), never changed. Option `fishotel_holidays`
  - `class-pickup.php` — `FisHotel_Pickup` (10.39): local pickup for MN, WI, SD, ND, IA. **Off until `fishotel_pickup_enabled` = '1'** (ticked on the Delivery page); `theme_ready()` = `FISHOTEL_THEME_PICKUP_AWARE` (theme 1.33.0) or no open-order code at all. The contract other plugins read: order meta `_fishotel_pickup` = '1' and `_fishotel_pickup_date` (YYYY-MM-DD), else a `local_pickup` / `pickup_location` shipping line — counted only while switched on and the theme is ready: `fishotel_is_pickup_order()` = `handles()`, so the theme and Misc never call an order a pickup that Batch ships; **a pickup never carries `_fishotel_shipping_date`** (so Ship Day, the paperwork, weather, the daily cap and ShipTracker's column never see one); `fishotel_is_pickup_order()`, `fishotel_pickup_date()`, `fishotel_pickup_rules()` (Monday–Friday by default, notice = Min Advance − 1, never < 1, same look-ahead, blocked dates and holidays close pickups, no daily cap). `handles()` = marked, or a pickup line while switched on. `decide()` (pure) says who is offered; the rate `local_pickup:fishotel` is added last by `woocommerce_package_rates` (20) and every zone pickup row is removed while switched on; `woocommerce_cart_shipping_packages` (30) tags the package for WooCommerce's rate cache. The package tag holds `is_classic()`, so a Store API request never reuses a classic page's stored rates. Customer texts (`customer_lines()`): the street address only on a paid pickup (`is_paid()`: Processing / Completed **and** a payment date — cash on delivery is not paid), cancelled / fully refunded = "nothing to collect", hours (`fishotel_pickup_hours`, default "10 AM to 4 PM") wherever the day is shown; the completed e-mail's subject/heading reworded for a pickup
  - `class-pickup-admin.php` — `FisHotel_Pickup_Admin` (10.39): the Delivery page's "Local pickup" section (saved only with `pickup_settings_present`), the order screen's tick box "Local pickup — the customer collects" (refused for a combined box, a shipment, a rider `_fishotel_piggyback_of`, an old theme; untick refused while the line says Local pickup), the one-time tidy (`fishotel_pickup_tidy_done`; only with the switch on and the theme ready), Ship Day's "Local pickups" panel (groups: no day, not collected, today, tomorrow, later, collected last 7 days; Invoice link; **Print paperwork for today's pickups** and for the next pickup day (tomorrow, or Monday on a Friday — `next_print_day()`), each with its count → `FisHotel_Ship_Day_Paperwork::pickup_plan()` + `paperwork.js` `bindPickups()`: each paid pickup's invoice + one acclimation sheet in `BROTHER_pickups_<day>_<ids>.pdf`, the Print Watcher box of its own, each order once — `_fishotel_pickup_printed` — with Print again), the Today line "Customer coming today …" and the PICKUP badge in ShipTracker's `fst_ship_date` column
  - `class-order-meta.php` — `FisHotel_Order_Meta` (standalone static class): the ONE way to read/write/query WooCommerce **order** meta — HPOS-safe CRUD (`get/update/delete/has/order`), store-agnostic `query()`, `count_by_meta()`, `edit_url()`, the delivery-date migration body
  - `class-selling-price.php` — `FisHotel_Selling_Price` (10.37, pure rules): the product's `_fishotel_selling_price` has **no box on the product screen** (Regular price is the one price people type). A save writes it only when the form posts it (blank removes it, never stored blank); otherwise, when Regular price changes, a stored Selling Price follows the new one (product screen, quick edit, bulk edit) — one that differed from the old Regular price is first kept as a copy in `_fishotel_selling_price_replaced` (never lost), and until then a line under Regular price shows it (`selling_price_note`). Master Fish price = the Selling Price when set, else the product price (unchanged rule), worked out again after WooCommerce saved (`refresh_master_price`, priority 20), so one save is enough. `sync_wc_to_master` runs on `wp_after_insert_post` (after every `save_post` box, so a scientific name another plugin's box writes into the short description reaches the Master Fish on the same save) and no longer echoes its write back into the product (it used to overwrite Regular price with the pre-save / sale price)
  - `class-zero-price.php` — `FisHotel_Zero_Price` (10.40, pure rules): **only a Selling Price above 0 ever becomes a shop price**. A Master Fish saved with its Selling Price box empty, 0 or not a number stores an empty Selling Price (never 0, and the row is kept so the next real price is an `updated_post_meta` and copies as before; until 10.39 it stored 0 and `sync_price_master_to_woo` copied it into the product's Regular price, so the fish sold for $0.00), leaves the shop product's price as it is (none = WooCommerce cannot sell it) and says so on the screen once (`master_price_notice`); the box missing from the form changes nothing. `sync_price_master_to_woo` itself refuses any value that is not above 0. Import Master Prices skips and names a blank / 0 / below-0 PRICE cell and any comma that is not a thousands comma (`12,50` is skipped, `1,200` is 1200) (`apply_price_import`, `price_import_result_html`); Create Woo Product (`make_product_from_master`) makes an unpriced draft and says so (`created_product_url()` adds `?fishotel_no_price=1`). "Fish for sale at $0.00" (`zero_price_fish` / `zero_price_list_notice`, read only, manage_options): published products and sizes in stock or on backorder with a Regular, Sale or price stored as a plain number under half a cent — $0.00 or below, since 10.39 also copied a typed -5 (`sells_for_nothing()`, the SQL twin `price_sql()`) — that belong to a Master Fish or Quarantined Fish (or a category under it), each with its amount and an Edit link; the database is read in pages by ID to the end before the fish check, so non-fish never push a fish out; 200 lines printed (`LIST_MAX`), the rest counted — always on the Master Fish Library, on a Master Fish's screen and Batch HQ only when there is one
  - `class-ship-day.php` — Ship Day (pick list + weather overview), its own page `admin.php?page=fishotel-ship-day` (`?date=Y-m-d` optional) since 10.34: under FisHotel Tools right after Today when the Misc plugin's menu exists, else a hidden page highlighting Group Orders → Group-order invoices; the old `fishotel-invoicing&tab=ship-day` tab is a one-line pointer. A build with orders made on its ship date is recorded in the `fishotel_ship_day_built` option (ship date → time; the page builds as it opens, so a build days ahead never counts). Invoice fish are read from whichever shape the order carries: the theme's (1.25+) itemised product-less lines (`_fh_invoice_fish` / `_fh_invoice_title` item meta; credits are fee items, never rows), the `_fh_invoice_lines` JSON snapshot on an Invoice line kept whole, or — old orders / unreadable meta — the Invoice product's description (`parse_invoice_lines()`). Pure helpers: `row_kind_for_item()`, `lines_from_item_meta()`. 10.41: the **pick list in tank order** (page and paperwork PDF), the same tank order as FisHotel Tools' Pull today list (`pick_blocks()`: one block per tank — building id, then tank number; inside a tank by fish name, then order number — with its name and how many fish, a line held in two tanks under each tank with that tank's fish and "Rest of this line: …", then "Tank not known", then "Look up on Pull today" (fish of an invoice kept as one line: Tools is not asked about them), then "Dry goods and other lines" (dry goods, drop-shipped lines, "Nothing left to ship"); a help line says so). It reuses the one `fishotel_cleanroom_line_tanks()` answer (no extra read) and writes nothing; without Tools, when it answers null or throws, or when no fish has a known tank, the list stays by order exactly as before. The Pick boxes are printed squares only (nothing is saved), so a split line simply has one box under each tank
  - `class-ship-day-paperwork.php` — `FisHotel_Ship_Day_Paperwork` (10.35): Ship Day's **Print the day's paperwork** button. One AJAX request (`fishotel_ship_day_paperwork`, own nonce, manage_options) returns the plan — boxes in pick-list order, each live order's invoice link (the WP Overnight "PDF Invoices & Packing Slips" plugin's own `get_document_link()`; a combined box's live sources only, never the wrapper; only Processing / Fulfillment boxes with a fish or dry-goods row — on-hold, weather HOLD and nothing-to-box boxes are warnings, `box_skip()`), the acclimation-sheet / shipping-labels PDFs chosen from the Media Library (option `fishotel_ship_day_paperwork`, label count default 4), "Invoice" product sheets and the pick list / weather pages as data (`FisHotel_Ship_Day::print_pages()`). `assists/ship-day/paperwork.js` with the vendored `assists/vendor/pdf-lib/` (1.17.1, MIT, loaded on this page only) fetches each invoice one at a time and makes `BROTHER_shipday_<ship date>.pdf` and `RX106HD_shipday_<ship date>.pdf`. The plan never makes or numbers an invoice and writes no order; the invoice plugin numbers an invoice once, the first time it is made. **Send to the printers** (10.36, `assists/ship-day/print-watcher.js`, browser only — no request, option or capability on the server): in Chrome / Edge on the shop PC the page is given the FisHotel Print Watcher's folder once (File System Access API, `showDirectoryPicker`; the folder handle lives in that browser's IndexedDB, the "by itself" tick and "already sent" in its localStorage `fishotel_print_watcher`) and writes the two files there — each under a temp name (`sending-N-of-M-shipday_<date>-<random letters>.txt` — the letters new for every send, so two tabs never share one; `.txt` because Chrome holds back files of unknown types such as `.part` for a Safe Browsing check; a cut-off send's leftovers are cleared by a later send once ten minutes old) and then renamed with `move()`, so the watcher (prints every PDF by its `BROTHER_` / `RX106HD_` prefix once it is 5 s stable, then deletes it) never reads a half-written file; then it looks in the folder for ~90 s ("took the file" / "still in the folder — is the Print Watcher running?"), and never claims a sheet was printed. A file already sent from that browser, still in the folder, or also opened in its print tab (the folder chosen after the button was pressed) is sent only after a question; the tick never sends such a file by itself and only works while the folder's permission is held. Chrome on Android has the folder chooser too but gets the quiet line (`supported()`). The Open to print / Download links stay for every browser; with a folder chosen the two print tabs are no longer opened. The two files' bytes and names are unchanged (`tests/ship-day-print-watcher-js-test.js` holds the 10.35 sha256 baseline)
  - `class-ship-day-today-line.php` — `FisHotel_Ship_Day_Today_Line`: the Ship Day line on the Misc plugin's Today page (`fishotel_today_lines`, group Shipping): "Ship Day: N orders · M fish go out today for …" until today's pick list is built, then "Ship Day built at … — open again"; nothing on other days; wp-admin only, manage_options, once per request
  - `class-updater.php` — GitHub auto-updater (standalone class, not a trait)
- **Docs:** `docs/HPOS.md` — order-meta inventory, the compatibility declarations and the staging test plan
- **Tests:** `tests/*.php` — plain PHP, no PHPUnit (`php tests/<name>.php`, exit 1 on failure); CI runs them all on 8.3 and `php -l` on 7.4 + 8.3; `tests/*.js` run under node (`node tests/<name>.js`) with `node --check` on the plugin's own scripts (`tests/ship-day-print-watcher-browser-test.js` drives real Chromium when Playwright is installed and says SKIPPED where it is not, as in CI); `tests/README.md` lists what each covers. `tests/hook-callbacks-test.php` fails the build when any hook or menu callback names a method the plugin (main class + its traits) does not define

## HPOS (WooCommerce High-Performance Order Storage)

The plugin declares `custom_order_tables` **compatible** and `cart_checkout_blocks` **incompatible** (`before_woocommerce_init` in the main file); `product_block_editor` is deliberately undeclared (the Selling Price / Master Fish price follow-up uses classic product-editor hooks). Rules, enforced by `tests/order-meta-test.php` (it scans the source and fails the build):

- Never `get_post_meta` / `update_post_meta` / `delete_post_meta` / `add_post_meta` on an order id, and never with an order meta key (`_fishotel_shipping_date`, `_fishotel_batch`, `_fishotel_order_type`, `_fishotel_wallet_credited`, ...). Use `FisHotel_Order_Meta::get/update/delete/has( $order_or_id, $key, ... )`, or `$order->get_meta()` / `update_meta_data()` / `save()` when the `WC_Order` is in hand. Batch several keys with `$save = false` and save once.
- Never `WP_Query` / `get_posts` over `shop_order`, and never pass `meta_query` straight to `wc_get_orders()` (the CPT store drops it and WC 9.2+ flags it). Use `FisHotel_Order_Meta::query( $args, $clauses )` — it sends the clauses the right way for the active store and re-checks every result with `get_meta()`.
- `woocommerce_process_shop_order_meta` handlers take 2 args and use the second one (a `WC_Order` on the wc-orders screen). Admin edit links come from `FisHotel_Order_Meta::edit_url()`.
- Plugin CPTs (fish_master, fish_request, fish_batch, notifications, stickers), products and users keep ordinary post/user meta — HPOS only moves orders.
- Full inventory + staging test plan: `docs/HPOS.md`.

## Versioning

- Bump the `Version:` header in `fishotel-batch-manager.php` on every push
- Also update the `Description:` line with a brief changelog entry (e.g. `v10.21.0 - Add SDC CSV import`)
- The updater relies on `version_compare()` so use semver: `MAJOR.MINOR.PATCH`

## Development

- Branch naming: `claude/{feature-name}-{id}`
- Merge to `main` via fast-forward when ready — WordPress sees the update within 1 hour (or immediately with force-check URL)
