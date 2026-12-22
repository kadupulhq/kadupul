# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Old addresses of the graph, template and account pages, which now only forward."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
from harness import Session

# Old address, the realm its page needs and the page it leads to.
ADDRESSES = (
    ('/auth_profile.php', 20, '/app.php/account/profile'),
    ('/data_sources.php', 3, '/app.php/graphing/data-sources'),
    ('/data_templates.php', 11, '/app.php/templates/data-sources'),
    ('/graph_templates_items.php?action=item&id={graph_template}', 10, '/app.php/templates/graphs/{graph_template}/edit'),
    ('/graphs_new.php', 5, '/app.php/graphing/create'),
    ('/user_admin.php', 1, '/app.php/administration/users'),
    ('/user_domains.php', 1, '/app.php/administration/domains'),
    ('/user_group_admin.php', 1, '/app.php/administration/user-groups'),
)


def verify_old_addresses(harness, session, user_id, check):
    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        try:
            response = (client or session).opener.open(Request(harness.base + path, data=data, headers={'Origin': harness.base}))
        except HTTPError as error:
            response = error
        with response:
            return response.status, urlsplit(response.url).path

    def granted():
        return {int(realm) for realm in harness.sql(f'SELECT realm_id FROM user_auth_realm WHERE user_id={user_id}').split()}

    graph_template = harness.sql('SELECT MIN(id) FROM graph_templates').strip()
    before = granted()
    try:
        for address, realm, page in ADDRESSES:
            address, page = address.format(graph_template=graph_template), page.format(graph_template=graph_template)
            name = address.partition('?')[0]
            harness.sql(f'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},{realm})')
            check(fetch(address, client=Session(harness.base))[0] == 401, name + ' refuses an anonymous visitor')
            check(fetch(address) == (200, page), name + ' leads to the page that replaced it')
            check(fetch(name, {'action': 'actions', 'drp_action': '1', 'selected_items': 'a:1:{i:0;s:1:"1";}'})[0] == 409, name + ' refuses a form of the old page')
            harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id={realm}')
            check(fetch(address)[0] == 403, name + ' needs the realm of its page')
            if realm in before:
                harness.sql(f'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},{realm})')
    finally:
        for realm in before - granted():
            harness.sql(f'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},{realm})')
        for realm in granted() - before:
            harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id={realm}')
