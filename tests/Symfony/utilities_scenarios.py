# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""System Utilities menu, legacy links and maintenance through real Symfony forms, workers and MariaDB."""
from html.parser import HTMLParser
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
from urllib.error import HTTPError
import json
from harness import Session


class MenuForms(HTMLParser):
    """The maintenance forms of the System Utilities menu: action and fields of each."""
    def __init__(self):
        super().__init__()
        self.forms = {}
        self.current = None

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == 'form' and attrs.get('method') == 'post':
            self.current = attrs.get('action', '')
            self.forms[self.current] = {}
        elif tag == 'input' and self.current is not None and 'name' in attrs:
            self.forms[self.current][attrs['name']] = attrs.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            self.current = None


def verify_utilities(harness, session, user_id, check):
    menu = '/app.php/utilities'
    maintenance = menu + '/maintenance/'

    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode('utf-8', errors='replace'), response.url

    def count(table, where='1=1'):
        return int(harness.sql(f'SELECT COUNT(*) FROM {table} WHERE {where}').strip())

    def forms(path='/utilities.php'):
        status, body, _ = fetch(path)
        parser = MenuForms()
        parser.feed(body)
        check(status == 200, 'System Utilities menu renders at ' + path)
        return parser.forms, body

    def form(operation):
        found = {urlsplit(action).path: fields for action, fields in forms()[0].items()}
        fields = found.get(menu + '/maintenance/' + operation) or found.get('/app.php/utilities/maintenance/' + operation)
        check(fields is not None and 'utility_maintenance[_token]' in fields, 'System Utilities menu carries the token form for ' + operation)
        return fields

    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
    harness.sql("REPLACE INTO settings (name, value) VALUES ('enable_snmp_agent', 'on')")
    harness.sql("DELETE FROM user_log WHERE username IN ('utilities-probe', 'utilities-orphan')")
    harness.sql(f"INSERT INTO user_log (username, user_id, time, result, ip) VALUES "
                f"('admin', {user_id}, '2001-01-01 00:00:01', 1, '192.0.2.1'), ('admin', {user_id}, '2001-01-01 00:00:02', 1, '192.0.2.1'), "
                f"('admin', {user_id}, '2001-01-01 00:00:03', 0, '192.0.2.1'), "
                f"('admin', {user_id}, '2001-01-01 00:00:05', 2, '192.0.2.1'), ('admin', {user_id}, '2001-01-01 00:00:06', 2, '192.0.2.1'), ('utilities-orphan', 999999, '2001-01-01 00:00:04', 1, '192.0.2.2')")
    harness.sql("INSERT INTO snmpagent_notifications_log (time, severity, manager_id, notification, mib, varbinds) VALUES (1, 1, 1, 'utilitiesProbe', 'PROBE-MIB', '')")
    harness.sql("REPLACE INTO data_source_stats_daily (local_data_id, rrd_name, average, peak) VALUES (900001, 'probe', 1, 2)")
    harness.sql("REPLACE INTO settings (name, value) VALUES ('md5dirsum_utilities_probe', 'x')")
    try:
        anonymous = Session(harness.base)
        for path in ('/utilities.php', menu, '/utilities.php?action=ajax_hosts', '/utilities.php?action=clear_user_log'):
            check(fetch(path, client=anonymous)[0] == 401, 'System Utilities anonymous refusal: ' + path)
        check(fetch(maintenance + 'user-log', {'utility_maintenance[_token]': 'csrf-token'}, client=anonymous)[0] == 401
              and count('user_log', "username='utilities-orphan'") == 1, 'System Utilities anonymous maintenance refused')

        found, body = forms()
        actions = sorted(urlsplit(action).path for action in found)
        check(all(path.startswith('/app.php/utilities/maintenance/') for path in actions) and len(actions) == 6,
              'System Utilities menu posts each maintenance action to its Symfony route: ' + repr(actions))
        check('Kadupul System Utilities' in body and 'cactiPostAction' not in body, 'System Utilities menu renders without the legacy post anchors')
        check(forms(menu)[0].keys() == found.keys(), 'System Utilities menu is the same at its Symfony route')

        for query, target in (('action=view_tech&tab=phpinfo', '/app.php/utilities/system/php'),
                              ('action=view_user_log', '/app.php/utilities/login-history'),
                              ('action=view_snmpagent_events', '/app.php/utilities/snmp-notifications'),
                              ('action=view_poller_cache&host_id=0', '/app.php/utilities/system/poller-cache')):
            status, _, url = fetch('/utilities.php?' + query)
            check(status == 200 and urlsplit(url).path == target, 'legacy System Utilities link opens its Symfony view: ' + query)
        status, body, _ = fetch('/utilities.php?action=ajax_hosts&term=')
        check(status == 200 and isinstance(json.loads(body), list), 'legacy device suggestions answer JSON')

        status, _, url = fetch('/utilities.php?action=clear_user_log')
        check(status == 200 and urlsplit(url).path == menu and count('user_log', "username='utilities-orphan'") == 1,
              'legacy GET maintenance link opens the menu without clearing')
        check(fetch('/utilities.php', {'action': 'clear_user_log'})[0] == 409 and count('user_log', "username='utilities-orphan'") == 1,
              'legacy POST maintenance is refused without clearing')
        fields = form('user-log')
        check(fetch(maintenance + 'user-log', {})[0] == 422 and count('user_log', "username='utilities-orphan'") == 1, 'System Utilities maintenance without a token is refused')
        check(fetch(maintenance + 'user-log', {'utility_maintenance[_token]': 'forged'})[0] == 422, 'System Utilities maintenance with a forged token is refused')
        check(fetch(maintenance + 'user-log', fields, origin='https://attacker.invalid')[0] == 422 and count('user_log', "username='utilities-orphan'") == 1,
              'System Utilities cross-origin maintenance is refused')

        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=15')
        check(fetch(menu)[0] == 403 and fetch('/utilities.php')[0] == 403 and fetch(maintenance + 'user-log', fields)[0] == 403
              and fetch('/utilities.php?action=ajax_hosts')[0] == 403 and count('user_log', "username='utilities-orphan'") == 1,
              'System Utilities realm revocation refuses the menu, links and maintenance')
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')

        newest_login = harness.sql(f'SELECT MAX(time) FROM user_log WHERE user_id={user_id} AND result=1').strip()
        status, _, url = fetch(maintenance + 'user-log', form('user-log'))
        check(status == 200 and urlsplit(url).path == '/app.php/utilities/login-history', 'System Utilities user log clear redirects to the login history')
        check(count('user_log', "username='utilities-orphan'") == 0
              and count('user_log', f"user_id={user_id} AND result=1") == 1
              and harness.sql(f'SELECT time FROM user_log WHERE user_id={user_id} AND result=1').strip() == newest_login
              and count('user_log', f"user_id={user_id} AND result=0") == 0
              and count('user_log', f"user_id={user_id} AND result=2") == 1,
              'System Utilities user log clear keeps only the latest login and token login per account, as before')

        status, _, url = fetch(maintenance + 'snmp-notifications', form('snmp-notifications'))
        check(status == 200 and urlsplit(url).path == '/app.php/utilities/snmp-notifications' and count('snmpagent_notifications_log') == 0,
              'System Utilities notification purge empties the log')

        status, body, url = fetch(maintenance + 'data-source-statistics', form('data-source-statistics'))
        check(status == 200 and urlsplit(url).path == menu and count('data_source_stats_daily') == 0 and 'Data Source Statistics Purged.' in body,
              'System Utilities statistics purge empties the tables and reports it once')
        check('Data Source Statistics Purged.' not in forms()[1], 'System Utilities purge message is consumed')

        status, _, url = fetch(maintenance + 'snmp-agent-cache', form('snmp-agent-cache'))
        check(status == 200 and urlsplit(url).path == '/app.php/utilities/snmp-objects' and count('snmpagent_cache') > 0,
              'System Utilities SNMP agent cache rebuild repopulates the cache')

        status, body, url = fetch(maintenance + 'resource-cache', form('resource-cache'))
        check(status == 200 and urlsplit(url).path == menu and count('settings', "name LIKE 'md5dirsum%'") == 0 and count('poller_resource_cache') == 0,
              'System Utilities resource cache rebuild clears the cache and its checksums')
        # The rebuild must restore the cache of every data source from data_local, not just answer.
        # A disabled device never has poller items, so the fixture devices are enabled for this check only.
        hosts_disabled = harness.sql("SELECT GROUP_CONCAT(id) FROM host WHERE disabled='on'").strip()
        harness.sql("UPDATE host SET disabled='' WHERE disabled='on'")
        # Earlier scenarios leave data sources whose device is gone. The rebuild refuses the whole run when it cannot
        # confirm a data source's device, so those rows carry the no-device value for this check and get theirs back.
        orphans = [row.split('\t') for row in harness.sql(
            'SELECT d.id, d.host_id FROM data_local d LEFT JOIN host h ON h.id = d.host_id '
            'WHERE d.host_id > 0 AND h.id IS NULL').strip().splitlines() if row.strip()]
        if orphans:
            harness.sql('UPDATE data_local SET host_id=0 WHERE id IN (' + ','.join(str(int(row[0])) for row in orphans) + ')')
        try:
            # Rebuild once so the expected cache is what the rebuild itself produces for this fixture; data sources
            # the rebuild skips (a query without an index, a disabled input) are then not expected back.
            cached = ("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS(':', local_data_id, rrd_name, action, arg1))), 0)) "
                      'FROM poller_item WHERE local_data_id IN (SELECT id FROM data_local)')
            status, _, _ = fetch(maintenance + 'poller-cache', form('poller-cache'))
            check(status == 200, 'System Utilities poller cache rebuild completes for the fixture')
            before = harness.sql(cached).strip()
            check(count('data_local') > 0 and not before.startswith('0:'), 'the poller cache fixture has data sources to rebuild')
            rebuild_fields = form('poller-cache')
            harness.sql('DELETE FROM poller_item WHERE local_data_id IN (SELECT id FROM data_local)')
            status, body, url = fetch(maintenance + 'poller-cache', rebuild_fields)
            after = harness.sql(cached).strip()
            if status != 200 or urlsplit(url).path != '/app.php/utilities/system/poller-cache' or after != before:
                # check() prints only its marker; say which part differed.
                print(f'poller cache rebuild: HTTP {status} at {url}, cache {after} (expected {before}): {body[:300]!r}', flush=True)
                # The runner logs the worker's failing phase and source line; nothing else says why it failed.
                logged = harness.compose('logs', '--tail', '2000', 'web')
                lines = [line for line in ((logged['stdout'] or '') + (logged['stderr'] or '')).splitlines() if 'worker failed' in line]
                print('poller cache rebuild web log: ' + ' | '.join(line[-300:] for line in lines[-6:]), flush=True)
                # The worker refuses when a data source's device cannot be confirmed; say which rows look that way.
                print('poller cache rebuild rows: ' + harness.sql(
                    "SELECT CONCAT_WS(' ', 'orphans', (SELECT COUNT(*) FROM data_local d LEFT JOIN host h ON h.id = d.host_id "
                    "WHERE d.host_id > 0 AND h.id IS NULL), 'deleted', (SELECT COUNT(*) FROM host WHERE deleted <> ''), "
                    "'pollers', (SELECT GROUP_CONCAT(DISTINCT poller_id) FROM host), 'hosts', (SELECT COUNT(*) FROM host), "
                    "'sources', (SELECT COUNT(*) FROM data_local), 'hostless', (SELECT COUNT(*) FROM data_local WHERE host_id = 0))").strip(), flush=True)
            check(status == 200 and urlsplit(url).path == '/app.php/utilities/system/poller-cache' and after == before,
                  'System Utilities poller cache rebuild restores every data source item and opens the cache view')
        finally:
            for local_data_id, host_id in orphans:
                harness.sql(f'UPDATE data_local SET host_id={int(host_id)} WHERE id={int(local_data_id)}')
            if hosts_disabled not in ('', 'NULL'):
                harness.sql(f"UPDATE host SET disabled='on' WHERE id IN ({hosts_disabled})")
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
        harness.sql("DELETE FROM user_log WHERE username IN ('utilities-probe', 'utilities-orphan') OR time < '2002-01-01'")
        harness.sql("DELETE FROM snmpagent_notifications_log WHERE notification='utilitiesProbe'")
        harness.sql('DELETE FROM data_source_stats_daily WHERE local_data_id=900001')
        harness.sql("DELETE FROM settings WHERE name='md5dirsum_utilities_probe'")
    verify_utilities_plugin_hooks(harness, session, check)


def verify_utilities_plugin_hooks(harness, session, check):
    """Every System Utilities hook through the real worker, with a fixture plugin."""
    def fetch(path, fields=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = session.opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode('utf-8', errors='replace'), response.headers

    try:
        for operation in ('--install', '--enable'):
            check(harness.php('cli/plugin_manage.php', '--plugin=utilities_parity', operation)['exit'] == 0,
                  'utilities hook fixture lifecycle ' + operation)
        status, body, headers = fetch('/utilities.php')
        array_at, table_at, list_at = body.find('id="parity-array"'), body.find('<table class="cactiTable">'), body.find('id="parity-list"')
        check(status == 200 and -1 < array_at < table_at < list_at, 'utilities_array output precedes the menu and utilities_list rows sit inside it')
        check('Parity &lt;Tools&gt;' in body and 'Parity <Tools>' not in body, 'plugin menu section names render as text')
        forms = MenuForms()
        forms.feed(body)
        local = {urlsplit(action).path: fields for action, fields in forms.forms.items()}
        check('/plugins/utilities_parity/tool.php' in local and '__csrf_magic' in local['/plugins/utilities_parity/tool.php'],
              'a local plugin POST entry posts with the legacy token')
        check(not any('parity.example.invalid' in action for action in forms.forms), 'a remote plugin POST entry gets no form or token')
        check(not any(urlsplit(action).path.endswith('/utilities.php') for action in forms.forms) and 'Parity Legacy Post' in body,
              'a plugin POST entry aimed at utilities.php, which refuses POST, shows as text without a form')
        check('javascript:' not in body, 'a plugin link without an http(s) or local destination gets no link')
        check('/plugins/utilities_parity/online.php' in body, 'online-mode plugin entries show on the online main collector')
        check(bool(headers.get('Content-Security-Policy')), 'plugin markup is served under the legacy content security policy')

        status, body, _ = fetch('/utilities.php?action=parity_page&probe=%3Cb%3Eforwarded%3C%2Fb%3E')
        check(status == 200 and '<p id="parity-page">&lt;b&gt;forwarded&lt;/b&gt;</p>' in body and 'cactiTable' not in body,
              'utilities_action claims its action, reads its own query and replaces the menu')
        check('__csrf_magic' in body, 'utilities_action page forms carry the legacy token')
        check(fetch('/utilities.php', {'action': 'parity_page'})[0] == 409, 'a POST to a plugin action is refused, never replayed')
        status, body, _ = fetch('/utilities.php?action=parity_unknown')
        check(status == 200 and 'cactiTable' not in body, 'an action no plugin claims prints the empty page, as before')

        status, body, _ = fetch('/utilities.php?action=parity_malformed')
        forms = MenuForms()
        forms.feed(body)
        local = {urlsplit(action).path: fields for action, fields in forms.forms.items()}
        check(status == 200 and 'cactiTable' in body and 'Parity Bad' not in body and 'Parity Malformed' not in body and 'Parity Post' in body,
              'plugin menu entries that are not arrays are skipped and the rest of the menu renders')
        check('<output class="textError">Parity stored message</output>' in body, 'a stored message that is a string shows as an error message')
        check('/plugins/utilities_parity/tool.php' in local and '__csrf_magic' not in local['/plugins/utilities_parity/tool.php'],
              'with the CSRF rewriter off the plugin fragments are served as printed')

        status, body, _ = fetch('/utilities.php?action=parity_unflushable')
        check(status >= 500 and 'parity-array' not in body and 'cactiTable' not in body,
              'a plugin buffer the page cannot collect fails the page without showing its output')
        status, body, _ = fetch('/utilities.php')
        check(status == 200 and 'cactiTable' in body, 'the menu renders again after a plugin buffer could not be collected')

        status, body, _ = fetch('/app.php/utilities/system/summary')
        check(status == 200 and 'id="parity-tab"' in body and -1 < body.find('id="parity-version"') < body.find('Kadupul Version'),
              'Technical Support summary shows utilities_tab output and custom_version_info rows ahead of the version row')
        status, body, _ = fetch('/app.php/utilities/system/php')
        check(status == 200 and 'id="parity-tab"' in body and 'id="parity-version"' not in body,
              'custom_version_info runs on the summary tab only')
    finally:
        harness.php('cli/plugin_manage.php', '--plugin=utilities_parity', '--uninstall')
        harness.sql("REPLACE INTO settings (name, value) VALUES ('enable_snmp_agent', '')")
