# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise the installed legacy callers through their actual authenticated forms."""
from html.parser import HTMLParser
import json
import re
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request

REQUIRED_CHECKS = (
    'installed legacy write requires actual CSRF before mutation: /graphs.php',
    'installed legacy write refuses the revoked actor realm before mutation: /graphs.php',
    'installed aggregate template fixture has its graph item cache',
    'installed graphs confirmation leaves all nine participants unchanged: 9',
    'installed graphs confirmation leaves all nine participants unchanged: 10',
    'installed graphs aggregation persists exact selected member and generated items: 9',
    'installed graphs aggregation persists exact selected member and generated items: 10',
    'installed graph malformed color refuses with all nine participants unchanged',
    'installed graph late generation refusal rolls back all nine participants',
    'installed graph editor renders persisted graph device and data source identities without mutation',
    'installed graph autocomplete returns exact persisted owned data source identity without mutation',
    'installed deleted graph editor refuses stale identity without mutation',
    'installed color synchronization reports genuine empty usage',
    'installed color synchronization regenerates actual template and standalone cohorts',
    'installed color cohort refusal rolls back every cohort of the template',
    'installed color discovery failure reports refusal instead of empty usage',
    'installed aggregate graph editor saves actual rendered settings and member identity',
    'installed aggregate graph malformed request refuses before all nine participant writes',
    'installed aggregate graph cache refusal preserves cache and reports saved title',
    'installed aggregate graph regeneration refusal preserves generated items and reports saved settings',
    'installed legacy aggregate and color page scenarios completed cleanup',
    'installed console page head is one unlabelled header landmark with a named logo and presentational menu: /link.php',
    'installed graph page head is one unlabelled header landmark: /graph_view.php',
    'installed general page head is one unlabelled header landmark without a user menu: /link.php',
    'installed general page head for headercontent is the navigation and title without a second document',
    'installed general page head with a plugin user menu names its logo and presents its menu table: /link.php',
)


class RenderedForm(HTMLParser):
    """Retain successful controls from the actual server-rendered legacy form.

    A browser's include/csrf.js adds the page's CSRF token to a same-origin POST
    form when it is submitted; the server no longer renders it. The page token
    comes from the page's csrf-token meta tag, or the session's last one for a
    partial (header=false) response that has no head.
    """

    def __init__(self, token=None):
        super().__init__()
        self.token = token
        self.method = None
        self.fields = {}
        self.forms = []
        self.current = None
        self.select = None
        self.options = []
        self.textarea = None
        self.disabled_options = False
        self.checkboxes = []
        self.checkbox_values = []
        self.links = []

    def control(self, name, value):
        if name in self.current:
            raise RuntimeError('Repeated successful form control requires explicit browser handling: ' + name)
        self.current[name] = value

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        name = attrs.get('name')
        if tag == 'a' and attrs.get('href') is not None:
            self.links.append(attrs['href'])
        if tag == 'input' and attrs.get('type') == 'checkbox' and name:
            self.checkboxes.append((name, 'disabled' in attrs))
            self.checkbox_values.append((name, attrs.get('value', ''), 'disabled' in attrs))
        if tag == 'meta' and attrs.get('name') == 'csrf-token' and attrs.get('content'):
            self.token = attrs['content']
        if tag == 'form':
            self.current = {}
            self.method = (attrs.get('method') or 'get').lower()
            return
        if self.current is None:
            return
        if tag == 'input' and name and 'disabled' not in attrs:
            kind = attrs.get('type', 'text')
            if kind not in ('button', 'submit', 'reset', 'file') and (
                    kind not in ('checkbox', 'radio') or 'checked' in attrs):
                self.control(name, attrs.get('value', 'on' if kind in ('checkbox', 'radio') else ''))
        elif tag == 'select' and name and 'disabled' not in attrs:
            if 'multiple' in attrs:
                raise RuntimeError('Multiple select requires explicit browser handling: ' + name)
            self.select = name
            self.options = []
        elif tag == 'optgroup' and self.select:
            self.disabled_options = 'disabled' in attrs
        elif tag == 'option' and self.select and not self.disabled_options and 'disabled' not in attrs:
            if 'value' not in attrs:
                raise RuntimeError('Implicit option value requires explicit browser handling: ' + self.select)
            self.options.append((attrs.get('value', ''), 'selected' in attrs))
        elif tag == 'textarea' and name and 'disabled' not in attrs:
            self.textarea = name
            self.control(name, '')

    def handle_data(self, data):
        if self.textarea:
            self.current[self.textarea] += data

    def handle_endtag(self, tag):
        if tag == 'select' and self.select:
            if self.options:
                self.control(self.select, next(
                    (value for value, selected in self.options if selected), self.options[0][0])
                )
            self.select = None
        elif tag == 'textarea':
            self.textarea = None
        elif tag == 'optgroup':
            self.disabled_options = False
        elif tag == 'form' and self.current is not None:
            has_symfony_token = any(key.endswith('[_token]') for key in self.current)
            if self.method == 'post' and self.token and '_csrf_token' not in self.current and not has_symfony_token:
                self.current['_csrf_token'] = self.token
            self.forms.append(self.current)
            self.current = None


class PageHead(HTMLParser):
    """Record the legacy page head landmark and the console menu's accessible names."""

    def __init__(self):
        super().__init__()
        self.heads = []
        self.navigation = 0
        self.menus = []
        self.logos = []

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if attrs.get('id') == 'cactiPageHead':
            self.heads.append((tag, attrs))
        if attrs.get('id') == 'navigation':
            self.navigation += 1
        elif tag == 'table' and self.navigation and len(self.menus) < self.navigation:
            # The first table inside #navigation holds draw_menu() and the logo.
            self.menus.append(attrs)
        if tag == 'a' and 'cactiLogo' in (attrs.get('class') or '').split():
            self.logos.append(attrs)


def verify_page_head(body, console_menu=None):
    """Return whether a full legacy page renders the header landmark contract.

    console_menu None checks only the landmark, False also requires the page
    to omit the menu, and True requires its presentational table and named logo.
    """
    head = PageHead()
    head.feed(body)
    landmark = len(head.heads) == 1 and head.heads[0][0] == 'header' and 'role' not in head.heads[0][1]
    if console_menu is None:
        return landmark
    if not console_menu:
        return landmark and head.navigation == 0
    return (landmark and head.navigation == 1 and len(head.menus) == 1
            and head.menus[0].get('role') == 'presentation' and len(head.logos) == 1
            and (head.logos[0].get('aria-label') or '').strip() != '')


def verify_page_heads(harness, session, check):
    """Render the console, graph and general page heads through real authenticated pages."""
    from permission_denied_scenarios import page
    console_link = 15000992
    tab_link = 15000993
    console_realm = 10000 + console_link
    tab_realm = 10000 + tab_link
    harness.sql(
        f"REPLACE INTO external_links (id, sortorder, enabled, contentfile, title, style, extendedstyle) VALUES "
        f"({console_link}, 1, 'on', 'index.html', 'Owned Console Link', 'CONSOLE', ''), "
        f"({tab_link}, 2, 'on', 'index.html', 'Owned Tab Link', 'TAB', '');"
        f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (1, {console_realm}), (1, {tab_realm});'
    )
    try:
        status, body, _ = page(session, f'/link.php?id={console_link}')
        check(status == 200 and verify_page_head(body, True),
              'installed console page head is one unlabelled header landmark with a named logo and presentational menu: /link.php')
        status, body, _ = page(session, '/graph_view.php?action=tree')
        check(status == 200 and verify_page_head(body),
              'installed graph page head is one unlabelled header landmark: /graph_view.php')
        status, body, _ = page(session, f'/link.php?id={tab_link}')
        check(status == 200 and verify_page_head(body, False),
              'installed general page head is one unlabelled header landmark without a user menu: /link.php')
        status, body, _ = page(session, f'/link.php?id={tab_link}&headercontent=1')
        check(status == 200 and '<html' not in body and "<div id='navBar' class='navBar'>" in body and '<title>' in body,
              'installed general page head for headercontent is the navigation and title without a second document')
    finally:
        harness.sql(
            f'DELETE FROM user_auth_realm WHERE realm_id IN ({console_realm}, {tab_realm});'
            f'DELETE FROM external_links WHERE id IN ({console_link}, {tab_link});'
        )


def request(session, path, fields=None):
    payload = urlencode(fields).encode() if fields is not None else None
    req = Request(session.base + path, data=payload, headers={'Origin': session.base} if payload is not None else {})
    try:
        response = session.opener.open(req, timeout=30)
    except HTTPError as error:
        response = error
    with response:
        body = response.read().decode('utf-8', errors='strict')
        status = response.status
    form = RenderedForm(session.token)
    form.feed(body)
    is_primary = lambda f: (
        'selected_items' in f
        or 'save_component_template' in f
        or 'save_component_graph' in f
        or any(key.endswith('[_token]') for key in f)
    )
    candidates = [f for f in form.forms if is_primary(f) or '_csrf_token' in f]
    if candidates:
        form.fields = next((f for f in candidates if is_primary(f)), candidates[0])
    if form.token:
        session.token = form.token
    return status, body, form.fields


def verify_list_selection(session, page, identifier, enabled, check):
    status, body, _ = request(session, '/app.php/graphing/graphs?rfilter=Owned%20HTTP')
    parsed = RenderedForm()
    parsed.feed(body)
    matches = [disabled for name, value, disabled in parsed.checkbox_values if name == 'id[]' and value == str(identifier)]
    check(status == 200 and matches == [not enabled],
          'installed legacy list selection ' + ('admits' if enabled else 'disables') + ' owned row: ' + page)


def confirmation(session, page, action, identifier, check, updates=None, enabled=True):
    verify_list_selection(session, page, identifier, enabled, check)
    status, body, form = request(session, page, {
        'action': 'actions', 'drp_action': str(action),
        'chk_' + str(identifier): 'on', '_csrf_token': session.token,
    })
    check(status == 200 and form.get('action') == 'actions'
          and form.get('drp_action') == str(action) and 'selected_items' in form
          and '_csrf_token' in form, 'legacy confirmation uses rendered selection and CSRF: ' + page)
    if updates:
        for name, value in updates.items():
            check(name in form, 'legacy submitted control is rendered: ' + name)
            form[name] = value
    return form


def bulk(session, page, action, identifier, check, updates=None, enabled=True):
    return request(session, page, confirmation(session, page, action, identifier, check, updates, enabled))


def color_sync_path(identifier):
    return '/app.php/graphing/color-templates/actions?' + urlencode([('action', 'sync'), ('ids[]', str(identifier))])


def color_sync_form(session, identifier):
    """Render the Symfony color template sync confirmation and return its form."""
    path = color_sync_path(identifier)
    status, body, _ = request(session, path)
    parsed = RenderedForm()
    parsed.feed(body)
    form = next((fields for fields in parsed.forms if 'color_template_action[selection]' in fields), None)
    if status != 200 or form is None:
        raise RuntimeError('Color template sync confirmation did not render: HTTP %d' % status)
    return path, form


def color_sync(session, identifier, form=None):
    """Post the sync form with the same-origin evidence Symfony's stateless CSRF needs."""
    path, rendered = color_sync_form(session, identifier) if form is None else (color_sync_path(identifier), form)
    request_ = Request(session.base + path, data=urlencode(rendered).encode(), headers={'Origin': session.base})
    try:
        response = session.opener.open(request_, timeout=120)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode('utf-8', errors='strict')


def template_snapshot(harness, identifier):
    return [harness.sql(query) for query in (
        f'SELECT * FROM aggregate_graph_templates WHERE id={identifier}',
        f'SELECT * FROM aggregate_graph_templates_graph WHERE aggregate_template_id={identifier}',
        f'SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id={identifier} '
        'ORDER BY graph_templates_item_id',
        f'SELECT * FROM aggregate_graphs WHERE aggregate_template_id={identifier} ORDER BY id',
        "SELECT name,value FROM settings WHERE name='time_last_change_aggregate_graph'",
    )]


def graph_snapshot(harness):
    """Observe all transaction participants independently through the fixture DB."""
    return [harness.sql('SELECT * FROM ' + table + ' ORDER BY ' + order) for table, order in (
        ('graph_local', 'id'), ('graph_templates_graph', 'id'),
        ('graph_templates_item', 'id'), ('aggregate_graphs', 'id'),
        ('aggregate_graphs_items', 'aggregate_graph_id,local_graph_id'),
        ('aggregate_graphs_graph_item', 'aggregate_graph_id,graph_templates_item_id'),
        ('cdef', 'id'), ('cdef_items', 'id'), ('settings', 'name'),
    )]


def graph_action_route(action):
    operation = 'create-aggregate-from-template' if int(action) == 10 else 'create-aggregate'
    return f'/app.php/graphing/graphs/actions/{operation}'


def graph_confirmation(harness, session, graph, action, check):
    verify_list_selection(session, '/graphs.php', graph, True, check)
    before = graph_snapshot(harness)
    route = graph_action_route(action)
    status, _, raw_form = request(session, f'{route}?id={graph}')
    form = {k: v for k, v in raw_form.items() if k.startswith('graph_action[')}
    check(status == 200 and form.get('graph_action[selection]') == str(graph)
          and 'graph_action[revisions]' in form and 'graph_action[title_format]' in form
          and 'graph_action[_token]' in form and graph_snapshot(harness) == before,
          'installed graphs confirmation leaves all nine participants unchanged: ' + str(action))
    return form


def verify_write_access(harness, session, page, form, realm, observe, check):
    """Refuse missing CSRF and a revoked real actor realm independently."""
    route = graph_action_route(9)
    graph = form['graph_action[selection]']
    before = observe()
    missing = dict(form)
    del missing['graph_action[_token]']
    status, _, _ = request(session, route, missing)
    check(status == 422 and observe() == before,
          'installed legacy write requires actual CSRF before mutation: ' + page)
    check(harness.sql(f'SELECT COUNT(*) FROM user_auth_realm WHERE user_id=1 '
                      f'AND realm_id={realm}').strip() == '1'
          and harness.sql('SELECT COUNT(*) FROM user_auth_group_members WHERE user_id=1').strip() == '0',
          'installed denied actor has an exact exclusively direct realm grant: ' + page)
    harness.sql(f'DELETE FROM user_auth_realm WHERE user_id=1 AND realm_id={realm}')
    try:
        status, _, _ = request(session, f'{route}?id={graph}')
        check(status == 403,
              'installed legacy read refuses the revoked actor realm: ' + page)
        status, _, _ = request(session, route, form)
        check(status == 403 and observe() == before,
              'installed legacy write refuses the revoked actor realm before mutation: ' + page)
    finally:
        harness.sql(f'INSERT INTO user_auth_realm(user_id,realm_id) VALUES (1,{realm})')
    status, _, _ = request(session, f'{route}?id={graph}')
    check(status == 200,
          'installed legacy restored actor realm admits its read control: ' + page)


def verify_graph_editor(harness, session, graph, host, check):
    """Read the real member editor and its persisted data-source choices."""
    sources = harness.rows("SELECT JSON_OBJECT('id',dtr.id,'local',dtr.local_data_id,"
                           "'name',dtd.name_cache,'source',dtr.data_source_name) "
                           "FROM graph_templates_item AS gti "
                           "JOIN data_template_rrd AS dtr ON dtr.id=gti.task_item_id "
                           "JOIN data_template_data AS dtd ON dtd.local_data_id=dtr.local_data_id "
                           f"WHERE gti.local_graph_id={graph} AND dtd.local_data_id>0 ORDER BY dtr.id")
    check(bool(sources), 'installed graph editor has independently persisted owned data sources')
    before = graph_snapshot(harness)
    status, body, raw_form = request(session, f'/graphs.php?action=graph_edit&id={graph}')
    form = {k: v for k, v in raw_form.items() if k.startswith('graph_edit[')}
    rendered = RenderedForm()
    rendered.feed(body)
    check(status == 200 and 'graph_edit[_token]' in form
          and 'graph_edit[revision]' in form
          and any(link.endswith(f'host.php?action=edit&id={host}') for link in rendered.links)
          and all(any(link.endswith(f"/graphing/data-sources/{source['local']}/edit") for link in rendered.links) for source in sources)
          and graph_snapshot(harness) == before,
          'installed graph editor renders persisted graph device and data source identities without mutation')
    source = sources[0]
    query = urlencode({'action': 'ajax_graph_items', 'host_id': str(host)})
    status, body, _ = request(session, '/graphs_items.php?' + query)
    label = source['name'] + ' (' + source['source'] + ')'
    check(status == 200
          and f'value="{source["id"]}"' in body
          and label in body
          and graph_snapshot(harness) == before,
          'installed graph autocomplete returns exact persisted owned data source identity without mutation')


def verify_graph_access(harness, session, graph, host, check):
    """The Graph Perms tabs must agree with authorization when only a group's device exception grants access."""
    user = group = 15000994
    name = 'Owned <b>Team</b>'
    harness.sql(f"INSERT INTO user_auth (id,username,policy_graphs,policy_hosts,policy_graph_templates) VALUES ({user},'owned-http-viewer',2,2,2);"
                f"INSERT INTO user_auth_group (id,name,enabled,policy_graphs,policy_hosts,policy_graph_templates) VALUES ({group},'{name}','on',2,2,2);"
                f'INSERT INTO user_auth_group_members (group_id,user_id) VALUES ({group},{user});')
    title = harness.sql(f'SELECT title_cache FROM graph_templates_graph WHERE local_graph_id={graph}').strip()
    pages = {
        'user': f'/app.php/administration/users/{user}/edit?' + urlencode({'tab': 'permsg', 'filter': title}),
        'group': f'/app.php/administration/user-groups/{group}/edit?' + urlencode({'tab': 'permsg', 'filter': title}),
    }
    try:
        for expected in ('Restricted', 'Granted'):
            if expected == 'Granted':
                harness.sql(f'INSERT INTO user_auth_group_perms (group_id,item_id,type) VALUES ({group},{host},3)')
            allowed = harness.php('-r', '$no_http_headers=true;require "include/global.php";'
                                  f'echo is_graph_allowed({graph},{user}) ? "Granted" : "Restricted";')
            check(allowed['exit'] == 0 and allowed['stdout'].strip().endswith(expected),
                  'installed graph authorization follows the group device exception: ' + expected)
            for kind, path in pages.items():
                status, body, _ = request(session, path)
                row = re.search(rf'<td>{graph}</td>.*?</tr>', body, re.DOTALL)
                check(status == 200 and row is not None and f'<summary>{expected}</summary>' in row[0]
                      and ('Granted By: Device:(Group/Owned &lt;b&gt;Team&lt;/b&gt;)' in row[0]) == (expected == 'Granted')
                      and '<b>' not in row[0],
                      f'installed {kind} graph permissions show the authorized access and its escaped reason: {expected}')
    finally:
        harness.sql(f'DELETE FROM user_auth_group_perms WHERE group_id={group};'
                    f'DELETE FROM user_auth_group_members WHERE group_id={group};'
                    f'DELETE FROM user_auth_group WHERE id={group};'
                    f'DELETE FROM user_auth WHERE id={user};')


def verify_graph_creation(harness, session, aggregate, color, check):
    """Submit the genuine standalone and template aggregation confirmations."""
    host = None
    created = []
    check(harness.sql("SELECT COUNT(*) FROM host WHERE description='Owned HTTP member'").strip() == '0',
          'installed graph member device identity is exclusively unused')
    try:
        result = harness.php('cli/add_device.php', '--description=Owned HTTP member', '--ip=snmp',
                             '--template=0', '--version=2', '--community=public', '--avail=none')
        check(result['exit'] == 0, 'installed graph member device uses actual CLI')
        host = int(harness.sql("SELECT id FROM host WHERE description='Owned HTTP member'").strip())
        result = harness.php('cli/add_datasource.php', '--host-id=' + str(host), '--data-template-id=1')
        check(result['exit'] == 0, 'installed graph member data source uses actual CLI')
        result = harness.php('cli/add_graphs.php', '--host-id=' + str(host), '--graph-type=cg',
                             '--graph-template-id=4')
        check(result['exit'] == 0, 'installed graph member uses actual graph CLI')
        graph = int(harness.sql(f'SELECT id FROM graph_local WHERE host_id={host} '
                                'AND graph_template_id=4').strip())
        check(int(harness.sql(f'SELECT COUNT(*) FROM graph_templates_item WHERE '
                              f'local_graph_id={graph} AND task_item_id>0').strip()) > 0,
              'installed graph member has persisted data source items')
        verify_graph_editor(harness, session, graph, host, check)
        verify_graph_access(harness, session, graph, host, check)
        for action in (9, 10):
            form = graph_confirmation(harness, session, graph, action, check)
            form['graph_action[title_format]'] = 'Owned HTTP aggregate ' + str(action)
            if action == 10:
                check(form.get('graph_action[aggregate_template_id]') == str(aggregate),
                      'installed template aggregation renders the owned matching template')
            else:
                verify_write_access(harness, session, '/graphs.php', form, 5,
                                    lambda: graph_snapshot(harness), check)
            status, body, _ = request(session, graph_action_route(action), form)
            rows = harness.rows("SELECT JSON_OBJECT('id',id,'local',local_graph_id,'template',"
                                "aggregate_template_id) FROM aggregate_graphs WHERE title_format="
                                "'Owned HTTP aggregate " + str(action) + "'")
            if status != 200 or len(rows) != 1 or 'Action outcome is uncertain' in body:
                # check() prints only its marker; say which part refused and what the application logged.
                print(f'aggregation {action}: HTTP {status}, {len(rows)} aggregate rows, '
                      f'refused={"Action outcome is uncertain" in body}', flush=True)
                print(harness.command('tail', '-n', '30', '/var/www/html/log/cacti.log')['stdout'], flush=True)
            check(status == 200 and len(rows) == 1 and 'Action outcome is uncertain' not in body,
                  'installed graphs aggregation admits real rendered selection: ' + str(action))
            row = rows[0]
            created.append((int(row['id']), int(row['local'])))
            check(int(row['template']) == (aggregate if action == 10 else 0)
                  and harness.sql(f"SELECT local_graph_id FROM aggregate_graphs_items WHERE "
                                  f"aggregate_graph_id={row['id']} ORDER BY sequence").strip() == str(graph)
                  and int(harness.sql(f"SELECT COUNT(*) FROM graph_templates_item WHERE "
                                      f"local_graph_id={row['local']}").strip()) > 0,
                  'installed graphs aggregation persists exact selected member and generated items: ' + str(action))
        form = graph_confirmation(harness, session, graph, 9, check)
        form['graph_action[title_format]'] = 'Owned HTTP unrelated aggregate'
        status, body, _ = request(session, graph_action_route(9), form)
        unrelated = harness.rows("SELECT JSON_OBJECT('id',id,'local',local_graph_id) FROM aggregate_graphs "
                                 "WHERE title_format='Owned HTTP unrelated aggregate'")
        check(status == 200 and len(unrelated) == 1 and 'Action outcome is uncertain' not in body,
              'installed color scope control creates an actual unrelated standalone aggregate')
        created.append((int(unrelated[0]['id']), int(unrelated[0]['local'])))
        verify_aggregate_graph_save(harness, session, created[0], color, check)
        verify_color_cohorts(harness, session, aggregate, color, created, check)
        form = graph_confirmation(harness, session, graph, 9, check)
        malformed = dict(form)
        del malformed['graph_action[aggregate_order_type]']
        malformed['graph_action[aggregate_order_type][nested]'] = '2'
        before = graph_snapshot(harness)
        status, _, _ = request(session, graph_action_route(9), malformed)
        check(status == 422 and graph_snapshot(harness) == before,
              'installed graph malformed color refuses with all nine participants unchanged')
        form = graph_confirmation(harness, session, graph, 9, check)
        form['graph_action[title_format]'] = 'Owned HTTP rejected aggregate'
        before = graph_snapshot(harness)
        harness.sql("CREATE TRIGGER owned_http_graph_refusal BEFORE INSERT ON graph_templates_item "
                    "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned HTTP late refusal'")
        try:
            status, body, _ = request(session, graph_action_route(9), form)
            check(status == 502 and 'Action outcome is uncertain' in body
                  and graph_snapshot(harness) == before,
                  'installed graph late generation refusal rolls back all nine participants')
        finally:
            harness.sql('DROP TRIGGER owned_http_graph_refusal')
    finally:
        for identifier, local in created:
            result = harness.php('-r', '$no_http_headers=true;require "include/global.php";'
                                 'require_once "lib/api_graph.php";$ids=[' + str(local) + '];'
                                 'api_delete_graphs($ids,2);')
            check(result['exit'] == 0 and harness.sql(f'SELECT COUNT(*) FROM graph_local WHERE id={local}').strip() == '0'
                  and harness.sql(f'SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id={local}').strip() == '0',
                  'installed owned aggregate graph cleanup uses actual API')
            if (identifier, local) == created[0]:
                before = graph_snapshot(harness)
                status, _, _ = request(session, f'/graphs.php?action=graph_edit&id={local}')
                check(status == 404 and graph_snapshot(harness) == before,
                      'installed deleted graph editor refuses stale identity without mutation')
            harness.sql(f'DELETE FROM aggregate_graphs_graph_item WHERE aggregate_graph_id={identifier};'
                        f'DELETE FROM aggregate_graphs_items WHERE aggregate_graph_id={identifier};'
                        f'DELETE FROM aggregate_graphs WHERE id={identifier};')
        if host is not None:
            result = harness.php('cli/remove_device.php', '--id=' + str(host), '--confirm')
            check(result['exit'] == 0 and harness.sql(
                f'SELECT COUNT(*) FROM host WHERE id={host}').strip() == '0',
                'installed owned graph member device cleanup completes')


def verify_aggregate_graph_save(harness, session, graph, color, check):
    identifier, local = graph
    route = f'/app.php/graphing/aggregates/{local}/edit'

    def edit():
        status, _, form = request(session, f'/aggregate_graphs.php?action=edit&tab=details&id={local}')
        fields = {k: v for k, v in form.items() if k.startswith('aggregate_graph_edit[')}
        check(status == 200 and 'aggregate_graph_edit[_token]' in fields
              and 'aggregate_graph_edit[title_format]' in fields,
              'installed aggregate graph edit uses actual persisted graph controls')
        return fields

    form = edit()
    form['aggregate_graph_edit[gprint_prefix]'] = 'Owned HTTP saved'
    # Save requires a totaled item: the old page kept its button disabled until one was ticked.
    item = int(re.search(r'\[items\]\[(\d+)\]\[color_template\]', ' '.join(form))[1])
    form[f'aggregate_graph_edit[items][{item}][total]'] = '1'
    status, body, _ = request(session, route, form)
    check(status == 200 and 'could not be regenerated' not in body
          and harness.sql(f'SELECT gprint_prefix FROM aggregate_graphs WHERE id={identifier}').strip()
          == 'Owned HTTP saved'
          and harness.sql(f'SELECT item_total FROM aggregate_graphs_graph_item WHERE aggregate_graph_id={identifier} '
                          f'AND graph_templates_item_id={item}').strip() == 'on'
          and harness.sql(f'SELECT COUNT(*) FROM aggregate_graphs_items WHERE aggregate_graph_id={identifier}').strip() == '1',
          'installed aggregate graph editor saves actual rendered settings and member identity')
    form = edit()
    field = next(name for name in form if '[color_template]' in name)
    malformed = dict(form)
    del malformed[field]
    malformed[field + '[nested]'] = '2'
    before = graph_snapshot(harness)
    status, body, _ = request(session, route, malformed)
    check(status == 422 and graph_snapshot(harness) == before,
          'installed aggregate graph malformed request refuses before all nine participant writes')
    form = edit()
    form['aggregate_graph_edit[title_format]'] = 'Owned HTTP saved before cache refusal'
    form[field] = str(color)
    cache_before = harness.sql(f'SELECT * FROM aggregate_graphs_graph_item WHERE '
                               f'aggregate_graph_id={identifier} ORDER BY graph_templates_item_id')
    title_before = harness.sql(f'SELECT title_format FROM aggregate_graphs WHERE id={identifier}').strip()
    harness.sql("CREATE TRIGGER owned_http_graph_cache_refusal BEFORE INSERT ON aggregate_graphs_graph_item "
                "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned HTTP graph cache refusal'")
    try:
        status, body, _ = request(session, route, form)
        check(status == 502 and harness.sql(f'SELECT * FROM aggregate_graphs_graph_item WHERE aggregate_graph_id={identifier} '
                                            'ORDER BY graph_templates_item_id') == cache_before
              and harness.sql(f'SELECT title_format FROM aggregate_graphs WHERE id={identifier}').strip() == title_before,
              'installed aggregate graph cache refusal preserves cache and reports saved title')
    finally:
        harness.sql('DROP TRIGGER owned_http_graph_cache_refusal')
    form = edit()
    form['aggregate_graph_edit[gprint_prefix]'] = 'Owned HTTP saved before regeneration refusal'
    items_before = harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={local} ORDER BY id')
    prefix_before = harness.sql(f'SELECT gprint_prefix FROM aggregate_graphs WHERE id={identifier}').strip()
    harness.sql(f"DELIMITER $$\nCREATE TRIGGER owned_http_graph_save_refusal BEFORE INSERT ON graph_templates_item "
                f"FOR EACH ROW BEGIN IF NEW.local_graph_id={local} THEN SIGNAL SQLSTATE '45000' "
                "SET MESSAGE_TEXT='Owned HTTP graph save refusal'; END IF; END$$\nDELIMITER ;")
    try:
        status, body, _ = request(session, route, form)
        check(status == 502 and harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={local} ORDER BY id') == items_before
              and harness.sql(f'SELECT gprint_prefix FROM aggregate_graphs WHERE id={identifier}').strip() == prefix_before,
              'installed aggregate graph regeneration refusal preserves generated items and reports saved settings')
    finally:
        harness.sql('DROP TRIGGER owned_http_graph_save_refusal')


def verify_color_cohorts(harness, session, aggregate, color, created, check):
    """Exercise both real synchronization cohorts and the documented partial outcome."""
    standalone = created[0][0]
    other_color = color + 1
    harness.sql(f"INSERT INTO color_templates(color_template_id,name) VALUES ({other_color},'Owned HTTP unrelated color');"
                f'UPDATE aggregate_graphs_graph_item SET color_template={other_color} '
                f'WHERE aggregate_graph_id={created[2][0]};')
    unrelated_before = harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[2][1]} ORDER BY id')
    harness.sql(f'INSERT INTO color_template_items(color_template_id,color_id,sequence) '
                f'VALUES ({color},4,1);'
                f'UPDATE aggregate_graph_templates_item SET color_template={color} '
                f'WHERE aggregate_template_id={aggregate};'
                f'UPDATE aggregate_graphs_graph_item SET color_template={color} '
                f'WHERE aggregate_graph_id={standalone};')
    status, body = color_sync(session, color)
    check(status == 200 and 'had 1 Aggregate Templates pushed out and 1 Non-Templated Aggregates' in body
          and all(int(harness.sql(f'SELECT COUNT(*) FROM graph_templates_item WHERE '
                                 f'local_graph_id={local} AND color_id=4').strip()) > 0
                  for _, local in created[:2])
          and harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[2][1]} ORDER BY id') == unrelated_before,
          'installed color synchronization regenerates actual template and standalone cohorts')
    before_standalone = harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[0][1]} ORDER BY id')
    before_template = harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[1][1]} ORDER BY id')
    harness.sql(f"DELIMITER $$\nCREATE TRIGGER owned_http_color_refusal BEFORE INSERT ON graph_templates_item "
                f"FOR EACH ROW BEGIN IF NEW.local_graph_id={created[0][1]} THEN "
                "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned HTTP second cohort refusal'; END IF; END$$\nDELIMITER ;")
    try:
        status, body = color_sync(session, color)
        # One worker transaction covers both cohorts of a template.
        check(status == 502 and 'synchronization failed. Some aggregates may already have been updated' in body
              and harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[0][1]} ORDER BY id') == before_standalone
              and harness.sql(f'SELECT * FROM graph_templates_item WHERE local_graph_id={created[1][1]} ORDER BY id') == before_template,
              'installed color cohort refusal rolls back every cohort of the template')
    finally:
        harness.sql('DROP TRIGGER owned_http_color_refusal')
    # A same-name checked discovery must fail, rather than report a legitimately unused template.
    _, form = color_sync_form(session, color)
    harness.sql('RENAME TABLE aggregate_graph_templates_item TO owned_http_template_cache')
    try:
        status, body = color_sync(session, color, form)
        check(status == 502 and 'had no Aggregate Templates or Graphs' not in body,
              'installed color discovery failure reports refusal instead of empty usage')
    finally:
        harness.sql('RENAME TABLE owned_http_template_cache TO aggregate_graph_templates_item')


def verify_cdef_legacy_pages(harness, session, check):
    """Use only this disposable installed stack; leave no surviving owned records."""
    color = 15000901
    aggregate = 15000901
    check(harness.sql(f'SELECT COUNT(*) FROM aggregate_graph_templates WHERE id={aggregate}').strip() == '0'
          and harness.sql(f'SELECT COUNT(*) FROM color_templates WHERE color_template_id IN ({color},{color+1})').strip() == '0',
          'installed legacy page fixture identities are exclusively unused')
    try:
        for page in ('/color_templates.php', '/graphs.php', '/aggregate_graphs.php'):
            status, body, _ = request(session, page)
            check(status == 200 and 'login_username' not in body,
                  'installed legacy page authenticates real cookie: ' + page)
        verify_page_heads(harness, session, check)
        graph_template = 4
        check(int(harness.sql('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id=0 '
                              'AND graph_template_id=4').strip()) > 1,
              'installed graph template fixture uses actual member-compatible items')
        # The settings are the ones the editor saves for "keep graph type, no totals, no reordering";
        # values outside the editor's choices make graph generation build an incomplete statement.
        harness.sql(f"INSERT INTO aggregate_graph_templates(id,name,graph_template_id,gprint_prefix,"
                    f"graph_type,total,total_type,total_prefix,order_type,user_id) VALUES "
                    f"({aggregate},'Owned HTTP aggregate',{graph_template},'',0,1,1,'',1,1);"
                    f"INSERT INTO aggregate_graph_templates_graph(aggregate_template_id) VALUES ({aggregate});")
        # The graph item cache the editor's save writes is seeded here, nothing skipped; the editor and its refusals are proved by the route tests and the native worker test.
        harness.sql(f"INSERT INTO aggregate_graph_templates_item(aggregate_template_id,graph_templates_item_id,sequence,color_template,item_skip,item_total) "
                    f"SELECT {aggregate},id,sequence,0,'','on' FROM graph_templates_item WHERE local_graph_id=0 AND graph_template_id={graph_template}")
        check(int(harness.sql(
            f'SELECT COUNT(*) FROM aggregate_graph_templates_item WHERE aggregate_template_id={aggregate}').strip()) > 0,
            'installed aggregate template fixture has its graph item cache')
        check(harness.sql(f"SELECT COUNT(*) FROM aggregate_graph_templates_item WHERE "
                          f"aggregate_template_id={aggregate} AND item_skip='on'").strip() == '0',
              'installed aggregate template fixture items are not skipped')
        harness.sql(f"INSERT INTO color_templates(color_template_id,name) VALUES ({color},'Owned HTTP color');")
        status, body = color_sync(session, color)
        check(status == 200 and 'had no Aggregate Templates or Graphs' in body,
              'installed color synchronization reports genuine empty usage')
        verify_graph_creation(harness, session, aggregate, color, check)
        check(int(harness.sql(f'SELECT COUNT(*) FROM color_templates WHERE color_template_id={color}').strip()) == 1,
              'installed color synchronization preserves actual color identity')
    finally:
        harness.sql(f'DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id={aggregate};'
                    f'DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id={aggregate};'
                    f'DELETE FROM aggregate_graph_templates WHERE id={aggregate};'
                    f'DELETE FROM color_template_items WHERE color_template_id IN ({color},{color+1});'
                    f'DELETE FROM color_templates WHERE color_template_id IN ({color},{color+1});')
    check(harness.sql(f'SELECT COUNT(*) FROM aggregate_graph_templates WHERE id={aggregate}').strip() == '0'
          and harness.sql(f'SELECT COUNT(*) FROM color_templates WHERE color_template_id IN ({color},{color+1})').strip() == '0',
          'installed legacy aggregate and color page scenarios completed cleanup')
