# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Tree settings, the editing lock, bulk actions and list order through Symfony over HTTP."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
import re

from device_edit_scenarios import Inputs
from harness import Session

BASE = '/app.php/graphing/trees'


def verify_trees(harness, session, user_id, check):
    marker = 'symfony-tree-' + harness.sql('SELECT COALESCE(MAX(id),0)+100 FROM graph_tree').strip()
    created = []
    prior_order = harness.rows("SELECT JSON_OBJECT('id',id,'sequence',sequence) FROM graph_tree")
    prior_policy = harness.sql(f'SELECT policy_trees FROM user_auth WHERE id={user_id}').strip()

    def fetch(path, fields=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def form(path, prefix, form_id=None):
        status, body, _ = fetch(path)
        if form_id is not None:
            match = re.search(r'<form id="%s".*?</form>' % re.escape(form_id), body, re.S)
            body = match.group(0) if match else ''
        parser = Inputs()
        parser.feed(body)
        fields = {name: value for name, value in parser.fields.items() if name.startswith(prefix + '[')}
        check(status == 200 and prefix + '[_token]' in fields, 'tree form renders a CSRF token: ' + path + ' ' + prefix)
        return fields

    def failure(status, url, body):
        # The response is shown only when a check fails; the page text explains a 4xx or 5xx.
        return ': %d %s %s' % (status, urlsplit(url).path, re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body))[-400:])

    def scalar(query):
        return harness.sql(query).strip()

    def row(ident):
        return scalar(f"SELECT CONCAT_WS('|', name, enabled, locked, sort_type, user_id, modified_by) FROM graph_tree WHERE id={ident}")

    try:
        anonymous = Session(harness.base)
        for path in (BASE + '/new', BASE + '/1/edit', BASE + '/actions/delete?ids[]=1'):
            check(fetch(path, client=anonymous)[0] == 401, 'tree anonymous refusal: ' + path)
        check(fetch(BASE + '/1/lock', {'graph_tree_lock[_token]': 'x'}, client=anonymous)[0] == 401, 'tree anonymous lock refused')

        # Old tree.php links reach Symfony: the list keeps a bookmark's filters unless it clears them, and a new tree opens the new form.
        for legacy, expected in (('/tree.php?filter=alpha&rows=50&page=2&header=false', BASE + '?filter=alpha&rows=50&page=2'),
                                 ('/tree.php?clear=true&filter=alpha', BASE), ('/tree.php?action=edit', BASE + '/new')):
            status, body, url = fetch(legacy)
            moved = urlsplit(url)
            check(status == 200 and moved.path + ('?' + moved.query if moved.query else '') == expected,
                  'legacy tree link forwards to Symfony: ' + legacy + ('' if status == 200 else failure(status, url, body)) + ' -> ' + url)

        # An untouched creation form is a validation error, not a tree.
        before = scalar('SELECT COUNT(*) FROM graph_tree')
        fields = form(BASE + '/new', 'graph_tree')
        check(fetch(BASE + '/new', fields)[0] == 422 and scalar('SELECT COUNT(*) FROM graph_tree') == before, 'an untouched tree form saves nothing')
        last = int(scalar('SELECT COALESCE(MAX(sequence),0) FROM graph_tree'))
        status, body, url = fetch(BASE + '/new', fields | {'graph_tree[name]': marker, 'graph_tree[sort_type]': '1'})
        ident = int(scalar(f"SELECT COALESCE(MAX(id),0) FROM graph_tree WHERE name='{marker}'"))
        if ident:
            created.append(ident)
        saved = (status == 200 and urlsplit(url).path == f'{BASE}/{ident}/edit' and 'saved=1' in url
                 and row(ident) == f'{marker}||0|1|{user_id}|{user_id}'
                 and scalar(f'SELECT sequence FROM graph_tree WHERE id={ident}') == str(last + 1))
        check(saved, 'a new tree is saved unpublished, owned by its creator, at the end of the list' + ('' if saved else failure(status, url, body)))

        # The settings stay read-only until the editor takes the lock.
        fields = form(f'{BASE}/{ident}/edit', 'graph_tree')
        status, body, _ = fetch(f'{BASE}/{ident}/edit', fields | {'graph_tree[name]': marker + ' renamed', 'graph_tree[sort_type]': '1'})
        check(status == 409 and row(ident).startswith(marker + '|'), 'saving an unlocked tree is refused: %d' % status)
        lock = form(f'{BASE}/{ident}/edit', 'graph_tree_lock')
        status, _, url = fetch(f'{BASE}/{ident}/lock', lock)
        check(status == 200 and urlsplit(url).path == f'{BASE}/{ident}/edit' and row(ident) == f'{marker}||1|1|{user_id}|{user_id}',
              'Edit Tree takes the lock for this account')

        # A header that inherits the tree's sorting, with branches out of order: the save sorts them through the legacy worker.
        harness.sql(f"INSERT INTO graph_tree_items (parent, position, graph_tree_id, title, sort_children_type) VALUES (0, 1, {ident}, '{marker} header', 0)")
        header = scalar(f"SELECT id FROM graph_tree_items WHERE graph_tree_id={ident} AND parent=0")
        harness.sql(f"INSERT INTO graph_tree_items (parent, position, graph_tree_id, title) VALUES ({header}, 1, {ident}, 'b'), ({header}, 2, {ident}, 'c'), ({header}, 3, {ident}, 'a')")
        fields = form(f'{BASE}/{ident}/edit', 'graph_tree')
        status, body, url = fetch(f'{BASE}/{ident}/edit', fields | {'graph_tree[name]': marker, 'graph_tree[sort_type]': '2', 'graph_tree[enabled]': '1'})
        order = scalar(f'SELECT GROUP_CONCAT(title ORDER BY position) FROM graph_tree_items WHERE parent={header}')
        sorted_ok = status == 200 and 'saved=1' in url and row(ident) == f'{marker}|on|1|2|{user_id}|{user_id}' and order == 'a,b,c'
        check(sorted_ok, 'saving a new sorting type publishes the tree and sorts its inheriting branches'
              + ('' if sorted_ok else ': ' + order + failure(status, url, body)))

        # A form opened before another change is stale.
        stale = form(f'{BASE}/{ident}/edit', 'graph_tree')
        harness.sql(f"UPDATE graph_tree SET name='{marker} concurrent' WHERE id={ident}")
        check(fetch(f'{BASE}/{ident}/edit', stale | {'graph_tree[name]': marker, 'graph_tree[sort_type]': '2'})[0] == 409
              and row(ident).startswith(marker + ' concurrent|'), 'a stale tree form is refused')

        # Tree permissions apply to the settings and every write, as is_tree_allowed() does for graph view.
        lock = form(f'{BASE}/{ident}/edit', 'graph_tree_lock')
        harness.sql(f'UPDATE user_auth SET policy_trees=2 WHERE id={user_id}')
        try:
            check(fetch(f'{BASE}/{ident}/edit')[0] == 403 and fetch(f'{BASE}/{ident}/unlock', lock)[0] == 403
                  and fetch(f'{BASE}/actions/unlock?ids[]={ident}')[0] == 403 and row(ident).split('|')[2] == '1',
                  'a tree outside the account\'s tree permissions is refused')
        finally:
            harness.sql(f'UPDATE user_auth SET policy_trees={int(prior_policy or 1)} WHERE id={user_id}')

        # Bulk actions confirm the selection, then apply it.
        for operation, expected in (('unpublish', '|1'), ('publish', 'on|1'), ('unlock', 'on|0')):
            fields = form(f'{BASE}/actions/{operation}?ids[]={ident}', 'graph_tree_action')
            status, _, url = fetch(f'{BASE}/actions/{operation}?ids[]={ident}', fields)
            check(status == 200 and urlsplit(url).path == BASE and '|'.join(row(ident).split('|')[1:3]) == expected,
                  'tree bulk %s applies: %s' % (operation, row(ident)))

        # The arrows move the tree past its neighbour in display order; a stale position is refused.
        listing = f'{BASE}?rows=5000&sort_column=sequence&sort_direction=ASC'
        move = form(listing, 'graph_tree_order', f'tree-move-{ident}-up')
        neighbour = scalar(f'SELECT id FROM graph_tree WHERE id<>{ident} ORDER BY sequence DESC, id DESC LIMIT 1')
        status, _, _ = fetch(f'{BASE}/{ident}/move/up', move)
        check(status == 200 and scalar(f'SELECT id FROM graph_tree ORDER BY sequence DESC, id DESC LIMIT 1') == neighbour,
              'moving a tree up swaps it with the tree above')
        check(fetch(f'{BASE}/{ident}/move/up', move)[0] == 409, 'a move from a stale position is refused')

        # Delete removes the tree and its items.
        fields = form(f'{BASE}/actions/delete?ids[]={ident}', 'graph_tree_action')
        status, _, _ = fetch(f'{BASE}/actions/delete?ids[]={ident}', fields)
        check(status == 200 and scalar(f'SELECT COUNT(*) FROM graph_tree WHERE id={ident}') == '0'
              and scalar(f'SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={ident}') == '0', 'deleting a tree removes its items')

        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=4')
        try:
            check(fetch(BASE + '/new')[0] == 403 and fetch(BASE + '/1/edit')[0] == 403, 'Trees realm revocation refuses the editor')
        finally:
            harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 4)')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 4)')
        harness.sql(f'UPDATE user_auth SET policy_trees={int(prior_policy or 1)} WHERE id={user_id}')
        for ident in created:
            harness.sql(f'DELETE FROM graph_tree_items WHERE graph_tree_id={ident}')
            harness.sql(f'DELETE FROM graph_tree WHERE id={ident}')
        for prior in prior_order:
            harness.sql(f"UPDATE graph_tree SET sequence={int(prior['sequence'])} WHERE id={int(prior['id'])}")
