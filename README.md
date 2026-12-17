# DeVorbaWP

In-house multilingual translation plugin for WordPress (WPML replacement), by RT.md.

## Requirements

- PHP 7.4 or newer
- WordPress 6.5 or newer (tested up to 7.2)
- No runtime dependencies (Composer is not used; npm only builds the admin app, see Development)

DeVorbaWP refuses to run while WPML is active; deactivate WPML first.

## Installation

1. Copy the `devorbawp` folder to `wp-content/plugins/` (or upload the zip in Plugins > Add New).
2. Activate **DeVorbaWP** in Plugins.
3. Open **DeVorbaWP → Settings → Languages** and choose the active languages and the default language.

The admin interface is available in English, Romanian (`ro_RO`) and Russian (`ru_RU`); it follows each user's WordPress language.

A release zip or a copy of a release already contains the built admin app (`build/`). From a git checkout, build it first: `npm ci && npm run build`, or `bash bin/build.sh` (Node 22). Without a build the DeVorbaWP screens show a notice that says so; the rest of the plugin works.

## Admin

The **DeVorbaWP** menu (WordPress 6.5 or newer) has these screens:

- **Overview** (administrators): translated content per language, untranslated strings, a to-do list, and, on a site migrated from WPML, the import status with a link to its report.
- **Strings** (editors and administrators): the strings of the theme, plugins, WordPress and site settings, grouped by source, with a translation panel. Administrators also have the tools: scan, `.po` import and export, delete. See [Strings screen](#strings-screen).
- **Settings** (administrators): one screen with the sections Languages (active languages, order, default, URL prefix, names), Content (translated post types and taxonomies, translated slugs), Fields (custom and ACF field modes), Synchronization, Language switcher (how to add it, its look with a live preview, and the switcher of themes made for WPML when the WPML compatibility is on) and Advanced (hreflang, content that is not translated, links, WPML compatibility, deleting translations, auto-registration of strings).
- **Import from WPML** (administrators): shown while there is WPML data to import or an import to finish; after a finished import it leaves the menu and is opened from the Overview.

The screens are a React app (`src/admin`, built with `@wordpress/scripts` into `build/admin`) using the WordPress components; they talk to the REST API under `devorba/v1` (cookie authentication with the REST nonce). Every route checks the capability: `manage_options` for settings, statistics, tools and the import; the strings capability for listing and translating strings.

**Who can translate strings.** The capability `devorba_translate_strings` goes to every role with `edit_others_posts` (editors and administrators) by default. Change it with the `devorba/strings_capability` filter, which returns the capability to require (an empty value allows nobody):

```php
add_filter( 'devorba/strings_capability', function () {
	return 'edit_posts'; // Authors too.
} );
```

A user who can only translate strings sees one item, **Strings**; every other route answers 403.

**WordPress translations of a language.** When an active language's WordPress translation (its locale, e.g. `ru_RU`) is not installed, Settings → Languages says so and offers a button that installs the WordPress, plugin and theme translations of that locale from WordPress.org (what `wp language core install` and `wp language plugin|theme install --all` do), then lists what was installed and what has no translation there (plugins and themes not published on WordPress.org: normal). Without them the pages of that language show the texts of WordPress, the theme and plugins in English (search titles, dates, Contact Form 7 messages). Needs the `install_languages` capability and file changes allowed.

## Language switcher

The switcher links each language to the translation of the page being read (or to the home page of a language without one). Put it on the site in any of these ways:

- **Block** — "Language switcher", in the editor, the Site Editor or Appearance → Widgets.
- **Shortcode** — `[devorba_switcher]`.
- **PHP** — `<?php echo devorba_language_switcher(); ?>` in a theme template. `devorba_get_switcher_items()` returns the data (code, names, URL, active, missing, flag) for your own markup.
- **Menu item** — Appearance → Menus has a "Language switcher" box that adds a custom link to `#devorba-switcher`. In a block theme, add a Custom Link with the address `#devorba-switcher` to the Navigation block (its menu inline or saved as a Navigation menu); in the dropdown layout it becomes a real submenu that opens the way the Navigation's submenus do (hover or click). On the site the item becomes the languages: one item per language (list), or the current language with the others as its submenu (dropdown).

**Settings → Language switcher → Appearance** sets the look of all of them (the stored keys, with their defaults):

| Setting | Key | Values (default first) |
| --- | --- | --- |
| Layout | `switcher_layout` | `list`, `dropdown` |
| Dropdown opens | `switcher_dropdown_open` | `click`, `hover` |
| Flags | `switcher_flags` | `1`, `0` |
| Language names | `switcher_names` | `native`, `current` (in the language of the page), `both`, `code` (short code: `Ro`, `En`; the link's accessible name starts with the visible code, then the native name (`Ro – Română`), and its tooltip is the native name; when two active languages share the first part, e.g. `pt` and `pt-br`, the region is kept: `Pt-BR`) |
| Show the current language | `switcher_current` | `1`, `0` |
| Hide languages without a translation | `switcher_skip_missing` | `0`, `1` |

A block (its sidebar) or a shortcode can set its own look; what it leaves out follows the settings. Shortcode attributes and PHP arguments: `style`, `open`, `flags`, `names`, `current`, `skip_missing`, e.g. `[devorba_switcher style="dropdown" flags="0"]` or `devorba_language_switcher( array( 'style' => 'dropdown' ) )`. The defaults are the look the switcher had before these settings, so blocks and shortcodes added earlier look the same.

**Dropdown opening.** With `click` (the default) the dropdown is a plain `<details>`: its button opens and closes it. With `hover` it also opens while the mouse is over it and closes shortly after the mouse leaves. It stays usable without a mouse: it opens when the keyboard focus enters it and closes when the focus leaves, Escape closes it, a tap on its button opens and closes it, and `aria-expanded` follows its state. Switchers added to the page later (AJAX, page builders, popups) are set up too. A small script, `assets/switcher-hover.js`, does this. It has no dependencies and loads only on pages that show a hover dropdown. This setting applies to the block, the shortcode and the PHP function. Menu items open the way the theme's menus do; in a block theme, as set in the Navigation block ("Open on click").

Notes on the menu item:

- Keep it without sub-items. In the list layout, items nested under it are left without a parent: WordPress prints them at the end of the menu (or drops them when the menu has a depth limit). In the dropdown layout they join the language submenu.
- It is replaced only where the menu is printed with `wp_nav_menu()` (classic menus) or by the Navigation block (block themes). Code that reads the items itself (`wp_get_nav_menu_items()`, the REST API, a headless front end) gets the raw `#devorba-switcher` link. Theme walkers that escape the item title show the language names without flags.
- The languages link to the translations of the page being read, so the menu's HTML differs on every page. Page caches that store each URL separately are fine. Do not cache the menu's HTML once for the whole site, e.g. with a menu or fragment cache plugin.

**Hidden languages.** A language can be active but hidden from visitors (as WPML's hidden languages): turn on **Hidden from visitors** on its row in Settings → Languages (not on the default language), or run `wp devorba language hide <code>` (`wp devorba language show <code>` shows it again; `wp devorba language list` lists the active languages and which are hidden). The REST settings route takes it as `hidden_languages`. A visitor asking for a hidden-language URL is sent (302) to the default-language translation of that page, else to the default-language archive, else to the default-language home. The language is left out of the switcher for visitors, and out of the hreflang links and the WordPress sitemap (`/wp-sitemap.xml`) for everyone. Logged-in users who can edit posts (`edit_posts`; change it with the `devorba/see_hidden_languages` filter) still open its pages, which then carry `noindex, nofollow` and a label in the admin bar ("Hidden language: visitors are sent to …"). The `noindex, nofollow` is sent in the robots meta (`wp_robots`), as an `X-Robots-Tag` HTTP header (kept even when an SEO plugin such as All in One SEO removes the `wp_robots` filters) and through the robots filters of All in One SEO, Yoast SEO and Rank Math. Nothing is registered while no language is hidden. Limits: a page cache filled before the language was hidden still serves its pages, so purge it after hiding a language; REST and AJAX requests are not blocked (the content stays readable there, as it is through the admin); the sitemaps of SEO plugins (Yoast SEO, Rank Math…) may still list hidden-language URLs, only the WordPress sitemap leaves them out; the redirect does not keep the query string.

**Menus asked by name.** On the front end, `wp_nav_menu( array( 'menu' => … ) )` with a menu ID, slug, name or object shows that menu's translation in the current language when there is one (as WPML does), and the menu itself otherwise. Menus shown by `theme_location` already followed the language.

On a site migrated from WPML, themes may print their own switcher with `do_action( 'wpml_add_language_selector' )`; its look is in the **WPML compatibility** part of the same section, shown while the WPML compatibility is on.

## What stage 1 includes

- Language-prefixed URLs (`/en/...`), translated post type and taxonomy slugs
- Translation groups for posts, pages, custom post types, terms, menus and media
- Per-language querying: lists, archives, search, front page and posts page
- Duplicating a post or term into another language, and synchronization of chosen fields from the original to its translations
- Custom field handling modes (ignore, copy, copy once, translate), with `wpml-config.xml` support
- Language switcher (function, shortcode `[devorba_switcher]`, block), `hreflang` links
- Admin: language column in lists, translations metabox, settings screen
- WPML API compatibility layer (optional, on by default)

### Developer tools

- `devorba_duplicate_post( int $post_id, string $lang )` duplicates a post into `$lang` as a draft translation and returns the new post id or a `WP_Error` (`devorba_exists`, `devorba_not_translatable`, `devorba_bad_lang`).
- `devorba_duplicate_term( int $term_id, string $taxonomy, string $lang )` duplicates a term into `$lang` as its translation: same name and description, slug `{slug}-{lang}`, parent mapped to its translation (duplicated too when missing), term meta copied. Returns the new term id or a `WP_Error` with the same codes.
- `wp devorba duplicate <post-id> --lang=<code> [--status=draft|pending|private|publish]` does the same as `devorba_duplicate_post()` from WP-CLI (default status: draft), e.g. for migrations and seed scripts.
- `wp devorba check-updates` checks for a DeVorbaWP update now, without the 6-hour cache (see [Updates](#updates)); run it before `wp plugin update devorbawp`.

## What stage 2 includes

Optional integrations, loaded only when the plugin they extend is active (ACF, SCF and Contact Form 7). Nothing changes, and nothing errors, when they are missing. ACF Pro and SCF behave the same, because both use the `acf_*` API.

### ACF / SCF custom fields

- **Field modes.** Every field has a "Translation" setting: Default, Don't translate, Copy, Copy once or Translate. "Default" inherits the mode of the parent field (a sub field of a repeater, group or flexible content follows its container). Precedence, highest first: a mode set for the meta key in the DeVorbaWP settings (`settings['fields']`) overrides the field setting; then the field's own setting (or its parent's); then, only while the WPML compatibility layer is on, the ACFML preference (`wpml_cf_preferences`) of an imported field, so sites migrated from ACFML keep their choices; then `wpml-config.xml` / `devorba-config.xml`; then Copy once.
- **Relational fields.** Post object, page link, relationship, taxonomy, link and similar fields are mapped to the translated post, term or URL when a translation is duplicated or synchronized. Values are not mapped when they are read. A Copy field with a relational value is mapped again each time the original changes (sync).
- **Options pages per language.** As in ACFML, an options page stores each language under `options_{lang}` (the default language keeps plain `options`), so existing ACFML values are read as they are. In the admin, a notice shows the language being edited and links to the other languages. Options pages with a custom post ID are left alone.
  - Top-level option fields whose mode is Copy or Don't translate (field setting, or the ACFML preference while the compatibility layer is on) are shared by all languages, with their sub fields (repeater rows, group and flexible content sub fields): every language reads them from `options`, and writes go to `options` whenever the read does, so a value is always read back where it was written. This covers saving another language's options page in the admin (only the fields that page submitted) and code that uses `'option'`/`'options'` (`update_field()`, `add_row()`, `update_row()`, `delete_row()`, `update_sub_field()`, including inside a `have_rows( …, 'option' )` loop). Because it is a write through `'option'`, `update_field( 'x', null, 'option' )` on another language clears a shared value for every language, while `delete_field( 'x', 'option' )` only removes that language's row. Code that reads options inside an `acf/save_post` hook never changes where a form saves. Inside an `acf/save_post` hook, `update_field( 'x', $value, 'option' )` on another language writes that language's own row even for a shared field, so it is not visible through `get_field( 'x', 'option' )`; write a shared value from such a hook with the explicit `'options'` ID. Explicit `options_{lang}` IDs, a front-end `acf_form()` (it shows and saves the language's own row) and `delete_field()` stay on `options_{lang}` and never change the shared value. Translate, Copy once and fields without a mode stay per language. The DeVorbaWP settings and the XML configuration do not apply to options pages.
  - **Fallback (on by default):** on the front end, a top-level field that has no value of its own in a language (never saved, empty, a repeater/flexible content without rows, or a group whose sub fields are all empty) shows the default language value. It is only read, never written: the options page of that language still shows the field empty, with a notice that says so. Repeaters and groups fall back as a whole, so `have_rows()` loops work; the row functions (`add_row()`, `update_row()`…) work on the language's own rows. The field setting "Options fallback → Leave empty in other languages" turns it off for a field, and Settings → Advanced → "Fill empty option fields from the default language" for the whole site (off on sites upgraded from 0.5.0 that already had per-language option values). (Before 0.5.1 the fallback was an opt-in setting.)
  - **Every language its own values (ACFML parity, 0.9.1):** Settings → Advanced → "ACF options pages: every language has its own values (as ACFML)" (`acf_options_per_language`, off by default) makes no option field shared: Copy and Don't translate fields are read from and saved to `options_{lang}` like the others, in `get_field()`/`the_field()`, `have_rows()`/`get_sub_field()` loops and the admin options page. That is what ACFML does (its Copy mode only copies a value when it is saved). The modes keep their meaning for posts. The fallback above still decides what a language without its own value shows. The WPML import turns it on when the site used ACFML. In a language that has no values yet, write a group or repeater with `update_field()` by its field key (`field_…`), not its name: ACF finds a field name through the language's own reference rows.
  - `get_fields( 'option' )` in a non-default language lists only the rows stored for that language.
- **Not covered yet.** ACF fields on terms are not mode-resolved or mapped, and relational values inside ACF blocks are not mapped.

### Contact Form 7

- Forms are translated like posts. The form template, mail templates and messages are in translate mode; the form hash is never copied, so each translation gets its own hash and the `_locale` of its language.
- When a form is duplicated, its messages that are still Contact Form 7's default text in the original's language become the default text in the translation's language (from Contact Form 7's translations in `wp-content/languages/plugins`, installed with its language pack). Messages you edited stay as they are, to be translated. Without the language pack the messages are copied unchanged.
- A shortcode or block that names a form (by hash, id or title) shows the translation in the visitor's language. A form without a published translation is shown as it is.
- There is no admin screen to create form translations yet: Contact Form 7 uses its own admin screens, which DeVorbaWP does not extend. Translations come from the WPML import or from `devorba_duplicate_post( $form_id, $lang )`. A translation UI is planned.

### LearnDash

LearnDash is not integrated. DeVorbaWP follows LearnDash's own configuration: course, lesson and topic structure IDs are not mapped between languages. Each translated course is its own course with its own structure, as on WPML.

## Stage 3 — String Translation

Translates texts that are not posts or terms: strings from themes and plugins, texts registered by code, and a few built-in WordPress texts.

### What is translated

- **Gettext strings** of themes and plugins (`__()`, `_e()`, `_x()`, `_n()` and the `esc_*` variants), once they are registered as strings. No `.mo` files are generated: translations live in the database and are applied through the gettext filters.
- **Registered strings**, added with `devorba_register_string()` or the WPML string functions (see below).
- **Admin texts** declared in `wpml-config.xml` (`<admin-texts>`), such as theme or plugin options.
- **Site title and tagline.**
- **Classic widget titles.**

Translations apply on the front end and on REST and AJAX requests that start from the front end. The admin interface is not translated by this feature.

The default language is a translation target too: a theme or plugin string written in English can be translated into the default language (for example Romanian) on the Strings screen, by PO import or from WP-CLI, and the translation replaces the original on default-language pages.

When code on the front end saves a translated option (for example `set_theme_mod()` on an `/en/` page), the declared texts that still hold the translation shown on that page are saved with their original text, so a translation never replaces the original.

### How strings get in

- **Scanner.** Scans the PHP files of the active theme (and its parent) or of one installed plugin for literal gettext calls and registers every text under its domain. Run it from the Strings screen, or with `wp devorba strings scan [--theme] [--plugin=<slug>] [--domain=<domain>] [--dry-run]`. Existing strings are never overwritten.
- **Registration on the front end is insert-only.** Strings registered by code while pages are viewed (`devorba_register_string()`, `icl_register_string()`, `wpml_register_single_string`) are added when they are new, but an existing string is never changed there; known strings are answered from memory, without a query. The original text of a registered string is updated only from the admin, WP-CLI or cron. Domains, contexts and names longer than 190 characters are not registered.
- **Site texts on install and upgrade.** The site title, the tagline, the declared admin texts and the widget titles are registered when the plugin is activated or upgraded, and admin texts declared by a newly activated theme or plugin are registered as soon as its configuration is read.
- **Auto-registration (optional).** In **Settings → Advanced** you can list text domains whose strings are registered while pages are viewed. Use it only for your own theme or plugin domains; it is off by default. Texts built at runtime are collected this way, while the scanner only sees literal strings.

### Strings screen

Open the **Strings** item of the DeVorbaWP admin menu. Choose a source (the theme, WordPress, a plugin, or Other for text domains that match nothing installed), filter by language and status (translated or untranslated), or search the originals and translations. Open a string to translate it into each active language (the default language comes last); **Next untranslated** (or Ctrl+Enter) saves and moves on. Administrators can also scan the theme or a plugin, import and export `.po` files and delete strings, from **Tools**.

**Admin-only strings.** A string the scanner finds only in admin code is marked **Admin only**: it is listed with that badge, left out of the untranslated numbers (sources, Overview) and hidden from the default list; the **Used in** filter shows the front-end strings (default), the admin-only ones, or both. Admin code means a file inside a folder named `admin` (any case) on its path, relative to the scanned theme or plugin: `admin/`, `inc/Admin/`, `includes/admin/`. Every occurrence counts, so a string also used in a template stays a front-end one. File names (`admin.php`) and `is_admin()` checks are not looked at: the path is the only reliable signal a static scan has, and texts of the admin outside such folders (field labels, menu locations) are common. For those, administrators use the row actions **Mark as admin only** and **Mark as shown on the site**; a mark is kept by later scans. Strings that were not scanned (registered at run time, imported) count as front end. On the update to 0.5.1 the registered strings are classified from the locations stored by earlier scans (at most a few per string); when a theme's or plugin's strings have none, the Strings screen asks for a rescan once. A rescan refines that classification (it sees every occurrence). The scanner skips `dist/` and `build/` only when they hold a copy of a plugin or theme (a file with a "Plugin Name:" or "Theme Name:" header in them or one level down); a block's `build/` is scanned.

**Strings translated by their own plugin or theme.** A string that the translation file of its own text domain translates for a language (a language pack in `wp-content/languages/plugins|themes`, or the plugin's `languages/`, `lang/` or main folder, the theme's `languages/` folder) counts as translated: it is left out of the untranslated numbers and of the Untranslated filter, and the translation panel shows the file's text as a hint. A translation saved in DeVorbaWP still replaces it. The files are read once per language and the result is cached until strings are added or removed, or plugins, themes or translations change; only singular texts are matched.

The scanner skips the folders `vendor`, `node_modules` and `.git`, and `dist`/`build` folders that hold a copy of the plugin or theme.

Editors can translate strings too: the capability `devorba_translate_strings` goes to every role with `edit_others_posts` by default (change it with the `devorba/strings_capability` filter, see [Admin](#admin)); settings and the tools (scan, PO import and export, delete) stay with administrators.

**Translations by users without `unfiltered_html`** (for example editors on a multisite, or roles given the strings capability through the filter) are filtered, because themes and plugins often print translated strings without escaping:

- a translation keeps only the HTML tags its original has (with the attribute rules of `wp_kses_post()`); other tags are removed;
- a translation may not add a double quote `"`, `<` or `>`, nor their entities (`&quot;`, `&lt;`, `&gt;`, `&#34;`, `&#x3c;`…), that the original does not have: it is refused (a PO import skips it and counts it). Apostrophes stay allowed.

This blocks breaking out of a double-quoted HTML attribute, but it is not escaping: themes and plugins must still escape translated strings where they print them in attributes (`esc_attr__()`), URLs (`esc_url()`) and JavaScript (`esc_js()`, `wp_json_encode()`), since single quotes stay allowed. Users with `unfiltered_html` (administrators on a single site) save translations exactly as typed.

### PO export and import

On the Strings screen (**Tools**), export the strings of a domain and language as a `.po` file, or import one (up to 2 MB). Entries with an empty translation or marked fuzzy are skipped; unknown entries are reported, or registered with the "also register strings that do not exist yet" option. Any active language can be chosen, the default one included. For users without the `unfiltered_html` capability, imported translations are filtered like manual edits (see above): entries that add quotes or angle brackets are skipped and counted, and only the original's tags are kept. The same is available from WP-CLI: `wp devorba strings export --domain=<domain> --lang=<lang> [--file=<file>]` and `wp devorba strings import <file> --domain=<domain> --lang=<lang> [--register-unknown]`. The CLI import requires an active language and a domain that already has strings, unless `--register-unknown` is given.

### WPML string API compatibility

While the compatibility layer is on, `icl_register_string()`, `icl_t()`, `icl_translate()`, `icl_add_string_translation()` and the `wpml_register_single_string` and `wpml_translate_single_string` hooks work on the same strings, so themes and plugins written for WPML keep working. As in WPML, `icl_t()` and `wpml_translate_single_string` answer in any request (admin, WP-CLI and cron included) when a language is given or current; only the gettext filters are limited to the front end.

### Limitations

- Plurals: only singular and plural forms are modelled, as in WPML. The singular and the plural text are two separate strings; further plural forms of languages such as Russian are not used.
- The translation maps are cached in the object cache under a version that changes on every write; with a persistent object cache, maps of older versions are no longer read and expire after a day.
- Gettext translations are applied for the current language only; strings of a domain are looked up by the original text (and context), so a changed original text becomes a new string.

## WooCommerce

Loaded when WooCommerce (8.9 or newer, order tables/HPOS or posts) is active **and** shop translation is turned on; with one active language it changes nothing. It works like WooCommerce Multilingual: each translation of a product is a WooCommerce product of its own, the fields that do not depend on the language are copied from the original, and the stock is shared.

### Turning shop translation on and off

Shop translation is a switch, off by default: not every site with WooCommerce wants its shop in several languages, and a shop in one language should cost nothing. It is under **DeVorbaWP → Settings → Integrations** ("Translate the WooCommerce shop"; the section shows only while WooCommerce is active), and in WP-CLI:

```
wp devorba integration woocommerce status
wp devorba integration woocommerce on
wp devorba integration woocommerce off --yes
```

- **Off:** nothing of the integration runs, as on a site without WooCommerce: no module, no WooCommerce config file, no background work, no extra query on the front end (the only cost is one query on admin screens, for administrators, to check whether the offer below was dismissed). The shop types (products, variations, product categories, tags and brands, the `pa_*` attributes) are not translatable and are not offered in Settings → Content; the shop is in one language.
- **The offer:** while the switch is off, administrators see a notice in the admin, "DeVorbaWP found WooCommerce. Turn on shop translation?", with **Turn on** and **Not now**. "Not now" hides it for good (the switch stays in the settings); so does turning the switch off.
- **Turned on** (from the settings, the notice, the CLI or an import): the products, categories and attributes made while it was off get the default language, and the work of an older site is queued (stock alignment, variations, reviews), in small batches on the next admin requests or WP-CLI, as when WooCommerce is activated. The shop routes (`/en/shop/`) work from the next request.
- **Turned off:** nothing is deleted. Translations and their links stay and come back when it is turned on again. Meanwhile the shop lists the products of every language together, and sales and edits are not synced between languages (a sale changes only the stock of the product sold; an edit to an original does not reach its translations). Turning it back on aligns each product's stock to the smallest of its translations (the old values kept in `_devorba_stock_before_align`, an admin notice listing the products changed and when; it replaces any earlier one) and resyncs the products from their originals, in the background. The settings (and the CLI, without `--yes`) ask for confirmation and say how many shop items are translated; in the settings, **Turn off** saves it right away.
- **WooCommerce inactive with the switch on:** the Integrations section is hidden (it shows only while WooCommerce is active). To turn the switch off then, use `wp devorba integration woocommerce off`.
- **Automatically on:** a site updated from 0.7.x or older that has at least one translated shop item (product, variation, category, tag, brand or attribute term) or a translated WooCommerce page (Shop, Cart, Checkout, My account) keeps its shop translated: the update turns the switch on, even if WooCommerce is inactive at that moment. A WPML import that brings translated products (WooCommerce Multilingual) turns it on too, as soon as the translations are imported. Otherwise the switch stays off and the offer is shown.

### What is translated and what is shared

- **Translatable:** products, product categories and tags, and the global attributes (`pa_*`, which follow Products in Settings → Content, under "WooCommerce"). Variations follow their product: a translated variable product gets one translated variation per original variation, linked to it.
- **Shared, never translated:** coupons, orders, shipping classes, product visibility and product types. A coupon limited to (or excluding) a product, a variation or a category applies the same way to their translations; the coupon itself is not changed.
- **Copied from the original on every save** (`includes/config/woocommerce/devorba-config.xml`, changeable per field on Settings → Fields): prices and sale dates, SKU and GTIN (the same on every translation of a group, still unique outside it), stock settings, dimensions and weight, tax, virtual/downloadable, featured, variation prices, and the upsells, cross-sells, grouped products and gallery, mapped to their translations. Translated: purchase note, button text, external URL, variation description, download names. The translated product is saved through WooCommerce, so its price lookup, filters and sorting follow.
- **Variations and attributes:** variations added, deleted or reordered on the original follow on the translations; global attribute terms map to their translations; local attribute values (e.g. `Large | Small`) are matched by position, so a translator can rename them (`Mare | Mic`) on the translation; default attributes are mapped. Attribute names are strings on the Strings screen.
- **Stock:** a product and its translations always hold the same stock. An order, a cancellation or a refund applies the same atomic change to every translation (two orders in two languages at the same time both count); a stock set in the admin or through REST is written to every translation. Stock status and total sales follow.
- **Reviews:** a product page lists the reviews of every language of the group, and the average rating and count are the group's.
- **Shop pages:** the Shop, Cart, Checkout, My account and Terms pages answer with their translation in the current language (the default-language page when there is none; the Overview lists the missing ones). The translated Shop page is the product archive of its language (`/en/shop/`, with paging and filters).
- **Cart and checkout:** the cart shows each item as the product or variation of the current language, or of the original when it has no translation in that language (lines that become the same product merge; prices are shared, so totals do not change). The Cart and Checkout blocks send the page language to the Store API (`X-DeVorba-Lang`); the classic cart, checkout and mini-cart (`wc-ajax`) use the language of the page too.
- **Orders:** an order keeps the language it was placed in (`_devorba_language`, shown as a flag in the order list and editable in the order screen; orders made in the admin or through REST get the default language). The thank-you page and the customer emails are in that language, also when they are sent later from the admin (completed order, note, invoice, refund); account emails use the user's language, admin emails the recipient's profile language or the default language.
- **Settings texts:** payment and shipping method titles, descriptions and instructions, email subjects, headings and texts, the store notice, the privacy and terms texts and the price suffix are translated on the Strings screen, source "WooCommerce → Settings".
- **Admin:** on a translated product, the copied fields (price, stock, SKU…, the product type and the Virtual / Downloadable boxes) are locked, greyed out, with a link to the original. `wp devorba duplicate` duplicates products with their variations. Settings → Advanced has **Resync products** (saves every original again, so its translations get the copied fields, the variations and the lookup rows).

### Limitations

- A cart keeps the language it was last shown in; an item added before its translation was published picks up the translation on the next language change, not at once.
- Emails in a language need that language's translations installed: WordPress's (WordPress switches only to installed languages) and WooCommerce's. Without them the email texts stay in the site language; the product names and the translated settings texts are still in the order language. Settings → Languages offers to install them.
- The admin "New order" email shows the shipping and payment method titles in the customer's language: they are saved on the order at checkout, as with WooCommerce Multilingual.
- Stock written straight to the database (bypassing WooCommerce) is not propagated, as with WooCommerce Multilingual.
- Prices are the same in every language (no multi-currency).
- The URL bases `product/`, `product-category/` and `product-tag/` are the same in every language; the Shop page has its translated slug.
- Reports and Analytics count each translation as a product of its own.
- Extensions (Subscriptions, Bookings, Product Add-Ons…) have no dedicated support; their fields can be given a mode on Settings → Fields.

## Development

- `bash bin/dev-setup.sh [plugins-folder]` creates a local WordPress in `.dev/wp` (MAMP MySQL socket by default; override with `DEVORBA_DB_HOST`, `DEVORBA_DB_USER` / `DEVORBA_DB_PASS`). The integration tests need Secure Custom Fields and Contact Form 7, copied (never downloaded) from a local `wp-content/plugins` folder that has both: pass it as the argument or set `DEVORBA_PLUGIN_SOURCE` (needed only on the first run).
- `bash bin/build.sh` (`npm ci && npm run build`, Node 22) builds the admin app from `src/` into `build/`, which is not committed; `bin/test.sh` and `bin/smoke.sh` run it when the build is missing. `npm test` runs the stylesheet lint (`npm run lint:style`) and the JavaScript unit tests.
- `bash bin/test.sh` runs the identifier check, the unit tests (`tests/run.php`) and the WordPress integration tests (`tests/wp/run.php`).
- `bash bin/smoke.sh` runs an HTTP smoke test. It builds a separate WordPress in `.dev/smoke` (database `devorba_smoke`, rebuilt on every run), serves it with PHP's built-in server on `127.0.0.1:8899` and checks language URLs, `hreflang`, translated slugs, the REST index, an ACF/SCF options page per language and a Contact Form 7 form in two languages, a registered gettext string and the site title in two languages, then a WPML import end to end: WPML tables and options seeded from `tests/fixtures/wpml` (no WPML code), `capture-urls`, `import-wpml` with the captured list, the pages, strings and switcher served from the imported data, and `cleanup-wpml` (SCF and CF7 are copied from `.dev/wp`). Run `bin/dev-setup.sh` first, and make sure nothing else listens on port 8899. It also sets up WordPress 6.5 on PHP 7.4 (the minimum versions) in `.dev/wp65` (database `devorba_wp65`, downloaded once; PHP 7.4 from MAMP, or `DEVORBA_PHP74`), activates the plugin there and compares `Slugs::truncate()` with core's `_truncate_post_slug()`.
- `npx playwright test` runs the end-to-end tests of the admin (`tests/e2e/`; `npx playwright install chromium` once). `bin/e2e-site.sh` rebuilds two sites for each run and Playwright serves them: the latest WordPress in `.dev/e2e` (database `devorba_e2e`, port 8898) and WordPress 6.5 on PHP 7.4 in `.dev/wp65` (port 8897). Every test runs on both; a test fails on any browser console error or warning and on any PHP notice. The test users get generated passwords, written to `.dev/e2e-<site>-users.json`. Both sites have WooCommerce with a small shop in ro, en and ru (`tests/e2e/setup.php`): the latest site copies it from `.dev/wp`, the WordPress 6.5 site uses WooCommerce 8.9 (the minimum) from a local folder, `DEVORBA_WC_WP65_SOURCE` (default `.dev/downloads/woocommerce-8.9.3/extracted/woocommerce`, an extracted official zip; never downloaded by the script). Without it the WordPress 6.5 site has no WooCommerce and `woo.spec.js` is skipped there. The shop emails are written to `wp-content/e2e-mail.log` instead of being sent, and no request leaves the machine.
- `bash bin/woo-perf.sh [<ref>]` measures the SQL queries and the median server time of the shop pages, the cart, the checkout and the admin order lists on the latest e2e site, for this checkout and, given a git ref (e.g. `v0.6.0`, checked out in `.dev/perf-<ref>`), for that version too, and prints the comparison table. It uses port 8898: not while Playwright runs.
- `bash bin/package.sh` (`npm ci && npm run build`) writes the release zip, `dist/devorbawp-<version>.zip`, with only what the plugin needs at run time (no `src/`, `node_modules/`, `tests/`, `bin/`, `tools/`, `.dev/` or internal docs).
- `bash bin/i18n.sh` regenerates `languages/devorba.pot` (PHP, the admin app in `src/`, and the texts of the bundled `@wordpress/dataviews` package, read from the freshly built `build/admin/dataviews.js`, where webpack moved them to the `devorba` domain), merges it into the `.po` files, compiles the `.mo` files and writes the JSON catalogs of the admin app (`languages/devorba-{locale}-{md5}.json`, one per locale for `build/admin/index.js`, which the lazily loaded chunks share). Needs WP-CLI and gettext.

PHP 7.4 syntax only. License: GPL-2.0-or-later.

## Updates

DeVorbaWP updates itself through WordPress's own update screens, from signed files on [devorba.rt.md](https://devorba.rt.md/), never from WordPress.org (the `Update URI: https://devorba.rt.md/` header). How it works (ported from BiscuitWP; see [devorba.rt.md/securitate](https://devorba.rt.md/securitate/)):

- The plugin downloads `manifest-stable.json` (or `manifest-beta.json`) and its detached Ed25519 signature (`.json.sig`), and uses the manifest only if the signature verifies with a public key built into the plugin (`includes/class-updater.php`). The manifest names the version, the zip on GitHub Releases (`https://github.com/rtdesignstudio/devorbawp/releases/download/vX.Y.Z/devorbawp.zip`), its sha256 and its signature with a second key.
- The zip is installed only if it is exactly that URL (`…/vX.Y.Z/…` of the manifest's version) and both its sha256 and its signature match, and only if its `devorbawp.php` declares that same version; otherwise it is refused and the installed plugin is left alone. A manifest older than the newest one seen is refused (anti-rollback), one is valid for at most 60 days, and its list of withdrawn (`revoked`) versions is never offered and shows a warning on sites that run one. Without the PHP sodium extension nothing is installed.
- No data about the site is sent: an anonymous user agent (`DeVorbaWP/<version>`), no query string. The manifest is cached for 6 hours (1 hour after a failure).
- **Check for updates** on the plugin's row (users who can update plugins) clears the cache, runs WordPress's update check at once and says whether the plugin is up to date, an update is available, or why it could not check. **View details** takes the version, requirements, date and changelog from a valid signed manifest that offers an update to this site, and the plugin's own data otherwise.
- **From WP-CLI:** `wp devorba check-updates` does the same as **Check for updates**: it clears the plugin's manifest cache, fetches the signed manifest again, files the result in WordPress's update data (`update_plugins`; the other plugins' entries are kept and api.wordpress.org is not asked) and prints `DeVorbaWP is up to date (version X)`, `DeVorbaWP X.Y.Z is available…` or why it could not check (exit code 1). `wp plugin update devorbawp` alone uses the cached manifest, so a version released in the last 6 hours may not show yet; run `wp devorba check-updates && wp plugin update devorbawp` to update at once.
- Uninstalling with `DEVORBA_REMOVE_DATA` keeps one option on purpose, `devorba_manifest_issued` (the anti-rollback counter), so a reinstalled plugin still refuses older manifests.

Constants (`wp-config.php`):

- `define( 'DEVORBA_UPDATE_CHANNEL', 'beta' );` also offers beta versions (default: stable).
- `define( 'DEVORBA_UPDATE_BASE', 'https://staging.example/' );` reads the manifests from another https host (staging). It changes nothing else: the manifests there must be signed with the same keys, and the zips must still come from the GitHub releases.

### Releasing (maintainers)

Keys: three Ed25519 key pairs, separate from BiscuitWP's. `bin/keygen.sh manifest` and `bin/keygen.sh signing` write the secret keys to `~/.config/devorba-release/{manifest,signing}.key` (chmod 600, never committed); `bin/keygen.sh rescue --out <offline path>` writes the rescue key, which stays offline. Each command prints the public key and the constant of `includes/class-updater.php` it goes into (`MANIFEST_PUBLIC_KEY`, `SIGN_PUBLIC_KEY`, `RESCUE_PUBLIC_KEY`). Until they are set, the plugin never looks for updates and `bin/release.sh` refuses to publish.

- `bin/release.sh X.Y.Z` (on `main`, clean tree, header, `DEVORBA_VERSION` and a dated README changelog entry for X.Y.Z): runs `bin/test.sh`, builds the zip with `bin/package.sh`, signs it, writes and signs `manifest-beta.json` with the last changelog entries as release notes, checks both with the keys built into the plugin, tags `vX.Y.Z`, creates a GitHub prerelease with `devorbawp.zip` and `devorbawp.zip.sig`, rebuilds the public pages (`bin/build-site.sh` → `release/site`, with the manifests) and commits the state in `release/`.
- `bin/release.sh --promote X.Y.Z` moves the current beta to `manifest-stable.json` (GitHub "latest"); `--revoke X.Y.Z` withdraws a version in both manifests; `--resign` signs both again with new dates (needed at least every 60 days).
- The script uploads nothing: it prints `scp -r release/site/. $DEVORBA_SERVER_HOST:~/domains/devorba.rt.md/public_html/` to run by hand (`DEVORBA_SERVER_HOST` must be set; `DEVORBA_SERVER_DIR` overrides the folder).
- `--dry-run` signs with test keys only (`DEVORBA_SIGNING_KEY`, `DEVORBA_MANIFEST_KEY`), writes to `dist/` (state in `dist/state`, pages in `dist/site`) and never calls git, gh or the server; `--skip-checks` (dry run only) skips the version check and the tests.

### Publishing the public repository (maintainers)

Development happens in a private repository; the public repository `rtdesignstudio/devorbawp` gets a cleaned export of each release as one new commit by `RT.md <noreply@rt.md>`, without the private history.

- `bash bin/publish-public.sh <target-dir> [--message "..."]` exports `HEAD` (the tree must be clean) into `<target-dir>`, a clone of the public repository kept only for publishing (or an empty folder, which gets `git init`). Its content is replaced by the export (everything but `.git` is deleted first), then committed with the message (default `DeVorbaWP X.Y.Z`).
- The export is an explicit allow-list (the plugin code, `src/`, `assets/`, `blocks/`, `languages/`, the tests and their tooling, the public `bin/` scripts, `site/`, `release/`, the user docs, `package.json` and `package-lock.json`, `README.md`, `LICENSE`, `.gitignore`) minus an exclude list (internal docs and notes, private scripts, the denylist).
- Before committing, it aborts with the list of matches if the export contains a term of the private denylist, a local path or a personal address, a key or `.env` file, a PHP syntax error, or lacks the plugin header and version.
- It never pushes: it prints the push command. Publish the release commit to the public repository before `bin/release.sh` creates the GitHub release there.

## Migrating from WPML

DeVorbaWP imports the data of an existing WPML site: languages and settings, translated slugs, the translation links of posts, pages, custom post types, terms, menus and Contact Form 7 forms, ACF field modes and the translated strings. URLs stay the same. WPML data is only read, never changed, until you choose to delete it in a separate step.

> **⚠️ Make a full backup (database and files) before importing.** Run the migration on a copy of the site (staging) first, not directly on the live site. If something goes wrong, the backup is the only safe way back.

Supported: WPML 4.4 or newer, languages in directories (`/en/...`), a single site (multisite is refused). The checks before the import refuse other WPML versions, URL formats and multisite installs. PHP 7.4+ and WordPress 6.5+ are required by the plugin header (WordPress does not activate the plugin on older versions); they are not import checks.

Deactivate WPML and its add-ons, activate DeVorbaWP, then:

```
wp devorba capture-urls --from=https://www.example.com --file=urls-before.txt
wp devorba import-wpml --compare-urls=urls-before.txt
```

The first command saves the URLs of the live site from its sitemap; the import then checks that each one still answers. The same import is available in the admin under **DeVorbaWP → Import from WPML**. After the migration, `wp devorba cleanup-wpml` (or the admin screen) deletes the WPML data; it cannot be undone, so wait until you are sure everything works (we recommend 30 days).

DeVorbaWP cannot be activated while WPML is active. To capture the URLs on a copy where WPML still runs, use the same capture without activating DeVorbaWP: `wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt [<site URL>]`. A capture that finds no URL (no sitemap, an empty one, or a broken sitemap plugin that answers its index for every sitemap) stops with a warning and exit code 1; then build the list from the database on that copy, with WPML's own permalinks: `wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt from-db` (every language home, also as `/{lang}/`, the published posts, the terms including empty ones, and the published posts of the public post types WPML does not translate; read-only).

What else the import carries over or tells you:

- **Hidden languages** of WPML stay hidden (see [Language switcher](#language-switcher)).
- **Content that is not translated** is redirected to the default language, as WPML does: the import sets Settings → Advanced → "Content that is not translated" to "Redirect to the default language" (`untranslated: redirect`). An address in another language whose content exists only in the default language answers 301 to that page (or to its translation, when it has one under another slug); the home of a language whose static front page is not translated answers 301 to the main home. New sites keep "Show “Not found”" (404). In both modes hreflang and the switcher leave out a language that has no translation of the static front page. The verification reports listed URLs that now redirect to the default language apart, as "not translated", never as failures.
- **ACF options with ACFML.** When the site used ACFML (the plugin installed, an option of ACFML itself, or option values of another language stored as copies of default-language fields, with the same field key), the import turns off "Fill empty option fields from the default language" (`acf_options_fallback`): as with WPML, a language without its own value shows the field empty. It also turns on "ACF options pages: every language has its own values (as ACFML)" (`acf_options_per_language`): ACFML stored and read option values per language whatever the field's Copy mode, so each language keeps showing its own `options_{lang}_*` values. The dry run and the report say so; turn the fallback on to show the default language's values.
- **Site language.** When the WordPress site language (`WPLANG`) is empty, the import sets it to the default language's locale, which WPML used on the login screen and in the admin. When that locale's WordPress language pack is not installed, the report says so: WordPress shows English until it is installed, and the next save of Settings → General empties the site language again (install the pack). Cancelling the import restores the previous site language.
- **Themes that test `defined( 'ICL_SITEPRESS_VERSION' )`** to decide whether to call WPML functions must be changed by hand to `defined( 'ICL_LANGUAGE_CODE' )`: DeVorbaWP defines `ICL_LANGUAGE_CODE` but intentionally not `ICL_SITEPRESS_VERSION`, because plugins use it to reach WPML's own classes.
- **The WPML switcher of a menu** (WPML → Languages → menu language switcher) becomes a DeVorbaWP switcher item in that menu and in its translations, first or last as WPML placed it; the first menu slot sets the look of the switcher. The switchers the import cannot convert (widget areas, the footer, the post translations links, WPML language widgets, shortcodes and WPML switcher blocks in posts, templates and navigation menus) are listed in the report to redo by hand. Cancelling the import removes the items it created.
- **Term slugs in theme code.** On a migrated site, with the WPML compatibility on, a query or `get_terms()`/`get_term_by()` that asks for a term by its default-language slug in another language gets the current language's term, as under WPML (`category_name`, `tag`, `tax_query` by slug…). The main query of the page is left alone (`/en/category/<default-language slug>/` stays 404: no duplicate URLs). The `devorba/compat/term_slugs` filter turns it on or off; it is read when the plugins load, so hook it from a plugin or an mu-plugin, not from the theme.
- **Strings of plugins and themes that are not installed** (often removed long ago, such as an old security plugin) are skipped and listed with their count in the dry run and the report. Only slug-like text domains can be skipped (custom contexts such as `Theme Options` are always kept). Check the list: a slug-like domain of the site's own code that matches no installed plugin or theme (a theme framework's domain, for example) is skipped too; run the import again with `--all-string-domains` (with `--reset` on a migrated site) before you delete the WPML data. The WPML cleanup warns with the count. A domain the code of the active theme or of an active plugin passes to the WordPress translation functions (`__( 'Text', 'domain' )`, `_e()`, `_x()`, `_n()`, `esc_html__()`…) counts as installed, even when it matches no folder or Text Domain header (themes often use such domains).
- **SEO plugins with a WPML integration** (Yoast SEO, Rank Math, All in One SEO, SEOPress) are named by a warning before and after the import: without WPML their sitemaps and per-language data may cover only part of the other languages, and their sitemaps may still list hidden-language URLs. Check their sitemaps after the import; to list every public language, use the WordPress sitemap.

Read the full guide before migrating a live site: [English](docs/migration-guide.md), [Română](docs/migration-guide.ro.md). It covers the checks, the report, themes that test for WPML internals, what is not migrated and how to go back to WPML.

## Changelog

### 0.9.1 (2026-12-16, fixes from a WPML migration pilot)

- **Content that is not translated** (WPML parity). A new setting, Settings → Advanced → "Content that is not translated" (`untranslated`): "Show “Not found”" (`404`, the default, the behaviour of earlier versions) or "Redirect to the default language" (`redirect`, set by the WPML import). In redirect mode, a 404 under the prefix of another language whose path is a published item of the default language (a page path, a post or custom post type, a term archive) answers 301 to its translation in the requested language when it has one under another slug, else to the item itself, with the query string; the home of a language whose static front page has no published translation answers 301 to the main home. Hidden languages, feeds, the REST API and the admin are never redirected, and normal requests make no extra query (the lookup runs only on a 404 under a language prefix). In both modes the hreflang links and the switcher of the home leave out a language without a translation of the static front page (the switcher treats it as any untranslated page: skipped with "skip missing", else linked to that language's home; the language being read is always listed). A page path includes the posts page (`page_for_posts`).
- **The import sets three settings as WPML behaved**, listed in the dry run ("Settings the import sets") and in the report: untranslated content is redirected; with ACFML (the plugin installed, an option of ACFML itself, or option values of another language stored as copies of default-language fields; a field merely named like `en_title` does not count) the ACF options fallback is turned off, so a language without its own value shows the field empty as with WPML, and ACF options pages read every language's own values (`acf_options_per_language`, new setting, off on other sites): ACFML stores and reads options per language whatever the field's Copy mode, so fields set to Copy no longer show the default language's values instead of their own `options_{lang}_*` values (an en contact email that differs from the default one is shown again, a language ACFML never saved stays empty); and an empty site language (`WPLANG`) becomes the default language's locale, so the login screen and the admin stay in that language (the report says when its language pack is not installed: until it is, the next save of Settings → General empties the site language again); a cancelled import puts the previous site language back.
- **The verification and untranslated content.** A listed URL of another language that now redirects to the default language is reported apart ("Redirects to the default language (untranslated)"), not as a plain redirect and never as a failure. It says "as with WPML" only when the list shows WPML redirected that URL too: a line of the list may end with the status the site answered under WPML (`https://www.example.com/en/category/news/ 301`); lists from `capture-urls` hold no status.
- **`capture-urls` with a broken sitemap.** A capture that finds no URL, or whose sitemaps all answer a sitemap index (a pilot's sitemap plugin answered its index for every sitemap), stops with a warning and exit code 1 instead of writing "0 URLs". `from-db` with the `capture-urls.php` script, on a copy where WPML runs, builds the list from the database with WPML's own permalinks: every language home (also as `/{lang}/`, which WPML may redirect: the verification expects that; a home with and without its trailing slash is listed once), the published posts of the viewable post types, the terms including empty ones (their archives answer too), and the published posts of the public post types WPML does not translate (a quiz plugin's, say) in the default language, read-only (`wp devorba capture-urls --from-db` only prints that command: WPML never runs next to DeVorbaWP).
- **ACF counts of the dry run.** The dry run counted the ACF names of WPML's custom field settings, the import the ACF field settings, so the two disagreed ("32 in the database" before, "0 updated, 81 local" after, for fields also defined in acf-json). The dry run now counts what the import does (fields updated with their WPML mode, fields that keep their own mode, local fields left on the compatibility fallback), with the same labels; the ACF names of WPML's settings are listed on their own line.
- **Screenshots tab.** The plugin's details window (Plugins → View details) has a Screenshots tab with the screenshots from the plugin's site; their images are loaded from devorba.rt.md when the window is opened (the only request the details window makes off the site).
- Migration guide: the untranslated content setting and the import default, ACF options with ACFML, the site language, `capture-urls` from the database, and themes that test `ICL_SITEPRESS_VERSION`.

### 0.9.0 (2026-12-16, WPML compatibility gaps found on a large site)

- **Hidden languages.** A language can stay active but hidden from visitors, as WPML's hidden languages: a switch on its row in Settings → Languages, `hidden_languages` in the REST settings, and `wp devorba language list|hide|show`. Visitors are sent (302) to the default language; the language is out of the switcher, hreflang and the WordPress sitemap; editors still see it, with `noindex` (also as an `X-Robots-Tag` header and through the robots filters of All in One SEO, Yoast SEO and Rank Math, so an SEO plugin that replaces the robots meta does not drop it) and an admin bar label. The WPML import keeps WPML's hidden languages, and its verification does not request their URLs (sample and URL list): the report says they were skipped because the language is hidden. Nothing runs while no language is hidden.
- **Menus asked by name show their translation.** `wp_nav_menu()` with `menu` (ID, slug, name or object) shows the menu's translation in the current language, as under WPML.
- **Term slugs in theme code (migrated sites).** With the WPML compatibility on, queries and `get_terms()`/`get_term_by()` that ask for a term by its default-language slug in another language get the current language's term, as under WPML; the main query is left alone. On migrated sites only, or with the `devorba/compat/term_slugs` filter (hook it from a plugin or an mu-plugin: it is read when the plugins load).
- **WPML menu switchers are converted.** The WPML language switcher slots of menus become DeVorbaWP switcher items in the menu and its translations; the other places WPML showed a switcher are listed in the report to redo by hand. A cancelled import removes the items it created. With the WPML compatibility on, on a migrated site the switcher's menu items keep WPML's menu switcher classes (`wpml-ls-item`, `wpml-ls-menu-item`, `wpml-ls-item-{code}`, `wpml-ls-current-language`, `wpml-ls-first-item`, `wpml-ls-last-item`), so theme CSS written for them keeps working; other sites' markup is unchanged.
- **Strings of missing plugins and themes are skipped.** WPML strings whose text domain matches no installed plugin or theme are not imported and are listed with their count in the dry run and the report (reason `missing_domain`); custom contexts of the WPML string API are always kept; a domain the active theme's or plugins' code passes to the WordPress translation functions counts as installed (themes often use a domain unlike their folder). `wp devorba import-wpml --all-string-domains` imports them all. `wp devorba cleanup-wpml` warns with the count before it deletes the WPML data.
- **SEO plugins.** A warning before and after the import names the active SEO plugins with a WPML integration (Yoast SEO, Rank Math, All in One SEO, SEOPress), whose sitemaps may lose part of the other languages without WPML (and may still list hidden-language URLs).
- **Capturing URLs while WPML is active.** DeVorbaWP cannot be activated next to WPML, so `wp devorba capture-urls` was not available on a copy that still runs WPML: `wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php <file> [<site URL>] [<most URLs>]` does the same without activating the plugin.
- **Compare lists without a `# home:` line.** When a list has no `# home:` line and none of its URLs is under this site's folder, the import warns before comparing (WP-CLI before its confirmation, and in the import log and report), instead of reporting every URL missing with no explanation.
- **Child categories in every language.** WordPress stores the parent → children map of each hierarchical taxonomy (`{taxonomy}_children`); its query was language-filtered, so the map held the parents of whichever language rebuilt it last, and in the other languages `get_categories( 'child_of' => … )` returned nothing and category archives (`category_name`, `cat`) lost the posts that are only in child categories. The map is now built from every language. The plugin update, the activation and the end of an import delete the stored maps of the translatable hierarchical taxonomies once; WordPress rebuilds them on demand.
- The cancel of an import whose batch holds the lock now says "try the cancel again in a few minutes (the lock expires after 5 minutes)".
- Migration guide: hidden languages, menus, the switcher conversion and the list to redo, term slugs, the SEO warning and `--all-string-domains`.

### 0.8.2 (2026-12-15, database collation and a stricter import verification, from the WPML migration pilot)

- **Translated pages answered 404 on sites whose tables use an older collation.** On an old install the WordPress tables can be in `utf8mb4_unicode_ci` while DeVorbaWP created its tables in the collation WordPress uses for new tables (`utf8mb4_unicode_520_ci`); MySQL cannot compare the two, so every language query failed (`Illegal mix of collations`) and found nothing. DeVorbaWP now creates its tables in the collation of `wp_posts`, and the update (schema 8) converts the translations table, the only one joined with WordPress tables, once (`ALTER TABLE … CONVERT TO`, only between collations of the same character set, under a lock, logged; by the first admin screen, any WP-CLI command or WP-Cron, which a front-end update schedules; a visitor's request converts it itself only when its language queries really fail). The table, not the queries, is aligned, so the joins keep using their indexes. The post, term and comment query caches are invalidated after the conversion; purge the page cache too. New command: `wp devorba collation [--fix]`.
- **Checks and notice.** The checks before a WPML import compare the collations: the dry run warns, the import converts the table after its confirmation, and it is blocked when the language joins still fail (for example when `wp_posts` and `wp_term_taxonomy` differ: the host must convert the WordPress tables). Administrators (super admins on multisite) see a notice with the database error while the joins fail, or when a conversion failed, with a button that converts the table.
- **The import verification no longer passes when it checked nothing.** It fails when a database query of the verification fails (the errors are in the report; errors of other code are reported without failing it), when a language has published items but its sample is empty, and when a URL list was given but not compared in full. A resumed `wp devorba import-wpml` now takes `--compare-urls` too (it was ignored before), as long as the verification has not started.
- **Compare list fixes from the pilot.** URLs with unencoded non-ASCII characters (Cyrillic, U+202F) were corrupted (`parse_url()` turned some bytes into `_`) and the database then refused the whole list, silently: they are now percent-encoded before parsing and compared in both forms. `capture-urls` writes the home of the captured site on the first line (`# home: <url>`), and the import maps that folder to this site's folder, so a site in a sub folder is checked on its copy, not on the original. A list or import state the database refuses to save stops the import with the error (the pilot's verification looped forever on a state it could not save); the sitemap phase runs at most 3 times.
- **Cancel.** While a batch holds the import lock (up to 5 minutes after a killed batch), the cancel answers "try again within 5 minutes" instead of an error, and a cancelled import leaves the site not migrated. A batch whose lock was taken over (it ran past 5 minutes) stops without saving its state.
- Migration guide: a troubleshooting section about the collation.

### 0.8.1 (2026-12-15, polish of the WooCommerce switch from the 0.8.0 pilot)

- **Turning shop translation off from Settings → Integrations:** the confirmation now has a title ("Turn off shop translation?"), and **Turn off** saves right away (the page reloads, as after "Save changes"); **Cancel** leaves everything as it was.
- **A message after each change:** after the switch is saved off or on in Settings, and after **Turn on** in the offer, the next screen says "Shop translation is off…" or "Shop translation is on…", once. It is a one-time flag of the user, no longer a `devorba_woo=on` URL parameter, so a reload or dismissing another notice there does not show it again.
- **Stock alignment notice:** it says when the alignment happened (date and time in the site's timezone). Each alignment replaces the notice with its own products, an alignment that changes nothing leaves none, and turning the switch off removes a notice not yet dismissed, so an old one can no longer look like a new alignment. `_devorba_stock_before_align` holds the stock from before the latest alignment (a second alignment, after the switch was off, replaces the backups of the first).

### 0.8.0 (2026-12-15, WooCommerce switch)

**Upgrade notice (sites with WooCommerce):** shop translation is now a switch, off by default (see [Turning shop translation on and off](#turning-shop-translation-on-and-off)). A site with translated shop items keeps it on after the update, so nothing changes for it; on any other site the integration stays off until an administrator turns it on.

- **WooCommerce switch:** Settings → Integrations → "Translate the WooCommerce shop", shown while WooCommerce is active. Off, the integration does not load at all (no module, no config, no background work, no front-end query) and the shop types are not translatable; turning it off deletes nothing and asks for confirmation when shop items are translated. While it is off, sales and edits are not synced between languages; turning it back on aligns the stock to the smallest of each group and resyncs the products. Turning it on queues the shop migration (default language of the shop items, attribute labels, and the stock, variation and review work of an older site), as activating WooCommerce does.
- **The offer:** while the switch is off, administrators see "DeVorbaWP found WooCommerce. Turn on shop translation?" with **Turn on** and **Not now** ("Not now" hides it for good).
- **Automatically on** for a site updated from 0.7.x or older with translated shop items or WooCommerce pages (also when WooCommerce is inactive during the update), and for a WPML import that brings translated products; cancelling that import turns it off again.
- **WP-CLI:** `wp devorba integration woocommerce on|off|status` (`off` asks for `--yes` when shop items are translated).

### 0.7.5 (2026-12-15, fix from the 0.7.4 pilot)

- The cart no longer loses an item added while the cart page is open in another language when the cart holds a product without a translation in that language (shown as the original product). A page that changes the stored session in any way (the shipping rates of its language, for example) now keeps the cart saved by another request meanwhile.

### 0.7.4 (2026-12-15, fix from the 0.7.3 pilot)

- The cart no longer loses an item added while the cart or checkout page is open in another language than the cart's (seen on the pilot when both requests overlapped). A page that only shows the cart saves its translated copy only if no other request changed the cart meanwhile; otherwise the cart saved by the other request is kept.

### 0.7.3 (2026-12-14, fixes from the 0.7.2 pilot)

- The cart no longer loses an item added while another request was reading it in another language (seen once on the pilot: a variation added from an admin page was missing from the /en/ cart, without a message). Showing the cart in the current language now changes it only in memory; the cart, its language and a customer's saved cart are written only when WooCommerce saves the cart itself (the cart and checkout pages, the Store API, an item added, removed or changed). Admin screens, the heartbeat and requests such as `/favicon.ico` no longer rewrite the cart, so their copy, saved at the end of the request, can no longer undo a change made meanwhile.
- The cart is mapped to the page language only when a page uses it (totals, the mini cart, the cart checks, an item added, a line removed or changed), once per request; product and category pages that do not show it run no extra queries. Admin screens, the heartbeat and 404 pages never map it.
- New `wp devorba check-updates`: checks for an update now, without the 6-hour manifest cache, so `wp plugin update devorbawp` sees a version released minutes ago.

### 0.7.2 (2026-12-14, fixes from the 0.7.1 pilot)

- The cart shows an item that has no translation in the current language as the original product or variation (it stayed in the language it was added in), in the classic cart and the Cart and Checkout blocks.
- On a translated product, the locked fields (the product type, Virtual / Downloadable, prices, stock…) look disabled, greyed out like WordPress's disabled fields; they are still saved from the original.
- The details window's "Last updated" is the exact release time, bundled in the release zip; without a known time it is left out instead of showing midnight of the release date.
- The WooCommerce limitations mention that the admin "New order" email shows the shipping and payment method titles in the customer's language.

### 0.7.1 (2026-12-14, fixes from the 0.7.0 update pilot)

**Upgrade notice (sites with WooCommerce updated from 0.6.x or 0.7.0):** the translated variable products that have no variations yet (0.6.x translations, duplicated without them) get them by themselves: the first admin requests (or WP-CLI) after the update resync those products in small batches, as Settings → Advanced → **Resync products** does. Nothing runs on front-end views.

- The upgrade from 0.6.x and the update from 0.7.0 create the missing variations of translated variable products without the **Resync products** button (it is busy meanwhile, so the two never run together).
- After a WPML import, the stock of the imported WooCommerce products is aligned to the smallest of each group, missing variations are created and reviews recounted, in the background (see the migration guide).
- The plugin's row on Plugins shows **View details** once (it was shown twice when an update was known).
- The details window's "Last updated" uses the release time, not midnight of its date.
- The details window's FAQ and description, and the migration guides, say WooCommerce is supported (they still said it was not).
- Tested up to WordPress 7.2.

### 0.7.0 (2026-12-14, WooCommerce)

**Upgrade notice (sites with WooCommerce and translations made with 0.6.x):** the database schema goes to version 6. After the update, the first admin requests (or WP-CLI) finish the upgrade in small batches: existing products, categories, tags, variations and attribute terms get the default language; the attribute names are registered as strings; variations made by hand on a translation are linked to the original variation with the same attributes; the stock of each product and its translations is set **once** to the smallest stock of the group (each translation sold from its own counter until now, and the smallest is the only value that never oversells), with the old values kept in the `_devorba_stock_before_align` meta and an admin notice listing the products changed; the review figures are recounted per group. The shared fields, SKUs, missing variations and price lookups of the translations are fixed at the next save of each original product, or all at once with Settings → Advanced → **Resync products**. Without WooCommerce nothing changes.

- **WooCommerce**, like WooCommerce Multilingual (see [WooCommerce](#woocommerce)): translated products, categories, tags and global attributes with their variations; shared fields copied from the original; SKU shared within a translation group; stock shared through atomic changes; reviews and ratings of the whole group; the shop pages, the cart (classic and blocks, Store API) and the checkout in the page language; orders that keep their language, with the thank-you page and the emails in it; coupons restricted to products or categories that apply to their translations; the WooCommerce settings texts on the Strings screen; admin guards, a resync tool and HPOS support.
- Sync no longer refreshes every translation after a change of a field that is never copied (stock, sales and rating counters, the editor lock), so an order does not resave the translations.
- A duplicated page keeps the template stored on the original, not the one a theme or plugin shows (WooCommerce's product catalog template of the Shop page made the translation impossible to save).

### 0.6.0 (2026-12-11, signed updates)

- **Updates from devorba.rt.md.** WordPress offers new DeVorbaWP versions on its update screens, from Ed25519-signed manifests on devorba.rt.md and zips on GitHub Releases, each zip checked (sha256 and signature) before it is installed; anti-rollback, 60-day expiry and withdrawn versions as in BiscuitWP. `DEVORBA_UPDATE_CHANNEL` (`beta`) and `DEVORBA_UPDATE_BASE` (staging). See [Updates](#updates).
- **Check for updates** on the plugin's row says at once whether DeVorbaWP is up to date, an update is available, or why the check could not be made.
- **View details** shows the version, requirements and changelog of the signed manifest when one is available.
- Release tools for maintainers: `bin/keygen.sh`, `bin/release.sh` (beta, promote, revoke, re-sign, dry run) and `bin/build-site.sh` (the pages of devorba.rt.md).

### 0.5.2 (2026-12-11, Plugins screen row)

- The plugin's row on Plugins has a **Settings** link (administrators) and **View details**, which opens WordPress's plugin information window with a description, installation steps, FAQ and this changelog. The window is built from the plugin's own files (this README's changelog); nothing is fetched, and WordPress.org is never asked about the `devorbawp` slug.
- New plugin description and `Plugin URI` (https://devorba.rt.md/), translated in Romanian and Russian.

### 0.5.1 (2026-12-11, fixes from a real-site pilot)

**Upgrade notice:** on sites upgraded from 0.5.0 that already store ACF/SCF option values per language, the new options fallback stays off, so their pages do not change; a one-time notice on DeVorbaWP → Settings and the options pages explains it, and Settings → Advanced → "Fill empty option fields from the default language" turns it on. New installs, and sites without per-language option values, have it on; with it off, fields that had "Fall back to the default language" ticked in 0.5.0 still fall back. Sites imported from WPML get the fallback on (Settings → Advanced turns it off). Existing installs also keep their media setting.

- **Dates.** With Synchronization → Publish date on, a duplicated translation gets the original's date, and a translation whose date is still unset takes the original's date when it is first published (classic and block editor), so posts are ordered the same in every language. A date set by hand while publishing wins.
- **Slugs.** A translation's slug follows its translated title (`sanitize_title()`, unique per language; Cyrillic titles give percent-encoded slugs, as WordPress makes them) until it is published, and at its first publish. A published translation with its own slug, and a slug set by hand, are never replaced.
- **Media (new installs).** Translations share the same media item by default (`media_duplicate` is off); sites with settings saved before 0.5.1 keep their copies on, and the WPML import follows WPML Media's "duplicate media" setting. Settings → Synchronization explains both choices.
- **Terms.** A term created while it is assigned to a post (`wp_set_post_tags()`, `wp_set_object_terms()` by name, `tags_input`) gets the post's language, also from WP-CLI and cron. The Overview links missing terms to the term list filtered to what has no translation.
- **ACF/SCF options.** In another language, an options field without a value of its own shows the default language's value on the site (read only, never written); Settings → Advanced turns it off for the site, the field setting "Leave empty in other languages" for one field. The options page says so. See the upgrade notice above.
- **Contact Form 7.** A duplicated form gets Contact Form 7's default messages in its own language (from CF7's language pack); edited messages stay to be translated.
- **WordPress translations.** Settings → Languages offers to install the WordPress, plugin and theme translations of a language whose WordPress translation is missing, and reports what was installed and what WordPress.org has no translation for.
- **Menus.** Appearance → Menus lists the pages and posts of the admin language only, and explains how menus are translated.
- **Strings.** Strings their own plugin or theme translates (its translation file for the language) count as translated, with the file's text as a hint. The scanner skips `dist/` and `build/` folders that hold a copy of the plugin or theme. Strings found only in admin code are "admin only": left out of the untranslated numbers, with a "Used in" filter and row actions to mark strings either way (schema 5). A plugin's strings are listed under the plugin when its code uses a text domain other than its header's (domains found by scanning it, and the main file names of its folder).
- **Settings → Content** says what each switch does ("Translated" / "Not translated", or whether it agrees with the configuration file) and offers "Follow the configuration" only when that would change something.
- "Add a language" also finds languages by their name in the admin language ("Rusă").
- Developer tools: `wp devorba duplicate <post-id> --lang=<code> [--status=…]` and `devorba_duplicate_term()` (see [Developer tools](#developer-tools)).
- REST: routes check the capability before the parameters (an editor gets 403 from `POST /strings/scan` without `source`, not 400).

### 0.5.0 (2026-12-10, stage 4c, pilot fixes, new admin)

- New admin (see [Admin](#admin)): Overview, Strings and Settings screens built on the WordPress components and the `devorba/v1` REST API; editors can translate strings (`devorba/strings_capability`); flags from flag-icons for every known language. The old PHP Settings and Strings pages and their `admin-post.php` actions (`devorba_save_settings`, `devorba_strings_*`) are removed; the settings, strings and `.po` files work as before, from the new screens. The Import from WPML screen has the same steps in the new style.
- Requires WordPress 6.5 or newer.
- The lists of the new admin (DataViews: filters, view options, paging) are translated in Romanian and Russian too: the texts of the bundled `@wordpress/dataviews` package are moved to the `devorba` text domain at build time and are part of the plugin's catalog.
- Release zip: `bash bin/package.sh` builds the admin app and writes `dist/devorbawp-<version>.zip` with only the files the plugin needs at run time.

- `home_url()` with no path in a non-default (prefixed) language now returns that language's home **with a trailing slash** (`https://example.com/en/`), as WPML does; before it returned `/en`, which redirects. In the default language without a prefix, `home_url()` is unchanged (no slash added).
- New setting **Adjust links to the current language** (`adjust_ids`), imported from WPML's "Adjust IDs for multilingual functionality" (`auto_adjust_ids`), off on sites that never imported: on the site (not in the admin or REST), `get_permalink()`/`get_term_link()` of an element in another language give its published translation in the current language, and ACF `url`/`link` values and links inside `wysiwyg`/`textarea` values follow, as with WPML and ACFML. The switcher, hreflang, URL translation, core sitemaps and the import verification keep each element's own URL. Unlike WPML, nothing is adjusted in cron, WP-CLI or XML-RPC (code reacting to a save gets the element's own URL), and comments posted through `wp-comments-post.php` follow the commented post's language. Unlike ACFML, field values are converted only with this setting on and only on front-end pages (ACFML converts `url`/`link` values always, in the admin too, and converts `wysiwyg` but not `textarea`).
- A menu with no translation in the current language (one menu shared by every language) is translated item by item on the front end, as WPML does: links to translatable posts point at the translation (its ID, title and permalink; a custom label is replaced), and are dropped when there is no translation or the visitor cannot read it. Custom links and term links are unchanged; menus that have a translation still switch whole. In a non-default language, items pointing at posts with no language record (untagged, so default-language) are dropped too, and the children of a dropped item move up a level, as in WPML. Turn it off with the `devorba/translate_menu_items` filter.
- The WPML-compatible switcher follows the imported slot options (vertical list, current language hidden, native/translated names, flags) and WPML's language names; front-end comment queries and hreflang/switcher links on date, author and post type archives follow WPML's per-language rules; no hreflang on paged listings.
