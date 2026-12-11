#!/bin/sh
# SPDX-FileCopyrightText: 2004-2025 The Cacti Group
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-2.0-or-later

# get script name
SCRIPT_NAME=`basename ${0}`

# locate the application base directory
REALPATH_BIN=`which realpath 2>/dev/null`
if [ $? -gt 0 ]
then
	echo "ERROR: unable to locate realpath"
	echo
	echo "Linux: Confirm coreutils installed"
	echo "Mac: Brew install coreutils"
	echo
	exit 1
fi
BASE_PATH=`${REALPATH_BIN} ${0} | sed s#/locales/${SCRIPT_NAME}##`

# locate xgettext for processing
XGETTEXT_BIN=`which xgettext 2>/dev/null`
if [ $? -gt 0 ]
then
	echo "ERROR: Unable to locate xgettext"
	echo
	echo "Linux: Install GNU gettext"
	echo "Mac: Brew install GNU gettext"
	echo
	exit 1
fi

# update translation files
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

echo "Updating Cacti language gettext language files"

cd ${BASE_PATH}
${XGETTEXT_BIN} --from-code=UTF-8 --no-wrap --add-location=file --copyright-holder="The Cacti Group" --package-name="Kadupul" --package-version=`cat include/cacti_version` --msgid-bugs-address="https://github.com/kadupulhq/kadupul/issues" -F -k__gettext -k__ -k__n:1,2 -k__x:1c,2 -k__xn:1c,2,3 -k__esc -k__esc_n:1,2 -k__esc_x:1c,2 -k__esc_xn:1c,2,3 -k__date -o locales/po/cacti.pot `find . -maxdepth 2 -name \*.php` `find src -type f -name \*.php`


# Keep the migrated console identities in the shared gettext catalogue.
if [ -f templates/platform/console_home_body.html.twig ]; then
    CONSOLE_POT_DIR=`mktemp -d` || exit 1
    trap 'rm -rf "$CONSOLE_POT_DIR"' EXIT HUP INT TERM
    if ! php tools/translations/extract-console.php > "$CONSOLE_POT_DIR/console.pot"; then
        echo "ERROR: Console Twig extraction failed; translation artifacts remain incomplete." >&2
        exit 1
    fi
    msgcat --no-wrap --add-location=file locales/po/cacti.pot "$CONSOLE_POT_DIR/console.pot" -o "$CONSOLE_POT_DIR/merged.pot" || exit 1
    cp "$CONSOLE_POT_DIR/merged.pot" locales/po/cacti.pot || exit 1
fi

drop_creation_date locales/po/cacti.pot
