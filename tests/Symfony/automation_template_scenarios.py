# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Device automation templates (Device Rules) through Symfony over HTTP."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
import json
import re
import time

from device_edit_scenarios import Inputs
from harness import Session

BASE = '/app.php/automation/templates'
# The match automation_find_os() runs during discovery, limited to this scenario's rows.
CONSUMER = ("SELECT at.id FROM automation_templates AS at INNER JOIN host_template AS ht ON ht.id=at.host_template "
            "WHERE ('{device}' REGEXP CONCAT('/', sysDescr, '/') OR '{device}' LIKE CONCAT('%', sysDescr, '%')) "
            "AND at.id IN ({ids}) ORDER BY sequence LIMIT 1")


def verify_automation_templates(harness, session, user_id, check):
    marker = 'symfony-autotemplate-' + harness.sql('SELECT COALESCE(MAX(id),0)+100 FROM automation_templates').strip()
    created = []
    created_device_templates = []
    prior_order = harness.rows("SELECT JSON_OBJECT('id',id,'sequence',sequence) FROM automation_templates")
    prior_preference = harness.rows(f"SELECT JSON_OBJECT('value',value) FROM settings_user WHERE user_id={user_id} AND name='automation_template_filters'")

    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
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
        check(status == 200 and prefix + '[_token]' in fields, 'automation template form renders a CSRF token: ' + path)
        return fields, body

    def scalar(query):
        return harness.sql(query).strip()

    def order():
        return [int(x) for x in scalar('SELECT GROUP_CONCAT(id ORDER BY sequence, id) FROM automation_templates').split(',') if x]

    def stored(ident):
        return scalar(f"SELECT CONCAT_WS('|', host_template, availability_method, sysDescr, sysName, sysOid) FROM automation_templates WHERE id={ident}")

    def create(device_template, sys_descr, expected=303):
        fields, _ = form(BASE + '/new', 'automation_template')
        before = int(scalar('SELECT COALESCE(MAX(id),0) FROM automation_templates'))
        status, body, url = fetch(BASE + '/new', fields | {
            'automation_template[host_template]': str(device_template),
            'automation_template[availability_method]': '3',
            'automation_template[sysDescr]': sys_descr,
            'automation_template[sysName]': marker,
        })
        ident = int(scalar('SELECT COALESCE(MAX(id),0) FROM automation_templates'))
        if ident > before:
            created.append(ident)
        if expected == 303:
            check(status == 200 and urlsplit(url).path == BASE and 'saved=1' in url and ident > before,
                  'automation template creation returns to the list: ' + sys_descr)
        return ident if ident > before else None, status, body

    try:
        anonymous = Session(harness.base)
        for path in (BASE, BASE + '/new', '/automation_templates.php', '/automation_templates.php?action=edit&id=1'):
            check(fetch(path, client=anonymous)[0] == 401, 'automation template anonymous refusal: ' + path)
        check(fetch('/automation_templates.php', {'action': 'actions'}, client=anonymous)[0] == 401,
              'automation template anonymous legacy post refused')
        status, _, url = fetch('/automation_templates.php?header=false')
        check(status == 200 and urlsplit(url).path == BASE, 'legacy automation_templates.php GET forwards to the Symfony list')
        # automation_snmp.php is the SNMP Option Set shim; this run is where its forwarding lines execute.
        check(fetch('/automation_snmp.php', client=anonymous)[0] == 401, 'SNMP Option Set anonymous legacy refusal')
        status, _, url = fetch('/automation_snmp.php?header=false')
        check(status == 200 and urlsplit(url).path == '/app.php/automation/snmp-options',
              'legacy automation_snmp.php GET forwards to the Symfony SNMP Option Set list')
        # automation_graph_rules.php forwards its list and refuses its old bulk form; the run executes both.
        # The rule editor is still legacy, so include/auth.php answers anonymous requests with its login page.
        status, body, url = fetch('/automation_graph_rules.php', client=anonymous)
        check(status in (200, 401) and 'login_password' in body and 'administration-list' not in body
              and urlsplit(url).path == '/automation_graph_rules.php', 'Graph Rule anonymous legacy refusal shows the login page')
        status, body, url = fetch('/automation_graph_rules.php?header=false')
        if 'cactiRedirect' in body:
            # lib/auth.php answers the first legacy request after a permission change this way and
            # the browser reloads; shared-session runs change this user's permissions earlier.
            status, body, url = fetch('/automation_graph_rules.php?header=false')
        page = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)).strip()[:300]
        # Only the path: in a shared session the list restores filters an earlier scenario left behind.
        check(status == 200 and urlsplit(url).path == '/app.php/automation/graph-rules',
              'legacy automation_graph_rules.php GET forwards to the Symfony Graph Rule list: status=%d url=%s page=%s' % (status, url, page))
        status, _, url = fetch('/automation_graph_rules.php?filter=Traffic&rows=10&page=1&sort_column=name&sort_direction=DESC&rule_status=-1&snmp_query_id=-1')
        check(status == 200 and urlsplit(url).path == '/app.php/automation/graph-rules'
              and urlsplit(url).query == 'filter=Traffic&rows=10&page=1&sort_column=name&sort_direction=DESC',
              'legacy Graph Rule bookmark keeps its list filters and drops the legacy-only ones: status=%d url=%s' % (status, url))
        rules = scalar("SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, name, enabled) ORDER BY id), '') FROM automation_graph_rules")
        rule = scalar('SELECT COALESCE(MIN(id), 1) FROM automation_graph_rules')
        # Take the token from the still-legacy rule editor, as a stale form would carry (the page token since
        # Symfony CSRF; a csrf-magic field on historical runtimes).
        _, editor, _ = fetch('/automation_graph_rules.php?action=edit&id=' + rule)
        parser = Inputs()
        parser.feed(editor)
        token = parser.fields.get('__csrf_magic') or next(iter(re.findall(r"<meta name='csrf-token' content='([^']+)'", editor)), session.token)
        status, _, _ = fetch('/automation_graph_rules.php', {'action': 'actions', 'drp_action': '3', 'chk_' + rule: 'on',
                                                             'selected_items': 'a:1:{i:0;s:%d:"%s";}' % (len(rule), rule), '__csrf_magic': token})
        check(status == 409 and scalar("SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, name, enabled) ORDER BY id), '') FROM automation_graph_rules") == rules,
              'legacy Graph Rule bulk post answers 409 and writes nothing: status=%d' % status)
        # Device Selection criteria (rule type 1) moved to Symfony: an old move, removal or item save
        # answers 409 and writes nothing, and an old item link lands on the Symfony criteria editor.
        selection = "SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, sequence) ORDER BY id), '') FROM automation_match_rule_items WHERE rule_id=%s AND rule_type=1" % rule
        selected = scalar(selection)
        for action in ('item_movedown', 'item_moveup', 'item_remove'):
            status, _, _ = fetch('/automation_graph_rules.php', {'action': action, 'id': rule, 'item_id': '1', 'rule_type': '1', '__csrf_magic': token})
            check(status == 409 and scalar(selection) == selected,
                  'legacy Graph Rule Device Selection %s answers 409 and writes nothing: status=%d' % (action, status))
        status, _, _ = fetch('/automation_graph_rules.php', {'action': 'save', 'save_component_automation_match_item': '1', 'id': rule,
                                                             'item_id': '0', 'rule_type': '1', '__csrf_magic': token})
        check(status == 409 and scalar(selection) == selected,
              'legacy Graph Rule Device Selection item save answers 409 and writes nothing: status=%d' % status)
        _, _, url = fetch('/automation_graph_rules.php?action=item_edit&rule_type=1')
        check(urlsplit(url).path == '/app.php/automation/graph-rules', 'legacy Device Selection item link without a rule opens the Graph Rule list: ' + url)
        _, _, url = fetch('/automation_graph_rules.php?action=item_edit&rule_type=1&id=' + rule)
        check(urlsplit(url).path == '/app.php/automation/graph-rules/%s/criteria/device/new' % rule,
              'legacy new Device Selection item link opens the Symfony criteria editor: ' + url)
        # Graph Creation criteria (rule type 2) are still moved and removed by the legacy page.
        pattern = marker + '-graph-criteria'
        creation = "SELECT COALESCE(GROUP_CONCAT(id ORDER BY sequence, id), '') FROM automation_graph_rule_items WHERE rule_id=%s AND pattern='%s'" % (rule, pattern)
        try:
            top = int(scalar('SELECT COALESCE(MAX(sequence),0) FROM automation_graph_rule_items WHERE rule_id=' + rule))
            for offset in (1, 2):
                harness.sql("INSERT INTO automation_graph_rule_items (rule_id, sequence, operation, field, operator, pattern) VALUES (%s, %d, 1, 'ifDescr', 1, '%s')"
                            % (rule, top + offset, pattern))
            first, second = scalar(creation).split(',')
            status, _, _ = fetch('/automation_graph_rules.php', {'action': 'item_movedown', 'id': rule, 'item_id': first, 'rule_type': '2', '__csrf_magic': token})
            check(status == 200 and scalar(creation) == second + ',' + first, 'legacy Graph Creation criterion moves down: status=%d' % status)
            status, _, _ = fetch('/automation_graph_rules.php', {'action': 'item_moveup', 'id': rule, 'item_id': first, 'rule_type': '2', '__csrf_magic': token})
            check(status == 200 and scalar(creation) == first + ',' + second, 'legacy Graph Creation criterion moves up: status=%d' % status)
            status, _, _ = fetch('/automation_graph_rules.php', {'action': 'item_remove', 'id': rule, 'item_id': first, 'rule_type': '2', '__csrf_magic': token})
            check(status == 200 and scalar(creation) == second, 'legacy Graph Creation criterion is removed alone: status=%d' % status)
        finally:
            harness.sql("DELETE FROM automation_graph_rule_items WHERE pattern='%s'" % pattern)
        # automation_tree_rules.php does the same for the Tree Rule list and its old bulk form.
        status, body, url = fetch('/automation_tree_rules.php', client=anonymous)
        check(status in (200, 401) and 'login_password' in body and 'administration-list' not in body
              and urlsplit(url).path == '/automation_tree_rules.php',
              'Tree Rule anonymous legacy refusal shows the login page: status=%d url=%s' % (status, url))
        status, body, url = fetch('/automation_tree_rules.php?header=false')
        if 'cactiRedirect' in body:
            # As above: the first legacy request after a permission change asks the browser to reload.
            status, body, url = fetch('/automation_tree_rules.php?header=false')
        page = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)).strip()[:300]
        check(status == 200 and urlsplit(url).path == '/app.php/automation/tree-rules',
              'legacy automation_tree_rules.php GET forwards to the Symfony Tree Rule list: status=%d url=%s page=%s' % (status, url, page))
        status, _, url = fetch('/automation_tree_rules.php?filter=Device&rows=10&page=1&sort_column=name&sort_direction=DESC&status=-2')
        check(status == 200 and urlsplit(url).path == '/app.php/automation/tree-rules'
              and urlsplit(url).query == 'filter=Device&rows=10&page=1&sort_column=name&sort_direction=DESC',
              'legacy Tree Rule bookmark keeps its list filters and drops the legacy-only one: status=%d url=%s' % (status, url))
        tree_state = ("SELECT CONCAT((SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, name, enabled) ORDER BY id), '') FROM automation_tree_rules), '|', "
                      "(SELECT COUNT(*) FROM automation_tree_rule_items), '|', (SELECT COUNT(*) FROM automation_match_rule_items))")
        trees = scalar(tree_state)
        tree_rule = scalar('SELECT COALESCE(MIN(id), 1) FROM automation_tree_rules')
        # A token from the still-legacy rule editor, as a stale form would carry.
        _, editor, _ = fetch('/automation_tree_rules.php?action=edit&id=' + tree_rule)
        parser = Inputs()
        parser.feed(editor)
        token = parser.fields.get('__csrf_magic') or next(iter(re.findall(r"<meta name='csrf-token' content='([^']+)'", editor)), session.token)
        status, _, _ = fetch('/automation_tree_rules.php', {'action': 'actions', 'drp_action': '99', 'chk_' + tree_rule: 'on',
                                                            'selected_items': 'a:1:{i:0;s:%d:"%s";}' % (len(tree_rule), tree_rule), '__csrf_magic': token})
        check(status == 409 and scalar(tree_state) == trees,
              'legacy Tree Rule bulk delete post answers 409 and writes nothing: status=%d' % status)

        for name in (marker + ' <b>device</b>', marker + ' second'):
            created_device_templates.append(int(harness.sql(
                f"INSERT INTO host_template (hash, name) VALUES (MD5('{name}'), '{name}'); SELECT LAST_INSERT_ID()").strip()))
        device, other = created_device_templates

        first, _, _ = create(device, '<b>Kadupul</b> & ' + marker)
        check(stored(first) == f'{device}|3|&lt;b&gt;Kadupul&lt;/b&gt; &amp; {marker}|{marker}|'
              and scalar(f'SELECT sequence FROM automation_templates WHERE id={first}') == '0',
              'automation template keeps the legacy description encoding and sequence 0')
        status, body, _ = fetch(BASE + '?' + urlencode({'filter': marker}))
        check(status == 200 and '&lt;b&gt;device&lt;/b&gt;' in body and '<b>device</b>' not in body,
              'device template names are escaped in the list')

        fields, body = form(f'{BASE}/{first}/edit', 'automation_template')
        check(fields['automation_template[host_template]'] == str(device) and fields['automation_template[availability_method]'] == '3',
              'automation template editor selects the stored device template and availability')
        status, _, url = fetch(f'{BASE}/{first}/edit', fields)
        check(status == 200 and 'saved=1' in url and stored(first) == f'{device}|3|&lt;b&gt;Kadupul&lt;/b&gt; &amp; {marker}|{marker}|',
              'an unchanged automation template form saves the same stored text')

        fields, _ = form(f'{BASE}/{first}/edit', 'automation_template')
        before = stored(first)
        for case, change, expected in (
            ('a pattern the database cannot compile', {'automation_template[sysDescr]': '(' + marker}, 'not a regular expression'),
            ('an unknown device template', {'automation_template[host_template]': '99999999'}, None),
            ('an over-long OID match', {'automation_template[sysOid]': '1' * 61}, 'at most 60 characters'),
            ('an availability method that does not exist', {'automation_template[availability_method]': '9'}, None),
            ('a missing token', {'automation_template[_token]': ''}, None),
        ):
            status, body, _ = fetch(f'{BASE}/{first}/edit', fields | change)
            check(status == 422 and (expected is None or expected in body) and stored(first) == before,
                  'automation template refuses ' + case + ' without writing')
        array_fields = {k: v for k, v in fields.items() if k != 'automation_template[sysName]'} | {'automation_template[sysName][]': 'x'}
        check(fetch(f'{BASE}/{first}/edit', array_fields)[0] == 422 and stored(first) == before,
              'automation template refuses an array-shaped match')
        check(fetch(f'{BASE}/{first}/edit', fields, origin='https://attacker.invalid')[0] == 422 and stored(first) == before,
              'automation template refuses a cross-origin save')
        harness.sql(f"UPDATE automation_templates SET sysName='{marker} concurrent' WHERE id={first}")
        check(fetch(f'{BASE}/{first}/edit', fields | {'automation_template[sysName]': 'stale overwrite'})[0] == 409
              and scalar(f'SELECT sysName FROM automation_templates WHERE id={first}') == marker + ' concurrent',
              'a stale automation template form is refused without overwriting the newer value')

        second, _, _ = create(other, 'Kadupul ' + marker)
        third, _, _ = create(device, 'Kadupul ' + marker)
        ours = ','.join(str(x) for x in (first, second, third))
        device_text = 'Kadupul ' + marker + ' x86_64'
        consumer = CONSUMER.format(device=device_text, ids=ours)
        start = order()
        check(start.index(second) < start.index(third), 'new templates share sequence 0 and list in ID order')
        check(scalar(consumer) in (str(second), str(third)), 'discovery matches one of the two applicable templates')
        fields, _ = form(f'{BASE}/{first}/edit', 'automation_template')
        status, _, url = fetch(f'{BASE}/{first}/edit', fields | {'automation_template[sysOid]': r'^1\.3\.6\.1'})
        check(status == 200 and 'saved=1' in url and scalar(f'SELECT HEX(sysOid) FROM automation_templates WHERE id={first}') == r'^1\.3\.6\.1'.encode().hex().upper(),
              'a regular expression the database compiles is saved as entered')

        status, body, _ = fetch(BASE + '?' + urlencode({'filter': marker, 'rows': '-1'}))
        parser = Inputs()
        parser.feed(body)
        move = {k: v for k, v in parser.fields.items() if k.startswith(f'automation_template_order_{third}[')}
        check(status == 200 and f'automation_template_order_{third}[_token]' in move, 'the list renders a move form per template')
        status, _, _ = fetch(f'{BASE}/{third}/move/up', move)
        moved = order()
        expected = list(start)
        position = expected.index(third)
        expected[position - 1], expected[position] = expected[position], expected[position - 1]
        sequences = [int(x) for x in scalar('SELECT GROUP_CONCAT(sequence ORDER BY sequence, id) FROM automation_templates').split(',')]
        check(status == 200 and moved == expected and sequences == list(range(1, len(moved) + 1)),
              'moving a template up swaps it with its neighbour and renumbers the match order densely')
        check(moved.index(third) < moved.index(second) and scalar(consumer) == str(third),
              'discovery follows the new order: the moved template matches first')
        check(fetch(f'{BASE}/{third}/move/up', move)[0] == 409 and order() == moved,
              'a second move with the old order is refused')
        status, body, _ = fetch(BASE + '?' + urlencode({'filter': marker, 'rows': '-1'}))
        parser = Inputs()
        parser.feed(body)
        move = {k: v for k, v in parser.fields.items() if k.startswith(f'automation_template_order_{third}[')}
        status, _, _ = fetch(f'{BASE}/{third}/move/down', move)
        check(status == 200 and order() == start and scalar(consumer) == str(second),
              'moving it back down restores the order and discovery matches the other template first')
        moved = order()

        status, body, _ = fetch(BASE + '?' + urlencode({'filter': '', 'rows': '5000'}))
        parser = Inputs()
        parser.feed(body)
        top = moved[0]
        move = {k: v for k, v in parser.fields.items() if k.startswith(f'automation_template_order_{top}[')}
        check(f'/automation/templates/{top}/move/up' not in body and f'/automation/templates/{moved[-1]}/move/down' not in body,
              'the first and last templates in match order offer no move past the boundary')
        check(fetch(f'{BASE}/{top}/move/up', move)[0] == 409 and order() == moved,
              'a forged move above the first template is refused without writing')

        missing = f'{BASE}/delete?' + urlencode([('ids[]', '99999999')])
        check(fetch(missing)[0] == 404, 'deleting a template that does not exist answers 404')
        selection = f'{BASE}/delete?' + urlencode([('ids[]', str(second)), ('ids[]', str(third))])
        fields, body = form(selection, 'automation_template_delete')
        check('Click Continue to delete the following Automation Templates.' in body, 'delete confirmation lists the selection')
        harness.sql(f"UPDATE automation_templates SET sysOid='1.3.6' WHERE id={third}")
        check(fetch(selection, fields)[0] == 409 and scalar(f'SELECT COUNT(*) FROM automation_templates WHERE id IN ({second},{third})') == '2',
              'a stale delete is refused and keeps every selected template')
        fields, _ = form(selection, 'automation_template_delete')
        status, _, url = fetch(selection, fields)
        check(status == 200 and 'deleted=1' in url and scalar(f'SELECT COUNT(*) FROM automation_templates WHERE id IN ({second},{third})') == '0'
              and scalar(f'SELECT COUNT(*) FROM automation_templates WHERE id={first}') == '1',
              'deleting selected templates removes only those rows')

        check(fetch('/automation_templates.php', {'action': 'remove', 'id': str(first)})[0] == 409
              and fetch('/automation_templates.php', {'action': 'ajax_dnd', 'template_ids[]': f'line{first}'})[0] == 409
              and scalar(f'SELECT COUNT(*) FROM automation_templates WHERE id={first}') == '1',
              'legacy automation template posts are refused without writing')
        check(fetch(f'/automation_templates.php?action=movedown&id={first}')[0] == 405, 'legacy move links answer 405')
        status, _, url = fetch(f'/automation_templates.php?action=edit&id={first}')
        check(status == 200 and urlsplit(url).path == f'{BASE}/{first}/edit', 'legacy edit link opens the Symfony editor')

        fetch(BASE + '?' + urlencode({'filter': marker}))
        saved = json.loads(scalar(f"SELECT value FROM settings_user WHERE user_id={user_id} AND name='automation_template_filters'"))
        check(saved['filter'] == marker, 'automation template list remembers explicit filters')
        status, body, _ = fetch(BASE)
        check(status == 200 and f'value="{marker}"' in body, 'a plain list visit restores the remembered filter')
        fetch('/automation_templates.php?clear=1&header=false')
        check(json.loads(scalar(f"SELECT value FROM settings_user WHERE user_id={user_id} AND name='automation_template_filters'"))['filter'] == '',
              'legacy clear resets the remembered automation template filters')

        fields, _ = form(f'{BASE}/{first}/edit', 'automation_template')
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=23')
        try:
            check(fetch(BASE)[0] == 403 and fetch('/automation_templates.php')[0] == 403
                  and fetch('/automation_templates.php', {'action': 'actions'})[0] == 403
                  and fetch(f'{BASE}/{first}/edit', fields | {'automation_template[sysName]': 'revoked'})[0] == 403
                  and scalar(f'SELECT sysName FROM automation_templates WHERE id={first}') == marker + ' concurrent',
                  'Automation realm revocation refuses reads, legacy posts and writes')
        finally:
            harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
        for ident in created:
            harness.sql(f'DELETE FROM automation_templates WHERE id={ident}')
        for ident in created_device_templates:
            harness.sql(f'DELETE FROM host_template WHERE id={ident}')
        for row in prior_order:
            harness.sql(f"UPDATE automation_templates SET sequence={int(row['sequence'])} WHERE id={int(row['id'])}")
        harness.sql(f"DELETE FROM settings_user WHERE user_id={user_id} AND name='automation_template_filters'")
        if prior_preference:
            value = prior_preference[0]['value'].replace("'", "''")
            harness.sql(f"INSERT INTO settings_user (user_id, name, value) VALUES ({user_id}, 'automation_template_filters', '{value}')")


def verify_discovery_networks(harness, session, user_id, check):
    """automation_networks.php and the Network list's bulk actions, through the real entry points."""
    base = '/app.php/automation/networks'
    action = base + '/actions/'
    created = []

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields, doseq=True).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def scalar(query):
        return harness.sql(query).strip()

    def state():
        ids = ','.join(map(str, created))
        return scalar(f"SELECT CONCAT((SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, enabled) ORDER BY id), '') FROM automation_networks WHERE id IN ({ids})), '|', "
                      f"(SELECT COUNT(*) FROM automation_devices WHERE network_id IN ({ids})), '|', "
                      f"(SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', pid, COALESCE(command, '')) ORDER BY pid), '') FROM automation_processes WHERE network_id IN ({ids})))")

    def confirm(operation, ids):
        query = '&'.join(f'ids[]={ident}' for ident in ids)
        status, body, _ = fetch(f'{action}{operation}?{query}')
        parser = Inputs()
        parser.feed(body)
        fields = {name: value for name, value in parser.fields.items() if name.startswith('automation_bulk_action[')}
        check(status == 200 and 'automation_bulk_action[_token]' in fields and 'automation_bulk_action[revisions]' in fields,
              f'Network {operation} confirmation renders the selection with a CSRF token: status={status}')
        return f'{action}{operation}?{query}', fields

    try:
        marker = 'symfony-network-' + scalar('SELECT COALESCE(MAX(id),0)+100 FROM automation_networks')
        for suffix, enabled in ((' <b>core</b>', 'on'), (' edge', '')):
            created.append(int(scalar(
                f"INSERT INTO automation_networks (poller_id, site_id, name, subnet_range, enabled) "
                f"VALUES (1, 1, '{marker}{suffix}', '192.0.2.0/30', '{enabled}'); SELECT LAST_INSERT_ID()")))
        core, edge = created
        harness.sql(f"INSERT INTO automation_devices (network_id, ip, hostname) VALUES ({core}, '198.51.100.201', '{marker}-a'), ({edge}, '198.51.100.202', '{marker}-b')")
        harness.sql(f"INSERT INTO automation_processes (pid, poller_id, network_id, task, status) VALUES (4000000001, 1, {core}, 'tmaster', 'running'), (4000000002, 1, {core}, 'tpoller', 'running')")

        anonymous = Session(harness.base)
        for path in ('/automation_networks.php', f'/automation_networks.php?action=edit&id={core}', f'{action}delete?ids[]={core}'):
            check(fetch(path, client=anonymous)[0] == 401, 'Network anonymous refusal: ' + path)
        check(fetch('/automation_networks.php', {'action': 'actions', 'drp_action': '1', 'chk_' + str(core): 'on'}, client=anonymous)[0] == 401,
              'Network anonymous legacy post refused')
        status, _, url = fetch('/automation_networks.php?header=false')
        check(status == 200 and urlsplit(url).path == base, 'legacy automation_networks.php GET forwards to the Symfony Network list')
        status, _, url = fetch(f'/automation_networks.php?action=edit&id={core}')
        check(status == 200 and urlsplit(url).path == f'{base}/{core}/edit', 'legacy Network edit link opens the Symfony editor')
        before = state()
        status, _, _ = fetch('/automation_networks.php', {'action': 'actions', 'drp_action': '1', 'chk_' + str(core): 'on',
                                                          'selected_items': 'a:1:{i:0;s:%d:"%d";}' % (len(str(core)), core), '__csrf_magic': session.token})
        check(status == 409 and state() == before, 'legacy Network bulk delete post answers 409 and writes nothing: status=%d' % status)

        status, body, _ = fetch(f'{action}delete?ids[]={core}&ids[]={edge}')
        check(status == 200 and '&lt;b&gt;core&lt;/b&gt;' in body and '<b>core</b>' not in body, 'Network names are escaped on the confirmation')
        uri, fields = confirm('disable', [core, edge])
        check(fetch(uri, {k: v for k, v in fields.items() if not k.endswith('[_token]')})[0] == 422 and state() == before,
              'a Network confirmation posted without its token is refused without writing')
        status, _, url = fetch(uri, fields)
        check(status == 200 and urlsplit(url).path == base and state().startswith(f'{core}:,{edge}:|'),
              'Disable clears the enabled flag of the selected Networks')
        check(fetch(uri, fields)[0] == 409, 'a replayed confirmation is refused once the Networks changed')
        uri, fields = confirm('enable', [core])
        fetch(uri, fields)
        check(state().startswith(f'{core}:on,{edge}:|'), 'Enable sets the enabled flag of only the selected Network')

        uri, fields = confirm('discover', [core, edge])
        status, body, _ = fetch(uri, fields)
        check(status == 200 and 'Can Not Restart Discovery for Discovery in Progress for Network' in body
              and 'Can Not Perform Discovery for Disabled Network' in body and '&lt;b&gt;core&lt;/b&gt;' in body,
              'Discover Now reports the running and the disabled Network without starting either: status=%d' % status)
        # A free Network on this collector starts poller_automation.php in the background, as legacy did.
        local = int(scalar(
            f"INSERT INTO automation_networks (poller_id, site_id, name, subnet_range, enabled, ping_method, ping_timeout, ping_retries) "
            f"VALUES (1, 1, '{marker} local', '192.0.2.1/32', 'on', 1, 100, 1); SELECT LAST_INSERT_ID()"))
        created.append(local)
        uri, fields = confirm('discover', [local])
        fields['automation_bulk_action[debug]'] = '1'
        status, body, _ = fetch(uri, fields)
        check(status == 200 and "Discovery started for Network &#039;" + marker + " local&#039;." in body,
              'Discover Now starts a free Network on this Data Collector: status=%d' % status)
        # Let the started discovery finish before its Network is removed.
        deadline = time.monotonic() + 90
        while scalar(f'SELECT COUNT(*) FROM automation_processes WHERE network_id={local}') != '0' and time.monotonic() < deadline:
            time.sleep(1)
        check(scalar(f'SELECT COUNT(*) FROM automation_processes WHERE network_id={local}') == '0',
              'the started discovery finished before its Network is removed')
        uri, fields = confirm('cancel', [core])
        fetch(uri, fields)
        check(state().endswith('|4000000001:cancel,4000000002:'), 'Cancel Discovery asks only the master process to stop')

        uri, fields = confirm('delete', [core])
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=23')
        try:
            current = state()
            check(fetch(uri, fields)[0] == 403 and fetch('/automation_networks.php')[0] == 403 and state() == current,
                  'Automation realm revocation refuses the Network actions and the legacy page')
        finally:
            harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
        status, _, url = fetch(uri, fields)
        check(status == 200 and urlsplit(url).path == base
              and scalar(f'SELECT COUNT(*) FROM automation_networks WHERE id={core}') == '0'
              and scalar(f'SELECT COUNT(*) FROM automation_devices WHERE network_id={core}') == '0'
              and scalar(f'SELECT COUNT(*) FROM automation_devices WHERE network_id={edge}') == '1',
              'Delete removes the Network and its discovered devices only')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
        for ident in created:
            harness.sql(f'DELETE FROM automation_processes WHERE network_id={ident}')
            harness.sql(f'DELETE FROM automation_devices WHERE network_id={ident}')
            harness.sql(f'DELETE FROM automation_networks WHERE id={ident}')


def verify_discovered_devices(harness, session, user_id, check):
    """automation_devices.php and the Discovered Device list's Add, Delete, Export and Purge, through the real entry points."""
    base = '/app.php/automation/discovered-devices'
    action = base + '/actions/'
    networks, templates, hosts = [], [], []

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields, doseq=True).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def scalar(query):
        return harness.sql(query).strip()

    def results():
        ids = ','.join(map(str, networks))
        return scalar(f"SELECT COALESCE(GROUP_CONCAT(ip ORDER BY ip), '') FROM automation_devices WHERE network_id IN ({ids})")

    def confirm(path, prefix):
        status, body, _ = fetch(path)
        parser = Inputs()
        parser.feed(body)
        fields = {name: value for name, value in parser.fields.items() if name.startswith(prefix + '[')}
        check(status == 200 and prefix + '[_token]' in fields, f'{path} renders a CSRF token: status={status}')
        return fields, body

    try:
        marker = 'symfony-discovered-' + scalar('SELECT COALESCE(MAX(id),0)+100 FROM automation_networks')
        for suffix in (' core', ' edge'):
            networks.append(int(scalar(f"INSERT INTO automation_networks (poller_id, site_id, name, subnet_range) "
                                       f"VALUES (1, 1, '{marker}{suffix}', '192.0.2.0/30'); SELECT LAST_INSERT_ID()")))
        core, edge = networks
        templates.append(int(scalar(f"INSERT INTO host_template (hash, name) VALUES (MD5('{marker}'), '{marker} template'); SELECT LAST_INSERT_ID()")))
        harness.sql(f"INSERT INTO automation_devices (network_id, ip, hostname, sysName, sysDescr, snmp, up) VALUES "
                    f"({core}, '198.51.100.211', '{marker}-<b>a</b>', '=cmd|calc', 'core router', 1, 1), "
                    f"({core}, '198.51.100.212', '', '', '', 0, 0), ({edge}, '198.51.100.213', '{marker}-c', '', '', 0, 1)")
        first, second, third = (int(scalar(f"SELECT id FROM automation_devices WHERE ip='198.51.100.21{n}'")) for n in (1, 2, 3))

        anonymous = Session(harness.base)
        for path in ('/automation_devices.php', '/automation_devices.php?action=purge', f'{action}delete?ids[]={first}', base + '/export', base + '/purge'):
            check(fetch(path, client=anonymous)[0] == 401, 'Discovered Device anonymous refusal: ' + path)
        status, _, url = fetch('/automation_devices.php?header=false')
        check(status == 200 and urlsplit(url).path == base, 'legacy automation_devices.php GET forwards to the Symfony Discovered Device list')
        # The legacy Purge button deleted on a GET; the old link now only opens the confirmation.
        before = results()
        status, body, url = fetch(f'/automation_devices.php?header=false&action=purge&network_id={core}')
        check(status == 200 and urlsplit(url).path == base + '/purge' and results() == before and 'Purge Discovered Devices' in body,
              'the legacy purge link opens the confirmation and deletes nothing')
        status, _, _ = fetch('/automation_devices.php', {'action': 'actions', 'drp_action': '2', 'chk_' + str(first): 'on',
                                                         'selected_items': 'a:1:{i:0;s:%d:"%d";}' % (len(str(first)), first), '__csrf_magic': session.token})
        check(status == 409 and results() == before, 'legacy Discovered Device delete post answers 409 and writes nothing: status=%d' % status)

        status, csv, _ = fetch(base + '/export?filter=' + marker)
        check(status == 200 and csv.startswith('Host,IP,"System Name"') and f"{marker}-<b>a</b>,198.51.100.211,'=cmd|calc," in csv
              and '198.51.100.212' not in csv and f'{marker}-c,198.51.100.213' in csv,
              'Export writes the searched results as formula-safe CSV: status=%d %r' % (status, csv[:600]))

        status, body, _ = fetch(f'{action}delete?ids[]={first}&ids[]={second}')
        check(status == 200 and '&lt;b&gt;a&lt;/b&gt;' in body and '<b>a</b>' not in body and 'unknown (198.51.100.212)' in body,
              'Discovered Device labels are escaped on the confirmation')
        fields, _ = confirm(f'{action}delete?ids[]={second}', 'automation_bulk_action')
        check(fetch(f'{action}delete?ids[]={second}', {k: v for k, v in fields.items() if not k.endswith('[_token]')})[0] == 422 and results() == before,
              'a Discovered Device confirmation posted without its token is refused without writing')
        status, _, url = fetch(f'{action}delete?ids[]={second}', fields)
        check(status == 200 and urlsplit(url).path == base and results() == '198.51.100.211,198.51.100.213', 'Delete removes only the selected result')
        check(fetch(f'{action}delete?ids[]={second}', fields)[0] == 404, 'a replayed delete is refused once the result is gone')

        fields, body = confirm(f'{action}add?ids[]={first}', 'automation_bulk_action')
        check('Click Continue to add the following Discovered Devices.' in body and f'{marker} template' in body, 'Add Device offers the Device Templates')
        fields.update({'automation_bulk_action[poller_id]': '1', 'automation_bulk_action[host_template]': str(templates[0]),
                       'automation_bulk_action[availability_method]': '0'})
        status, body, _ = fetch(f'{action}add?ids[]={first}', fields)
        host = scalar("SELECT COALESCE(MAX(id), 0) FROM host WHERE hostname='198.51.100.211'")
        if host != '0':
            hosts.append(int(host))
        check(status == 200 and 'Added to Kadupul' in body and host != '0'
              and scalar(f'SELECT host_template_id FROM host WHERE id={host}') == str(templates[0])
              and results() == '198.51.100.213', 'Add Device creates the device through the legacy path and removes its result: status=%d' % status)

        fields, body = confirm(f'{base}/purge?network={edge}', 'automation_discovered_device_purge')
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=23')
        try:
            current = results()
            check(fetch(base + '/purge', fields)[0] == 403 and fetch('/automation_devices.php')[0] == 403 and fetch(base + '/export')[0] == 403
                  and results() == current, 'Automation realm revocation refuses Purge, Export and the legacy page')
        finally:
            harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
        check(fetch(base + '/purge', {k: v for k, v in fields.items() if not k.endswith('[_token]')})[0] == 422 and results() == current,
              'a purge posted without its token is refused without writing')
        status, _, url = fetch(base + '/purge', fields)
        check(status == 200 and urlsplit(url).path == base and results() == '', 'Purge deletes the chosen Network\'s results')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 23)')
        for ident in hosts:
            harness.sql(f'DELETE FROM host_graph WHERE host_id={ident}; DELETE FROM host_snmp_query WHERE host_id={ident}; DELETE FROM host WHERE id={ident}')
        for ident in networks:
            harness.sql(f'DELETE FROM automation_devices WHERE network_id={ident}')
            harness.sql(f'DELETE FROM automation_networks WHERE id={ident}')
        for ident in templates:
            harness.sql(f'DELETE FROM host_template WHERE id={ident}')
