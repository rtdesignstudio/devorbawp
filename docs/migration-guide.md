# Migrating from WPML to DeVorbaWP

*Romanian version: [migration-guide.ro.md](migration-guide.ro.md).*

> ## ⚠️ Make a full backup first: the database AND the files
>
> Before you install DeVorbaWP on a WPML site, and again right before the import, make a full
> backup of the database and of the files, and check that you can restore it. The import changes
> how the site shows languages. If something goes wrong, **the backup is the only safe way
> back**. Run the migration on a copy of the site (staging) first, never directly on the live
> site.

What is true, so you neither panic nor relax too early:

- The import **does not delete or change** the WPML data. It only reads it.
- What you edit in DeVorbaWP after the import **does not go back** to WPML.
- Deleting the WPML data is a **separate step, and it cannot be undone**. Nothing deletes it
  unless you ask for it explicitly.

## What is supported

- WPML 4.4 or newer (older versions are refused).
- The URL format "different languages in directories" (`/en/...`). Languages on separate
  domains or with `?lang=` are refused.
- Every active WPML language must be a language DeVorbaWP knows.
- A single site. Multisite is refused (the import and the deletion of the WPML data).
- At least 128 MB of PHP memory and at least 20 seconds of execution time per request (the web
  server's values matter for an import from the admin).
- DeVorbaWP tables that compare with the WordPress tables (same collation; see
  [Troubleshooting](#troubleshooting-translated-pages-answer-404-database-collation)). The import
  converts the DeVorbaWP tables itself when it starts; the dry run only warns.

The checks before the import test all of the above. When one fails, the import does not start:
nothing is ever migrated halfway.

DeVorbaWP itself needs PHP 7.4+ and WordPress 6.5+. These are not import checks: they are
declared in the plugin header, and WordPress does not activate the plugin on older versions.

## Overview

1. Back up the live site, then make a copy of it (staging).
2. On the copy: deactivate WPML and every WPML add-on, then activate DeVorbaWP.
3. From the copy, capture the URLs of the live site, which still runs WPML:
   `wp devorba capture-urls --from=<live url>`. Do this **before you touch the live site**.
4. On the copy: import (WP-CLI or the admin screen).
5. Read the report, check the site, fix what the report points at.
6. Go live, in one of two ways (see "Going live" below):
   - move the migrated copy live (no gap at all on the live site), or
   - repeat steps 2 and 4 on the live site, after a fresh backup, keeping the time between
     deactivating WPML and starting the import short, or behind your own maintenance page.
7. After about 30 days, when everything works, delete the WPML data (optional, irreversible).

## 1. Back up and work on a copy

Make the full backup (database and files) of the live site and keep it. Then make a copy of the
site (staging, or a local copy) and do everything below on the copy first. Only when the copy
works do you repeat the migration on the live site, again after a fresh backup.

If the copy is protected with HTTP basic auth, the verification's requests need the credentials:
add them with the `devorba/import/verify_request_args` filter (it receives the request arguments
and the URL).

### Going live

The live site's URLs must be captured while it still runs WPML: do step 3 first, before you
change anything on the live site.

On the live site, between the moment you deactivate WPML and the moment the import starts, the
site has no multilingual plugin running: language URLs (`/en/...`) answer 404 and visitors see
the wrong content. DeVorbaWP's own maintenance page starts only with the import, so it does not
cover that gap. Either keep the gap short (have everything ready, deactivate WPML, activate
DeVorbaWP and start the import right away), or put the site behind your own maintenance page
for the whole operation. Moving the already migrated copy live avoids the gap (and a second
import) entirely.

## 2. Deactivate WPML, activate DeVorbaWP

DeVorbaWP refuses to run while WPML (`sitepress-multilingual-cms`) is active. Deactivate WPML and
all its add-ons, for example:

- `sitepress-multilingual-cms` and any other plugin whose folder starts with `sitepress-` or
  `wpml-` (String Translation, Media Translation, Translation Management...);
- `acfml` (Advanced Custom Fields Multilingual);
- `woocommerce-multilingual`;
- `ld-multilingual` (LearnDash);
- `wp-seo-multilingual` (Yoast SEO Multilingual);
- `gravityforms-multilingual`, `contact-form-7-multilingual`, `buddypress-multilingual`.

Deactivating does not delete their data: the WPML tables and options stay in the database.

Keep active every plugin that registers post types or taxonomies (LearnDash, WooCommerce, your
own CPT plugin...): translation links of types that are not registered at import time are skipped
(reason `unregistered_type`).

Then activate DeVorbaWP. With WPML data in the database, the admin menu **DeVorbaWP → Import
from WPML** appears.

## 3. Capture the URLs before the migration

The verification can compare the site after the import with a list of URLs captured before it.
This is how you prove that no translated page lost its address.

```
wp devorba capture-urls --from=https://www.example.com --file=urls-before.txt
```

- `--file=<file>` (required): where to write the URLs, one per line.
- `--from=<url>`: the site to read. Point it at the **live site, still running WPML**. Without
  it, the command reads the site it runs on.
- `--max=<urls>`: stop after this many URLs (default 10000).

The URLs come from the site's sitemap: `wp-sitemap.xml` (WordPress), `sitemap_index.xml` (Yoast
SEO, Rank Math) or `sitemap.xml`, following sitemap indexes on the same host only. A warning says
when the list may be partial (a limit was reached or a sitemap failed).

URLs are later compared by path and query (scheme, host, trailing slash and percent-encoding are
ignored; URLs with unencoded non-ASCII characters, such as Cyrillic, are fine), so a list
captured on the live site can be checked on a copy at another address. The first line of the
file (`# home: <url>`) names the home of the captured site: its folder is replaced by the folder
of the site being checked, so a site in a sub folder (`/old-site/`) can be checked on a copy in
another folder or at the root. Keep that line when you edit the file; without it, only this
site's own folder is recognised.

## 4. Import

The import has two entry points that do the same steps with the same saved state: WP-CLI and the
admin screen. It runs in batches, in this order:

1. **Settings:** active languages, default language, translatable post types and taxonomies,
   synchronisation options, custom field modes (`custom_fields_translation`; only for keys that are
   not ACF fields), translated post type and taxonomy slugs, hreflang, the language of classic
   widgets, the "skip missing translations" switcher option and the switcher template (WPML's
   legacy dropdown becomes the dropdown, anything else the list).
2. **Translation links** of posts and terms (`icl_translations`): pages, posts, custom post types,
   categories, tags, custom taxonomies, menus, block navigation menus, Contact Form 7 forms and
   attachments, as WPML linked them. Each translation group gets exactly one original: the member
   in the default language, otherwise the member WPML had as the original (the lowest ID if there
   are several).
3. **ACF field modes:** the ACFML preference (`wpml_cf_preferences`) of every field group saved in
   the database becomes the field's DeVorbaWP translation mode. Field groups from `acf-json` or
   PHP are not changed; while the WPML compatibility layer is on (the default after an import),
   their ACFML preference is still read. ACF options pages stay where they are: ACFML already
   stores them as `options_{lang}`, which DeVorbaWP reads.
4. **Strings:** the WPML strings with at least one completed, non-empty translation, with those
   translations.
5. **Verification** (see section 5).

The import replaces the DeVorbaWP languages, settings, translation links and strings of the site.
When it finishes, the site is marked as migrated (`devorba_migrated_at`) and the import refuses
to run again, so that it never overwrites what you edited in DeVorbaWP. Starting over is possible
(`--reset`, or "Advanced: start over" in the admin), with the same warning and confirmations: it
discards everything edited in DeVorbaWP since the migration. The reset and the new start happen
together: if the start fails before it changes anything, the site stays migrated, with its
report. Once the new import has started, the old one is gone: if you cancel the new import, the
site is no longer migrated and has no DeVorbaWP translation links or imported strings, and you need
a new import (the WPML data is still there, so you can run it).

The import empties the DeVorbaWP strings before it imports WPML's. When it finishes (and when it
is cancelled), the site's own strings are registered again on the Strings screen: the site title,
the tagline, the admin texts declared by `wpml-config.xml` files and the widget titles. Those WPML
had translated come with their translations; the others are there to translate.

### WooCommerce

Keep WooCommerce active during the import. The translation links of products, variations, product
categories and tags and the global attributes (`pa_*`) are imported like those of any other type.
WooCommerce Multilingual kept a stock per translation; DeVorbaWP shares one stock per translation
group. So when the import finishes, DeVorbaWP works through the imported products in the
background (on the next admin pages, in cron or WP-CLI, never on visitors' pages):

- it sets the stock of each product and its translations to the smallest value of the group, so
  nothing is sold beyond what is in stock; the old values are kept in the
  `_devorba_stock_before_align` custom field, and an admin notice lists the products changed;
- it creates the variations missing on the translations of variable products and links them to
  the original's;
- it recounts the review figures of each group.

Shop translation is a switch since 0.8.0 (**DeVorbaWP → Settings → Integrations**, "Translate the
WooCommerce shop"; `wp devorba integration woocommerce on|off|status`), off by default. When the
import finds translated products (WooCommerce Multilingual), it turns the switch on as soon as the
translations are imported, so the verification step samples the shop too and the work above is
queued; cancelling the import turns it off again. Without translated products the switch stays
off: turn it on yourself if you want the shop translated (administrators see an offer to do so).
Turned off, nothing is deleted, but the shop lists the products of every language together and
sales and edits are not synced between languages; turning it back on aligns the stock to the
smallest of each group and resyncs the products.

**Resync products** (Settings → Advanced) is there if you want to copy the shared fields of every
original to its translations at once. The language of existing orders (WooCommerce
Multilingual's order meta) is not imported: those orders use the default language. Multi-currency
and WooCommerce Multilingual's own settings are not migrated.

### Maintenance mode

By default, visitors see a maintenance page (HTTP 503 with `Retry-After: 300`) while the data is
imported. Users with the `manage_options` capability (administrators) still see the site. The
maintenance page is turned off by itself:

- when the verification starts (the data is in place, and checking URLs can take a while);
- at the end, on cancel, and when a step fails;
- after two hours without import activity.

No file is written (no `.maintenance`), so nothing can lock you out.

Since administrators see the site normally, DeVorbaWP reminds them: while maintenance is on, or
while an import is started and not finished, every admin screen shows a notice with a link to the
import screen (maintenance is on; the import is in progress or was interrupted at a step; or a
step failed, and then visitors see a half-imported site until you choose **Retry** or **Cancel the import**).
On the front end, the admin bar shows "Maintenance mode is on" while it is.

### From WP-CLI

First the dry run: the checks and the analysis, nothing is written.

```
wp devorba import-wpml --dry-run
```

Then the import:

```
wp devorba import-wpml --compare-urls=urls-before.txt
```

| Flag | Meaning |
|---|---|
| `--dry-run` | Run the checks and the analysis only. Nothing is written. |
| `--batch=<rows>` | Rows per batch (default 1000, at most 2000). |
| `--no-maintenance` | Keep the site open to visitors during the import (maintenance is on by default). |
| `--compare-urls=<file>` | The URLs captured before the migration; the verification checks each one. |
| `--reset` | Allow a new import on a migrated site (asks its own confirmation). |
| `--yes` | Answer yes to the confirmations. |

The command runs the checks, asks you to confirm that you made a backup, then shows a progress bar
and the log, and prints the report at the end. Exit codes:

- `0`: the import is finished and the verification passed;
- `1`: failed or refused (a blocking check, a read error, a step that failed). The site is not
  marked as migrated;
- `2`: the import is finished, but the verification found problems: read the report.

An interrupted import (a closed terminal, a crash) is resumed by running the same command again,
without `--reset`. Give `--compare-urls` again when you resume: the list is taken as long as the
verification has not started (later, the command refuses it with a message). Nothing is duplicated: every write is an upsert and the position advances only
after a batch succeeds. A lock keeps two batches from running at the same time (admin and CLI
included); it expires after five minutes without activity. To cancel an import in progress, use
the **Cancel the import** button on the admin screen. A cancelled import leaves the site not
migrated. While a batch holds the lock (or for 5 minutes after a batch died, for example a killed
process), the cancel asks you to try again within 5 minutes.

### From the admin

Open **DeVorbaWP → Import from WPML** (administrators only). The screen has four parts:

1. **The warning.** Read it.
2. **Checks before the import.** Every check is marked ✓ (passed), ✗ (blocks the import) or !
   (a warning that does not block it, such as the theme check in section 6).
3. **Analysis (dry run).** Required: it shows what will be imported, by type and language, and
   what will not be imported and why. Nothing is written. The import can only start within an
   hour of your own analysis.
4. **Start the import.** Check "I made a backup of the database and of the files", type `IMPORT`
   in capital letters, leave the maintenance box checked (or uncheck it to keep the site open),
   and optionally choose the URL file from `capture-urls` (a text file, at most 2 MB and 50,000
   lines).

The import runs in small batches sent by the browser (200 rows per batch). Keep the tab open. If
it closes or the connection drops, the progress is saved: when you come back, the screen says
where the import stopped and offers **Continue**. **Retry** continues after an error. **Cancel
the import** removes the DeVorbaWP data imported so far (translation links, strings) and restores
the DeVorbaWP settings from before the import; the WPML data is not touched. Two small keys stay,
read by DeVorbaWP only: `devorba_lang` (the language) added to widgets that had a WPML language,
and `devorba_translate` (the translation mode) added to the settings of ACF fields.

At the end, the screen shows the report; **Download the report (JSON)** saves it.

Once the import is finished, **Import from WPML** leaves the DeVorbaWP menu. The **DeVorbaWP →
Overview** screen then shows when the site was migrated and whether the verification passed;
**See the report** opens the import screen again (the report, starting over, and deleting the
WPML data in section 9). The imported languages and settings are under **DeVorbaWP → Settings**
(sections Languages, Content, Fields, Synchronization, Language switcher and Advanced), and the
imported strings under **DeVorbaWP → Strings**.

## 5. Reading the report

The report starts with `Verification: passed.` or `Verification: problems found.`, then:

- **Translation links:** how many were imported, how many groups got a new original
  ("sources normalised"), and the rows that were **skipped**, by reason:
  - `missing`: the post or term no longer exists (orphan rows left by WPML after deletions);
  - `unregistered_type`: the post type or taxonomy is not registered on this site (a plugin is
    inactive, or it was removed);
  - `inactive_language`: the language is not active in WPML;
  - `type_mismatch`: WPML recorded the element with another post type or taxonomy than it has now;
  - `mixed_types`: one WPML group mixed element types; the majority type is kept, the other
    members are skipped.
- **ACF fields:** updated, kept (fields that already had their own mode), local (`acf-json` or
  PHP).
- **Strings:** imported strings and translations, and the ones skipped: `wordpress` (WPML's
  `WordPress` context; its slug translations are imported with the settings), `acf_field_group`
  (ACF field group labels), `gutenberg` and `package` (string packages), `inactive_language`,
  `invalid` (no domain, name or language), `too_long` (domain, context or name over 190
  characters).
- **Links (expected / imported)** per element type and language. Expected means WPML's rows
  minus the skipped ones; any difference is marked `mismatch` and fails the verification.
  Imported means the rows of the groups the import wrote: posts and terms created on the site
  while the import ran (by an editor) are not counted, and are listed as extra links (informative).
- **Strings (expected / imported)** and **Translated slugs (WPML / imported)**. Imported strings
  are those the import wrote; strings that themes and plugins registered while it ran (they do on
  every request) are listed as extra strings (informative, they do not fail the verification).
- **URLs answering 200:** up to 50 random published items per language (posts, pages, terms)
  are requested on this site. Each must answer 200 itself; a canonical URL that redirects is
  listed with its code. A language that has published items but yields no URL to check is marked
  `nothing was checked`, and fails the verification.
- **Database errors during the verification:** any query of the verification that failed, with
  the database's message. Any error fails the verification (a failed query returns no rows, which
  must not pass as "nothing to check").
- A URL list that was given but not compared (or only in part) is reported and fails the
  verification. A list or an import state that the database refuses to save stops the import
  with the database error, instead of going on without it.
- **Database errors of other code** (another plugin, for example) are listed too, but do not fail
  the verification.
- With a URL list from `capture-urls`:
  - **Missing (404/410):** URLs of the old site that are gone. This is what costs SEO: fix each
    one (a slug, a missing translation link, a redirect);
  - **Other status codes**, for example 500 or a redirect to another host;
  - **Redirected on this site:** URLs that still work through a redirect on the same host (at
    most 3 hops), with their final URL. Informative, they do not fail the verification;
  - **In the sitemap now but not in the list:** new URLs. Informative.
- **Log:** the last operations.

The verification passes when the link and string counts match, no database query failed, every
language with published items has a sample and every sampled URL answers 200, and the URL list
(when given) was compared in full, with no URL missing or answering with another code.

### Troubleshooting: translated pages answer 404 (database collation)

On an old site the WordPress tables can use another collation than the one WordPress uses for
new tables today (for example `utf8mb4_unicode_ci` while new tables get
`utf8mb4_unicode_520_ci`). Before 0.8.2, DeVorbaWP created its tables with the new one, and MySQL
refuses to compare two collations of one character set: every language query failed with
`Illegal mix of collations ... for operation '='`, nothing was found, and translated posts,
pages and terms answered 404 (the default language too, on most pages).

Since 0.8.2 DeVorbaWP creates its tables in the collation of `wp_posts`. After the update, the
existing translations table (the only DeVorbaWP table joined with the WordPress tables) is
converted to that collation once: by the first admin screen, by **any WP-CLI command** (even
`wp option get home`), or by WP-Cron, which the update schedules when a visitor's request ran it.
A visitor's request converts it itself only when the language queries really fail there (so a site
whose cron does not run is not left broken). The conversion runs under a lock, so two requests
never convert at the same time. An import converts it too when it starts, after the confirmation (the dry run lists it as a
warning). If the conversion cannot fix it, for example because `wp_posts` and
`wp_term_taxonomy` themselves use different collations, or because the database user may not
`ALTER` tables, the import is blocked and an admin notice shows the database error; the notice
also has a button that converts the table. When the WordPress tables differ among themselves,
convert them to one collation (ask your host), then run the import.

To see the collations, or convert from WP-CLI:

```
wp devorba collation
wp devorba collation --fix
```

After the conversion, **purge the page cache** (caching plugin, server or CDN cache): pages cached
while the joins failed are still the 404s.

## 6. Themes and plugins that use WPML code

DeVorbaWP has a WPML compatibility layer, on by default on migrated sites: it provides the
constants `ICL_LANGUAGE_CODE` and `ICL_LANGUAGE_NAME`, the functions `icl_get_languages()`,
`icl_object_id()`, `icl_t()`, `icl_register_string()` and `icl_translate()`, the public WPML
filters and actions for languages, translated IDs and strings (`wpml_current_language`,
`wpml_object_id`, `wpml_translate_single_string`...) and the legacy switcher markup of
`do_action( 'wpml_add_language_selector' )`, with WPML's CSS classes. You can turn it off in
**DeVorbaWP → Settings → Advanced** (WPML compatibility), or with
`define( 'DEVORBA_WPML_COMPAT', false );`. How that switcher looks (layout, names, flags) is set in
**DeVorbaWP → Settings → Language switcher**, with a preview.

It deliberately does **not** define `ICL_SITEPRESS_VERSION`, the `SitePress` class or the
`$sitepress` global. Third-party plugins (Yoast SEO, ACF, Contact Form 7...) test for these names
to start their own WPML integration, which then calls WPML internals that do not exist: with
DeVorbaWP those integrations stay off, by design.

A theme that tests for these names will take a different code path after the migration, or fail
on `$sitepress->...` calls. The checks scan the PHP files of the active theme and its parent
(`vendor` and `node_modules` skipped) and list every place, with file and line, as a warning
(it does not block the import). Replace such tests with:

```php
if ( defined( 'ICL_LANGUAGE_CODE' ) ) { ... }
```

and replace calls on `$sitepress` with the public API, for example
`apply_filters( 'wpml_current_language', null )`.

## 7. What is not migrated

- WPML translation jobs, the Translation Editor (ATE), translator roles and translation memory.
  DeVorbaWP has none of these.
- String packages: Gutenberg blocks, page builders and other plugins' packages, and the strings
  of the `WordPress` context other than the slugs. The translated text of a post is normally saved
  in the translated post itself, so pages keep their content; what a plugin reads only from its
  package is not carried over.
- Strings without a completed translation.
- ACF field group labels (`acf-field-group-*` strings).
- Translation links that are not posts or terms (comments, packages).
- WPML's switcher positions (menu, footer, widget) and the settings of the add-ons (Media
  Translation, WooCommerce Multilingual, ACFML options other than the field preferences...).
  Place DeVorbaWP's switcher (`[devorba_switcher]`, the block or the function) where you need it.
- WooCommerce Multilingual's own data: prices per currency (multi-currency is not supported), its
  settings and the language of existing orders (they use the default language). Products,
  variations, product categories, tags and attributes are imported; see
  [WooCommerce](#woocommerce).
- LearnDash structure IDs (`course_id`, `lesson_id`, `ld_course_steps`, `quiz_pro_id`,
  `ld_quiz_questions`...) are not mapped between languages, exactly as on WPML: each translated
  course is its own course with its own structure.
- "Display as translated" (showing the original when a translation is missing) and redirecting
  by browser language are not supported.

The analysis lists, with counts, the string packages, translation jobs, untranslated strings and
other links that will not be imported.

## 8. Going back to WPML

As long as you have not deleted the WPML data, going back means: deactivate DeVorbaWP, then
activate WPML and its add-ons again. WPML finds its data exactly as it left it.

What is lost: everything that lives only in DeVorbaWP and was done after the import, such as
translation links created or changed, string translations, and DeVorbaWP settings. WPML does not
know the language of posts or terms created after the import. Posts and terms themselves are
ordinary WordPress content: changes made to them stay.

After the WPML data was deleted, the only way back is the backup.

## 9. Deleting the WPML data (after about 30 days)

DeVorbaWP does not need the WPML data any more, but it is your way back. Wait until you are sure
everything works; we recommend at least 30 days (the admin screen shows how many days have passed
since the migration, it does not enforce it). Make a fresh backup first. **This cannot be undone.**

Deleting is refused on a multisite, while the site is not migrated, while an import is in progress, and while a
WPML plugin or add-on is active (folders starting with `sitepress-` or `wpml-`, `acfml`,
`woocommerce-multilingual`, `ld-multilingual`, `wp-seo-multilingual`,
`gravityforms-multilingual`, `contact-form-7-multilingual`, `buddypress-multilingual`).

Exactly this is deleted (both entry points list every item with counts before asking):

- the database tables whose name starts with `{prefix}icl_` (this site's prefix only), with their
  rows;
- the options whose name starts with `icl_`, `_icl_`, `_wpml_`, `wpml_`, `wpml-`, `wpml.` or
  `wpml(` (upper or lower case, so `WPML(TM)`... too), and the transients and site transients,
  with their timeouts, whose name starts with `wpml_`, `wpml-`, `wpml.` or `wpml(`;
- post meta `_wpml_*`, `_icl_*` and `wpml_media_processed`;
- term meta `_wpml_*` and `_icl_*`;
- user meta `icl_*`, `wpml_*`, `_wpml_*`, `wpml-*` and `{prefix}wpml_*`.

Nothing else: the DeVorbaWP data, your content, the widget copies `widget_*_icl` (including
`widget_icl_lang_sel_widget`), names that merely contain "wpml" (`rank_math_wpml_*`...) and the
ACF field settings (where the compatibility layer still reads the ACFML preference) stay.

In the admin: on the import screen (**DeVorbaWP → Overview**, **See the report**), section
**Delete the WPML data**, press **Show
what will be deleted**, read the list, check "I made a full backup of the database and of the
files, and I understand that this cannot be undone", type `ȘTERGE` (`ŞTERGE` and `STERGE` are
accepted too, in capital letters) and press **Delete the WPML data**.

From WP-CLI:

```
wp devorba cleanup-wpml --dry-run
wp devorba cleanup-wpml
```

`--dry-run` only lists what would be deleted. Without it, the command lists everything, asks you
to confirm the backup, then to type `ȘTERGE`. `--yes` skips both questions. Exit codes:

- `0`: the data was deleted; with `--dry-run`, there is data to delete and nothing blocks;
- `1`: refused, failed, or there is no WPML data left to delete. This also applies to `--dry-run`:
  a dry run on a site where everything was already deleted exits with `1`.

Every deleted item is recorded (option `devorba_wpml_cleanup`), so a run that stops halfway
leaves a complete record; run it again to delete what is left.
