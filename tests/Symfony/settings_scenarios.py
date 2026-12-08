# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Legacy settings.php links through the real forwarder, Symfony route and settings worker."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request

from harness import Session


def verify_settings(harness, session, user_id, check):
    base = '/app.php/settings'
    marker = 'settings-http-stored-secret'

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def stored(name):
        return harness.sql(f"SELECT value FROM settings WHERE name='{name}'").rstrip('\n')

    prior = harness.sql("SELECT COUNT(*) FROM settings WHERE name='settings_smtp_password'").strip()
    prior_value = stored('settings_smtp_password')
    site = stored('settings_smtp_host')
    harness.sql(f"REPLACE INTO settings (name, value) VALUES ('settings_smtp_password', '{marker}')")
    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
    try:
        status, _, _ = fetch('/settings.php?tab=mail', client=Session(harness.base))
        check(status == 401, 'legacy settings.php refuses an anonymous request')

        status, body, url = fetch('/settings.php?tab=mail&header=false')
        check(status == 200 and urlsplit(url).path == base + '/mail',
              f'legacy settings.php forwards to the Symfony Mail tab (HTTP {status} at {url}: {body[:300]!r})')
        check('name="settings_smtp_password" value=""' in body and marker not in body,
              'Symfony settings page never sends a stored secret to the browser')

        status, _, url = fetch('/settings.php')
        check(status == 200 and urlsplit(url).path.startswith(base), 'legacy settings.php without a tab opens the Symfony settings page')

        status, _, _ = fetch('/settings.php', {'action': 'save', 'tab': 'mail', 'settings_smtp_host': 'legacy-post.invalid'})
        check(status == 409 and stored('settings_smtp_host') == site, 'legacy settings.php POST changes nothing')
    finally:
        if prior == '0':
            harness.sql("DELETE FROM settings WHERE name='settings_smtp_password'")
        else:
            harness.sql("REPLACE INTO settings (name, value) VALUES ('settings_smtp_password', '"
                        + prior_value.replace('\\', '\\\\').replace("'", "''") + "')")
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
