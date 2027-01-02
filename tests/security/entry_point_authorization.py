# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Request every inventoried entry point over real HTTP and require refusal.

The install comes from the behavioral harness: MariaDB, Apache mod_php and the
real installer in Docker. Three callers are used: anonymous, a signed-in local
account whose realms were all revoked, and a local account with only Console
Access (realm 8). Every
request is a GET or an empty POST with no action parameter, so nothing is
created, changed or deleted even when a gate is missing.
"""
import argparse
import http.cookiejar
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
BASELINE = ROOT / 'tests/security/baselines/entry_points.baseline.tsv'
sys.path.insert(0, str(ROOT / 'tests/Support/Behavior'))
import harness  # noqa: E402

PASSWORD = 'entry-auth-sweep'
CONSOLE_REALM = 8
PROFILE_REALM = 20
LOGIN_TARGETS = ('', 'index.php', 'login.php', 'auth_login.php')

# The observed refusal contracts. auth.php renders the login form in place
# (HTTP 200) for anonymous callers and the Permission Denied page (HTTP 200)
# for accounts without the realm, retitled Installation In Progress for realm
# 26. graph_json.php and graph_image.php answer anonymous callers in JSON and
# text. Symfony answers 401 or 403. A 404 or 405 is not a refusal: a route
# whose check was removed would answer the same for a missing row or method.
REFUSALS = [
    ('login-form', lambda r: 'login_username' in r['body']),
    ('permission-denied', lambda r: 'You are not permitted to access this section' in r['body']),
    ('install-denied', lambda r: 'Only Kadupul Administrators with Install/Upgrade privilege' in r['body']),
    ('json-not-logged-in', lambda r: '"statusText":"Not Logged In"' in r['body']),
    ('text-not-logged-in', lambda r: 'You must be logged in to access this area' in r['body']),
    # A redirect only refuses when it lands on the login entry; any other
    # target could be a success page.
    ('redirect', lambda r: r['status'] in (301, 302, 303, 307) and not r['admin_layout']
        and urllib.parse.urlsplit(r['location']).path.rsplit('/', 1)[-1] in LOGIN_TARGETS),
    ('status', lambda r: r['status'] in (401, 403) and not r['admin_layout']),
    # A legacy page may refuse the method before its auth include, as
    # install/step_json.php does for GET; the classifier admits only a bare
    # refusal there, and the POST to the same page must still meet the gate.
    ('method', lambda r: r['status'] == 405 and not r['symfony'] and not r['admin_layout']),
]

# Paths whose operation segment names a mutation get GET only, even though an
# empty POST cannot submit their forms.
MUTATING_SEGMENTS = re.compile(r'\{operation\}')

# Written wherever a denied path has no file in the image, so a 403 is Apache's
# deny and not a missing file, and a served canary shows in the body.
CANARY = 'kadupul-entry-canary'
WEBROOT = '/var/www/html/'

# The root rules ship in .htaccess.dist and apply only once it is renamed.
OPT_IN = 'nginx; apache: opt-in via .htaccess.dist'
# The nested .well-known checks that the ACME exception is anchored at the root.
OPT_IN_DENIED = ('composer.json', '.git/config', 'plugins/kadupul-entry/.well-known/canary.txt')
OPT_IN_SERVED = '.well-known/kadupul-entry-canary.txt'

# Denied by default without a baseline row of their own: static docs, which
# Nginx denies with the rest of docs/, a bootstrap name in another case, an
# editor backup of config.php, a vendor file that is not a page asset and a
# vendor name that hides a PHP extension before a page-asset one. The vendor
# canaries sit in include/vendor/entry-canary, which the test image creates for
# www-data, because the harness writes them as that user.
DENIED_EXTRA = ('docs/kadupul-entry-canary.html', 'include/Config.php', 'include/.config.php.swp',
                'include/vendor/entry-canary/kadupul-entry-canary.txt', 'include/vendor/entry-canary/kadupul-entry-canary.php.css')

# Lists and create forms the administrator must reach.
ADMITTED_PAGES = ('app.php/account/profile', 'app.php/account/api-tokens',
                  'app.php/administration/users/new', 'app.php/administration/user-groups/new', 'app.php/administration/domains/new',
                  'app.php/graphing/aggregates', 'app.php/graphing/create', 'app.php/graphing/data-sources', 'app.php/graphing/data-sources/new',
                  'app.php/graphing/graphs', 'app.php/graphing/graphs/new', 'app.php/graphing/graphs/items/data-sources',
                  'app.php/graphing/trees/available/{kind}', 'app.php/templates/data-sources/new', 'app.php/templates/graphs/items/data-sources')

# CLI tools with no bootstrap of their own, so a request reaches their guard.
CLI_TOOLS = ('script_server.php',)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Client:
    def __init__(self, base):
        self.base = base
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())
        # The installer and the other pages can hold different sessions, and
        # the page token is bound to its session, so a token from one side
        # fails the CSRF check on the other and the page's own gate never runs.
        # Keep one token per side.
        self.tokens = {}

    def request(self, path, fields=None):
        data = None
        scope = path.startswith('install/')
        if fields is not None:
            fields = dict(fields)
            if self.tokens.get(scope):
                fields['_csrf_token'] = self.tokens[scope]
            data = urllib.parse.urlencode(fields).encode()
        try:
            request = urllib.request.Request(self.base + '/' + path, data=data)
            if data is not None:
                # A browser sends Origin on POST; the login token needs it.
                parts = urllib.parse.urlsplit(self.base)
                request.add_header('Origin', f'{parts.scheme}://{parts.netloc}')
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode('utf-8', errors='replace')
        token = re.search(r"name=['\"]_csrf_token['\"] value=['\"]([^'\"]+)", body) \
            or re.search(r"<meta name=['\"]csrf-token['\"] content=['\"]([^'\"]+)", body)
        if token:
            self.tokens[scope] = token[1]
        return {'status': response.status, 'location': response.headers.get('Location') or '', 'body': body,
                'symfony': path.startswith(('app.php', 'public/index.php')),
                'admin_layout': bool(re.search(r"(?:id=['\"]main_logo|class=['\"]cactiPageHead)", body))}

    def login(self, username, password):
        target = 'index.php'
        form = self.request(target)
        for _ in range(3):
            if form['status'] not in (301, 302, 303):
                break
            absolute = urllib.parse.urljoin(self.base + '/' + target, form['location'])
            base = urllib.parse.urlsplit(self.base + '/')
            url = urllib.parse.urlsplit(absolute)
            if (url.scheme, url.netloc) != (base.scheme, base.netloc) or not url.path.startswith(base.path):
                raise RuntimeError('Login redirect left the fixture origin')
            target = url.path[len(base.path):] + ('?' + url.query if url.query else '')
            if url.path.rsplit('/', 1)[-1] not in LOGIN_TARGETS:
                raise RuntimeError('Unexpected login redirect target')
            form = self.request(target)
        if form['status'] != 200:
            raise RuntimeError('Login form unavailable')
        result = self.request(target, {'action': 'login', 'login_username': username,
                                            'login_password': password})
        if result['status'] >= 400 or ('login_username' in result['body'] and result['status'] == 200):
            raise RuntimeError('Login failed for ' + username)
        return result


def cli_refused(response):
    # Some PHP CLI entry points use a shebang that mod_php emits before the guard.
    body = response['body'].strip()
    return (response['status'] == 404 and body in ('', '#!/usr/bin/env php')) \
        or 'only meant to run at the command line' in body


def denied_probe(entry):
    # Directly inside the denied directory, so a deny in a subdirectory
    # cannot stand in for a missing one on the directory itself.
    return entry + 'index.php' if entry.endswith('/') else entry


def stage_denied_paths(rig, rows):
    """Put every tracked .htaccess and a file at every denied probe into the image.

    .dockerignore drops cache/, docs/, tests/ and .php-cs-fixer.php, so without
    this those rows would answer 404 whether or not Apache denies them.
    """
    for htaccess in harness.run(['git', '-C', str(ROOT), 'ls-files', '*.htaccess'])['stdout'].split():
        rig.compose('exec', '-T', '-u', 'www-data', 'web', 'sh', '-c', 'mkdir -p "$(dirname "$1")" && cat > "$1"',
                    'sh', WEBROOT + htaccess, data=(ROOT / htaccess).read_text())
    canaries = [denied_probe(entry) for entry, gate, _ in rows if gate == 'web-server-denied']
    canaries += DENIED_EXTRA
    for path in canaries:
        rig.command('sh', '-c', 'test -e "$1" || { mkdir -p "$(dirname "$1")" && printf "%s" "$2" > "$1"; }',
                    'sh', WEBROOT + path, ('<?php print "%s";' % CANARY) if path.endswith('.php') else CANARY, check=True)


def page_assets(body):
    """Same-origin scripts and stylesheets a page loads, without cache busters."""
    urls = re.findall(r'<(?:script[^>]+src|link[^>]+href)=[\'"]([^\'"]+\.(?:js|css))(?:\?[^\'"]*)?[\'"]', body)
    return sorted({urllib.parse.urlsplit(u).path.lstrip('/') for u in urls if not urllib.parse.urlsplit(u).netloc})


def refusal(response):
    return next((name for name, test in REFUSALS if test(response)), None)


def admitted(client, url, response):
    """An ID route admits its row with HTTP 200.

    One route hands off instead: an External Link whose content is an installed
    file redirects to its native link.php page. That counts only when the
    redirect names that page for the same ID and the page itself admits the
    same session, so a redirect to the login entry or anywhere else still fails.
    """
    if response['status'] == 200:
        return True
    link = re.fullmatch(r'app\.php/links/([1-9][0-9]*)/view', url)
    if link is None or response['status'] != 302:
        return False
    target = urllib.parse.urlsplit(response['location'])
    if target.netloc not in ('', urllib.parse.urlsplit(client.base).netloc):
        return False
    if target.path.rsplit('/', 1)[-1] != 'link.php' or target.query != 'id=' + link[1]:
        return False
    native = client.request('link.php?id=' + link[1])
    return native['status'] == 200 and refusal(native) is None


def has_feature_realm(entry):
    """These migrated pages require a feature grant in addition to Console."""
    legacy = {'gprint_presets.php', 'vdef.php', 'cdef.php', 'automation_templates.php', 'automation_snmp.php', 'automation_networks.php', 'automation_devices.php', 'color_templates.php',
              'color_templates_items.php', 'aggregate_templates.php', 'host_templates.php',
              'color.php', 'links.php', 'data_input.php', 'rrdcheck.php', 'data_source_profiles.php', 'graph_templates_inputs.php',
              'templates_export.php', 'templates_import.php', 'package_import.php',
              'data_queries.php', 'data_debug.php', 'rrdcleaner.php', 'spikekill.php', 'auth_profile.php'}
    prefixes = ('account/profile', 'account/api-tokens', 'queue-inspection', 'graph-presentation', 'collection-references', 'function-references',
                'template-dependencies', 'references', 'operations', 'report-plugin', 'usage',
                'configuration', 'template-details', 'relationships', 'graphing/gprint-presets',
                'graph-definitions/vdefs',
                'graph-definitions/cdefs', 'automation/templates', 'graphing/color-templates',
                'graphing/color-template-items', 'aggregate-templates',
                'inventory/device-templates', 'graphing/colors', 'links', 'data-inputs',
                'utilities/rrd-check', 'utilities/rrd-cleaner', 'graphing/spike-removal', 'utilities/system', 'graphing/data-source-profiles', 'graphing/data-source-debug', 'graphing/graph-templates', 'management',
                'templates/devices', 'templates/graphs', 'templates/data-sources', 'templates/aggregates',
                'templates/export', 'templates/import', 'templates/packages',
                'data-collection/queries', 'automation/snmp-options', 'automation/graph-rules',
                'automation/tree-rules', 'automation/networks', 'utilities/notification-receivers',
                'administration/users', 'administration/user-groups', 'administration/domains', 'automation/discovered-devices', 'data-collection/collectors', 'graphing/trees', 'utilities/rrd-candidates', 'utilities/snmp-objects', 'utilities/snmp-notifications', 'utilities/login-history', 'alerting')
    return entry in legacy or any(entry == 'app.php/' + prefix or
                                 entry.startswith('app.php/' + prefix + '/')
                                 for prefix in prefixes)



# These graph routes accept only the server-created context handed off by their physical page.
NATIVE_GRAPH_ROUTES = {
    'symfony:graphing_browser', 'symfony:graphing_viewer_realtime',
    'symfony:graphing_display_detail', 'symfony:graphing_display_export',
}


def authentication_only(entry, gate, detail):
    """Authenticated feature routes still need the realm-withdrawal probes."""
    return gate == 'authenticated' or ('AuthenticatedAccess' in detail and not has_feature_realm(entry))


def api_token_only(detail):
    """The API takes a token from the Authorization header and nothing else."""
    return 'API token firewall' in detail and 'KADUPUL_MCP_HOSTS' not in detail


def probe_api_token_route(url, clients, failures, observed):
    """No browser session opens an API route, not even an administrator's."""
    # The same kernel answers through both front controllers.
    paths = (url, 'public/index.php' + url.removeprefix('app.php'))
    for name, client in clients:
        for path in paths:
            response = client.request(path)
            if response['status'] != 401:
                failures.append('%s GET %s: expected HTTP 401 without a token, got HTTP %d' % (name, path, response['status']))
            observed.setdefault('%s API status:%d' % (name, response['status']), []).append(path)
    return len(clients) * len(paths)


def probe_mcp_endpoint(clients, failures, observed):
    """An install that does not name its MCP hosts has no MCP server."""
    paths = ('app.php/mcp', 'public/index.php/mcp')
    for name, client in clients:
        for path in paths:
            status = client.request(path)['status']
            if status != 404:
                failures.append('%s GET %s: expected HTTP 404 while MCP is off, got HTTP %d' % (name, path, status))
            observed.setdefault('%s MCP status:%d' % (name, status), []).append(path)
    return len(clients) * len(paths)


def api_probe_gaps(rows, observed):
    """The sweep must have probed every API route as every kind of caller."""
    expected = 2 * sum(api_token_only(detail) for _, _, detail in rows)
    if expected == 0:
        return ['the inventory has no API routes']
    refused = {name: len(observed.get(name + ' API status:401', [])) for name in ('anonymous', 'norealm', 'console', 'admin')}
    return ['%s: %d of %d API probes were refused with HTTP 401' % (name, count, expected)
            for name, count in refused.items() if count != expected]


def sample(entry, detail, ids):
    """Use concrete parent/child rows; never turn a missing fixture into a 404."""
    prefix = next((key for key in sorted(ids, key=len, reverse=True)
                   if entry.startswith('app.php/' + key + '/')), None)
    parameters = ids.get(prefix, {})
    if isinstance(parameters, int):
        parameters = {'id': parameters}
    requirements_text = detail.split('requirements=', 1)[1].split(';', 1)[0] if 'requirements=' in detail else ''
    requirements = dict(re.findall(r'(\w+)=([A-Za-z_]+(?:\|[A-Za-z_]+)*)', requirements_text))

    def value(match):
        name = match[1]
        if name in parameters:
            return str(parameters[name])
        if name in requirements:
            return requirements[name].split('|')[0]
        raise ValueError('Missing concrete route fixture: ' + entry + ' {' + name + '}')
    url = re.sub(r'\{(\w+)(?:<[^>]+>)?\}', value, entry)
    # Some GET confirmations need a selection to render; a fixture may bind
    # a fixed query to one route template (pairs, so oids[] stays a list).
    query = parameters.get('query', {}).get(entry)
    return url + '?' + urllib.parse.urlencode(query) if query else url


def route_fixtures(rig, rows, ids):
    """Add rows for each migrated route family present in this branch."""
    ids['inventory/devices'] = ids['devices']
    ids['inventory/sites'] = ids['sites']

    def present(prefix):
        return any(entry.startswith('app.php/' + prefix) for entry, _, _ in rows)

    if present('account/api-tokens/'):
        # Every probe is refused by the realm or its form token before the token is looked up.
        ids['account/api-tokens'] = {'id': 1}
    if present('utilities/maintenance/'):
        # Hyphenated operations escape the requirements sampler; every probe here must be refused.
        ids['utilities/maintenance'] = {'operation': 'resource-cache'}
    if present('graphing/gprint-presets'):
        ids['graphing/gprint-presets'] = {'id': int(rig.sql('SELECT MIN(id) FROM graph_templates_gprint').strip())}
    if present('graphing/data-source-profiles'):
        parent, child = map(int, rig.sql('SELECT data_source_profile_id,id FROM data_source_profiles_rra ORDER BY id LIMIT 1').split())
        ids['graphing/data-source-profiles'] = {'id': parent, 'rraId': child}
    if present('graphing/data-source-debug'):
        # Every probe is refused by the realm before the controller reads the id.
        ids['graphing/data-source-debug'] = {'id': int(rig.sql('SELECT COALESCE(MIN(id), 1) FROM data_local').strip())}
    if present('graphing/graph-templates'):
        template = int(rig.sql("INSERT INTO graph_templates (hash,name) VALUES (MD5('entry-sweep'),'entry-sweep'); SELECT LAST_INSERT_ID()").strip())
        graph_input = int(rig.sql(f"INSERT INTO graph_template_input (hash,graph_template_id,name,description,column_name) VALUES (MD5('entry-sweep-input'),{template},'entry-sweep','','title'); SELECT LAST_INSERT_ID()").strip())
        ids['graphing/graph-templates'] = {'templateId': template, 'inputId': graph_input}
    if present('templates/graphs/'):
        # A seeded graph template and one of its items, so the editor and item routes sample real rows.
        parent, child = map(int, rig.sql('SELECT graph_template_id,id FROM graph_templates_item WHERE local_graph_id=0 AND graph_template_id>0 ORDER BY id LIMIT 1').split())
        ids['templates/graphs'] = {'id': parent, 'item': child}
    if present('graphing/color-templates'):
        parent, child = map(int, rig.sql('SELECT color_template_id,color_template_item_id FROM color_template_items ORDER BY color_template_item_id LIMIT 1').split())
        ids['graphing/color-templates'] = {'id': parent, 'itemId': child}
    for kind in ('vdef', 'cdef'):
        if present('graph-definitions/' + kind + 's'):
            parent, child = map(int, rig.sql('SELECT ' + kind + '_id,id FROM ' + kind + '_items ORDER BY id LIMIT 1').split())
            ids['graph-definitions/' + kind + 's'] = {'id': parent, kind + 'Id': parent, 'itemId': child}
    if present('settings/{tab}'):
        # Every installation has the General tab; the route needs no row.
        ids['settings'] = {'tab': 'general'}
    if present('reports/{scope}/{id}'):
        # A disabled report with one text item: nothing is mailed or rendered from it.
        report = rig.sql("SELECT MIN(r.id) FROM reports r INNER JOIN user_auth u ON u.id = r.user_id WHERE u.username = 'admin'").strip()
        if not report.isdecimal() or int(report) < 1:
            report = rig.sql("INSERT INTO reports (user_id,name,from_name,from_email,email,bcc,enabled) SELECT id,'entry-sweep','','','','','' FROM user_auth WHERE username = 'admin'; SELECT LAST_INSERT_ID()").strip()
        item = rig.sql("INSERT INTO reports_items (report_id,item_type,item_text,sequence) VALUES (%d,2,'entry-sweep',1); SELECT LAST_INSERT_ID()" % int(report)).strip()
        ids['reports'] = {'id': int(report), 'item': int(item)}
    if present('automation/templates'):
        template = int(rig.sql("INSERT INTO automation_templates (host_template,availability_method,sysDescr,sequence) SELECT MIN(id),2,'entry-sweep',1 FROM host_template; SELECT LAST_INSERT_ID()").strip())
        ids['automation/templates'] = {'id': template}
    if present('automation/graph-rules/'):
        # Disabled, so the sweep never creates graphs from it.
        rule = int(rig.sql("INSERT INTO automation_graph_rules (name,snmp_query_id,graph_type_id,enabled) VALUES ('entry-sweep',0,0,''); SELECT LAST_INSERT_ID()").strip())
        ids['automation/graph-rules'] = {'id': rule}
        if present('automation/graph-rules/{id}/criteria/'):
            # One Device Selection criterion (rule_type 1) on that rule, so the edit,
            # move and delete routes sample a real item of the rule they name.
            item = int(rig.sql(f"INSERT INTO automation_match_rule_items (rule_id,rule_type,sequence,operation,field,operator,pattern) VALUES ({rule},1,1,0,'ht.name',1,'entry-sweep'); SELECT LAST_INSERT_ID()").strip())
            ids['automation/graph-rules']['item'] = item
    if present('automation/tree-rules/'):
        # Disabled, so the sweep never adds items to a tree from it.
        rule = int(rig.sql("INSERT INTO automation_tree_rules (name,tree_id,tree_item_id,leaf_type,host_grouping_type,enabled) SELECT 'entry-sweep',MIN(id),0,2,1,'' FROM graph_tree; SELECT LAST_INSERT_ID()").strip())
        ids['automation/tree-rules'] = {'id': rule}
        if present('automation/tree-rules/{id}/criteria/'):
            # The sampler probes the first kind, object, whose criteria are rule_type 3.
            item = int(rig.sql(f"INSERT INTO automation_match_rule_items (rule_id,rule_type,sequence,operation,field,operator,pattern) VALUES ({rule},3,1,0,'ht.name',1,'entry-sweep'); SELECT LAST_INSERT_ID()").strip())
            ids['automation/tree-rules']['item'] = item
    if present('automation/snmp-options/'):
        snmp = int(rig.sql("INSERT INTO automation_snmp (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()").strip())
        entry = int(rig.sql("INSERT INTO automation_snmp_items (snmp_id,sequence,snmp_version,snmp_community) VALUES (%d,1,2,'entry-sweep'); SELECT LAST_INSERT_ID()" % snmp).strip())
        ids['automation/snmp-options'] = {'id': snmp, 'entry': entry}
    if present('automation/networks/'):
        # Disabled and manual, so the sweep never schedules a discovery run.
        network = int(rig.sql("INSERT INTO automation_networks (name,subnet_range,enabled,sched_type,snmp_id) SELECT 'entry-sweep','192.0.2.1','',1,MIN(id) FROM automation_snmp; SELECT LAST_INSERT_ID()").strip())
        ids['automation/networks'] = {'id': network}
    if present('aggregate-templates'):
        template = int(rig.sql("INSERT INTO aggregate_graph_templates (name,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 'entry-sweep',MIN(gt.id),'',1,0,1,'',0,1 FROM graph_templates gt JOIN graph_templates_graph g ON g.graph_template_id=gt.id WHERE g.local_graph_id=0; SELECT LAST_INSERT_ID()").strip())
        rig.sql(f'INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES ({template})')
        ids['aggregate-templates'] = {'id': template}
    if present('templates/aggregates/'):
        # A task-owned aggregate template and the graph template it totals, so the edit
        # route and the create-for-graph-template route sample real rows.
        template = int(rig.sql("INSERT INTO aggregate_graph_templates (name,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 'entry-sweep-editor',MIN(gt.id),'',1,0,1,'',0,1 FROM graph_templates gt JOIN graph_templates_graph g ON g.graph_template_id=gt.id WHERE g.local_graph_id=0; SELECT LAST_INSERT_ID()").strip())
        rig.sql(f'INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES ({template})')
        graph = int(rig.sql(f'SELECT graph_template_id FROM aggregate_graph_templates WHERE id={template}').strip())
        ids['templates/aggregates'] = {'id': template, 'graphTemplateId': graph}
    if present('inventory/device-templates'):
        template = int(rig.sql("INSERT INTO host_template (name,class) VALUES ('entry-sweep','general'); SELECT LAST_INSERT_ID()").strip())
        ids['inventory/device-templates'] = {'id': template}
    if present('templates/devices/'):
        # A task-owned device template with one linked, task-owned graph template, so the
        # edit, link and unlink routes sample a real template and a real linked item.
        template = int(rig.sql("INSERT INTO host_template (name,class) VALUES ('entry-sweep-editor','general'); SELECT LAST_INSERT_ID()").strip())
        graph = int(rig.sql("INSERT INTO graph_templates (hash,name) VALUES (MD5('entry-sweep-device-template'),'entry-sweep-device-template'); SELECT LAST_INSERT_ID()").strip())
        rig.sql(f'INSERT INTO host_template_graph (host_template_id,graph_template_id) VALUES ({template},{graph})')
        # The requirement sampler stops at the hyphen in graph-templates, so the kind is bound here.
        ids['templates/devices'] = {'id': template, 'kind': 'graph-templates', 'item': graph}
    if present('data-inputs'):
        method = int(rig.sql("INSERT INTO data_input (name,hash,type_id,input_string) VALUES ('entry-sweep',MD5('entry-sweep'),1,'echo <value>'); SELECT LAST_INSERT_ID()").strip())
        field = int(rig.sql(f"INSERT INTO data_input_fields (data_input_id,name,data_name,input_output,sequence) VALUES ({method},'Value','value','in',1); SELECT LAST_INSERT_ID()").strip())
        ids['data-inputs'] = {'id': method, 'field': field}
    if present('data-collection/queries/'):
        query = int(rig.sql("INSERT INTO snmp_query (hash,xml_path,name,description,graph_template_id,data_input_id) VALUES (MD5('entry-sweep'),'<path_cacti>/resource/snmp_queries/interface.xml','entry-sweep','',0,2); SELECT LAST_INSERT_ID()").strip())
        # An association and a graph suggested value of it, for the association editor's child routes.
        graph = int(rig.sql(f"INSERT INTO snmp_query_graph (hash,snmp_query_id,name,graph_template_id) VALUES (MD5('entry-sweep-graph'),{query},'entry-sweep',0); SELECT LAST_INSERT_ID()").strip())
        value = int(rig.sql(f"INSERT INTO snmp_query_graph_sv (hash,snmp_query_graph_id,sequence,field_name,text) VALUES (MD5('entry-sweep-value'),{graph},1,'title','entry-sweep'); SELECT LAST_INSERT_ID()").strip())
        ids['data-collection/queries'] = {'id': query, 'graphId': graph, 'template': 0, 'valueId': value}
    if present('utilities/notification-receivers/'):
        receiver = int(rig.sql("INSERT INTO snmpagent_managers (hostname,description,disabled,max_log_size,snmp_username,snmp_password,snmp_auth_protocol,snmp_priv_passphrase,snmp_priv_protocol,snmp_message_type) VALUES ('127.0.0.1','entry-sweep','on',10,'','','','','',1); SELECT LAST_INSERT_ID()").strip())
        ids['utilities/notification-receivers'] = {'id': receiver}
        forwarding = 'app.php/utilities/notification-receivers/{id}/notifications/{operation}'
        if any(entry == forwarding for entry, _, _ in rows):
            # The forward/stop confirmation needs a real cached notification.
            # The installer's MIB cache stores OIDs with a leading dot; if the
            # cache is empty, add one in that form under the net-snmp test arc.
            oid = rig.sql("SELECT MIN(oid) FROM snmpagent_cache WHERE kind = 'Notification'").strip()
            if oid == 'NULL' or oid == '':
                oid = rig.sql("INSERT INTO snmpagent_cache (oid,name,mib,kind) VALUES ('.1.3.6.1.4.1.8072.9999.9999.1','entrySweepNotification','ENTRY-SWEEP-MIB','Notification'); SELECT oid FROM snmpagent_cache WHERE oid = '.1.3.6.1.4.1.8072.9999.9999.1'").strip()
            if len(oid) > 50 or not re.fullmatch(r'\.?[0-9]+(?:\.[0-9]+)*', oid):
                raise RuntimeError('Missing concrete notification oid')
            ids['utilities/notification-receivers']['query'] = {forwarding: [('oids[]', oid)]}
    if present('data-collection/collectors/'):
        # Fresh installs always have the main collector; reuse it rather than
        # seeding a remote one the sweep could try to reach.
        collector = rig.sql('SELECT MIN(id) FROM poller').strip()
        if not collector.isdecimal() or int(collector) < 1:
            raise RuntimeError('Missing concrete collector')
        ids['data-collection/collectors'] = {'id': int(collector)}
    if present('graphing/trees/'):
        ids['graphing/trees'] = {'id': int(rig.sql('SELECT MIN(id) FROM graph_tree').strip())}
    if present('graphing/graphs/{id}'):
        # An untemplated graph with one item, so the item routes name a real child.
        graph = int(rig.sql("INSERT INTO graph_local (host_id) VALUES (%d); SET @entry_graph = LAST_INSERT_ID(); INSERT INTO graph_templates_graph (local_graph_id,title,title_cache) VALUES (@entry_graph,'entry-sweep','entry-sweep'); SELECT @entry_graph" % ids['devices']).strip())
        item = int(rig.sql(f"INSERT INTO graph_templates_item (local_graph_id,graph_type_id,text_format,sequence) VALUES ({graph},1,'entry-sweep',1); SELECT LAST_INSERT_ID()").strip())
        ids['graphing/graphs'] = {'id': graph, 'item': item}
    # Every probe is refused before the row is looked up.
    if present('v1/devices/'):
        ids['v1/devices'] = {'device': ids['devices']}
    if present('v1/graphs/'):
        ids['v1/graphs'] = {'graph': ids.get('graphing/graphs', {}).get('id', 1)}
    # Graph ids live in the daemon. Every probe is refused at the firewall, before one is looked up.
    if present('v1/graph/resources/'):
        ids['v1/graph/resources'] = {'resource': 'kr_00000000000000000000000001'}
    if present('v1/graph/scopes/'):
        ids['v1/graph/scopes'] = {'scope': 'ks_00000000000000000000000001'}
    if present('graphing/data-sources/{id}'):
        # An inactive data source with one item: nothing polls it.
        source = int(rig.sql("INSERT INTO data_local (host_id) VALUES (%d); SET @entry_source = LAST_INSERT_ID(); INSERT INTO data_template_data (local_data_id,name,name_cache,active) VALUES (@entry_source,'entry-sweep','entry-sweep',''); SELECT @entry_source" % ids['devices']).strip())
        item = int(rig.sql(f"INSERT INTO data_template_rrd (local_data_id,data_source_name,data_source_type_id) VALUES ({source},'entry_sweep',1); SELECT LAST_INSERT_ID()").strip())
        ids['graphing/data-sources'] = {'id': source, 'rrdId': item}
    if present('graphing/aggregates/{id}'):
        # The route names the aggregate by its local graph, not by its aggregate_graphs row.
        graph = int(rig.sql("INSERT INTO graph_local (host_id) VALUES (0); SET @entry_graph = LAST_INSERT_ID(); INSERT INTO graph_templates_graph (local_graph_id,title,title_cache) VALUES (@entry_graph,'entry-sweep-aggregate','entry-sweep-aggregate'); INSERT INTO aggregate_graphs (aggregate_template_id,local_graph_id,title_format,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 0,@entry_graph,'entry-sweep-aggregate',MIN(id),'',1,0,1,'',0,1 FROM graph_templates; SELECT @entry_graph").strip())
        ids['graphing/aggregates'] = {'id': graph}
    if present('templates/data-sources/{id}'):
        # A seeded data template and one of its items.
        parent, child = map(int, rig.sql('SELECT data_template_id,id FROM data_template_rrd WHERE local_data_id=0 AND data_template_id>0 ORDER BY id LIMIT 1').split())
        ids['templates/data-sources'] = {'id': parent, 'item': child}
    if present('administration/domains/{id}'):
        # Disabled, so the login form never offers it.
        domain = int(rig.sql("INSERT INTO user_domains (domain_name,type,enabled) VALUES ('entry-sweep',1,''); SELECT LAST_INSERT_ID()").strip())
        rig.sql("INSERT INTO user_domains_ldap (domain_id,server,port,port_ssl,proto_version,encryption,referrals,mode,dn,group_require,group_dn,group_attrib,group_member_type,search_base,search_filter,specific_dn,specific_password) VALUES (%d,'sweep.invalid',389,636,3,0,0,0,'','','','',1,'','','','')" % domain)
        ids['administration/domains'] = {'id': domain}
    if present('administration/user-groups/{id}'):
        # A disabled group without members or grants.
        group = int(rig.sql("INSERT INTO user_auth_group (name,description,enabled) VALUES ('entry-sweep-admin','',''); SELECT LAST_INSERT_ID()").strip())
        ids['administration/user-groups'] = {'id': group}
    if present('administration/users/{id}'):
        # The built-in guest account: neither the signed-in administrator nor a sweep caller.
        ids['administration/users'] = {'id': int(rig.sql("SELECT id FROM user_auth WHERE username = 'guest'").strip())}
    if present('graphing/colors'):
        ids['graphing/colors'] = {'id': int(rig.sql('SELECT MIN(id) FROM colors').strip())}
    if present('links'):
        ids['links'] = {'id': 1}
    if present('alerting/'):
        # A rule that cannot fire and an already closed incident on a real
        # series; alerting_enable stays off, so no evaluation or mail runs.
        series = rig.sql('SELECT local_data_id, data_source_name FROM data_template_rrd WHERE local_data_id > 0 ORDER BY id LIMIT 1').split()
        if len(series) != 2:
            series = rig.sql("INSERT INTO data_local (host_id) VALUES (%d); SET @entry_source = LAST_INSERT_ID(); INSERT INTO data_template_rrd (local_data_id,data_source_name) VALUES (@entry_source,'entry_sweep'); SELECT @entry_source, 'entry_sweep'" % ids['devices']).split()
        if len(series) != 2 or not series[0].isdecimal() or not re.fullmatch(r'[A-Za-z0-9_]{1,19}', series[1]):
            raise RuntimeError('Missing concrete alerting series')
        source, rrd = int(series[0]), series[1]
        rule = rig.sql("INSERT INTO alert_rule (local_data_id,rrd_name,kind,comparator,trigger_threshold,clear_threshold,for_cycles) VALUES (%d,'%s','threshold','gt',1e300,1e299,1); SELECT LAST_INSERT_ID()" % (source, rrd)).strip()
        if not rule.isdecimal() or int(rule) < 1:
            raise RuntimeError('Missing concrete alerting rule')
        incident = rig.sql("INSERT INTO alert_incident (rule_id,status,opened_at,ended_at,local_data_id,rrd_name,rule_kind) VALUES (%s,'closed',UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),%d,'%s','threshold'); SELECT LAST_INSERT_ID()" % (rule, source, rrd)).strip()
        if not incident.isdecimal() or int(incident) < 1:
            raise RuntimeError('Missing concrete alerting incident')
        ids['alerting/rules'] = {'id': int(rule)}
        ids['alerting/incidents'] = {'id': int(incident)}
    for prefix, table in (('management/graph-template-items', 'graph_templates'),
                          ('management/graph-template-inputs', 'graph_templates'),
                          ('management/device-template-graphs', 'host_template'),
                          ('management/data-query-graphs', 'snmp_query')):
        if present(prefix):
            parent = rig.sql('SELECT MIN(id) FROM ' + table).strip()
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete management parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}


    # Fresh installations may have empty template, rule, domain and receiver
    # catalogs. Create a disabled, fixture-owned parent only when a sampled
    # detail route needs one, so a missing parent cannot satisfy a denial.
    parent_inserts = {
        'aggregate_graph_templates': "INSERT INTO graph_templates (name) SELECT 'entry-sweep' WHERE NOT EXISTS (SELECT 1 FROM graph_templates); INSERT INTO aggregate_graph_templates (name,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 'entry-sweep',MIN(id),'',1,0,1,'',0,1 FROM graph_templates; SET @entry_aggregate_id = LAST_INSERT_ID(); INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES (@entry_aggregate_id); SELECT @entry_aggregate_id",
        'snmpagent_managers': "INSERT INTO snmpagent_managers (hostname, description, disabled, max_log_size, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_message_type) VALUES ('127.0.0.1', 'entry-sweep', 'on', 10, '', '', 'MD5', '', 'DES', 1); SELECT LAST_INSERT_ID()",
        'graph_templates': "INSERT INTO graph_templates (hash,name) VALUES (MD5('entry-sweep-graph'),'entry-sweep'); SELECT LAST_INSERT_ID()",
        'host_template': "INSERT INTO host_template (name, class) VALUES ('entry-sweep', 'general'); SELECT LAST_INSERT_ID()",
        'data_template': "INSERT INTO data_template (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'snmp_query': "INSERT INTO snmp_query (hash,xml_path,name,description,graph_template_id,data_input_id) VALUES (MD5('entry-sweep-query'),'<path_cacti>/resource/snmp_queries/interface.xml','entry-sweep','',0,2); SELECT LAST_INSERT_ID()",
        'automation_snmp': "INSERT INTO automation_snmp (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_graph_rules': "INSERT INTO automation_graph_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_tree_rules': "INSERT INTO automation_tree_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_networks': "INSERT INTO automation_networks (name,enabled) VALUES ('entry-sweep',''); SELECT LAST_INSERT_ID()",
        'graph_tree': "INSERT INTO graph_tree (name,enabled) VALUES ('entry-sweep',''); SELECT LAST_INSERT_ID()",
        'user_domains': "INSERT INTO user_domains (domain_name,enabled) VALUES ('entry-sweep',''); SELECT LAST_INSERT_ID()",
    }

    def parent_id(table, key='id'):
        value = rig.sql('SELECT MIN(' + key + ') FROM ' + table).strip()
        if (not value.isdecimal() or int(value) < 1) and table in parent_inserts:
            value = rig.sql(parent_inserts[table]).strip()
        return value

    template_details = {
        'data-settings': 'data_template', 'data-input-fields': 'data_template',
        'data-graph-templates': 'data_template', 'data-query-mappings': 'data_template',
        'graph-settings': 'graph_templates', 'graph-data-sources': 'graph_templates',
        'graph-query-mappings': 'graph_templates', 'graph-aggregate-templates': 'graph_templates',
        'aggregate-settings': 'aggregate_graph_templates', 'aggregate-graph-settings': 'aggregate_graph_templates',
    }
    for route, table in template_details.items():
        prefix = 'template-details/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete template parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    configuration_tables = {'device-templates': 'host_template', 'data-queries': 'snmp_query', 'graph-rules': 'automation_graph_rules', 'tree-rules': 'automation_tree_rules', 'discovery-settings': 'automation_networks', 'discovery-schedules': 'automation_networks', 'collectors': 'poller', 'graph-trees': 'graph_tree', 'authentication-domains': 'user_domains', 'notification-receivers': 'snmpagent_managers'}
    for route, table in configuration_tables.items():
        prefix = 'configuration/' + route
        if present(prefix):
            key = 'domain_id' if table == 'user_domains' else 'id'
            parent = parent_id(table, key)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete configuration parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    usage_tables = {'device-template-devices': 'host_template', 'data-template-instances': 'data_template', 'graph-template-instances': 'graph_templates', 'aggregate-template-instances': 'aggregate_graph_templates', 'query-devices': 'snmp_query', 'snmp-option-networks': 'automation_snmp', 'tree-rule-destination': 'automation_tree_rules', 'tree-items': 'graph_tree', 'collector-devices': 'poller', 'network-discoveries': 'automation_networks'}
    for route, table in usage_tables.items():
        prefix = 'usage/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete usage parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    collection_tables = {'collector-sites': 'poller', 'collector-device-templates': 'poller', 'collector-query-assignments': 'poller', 'collector-data-templates': 'poller', 'collector-graph-templates': 'poller', 'collector-reindex-summary': 'poller', 'query-reindex-summary': 'snmp_query', 'tree-automation-rules': 'graph_tree', 'graph-template-automation-rules': 'graph_templates', 'query-automation-rules': 'snmp_query'}
    for route, table in collection_tables.items():
        prefix = 'collection-references/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete collection parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    queue_tables = {'collector-polling-cache': 'poller', 'collector-polling-schedules': 'poller', 'collector-pending-samples': 'poller', 'collector-rejected-samples': 'poller', 'collector-boost-backlog': 'poller', 'data-template-polling-cache': 'data_template', 'data-template-polling-schedules': 'data_template', 'data-template-pending-samples': 'data_template', 'data-template-rejected-samples': 'data_template', 'data-template-boost-backlog': 'data_template'}
    for route, table in queue_tables.items():
        prefix = 'queue-inspection/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete queue parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    presentation_tables = {'graph-scaling': 'graph_templates', 'graph-grid': 'graph_templates', 'graph-axes': 'graph_templates', 'graph-legend': 'graph_templates', 'graph-units': 'graph_templates', 'aggregate-scaling': 'aggregate_graph_templates', 'aggregate-grid': 'aggregate_graph_templates', 'aggregate-axes': 'aggregate_graph_templates', 'aggregate-legend': 'aggregate_graph_templates', 'aggregate-units': 'aggregate_graph_templates'}
    for route, table in presentation_tables.items():
        prefix = 'graph-presentation/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete presentation parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    if present('report-plugin'):
        # Fixture-owned records prevent missing parents from satisfying denials.
        report = rig.sql("INSERT INTO reports (user_id, name, from_name, from_email, email, bcc) "
                         "SELECT id, 'entry-sweep-report', '', '', '', '' FROM user_auth WHERE username = 'admin'; "
                         "SELECT LAST_INSERT_ID()").strip()
        plugin = rig.sql("INSERT INTO plugin_config (directory, name, status) VALUES ('entry-sweep-plugin', 'Entry sweep plugin', 0); SELECT LAST_INSERT_ID()").strip()
        if not report.isdecimal() or int(report) < 1 or not plugin.isdecimal() or int(plugin) < 1:
            raise RuntimeError('Missing concrete report/plugin fixture')
        for route in ['report-settings', 'report-schedules', 'report-items', 'my-report-settings', 'my-report-schedules', 'my-report-items', 'plugin-details', 'plugin-hooks', 'plugin-realms', 'plugin-database-changes']:
            if present('report-plugin/' + route):
                ids['report-plugin/' + route] = {'id': int(plugin if route.startswith('plugin-') else report)}

    operational_tables = {'network-notifications': 'automation_networks', 'network-last-run': 'automation_networks', 'network-scan-queue': 'automation_networks', 'network-processes': 'automation_networks', 'collector-timings': 'poller', 'collector-networks': 'poller', 'collector-discovery-processes': 'poller', 'collector-command-summary': 'poller', 'collector-polling-statistics': 'poller', 'collector-synchronization': 'poller'}
    for route, table in operational_tables.items():
        prefix = 'operations/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete operational parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    reference_tables = {'domain-directory-settings': ('user_domains', 'domain_id'), 'domain-accounts': ('user_domains', 'domain_id'), 'user-login-history': ('user_auth', 'id'), 'user-owned-reports': ('user_auth', 'id'), 'data-template-output-fields': ('data_template', 'id'), 'graph-template-colors': ('graph_templates', 'id'), 'graph-template-source-definitions': ('graph_templates', 'id'), 'graph-template-input-bindings': ('graph_templates', 'id'), 'graph-template-print-formats': ('graph_templates', 'id'), 'aggregate-template-color-items': ('aggregate_graph_templates', 'id')}
    for route, (table, key) in reference_tables.items():
        prefix = 'references/' + route
        if present(prefix):
            parent = parent_id(table, key)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete reference parent: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    dependency_tables = {'device-template-automation-selectors': 'host_template', 'data-template-profile-settings': 'data_template', 'data-template-consolidation-functions': 'data_template', 'data-template-retention': 'data_template', 'data-template-output-mappings': 'data_template', 'graph-template-query-suggestions': 'graph_templates', 'graph-template-data-suggestions': 'graph_templates', 'data-template-query-suggestions': 'data_template', 'device-template-print-formats': 'host_template', 'device-template-source-definitions': 'host_template'}
    for route, table in dependency_tables.items():
        prefix = 'template-dependencies/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete template dependency owner: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    function_tables = {'graph-template-cdefs': 'graph_templates', 'graph-template-vdefs': 'graph_templates', 'device-template-cdefs': 'host_template', 'device-template-vdefs': 'host_template', 'data-template-cdefs': 'data_template', 'data-template-vdefs': 'data_template', 'query-cdefs': 'snmp_query', 'query-vdefs': 'snmp_query', 'aggregate-base-cdefs': 'aggregate_graph_templates', 'aggregate-override-cdefs': 'aggregate_graph_templates'}
    for route, table in function_tables.items():
        prefix = 'function-references/' + route
        if present(prefix):
            parent = parent_id(table)
            if not parent.isdecimal() or int(parent) < 1:
                raise RuntimeError('Missing concrete function reference owner: ' + prefix)
            ids[prefix] = {'id': int(parent)}

    metadata_tables = {'graph-input-items': 'graph_template_input', 'query-data-sources': 'snmp_query_graph',
                       'query-graph-suggestions': 'snmp_query_graph', 'query-data-suggestions': 'snmp_query_graph',
                       'query-device-templates': 'snmp_query', 'graph-device-templates': 'graph_templates',
                       'mib-objects': 'snmpagent_mibs', 'mib-conventions': 'snmpagent_mibs', 'mib-notification-attributes': 'snmpagent_mibs'}
    metadata_inserts = {
        'graph_template_input': "INSERT INTO graph_template_input (name,graph_template_id) SELECT 'entry-sweep',MIN(id) FROM graph_templates; SELECT LAST_INSERT_ID()",
        'snmp_query_graph': "INSERT INTO snmp_query_graph (name,snmp_query_id) SELECT 'entry-sweep',MIN(id) FROM snmp_query; SELECT LAST_INSERT_ID()",
        'snmpagent_mibs': "INSERT INTO snmpagent_mibs (name,file) VALUES ('ENTRY-SWEEP-MIB',''); SELECT LAST_INSERT_ID()",
    }
    for route, table in metadata_tables.items():
        prefix = 'management/' + route
        if present(prefix):
            value = rig.sql('SELECT MIN(id) FROM ' + table).strip()
            if (not value.isdecimal() or int(value) < 1) and table in metadata_inserts:
                value = rig.sql(metadata_inserts[table]).strip()
            if not value.isdecimal() or int(value) < 1:
                raise RuntimeError('Missing concrete metadata parent: ' + prefix)
            ids[prefix] = {'id': int(value)}

    instance_parents = {
        'graph-items': 'graph', 'graph-data-sources': 'graph',
        'aggregate-members': 'aggregate', 'data-source-definitions': 'source',
        'data-source-graphs': 'source', 'report-items': 'report',
        'my-report-items': 'report', 'tree-items': 'tree',
        'collector-devices': 'collector', 'network-devices': 'network',
    }
    instance_queries = {
        'graph': 'SELECT MIN(gl.id) FROM graph_local gl INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id',
        'source': 'SELECT MIN(dl.id) FROM data_local dl INNER JOIN data_template_data dtd ON dtd.local_data_id = dl.id',
        'aggregate': 'SELECT MIN(ag.id) FROM aggregate_graphs ag INNER JOIN graph_local gl ON gl.id = ag.local_graph_id INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id',
        'report': "SELECT MIN(r.id) FROM reports r INNER JOIN user_auth u ON u.id = r.user_id WHERE u.username = 'admin'",
        'tree': 'SELECT MIN(id) FROM graph_tree',
        'collector': 'SELECT MIN(id) FROM poller',
        'network': 'SELECT MIN(id) FROM automation_networks',
    }
    # Fresh installations may have no local graphs, data sources or reports.
    # Seed only fixture-owned configuration: no polling, discovery or mail runs.
    instance_inserts = {
        'graph': "INSERT INTO graph_local (host_id) VALUES ({device}); SET @entry_graph = LAST_INSERT_ID(); INSERT INTO graph_templates_graph (local_graph_id,title_cache) VALUES (@entry_graph,'entry-sweep'); SELECT @entry_graph",
        'source': "INSERT INTO data_local (host_id) VALUES ({device}); SET @entry_source = LAST_INSERT_ID(); INSERT INTO data_template_data (local_data_id,name_cache) VALUES (@entry_source,'entry-sweep'); SELECT @entry_source",
        'aggregate': "INSERT INTO graph_local (host_id) VALUES ({device}); SET @entry_graph = LAST_INSERT_ID(); INSERT INTO graph_templates_graph (local_graph_id,title_cache) VALUES (@entry_graph,'entry-sweep'); INSERT INTO aggregate_graphs (aggregate_template_id,local_graph_id,title_format,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) VALUES (0,@entry_graph,'entry-sweep',0,'',1,0,1,'',0,0); SELECT LAST_INSERT_ID()",
        'report': "INSERT INTO reports (user_id,name,from_name,from_email,email,bcc,enabled) SELECT id,'entry-sweep','','','','','' FROM user_auth WHERE username = 'admin'; SELECT LAST_INSERT_ID()",
        'tree': "INSERT INTO graph_tree (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'network': "INSERT INTO automation_networks (name,enabled) VALUES ('entry-sweep',''); SELECT LAST_INSERT_ID()",
    }
    instance_ids = {}
    for route, kind in instance_parents.items():
        prefix = 'management/' + route
        if not present(prefix):
            continue
        if kind not in instance_ids:
            value = rig.sql(instance_queries[kind]).strip()
            if (not value.isdecimal() or int(value) < 1) and kind in instance_inserts:
                value = rig.sql(instance_inserts[kind].format(device=ids['devices'])).strip()
            if not value.isdecimal() or int(value) < 1:
                raise RuntimeError('Missing concrete instance parent: ' + prefix)
            instance_ids[kind] = int(value)
        ids[prefix] = {'id': instance_ids[kind]}

    relationship_tables = {'device-template-queries': 'host_template', 'data-template-definitions': 'data_template', 'aggregate-template-items': 'aggregate_graph_templates', 'snmp-option-entries': 'automation_snmp', 'graph-rule-device-criteria': 'automation_graph_rules', 'graph-rule-query-criteria': 'automation_graph_rules', 'tree-rule-device-criteria': 'automation_tree_rules', 'tree-rule-steps': 'automation_tree_rules', 'receiver-subscriptions': 'snmpagent_managers', 'receiver-history': 'snmpagent_managers'}
    # Existing aggregate/device-template fixtures must be created before their
    # relationship IDs are sampled. Fresh installs also have empty rule and
    # receiver catalogs; create disabled, task-owned parents only when needed.
    relationship_inserts = {
        'aggregate_graph_templates': "INSERT INTO graph_templates (name) SELECT 'entry-sweep' WHERE NOT EXISTS (SELECT 1 FROM graph_templates); INSERT INTO aggregate_graph_templates (name,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 'entry-sweep',MIN(id),'',1,0,1,'',0,1 FROM graph_templates; SET @entry_aggregate_id = LAST_INSERT_ID(); INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES (@entry_aggregate_id); SELECT @entry_aggregate_id",
        'host_template': "INSERT INTO host_template (name, class) VALUES ('entry-sweep', 'general'); SELECT LAST_INSERT_ID()",
        'data_template': "INSERT INTO data_template (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_snmp': "INSERT INTO automation_snmp (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_graph_rules': "INSERT INTO automation_graph_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_tree_rules': "INSERT INTO automation_tree_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'snmpagent_managers': "INSERT INTO snmpagent_managers (hostname, description, disabled, max_log_size, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_message_type) VALUES ('127.0.0.1', 'entry-sweep', 'on', 10, '', '', 'MD5', '', 'DES', 1); SELECT LAST_INSERT_ID()",
    }
    for route, table in relationship_tables.items():
        prefix = 'relationships/' + route
        if present(prefix):
            value = rig.sql('SELECT MIN(id) FROM ' + table).strip()
            if (not value.isdecimal() or int(value) < 1) and table in relationship_inserts:
                value = rig.sql(relationship_inserts[table]).strip()
            if not value.isdecimal() or int(value) < 1:
                raise ValueError('Missing concrete relationship parent: ' + prefix)
            ids[prefix] = {'id': int(value)}

    relationship_tables = {'device-template-queries': 'host_template', 'data-template-definitions': 'data_template', 'aggregate-template-items': 'aggregate_graph_templates', 'snmp-option-entries': 'automation_snmp', 'graph-rule-device-criteria': 'automation_graph_rules', 'graph-rule-query-criteria': 'automation_graph_rules', 'tree-rule-device-criteria': 'automation_tree_rules', 'tree-rule-steps': 'automation_tree_rules', 'receiver-subscriptions': 'snmpagent_managers', 'receiver-history': 'snmpagent_managers', 'user-group-memberships': 'user_auth', 'group-members': 'user_auth_group', 'user-graphs-permissions': 'user_auth', 'user-devices-permissions': 'user_auth', 'user-templates-permissions': 'user_auth', 'user-trees-permissions': 'user_auth', 'group-graphs-permissions': 'user_auth_group', 'group-devices-permissions': 'user_auth_group', 'group-templates-permissions': 'user_auth_group', 'group-trees-permissions': 'user_auth_group', 'user-realm-grants': 'user_auth', 'user-display-preferences': 'user_auth', 'user-graph-preferences': 'user_auth', 'user-time-preferences': 'user_auth', 'user-login-options': 'user_auth', 'group-realm-grants': 'user_auth_group', 'group-display-preferences': 'user_auth_group', 'group-graph-preferences': 'user_auth_group', 'group-time-preferences': 'user_auth_group', 'group-login-options': 'user_auth_group'}
    # Existing aggregate/device-template fixtures must be created before their
    # relationship IDs are sampled. Fresh installs also have empty rule and
    # receiver catalogs; create disabled, task-owned parents only when needed.
    relationship_inserts = {
        'user_auth_group': "INSERT INTO user_auth_group (name, description) VALUES ('entry-sweep', ''); SELECT LAST_INSERT_ID()",
        'aggregate_graph_templates': "INSERT INTO graph_templates (name) SELECT 'entry-sweep' WHERE NOT EXISTS (SELECT 1 FROM graph_templates); INSERT INTO aggregate_graph_templates (name,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) SELECT 'entry-sweep',MIN(id),'',1,0,1,'',0,1 FROM graph_templates; SET @entry_aggregate_id = LAST_INSERT_ID(); INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES (@entry_aggregate_id); SELECT @entry_aggregate_id",
        'host_template': "INSERT INTO host_template (name, class) VALUES ('entry-sweep', 'general'); SELECT LAST_INSERT_ID()",
        'data_template': "INSERT INTO data_template (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_snmp': "INSERT INTO automation_snmp (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_graph_rules': "INSERT INTO automation_graph_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'automation_tree_rules': "INSERT INTO automation_tree_rules (name) VALUES ('entry-sweep'); SELECT LAST_INSERT_ID()",
        'snmpagent_managers': "INSERT INTO snmpagent_managers (hostname, description, disabled, max_log_size, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_message_type) VALUES ('127.0.0.1', 'entry-sweep', 'on', 10, '', '', 'MD5', '', 'DES', 1); SELECT LAST_INSERT_ID()",
    }
    for route, table in relationship_tables.items():
        prefix = 'relationships/' + route
        if present(prefix):
            value = rig.sql('SELECT MIN(id) FROM ' + table).strip()
            if (not value.isdecimal() or int(value) < 1) and table in relationship_inserts:
                value = rig.sql(relationship_inserts[table]).strip()
            if not value.isdecimal() or int(value) < 1:
                raise ValueError('Missing concrete relationship parent: ' + prefix)
            ids[prefix] = {'id': int(value)}


def entries():
    rows = [line.split('\t') for line in BASELINE.read_text().splitlines()[1:] if line.strip()]
    return [(entry, gate, detail) for entry, gate, detail in rows]


def probe_guarded_fragment(url, clients, failures, observed):
    """A bootstrap capability guard must stop every direct request before I/O."""
    count = 0
    for name, client in clients:
        for method, fields in (('GET', None), ('POST', {})):
            response = client.request(url, fields)
            count += 1
            if response['status'] != 404 or response['body'].strip() or response['admin_layout']:
                failures.append('%s %s %s: guarded fragment answered HTTP %d with %d bytes'
                                % (name, method, url, response['status'], len(response['body'])))
            observed.setdefault('guarded-fragment %s %s status:%d' % (name, method, response['status']), []).append(url)
    return count


def forward_target(routes, target):
    """The gate of the route a forwarder reaches. A shim may forward to one
    value of a route placeholder, matched under the route's requirements."""
    if target in routes:
        return routes[target]
    matches = []
    for entry, (gate, detail) in routes.items():
        if '{' not in entry:
            continue
        text = detail.split('requirements=', 1)[1].split(';', 1)[0] if 'requirements=' in detail else ''
        requirements = dict(part.split('=', 1) for part in re.split(r',(?=\w+=)', text) if '=' in part)
        pattern = re.sub(r'\\\{(\w+)\\\}', lambda m: '(?:' + requirements.get(m[1], '[^/]+') + ')', re.escape(entry))
        if re.fullmatch(pattern, target):
            matches.append((gate, detail))
    if len(matches) != 1:
        raise KeyError(target)
    return matches[0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', default='kadupul-entry-auth')
    parser.add_argument('--keep', action='store_true')
    args = parser.parse_args()

    started = time.monotonic()
    # Exercise admission with the pilot enabled; its default 404 proves no gate.
    os.environ['BEHAVIOR_TEST_ASSETS_ENABLED'] = '1'
    rig = harness.Harness(argparse.Namespace(target='entry-auth', project=args.project))
    failures, observed = [], {}

    def expect(label, response):
        verdict = refusal(response)
        contract = verdict or 'NOT REFUSED'
        if verdict in ('status', 'method', 'redirect'):
            contract += ':%d' % response['status']
        if verdict == 'redirect':
            contract += ' to ' + urllib.parse.urlsplit(response['location']).path.rsplit('/', 1)[-1]
        observed.setdefault(' '.join(label.split(' ', 2)[:2]) + ' ' + contract, []).append(label.split(' ', 2)[2])
        if verdict is None:
            failures.append('%s: not refused (HTTP %d%s)' % (label, response['status'], ', admin layout' if response['admin_layout'] else ''))
        return verdict

    try:
        rig.setup()
        base = rig.base
        setup_done = time.monotonic()
        # Login refuses an account with no realm at all ("does not have access
        # to any area"), so the no-realm caller signs in with Update Profile
        # and loses it afterwards, the way user_admin.php revokes a grant.
        for username, realms in (('entry-norealm', [PROFILE_REALM]), ('entry-console', [CONSOLE_REALM])):
            copy = rig.php('cli/copy_user.php', 'admin', username)
            if copy['exit']:
                raise RuntimeError('copy_user.php failed: ' + copy['stdout'] + copy['stderr'])
            hashed = rig.php('-r', 'echo password_hash("' + PASSWORD + '", PASSWORD_BCRYPT);')['stdout'].strip()
            rig.sql("SET @id = (SELECT id FROM user_auth WHERE username = '%s');"
                    "UPDATE user_auth SET password = '%s', must_change_password = '', password_change = '', enabled = 'on' WHERE id = @id;"
                    "DELETE FROM user_auth_realm WHERE user_id = @id;"
                    "DELETE FROM user_auth_group_members WHERE user_id = @id;%s"
                    % (username, hashed, ''.join('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (%d, @id);' % r for r in realms)))
        # One external link so link.php reaches its own realm check instead of
        # the missing-page redirect.
        rig.sql("INSERT INTO external_links (id, sortorder, enabled, contentfile, title, style) VALUES (1, 1, 'on', 'basic-example.html', 'Sweep', 'CONSOLE');")
        # The admin control must reach the link page, which checks the link's own
        # realm (10000 + id) as link.php did; the other sweep users never hold it.
        rig.sql("INSERT IGNORE INTO user_auth_realm (realm_id, user_id) SELECT 10001, id FROM user_auth WHERE username = 'admin';")
        guest = rig.sql("SELECT value FROM settings WHERE name = 'guest_user'").strip()
        # Real rows for the {id} routes, so a refusal cannot be a missing row.
        ids = {
            'devices': int(rig.sql("INSERT INTO host (description, hostname, poller_id, disabled) VALUES ('entry-sweep', 'sweep.invalid', 1, ''); SELECT LAST_INSERT_ID()").strip()),
            'sites': int(rig.sql("INSERT INTO sites (name, notes) VALUES ('entry-sweep', ''); SELECT LAST_INSERT_ID()").strip()),
        }
        # guest-or-* pages admit anonymous callers once a guest user is set, so
        # the main pass means nothing unless none is.
        if guest not in ('', '0'):
            failures.append('guest_user is %r before the main pass; expected no guest user' % guest)

        anonymous = Client(base)
        norealm, console = Client(base), Client(base)
        norealm.login('entry-norealm', PASSWORD)
        rig.sql("SET @id = (SELECT id FROM user_auth WHERE username = 'entry-norealm');"
                "DELETE FROM user_auth_realm WHERE user_id = @id;"
                "UPDATE user_auth SET reset_perms = reset_perms + 1 WHERE id = @id;")
        if rig.sql("SELECT COUNT(*) FROM user_auth_realm r JOIN user_auth u ON u.id = r.user_id WHERE u.username = 'entry-norealm'").strip() != '0':
            raise RuntimeError('entry-norealm still holds a realm')
        # Legacy revocation first clears cached permissions with a bounded
        # reload marker. Prime that cache and require the actual denied page.
        # Only a page still served natively performs this transition.
        refreshed = norealm.request('graph_view.php')
        if re.fullmatch(r'\s*<span style="display:none;">cactiRedirect</span>\s*', refreshed['body']):
            refreshed = norealm.request('graph_view.php')
        if refusal(refreshed) != 'permission-denied':
            raise RuntimeError('Revoked graph view was not refused after cache refresh')
        console.login('entry-console', PASSWORD)
        admin = Client(base)
        admin.login('admin', 'behavior-admin')

        # Positive controls: a refusal only means something if the same session
        # can be admitted where it holds the grant.
        controls = [
            ('admin index.php', admin.request('index.php'), lambda r: r['admin_layout']),
            ('norealm About', norealm.request('app.php/about' if any(entry == 'app.php/about' for entry, _, _ in entries()) else 'about.php'), lambda r: r['status'] == 200 and refusal(r) is None),
            ('console index.php', console.request('index.php'), lambda r: r['status'] == 200 and refusal(r) is None),
            ('console app.php/session', console.request('app.php/session'), lambda r: r['status'] == 200),
        ]
        rows = entries()
        route_fixtures(rig, rows, ids)
        # The same URLs the sweep requests must reach the row for an admin.
        for entry, gate, detail in rows:
            if entry.startswith('app.php/') and re.search(r'\{(?:id|\w+Id|field)(?:<[^>]+>)?\}', entry) and 'GET' in detail.split(';')[0]:
                url = sample(entry, detail, ids)
                controls.append(('admin ' + url, admin.request(url), lambda r, url=url: admitted(admin, url, r)))
        # Pages without a row to name; the realm is the only thing that decides them.
        for entry, _, detail in rows:
            if entry in ADMITTED_PAGES:
                url = sample(entry, detail, ids)
                controls.append(('admin ' + url, admin.request(url), lambda r: r['status'] == 200 and refusal(r) is None))
        for label, response, test in controls:
            if not test(response):
                failures.append('control %s: expected admission, got HTTP %d' % (label, response['status']))

        counted = 0
        stage_denied_paths(rig, rows)

        # Denies must not reach what the login form and the console load.
        for name, client in (('anonymous', anonymous), ('admin', admin)):
            # index.php sends an anonymous visitor to the login form, which is the page that loads the assets.
            page = 'login.php' if name == 'anonymous' else 'index.php'
            assets = page_assets(client.request(page)['body'])
            if not any(a.endswith('.js') for a in assets) or not any(a.endswith('.css') for a in assets):
                failures.append('%s %s: no scripts or stylesheets found to check' % (name, page))
            for asset in assets:
                response = client.request(asset)
                if response['status'] != 200:
                    failures.append('%s asset %s: HTTP %d' % (name, asset, response['status']))
            observed.setdefault('asset %s status:200' % name, []).extend(assets)

        for tool in CLI_TOOLS:
            counted += 1
            response = anonymous.request(tool)
            if not cli_refused(response):
                failures.append('%s: CLI tool answered HTTP %d with %d bytes' % (tool, response['status'], len(response['body'].strip())))
        routes = {entry: (gate, detail) for entry, gate, detail in rows}
        for entry, gate, detail in rows:
            if gate == 'symfony:forward':
                # A compatibility forwarder carries its target route's gate.
                gate, detail = forward_target(routes, 'app.php' + detail.rsplit('app.php', 1)[1])
            # Without a guest user a guest-or-* page is gated like the rest.
            gate = gate.removeprefix('guest-or-')
            protected = gate in NATIVE_GRAPH_ROUTES or gate.startswith('realm:') or gate == 'authenticated' or (gate.startswith('symfony:') and any(contract in detail for contract in ('ConsoleAccess', 'AuthenticatedAccess')))
            url = entry + ('?id=1' if entry == 'link.php' else '')
            if entry.startswith('app.php/'):
                url = sample(entry, detail, ids)
            post = not gate.startswith('symfony:') or ('POST' in detail.split(';')[0] and not MUTATING_SEGMENTS.search(entry))

            if gate == 'symfony:mcp_tool':
                # Called through the endpoint, which has its own row.
                continue
            if gate == 'symfony:mcp_endpoint':
                counted += probe_mcp_endpoint((('anonymous', anonymous), ('norealm', norealm),
                                               ('console', console), ('admin', admin)), failures, observed)
            elif api_token_only(detail):
                counted += probe_api_token_route(url, (('anonymous', anonymous), ('norealm', norealm),
                                                       ('console', console), ('admin', admin)), failures, observed)
            elif protected:
                counted += 1
                get_allowed = not gate.startswith('symfony:') or 'GET' in detail.split(';')[0]
                if get_allowed:
                    expect('anonymous GET ' + url, anonymous.request(url))
                else:
                    expect('anonymous POST ' + url, anonymous.request(url, {}))
                if get_allowed and url.startswith('app.php/'):
                    # Same kernel, other front controller.
                    expect('anonymous GET public/index.php' + url[7:], anonymous.request('public/index.php' + url[7:]))
                if post:
                    expect('anonymous POST ' + url, anonymous.request(url, {}))
                if authentication_only(entry, gate, detail):
                    continue
                for name, client in (('norealm', norealm), ('console', console)):
                    if name == 'console' and not has_feature_realm(entry) and (gate == 'realm:%d' % CONSOLE_REALM or 'ConsoleAccess realm 8;' in detail + ';'):
                        continue
                    if get_allowed:
                        expect(name + ' GET ' + url, client.request(url))
                    else:
                        expect(name + ' POST ' + url, client.request(url, {}))
                    if post:
                        expect(name + ' POST ' + url, client.request(url, {}))
            elif gate == 'guarded-fragment':
                counted += probe_guarded_fragment(url, (('anonymous', anonymous), ('norealm', norealm),
                                                       ('console', console)), failures, observed)
            elif gate == 'cli-only':
                counted += 1
                response = anonymous.request(url)
                if not cli_refused(response):
                    failures.append('%s: CLI entry answered HTTP %d with %d bytes' % (url, response['status'], len(response['body'].strip())))
                observed.setdefault('cli-only status:%d' % response['status'], []).append(url)
            elif gate == 'web-server-denied':
                # Nginx denies these too; nginx_private_paths.py covers that.
                probe = denied_probe(entry)
                response = anonymous.request(probe)
                if detail == OPT_IN:
                    # Not denied by default; the opt-in pass below checks it.
                    observed.setdefault('opt-in default status:%d' % response['status'], []).append(probe)
                    continue
                counted += 1
                if response['status'] != 403 or CANARY in response['body']:
                    failures.append('%s: denied path answered HTTP %d (%s)' % (probe, response['status'], detail))
                observed.setdefault('web-server-denied status:%d' % response['status'], []).append(probe)
            elif gate == 'ungated':
                # Requesting it runs the finding; it is reported, not exercised.
                observed.setdefault('ungated (not requested)', []).append(entry)
            elif gate.startswith('symfony:') or gate == 'anonymous-allowed':
                counted += 1
                response = anonymous.request(url)
                body = response['body'].strip()
                if detail.startswith(('inert', 'fragment')):
                    # Without the bootstrap these either declare symbols or stop
                    # at the first undefined function; neither may emit content.
                    if response['admin_layout'] or (response['status'] == 200 and body):
                        failures.append('%s: %s answered HTTP %d with %d bytes' % (url, detail.split(':')[0].split(' ')[0], response['status'], len(body)))
                elif detail == 'redirect-only' and response['status'] not in (301, 302, 303):
                    failures.append('%s: redirect stub answered HTTP %d' % (url, response['status']))
                elif entry == 'remote_agent.php' and 'Client authorization failed' not in body:
                    failures.append('remote_agent.php: unregistered client was not refused')
                elif response['admin_layout']:
                    failures.append('%s: anonymous request rendered the console' % url)
                observed.setdefault('anonymous-allowed status:%d' % response['status'], []).append(url)
            else:
                failures.append('%s: gate %s has no expectation in this suite' % (entry, gate))
        failures += api_probe_gaps(rows, observed)
        for path in DENIED_EXTRA:
            counted += 1
            response = anonymous.request(path)
            if response['status'] != 403 or CANARY in response['body']:
                failures.append('%s: denied path answered HTTP %d' % (path, response['status']))
            observed.setdefault('web-server-denied status:%d' % response['status'], []).append(path)

        # Guest pass: with a guest user set as the Settings page stores it, an
        # anonymous caller acts as the guest, and a guest-or-realm:N page admits
        # it only when the guest holds realm N, as for any signed-in user.
        rig.sql("INSERT INTO settings (name, value) SELECT 'guest_user', id FROM user_auth WHERE username = 'guest' "
                "ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);")
        if rig.sql("SELECT value FROM settings WHERE name = 'guest_user'").strip() in ('', '0'):
            raise RuntimeError('guest_user was not set for the guest pass')
        # Realtime is a guest-capable identity path with a separate realm gate.
        # Prove the empty-action and init denials, then admit the same guest
        # with realm 25; never label all guest-capable pages automatically open.
        rig.sql("SET @guest = (SELECT id FROM user_auth WHERE username = 'guest');"
                "DELETE FROM user_auth_realm WHERE user_id = @guest AND realm_id = 25;")
        for path in ('graph_realtime.php', 'graph_realtime.php?action=init&local_graph_id=1'):
            counted += 1
            response = Client(base).request(path)
            observed.setdefault('guest realtime without realm', []).append(path)
            # The page realm check in include/auth.php refuses the guest before
            # the page renders anything, as it does for a signed-in user.
            if refusal(response) != 'permission-denied' or response['admin_layout']:
                failures.append('guest realtime without realm was not stopped before rendering: ' + path)
        rig.sql("INSERT INTO user_auth_realm (user_id, realm_id) SELECT id, 25 FROM user_auth WHERE username = 'guest';")
        counted += 1
        response = Client(base).request('graph_realtime.php')
        observed.setdefault('guest realtime with realm', []).append('graph_realtime.php')
        if response['status'] != 200 or refusal(response) is not None:
            failures.append('guest realtime with realm was not admitted')
        rig.sql("DELETE FROM user_auth_realm WHERE realm_id = 25 AND user_id = (SELECT id FROM user_auth WHERE username = 'guest');")
        guest_realms = set(rig.sql("SELECT r.realm_id FROM user_auth_realm r JOIN user_auth u ON u.id = r.user_id "
                                   "WHERE u.username = 'guest'").split())
        for entry, gate, detail in rows:
            if gate == 'symfony:forward':
                gate, detail = forward_target(routes, 'app.php' + detail.rsplit('app.php', 1)[1])
            if gate == 'guarded-fragment':
                counted += probe_guarded_fragment(entry, (('guest', Client(base)),), failures, observed)
                continue
            guest_page = gate.startswith('guest-or-')
            gated = guest_page or gate in NATIVE_GRAPH_ROUTES or gate.startswith('realm:') or gate == 'authenticated' \
                or (gate.startswith('symfony:') and any(contract in detail for contract in ('ConsoleAccess', 'AuthenticatedAccess')))
            if not gated:
                continue
            counted += 1
            url = sample(entry, detail, ids) if entry.startswith('app.php/') else entry + ('?id=1' if entry == 'link.php' else '')
            # A fresh client each time, so a guest session from one page
            # cannot carry into the next.
            get_allowed = not gate.startswith('symfony:') or 'GET' in detail.split(';')[0]
            response = Client(base).request(url, None if get_allowed else {})
            verdict = refusal(response)
            observed.setdefault('guest-pass %s %s' % ('guest-or-*' if guest_page else 'gated', verdict or 'admitted'), []).append(url)
            guest_admitted = guest_page and (gate == 'guest-or-authenticated' or gate.removeprefix('guest-or-realm:') in guest_realms)
            if guest_admitted and verdict is not None:
                failures.append('guest pass %s: guest page refused an anonymous caller (%s)' % (url, verdict))
            elif guest_page and not guest_admitted and verdict != 'permission-denied':
                failures.append('guest pass %s: guest page admitted a guest without %s (%s)' % (url, gate, verdict or 'admitted'))
            elif not guest_page and verdict is None:
                failures.append('guest pass %s: not refused with a guest user set (HTTP %d)' % (url, response['status']))
        rig.sql("UPDATE settings SET value = '0' WHERE name = 'guest_user';")

        # Last, because it changes what every later request would see.
        opt_in = [denied_probe(entry) for entry, gate, detail in rows if gate == 'web-server-denied' and detail == OPT_IN]
        rig.command('sh', '-c', 'cd "$1" && cp -f .htaccess.dist .htaccess && mkdir -p .git .well-known "$(dirname "$4")" '
                    '&& { test -e .git/config || printf "%s" "$2" > .git/config; } && printf "%s" "$2" > "$3" '
                    '&& printf "%s" "$2" > "$4"',
                    'sh', WEBROOT, CANARY, OPT_IN_SERVED, OPT_IN_DENIED[-1], check=True)
        for path in opt_in + list(OPT_IN_DENIED):
            counted += 1
            response = anonymous.request(path)
            if response['status'] != 403 or CANARY in response['body']:
                failures.append('%s: answered HTTP %d with .htaccess.dist enabled' % (path, response['status']))
            observed.setdefault('opt-in enabled status:%d' % response['status'], []).append(path)
        response = anonymous.request(OPT_IN_SERVED)
        if response['status'] != 200 or CANARY not in response['body']:
            failures.append('%s: answered HTTP %d with .htaccess.dist enabled' % (OPT_IN_SERVED, response['status']))
        observed.setdefault('opt-in enabled status:%d' % response['status'], []).append(OPT_IN_SERVED)
        response = anonymous.request('index.php')
        if response['status'] not in (301, 302, 303, 307) or urllib.parse.urlsplit(response['location']).path.rsplit('/', 1)[-1] != 'login.php':
            failures.append('index.php: anonymous request was not sent to the login page with .htaccess.dist enabled')
        response = anonymous.request('login.php')
        if response['status'] != 200 or 'login_username' not in response['body']:
            failures.append('login.php: login page did not load with .htaccess.dist enabled')

        finished = time.monotonic()
        for key in sorted(observed):
            print('%-48s %4d  %s' % (key, len(observed[key]), ' '.join(observed[key][:4])))
        print('guest_user setting: %r' % guest)
        print('entries exercised: %d; setup %.0fs; sweep %.0fs' % (counted, setup_done - started, finished - setup_done))
    finally:
        if not args.keep:
            rig.compose('down', '--volumes', '--remove-orphans', check=False, timeout=120)

    for failure in failures:
        print('FAIL ' + failure)
    if failures:
        return 1
    print('PASS negative authorization sweep')
    return 0


if __name__ == '__main__':
    sys.exit(main())
