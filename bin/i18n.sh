#!/usr/bin/env bash
# Translations: regenerate the .pot, merge it into each .po, compile the .mo and the JSON of the
# admin app.
#   languages/devorba.pot                <- wp i18n make-pot (English source texts: PHP and src/ JS),
#     merged with the texts of the bundled @wordpress/dataviews package (ruling P9), read from the
#     built chunk build/admin/dataviews.js, where webpack moved them to the devorba domain
#     (tools/babel-text-domain.js). Only what the bundle really ships is extracted.
#   languages/devorba-<locale>.po        <- msgmerge --update (created if missing)
#   languages/devorba-<locale>.mo        <- msgfmt --check
#   languages/devorba-<locale>-<md5>.json <- wp i18n make-json: the texts of the block editor script
#     of the switcher (blocks/switcher/editor.js, loaded as it is), and the texts of src/ for the script
#     handle devorba-admin, one file named after build/admin/index.js (md5 of that path, as
#     load_script_textdomain() looks it up). The lazily loaded chunks (fields-table,
#     strings-list, dataviews) use the same wp.i18n data of the devorba domain, so their texts are
#     in it too.
# Prints, per locale, how many texts are translated, fuzzy and untranslated. Needs WP-CLI and gettext.
set -euo pipefail
cd "$(dirname "$0")/.."
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

DOMAIN=devorba
POT="languages/${DOMAIN}.pot"
LOCALES="ro_RO ru_RU"

for tool in wp msgmerge msgattrib msgfmt; do
	command -v "$tool" >/dev/null || { echo "Missing $tool (WP-CLI / gettext)." >&2; exit 1; }
done

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

mkdir -p languages
# DataViews (ruling P9): its texts come from the fresh production build of the chunk.
npm run build --silent >/dev/null
CHUNK=build/admin/dataviews.js
# Every wp.i18n call left in the chunk must name the devorba domain, or its text stays English.
LEFT="$(grep -oE '\.(__|_x|_n|_nx)\)\(("([^"\\]|\\.)*"|[^()"])*\)' "$CHUNK" | grep -vE ',"'"$DOMAIN"'"\)$' || true)"
if [ -n "$LEFT" ]; then
	echo "Texts of $CHUNK outside the $DOMAIN domain (see webpack.config.js):" >&2
	echo "$LEFT" >&2
	exit 1
fi
wp i18n make-pot build/admin "$TMP/dataviews.pot" --domain="$DOMAIN" --include=dataviews.js --skip-php --skip-block-json --skip-theme-json --skip-audit >/dev/null
sed -i '' 's|^#: dataviews\.js|#: build/admin/dataviews.js|' "$TMP/dataviews.pot"
echo "DataViews texts: $(grep -c '^msgid "' "$TMP/dataviews.pot" | awk '{ print $1 - 1 }')"

# build/ is left out: the JS texts are read from src/ (the references name the source files).
wp i18n make-pot . "$POT" --domain="$DOMAIN" --merge="$TMP/dataviews.pot" --exclude=.dev,tests,docs,.superpowers,bin,tools,node_modules,build,vendor,'*.test.js',src/admin/test,'src/admin/*/testing.js'

plural_forms() {
	case "$1" in
		ru_*) echo 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);' ;;
		ro_*) echo 'nplurals=3; plural=(n==1 ? 0 : (n==0 || (n%100>0 && n%100<20)) ? 1 : 2);' ;;
		*) echo 'nplurals=2; plural=(n != 1);' ;;
	esac
}

for loc in $LOCALES; do
	po="languages/${DOMAIN}-${loc}.po"
	mo="languages/${DOMAIN}-${loc}.mo"
	if [ ! -f "$po" ]; then
		cat > "$po" <<HDR
msgid ""
msgstr ""
"Project-Id-Version: DeVorbaWP\n"
"PO-Revision-Date: $(date -u '+%Y-%m-%d %H:%M+0000')\n"
"Last-Translator: RT.md\n"
"Language-Team: ${loc}\n"
"Language: ${loc}\n"
"MIME-Version: 1.0\n"
"Content-Type: text/plain; charset=UTF-8\n"
"Content-Transfer-Encoding: 8bit\n"
"Plural-Forms: $(plural_forms "$loc")\n"
"X-Domain: ${DOMAIN}\n"
HDR
	fi
	msgmerge --quiet --update --backup=none "$po" "$POT"
	# Texts no longer in the code are dropped, not kept as obsolete entries.
	msgattrib --no-obsolete -o "$po" "$po"
	msgfmt --check -o "$mo" "$po"
	echo "${loc}: $(msgfmt --statistics -o /dev/null "$po" 2>&1)"
done

# JS catalogs: every source file of the admin app (and the DataViews chunk) maps to the bundle the
# page loads.
MAP="$TMP/map.json"
{
	printf '{"%s":"build/admin/index.js"' "$CHUNK"
	sep=','
	while IFS= read -r file; do
		printf '%s"%s":"build/admin/index.js"' "$sep" "$file"
		sep=','
	done < <(find src -name '*.js' ! -name '*.test.js' | sort)
	# The block editor script of the switcher is loaded as it is (blocks/switcher/editor.js).
	printf '%s"blocks/switcher/editor.js":"blocks/switcher/editor.js"' "$sep"
	printf '}'
} > "$MAP"
rm -f languages/"${DOMAIN}"-*.json
wp i18n make-json languages --no-purge --domain="$DOMAIN" --use-map="$MAP"
for loc in $LOCALES; do
	echo "${loc} JS: $(ls languages/"${DOMAIN}-${loc}"-*.json)"
done
