# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Template export and import through the installed application, real forms and MariaDB."""
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
from urllib.error import HTTPError
from device_edit_scenarios import Inputs
from harness import Session

PROBE = 'template-exchange-probe'
EXPORT = '/app.php/templates/export'
# Each legacy page, the realm it required and the page that replaced it.
PAGES = (
    ('/templates_export.php', 16, EXPORT),
    ('/templates_import.php', 17, '/app.php/templates/import'),
    ('/package_import.php', 17, '/app.php/templates/packages'),
)


def verify_template_exchange(harness, session, user_id, check):
    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def templates():
        return harness.sql('SELECT COUNT(*) FROM host_template').strip()

    def grant():
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 8), ({user_id}, 16), ({user_id}, 17)')

    harness.sql(f"DELETE FROM host_template WHERE name = '{PROBE}'")
    harness.sql(f"INSERT INTO host_template (hash, name, class) VALUES ('{'e' * 32}', '{PROBE}', '')")
    template = harness.sql(f"SELECT id FROM host_template WHERE name = '{PROBE}'").strip()
    grant()
    before = templates()
    try:
        anonymous = Session(harness.base)
        for legacy, _, page in PAGES:
            check(fetch(legacy, client=anonymous)[0] == 401, 'Template exchange anonymous refusal: ' + legacy)
            check(fetch(legacy, {'action': 'save'}, client=anonymous)[0] == 401, 'Template exchange anonymous post refusal: ' + legacy)
            check(fetch(page, client=anonymous)[0] == 401, 'Template exchange anonymous refusal: ' + page)

            status, _, url = fetch(legacy + '?header=false')
            check(status == 200 and urlsplit(url).path == page, f'legacy {legacy[1:]} GET forwards to its Symfony page')
            check(fetch(legacy, {'action': 'save', 'save_component_import': '1'})[0] == 409 and templates() == before,
                  f'legacy {legacy[1:]} POST is refused without writing')

        status, _, url = fetch('/templates_export.php?export_type=data_query')
        check(status == 200 and urlsplit(url).query == 'export_type=data_query', 'legacy export link keeps its template type')
        status, _, url = fetch('/templates_export.php?export_type=unlisted')
        check(status == 200 and urlsplit(url).query == '', 'legacy export link drops an unlisted template type')
        check(fetch(EXPORT + '?export_type=unlisted')[0] == 400, 'Template export rejects an unlisted template type')

        status, body, _ = fetch(EXPORT)
        parser = Inputs()
        parser.feed(body)
        check(status == 200 and 'template_export[_token]' in parser.fields and PROBE in body, 'Template export lists the stored device templates in a CSRF form')
        fields = {'template_export[_token]': parser.fields.get('template_export[_token]', ''), 'template_export[export_type]': 'host_template',
                  'template_export[export_item_id]': template, 'template_export[output_format]': '2'}
        check(fetch(parser.action, fields | {'template_export[_token]': 'forged'})[0] == 422, 'Template export with a forged token is refused')
        check(fetch(parser.action, fields, origin='https://attacker.invalid')[0] == 422, 'Template export from another origin is refused')
        check(fetch(parser.action, fields | {'template_export[export_item_id]': '0'})[0] == 422, 'Template export of an unlisted template is refused')
        status, body, _ = fetch(parser.action, fields)
        check(status == 200 and f'<name>{PROBE}</name>' in body and 'hash_02' in body and 'e' * 32 in body,
              'Template export returns the stored device template as XML')

        for legacy, realm, page in PAGES:
            harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id={realm}')
            check(fetch(legacy)[0] == 403 and fetch(page)[0] == 403 and fetch(legacy, {'action': 'save'})[0] == 403,
                  f'Template exchange realm {realm} revocation refuses {legacy[1:]} and its page')
            grant()
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=16')
        check(fetch(parser.action, fields)[0] == 403, 'Template export realm revocation refuses the export')
        grant()
        check(fetch(EXPORT)[0] == 200 and templates() == before, 'Template export works again once the realm is restored')
    finally:
        grant()
        harness.sql(f"DELETE FROM host_template WHERE name = '{PROBE}'")
