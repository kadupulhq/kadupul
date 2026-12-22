# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Exercise shared authentication against an isolated real HTTP/database stack.

Run with: mise exec -- python tests/Symfony/session_bridge.py
"""
from pathlib import Path
from types import SimpleNamespace
import argparse
import json
import os
import re
import sys
from concurrent.futures import ThreadPoolExecutor
from http.cookiejar import Cookie
from urllib.error import HTTPError
from urllib.parse import urlsplit
from urllib.request import Request

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'Support/Behavior'))
from harness import Harness, Session

CHECKS = []

def check(condition, message):
    if not condition:
        raise AssertionError(message)
    CHECKS.append(message)
    print('PASS ' + message, flush=True)


class Fixture:
    """State the steps share. A shard that skips the step that normally
    creates the session or reads the account ID creates it on first use."""

    def __init__(self, harness, database_sessions):
        self.harness = harness
        self.database_sessions = database_sessions
        self._session = None
        self._user_id = None

    def login(self):
        session = Session(self.harness.base)
        result = session.login('behavior-admin')
        check(not result['login_form'], 'existing login succeeds')
        return session

    @property
    def session(self):
        if self._session is None:
            self._session = self.login()
        return self._session

    @session.setter
    def session(self, session):
        self._session = session

    @property
    def user_id(self):
        if self._user_id is None:
            self._user_id = int(self.harness.sql("SELECT id FROM user_auth WHERE username='admin'").strip())
        return self._user_id

    def actor(self, session):
        return session.request('/app.php/session')

    def mirror(self, step):
        """Write the lasting state a skipped step leaves, so the next step sees
        the settings and grants a full run gives it."""
        statements = LASTING_STATE.get(step.__name__)
        if statements:
            self.harness.sql(statements.format(user_id=self.user_id))


def console_home(fixture):
    from console_home_http import verify_console_home
    verify_console_home(fixture.harness, check)


def console_collectors(fixture):
    from console_home_http import verify_console_collectors
    verify_console_collectors(fixture.harness, check)


def console_prefix(fixture):
    from console_home_http import verify_console_prefix
    verify_console_prefix(fixture.harness, check)


def permission_denied(fixture):
    from permission_denied_scenarios import verify_permission_denied
    verify_permission_denied(fixture.harness, check)


def plugin_menu(fixture):
    from plugin_menu_scenarios import verify_plugin_menu
    verify_plugin_menu(fixture.harness, check)


def anonymous_entry(fixture):
    anonymous = Session(fixture.harness.base)
    response = anonymous.request('/app.php/session')
    check(response['status'] == 401, 'Symfony entry requires an authenticated session')
    response = anonymous.request('/public/index.php/session')
    check(response['status'] == 401 and response.get('json') == {'error': 'authentication_required'},
          'anonymous Symfony public request is rejected')
    check(anonymous.request('/public/index.php/healthz').get('json') == {'status': 'ok'},
          'standalone health remains available')


def script_server(fixture):
    from script_server_scenarios import verify_script_server
    verify_script_server(fixture.harness, check)


def cli_parity(fixture):
    from cli_parity_scenarios import verify_cli_parity
    verify_cli_parity(fixture.harness, check)


def tree_cli(fixture):
    from cli_parity_scenarios import verify_tree_cli
    verify_tree_cli(fixture.harness, check)


def schema_parity(fixture):
    from cli_schema_scenarios import verify_schema_parity
    verify_schema_parity(fixture.harness, check)


def audit_parity(fixture):
    from cli_audit_scenarios import verify_audit_parity
    verify_audit_parity(fixture.harness, check)


def user_parity(fixture):
    from cli_user_scenarios import verify_user_parity
    verify_user_parity(fixture.harness, check)


def graph_parity(fixture):
    from cli_graph_scenarios import verify_graph_parity
    verify_graph_parity(fixture.harness, check)


def forged_session(fixture):
    harness = fixture.harness
    # A syntactically valid, attacker-selected ID must never be adopted.
    anonymous = Session(harness.base)
    forged = '0123456789abcdef' * 2
    for entry in ('/app.php', '/public/index.php'):
        request = Request(harness.base + entry + '/session', headers={'Cookie': 'Cacti=' + forged})
        try:
            response = anonymous.opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            check(response.status == 401, 'unknown session cookie is rejected: ' + entry)
            check(all(forged not in value for value in response.headers.get_all('Set-Cookie', [])),
                  'unknown session ID is not adopted: ' + entry)
    if fixture.database_sessions:
        check(harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{forged}'").strip() == '0',
              'unknown database session cannot be created')
    else:
        probe = harness.php('-r', '$path = ini_get("session.save_path") ?: sys_get_temp_dir(); echo is_file($path . "/sess_' + forged + '") ? "exists" : "absent";')
        check(probe['exit'] == 0 and probe['stdout'] == 'absent', 'unknown file session cannot be created')


def local_authentication(fixture):
    from local_authentication_scenarios import verify_local_authentication
    verify_local_authentication(fixture.harness, fixture.database_sessions, check)


def basic_authentication(fixture):
    from basic_auth_scenarios import verify_basic_authentication
    verify_basic_authentication(fixture.harness, check)


def login_policy(fixture):
    harness = fixture.harness
    fixture.session = session = fixture.login()
    user_id = fixture.user_id
    expected = {'id': user_id, 'username': 'admin'}
    check(fixture.actor(session).get('json') == expected, 'existing session reaches Symfony identity query')
    cookies = next(handler.cookiejar for handler in session.opener.handlers if hasattr(handler, 'cookiejar'))
    credential = next(cookie.value for cookie in cookies if cookie.name == 'Cacti')
    check(Session(harness.base).request('/app.php/session?Cacti=' + credential)['status'] == 401,
          'query parameters cannot select an authenticated session')
    harness.sql("REPLACE INTO settings (name,value) VALUES ('force_https','on')")
    check(fixture.actor(session)['status'] == 403, 'HTTPS policy is enforced before session access')
    harness.sql("REPLACE INTO settings (name,value) VALUES ('force_https',''),('guest_user','admin')")
    check(fixture.actor(session)['status'] == 401, 'named guest identity cannot enter the console')
    harness.sql("REPLACE INTO settings (name,value) VALUES ('guest_user','0')")
    if fixture.database_sessions:
        check(int(harness.sql(f'SELECT COUNT(*) FROM sessions WHERE user_id={user_id}').strip()) > 0,
              'legacy database session handler owns the authenticated session')
    check(session.request('/public/index.php/session').get('json') == expected,
          'Symfony public entry owns authentication for the same session')


def cdef_legacy_pages(fixture):
    from cdef_legacy_page_scenarios import verify_cdef_legacy_pages
    verify_cdef_legacy_pages(fixture.harness, fixture.session, check)


def data_inputs(fixture):
    from data_input_scenarios import verify_data_inputs
    verify_data_inputs(fixture.harness, fixture.session, check)


def about_authentication(fixture):
    from about_authentication_scenarios import verify_about_authentication
    verify_about_authentication(fixture.harness, fixture.user_id, fixture.database_sessions, check)


def about(fixture):
    from about_scenarios import verify_about
    verify_about(fixture.harness, fixture.session, fixture.user_id, check)


def inventory(fixture):
    from inventory_scenarios import verify_inventory
    verify_inventory(fixture.harness, fixture.session, fixture.user_id, check)


def data_source_profile_deletion(fixture):
    from data_source_profile_scenarios import verify_data_source_profile_deletion
    verify_data_source_profile_deletion(fixture.harness, fixture.session, check)


def data_source_profile_heartbeat(fixture):
    from data_source_profile_heartbeat_scenarios import verify_data_source_profile_heartbeat
    verify_data_source_profile_heartbeat(fixture.harness, fixture.session, check)


def site_edit(fixture):
    from site_edit_scenarios import verify_site_edit
    verify_site_edit(fixture.harness, fixture.session, fixture.user_id, check)


def links(fixture):
    from link_scenarios import verify_links
    verify_links(fixture.harness, fixture.session, fixture.user_id, check)


def site_create(fixture):
    from site_create_scenarios import verify_site_create
    verify_site_create(fixture.harness, fixture.session, fixture.user_id, check)


def site_lifecycle(fixture):
    from site_lifecycle_scenarios import verify_site_lifecycle
    verify_site_lifecycle(fixture.harness, fixture.session, fixture.user_id, check)


def device_create(fixture):
    from device_create_scenarios import verify_device_create
    verify_device_create(fixture.harness, fixture.session, fixture.user_id, check)


def palette_colors(fixture):
    from palette_color_scenarios import verify_palette_colors
    verify_palette_colors(fixture.harness, fixture.session, fixture.user_id, check)


def gprint_presets(fixture):
    from gprint_preset_scenarios import verify_gprint_presets
    verify_gprint_presets(fixture.harness, fixture.session, fixture.user_id, check)


def color_templates(fixture):
    from color_template_scenarios import verify_color_templates
    verify_color_templates(fixture.harness, fixture.session, fixture.user_id, check)


def vdefs(fixture):
    from vdef_scenarios import verify_vdefs
    verify_vdefs(fixture.harness, fixture.session, fixture.user_id, check)


def reports(fixture):
    from report_scenarios import verify_reports
    verify_reports(fixture.harness, fixture.session, fixture.user_id, check)


def log_link_help(fixture):
    from log_link_help_scenarios import verify_log_link_help
    verify_log_link_help(fixture.harness, fixture.session, fixture.user_id, check)


def old_addresses(fixture):
    from old_address_scenarios import verify_old_addresses
    verify_old_addresses(fixture.harness, fixture.session, fixture.user_id, check)


def rrdcheck(fixture):
    from rrdcheck_scenarios import verify_rrdcheck
    verify_rrdcheck(fixture.harness, fixture.session, fixture.user_id, check)


def settings(fixture):
    from settings_scenarios import verify_settings
    verify_settings(fixture.harness, fixture.session, fixture.user_id, check)


def utilities(fixture):
    from utilities_scenarios import verify_utilities
    verify_utilities(fixture.harness, fixture.session, fixture.user_id, check)


def rrd_cleaner(fixture):
    from rrd_cleaner_scenarios import verify_rrd_cleaner, verify_spike_removal
    verify_rrd_cleaner(fixture.harness, fixture.session, fixture.user_id, check)
    verify_spike_removal(fixture.harness, fixture.session, fixture.user_id, check)


def cdefs(fixture):
    from cdef_scenarios import verify_cdefs
    verify_cdefs(fixture.harness, fixture.session, fixture.user_id, check)


def automation_templates(fixture):
    from automation_template_scenarios import verify_automation_templates, verify_discovered_devices, verify_discovery_networks
    verify_automation_templates(fixture.harness, fixture.session, fixture.user_id, check)
    verify_discovery_networks(fixture.harness, fixture.session, fixture.user_id, check)
    verify_discovered_devices(fixture.harness, fixture.session, fixture.user_id, check)


def trees(fixture):
    from tree_scenarios import verify_trees
    verify_trees(fixture.harness, fixture.session, fixture.user_id, check)


def data_query_templates(fixture):
    from data_query_template_scenarios import verify_data_query_templates
    verify_data_query_templates(fixture.harness, fixture.session, fixture.user_id, check)


def data_source_debug(fixture):
    from data_source_debug_scenarios import verify_data_source_debug
    verify_data_source_debug(fixture.harness, fixture.session, fixture.user_id, check)


def template_exchange(fixture):
    from template_exchange_scenarios import verify_template_exchange
    verify_template_exchange(fixture.harness, fixture.session, fixture.user_id, check)


def plugins(fixture):
    from plugins_scenarios import verify_plugins
    verify_plugins(fixture.harness, fixture.session, fixture.user_id, check)


def session_cookie(session):
    cookies = next(handler.cookiejar for handler in session.opener.handlers if hasattr(handler, 'cookiejar'))
    return next(cookie.value for cookie in cookies if cookie.name == 'Cacti')


def expired_token_logout(fixture, expected):
    """A logout POST whose token no longer matches the session falls back to
    the confirmation page under a new identifier. The identifier it arrived
    with must not stay stored or signed in."""
    harness = fixture.harness
    session = Session(harness.base)
    session.request('/index.php')
    expired = session.token
    check(not session.login('behavior-admin')['login_form'], 'login before an expired-token logout succeeds')
    previous = session_cookie(session)
    session.request('/logout.php', {'action': '', '__csrf_magic': expired})
    check(session_cookie(session) != previous, 'expired logout token moves the browser to a new session')
    check(fixture.actor(session).get('json') == expected, 'expired logout token keeps the confirming browser signed in')
    request = Request(harness.base + '/app.php/session', headers={'Cookie': 'Cacti=' + previous})
    try:
        response = Session(harness.base).opener.open(request)
    except HTTPError as error:
        response = error
    with response:
        check(response.status == 401, 'expired logout token leaves the previous session signed out')
    if fixture.database_sessions:
        check(harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{previous}'").strip() == '0',
              'expired logout token leaves no database session under the previous ID')
    else:
        probe = harness.php('-r', '$path = ini_get("session.save_path") ?: sys_get_temp_dir(); echo is_file($path . "/sess_' + previous + '") ? "exists" : "absent";')
        check(probe['exit'] == 0 and probe['stdout'] == 'absent', 'expired logout token leaves no file session under the previous ID')
    session.request('/logout.php', {'action': '', '__csrf_magic': session.token})
    check(fixture.actor(session)['status'] == 401, 'confirmed logout after an expired token ends the new session')


def account_lifecycle(fixture):
    harness = fixture.harness
    session = fixture.session
    user_id = fixture.user_id
    expected = {'id': user_id, 'username': 'admin'}

    def permission_denied(session):
        return fixture.actor(session)['status'] == 401

    response = session.opener.open(harness.base + '/app.php/session')
    check('no-store' in response.headers.get('Cache-Control', ''), 'identity response is never cached')
    response.close()

    harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=8')
    check(permission_denied(session), 'realm revocation takes effect on next request')
    harness.sql("INSERT INTO user_auth_group (name,enabled) VALUES ('symfony-test','on')")
    group_id = int(harness.sql("SELECT id FROM user_auth_group WHERE name='symfony-test'").strip())
    harness.sql(f'INSERT INTO user_auth_group_members (group_id,user_id) VALUES ({group_id},{user_id}); '
                f'INSERT INTO user_auth_group_realm (group_id,realm_id) VALUES ({group_id},8)')
    check(fixture.actor(session).get('json') == expected, 'enabled group realm authorizes shared identity')
    harness.sql(f"UPDATE user_auth_group SET enabled='' WHERE id={group_id}")
    check(permission_denied(session), 'disabled group cannot authorize')
    harness.sql(f'INSERT INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},8)')

    for column in ('enabled', 'locked'):
        value = '' if column == 'enabled' else 'on'
        harness.sql(f"UPDATE user_auth SET {column}='{value}' WHERE id={user_id}")
        check(fixture.actor(session)['status'] == 401, column + ' change rejects persisted session')
        restore = 'on' if column == 'enabled' else ''
        harness.sql(f"UPDATE user_auth SET {column}='{restore}' WHERE id={user_id}")
        check(fixture.actor(session)['status'] == 401, 're-enabling does not resurrect rejected session')
        session = fixture.login()

    expired_token_logout(fixture, expected)
    session.request('/logout.php')
    check(fixture.actor(session).get('json') == expected, 'logout confirmation preserves Symfony access')
    session.request('/logout.php', {'action': '', '__csrf_magic': session.token})
    check(fixture.actor(session)['status'] == 401, 'legacy logout removes Symfony access')
    harness.sql(f"UPDATE user_auth SET must_change_password='on', password_change='on' WHERE id={user_id}")
    session = fixture.login()
    check(fixture.actor(session)['status'] == 401,
          'mandatory password change precedes Symfony access')
    harness.sql(f"UPDATE user_auth SET must_change_password='', password_change='' WHERE id={user_id}")
    session = fixture.login()
    harness.sql(f'DELETE FROM user_auth WHERE id={user_id}')
    check(fixture.actor(session)['status'] == 401, 'deleted account cannot use persisted session')


def session_jar(session):
    return next(handler.cookiejar for handler in session.opener.handlers if hasattr(handler, 'cookiejar'))


def session_cookie(session):
    return next((cookie.value for cookie in session_jar(session) if cookie.name == 'Cacti'), None)


def legacy_strict_session(fixture):
    harness = fixture.harness
    forged = 'fedcba9876543210' * 2
    request = Request(harness.base + '/index.php', headers={'Cookie': 'Cacti=' + forged})
    try:
        response = Session(harness.base).opener.open(request)
    except HTTPError as error:
        response = error
    with response:
        issued = [value for value in response.headers.get_all('Set-Cookie', []) if value.startswith('Cacti=')]
        check(response.status == 200 and 'login_username' in response.read().decode('utf-8', errors='replace'),
              'legacy console shows the login form for an unknown session')
    if fixture.database_sessions:
        # The database store keeps no anonymous rows, so the presented ID
        # stays in use until login replaces it; it gains no stored session.
        check(harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{forged}'").strip() == '0',
              'legacy console stores no row for an unknown database session')
    else:
        # The native file handler applies strict mode itself.
        check(len(issued) == 1 and not issued[0].startswith('Cacti=' + forged + ';'),
              'legacy console replaces an unknown file session ID')

    # Login from a browser that carries the attacker-chosen ID regenerates it,
    # and the new session then opens a legacy page, also concurrently.
    session = Session(harness.base)
    jar = session_jar(session)
    jar.set_cookie(Cookie(0, 'Cacti', forged, None, False, urlsplit(harness.base).hostname, False, False, '/', True,
                          False, None, False, None, None, {}))
    check(not session.login('behavior-admin')['login_form'], 'login succeeds from a presented session ID')
    sid = session_cookie(session)
    check(sid is not None and sid != forged, 'login replaces the presented session ID')
    if fixture.database_sessions:
        check(harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{forged}'").strip() == '0'
              and harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{sid}' AND user_id={fixture.user_id}").strip() == '1',
              'login stores the database session only under the new ID')
    page = session.request('/graph_view.php')
    check(not page['login_form'] and page['status'] == 200, 'legacy page opens with the new session')
    with ThreadPoolExecutor(max_workers=4) as pool:
        pages = list(pool.map(lambda _: session.request('/graph_view.php'), range(8)))
    check(all(not result['login_form'] and result['status'] == 200 for result in pages),
          'concurrent legacy requests keep the session')
    check(session_cookie(session) == sid, 'concurrent legacy requests keep the session ID')
    if fixture.database_sessions:
        check(harness.sql(f"SELECT COUNT(*) FROM sessions WHERE id='{sid}'").strip() == '1',
              'concurrent legacy requests keep one database session row')

STEPS = (
    console_home, console_collectors, console_prefix, permission_denied, plugin_menu, anonymous_entry,
    script_server, cli_parity, tree_cli, schema_parity, audit_parity, user_parity, graph_parity, forged_session,
    legacy_strict_session,
    basic_authentication, local_authentication, login_policy, cdef_legacy_pages, data_inputs, about_authentication, about, inventory,
    data_source_profile_deletion, data_source_profile_heartbeat, site_edit, links,
    site_create, site_lifecycle, device_create, palette_colors, gprint_presets,
    color_templates, vdefs, reports, rrdcheck, log_link_help, old_addresses, settings, utilities, rrd_cleaner, cdefs, automation_templates, data_query_templates, trees, data_source_debug,
    template_exchange, plugins,
    # Revokes realms and finally deletes the admin account, so it runs last.
    account_lifecycle,
)

# Settings rows and admin grants each step leaves behind in a full run, written
# in its place when a shard skips it. Steps that snapshot and restore a row
# leave nothing. "INSERT IGNORE ... ''" mirrors a step that writes back a value
# it read, which turns an absent row into an empty one. A later step can depend
# on the row existing: device_create proves its row lock covers
# "UPDATE settings ... guest_user", which matches no row unless login_policy
# ran first. The time_last_change_* markers are left out because the
# application rewrites them on every save.
LASTING_STATE = {
    # Resets the CSP mode, console and help settings it toggles and restores
    # the PHP path its worker failure case breaks.
    'console_home': "REPLACE INTO settings (name,value) VALUES ('content_security_policy_script',''),('hide_console',''),"
                    "('path_php_binary','/usr/local/bin/php'),('local_documentation',''); "
                    'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},8)',
    'permission_denied': "REPLACE INTO settings (name,value) VALUES ('content_security_policy_script',''); "
                         "DELETE FROM settings WHERE name='compatibility_denied_reskin'",
    # Revoked realm checks reinsert the admin grants unconditionally.
    'schema_parity': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},15),({user_id},26)',
    # The refused-copy case removes realm 1 and puts it back.
    'user_parity': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},1),({user_id},8)',
    # The refused cases remove realm 5, 4 or 3 and put it back.
    'graph_parity': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3),({user_id},4),({user_id},5),({user_id},8)',
    # The policy checks end by writing both rows explicitly.
    'login_policy': "REPLACE INTO settings (name,value) VALUES ('force_https',''),('guest_user','0')",
    'data_inputs': "UPDATE settings SET value='1' WHERE name='auth_method'; "
                   "INSERT IGNORE INTO settings (name,value) VALUES ('i18n_language_support',''); "
                   "INSERT IGNORE INTO settings_user (user_id,name,value) VALUES ({user_id},'user_language',''); "
                   'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},2),({user_id},8)',
    # Leaves French forced while re-enabling detection.
    'about': "REPLACE INTO settings (name,value) VALUES ('i18n_force_language','fr'),('i18n_auto_detection','1'),"
             "('i18n_default_language','en-US'),('i18n_language_support','1'); "
             'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},8)',
    'inventory': "INSERT IGNORE INTO settings (name,value) VALUES ('enable_snmp_agent',''); "
                 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3)',
    'data_source_profile_deletion': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},9)',
    'site_edit': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3)',
    'links': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},15)',
    'settings': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},15)',
    # Turns the SNMP agent off again and restores the Utilities realm.
    'utilities': "REPLACE INTO settings (name,value) VALUES ('enable_snmp_agent',''); "
                 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},15)',
    'plugins': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},101)',
    # The refused cases remove realm 15 or 1043 and put it back.
    'rrd_cleaner': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},8),({user_id},15),({user_id},1043)',
    # Ends by granting both log realms back.
    'log_link_help': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},18),({user_id},19)',
    'site_create': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3)',
    # The refused cases remove realm 16 or 17 and put it back.
    'template_exchange': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},8),({user_id},16),({user_id},17)',
    'site_lifecycle': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3)',
    # Default SNMP credentials stay at the creation fixture's values.
    # Grants the report realms the admin page and its owner checks need.
    'reports': 'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},21),({user_id},22)',
    'device_create': "REPLACE INTO settings (name,value) VALUES ('snmp_community','create-test-community'),"
                     "('snmp_password','create-test-auth'),('snmp_priv_passphrase','create-test-privacy'); "
                     "INSERT IGNORE INTO settings (name,value) VALUES ('enable_snmp_agent',''),('rrd_autoclean',''),"
                     "('rrd_autoclean_method',''),('selective_device_debug',''),('automation_graphs_enabled',''); "
                     'INSERT IGNORE INTO user_auth_realm (user_id,realm_id) VALUES ({user_id},3)',
}

# CI runs one stack per shard. The split follows measured hosted-runner step
# times: the schema and audit parity CLIs take about seven minutes together,
# device creation about four, the general CLI parity about fifteen, the tree
# CLI about seven, and the user and graph CLIs about eleven together. The
# self-hosted runners take roughly twice as long, so keep each shard well under
# half of the job's 60-minute limit on hosted time. A shard creates the session
# and account ID it needs through Fixture and mirrors LASTING_STATE for the
# steps it skips.
SHARDS = (
    ('schema_parity', 'audit_parity'),
    ('cdef_legacy_pages', 'inventory', 'device_create'),
    ('console_home', 'console_collectors', 'console_prefix', 'permission_denied', 'plugin_menu', 'anonymous_entry',
     'script_server', 'tree_cli', 'forged_session', 'legacy_strict_session', 'basic_authentication', 'local_authentication', 'login_policy', 'data_inputs',
     'about_authentication', 'about', 'data_source_profile_deletion', 'data_source_profile_heartbeat',
     'site_edit', 'links', 'site_create', 'site_lifecycle', 'palette_colors', 'gprint_presets',
     'color_templates', 'vdefs', 'reports', 'rrdcheck', 'log_link_help', 'old_addresses', 'settings', 'utilities', 'rrd_cleaner', 'cdefs', 'automation_templates', 'data_query_templates', 'trees', 'data_source_debug', 'template_exchange',
     'plugins', 'account_lifecycle'),
    ('cli_parity',),
    ('user_parity', 'graph_parity'),
)


def shard_errors(shards=None):
    """Return why the shards fail to cover every step exactly once, in order."""
    shards = SHARDS if shards is None else shards
    names = [step.__name__ for step in STEPS]
    errors = []
    assigned = [name for shard in shards for name in shard]
    for name in sorted(set(assigned) - set(names)):
        errors.append('unknown step in a shard: ' + name)
    for name in sorted(set(LASTING_STATE) - set(names)):
        errors.append('lasting state names an unknown step: ' + name)
    for name in names:
        count = assigned.count(name)
        if count != 1:
            errors.append(f'step {name} is assigned to {count} shards')
    for number, shard in enumerate(shards, 1):
        known = [name for name in shard if name in names]
        if known != sorted(known, key=names.index):
            errors.append(f'shard {number} changes the step order')
    return errors


def selected_steps(selector):
    errors = shard_errors()
    if errors:
        raise SystemExit('Invalid session bridge shards: ' + '; '.join(errors))
    if selector is None:
        return STEPS
    match = re.fullmatch(r'([1-9][0-9]*)/([1-9][0-9]*)', selector)
    if not match or int(match[2]) != len(SHARDS) or int(match[1]) > len(SHARDS):
        raise SystemExit(f'--shard must be N/{len(SHARDS)} with N from 1 to {len(SHARDS)}')
    wanted = SHARDS[int(match[1]) - 1]
    return tuple(step for step in STEPS if step.__name__ in wanted)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--database-sessions', action='store_true')
    parser.add_argument('--coverage-output', type=Path)
    parser.add_argument('--tree-cli-only', action='store_true')
    parser.add_argument('--shard', metavar='N/M', help='run one CI shard of the steps instead of all of them')
    parser.add_argument('--project', default='kadupul-symfony-auth')
    args = parser.parse_args()
    # Coverage evidence lists every check of a complete run.
    if args.shard and (args.coverage_output or args.tree_cli_only):
        parser.error('--shard cannot be combined with --coverage-output or --tree-cli-only')
    steps = selected_steps(args.shard)
    database_sessions = args.database_sessions
    if os.environ.get('KADUPUL_BROWSER_COVERAGE'):
        os.environ['KADUPUL_BROWSER_COVERAGE_SESSION'] = 'database' if database_sessions else 'files'
    harness = Harness(SimpleNamespace(project=args.project, target='symfony-auth'))
    command = harness.command
    def installer_allowance(*arguments, check=False):
        if 'cli/install_cacti.php' in arguments:
            return harness.compose('exec', '-T', '-u', 'www-data', 'web', *arguments, check=check, timeout=600)
        return command(*arguments, check=check)
    harness.command = installer_allowance
    if args.coverage_output:
        from coverage_support import configure_coverage
        configure_coverage(harness, args.coverage_output)
    try:
        harness.setup()
        if args.tree_cli_only:
            from cli_parity_scenarios import verify_tree_cli
            verify_tree_cli(harness, check)
            return
        if database_sessions:
            harness.command('php', '-r', 'file_put_contents("include/config.php", "\\n\\$cacti_db_session = true;\\n", FILE_APPEND);', check=True)
        fixture = Fixture(harness, database_sessions)
        for step in STEPS:
            if step in steps:
                step(fixture)
            else:
                fixture.mirror(step)
        if args.shard:
            print(f'Shared session bridge shard {args.shard} passed.', flush=True)
        else:
            print('Shared session bridge integration passed.', flush=True)
    finally:
        if harness.setup_started:
            harness.compose('down', '--volumes', '--remove-orphans', timeout=120)
        harness.lock.close()
    if args.coverage_output:
        from coverage_support import publish_coverage
        publish_coverage(args.coverage_output, database_sessions, CHECKS)


if __name__ == '__main__':
    main()
