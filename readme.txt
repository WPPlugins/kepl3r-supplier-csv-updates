=== Kepl3r Supplier CSV Updates for WooCommerce ===
Contributors: kepl3r
Tags: woocommerce, csv importer, inventory, rollback, stock
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Preview a supplier CSV, update WooCommerce stock and prices by SKU, and undo eligible changes without restoring a whole shop backup.

== Description ==

Kepl3r Supplier CSV Updates helps a WooCommerce shop check a supplier's price or stock file before it changes the catalogue. Each import has a searchable journal. You can review the before and after values, approve the changes and roll back an eligible import for 30 days.

* Update existing simple products by their exact SKU.
* Opt in to creating unknown SKUs as unpublished draft products.
* Map the supplier's headings to SKU, regular price, stock quantity and name for new drafts.
* Preserve a value when a cell is blank and recognise a real zero.
* Inspect held rows for duplicates, altered products and unsupported product types.
* Pause, resume and undo a whole manual job in short batches.
* Learn with two included practice CSVs, worked examples and a printable manual.

The free edition runs on your own shop and has no subscription requirement. The manual workspace reads UTF-8 CSVs up to 16 MiB, bounded by your host's upload limit. The shop needs WooCommerce 9.1 or later and InnoDB tables. Rolling back a row protects later changes to its mapped fields. New drafts that meet the safety checks move to Trash. A later order, edit, or inactive observation period can protect a row.

== Optional Supplier Ledger Pro edition ==

For reusable supplier profiles, schedules, additional product types and catalogue exports, [view the Pro annual plan](https://checkout.freemius.com/plugin/48472/plan/85691/). Free manual importing and rollback continue to work independently.

== Installation ==

1. Activate WooCommerce on the shop.
2. Install and activate Kepl3r Supplier CSV Updates for WooCommerce. On multisite, install via Network Admin and activate per shop.
3. Open WooCommerce → Kepl3r Supplier CSV Updates → Help. Download both practice files.
4. Start with the first tutorial on staging. Uploading and previewing do not change any products.

If you installed the earlier free review ZIP, deactivate it before activating this version. Existing jobs and history stay in place. Rollback protects jobs whose change-tracking period was interrupted.

== Frequently Asked Questions ==

= Can I use a different supplier's column names? =
Yes. Select the source heading for each field. Map an exact SKU plus stock or regular price. UTF-8 CSVs can use a comma, semicolon, pipe or tab delimiter.

= What happens to orders and later manual edits? =
Rollback checks the stored evidence again. If a mapped field has changed, the product row is protected. Orders stay in WooCommerce.

= Do I need to keep the browser open? =
Manual batches advance while the job screen runs. You can close it and resume the same job later. A no-JavaScript control processes one batch at a time.

= What happens to the uploaded data? =
CSV bytes, mappings and a private change history stay in this shop's database. WordPress cron clears eligible jobs in batches after 30 days without activity. Site backups have their own retention. The plugin sends no automatic telemetry. Optional links open only when clicked.

= Can I use the free edition alongside Pro? =
Yes. Each edition owns its import history. Keep Free active to continue observing edits for its manual rollback history.

== Screenshots ==

1. Start a manual supplier CSV import and find your recent jobs.
2. Match supplier columns and choose whether to create new draft products.
3. Review proposed prices and stock before approving the import.
4. See a later merchant edit protected during rollback.

== Changelog ==

= 1.0.2 =
* Rename the directory edition and update its admin menu and help. Existing import history is retained.

= 1.0.1 =
* Add the hosted annual Pro checkout to Help and the optional Pro listing.

= 1.0.0 =
* Initial directory edition with manual CSV preview, field history, draft creation, protected rollback and customer tutorials.
