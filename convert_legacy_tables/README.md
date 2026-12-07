Convert Legacy Tables
=====================

Move ExpressionEngine field data between **legacy storage** (one set of columns in the shared
`exp_channel_data`, `exp_category_field_data` or `exp_member_data` table, as in EE3) and **per-field
tables** (`exp_channel_data_field_N`, as EE4+ creates them), in either direction. Tested with EE 7.5 on
MariaDB 10.11.

Works for:

- Channel fields (`exp_channel_data`)
- Category fields (`exp_category_field_data`)
- Member fields (`exp_member_data`)

Also included: **reporting views** (one row per entry, every field a named column, whatever its storage),
a **stray data** report and tidy (rows for entries whose channel doesn't use the field), and a **table engine
tool** (MyISAM ⇄ InnoDB).

## Why move a field

- **Into legacy storage:** one row per entry holds every field, so plain SQL against a channel is simple.
  Older EE versions also hit MySQL's 61-table join limit with many per-field tables. That was fixed in EE 6.0.1
  ([#708](https://github.com/ExpressionEngine/ExpressionEngine/issues/708)).
  For reporting only, a **reporting view** gives you the same one-row-per-entry shape without moving anything.
- **Into its own table:** the shared table stays narrow. Legacy storage can hit InnoDB's row size limit
  ([MariaDB: row size too large](https://mariadb.com/kb/en/troubleshooting-row-size-too-large-errors-with-innodb/)).

## How a conversion works

Every field goes through these steps:

1. **Dry run first.** For each field it shows row counts, the exact column definitions, warnings (stray data,
   rows with no format, orphans) and the steps it will take. Fields that can't be moved safely are refused
   with a reason:
   - fields used in Fluid
   - more than one row per entry
   - leftover columns that still hold data
   - orphaned rows with no backup kept
2. **Column definitions are copied exactly** from the real column: `DECIMAL(12,4)`, `UNSIGNED`, `BIGINT(10)`,
   `VARCHAR(n)`, collation, NULL and default all carry over. Values are never rounded or cut short.
3. **Copy, then verify every value** (NULL-safe, value by value). If anything differs, the copy is undone
   and nothing is dropped.
4. **Switch the storage flag**, keeping EE's `legacy_<table>` config in step, and clear caches.
   - Rows saved to the old location during the switch are copied across in a catch-up pass.
   - EE 6.4+ ignores legacy columns while `legacy_channel_data` is `n`, so the add-on sets it to `y` before
     the first legacy field appears, and back to `n` when the last one goes.
5. **Back up** the storage that is about to be removed (optional, on by default), then remove it with
   **one ALTER per field**.
   - Moving to legacy *renames* the field table to `clt_YYYYmmdd_HHiiss_exp_channel_data_field_N`. This is
     instant and copies nothing.
   - Moving to a table copies the removed legacy columns into a `clt_…` table.
6. **Rebuild registered reporting views**, because a view that names a dropped column stops working.

Backups are listed under **Backups**, with Restore and Drop for each.
- Restore puts the data back as it was when the backup was taken. If rows changed since then, it says how
  many and asks before discarding those changes. To keep later edits, convert the field back instead.
- Backups also end up in DB dumps and staging copies, so drop them once you are satisfied.

Which empty rows are copied into a field table: rows with data, plus the empty rows of entries whose channel
uses the field (EE stores those too). Stray data in channels that don't use the field is copied and reported.

**Skip stray rows** (`--skip-stray`, or the checkbox on the Channel Fields page) copies only rows of entries
whose channel uses the field. Number columns that can't be empty hold a default `0` in every row of
`exp_channel_data`, so without it a field used by a few channels gets a row for every entry on the site. Stray
rows and rows with no entry in `exp_channel_titles` are left out and counted in the dry run. They stay in the
`clt_` backup, so skip-stray requires a backup. EE never reads a field's value for an entry whose channel doesn't
use the field. Moving to legacy storage has no such option.

## Command line

Use the CLI for large or `ROW_FORMAT=COMPRESSED` tables: every ADD/DROP of legacy columns rebuilds the
shared table, and a web proxy (Cloudflare: 100s) can cut a long CP request. The CP keeps converting
if the connection drops, but the CLI has no limit and shows progress.

```
php system/ee/eecli.php clt:convert --to=legacy --channel=orders,purchased_items --dry-run
php system/ee/eecli.php clt:convert --to=legacy --channel=orders,purchased_items
php system/ee/eecli.php clt:convert --to=table  --group=product_fields --skip-stray
php system/ee/eecli.php clt:convert --to=table  --fields=12,product_brand [--type=channels|categories|members] [--no-backup] [--yes]

php system/ee/eecli.php clt:backups                       # list
php system/ee/eecli.php clt:backups --restore=3 [--force]
php system/ee/eecli.php clt:backups --drop=3

php system/ee/eecli.php clt:view --channel=orders --name=v_orders [--print]
php system/ee/eecli.php clt:view --list | --refresh | --drop=v_orders
```

`--channel` and `--group` (a field group id, name or short name; a category group with `--type=categories`) pick
every field that is not yet in the target storage. They can be combined with `--fields`.

In the CP, the **Tick fields of channel / field group** dropdowns above the field lists tick those fields for you.
Picks add up; untick any you want to leave out, then Preview.

## Stray data

A **stray row** is a row in `exp_channel_data_field_N` for an entry whose channel doesn't use field N (directly or
through a field group). EE never reads it. Most are leftover defaults. Sometimes the field was taken off a channel
and the content is real, and putting the field back would show it again. **Orphan rows** belong to entries that no
longer exist.

**Stray data** in the CP (or `clt:tidy`) reports them per field and channel:
- row count, how many hold real content (anything other than NULL, `''` or the column default), and sample values
- Grid, File Grid, Relationship and Fluid fields, other types that keep data in other tables, and legacy columns
  are **reported only**, never tidied

Nothing is deleted until you choose it.
- In the CP, tick (field, channel) pairs, or use **Tick empty/default-only pairs**. Orphans are a separate tick.
  Then Preview, then confirm.
- Every tidy first copies exactly the rows it will delete into a registered `clt_` backup. It then deletes only rows
  that are unchanged since the copy, and checks the count.
- **Restore** (under Backups, or `clt:backups --restore=ID`) puts the rows back by their original id. A row is
  skipped if its entry has a row for that field again; skipped rows stay in the backup.

```
php system/ee/eecli.php clt:tidy                                    # report every field with stray rows
php system/ee/eecli.php clt:tidy --fields=product_sample,available_date [--in-channel=advice,tips] [--empty-only]
php system/ee/eecli.php clt:tidy --fields=product_sample --apply [--orphans | --orphans-only] [--yes]
```

`--apply` needs `--fields` or `--group`. Without `--in-channel` it tidies every channel that doesn't use the field.
`--empty-only` leaves rows with real content alone. There is no `--no-backup`.

Other add-ons can read the same report with `Clt_ee::strayReport($field_ids = NULL)`. It is read-only.

## Reporting views

`clt:view --channel=orders` (or **Reporting views** in the CP) creates `v_orders`:

- `entry_id, site_id, channel_id, author_id, title, url_title, status, entry_date, edit_date, expiration_date`
- one column per field, named after the field (`field_` is added if a name clashes with a base column)
- for date fields, a second column `<field>_at` holding `FROM_UNIXTIME(...)`, with 0 shown as NULL

Views are created with `SQL SECURITY INVOKER`, so a dump restored on another server doesn't fail on a missing
DEFINER. Keep view names out of the `exp_` namespace. Conversions made with this add-on rebuild views
automatically. After adding or removing fields, run `clt:view --refresh`.

## Before you start

- **Back up the database.** Even with verification and backups, this changes the database structure.
- Run it on a development copy first, then work along to live.
- On live, pick a quiet time. A value saved during the few seconds a field switches storage is caught up
  automatically, but an edit to the same entry at that moment may not be.
- Clear any third-party caches (CE Cache, Speedy) afterwards. EE's own caches are cleared for you.
- If `config.php` sets `$config['legacy_channel_data'] = 'n'` (or the member/category equivalent), remove
  that line first. The add-on refuses to move fields into legacy storage while it is set.

## Tests

`tests/run.php` runs the converter against a **throwaway** MariaDB/MySQL server. It recreates a database named
`clt_test`; see the top of the file for how to start one. The suite covers:

- type preservation, zeros, date and timezone columns, mediumtext
- round trips, catch-up writes, rollback
- the Fluid, duplicate-row and orphan guards
- restore, members, views and the `legacy_<table>` config flag
- skip-stray, the stray report, tidy, tidy restore and 1.2.x registry compatibility

## Table engine tool

Converts this site's (prefixed) tables between MyISAM and InnoDB. Other tables in the schema are not listed or
touched. See [Converting to InnoDB](https://docs.expressionengine.com/latest/general/converting-to-innodb.html).
