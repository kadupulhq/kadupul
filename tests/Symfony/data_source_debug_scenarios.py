# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Data Source Troubleshooter through the installed application, real forms and MariaDB."""
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
from urllib.error import HTTPError
from device_edit_scenarios import Inputs
from harness import Session

PREFIX = 'dsd-probe-'


def verify_data_source_debug(harness, session, user_id, check):
    base = '/app.php/graphing/data-source-debug'
    prefix = 'data_source_debug_action'

    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields, doseq=True).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def checks():
        return int(harness.sql(f'SELECT COUNT(*) FROM data_debug WHERE datasource IN ({",".join(map(str, sources))})').strip())

    def token():
        status, body, _ = fetch(base + '?' + urlencode({'rfilter': PREFIX}))
        parser = Inputs()
        parser.feed(body)
        check(status == 200 and prefix + '[_token]' in parser.fields, 'Troubleshooter list renders its CSRF token')
        return parser.fields[prefix + '[_token]']

    def post(operation, ids=(), csrf=None, origin=None):
        fields = {prefix + '[_token]': token() if csrf is None else csrf}
        if ids:
            fields[prefix + '[ids][]'] = [str(i) for i in ids]
        return fetch(f'{base}/actions/{operation}', fields, origin)

    reset(harness)
    harness.sql(f"INSERT INTO host (description, hostname) VALUES ('{PREFIX}core', '{PREFIX}core.example'); "
                f"INSERT INTO data_template (hash, name) VALUES ('{'0' * 31}9', '{PREFIX}Traffic')")
    host = int(harness.sql(f"SELECT id FROM host WHERE description = '{PREFIX}core'").strip())
    template = int(harness.sql(f"SELECT id FROM data_template WHERE name = '{PREFIX}Traffic'").strip())
    sources = []
    for label in ('<b>in</b>', 'out'):
        harness.sql(f'INSERT INTO data_local (data_template_id, host_id) VALUES ({template}, {host})')
        local = int(harness.sql('SELECT MAX(id) FROM data_local').strip())
        harness.sql('INSERT INTO data_template_data (local_data_id, data_template_id, name, name_cache, data_source_path) '
                    f"VALUES ({local}, {template}, '{PREFIX}{label}', '{PREFIX}{label}', '<path_rra>/probe_{local}.rrd')")
        sources.append(local)
    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
    try:
        anonymous = Session(harness.base)
        for path in (base, f'{base}/{sources[0]}', '/data_debug.php'):
            check(fetch(path, client=anonymous)[0] == 401, 'Troubleshooter anonymous refusal: ' + path)
        check(fetch(f'{base}/actions/run', {prefix + '[ids][]': str(sources[0])}, client=anonymous)[0] == 401 and checks() == 0,
              'Troubleshooter anonymous run refused')

        status, body, url = fetch('/data_debug.php?header=false')
        check(status == 200 and urlsplit(url).path == base, 'legacy data_debug.php GET forwards to the Symfony list')
        status, body, url = fetch(f'/data_debug.php?action=view&id={sources[0]}')
        check(status == 200 and urlsplit(url).path == f'{base}/{sources[0]}' and checks() == 0,
              'legacy view link opens the check page without starting a check')
        check(fetch('/data_debug.php', {'action': 'run_debug', 'id': str(sources[0])})[0] == 409 and checks() == 0,
              'legacy POST is refused without writing')

        status, body, _ = fetch(base + '?' + urlencode({'rfilter': PREFIX, 'debug': '0'}))
        check(status == 200 and '&lt;b&gt;in&lt;/b&gt;' in body and '<b>in</b>' not in body, 'Troubleshooter list escapes stored names')
        check(fetch(base + '?sort_column=dd.issue')[0] == 400, 'Troubleshooter rejects unknown sort columns')

        check(post('run', sources, csrf='forged')[0] == 422 and checks() == 0, 'Troubleshooter run with a forged token is refused')
        check(post('run', sources, origin='https://attacker.invalid')[0] == 422 and checks() == 0, 'Troubleshooter cross-origin run is refused')
        check(post('run', [sources[0], 999999999])[0] in (400, 422) and checks() == 0, 'Troubleshooter refuses a malformed selection')
        missing = int(harness.sql('SELECT COALESCE(MAX(id), 0) + 1000 FROM data_local').strip())
        check(post('run', [sources[0], missing])[0] == 403 and checks() == 0, 'Troubleshooter refuses a selection with a missing data source whole')

        status, body, url = post('run', sources)
        check(status == 200 and urlsplit(url).path == base and 'done=started' in url and checks() == 2, 'Troubleshooter run starts a check per data source')
        owner = harness.sql(f'SELECT DISTINCT `user` FROM data_debug WHERE datasource IN ({",".join(map(str, sources))})').strip()
        check(owner == str(user_id), 'Troubleshooter records the console account as the check owner')
        status, body, _ = fetch(f'{base}/{sources[0]}')
        check(status == 200 and '&lt;b&gt;in&lt;/b&gt;' in body, 'Troubleshooter check page renders the stored check')

        # The repair worker runs inside the audited write; this data source has no RRDfile, so it reports a failed repair.
        status, _, url = post('repair', [sources[0]])
        check(status == 200 and urlsplit(url).path == f'{base}/{sources[0]}' and 'done=repair' in url and checks() == 2,
              'Troubleshooter repair runs the worker and restarts the check')
        check(fetch('/bin/legacy-data-source-repair.php')[0] in (403, 404), 'the repair worker is not reachable over HTTP')
        # The worker takes exactly one positive integer; anything else fails without touching an RRDfile.
        for command in ('{"data_source": 0}', '{"data_source": "1"}', '{"data_source": 1, "extra": 1}'):
            result = harness.compose('exec', '-T', '-u', 'www-data', 'web', 'php', 'bin/legacy-data-source-repair.php', data=command, check=False)
            check(result['exit'] != 0 and '"status":"failed"' in result['stdout'] and '"repaired":false' in result['stdout'], 'the repair worker refuses a malformed command: ' + command)

        status, _, url = post('delete', [sources[1]])
        check(status == 200 and 'done=deleted' in url and checks() == 1, 'Troubleshooter delete removes only the selected check')

        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=15')
        check(fetch(base)[0] == 403 and fetch('/data_debug.php')[0] == 403, 'Troubleshooter Utilities realm revocation refuses reads')
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
        csrf = token()
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=15')
        check(post('purge', csrf=csrf)[0] == 403 and checks() == 1, 'Troubleshooter Utilities realm revocation refuses Purge')
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')

        status, _, url = post('purge')
        check(status == 200 and 'done=purged' in url and checks() == 0, 'Troubleshooter Purge removes the remaining check after POST and CSRF')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
        reset(harness)


def reset(harness):
    harness.sql(
        f"DELETE dd FROM data_debug dd INNER JOIN data_template_data dtd ON dtd.local_data_id = dd.datasource WHERE dtd.name LIKE '{PREFIX}%'; "
        f"DELETE FROM data_template_data WHERE name LIKE '{PREFIX}%'; "
        f"DELETE FROM data_local WHERE data_template_id IN (SELECT id FROM data_template WHERE name LIKE '{PREFIX}%'); "
        f"DELETE FROM host WHERE description LIKE '{PREFIX}%'; "
        f"DELETE FROM data_template WHERE name LIKE '{PREFIX}%'")
