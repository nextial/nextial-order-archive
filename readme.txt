=== Nextial Order Archive – Archive Old Orders for WooCommerce ===
Contributors: nextial
Tags: archive orders, old orders, hpos, database cleanup, wp_postmeta
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Archive old orders automatically and keep the WooCommerce Orders screen fast, with or without HPOS. Search archived orders and restore in one click.

== Description ==

**Before you install, you need:** WooCommerce 8.2 or newer with **compatibility mode off** (WooCommerce → Settings → Advanced → Features), so orders live in one place only. Both order storages work: **High-Performance Order Storage (HPOS)** and the **classic storage** in wp_posts / wp_postmeta (since 0.2.0). Make a database backup before the first run.

Stores with years of orders get a slow Orders screen, slow searches and heavy database queries. On shops without HPOS it is worse: every order adds dozens of rows to wp_postmeta, the table the whole site reads. Nextial Order Archive moves old, finished orders out of the live WooCommerce order tables into archive tables, so WooCommerce works on the orders that matter today.

* **Works without HPOS too**: on the classic storage the orders, their meta, items and notes leave wp_posts and wp_postmeta. In our test shop with 18,600 orders, archiving 15,593 of them took wp_postmeta from 647,958 to 98,111 rows; restoring brought every order back identical.

https://youtu.be/QfCGkjeeZkA

* **Rules**: choose the statuses (completed, refunded, cancelled, failed…) and the age, for example "completed orders older than 12 months".
* **Preview first**: see how many orders match, and which ones stay live, before anything moves.
* **Background batches**: Action Scheduler moves small batches one after another, so the store never slows down. Stop at any time.
* **Automatic**: optionally run the rule every night.
* **Search the archive** by order number, e-mail or customer name – also from the normal WooCommerce → Orders search: archived matches appear above the list with a "Restore to Orders" button that brings the order back and opens it. Staff never need to know where an order is.
* **Customers still see their old orders**: an "Archived orders" tab in My Account lists them, read-only, with items, totals, refunds and addresses. Only the customer's own orders, and only if they have any. You can switch it off.
* **Restore in one click, or in bulk**: tick the orders you want back, or restore every order matching your search (or the whole archive) in background batches. Orders come back with the same ID, items, notes and refunds, and a restored order is never archived again automatically.
* **Reports keep their history**: WooCommerce Analytics tables are not touched.
* **Customers keep their history**: total spent, number of orders and the "verified owner" badge on reviews still count archived orders.
* **Privacy requests include archived orders**: the WordPress tools under Tools → Export/Erase Personal Data find archived orders too, with the same rules WooCommerce uses for live ones.

= Safe by design =

* Every batch runs inside one database transaction: rows are copied, every row count is checked, and only then are the live rows removed. Any difference rolls the batch back and nothing is moved.
* An order moves with everything that belongs to it: addresses, operational data, meta, line items and their meta, order notes and child refunds.
* With HPOS, order IDs stay reserved (the placeholder posts are kept), so a restored order gets its own ID back and no new order can take it. On the classic storage WordPress does not reuse IDs; if an ID were ever taken, that order is skipped on restore and nothing is overwritten.
* Orders linked to WooCommerce Subscriptions and orders with downloads the customer can still use are never archived. Processing and on-hold orders are never archived.
* Compatibility mode (sync between HPOS and the posts tables) must be off, so orders live in one place only. The plugin checks this and does nothing otherwise.
* If you switch between HPOS and the classic storage, restore the archive first: the plugin refuses to mix the two.
* Uninstalling the plugin never deletes the archive.

= What to know =

* Archived orders are not shown in WooCommerce → Orders, and in My Account they appear only in the "Archived orders" tab (not under Orders). Guest orders (no customer account) are not shown to customers. Restore an order to show it everywhere again.
* Other plugins that keep their own data about orders (for example invoices or shipping labels) keep it; they will not find the order while it is archived.
* Make a database backup before the first run.

== Installation ==

1. Install and activate the plugin, then open **WooCommerce → Order Archive**.
2. Choose statuses and age, then press **Save and preview**: nothing is moved.
3. Make a database backup, then press **Archive matching orders now**.
4. Optional: tick **Run this rule every night**.

== Frequently Asked Questions ==

= Does it work without HPOS? =

Yes, since 0.2.0. On the classic storage orders are archived out of wp_posts, wp_postmeta, the order items tables and the comments tables, with the same transaction and row-count checks. Compatibility mode must be off. Developers can switch this off with the filter `nextial_oa_legacy_storage` (return false).

= Can I get an order back? =

Yes, from WooCommerce → Order Archive → Archived orders → Restore. It returns with the same ID and all its data.

= WooCommerce Site Health says the order metadata table is unusually large. Can this plugin help? =

Often, yes. From WooCommerce 11.4, Tools → Site Health warns HPOS stores when the order metadata table has about 1,000,000 rows or more and 200 or more rows per order. Archiving moves old orders together with all their metadata rows out of that table into the archive tables: nothing is deleted and every order can be restored. The warning goes away when the live table drops under 1,000,000 rows (the rows per order usually stay the same, because each archived order takes its own rows with it). If most rows belong to recent orders, or another plugin keeps adding rows to every order, ask your host to find that plugin first. Site Health reads database estimates, so it can take a while to update. Tested on WooCommerce 11.4 beta with 1.3 million metadata rows: after archiving 190 old orders the table had 512,424 rows and the check passed; restoring them brought every row back. Tested again on WooCommerce 11.4.1 with 1.7 million rows: 816,672 after archiving 222 old orders, check passed, every row back after restoring.

= What happens to product stock when I archive or restore an order? =

Nothing: stock is not touched. Archiving and restoring move the order's rows between tables; the order keeps its status, and no status change or stock event is fired, so WooCommerce does not reduce or increase stock again. Tested on HPOS and classic storage (stock identical before archiving, after archiving and after restoring).

= Can I restore many orders at once? =

Yes, free: tick several orders and press "Restore selected", or press "Restore all … archived orders" (with a search term: all the orders that match) and they come back in small background batches, like archiving. If one order cannot come back — for example its ID is taken by a new order — it is skipped and listed, and the others still return.

= What happens to reports? =

Nothing: WooCommerce Analytics keeps its own tables, which this plugin never changes.

= Do archived orders still count for the customer? =

Yes, since 0.3.2: WooCommerce's total spent, number of orders and "has this customer bought this product?" (the "verified owner" badge, and shops that accept reviews from verified owners only) include archived orders. Other plugins that read the live order tables directly do not see archived orders. If you deactivate this plugin, WooCommerce counts live orders only.

= What if I uninstall the plugin? =

Settings are removed, the archive tables are kept. Reinstall the plugin to search or restore archived orders.

= Can customers see their archived orders? =

Yes. From 0.1.1 an "Archived orders" tab appears in the customer's My Account page, only if they have archived orders. It is read-only and shows only their own orders. Orders placed as a guest (no account) are not shown. You can switch the tab off in WooCommerce → Order Archive.

= What about GDPR requests (export and erase personal data)? =

Archived orders are included. WordPress → Tools → Export Personal Data adds a section "Archived orders" with the order, its items and the addresses. Tools → Erase Personal Data anonymises archived orders exactly when WooCommerce would anonymise live ones: only if "Remove personal data from orders on request" is on in WooCommerce → Settings → Accounts & Privacy. Totals, items, dates and country stay, so reports and accounting still add up. Order notes are deleted, as WooCommerce does.

= How do I know the nightly run really happens? =
The Order Archive page shows the next automatic run. If WP-Cron stops (a common cause of "past-due" scheduled actions), the run cannot start: after 2 hours you get a warning on the Order Archive page and on WooCommerce → Orders, with a link to the past-due actions in Tools → Scheduled Actions.

= What happens if a run is interrupted? =

No order is half-moved: the batch that was running is rolled back by the database. Since 0.3.2 the next nightly run goes on by itself, and the Order Archive page says that the run was interrupted, with a "Continue" button.

= Is it safe on a big store? =

Each batch runs in one database transaction and every row count is checked before the live rows are removed; if anything differs, the batch is rolled back. Use the preview first and make a database backup before the first run.

== Screenshots ==

1. Settings and the Pro box: rules, preview and archived orders list.
2. "Archived orders" tab in the customer's My Account page.
3. Archived order detail in My Account (read-only).
4. Archived orders found by the normal WooCommerce order search.

== Changelog ==

= 0.3.6 =
* Fix: with MySQL 8, the size of the archive tables on the Order Archive page could be up to 24 hours old. Now it is the current size. MariaDB was not affected.
* Tested with WooCommerce 11.4.2 and MySQL 8.0.

= 0.3.5 =
* Fix: two shops on the same database server that archived or restored at the same moment waited for each other, and after 15 seconds one of them reported an error for that batch. Now each shop only waits for its own runs. With Order Archive Pro this needs Pro 0.7.6.

= 0.3.4 =
* Fix: on shops with more than 20,000 matching orders the preview stopped counting at 20,000. Now it counts them all.
* Fix: if more than 100,000 old orders in a row had to stay live (for example subscription renewals), the run ended without reaching the orders after them.
* Faster on big shops: with MariaDB before 11.1 or MySQL before 8.0.21, each batch read the whole table of order item details before removing its rows. In our test shop with 101,000 orders (MariaDB 10.11), archiving 1,000 orders went from about 28 to about 6 seconds.
* Faster on big shops with the classic storage: search in the archive, and the checks on what a customer spent and bought.
* Tested with 101,000 orders, on PHP 7.4 and 8.3, with HPOS and with the classic storage.

= 0.3.3 =
* Fix (privacy): after an erasure request, archived orders still had the customer's name, address and e-mail in the address index WooCommerce keeps for its order search, and the order notes. Now they are removed, together with the payer details saved by payment plugins, as WooCommerce does for live orders. After the update, archived orders that were already anonymised are cleaned once in the background, also if you restored them since. Orders WooCommerce anonymised itself were not affected.
* New for developers: the `nextial_oa_privacy_keep_orders` filter lists archived orders an erasure request must not change (Order Archive Pro uses it for orders on legal hold). The request reports them as retained.
* Tested on WooCommerce 11.4.1 and 8.2.0, with HPOS and with the classic storage.

= 0.3.2 =
* Fix: a run interrupted halfway (server time or memory limit, restart, or the plugin deactivated meanwhile) stayed "Running" for good, and the nightly run never started again. Now the next nightly run goes on from there, and the Order Archive page says what happened, with a "Continue" button. No order was lost or half-moved. If you use the nightly run, please update.
* Fix: WooCommerce counted only live orders for a customer. After archiving, total spent and number of orders dropped the next time WooCommerce worked them out, reviews by old customers lost the "verified owner" badge, and shops that accept reviews from verified owners only refused them. Archived orders are now included, and totals already saved too low are worked out again after the update.
* Fix: if an update of WooCommerce, WordPress or another plugin added a column to the order tables, or made one larger, after the archive was created, the value of that column was lost or cut when an order was archived. The archive tables are now brought up to date first; if that is not possible, nothing is moved.
* Tested on WooCommerce 11.4.1 and 8.2.0, with HPOS and with the classic storage.

= 0.3.1 =
* New: the Order Archive page shows when the next automatic (nightly) run is due.
* New: a warning on the Order Archive page and on WooCommerce → Orders when the nightly run or a started run is more than 2 hours late. This happens when WP-Cron is not running (for example DISABLE_WP_CRON without a real server cron): the background tasks stay "past-due" and nothing would tell you. The warning links to the past-due actions in Tools → Scheduled Actions. Filter `nextial_oa_late_after` changes the 2 hours.

= 0.3.0 =
* New, free: the normal search on WooCommerce → Orders also finds archived orders (by order number, e-mail or name), with a "Restore to Orders" button that brings the order back and opens it. Works with HPOS and the classic storage. Before, this was only in Order Archive Pro.

= 0.2.0 =
* New: works on shops without HPOS (classic storage in wp_posts / wp_postmeta), the most requested case for big old stores. Archive, preview, search, bulk restore, the customer "Archived orders" tab and the privacy tools all work there.
* Tested on WooCommerce 11.3 with 18,600 orders: 15,593 archived and restored identical, wp_postmeta from 647,958 to 98,111 rows.
* HPOS shops: nothing changes.

= 0.1.4 =
* New: the WordPress privacy tools (Tools → Export/Erase Personal Data) now include archived orders. Without this, an access or erasure request silently skipped them.
* Erasing follows the WooCommerce setting "Remove personal data from orders on request" and anonymises the same fields; totals, items, dates and country are kept.

= 0.1.3 =
* New: bulk restore from the admin screen, free. Tick orders and press "Restore selected", or restore everything matching the current search (or the whole archive) in background batches.
* Orders that cannot be restored (for example an ID now used by a new order) are skipped and listed; the rest still come back. Nothing is ever overwritten.

= 0.1.2 =
* The "See Order Archive Pro" button now opens the secure checkout directly.

= 0.1.1 =
* New: "Archived orders" tab in My Account, so customers keep seeing their old orders (read-only, on by default, can be switched off).
* Faster preview and batches on large stores: the exclusion rules run as one SQL query (6,363 orders: 5.9 s → 0.07 s in our test).
* New hook nextial_oa_admin_after for add-ons.

= 0.1.0 =
* First release: rules by status and age, preview, background batches with transaction and row-count checks, nightly runs, archive search, one-click restore.
