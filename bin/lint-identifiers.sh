#!/usr/bin/env bash
# Fails when WPML-style identifiers (wpml_, icl_, ICL_) appear outside includes/compat/wpml/,
# includes/config/ and includes/import/ (which reads the WPML format). Allowed exceptions: Plugin::wpml_active() in includes/class-plugin.php,
# and the WPML menu item type constant (SwitcherMenu::WPML_ITEM_TYPE) in includes/core/class-switcher-menu.php.
# The admin app sources (src/) are checked too; src/admin/settings/switcher* may name the WPML
# switcher classes (the preview of the legacy switcher templates).
set -uo pipefail
cd "$(dirname "$0")/.."
found="$(grep -rnE '\b(wpml_|icl_|ICL_)' includes --include='*.php' | grep -v 'includes/compat/wpml/\|includes/config/\|includes/import/' | grep -v 'includes/class-plugin.php:.*wpml_active' | grep -v "includes/core/class-switcher-menu.php:[0-9]*:	const WPML_ITEM_TYPE = 'wpml_ls_menu_item';\$" || true)"
if [ -d src ]; then
	found_src="$(grep -rnE '\b(wpml_|icl_|ICL_)' src --include='*.js' --include='*.jsx' --include='*.ts' --include='*.tsx' --include='*.scss' --include='*.css' | grep -v '^src/admin/settings/switcher' || true)"
	found="$(printf '%s\n%s' "$found" "$found_src" | sed '/^$/d')"
fi
if [ -n "$found" ]; then
	echo "Forbidden WPML-style identifiers found:" >&2
	echo "$found" >&2
	exit 1
fi
echo "Identifier check passed."
