# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""data_queries.php's bulk actions and association editor through Symfony over HTTP."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request

from device_edit_scenarios import Inputs
from harness import Session

BASE = '/app.php/data-collection/queries'


def verify_data_query_templates(harness, session, user_id, check):
    created = []

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def form(path, prefix):
        status, body, _ = fetch(path)
        parser = Inputs()
        parser.feed(body)
        fields = {name: value for name, value in parser.fields.items() if name.startswith(prefix + '[')}
        check(status == 200 and prefix + '[_token]' in fields, 'data query form renders a CSRF token: ' + path)
        return fields, body

    def scalar(query):
        return harness.sql(query).strip()

    def children(query):
        return scalar(f"SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM snmp_query_graph WHERE snmp_query_id={query}),"
                      f" (SELECT COUNT(*) FROM snmp_query_graph_rrd r JOIN snmp_query_graph g ON g.id=r.snmp_query_graph_id WHERE g.snmp_query_id={query}),"
                      f" (SELECT COUNT(*) FROM snmp_query_graph_sv s JOIN snmp_query_graph g ON g.id=s.snmp_query_graph_id WHERE g.snmp_query_id={query}),"
                      f" (SELECT COUNT(*) FROM snmp_query_graph_rrd_sv s JOIN snmp_query_graph g ON g.id=s.snmp_query_graph_id WHERE g.snmp_query_id={query}))")

    source = int(scalar("SELECT MIN(q.id) FROM snmp_query q WHERE EXISTS (SELECT 1 FROM snmp_query_graph g WHERE g.snmp_query_id=q.id)"))
    try:
        anonymous = Session(harness.base)
        for path in (f'{BASE}/{source}/graphs', f'{BASE}/actions/delete?ids[]={source}', '/data_queries.php', f'/data_queries.php?action=edit&id={source}'):
            check(fetch(path, client=anonymous)[0] == 401, 'data query anonymous refusal: ' + path)
        check(fetch('/data_queries.php', {'action': 'actions'}, client=anonymous)[0] == 401, 'data query anonymous legacy post refused')

        status, body, url = fetch(f'/data_queries.php?action=edit&id={source}')
        check(status == 200 and urlsplit(url).path == f'{BASE}/{source}/graphs', 'legacy data_queries.php edit forwards to the associations page')
        check('Successfully located XML file' in body, 'the associations page locates the XML file through the worker')
        check(fetch('/bin/legacy-data-query-fields.php')[0] in (403, 404), 'the XML fields worker is not reachable over HTTP')
        # The worker takes exactly one positive snmp_query_id; anything else fails without reading a file.
        for command in ('{"snmp_query_id": 0}', '{"snmp_query_id": "1"}', '{"snmp_query_id": 1, "extra": 1}'):
            result = harness.compose('exec', '-T', '-u', 'www-data', 'web', 'php', 'bin/legacy-data-query-fields.php', data=command, check=False)
            check(result['exit'] != 0 and '"status":"failed"' in result['stdout'], 'the XML fields worker refuses a malformed command: ' + command)
        status, _, url = fetch('/data_queries.php?header=false')
        check(status == 200 and urlsplit(url).path == BASE, 'legacy data_queries.php list forwards to the Symfony list')
        before = children(source)
        check(fetch('/data_queries.php', {'action': 'actions', 'drp_action': '2', 'selected_items': f'a:1:{{i:0;s:1:"{source}";}}'})[0] == 409
              and children(source) == before, 'a replayed legacy bulk form writes nothing')

        # Duplicate copies the associations, mappings and suggested values.
        fields, body = form(f'{BASE}/actions/duplicate?ids[]={source}', 'data_query_action')
        check(fetch(f'{BASE}/actions/duplicate?ids[]={source}', {k: v for k, v in fields.items() if k != 'data_query_action[_token]'})[0] == 422
              and scalar(f"SELECT COUNT(*) FROM snmp_query WHERE name LIKE CONCAT((SELECT name FROM snmp_query WHERE id={source}), ' (scenario)%')") == '0',
              'a duplicate without its CSRF token writes nothing')
        top = int(scalar('SELECT MAX(id) FROM snmp_query'))
        status, _, url = fetch(f'{BASE}/actions/duplicate?ids[]={source}', fields | {'data_query_action[name_format]': '<dataquery_name> (scenario)'})
        copy = int(scalar('SELECT MAX(id) FROM snmp_query'))
        if copy > top:
            created.append(copy)
        check(status == 200 and urlsplit(url).path == BASE and copy > top
              and scalar(f'SELECT name FROM snmp_query WHERE id={copy}') == scalar(f'SELECT name FROM snmp_query WHERE id={source}') + ' (scenario)'
              and children(copy) == before, 'duplicate copies the data query with every child row')

        # The association editor saves the stored mappings back unchanged.
        graph = int(scalar(f'SELECT MIN(id) FROM snmp_query_graph WHERE snmp_query_id={copy}'))
        edit = f'{BASE}/{copy}/graphs/{graph}/edit'
        fields, body = form(edit, 'data_query_graph')
        mapped = harness.rows(f"SELECT JSON_QUOTE(CONCAT(data_template_id,'_',data_template_rrd_id,'=',snmp_field_name)) FROM snmp_query_graph_rrd WHERE snmp_query_graph_id={graph} AND snmp_field_name<>''")
        submitted = {k: v for k, v in fields.items() if not k.endswith('[enabled]')}
        for row in mapped:
            key, field = row.split('=', 1)
            submitted[f'data_query_graph[mappings][s{key}][field]'] = field
            submitted[f'data_query_graph[mappings][s{key}][enabled]'] = '1'
        stored = harness.rows(f"SELECT JSON_QUOTE(CONCAT_WS('|', data_template_rrd_id, snmp_field_name)) FROM snmp_query_graph_rrd WHERE snmp_query_graph_id={graph} ORDER BY 1")
        status, _, url = fetch(edit, submitted | {'data_query_graph[name]': 'Scenario association'})
        check(status == 200 and urlsplit(url).path == edit
              and scalar(f'SELECT name FROM snmp_query_graph WHERE id={graph}') == 'Scenario association'
              and harness.rows(f"SELECT JSON_QUOTE(CONCAT_WS('|', data_template_rrd_id, snmp_field_name)) FROM snmp_query_graph_rrd WHERE snmp_query_graph_id={graph} ORDER BY 1") == stored,
              'an association save keeps its mapped data sources')
        status, _, _ = fetch(edit, submitted | {'data_query_graph[revision]': 'stale'})
        check(status == 409, 'a stale association form is refused')

        # Suggested values are added, moved within their field and deleted.
        fields, _ = form(edit, 'suggestion_graph')
        for text in ('scenario first', 'scenario second'):
            fetch(f'{BASE}/{copy}/graphs/{graph}/suggestions/graph/0/new', fields | {'suggestion_graph[field]': 'scenario_field', 'suggestion_graph[text]': text})
        order = lambda: harness.rows(f"SELECT JSON_QUOTE(text) FROM snmp_query_graph_sv WHERE snmp_query_graph_id={graph} AND field_name='scenario_field' ORDER BY sequence")
        check(order() == ['scenario first', 'scenario second'], 'suggested values are added at the end of their field')
        token = Inputs()
        token.feed(fetch(edit)[1])
        change = {'data_query_change[_token]': token.fields.get('data_query_change[_token]', '')}
        second = scalar(f"SELECT id FROM snmp_query_graph_sv WHERE snmp_query_graph_id={graph} AND text='scenario second'")
        check(fetch(f'{BASE}/{copy}/graphs/{graph}/suggestions/graph/{second}/up', {})[0] == 400 and order() == ['scenario first', 'scenario second'],
              'a suggested value move without its token writes nothing')
        fetch(f'{BASE}/{copy}/graphs/{graph}/suggestions/graph/{second}/up', change)
        check(order() == ['scenario second', 'scenario first'], 'moving a suggested value up swaps it within its field')
        fetch(f'{BASE}/{copy}/graphs/{graph}/suggestions/graph/{second}/delete', change)
        check(order() == ['scenario first'], 'a suggested value is deleted')

        # Removing the realm refuses every route before it reads.
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=13')
        try:
            for path in (BASE + f'/{copy}/graphs', edit, f'{BASE}/actions/delete?ids[]={copy}', '/data_queries.php?action=edit&id=1'):
                check(fetch(path)[0] == 403, 'data query routes refuse a withdrawn realm: ' + path)
        finally:
            harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 13)')

        # Deleting the association, then the copy, removes their child rows.
        fields, _ = form(f'{BASE}/{copy}/graphs/{graph}/delete', 'data_query_change')
        fetch(f'{BASE}/{copy}/graphs/{graph}/delete', fields)
        check(scalar(f'SELECT COUNT(*) FROM snmp_query_graph WHERE id={graph}') == '0'
              and scalar(f'SELECT COUNT(*) FROM snmp_query_graph_rrd WHERE snmp_query_graph_id={graph}') == '0', 'an unused association is deleted with its mappings')
        fields, _ = form(f'{BASE}/actions/delete?ids[]={copy}', 'data_query_action')
        status, _, url = fetch(f'{BASE}/actions/delete?ids[]={copy}', fields)
        check(status == 200 and urlsplit(url).path == BASE and scalar(f'SELECT COUNT(*) FROM snmp_query WHERE id={copy}') == '0'
              and children(copy) == '0|0|0|0', 'deleting the copy removes it with every child row')
        created.remove(copy)
        check(children(source) == before, 'the source data query is unchanged')
    finally:
        for ident in created:
            harness.sql(f'DELETE r FROM snmp_query_graph_rrd r JOIN snmp_query_graph g ON g.id=r.snmp_query_graph_id WHERE g.snmp_query_id={ident}')
            harness.sql(f'DELETE s FROM snmp_query_graph_sv s JOIN snmp_query_graph g ON g.id=s.snmp_query_graph_id WHERE g.snmp_query_id={ident}')
            harness.sql(f'DELETE s FROM snmp_query_graph_rrd_sv s JOIN snmp_query_graph g ON g.id=s.snmp_query_graph_id WHERE g.snmp_query_id={ident}')
            harness.sql(f'DELETE FROM snmp_query_graph WHERE snmp_query_id={ident}')
            harness.sql(f'DELETE FROM snmp_query WHERE id={ident}')
