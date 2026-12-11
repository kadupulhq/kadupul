# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Legacy plugins.php links through the real forwarder and the Symfony Plugin Management routes."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request

from harness import Session


def verify_plugins(harness, session, user_id, check):
    base = '/app.php/plugins'

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def plugins():
        return harness.sql('SELECT directory, status FROM plugin_config ORDER BY directory')

    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 101)')
    before = plugins()

    status, _, _ = fetch('/plugins.php', client=Session(harness.base))
    check(status == 401, 'legacy plugins.php refuses an anonymous request')

    status, body, url = fetch('/plugins.php?header=false')
    check(status == 200 and urlsplit(url).path == base,
          f'legacy plugins.php forwards to Symfony Plugin Management (HTTP {status} at {url}: {body[:300]!r})')

    status, _, _ = fetch('/plugins.php?mode=enable&id=missing')
    check(status == 405, 'legacy plugins.php answers 405 to a plugin change that is not a POST')

    status, _, _ = fetch('/plugins.php', {'mode': 'enable', 'id': 'missing'})
    check(status == 409 and plugins() == before, 'legacy plugins.php POST changes nothing')
