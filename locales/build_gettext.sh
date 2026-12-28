#!/bin/sh
set -eu
# SPDX-FileCopyrightText: 2004-2025 The Cacti Group
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-2.0-or-later

# get script name
SCRIPT_NAME=`basename ${0}`

# locate the application base directory
if ! REALPATH_BIN=`command -v realpath`
then
	echo "ERROR: unable to locate realpath"
	echo
	echo "Linux: Confirm coreutils installed"
	echo "Mac: Brew install coreutils"
	echo
	exit 1
fi
BASE_PATH=`${REALPATH_BIN} ${0} | sed s#/locales/${SCRIPT_NAME}##`

# locate the gettext tools used for processing
case "$*" in
	""|--pinned) ;;
	*) echo "Usage: $0 [--pinned]" >&2; exit 1 ;;
esac

for TOOL in xgettext msgmerge msgattrib msgfmt msgcat
do
	if ! command -v "${TOOL}" > /dev/null
	then
		echo "ERROR: Unable to locate ${TOOL}"
		echo
		echo "Linux: Install GNU gettext"
		echo "Mac: Brew install GNU gettext"
		echo
		exit 1
	fi
	if [ "${1:-}" = --pinned ] && [ "$(LC_ALL=C "$TOOL" --version | head -n 1)" != "$TOOL (GNU gettext-tools) 1.0" ]; then
		echo "ERROR: --pinned requires GNU gettext 1.0 for $TOOL" >&2
		exit 1
	fi
done
XGETTEXT_BIN=`command -v xgettext`

# xgettext stamps the template with the time of the build and msgmerge copies
# that stamp into every catalog, so two branches that rebuild the catalogs
# always conflict on that one header line in all of them. The field is
# optional and nothing reads it, so the build leaves it out.
drop_creation_date() {
	stamp_tmp=`mktemp` || exit 1
	grep -v '^"POT-Creation-Date: ' "$1" > "$stamp_tmp" || { rm -f "$stamp_tmp"; exit 1; }
	cat "$stamp_tmp" > "$1" || { rm -f "$stamp_tmp"; exit 1; }
	rm -f "$stamp_tmp"
}

# Update main gettext POT file with application strings
# --add-location=file records "#: file.php" without line numbers, so a change
# that only moves lines leaves every catalog untouched.
echo "Updating Kadupul language gettext language file..."
cd "$BASE_PATH"
CONSOLE_POT_DIR=$(mktemp -d)
trap 'rm -rf "$CONSOLE_POT_DIR"' EXIT HUP INT TERM
if [ "${1:-}" = --pinned ]; then
	cp -R locales/po "$CONSOLE_POT_DIR/previous"
	set -- "$CONSOLE_POT_DIR/previous"
else
	set --
fi

${XGETTEXT_BIN} --from-code=UTF-8 --no-wrap --add-location=file --copyright-holder="The Cacti Group" --package-name="Kadupul" --package-version=`cat include/cacti_version` --msgid-bugs-address="https://github.com/kadupulhq/kadupul/issues" -F -k__gettext -k__ -k__n:1,2 -k__x:1c,2 -k__xn:1c,2,3 -k__esc -k__esc_n:1,2 -k__esc_x:1c,2 -k__esc_xn:1c,2,3 -k__date -o locales/po/cacti.pot `find . -maxdepth 2 -name \*.php` `find src -type f -name \*.php`


# Keep the migrated console identities in the shared gettext catalogue.
if [ -f templates/platform/console_home_body.html.twig ]; then
    if ! php tools/translations/extract-console.php > "$CONSOLE_POT_DIR/console.pot"; then
        echo "ERROR: Console Twig extraction failed; translation artifacts remain incomplete." >&2
        exit 1
    fi
    msgcat --no-wrap --add-location=file locales/po/cacti.pot "$CONSOLE_POT_DIR/console.pot" -o "$CONSOLE_POT_DIR/merged.pot" || exit 1
    cp "$CONSOLE_POT_DIR/merged.pot" locales/po/cacti.pot || exit 1
fi

drop_creation_date locales/po/cacti.pot

# Merge any changes to POT file into language files
echo "Merging updates to language files..."

for file in locales/po/*.po; do
	[ -f "$file" ] || continue
	echo "Updating $file from cacti.pot"
	msgmerge --backup off --no-wrap --add-location=file --no-fuzzy-matching --update -F "$file" locales/po/cacti.pot
done

for file in locales/po/*.po; do
  [ -f "$file" ] || continue
  ofile="${file##*/}"
  ofile="${ofile%.po}"
  echo "Converting $file to LC_MESSAGES/${ofile}.mo"
  msgattrib --no-obsolete --no-wrap --add-location=file "$file" -o "$file"
  drop_creation_date "$file"
  msgfmt --check-format "$file" -o "locales/LC_MESSAGES/${ofile}.mo"
done

if mise exec python@3.12.12 -- python locales/merge_historical_compatibility.py "$@"; then
	:
else
	status=$?
	echo "ERROR: historical compatibility merge failed; extracted catalog artifacts remain incomplete" >&2
	exit "$status"
fi

exit 0
