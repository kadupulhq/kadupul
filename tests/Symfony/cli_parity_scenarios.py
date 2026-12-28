# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Run each frozen original and its shim against the same database and compare."""
from pathlib import Path
import re
import shlex

ROOT = '/var/www/html'
QUIET = 'KADUPUL_CLI_QUIET_DEPRECATION=1'
ORIGINAL = 'tests/Fixtures/legacy-cli/analyze_database.php'
SHIM = 'cli/analyze_database.php'
COMPLETE = 'ANALYSIS STATS: Analyzing Kadupul Tables Complete'
TREE_CHECKS = [
    'tree CLI creates a node under an existing header in its tree',
    'tree CLI permits root placement',
    'tree CLI rejects a nonexistent parent without inserting a node',
    'tree CLI rejects a parent from another tree without inserting a node',
    'tree CLI rejects a graph item as a parent without inserting a node',
    'tree CLI rejects host site and empty header parents without writes',
    'tree CLI rejects missing tree and malformed parent grammar without writes',
    'tree CLI stores the complete site identity without a copied title',
    'tree CLI site placement preserves a valid header and rejects duplicates',
    'site tree nodes render renamed site identity and current devices',
    'tree CLI rejects invalid site identity with a diagnostic and no writes',
    'tree API rejects all non-header parents and preserves rejected updates',
    'authenticated graph tree placement renders its selected graph and destination',
    'authenticated graph tree placement rejects a foreign parent without writes',
    'authenticated graph tree placement admits one graph under a valid header',
    'automation tree placement rejects a host parent without writes',
    'automation tree placement admits one host under a valid header',
]
# Only the wall-clock time of day may differ between two runs; the date
# layout and its separator come from settings and are compared as written.
CLOCK = re.compile(r'^(\S+) \d{2}:\d{2}:\d{2} - ')

# (label, arguments, allowed difference). Only argument sets the original
# accepts belong here; --as exists only in the shim and is checked on its own.
CASES = [
    ('analyze', [], None),
    ('analyze debug', ['-d'], None),
    ('analyze local on the primary', ['--local'], None),
    ('analyze version', ['--version'], 'copyright year only'),
    ('analyze help', ['-h'], None),
    ('analyze invalid flag', ['--bogus'], 'version line before the error'),
]


def run(harness, script, arguments, env=QUIET):
    # Quoted, so a table name with a backtick reaches PHP as typed.
    command = f"cd {ROOT} && {env} php {script} " + ' '.join(shlex.quote(argument) for argument in arguments)
    return harness.command('sh', '-c', command)


def normalise(text):
    return re.sub(r'Copyright \(C\) 2004-\d{4}', 'Copyright (C) 2004-YEAR', text)


def install_original(harness, fixture=ORIGINAL):
    # The image leaves tests/ out of its build context, so the frozen copy is
    # placed at the path its relative require expects.
    source = Path(__file__).resolve().parents[2] / fixture
    harness.command('mkdir', '-p', f'{ROOT}/{Path(fixture).parent}', check=True)
    harness.compose('cp', str(source), f'web:{ROOT}/{fixture}')


def log_lines(harness):
    return harness.command('cat', f'{ROOT}/log/cacti.log', check=True)['stdout'].splitlines()


def clock_free(lines, marker):
    return [CLOCK.sub(r'\1 HH:MM:SS - ', line) for line in lines if marker in line]


def save_settings(harness, predicate="name='admin_user'"):
    # Batch mode escapes tabs, newlines and backslashes. Read both columns as hex
    # so absent rows, empty strings and escaped characters all round-trip.
    rows = harness.sql(f"SELECT HEX(name), HEX(value) FROM settings WHERE {predicate}")
    return predicate, [tuple(row.split('\t')) for row in rows.splitlines()]


def restore_settings(harness, snapshot):
    predicate, rows = snapshot
    inserts = []
    for name, value in rows:
        if not all(re.fullmatch(r'(?:[0-9A-F]{2})*', part) for part in (name, value)):
            raise ValueError('Invalid saved setting bytes')
        inserts.append(f"INSERT INTO settings (name,value) VALUES (UNHEX('{name}'),UNHEX('{value}'));")
    harness.sql(f"DELETE FROM settings WHERE {predicate};" + ''.join(inserts))


def verify_collector(harness, check):
    """Exercise both routes using a separate primary schema on the disposable database."""
    config = f'{ROOT}/include/config.php'
    primary = 'kadupulanalyzemain'
    harness.sql(f'CREATE DATABASE {primary} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    try:
        harness.sql(f"GRANT SELECT, INSERT ON {primary}.* TO 'cactiuser'@'%'")
        try:
            harness.compose('exec', '-T', 'db', 'bash', '-ec',
                            'set -o pipefail; export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; '
                            f'mariadb-dump -uroot cacti | mariadb -uroot {primary}')
            harness.sql(f'CREATE TABLE {primary}.analyze_primary_only (id INT PRIMARY KEY)')
            backup = harness.command('mktemp', check=True)['stdout'].strip()
            try:
                harness.command('cp', config, backup, check=True)
            except Exception:
                harness.command('unlink', backup, check=True)
                raise
            try:
                # Reuse the fixture connection settings without copying credentials into the test.
                override = f"""
$poller_id = 2;
$rdatabase_default = '{primary}';
$rdatabase_type = $database_type;
$rdatabase_hostname = $database_hostname;
$rdatabase_port = $database_port;
$rdatabase_username = $database_username;
$rdatabase_password = $database_password;
"""
                harness.command('php', '-r', 'exit(file_put_contents($argv[1], $argv[2], FILE_APPEND) === false ? 1 : 0);',
                                config, override, check=True)
                for target, args in [('Main', []), ('Local', ['--local'])]:
                    original = run(harness, ORIGINAL, args)
                    shim = run(harness, SHIM, args)
                    # The frozen script names the local schema in SHOW TABLES even after switching.
                    # The shim enumerates the selected schema, so only its primary run sees the extra table.
                    marker = "NOTE: Analyzing Table -> 'analyze_primary_only' Successful\n"
                    expected = 1 if target == 'Main' else 0
                    check(shim['exit'] == original['exit'] == 0 and shim['stderr'] == original['stderr'] == ''
                          and f'NOTE: Repairing Tables for {target} Database\n' in shim['stdout']
                          and "NOTE: Analyzing Table -> 'settings' Successful\n" in shim['stdout']
                          and shim['stdout'].count(marker) == expected
                          and shim['stdout'].replace(marker, '') == original['stdout'],
                          f'analyze collector selects the {target} database')
            finally:
                harness.command('cp', backup, config, check=True)
                harness.command('unlink', backup, check=True)
        finally:
            harness.sql(f"REVOKE SELECT, INSERT ON {primary}.* FROM 'cactiuser'@'%'")
    finally:
        harness.sql(f'DROP DATABASE {primary}')


def verify_cli_parity(harness, check):
    install_original(harness)
    admin = harness.sql("SELECT id FROM user_auth WHERE username='admin'").strip()
    saved = save_settings(harness)
    try:
        sample = '615C6209630A640D65'
        harness.sql(f"REPLACE INTO settings (name,value) VALUES ('admin_user',UNHEX('{sample}'))")
        probe = save_settings(harness)
        harness.sql("DELETE FROM settings WHERE name='admin_user'")
        restore_settings(harness, probe)
        check(harness.sql("SELECT HEX(value) FROM settings WHERE name='admin_user'").strip() == sample,
              'CLI settings restore backslashes and control characters byte for byte')

        # With no --as the command acts as settings.admin_user, as the web
        # installer records it, so every shim case needs that row.
        harness.sql(f"REPLACE INTO settings (name,value) VALUES ('admin_user','{admin}')")
        verify_cases(harness, check)
        verify_collector(harness, check)
        verify_shim_only(harness, check)
        verify_absent_admin_user(harness, check, admin)
    finally:
        restore_settings(harness, saved)


def verify_tree_cli(harness, check):
    """Verify tree node creation rejects invalid tree and parent references."""
    prefix = 'kadupul-cli-parent-check'
    host_id = None
    old_host_site = None
    old_host_disabled = None
    site_id = None
    placement_graph = None
    parent_graph = None
    harness.sql(f"DELETE FROM graph_tree_items WHERE graph_tree_id IN (SELECT id FROM graph_tree WHERE name LIKE '{prefix}-%'); "
                f"DELETE FROM graph_tree WHERE name LIKE '{prefix}-%';")
    try:
        host = harness.sql('SELECT id, site_id, disabled, description FROM host ORDER BY id LIMIT 1').strip().split('\t')
        host_id, old_host_site, old_host_disabled, description = host
        site_name = prefix + '-site'
        harness.sql(f"DELETE FROM sites WHERE name = '{site_name}'; INSERT INTO sites (name) VALUES ('{site_name}')")
        site_id = int(harness.sql(f"SELECT id FROM sites WHERE name = '{site_name}'").strip())
        harness.sql(f"UPDATE host SET site_id = {site_id}, disabled = '' WHERE id = {host_id}")

        harness.sql(f"INSERT INTO graph_tree (name, sort_type) VALUES ('{prefix}-one', 1), ('{prefix}-two', 1)")
        tree_one = int(harness.sql(f"SELECT id FROM graph_tree WHERE name = '{prefix}-one'").strip())
        tree_two = int(harness.sql(f"SELECT id FROM graph_tree WHERE name = '{prefix}-two'").strip())
        harness.sql(f"INSERT INTO graph_tree_items (graph_tree_id, parent, title) VALUES ({tree_one}, 0, 'parent-one'), ({tree_two}, 0, 'parent-two')")
        parent_graph = int(harness.sql(f'INSERT INTO graph_local (host_id) VALUES ({host_id}); SELECT LAST_INSERT_ID()').strip())
        harness.sql(f"INSERT INTO graph_tree_items (graph_tree_id, parent, local_graph_id) VALUES ({tree_one}, 0, {parent_graph})")
        parent_one = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id = {tree_one} AND title = 'parent-one'").strip())
        parent_two = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id = {tree_two} AND title = 'parent-two'").strip())
        graph_item = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id = {tree_one} AND local_graph_id = {parent_graph}").strip())

        valid = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                  f'--parent-node={parent_one}', '--name=valid-child'])
        valid_parent = harness.sql(f"SELECT parent FROM graph_tree_items WHERE graph_tree_id = {tree_one} AND title = 'valid-child'").strip()
        check(valid['exit'] == 0 and valid_parent == str(parent_one), 'tree CLI creates a node under an existing header in its tree')

        root = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                 '--parent-node=0', '--name=root-child'])
        root_parent = harness.sql(f"SELECT parent FROM graph_tree_items WHERE graph_tree_id = {tree_one} AND title = 'root-child'").strip()
        check(root['exit'] == 0 and root_parent == '0', 'tree CLI permits root placement')

        before = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        missing = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                    '--parent-node=999999999', '--name=missing-parent'])
        after_missing = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        if not (missing['exit'] == 1 and 'does not exist' in missing['stderr'] and before == after_missing):
            print(f'tree CLI missing parent: result={missing!r}, rows={before!r}->{after_missing!r}', flush=True)
        check(missing['exit'] == 1 and 'does not exist' in missing['stderr'] and before == after_missing,
              'tree CLI rejects a nonexistent parent without inserting a node')

        foreign = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                    f'--parent-node={parent_two}', '--name=foreign-parent'])
        after_foreign = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        check(foreign['exit'] == 1 and 'does not exist in tree' in foreign['stderr'] and before == after_foreign,
              'tree CLI rejects a parent from another tree without inserting a node')

        non_container = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                          f'--parent-node={graph_item}', '--name=non-container-parent'])
        after_non_container = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        check(non_container['exit'] == 1 and 'not a header in tree' in non_container['stderr'] and before == after_non_container,
              'tree CLI rejects a graph item as a parent without inserting a node')

        invalid_tree = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', '--tree-id=999999999',
                                                         '--parent-node=0', '--name=missing-tree'])
        check(invalid_tree['exit'] == 1 and 'does not exist' in invalid_tree['stderr'],
              'tree CLI rejects a nonexistent target tree')

        valid_site = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--tree-id={tree_one}',
                                                       f'--site-id={site_id}'])
        site_item = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id = {tree_one} AND site_id = {site_id}").strip())
        site_row = harness.sql(f"SELECT graph_tree_id,parent,title,local_graph_id,host_id,site_id,host_grouping_type,sort_children_type FROM graph_tree_items WHERE id = {site_item}").rstrip('\n').split('\t')
        check(valid_site['exit'] == 0 and site_row == [str(tree_one), '0', '', '0', '0', str(site_id), '1', '2'],
              'tree CLI stores the complete site identity without a copied title')
        under_header = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--tree-id={tree_one}',
                                                          f'--site-id={site_id}', f'--parent-node={parent_one}'])
        header_row = harness.sql(f"SELECT parent,title,local_graph_id,host_id,site_id FROM graph_tree_items WHERE graph_tree_id={tree_one} AND parent={parent_one} AND site_id={site_id}").rstrip('\n').split('\t')
        count_before_duplicate = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={tree_one}").strip()
        duplicate_site = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--tree-id={tree_one}',
                                                            f'--site-id={site_id}', f'--parent-node={parent_one}'])
        check(under_header['exit'] == 0 and header_row == [str(parent_one), '', '0', '0', str(site_id)]
              and duplicate_site['exit'] == 1 and 'Failed to create the node' in duplicate_site['stderr']
              and harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={tree_one}").strip() == count_before_duplicate,
              'tree CLI site placement preserves a valid header and rejects duplicates')
        # Nonempty host/site labels isolate those guards from the separate
        # empty-title guard, including rows created by the old site CLI.
        harness.sql(f"INSERT INTO graph_tree_items (graph_tree_id,parent,host_id,title) VALUES ({tree_one},0,{host_id},'host-parent'); INSERT INTO graph_tree_items (graph_tree_id,parent,site_id,title) VALUES ({tree_one},0,{site_id},'site-parent'); INSERT INTO graph_tree_items (graph_tree_id,parent,title) VALUES ({tree_one},0,'')")
        host_parent = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id={tree_one} AND title='host-parent'").strip())
        site_parent = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id={tree_one} AND title='site-parent'").strip())
        empty_parent = int(harness.sql(f"SELECT id FROM graph_tree_items WHERE graph_tree_id={tree_one} AND title='' AND host_id=0 AND site_id=0 AND local_graph_id=0").strip())
        rejected_parents = []
        before_rejections = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items").strip()
        for parent in (host_parent, site_parent, empty_parent):
            rejected = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}', f'--parent-node={parent}', '--name=forbidden-child'])
            rejected_parents.append(rejected['exit'] == 1 and 'not a header in tree' in rejected['stderr'])
        check(all(rejected_parents) and harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip() == before_rejections,
              'tree CLI rejects host site and empty header parents without writes')
        grammar = [(['--parent-node=abc', f'--tree-id={tree_one}'], 'non-negative integer'),
                   (['--parent-node=0'], 'existing --tree-id')]
        grammar_results = [run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', '--name=invalid-grammar', *args]) for args, _ in grammar]
        check(all(result['exit'] == 1 and message in result['stderr'] for result, (_, message) in zip(grammar_results, grammar))
              and harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip() == before_rejections,
              'tree CLI rejects missing tree and malformed parent grammar without writes')
        renamed_site = site_name + '-renamed'
        harness.sql(f"UPDATE sites SET name='{renamed_site}' WHERE id={site_id}")

        from harness import Session
        session = Session(harness.base)
        login = session.login('behavior-admin')
        tree_response = session.opener.open(
            harness.base + f'/graph_view.php?action=get_node&id=tree_anchor-{tree_one}&tree_id=0'
        )
        rendered = tree_response.read().decode('utf-8', errors='replace')
        check(not login['login_form'] and f'tbranch-{site_item}-site-{site_id}' in rendered and description in rendered
              and renamed_site in rendered and harness.sql(f"SELECT title FROM graph_tree_items WHERE id={site_item}").rstrip('\n') == '',
              'site tree nodes render renamed site identity and current devices')

        before_invalid_site = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        invalid_site = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--tree-id={tree_one}',
                                                         '--site-id=999999999'])
        after_invalid_site = harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = {tree_one}").strip()
        check(invalid_site['exit'] == 1 and 'No such site-id' in invalid_site['stdout'] and before_invalid_site == after_invalid_site,
              'tree CLI rejects a nonexistent site without creating a blank row')
        invalid_sites = [run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--tree-id={tree_one}', *args])
                         for args in (['--site-id=abc'], [])]
        missing_site_tree = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=site', f'--site-id={site_id}'])
        check(all(result['exit'] == 1 and 'No such site-id' in result['stdout'] for result in invalid_sites)
              and missing_site_tree['exit'] == 1 and 'existing --tree-id' in missing_site_tree['stderr']
              and harness.sql(f"SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id={tree_one}").strip() == before_invalid_site,
              'tree CLI rejects invalid site identity with a diagnostic and no writes')
        invalid_tree_id = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', '--tree-id=not-a-number',
                                                            '--parent-node=0', '--name=invalid-tree-id'])
        check(invalid_tree_id['exit'] == 1 and 'existing --tree-id' in invalid_tree_id['stderr'],
              'tree CLI rejects a malformed target tree id')

        invalid_parent_id = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=header', f'--tree-id={tree_one}',
                                                              '--parent-node=-1', '--name=invalid-parent-id'])
        check(invalid_parent_id['exit'] == 1 and 'non-negative integer' in invalid_parent_id['stderr'],
              'tree CLI rejects a negative parent id')

        harness.sql(f'INSERT INTO graph_tree_items (graph_tree_id, parent, host_id) VALUES ({tree_one}, 0, {host_id})')
        duplicate_host = run(harness, 'cli/add_tree.php', ['--type=node', '--node-type=host', f'--tree-id={tree_one}',
                                                           '--parent-node=0', f'--host-id={host_id}'])
        check(duplicate_host['exit'] == 1 and 'Failed to create the node' in duplicate_host['stderr'],
              'tree CLI reports duplicate node rejection as a failed command')

        # Exercise the actual cookie-authenticated Symfony confirmation flow;
        # the foreign branch is a tampered submitted value, not a UI choice.
        from cdef_legacy_page_scenarios import request as rendered_request
        placement_graph = int(harness.sql(
            f'INSERT INTO graph_local (host_id) VALUES ({host_id}); SELECT LAST_INSERT_ID()'
        ).strip())
        harness.sql(f"INSERT INTO graph_templates_graph (local_graph_id,title,title_cache) VALUES ({placement_graph},'native tree placement graph','native tree placement graph')")
        place_route = '/app.php/graphing/graphs/actions/place-on-tree'
        confirmation_status, confirmation_body, raw_fields = rendered_request(
            session, f'{place_route}?id={placement_graph}&tree_id={tree_one}'
        )
        fields = {k: v for k, v in raw_fields.items() if k.startswith('graph_action[')}
        check(confirmation_status == 200 and 'native tree placement graph' in confirmation_body
              and fields.get('graph_action[tree_id]') == str(tree_one)
              and fields.get('graph_action[selection]') == str(placement_graph)
              and 'graph_action[revisions]' in fields and 'graph_action[tree_item_id]' in fields
              and bool(fields.get('graph_action[_token]')),
              'authenticated graph tree placement renders its selected graph and destination')
        before_web = harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip()
        foreign_fields = dict(fields)
        foreign_fields['graph_action[tree_item_id]'] = str(parent_two)
        foreign_status, _, _ = rendered_request(session, place_route, foreign_fields)
        check(foreign_status == 422 and harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip() == before_web
              and harness.sql(f'SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id={placement_graph}').strip() == '0',
              'authenticated graph tree placement rejects a foreign parent without writes')
        _, _, raw_fields = rendered_request(
            session, f'{place_route}?id={placement_graph}&tree_id={tree_one}'
        )
        fields = {k: v for k, v in raw_fields.items() if k.startswith('graph_action[')}
        admitted_fields = dict(fields)
        admitted_fields['graph_action[tree_item_id]'] = str(parent_one)
        admitted_status, _, _ = rendered_request(session, place_route, admitted_fields)
        check(admitted_status == 200 and harness.sql(f'SELECT COUNT(*) FROM graph_tree_items WHERE local_graph_id={placement_graph}').strip() == '1'
              and harness.sql(f'SELECT graph_tree_id,parent FROM graph_tree_items WHERE local_graph_id={placement_graph}').strip() == f'{tree_one}\t{parent_one}',
              'authenticated graph tree placement admits one graph under a valid header')

        automation_probe = 'tests/Symfony/tree_automation_probe.php'
        install_original(harness, automation_probe)
        before_automation = harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip()
        automation_rejected = run(harness, automation_probe, [str(host_id), str(host_parent)])
        check(automation_rejected['exit'] == 0 and harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip() == before_automation,
              'automation tree placement rejects a host parent without writes')
        automation_admitted = run(harness, automation_probe, [str(host_id), str(parent_one)])
        check(automation_admitted['exit'] == 0 and harness.sql(f'SELECT COUNT(*) FROM graph_tree_items WHERE host_id={host_id} AND graph_tree_id={tree_one} AND parent={parent_one}').strip() == '1'
              and int(harness.sql('SELECT COUNT(*) FROM graph_tree_items').strip()) == int(before_automation) + 1,
              'automation tree placement admits one host under a valid header')

        api_probe = f'''\
require '/var/www/html/include/cli_check.php';
require_once '/var/www/html/lib/api_automation_tools.php';
require_once '/var/www/html/lib/api_tree.php';
$tree = {tree_one};
$foreignParent = {parent_two};
$graphParent = {graph_item};
$before = db_fetch_row_prepared('SELECT * FROM graph_tree_items WHERE graph_tree_id=? AND title=?', [$tree, 'valid-child']);
$rejected = [
    api_tree_item_save(0, 999999999, 1, 0, 'missing-tree', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, 999999999, 'missing-parent', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, $foreignParent, 'foreign-parent', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, $graphParent, 'graph-parent', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, {host_parent}, 'host-parent-child', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, {site_parent}, 'site-parent-child', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save(0, $tree, 1, {empty_parent}, 'empty-parent-child', 0, 0, 0, 1, 2, false) === false,
    api_tree_item_save((int)$before['id'], $tree, 1, $foreignParent, 'changed', 0, 0, 0, 1, 2, false) === false,
    db_fetch_row_prepared('SELECT * FROM graph_tree_items WHERE id=?', [$before['id']]) === $before,
];
echo json_encode($rejected);
'''
        api_result = harness.command('php', '-r', api_probe)
        check(api_result['exit'] == 0 and api_result['stdout'].strip() == '[true,true,true,true,true,true,true,true,true]',
              'tree API rejects all non-header parents and preserves rejected updates')
    finally:
        harness.sql(f"DELETE FROM graph_tree_items WHERE graph_tree_id IN (SELECT id FROM graph_tree WHERE name LIKE '{prefix}-%'); "
                    f"DELETE FROM graph_tree WHERE name LIKE '{prefix}-%';")
        if host_id is not None:
            harness.sql(f"UPDATE host SET site_id = {old_host_site}, disabled = '{old_host_disabled}' WHERE id = {host_id}")
        if placement_graph is not None:
            harness.sql(f'DELETE FROM graph_templates_graph WHERE local_graph_id={placement_graph}; DELETE FROM graph_local WHERE id={placement_graph}')
        if parent_graph is not None:
            harness.sql(f'DELETE FROM graph_local WHERE id={parent_graph}')
        if site_id is not None:
            harness.sql(f"DELETE FROM sites WHERE id = {site_id}")


def verify_cases(harness, check):
    logged = []
    for label, arguments, allowed in CASES:
        marks = len(log_lines(harness))
        original = run(harness, ORIGINAL, arguments)
        between = len(log_lines(harness))
        shim = run(harness, SHIM, arguments)
        lines = log_lines(harness)
        # The elapsed seconds in the message are a clock reading too.
        original_log = [re.sub(r'Total time \d+ seconds', 'Total time N seconds', line) for line in clock_free(lines[marks:between], COMPLETE)]
        shim_log = [re.sub(r'Total time \d+ seconds', 'Total time N seconds', line) for line in clock_free(lines[between:], COMPLETE)]
        if shim_log != original_log:
            print(f'{label}: original log {original_log!r}\n{label}: shim log {shim_log!r}', flush=True)
        check(shim_log == original_log, f'{label}: shim logs the same completion line, date included')
        logged += shim_log
        expected = normalise(original['stdout'])
        actual = normalise(shim['stdout'])
        if allowed == 'version line before the error':
            # The original prints its version line inside the help that follows
            # the error; the shim reaches the error before it boots the kernel.
            expected = '\n'.join(line for line in expected.splitlines() if not line.startswith('Kadupul Analyze Database Utility'))
            actual = '\n'.join(actual.splitlines())
        if actual != expected:
            print(f'{label}: original {original!r}\n{label}: shim {shim!r}', flush=True)
        check(shim['exit'] == original['exit'], f'{label}: shim exit code matches the original')
        check(actual == expected, f'{label}: shim stdout matches the original')
        check(shim['stderr'] == original['stderr'], f'{label}: shim stderr matches the original')
        if label == 'analyze':
            # Matching output is only evidence if the shim reached ANALYZE
            # through the kernel container and the real database.
            check(shim['exit'] == 0 and "NOTE: Analyzing Table -> 'settings' Successful\n" in shim['stdout'],
                  'analyze: shim analyzes every table through the kernel container')
    # Three run cases each for the original and the shim.
    check(len(logged) == 3, 'both the original and the shim log the completion line')


def verify_shim_only(harness, check):
    # A real ANALYZE through the kernel container: the command and
    # AnalyzeDatabase share one CliConsoleAccess, so select() must reach the
    # instance the use case resolves the actor from.
    named = run(harness, SHIM, ['--as=admin'])
    check(named['exit'] == 0 and named['stdout'].startswith('NOTE: Analyzing All Kadupul Database Tables\n')
          and "NOTE: Analyzing Table -> 'settings' Successful\n" in named['stdout'] and named['stderr'] == '',
          'shim analyzes every table as the operator named by --as')
    noisy = run(harness, SHIM, ['-h'], env='')
    check(noisy['exit'] == 0 and 'is deprecated; use bin/console kadupul:database:analyze' in noisy['stderr']
          and 'deprecated' not in noisy['stdout'], 'shim prints its deprecation note on stderr only')
    denied = run(harness, SHIM, ['--as=nobody'])
    check(denied['exit'] == 1 and denied['stdout'] == 'ERROR: Unknown or unauthorized operator\n',
          'unknown operator is refused without naming the account')
    empty = run(harness, SHIM, ['--as='])
    check(empty['exit'] == 1 and empty['stdout'].startswith('ERROR: Invalid Parameter --as=\n'),
          'empty --as is refused rather than falling back to the admin account')


def verify_absent_admin_user(harness, check, admin):
    # read_config_option() falls back to the declared default, user 1, when the
    # row is missing, so the shim must act as that account just as the
    # original ran without asking.
    check(admin == '1', 'absent admin_user: the harness admin account is user 1')
    try:
        harness.sql("DELETE FROM settings WHERE name='admin_user'")
        original = run(harness, ORIGINAL, [])
        shim = run(harness, SHIM, [])
    finally:
        harness.sql(f"REPLACE INTO settings (name,value) VALUES ('admin_user','{admin}')")
    if shim['stdout'] != original['stdout']:
        print(f'absent admin_user: original {original!r}\nabsent admin_user: shim {shim!r}', flush=True)
    check(shim['exit'] == original['exit'] == 0 and shim['stdout'] == original['stdout'] and shim['stderr'] == original['stderr'],
          'absent admin_user: shim matches the original')
