# Scalability Pro Archives test harness

A WP-CLI command that checks the shop and category listings served by the Archives feature of
[Scalability Pro](https://www.superspeedyplugins.com/) are the same listings WordPress and
WooCommerce return on their own: the same products, in the same order, with the same totals.

Run it on a staging copy of your store. It needs nothing but WP-CLI.

## What it checks

`compare` (read-only, the default) finds the listings to check itself:

- the shop page;
- your product categories, largest first, up to `--max-categories` (default 10);
- every ordering in WooCommerce's sorting dropdown: default sorting (no `?orderby=`, as a first
  visit sees it, including any sort your theme or a snippet applies), `menu_order`,
  `popularity`, `rating`, `date`, `price`, `price-desc`, and `title`;
- any custom field sort you pass with `--meta-sort`, in the two forms stores write them: a named
  `meta_query` clause (form A) and `meta_key` with an `orderby` array (form B), each followed by
  date and ID, newest first. `--meta-sort=_stock_status` is the common "in stock first" sort;
- pages 1 to `--pages` (default 3) of every listing, plus its last page;
- each listing two ways: as the page's own main query (`main`), and as a secondary `fields=ids`
  query, the shape product blocks, shortcodes and theme product grids use (`ids`).

For every listing it reports a mismatch when, with Archives serving, any of these differ from
WordPress's own result:

- the product IDs on the page;
- their order;
- `found_posts` (the total "Showing 1-12 of N results" uses);
- `max_num_pages` (the pagination);

and also when Archives produces a database error, a PHP warning from Scalability Pro, or the same
product twice on one page.

`status-test` (opt-in, writes, staging only) checks products leave listings when they stop being
public. See [Write mode](#write-mode-staging-only).

## Why it compares against WordPress

Archives answers listings from its own table instead of WordPress's `wp_posts`, `wp_postmeta`
and term tables. That is what makes it fast, and it is also the one thing that can go wrong: if
the table and WordPress disagree, a shopper sees a different listing from the one WordPress
would show.

So the reference here is not a list of expected products someone wrote down. It is WordPress
itself, on your data, with your theme, your plugins and your snippets: each listing is run once
with Archives switched off and once with Archives serving, in the same process, and the two
results must be identical. If they are, Archives is invisible, which is the whole point of it.

Archives is switched off and on in memory only, for each query, through WordPress's
`option_sstr_settings` filter. Your saved settings are never changed.

Scalability Pro's other optimisations are not Archives and stay as they are for both runs, so
"WordPress's own query" here means the query your site runs with Archives switched off.

## Requirements

- WP-CLI (tested with 2.12), run as a user that can read your WordPress files.
- PHP 7.4 or later (tested on PHP 8.5).
- WooCommerce.
- Scalability Pro 6.58.1 or later, with Archives built (`wp ssa build`). On an older version the
  harness stops; `--ignore-version` runs it anyway.

### How it detects the version and whether Archives is active

- **Version:** the `SPRO_VERSION` constant Scalability Pro defines from its plugin header.
- **Archives loaded:** Scalability Pro's Archives functions exist (`sstr_will_serve()`). They do
  not when `SPRO_DISABLE_ARCHIVES` is defined in `wp-config.php`.
- **Archives built:** the table `<prefix>sstr_object_ancestors` exists.
- **Archives switched on:** `enabled` in the `sstr_settings` option. If it is off,
  `--assume-enabled` switches it on in memory for this run only.
- **Serving now:** Scalability Pro's own `sstr_archives_bypass_reason()`. When the queue is
  behind and "Fall back to WordPress's queries while Archives is behind" is on, Archives steps
  aside; the harness says so, and every listing is then WordPress's own.
- **Served or not, per listing:** whether any query during that listing read the Archives table.
  A listing Archives declines (for example a sort its table has no column for) is reported as
  answered by WordPress itself. It still has to match, but it says nothing about Archives.

## Install

Download `archives-check.php` from this repository, or clone it:

```bash
git clone https://github.com/superspeedyplugins/scalability-pro-archives-test-harness.git
```

Then load it with WP-CLI's `--require` from your WordPress directory:

```bash
wp --require=/path/to/archives-check.php archives-check compare
```

Or install it as a WP-CLI package, after which `--require` is not needed:

```bash
wp package install https://github.com/superspeedyplugins/scalability-pro-archives-test-harness.git
wp archives-check compare
```

## Run it on staging

Run it on a staging copy of your store. `compare` writes nothing itself, but it runs a few
hundred product queries, which is real load on a live database.

```bash
cd /path/to/staging/wordpress
wp --require=/path/to/archives-check.php archives-check compare
```

Useful options:

```bash
# A stock-first sort, as a snippet on the site applies it
wp --require=archives-check.php archives-check compare --meta-sort=_stock_status

# Several custom field sorts; :DESC reverses, :num sorts numerically
wp --require=archives-check.php archives-check compare --meta-sort=_stock_status,rank:DESC:num

# Particular categories, more pages, every listing printed
wp --require=archives-check.php archives-check compare --categories=coats,hats --pages=6 --verbose

# Every category (slow on a big catalogue)
wp --require=archives-check.php archives-check compare --max-categories=all

# Only some orderings, only the page query
wp --require=archives-check.php archives-check compare --orderings=default,price,price-desc --variants=main
```

### Multisite

Each site in a network has its own Archives table. Point the harness at a subsite with WP-CLI's
global `--url`:

```bash
wp --require=archives-check.php --url=https://staging.example.com/subsite/ archives-check compare
```

To check every site in turn:

```bash
for url in $(wp site list --field=url); do
    wp --require=archives-check.php --url="$url" archives-check compare --report="report-$(echo "$url" | md5sum | cut -c1-8).json"
done
```

## Read the output

```text
Scalability Pro Archives test harness 1.0.0
Site: https://staging.example.com/ (blog 1)
WordPress 6.9, WooCommerce 10.5.4, Scalability Pro 6.58.1, PHP 8.3.14, database 10.11.8-MariaDB
Archives: switched on, table built (1,912 rows), queue 0 waiting, fallback while behind disabled
Listings: the shop and 6 categories, 10 orderings, main and ids queries, pages 1-3 plus the last page.

MISMATCH category coats, price, page query, page 2
    order: first difference at position 4, WordPress 1180, Archives 1174
    https://staging.example.com/product-category/coats/page/2/?orderby=price

Compared 616 listings: 616 served by Archives, 0 answered by WordPress itself.
Matches: 615. Tie-order only: 0. Mismatches: 1.
Report: /path/to/archives-check-report-1-20261221-101500.json
Result: FAIL
```

- **MISMATCH** lines name the listing, what differs and the front-end URL of the same listing,
  so you can open it with Archives on and off and see the difference yourself. A custom field
  sort has no URL parameter; its URL is the listing with your snippet applied.
- **TIES** lines are not failures. Sorting by title, or by WooCommerce's default `menu_order`
  then title, leaves products with the same title and menu order in no particular order:
  WordPress's SQL has no tie-breaker, so the database may return them either way, run to run.
  When two results differ only among such products, the harness says so and passes them.
  `--strict-ties` counts them as mismatches.
- **Not served by Archives** lists orderings Archives left to WordPress. Those listings compare
  WordPress with itself. If you expected Archives to serve them, check that the column or custom
  field is configured in the Archives settings.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every listing matches, and Archives served at least one |
| 1 | At least one mismatch (or, for `status-test`, a failed case) |
| 2 | Inconclusive: Archives is not loaded, not built, switched off, or served no listing |
| 3 | Could not run: WooCommerce or Scalability Pro missing, an old version, bad options |

### The JSON report

Every run writes a JSON report (`--report=<file>`, default
`archives-check-report-<blog id>-<UTC time>.json` in the current directory). It holds the
environment (versions, Archives state, queue), the options, a summary, and for every listing:
its label, front-end URL, whether Archives served it, the status (`match`, `tie-order` or
`mismatch`) with reasons, and both results in full (IDs in order, `found_posts`,
`max_num_pages`, database errors, warnings).

## Write mode (staging only)

> **Warning.** `status-test` changes a product on the site it runs on. Run it only on a staging
> copy, never on the live store. It refuses to run without both `--write` and
> `--confirm-staging`.

```bash
wp --require=archives-check.php archives-check status-test --write --confirm-staging
wp --require=archives-check.php archives-check status-test --write --confirm-staging --product=123 --statuses=private
```

It tests that a product leaves every listing when it becomes private, a draft or trash, and comes
back when it is restored. For each status in turn:

1. **Record.** The product's `wp_posts` row, its post meta and its categories, and those of its
   variations, are written to a journal file (`--journal=<file>`) before anything changes.
2. **Change.** The status is changed through WordPress (`wp_update_post()`, or `wp_trash_post()`
   for trash), as an editor's change would be, so WooCommerce and Archives hear of it.
3. **Before the queue is applied.** In the same process, while the Archives table still holds the
   product as published, the product must already be missing from every listing it belongs to
   (the shop, its categories and their parent categories, every ordering, every page checked),
   and every total must be WordPress's.
4. **Drain.** `wp ssa drain` applies the Archives queue, in its own process, as the command you
   would run. If WP-Cron or Action Scheduler runs Archives' scheduled queue processor first, the
   drain reports 0 applied; the change has been applied either way, and the next step checks it.
5. **After the drain.** Every one of those listings must match WordPress exactly, without the
   product.
6. **Restore.** The status is put back through WordPress. Anything the change moved that
   WordPress does not put back by itself (the modified date, for example) is written back from
   the journal, followed by `wp ssa refresh <id>`, which is how Archives is told about a direct
   database write. Then `wp ssa drain` again.
7. **After the restore.** The product's row, meta and categories must equal the journal, and
   every listing must match WordPress again, with the product back in them.

### The restore is part of the test

Our own test suites never tear anything down after a run, so that whatever a run left behind
can be inspected. Your staging site is not our test site, so here the restore is a step of each
test case, not a clean-up after it: a case whose product cannot be put back exactly as the
journal recorded it **fails**, and the report says which field differs.

The journal is kept after the run. If a run is interrupted (a lost connection, a fatal error),
restore whatever it changed with:

```bash
wp --require=archives-check.php archives-check undo archives-check-journal-1-20261221-101500.json
wp ssa drain
```

`undo` restores only the changes the journal records as not yet restored.

### What else a status change does

The change is a real change on the site. Anything that reacts to a product changing status
reacts to it here too: WooCommerce webhooks, search-index and feed plugins, cache purges, and
stock or marketplace syncs. Switch those off on staging, or point them elsewhere, before running
`status-test`.

## Limitations

- **The queue window.** Archives applies product changes through a queue, normally within
  seconds. Until a change is applied, the Archives table can be behind. Archives hides a product
  that has stopped being public at once, without waiting for the queue, but other changes
  (a new product, a price, a category) show in Archives listings once the queue has applied them.
  With "Fall back to WordPress's queries while Archives is behind" on, listings switch to
  WordPress's own queries while the queue is more than its limit (60 seconds by default) behind;
  with it off (the default), Archives keeps serving its table. Either is accepted behaviour.
  A `compare` run while products are being edited, imported or synced can therefore report
  differences that are only the queue catching up. Run `wp ssa drain` first, and run the
  harness while nothing else is changing products.
- **During that window, a removed product leaves a gap.** Before the queue is applied, Archives
  takes the removed product out of the page it read, so that page shows one product fewer than
  WordPress's while its total is already right. The listing's later pages are still read from
  the table as it was, so until the queue applies the change they start one product early and
  their total is one higher than WordPress's. `status-test` requires, before the drain, that the
  product is shown nowhere and that every page that held it has WordPress's total; it counts the
  other pages and reports them as accepted. After the drain it requires an exact match
  everywhere.
- **WP-CLI, not a browser.** Listings are built in WP-CLI, logged out, the way WordPress builds
  the front-end main query: WooCommerce's own product query, `?orderby=`, your theme's products
  per page and any `pre_get_posts` code all apply. Anything that only happens in a real HTTP
  request (a page cache, a plugin that changes queries only for front-end requests,
  geolocation, a logged-in customer's view, layered navigation and price filters from the URL)
  is not part of it.
- **Scope.** The shop and product categories. Tags, attributes, brands, search and filter
  plugins' own listings are not checked.
- **Load.** Each listing is two product queries. The defaults make several hundred on a store
  with many categories. Use `--max-categories`, `--orderings`, `--pages` and `--variants` to
  keep it small on a big catalogue.
- **Random order** (`rand`) and search relevance are not checked: they have no fixed result to
  compare.

## Report a mismatch

If the harness reports a mismatch, please send it to us through
[superspeedyplugins.com](https://www.superspeedyplugins.com/) support, with:

- the JSON report file;
- the console output;
- your Scalability Pro, WooCommerce and WordPress versions (they are in the report);
- whether products were being changed while it ran.

Please do not post your report publicly: it contains your product IDs and your site's address.

## Testing the harness itself

`tests/seed-demo-catalogue.php` seeds a demo catalogue with the ties and edge cases that catch
ordering faults. It deletes products, so use it only on a throwaway WordPress site:

```bash
wp eval-file tests/seed-demo-catalogue.php 300
wp ssa configure --post_date=true --menu_order=true --post_title=true --add_meta_key=_stock_status:varchar
wp ssa build && wp ssa enable
wp --require=archives-check.php archives-check compare --meta-sort=_stock_status
```

A good harness also has to fail: change a product's row in the `<prefix>sstr_object_ancestors`
table on that throwaway site (for example its `post_date`, or delete one of its rows) and
`compare` must report a mismatch for the listings that product is in.

## Licence

GPL-3.0-only. See [LICENSE](LICENSE).
