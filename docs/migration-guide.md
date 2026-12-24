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
   `wp devorba capture-urls --from=<live url>`. Do this **before you touch the live site**. (On
   a site where WPML is still active, use the capture of section 3 that runs without activating
   DeVorbaWP.)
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

Also deactivate the add-ons of other plugins that exist only to connect them to WPML (LearnDash
Multilingual, for example, whatever its folder is called): without WPML they have nothing to do, and
may call WPML code that is no longer there.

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
- `--status`: also request every URL, one by one, and write the HTTP status after it
  (`https://www.example.com/account/ 404`). Use it when the site has pages that answer an error to
  visitors under WPML too (a members' page, for example): the verification then lists them apart
  instead of failing. It takes as long as the site needs to answer every URL once.

The URLs come from the site's sitemap: `wp-sitemap.xml` (WordPress), `sitemap_index.xml` (Yoast
SEO, Rank Math) or `sitemap.xml`, following sitemap indexes on the same host only. Under WPML,
Yoast SEO serves a sitemap index per language in a directory, and the root one may list only the
default language: the capture also reads `/{lang}/sitemap_index.xml` (and `/{lang}/` with the file
name of the root sitemap) for each language in a directory and merges their URLs, each once; a
language without its own index is no failure. A warning says when the list may be partial (a limit
was reached or a sitemap failed).

URLs are later compared by path and query (scheme, host, trailing slash and percent-encoding are
ignored; URLs with unencoded non-ASCII characters, such as Cyrillic, are fine), so a list
captured on the live site can be checked on a copy at another address. The first line of the
file (`# home: <url>`) names the home of the captured site: its folder is replaced by the folder
of the site being checked, so a site in a sub folder (`/old-site/`) can be checked on a copy in
another folder or at the root. Keep that line when you edit the file; without it, only this
site's own folder is recognised. When a list has no such line and none of its URLs is under the
folder of the site being imported, the import warns before it compares (WP-CLI before its
confirmation, and in the log of the import and of the report): each URL would otherwise be
requested as it is and reported missing.

**On a site where WPML is still active.** DeVorbaWP cannot be activated next to WPML, so its
commands are not there. To capture on such a site (for example a copy of the site before the
switch, read through its own address), run the same capture without activating DeVorbaWP; the
plugin only has to be uploaded:

```
wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt [<site URL>] [<most URLs>] [status]
```

It writes the same file as `capture-urls` (with the `# home:` line). Without a site URL it reads
the site it runs on. The word `status`, last, does what `--status` does.

**When the sitemap gives no URL.** A capture that finds no URL stops with a warning and exit code 1,
and writes no file: no sitemap, an empty one, or a sitemap plugin that answers its sitemap index
for every one of its sitemaps (a pilot site's plugin did; the capture used to report "0 URLs" as a
success). Build the list from the database instead, on the copy where WPML still runs:

```
wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt from-db [<most URLs>] [status]
```

It lists, for every active WPML language, its home (as WPML links it, and `/{lang}/`, which WPML may
redirect: the verification expects that), its published posts and pages of the public post types and
its categories and terms, empty ones included (their archives answer too), the archives of the post
types that have one and the posts page (every one, in every language: WPML answers them also
without posts in that language) and the author archives of the authors of published posts; then, in the
default language, the published posts of the public post types WPML does not translate (a quiz
plugin's, say) and the terms, empty ones included, of the public taxonomies WPML does not translate. It
uses WPML's own permalink functions, so they are the addresses WPML serves, each listed once (with
and without a trailing slash count as one). It only reads the database. (`wp devorba capture-urls --from-db`, on a site
where DeVorbaWP is active, cannot do it, since WPML never runs there: it prints this command.)

## 4. Import

The import has two entry points that do the same steps with the same saved state: WP-CLI and the
admin screen. It runs in batches, in this order:

1. **Settings:** active languages, default language, translatable post types and taxonomies,
   synchronisation options, custom field modes (`custom_fields_translation`; only for keys that are
   not ACF fields), translated post type and taxonomy slugs, hreflang, the language of classic
   widgets, the "skip missing translations" switcher option and the switcher template (WPML's
   legacy dropdown becomes the dropdown, anything else the list), and the **hidden languages**:
   a language WPML hid stays active and hidden (see [Hidden languages](#hidden-languages)). Three
   settings are set the way WPML behaved, and listed in the dry run under "Settings the import
   sets" and in the report: content that is not translated is redirected to the default language
   (see [Content that is not translated](#content-that-is-not-translated)); with ACFML the ACF
   options fallback is turned off and ACF options pages read every language's own values (see
   [ACF options and ACFML](#acf-options-and-acfml)); and an
   empty site language becomes the default language's locale (see [Site language](#site-language)).
2. **Translation links** of posts and terms (`icl_translations`): pages, posts, custom post types,
   categories, tags, custom taxonomies, menus, block navigation menus, Contact Form 7 forms and
   attachments, as WPML linked them. Each translation group gets exactly one original: the member
   in the default language, otherwise the member WPML had as the original (the lowest ID if there
   are several). Then the **menu language switchers** of WPML (WPML → Languages, "Menu language
   switcher") become DeVorbaWP switcher items (a custom link to `#devorba-switcher`) in each of
   those menus and in their translations, first or last as WPML placed them; the first menu slot
   sets the look of the switcher (flags, names, current language, list or dropdown). WPML
   switcher items already saved in a menu work as they are. With the WPML compatibility on, the
   languages of these switchers keep WPML's menu switcher classes on a migrated site
   (`wpml-ls-item`, `wpml-ls-menu-item`, `wpml-ls-item-{code}`, `wpml-ls-current-language`,
   `wpml-ls-first-item`, `wpml-ls-last-item`), so theme CSS written for them (a submenu shown on
   hover, for example) keeps working. The other places WPML shows a switcher
   (widget areas, the footer, the post translations links, WPML language widgets, shortcodes in
   posts, WPML switcher blocks in posts, templates and navigation menus) cannot be converted: the report lists them to redo by hand. Each created item carries
   the import's marker: running a batch again does not add it twice, and a cancel removes it.
3. **ACF field modes:** the ACFML preference (`wpml_cf_preferences`) of every field group saved in
   the database becomes the field's DeVorbaWP translation mode. Field groups from `acf-json` or
   PHP are not changed; while the WPML compatibility layer is on (the default after an import),
   their ACFML preference is still read. ACF options pages stay where they are: ACFML already
   stores them as `options_{lang}`, which DeVorbaWP reads. The dry run counts these fields as
   the import does: updated with their WPML mode, keeping their own mode, and local (`acf-json`
   or PHP, also when a copy is saved in the database: ACF uses the local one) left on the
   compatibility fallback. Its line "ACF names in WPML's custom field settings" counts something
   else: the names WPML lists among its custom fields that are ACF fields (they are not imported
   as custom fields, their mode comes from the field settings).
4. **Strings:** the WPML strings with at least one completed, non-empty translation, with those
   translations. The strings of plugins and themes that are not installed are skipped (see
   [Strings of missing plugins and themes](#strings-of-missing-plugins-and-themes)).
5. **Verification** (see section 5).

The import replaces the DeVorbaWP languages, settings, translation links and strings of the site.
When it finishes, the site is marked as migrated (`devorba_migrated_at`) and the import refuses
to run again, so that it never overwrites what you edited in DeVorbaWP. Starting over is possible
(`--reset`, or "Advanced: start over" in the admin), with the same warning and confirmations: it
discards everything edited in DeVorbaWP since the migration. The reset and the new start happen
together: if the start fails before it changes anything, the site stays migrated, with its
report. While the new import runs, a copy of the DeVorbaWP tables is kept (`…_bak`): if you cancel
the new import, the earlier migration is put back (translation links, strings, settings and
report), and the site stays migrated. Once the new import finishes, the copy is deleted.

The import empties the DeVorbaWP strings before it imports WPML's. When it finishes (and when it
is cancelled), the site's own strings are registered again on the Strings screen: the site title,
the tagline, the admin texts declared by `wpml-config.xml` files and the widget titles. Those WPML
had translated come with their translations; the others are there to translate.

Admin texts a site registered by hand in WPML's String Translation (a theme mod such as the footer
text, a plugin's option), which no `wpml-config.xml` declares, are translated too: the import reads
WPML's list of them (`_icl_admin_option_names`) and keeps it as admin-text declarations of
DeVorbaWP (the option `devorba_admin_texts_imported`, added to those of the `wpml-config.xml` files
and kept across updates), so their imported translations are shown on the site. The dry run and the
report list them per option. To stop translating them, delete that option
(`wp option delete devorba_admin_texts_imported`); a new import writes it again from WPML's list.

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
| `--all-string-domains` | Also import the strings of plugins and themes that are not installed on this site. |
| `--yes` | Answer yes to the confirmations. |

The command runs the checks, asks you to confirm that you made a backup, then shows a progress bar
and the log, and prints the report at the end. Exit codes:

- `0`: the import is finished and the verification passed;
- `1`: failed or refused (a blocking check, a read error, a step that failed). The site is not
  marked as migrated;
- `2`: the import is finished, but the verification found problems: read the report.

An interrupted import (a closed terminal, a crash) is resumed by running the same command again,
without `--reset`. Give `--compare-urls` again when you resume: the list is taken as long as the
verification has not started (later, the command refuses it: run it without `--compare-urls`). Nothing is duplicated: every write is an upsert and the position advances only
after a batch succeeds. A lock keeps two batches from running at the same time (admin and CLI
included); it expires after five minutes without activity. To cancel an import in progress, use
the **Cancel the import** button on the admin screen. A cancelled import leaves the site not
migrated, unless it replaced an earlier migration, which is then put back. While a batch holds the lock (or for 5 minutes after a batch died, for example a killed
process), the cancel asks you to try again in a few minutes (the lock expires after 5 minutes).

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
- **ACF fields:** updated with their WPML mode, kept (fields that already had their own mode),
  local (`acf-json` or PHP) left on the compatibility fallback; the same counts as the dry run.
- **Strings:** imported strings and translations, and the ones skipped: `wordpress` (WPML's
  `WordPress` context; its slug translations are imported with the settings), `acf_field_group`
  (ACF field group labels), `gutenberg` and `package` (string packages), `inactive_language`,
  `invalid` (no domain, name or language), `too_long` (domain, context or name over 190
  characters), `missing_domain` (the text domain matches no installed plugin or theme). The
  skipped domains follow, one per line with their count (see
  [Strings of missing plugins and themes](#strings-of-missing-plugins-and-themes)).
- **Hidden languages:** the languages that stay hidden, when WPML hid some.
- **Settings set as WPML behaved:** content that is not translated is redirected; the ACF options
  fallback is off and ACF options pages read every language's own values (with ACFML); the site language that was set, and whether its WordPress language
  pack is installed.
- **Language switchers:** the menus that got a switcher item, the WPML switcher items kept in
  menus, and the places to redo by hand.
- **SEO plugins:** the warning of [SEO plugins](#seo-plugins), when one is active.
- **Links (expected / imported)** per element type and language. Expected means WPML's rows
  minus the skipped ones; any difference is marked `mismatch` and fails the verification.
  Imported means the rows of the groups the import wrote: posts and terms created on the site
  while the import ran (by an editor) are not counted, and are listed as extra links (informative).
- **Strings (expected / imported)** and **Translated slugs (WPML / imported)**. Imported strings
  are those the import wrote; strings that themes and plugins registered while it ran (they do on
  every request) are listed as extra strings (informative, they do not fail the verification).
- **URLs answering 200:** up to 50 random published items per language (posts, pages, terms)
  are requested on this site. Each must answer 200 itself; a canonical URL that redirects is
  listed with its code. A URL that sends visitors with a temporary redirect (302, 303, 307) to a
  page of the same language that answers 200, as course and membership plugins do, is counted
  apart and is not a problem, unless they all lead to one page and no other page answers 200 (a
  "coming soon" or login page: nothing was checked). A language that has published items but yields no URL to check is marked
  `nothing was checked`, and fails the verification. A hidden language is not requested (its
  visitors are redirected to the default language): its line says `hidden language, not
  requested`.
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
  - **The same error as before the migration:** URLs that answer the error their line of the list
    says they answered under WPML (404 and 410 count as one). They do not fail the verification.
    The list holds the statuses when it was captured with `--status`; you can also add one by hand,
    after a space at the end of the line;
  - **Redirects to the default language (untranslated):** URLs of another language that now
    redirect to the default language, because their content is not translated into it (for
    example `/ru/` when the front page has no Russian translation). Listed apart, with their
    target; they do not fail the verification. WPML may have answered some of them with a page
    (an untranslated category archive under `/en/` showing default-language posts): a list from
    `capture-urls` says it only with `--status`. When a line of the list ends with the status the site answered
    under WPML (`https://www.example.com/ru/ 301`, as in a crawler's export), the URLs WPML
    redirected too are marked "(as with WPML)", and when all of them were, the heading reads
    "Redirect to the default language (not translated, as with WPML)";
  - **Redirected on this site:** URLs that still work through a redirect on the same host (at
    most 3 hops), with their final URL. Informative, they do not fail the verification;
  - **Skipped, their language is hidden:** URLs under the prefix of a hidden language (for
    example `/ru/...`) are not requested, since visitors are redirected. Listed, they do not fail
    the verification;
  - **In the sitemap now but not in the list:** new URLs. Informative.
- **Log:** the last operations (and the warning about a URL list without a `# home:` line, when
  there was one).

The verification passes when the link and string counts match, no database query failed, every
language with published items has a sample and every sampled URL answers 200 (or is
redirected as described above), and the URL list
(when given) was compared in full, with no URL missing or answering with another code (unless it answered the same error under WPML). Hidden
languages are left out of both checks.

**Then test the site as a logged-in user.** The verification requests pages as an anonymous
visitor: a page behind a login (courses, quizzes, an account, a checkout) answers it with a
redirect, so an error that only logged-in users meet is not seen. Log in with an ordinary user
account and open each kind of such page, in every language.

### Hidden languages

WPML can keep a language active but hidden (WPML → Languages, "Hidden languages"). DeVorbaWP
does the same, and the import keeps the WPML setting:

- a visitor asking for a hidden-language URL is sent (302) to the default-language translation of
  that page, else to the default-language archive, else to the default-language home;
- the language is left out of the switcher for visitors, and out of the hreflang links and the
  WordPress sitemap (`/wp-sitemap.xml`) for everyone;
- logged-in users who can edit posts still open its pages, with `noindex, nofollow` and a label
  in the admin bar, to prepare the language before showing it. The `noindex, nofollow` is in the
  robots meta, in an `X-Robots-Tag` HTTP header, and in the robots filters of All in One SEO,
  Yoast SEO and Rank Math: an SEO plugin that replaces the robots meta (All in One SEO removes
  WordPress's `wp_robots` filters) does not drop it.

Change it on the language's row in **DeVorbaWP → Settings → Languages** ("Hidden from visitors"),
or with `wp devorba language hide <code>` and `wp devorba language show <code>`
(`wp devorba language list` lists the active languages and which are hidden).

Limits:

- a page cache filled before the language was hidden keeps serving its pages: purge it after you
  hide a language;
- REST and AJAX requests are not blocked: the content stays readable there;
- the sitemaps of All in One SEO and SEOPress may still list hidden-language URLs; those of WordPress,
  Yoast SEO and Rank Math leave them out;
- the redirect does not keep the query string of the URL.

### Content that is not translated

Under WPML, an address in another language whose content exists only in the default language
(`/ru/despre/` for a page that is only in Romanian) redirects to the default-language page, and the
home of a language whose static front page is not translated (`/ru/`) redirects to the main home.
DeVorbaWP does the same with **DeVorbaWP → Settings → Advanced → Content that is not translated**
set to **Redirect to the default language** (`untranslated: redirect`), which the import sets:

- a "not found" address under the prefix of another language is looked up in the default language
  (a page path, a post or custom post type, a category or term archive). When it is a published
  item, the visitor gets a 301 to its translation in the requested language when it has one under
  another slug (`/ru/despre/` → `/ru/o-nas/`), else to the item itself (`/despre/`). The query
  string is kept;
- `/ru/` answers 301 to the main home while the static front page has no published Russian
  translation (with the latest posts on the front page, `/ru/` is a real listing and stays);
- the posts page (Settings → Reading) is a page like the others: `/ru/news/` answers 301 to `/news/`
  while that page has no Russian translation. WPML answered 200 there, with a list of the Russian
  posts only, empty when there are none. If the site has posts in that language, translate the posts
  page, so that they have their list;
- hidden languages keep their own redirect (to visitors), and feeds, the REST API and the admin are
  never redirected. Normal pages cost nothing: the lookup runs only on a "not found" under a
  language prefix.

The other choice, **Show “Not found”** (`404`), is the default for new sites and the behaviour of
earlier versions. In both modes, the hreflang links and the language switcher of the home leave out a
language that has no translation of the static front page: `/ru/` is not announced as the Russian
home (the switcher skips the language with "skip missing", else links to its home, as for any page
that is not translated; the language being read is always listed, as the current item).

### Adjust IDs

WPML's **Adjust IDs for multilingual functionality** (`auto_adjust_ids`, on by default) lets theme
code that names a fixed post or term ID work in every language: on `/en/`,
`wp_get_recent_posts( array( 'category' => 1 ) )` lists the posts of the English translation of
category 1. The import carries the setting over as **DeVorbaWP → Settings → Advanced → Adjust
links to the current language** (`adjust_ids`), and the dry run and the report say whether it is on.
A site imported with an older DeVorbaWP (before the setting existed) gets WPML's value when the
plugin is updated, as long as WPML's settings are still in the database.

With it on, on the site (front-end pages and AJAX) an element of another language named by its ID
gives its translation in the language being read:

- links: `get_permalink()`, `get_term_link()`, and links in ACF `url`, `link`, `wysiwyg` and
  `textarea` values;
- query arguments of every query except the page's main one (`WP_Query`, `get_posts()`,
  `wp_get_recent_posts()`, `get_pages()`): term IDs in `cat`/`category`, `category__in`,
  `category__and`, `category__not_in`, `tag_id`, `tag__in`, `tag__and`, `tag__not_in` and in
  `tax_query` clauses by `term_id` or `term_taxonomy_id`; post IDs in `p`, `page_id`, `post__in`,
  `post__not_in`, `post_parent`, `post_parent__in`, `post_parent__not_in`;
- terms read by ID: `get_term()`, `get_category()`, `get_term_by( 'id' )`, and the terms of
  `get_the_terms()` (so `get_the_category()`, `get_the_tags()`, `the_terms()`) and `get_terms()`
  (with their `include`, `exclude`, `exclude_tree`, `child_of` and `parent` arguments);
- ACF `relationship`, `post_object`, `page_link` and `taxonomy` values.

An ID with no translation in that language stays as it is, and so does a post whose translation
visitors cannot see (a draft). What it does not cover, as with WPML: posts read directly by ID
(`get_post( 12 )`, `get_the_title( 12 )` show post 12 itself), slugs (`category_name`, a
`tax_query` by slug, which the WPML compatibility handles on its own), attachments, and the main query of the page
(the URL decides it). Unlike WPML, nothing is adjusted in the admin, the REST API, cron, WP-CLI or
XML-RPC (code that saves must get the IDs it was given), nor in a front-end ACF form
(`acf_form()`), whose values are saved back. Turn the setting off if a theme expects the IDs it
names in every language.

One difference from WPML's adjustment: `wp_get_post_terms()` and `wp_get_object_terms()` give the
post's stored terms. WordPress (and plugins) cache what they return per post, not per language
(`has_term()`, `in_category()`, the terms of a loop), so an adjusted result would reach the admin's
tag box and be saved onto the post. Use `get_the_terms()` (adjusted), or map an ID with
`apply_filters( 'wpml_object_id', $term_id, 'category', true )`. So terms of the wrong language
attached to a post (a data inconsistency WPML can leave behind) show as stored when a theme reads
them with `wp_get_post_terms()`: fix it in the theme with `get_the_terms()` or in the data (attach
the terms of the post's language).

A term of another language that has no translation in the language being read matches no post where
a query includes it: `wp_get_recent_posts( [ 'category' => 43 ] )` on `/en/`, with category 43 only in
Romanian, gives nothing, as with WPML (whose language filter leaves it no post). Exclusions (`-43`,
`category__not_in`, a `NOT IN` clause) keep the term. A page in the default language makes no query
more with the setting on than off; a page in another language a few more, for the translations it
shows.

### ACF options and ACFML

ACFML stores the values of an ACF options page per language (`options_en_*`); a language without
its own values shows the fields empty under WPML. DeVorbaWP's **Fill empty option fields from the
default language** (`acf_options_fallback`, on by default) shows the default language's value
instead. When the site used ACFML (the plugin is installed, an option of ACFML itself exists, or an
option value of another language is stored as a copy of a default-language field, with the same field
key; a field merely named like `en_title` does not count), the import turns that switch off, so the pages look as they did with WPML, and the dry run and the
report say so. Turn it on in **DeVorbaWP → Settings → Advanced** to show the default language's values
in the languages that have none.

Newer versions of ACFML (5.4, for example) do fill one kind of field: a text, text area or editor
field set to Translate that was never saved in a language shows the default language's value. When
the site's ACFML has this rule (its files are read at the import), the import keeps it
(`acf_options_fallback_text`, set by the import only), and the dry run and the report say so. A
field saved empty stays empty, and so do the other field types.

ACFML also stores and reads every option field per language whatever its translation preference:
a field set to Copy (`wpml_cf_preferences` 1, often in a theme's `acf-json` field group) is only
copied when the options page is saved, and each language then reads its own `options_{lang}_*`
values. DeVorbaWP otherwise shares Copy and Don't translate option fields across languages (every
language reads `options`). So on a site that used ACFML the import also turns on **ACF options
pages: every language has its own values (as ACFML)** (`acf_options_per_language`): every language
reads and saves its own values, in `get_field()`, `have_rows()` loops and the options page in the
admin, and a language without values shows the fields empty, as with WPML (for example, an English
contact email `help-en@example.org` that differs from the default language's `help@example.org`
stays English, and Russian, never saved under ACFML, stays empty). The field modes keep their
meaning for posts. Turn the setting off to share Copy fields again.

### Site language

WPML showed the login screen and the admin in the default language's locale even when the WordPress
site language (`WPLANG`) was empty. After the migration WordPress reads `WPLANG`, so with it empty
everything turned to English. When `WPLANG` is empty, the import sets it to the default language's
locale (`ro_RO`, say) and the report says so; a language already set is kept, and English is left
empty. When the WordPress language pack of that locale is not installed, the report says so too:
WordPress shows English until it is installed, and the next save of **Settings → General** (for any
reason) empties the site language again, since that screen lists only installed languages. Install
the pack (Dashboard → Updates, or `wp language core install ro_RO`). DeVorbaWP's own screens follow
the site language at once (their translations come with the plugin). Cancelling the import puts back
the site language that was there before.

### Strings WPML showed that earlier versions skipped

Three kinds of WPML strings are imported since 0.9.2; the report counts each on the "Strings" line:

- **ACF field group texts** (ACFML). WPML keeps the translated labels, instructions, placeholders,
  choices, button and layout labels of ACF field groups in "ACF Field Group" packages. They are
  imported under the domain `acf-field-group-{id}` (editable in **DeVorbaWP → Strings**) and shown
  translated on the site: `get_field_object()`, `acf_get_field()` and the label of a select value
  (a choice "Activ" shows "Active" in English). The admin, and the field group editor, keep the
  originals. A text changed in the field group since its translation shows the new original, as with
  WPML. Other packages (Gutenberg, page builders) are still not imported.
- **Texts of the context `WordPress`.** WPML keeps the gettext strings of the default text domain
  (`_e( 'Statut' )` in a theme, with no domain) in the context `WordPress`, next to the translated
  slugs. They are imported into the domain `default`, so the site shows their translation as before.
  The slugs (read by the import's settings step) and the taxonomy labels of that context stay out.
- **Translations that need an update.** When the original of a string changes, WPML marks its
  translations "needs update" and keeps showing them (a theme's footer text, say). They are imported
  as translated: check them in **DeVorbaWP → Strings** when the original changed.
- **Translations into the text's own language** (since 0.9.6) are not imported: WPML never shows them,
  but its tables may hold one (a Romanian text with a "Romanian" translation in English). The report
  counts them as `own_language`. Earlier versions imported them, and the site showed them instead of
  the original: on a site migrated before, empty such a translation in **DeVorbaWP → Strings**.

### Translations that are not shown

Theme and plugin texts often hold placeholders: in `%s complete`, the code puts a name in place of
`%s`. When a translation asks for more values than the original gives (`%s: %s complete`), or has an
invalid placeholder (a bare `%`), PHP 8 stops the page with an error (500). Since 0.9.3 DeVorbaWP
imports such a translation unchanged but does not show it: the page shows the original text.

- The dry run and the report list them (domain, original, language; at most 50, with the total).
- `wp devorba strings unsafe` lists them all, at any time; its exit code is 1 when there is any.
- Correct them in **DeVorbaWP → Strings**, filter **Not shown**: once the placeholders match the
  original, the translation is shown.
- The report also counts the translations that leave out a placeholder. They are shown and break
  nothing, but a name or a number may be missing (`wp devorba strings unsafe --fewer`).

A site migrated with an older version needs no new import: update the plugin, then run the command.

**Proofread the strings.** WPML may hold translations it did not display (made long ago, by a
machine, or for a text whose plugin was not registered with it). DeVorbaWP shows every complete
translation, so some texts of the site may change after the migration: look through
**DeVorbaWP → Strings**, filter **Translated**, for the theme and the plugins visitors see.

### Strings of missing plugins and themes

Over the years WPML collects the strings of plugins and themes that were removed long ago (an old
security plugin, a theme tried once). The import skips the strings whose text domain matches no
plugin or theme installed on the site (active or not, must-use plugins included): reason
`missing_domain`. The dry run and the report list each skipped domain with its count.

A domain used by the code of the active theme (and its parent theme) or of an active plugin
(network-active and must-use ones included) counts as installed, even when it matches no folder
or Text Domain header: themes often call `__( 'Text', 'my-theme_old' )` with a domain of their
own. The import looks for the domain literal passed to the WordPress translation functions
(`__()`, `_e()`, `_x()`, `_ex()`, `_n()`, `_nx()`, `_n_noop()`, `_nx_noop()`, `esc_html__()`,
`esc_html_e()`, `esc_html_x()`, `esc_attr__()`, `esc_attr_e()`, `esc_attr_x()`, `translate()`);
`vendor` and `node_modules` folders and PHP files over 1 MB are not read. A domain built at run
time (a variable or a constant) is not seen: check the list as below.

Only slug-like domains (lowercase letters, digits, `_` and `-`) can be skipped. Custom contexts of
the WPML string API, such as `Theme Options` or `Footer`, are always imported: code on the site may
still read them.

**Check the list.** The site's own code may use a slug-like domain that matches no installed
plugin or theme (for example the domain of a theme framework, or of code pasted in
`functions.php`). Its strings are skipped too. If a domain in the list is still used, run the
import again with all the strings, before you delete the WPML data (afterwards they are gone):

```
wp devorba import-wpml --reset --all-string-domains
```

`--reset` is needed once the site is migrated; it replaces the DeVorbaWP translation links and
strings with the WPML data again, so string translations edited in DeVorbaWP since the migration
are lost. `wp devorba cleanup-wpml` and the admin screen warn with the
number of skipped strings before they delete the WPML data.

### SEO plugins

**Yoast SEO and Rank Math** are supported (since 0.9.7): their sitemap at the root lists every language
that is not hidden, and their titles, descriptions and breadcrumb labels are translated in
**DeVorbaWP → Strings**.

All in One SEO and SEOPress have a WPML integration: under WPML, they may
have relied on it for the languages of the site (per-language sitemaps, titles and descriptions,
the language of their own data). Without WPML that integration stays off (DeVorbaWP does not
pretend to be WPML, see section 6), so their sitemap may list only part of the other languages'
addresses, it may still list the addresses of hidden languages (only the WordPress sitemap leaves
them out), and per-language settings of the SEO plugin may no longer apply. The checks before the
import and the report name the active ones (a warning, it does not block the import).

What you can do:

- after the import, compare their sitemap with the list from `capture-urls` and with the
  WordPress sitemap (`/wp-sitemap.xml`);
- to list every public language, turn off the SEO plugin's sitemap and submit the WordPress
  sitemap to search engines: DeVorbaWP fills it with every language that is not hidden;
- check the titles and descriptions of a few translated pages.

**hreflang links.** With Yoast SEO or Rank Math, the add-on WPML SEO moves the hreflang links from the
pages to the sitemap, and without WPML the sitemap has none. Since 0.9.6 the import turns on DeVorbaWP's
hreflang links, in the pages, in that case, and the report says so. On a site migrated with an earlier
version, check **Settings → Advanced**, "Tell search engines about translations (hreflang)".

With Yoast SEO, the canonical address, `og:url`, schema and breadcrumbs of a translated page are
those of the page itself, even when Yoast's own table stores another address: DeVorbaWP corrects
them when the page is shown (since 0.9.5), as the add-on WPML SEO did. Yoast's own lookups
by address (its `get_head` REST route) still read the table: to correct it too, run
`wp yoast index --reindex`.

### Cyrillic addresses

The import keeps every address as it is, Cyrillic ones included. New Russian content gets Latin letters
(`/ru/prodaja-doma/`; **Settings → Advanced**). To convert the addresses that exist, once the migration is
checked, make a backup and run:

```bash
wp devorba latin-slugs --dry-run
wp devorba latin-slugs
```

The old addresses redirect (301) to the new ones. Search engines take some weeks to replace them: do it
once. Empty the page cache after it.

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
on `$sitepress->...` calls. The common case is `if ( defined( 'ICL_SITEPRESS_VERSION' ) )` around a
language switcher or `icl_object_id()` calls: after the migration that block no longer runs, and it
has to be changed by hand to `defined( 'ICL_LANGUAGE_CODE' )`. The checks scan the PHP files of the active theme and its parent
(`vendor` and `node_modules` skipped) and list every place, with file and line, as a warning
(it does not block the import). Replace such tests with:

```php
if ( defined( 'ICL_LANGUAGE_CODE' ) ) { ... }
```

and replace calls on `$sitepress` with the public API, for example
`apply_filters( 'wpml_current_language', null )`.

Two more WPML behaviours that theme code relies on:

- **Menus asked by name.** `wp_nav_menu( array( 'menu' => 'Main menu' ) )` (by ID, slug, name or
  object) shows the menu's translation in the current language, as under WPML.
- **Term slugs of the default language.** Under WPML, theme code often asks for a term by its
  default-language slug (`new WP_Query( array( 'category_name' => 'stiri' ) )`, a `tax_query` by
  slug, `get_term_by( 'slug', ... )`, `get_terms( array( 'slug' => ... ) )`) and still gets the
  current language's term. On a migrated site, with the compatibility layer on, DeVorbaWP does the
  same: the slug is replaced by the slug of its translation in the current language. The main
  query of the page is left alone (`/en/category/stiri/` stays 404, so no duplicate URLs). It runs
  on migrated sites only (`devorba_migrated_at`); the `devorba/compat/term_slugs` filter turns it on
  or off elsewhere. The filter is read when the plugins load, before the theme: hook it from a
  plugin or an mu-plugin, not from the theme's `functions.php`:

  ```php
  add_filter( 'devorba/compat/term_slugs', '__return_true' );
  ```
- **Dates in a switched language.** A theme that prints part of a page in another language with
  `do_action( 'wpml_switch_language', 'en' )` (and back with the page language or `null`) gets
  dates (`get_the_date()`, `the_date()`, `date_i18n()`, `wp_date()`) and WordPress texts in that
  language, as under WPML: the switch changes the WordPress locale too, and switching back restores
  it. The language pack of that locale must be installed (Dashboard → Updates, or
  `wp language core install en_GB`), or WordPress prints English. Each switch to another locale
  reloads the loaded translation files (and, with translated ACF field group texts, ACF's loaded
  fields), as under WPML: switch once around a whole block rather than once per post of a long
  loop.
- **`wpml_permalink`.** `apply_filters( 'wpml_permalink', $url, 'en' )` with the URL of a post or
  term that has a published English translation gives that translation's URL, as under WPML,
  with what follows the element in the URL kept (`page/2/`, `feed/`, `comment-page-2/`); any
  other URL only gets the language prefix.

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
- WPML's switchers outside menus (widget areas, the footer, the post translations links, WPML
  language widgets, shortcodes in posts, WPML switcher blocks): the report lists them; place DeVorbaWP's switcher
  (`[devorba_switcher]`, the block or the function) there. The menu switchers are converted (see
  section 4).
- The settings of the add-ons (Media Translation, WooCommerce Multilingual, ACFML options other
  than the field preferences...).
- What SEO plugins received from WPML (see [SEO plugins](#seo-plugins)).
- The strings of plugins and themes that are not installed, unless you import with
  `--all-string-domains`.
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
- the term hierarchies WPML stored per language: options named `{taxonomy}_children_{language}`,
  `{taxonomy}_children_all` and `{taxonomy}_children_` (WordPress's own `{taxonomy}_children` stays);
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

When the last import skipped strings of missing plugins and themes, both entry points warn with
their number first: their translations go with the WPML data (see
[Strings of missing plugins and themes](#strings-of-missing-plugins-and-themes)).

Every deleted item is recorded (option `devorba_wpml_cleanup`), so a run that stops halfway
leaves a complete record; run it again to delete what is left.
