"""RRD Cleaner and spike removal through real Symfony routes, forms and MariaDB."""
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import Request
from urllib.error import HTTPError
import json
from device_edit_scenarios import Inputs
from harness import Session
from rrdcheck_scenarios import PageLinks

BASE = '/app.php/utilities/rrd-cleaner'
PROBE = 'kadupul-cleaner-probe'


def verify_rrd_cleaner(harness, session, user_id, check):
    rescan = BASE + '/rescan'

    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def form(path):
        status, body, _ = fetch(path)
        parser = Inputs()
        parser.feed(body)
        check(status == 200 and 'rrd_cleaner_confirm[_token]' in parser.fields, 'RRD Cleaner confirmation renders a CSRF form: ' + path)
        return parser.action, parser.fields

    def state():
        temp = harness.sql(f"SELECT GROUP_CONCAT(CONCAT(name, ':', in_cacti) ORDER BY name) FROM data_source_purge_temp WHERE name LIKE '{PROBE}%'").strip()
        queued = harness.sql(f"SELECT GROUP_CONCAT(CONCAT(name, ':', action) ORDER BY name) FROM data_source_purge_action WHERE name LIKE '{PROBE}%'").strip()
        return temp, queued

    def ids(*names):
        quoted = ','.join(f"'{PROBE}-{name}'" for name in names)
        return [int(value) for value in harness.sql(f'SELECT id FROM data_source_purge_temp WHERE name IN ({quoted}) ORDER BY id').split()]

    def seed():
        harness.sql(f"DELETE FROM data_source_purge_temp WHERE name LIKE '{PROBE}%'")
        harness.sql(f"DELETE FROM data_source_purge_action WHERE name LIKE '{PROBE}%'")
        harness.sql('INSERT INTO data_source_purge_temp (name_cache, local_data_id, name, size, last_mod, in_cacti, data_template_id) VALUES '
                    f"('<b>cache</b>', 0, '{PROBE}-a<b>.rrd', 2048, NOW() - INTERVAL 1 HOUR, 0, 0), "
                    f"('', 0, '{PROBE}-b.rrd', 1024, NOW() - INTERVAL 2 DAY, 0, 0), "
                    f"('', 0, '{PROBE}-old.rrd', 1024, NOW() - INTERVAL 40 DAY, 0, 0), "
                    f"('in use', 1, '{PROBE}-used.rrd', 1024, NOW(), 1, 0)")

    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 8), ({user_id}, 15)')
    seed()
    before = state()
    try:
        anonymous = Session(harness.base)
        for path in (BASE, BASE + '/actions/delete?all=1', rescan, '/rrdcleaner.php?action=remall&raction=1'):
            check(fetch(path, client=anonymous)[0] == 401, 'RRD Cleaner anonymous refusal: ' + path)
        check(fetch(rescan, {'rrd_cleaner_confirm[selection]': 'rescan'}, client=anonymous)[0] == 401 and state() == before,
              'RRD Cleaner anonymous rescan refused')

        status, body, url = fetch('/rrdcleaner.php?header=false&clear=1')
        check(status == 200 and urlsplit(url).path == BASE, 'legacy rrdcleaner.php GET forwards to the Symfony list')
        check('a&lt;b&gt;.rrd' in body and '&lt;b&gt;cache&lt;/b&gt;' in body and '<b>cache</b>' not in body, 'RRD Cleaner list escapes stored names')
        check(f'{PROBE}-used.rrd' not in body and f'{PROBE}-old.rrd' not in body, 'RRD Cleaner lists unused files from the last week by default')
        status, body, _ = fetch(BASE + '?' + urlencode({'filter': PROBE + '-old', 'age': '2628000'}))
        check(status == 200 and f'{PROBE}-old.rrd' in body and f'{PROBE}-b.rrd' not in body, 'RRD Cleaner search and age filters select older files')
        parser = PageLinks()
        parser.feed(body)
        links = [link for link in parser.links if link.startswith('/')]
        check(links and all(urlsplit(link).path.startswith(BASE) for link in links), 'RRD Cleaner page links stay on the Symfony routes: ' + repr(links))
        check(any(parse_qs(urlsplit(link).query).get('sort_column') == ['size'] for link in links), 'RRD Cleaner offers its sort links')
        saved = json.loads(harness.sql(f"SELECT value FROM settings_user WHERE user_id={user_id} AND name='rrdcleaner_filters'").strip())
        check(saved['filter'] == PROBE + '-old' and saved['age'] == '2628000', 'RRD Cleaner remembers explicit filters')
        check(f'{PROBE}-old.rrd' in fetch(BASE)[1], 'RRD Cleaner plain visit restores remembered filters')
        check(fetch(BASE + '?sort_column=rc.name')[0] == 400, 'RRD Cleaner rejects unknown sort columns')

        for legacy, path in (('action=remall&raction=1', BASE + '/actions/delete'), ('action=arcall&raction=3', BASE + '/actions/archive'),
                             ('rescan=1', rescan), ('action=restart', rescan)):
            status, body, url = fetch('/rrdcleaner.php?header=false&clear=1&' + legacy)
            check(status == 200 and urlsplit(url).path == path and 'rrd_cleaner_confirm[_token]' in body and state() == before,
                  'legacy GET ' + legacy + ' opens a confirmation without writing')
        check(fetch('/rrdcleaner.php', {'action': 'actions', 'drp_action': '1'})[0] == 409 and state() == before,
              'legacy POST action form is refused without writing')

        selected = ids('a<b>.rrd', 'b.rrd')
        used = ids('used.rrd')
        delete = BASE + '/actions/delete?' + urlencode([('ids[]', value) for value in selected + used])
        action, fields = form(delete)
        check(fields['rrd_cleaner_confirm[selection]'] == json.dumps(selected, separators=(',', ':')), 'RRD Cleaner confirmation drops files in use')
        check(fetch(action, {'rrd_cleaner_confirm[selection]': fields['rrd_cleaner_confirm[selection]']})[0] == 422 and state() == before,
              'RRD Cleaner queue without a token is refused')
        check(fetch(action, fields, origin='https://attacker.invalid')[0] == 422 and state() == before, 'RRD Cleaner cross-origin queue is refused')
        check(fetch(BASE + '/actions/delete?' + urlencode([('ids[]', value) for value in used]))[0] == 404, 'RRD Cleaner refuses a selection of files in use')

        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=15')
        check(fetch(BASE)[0] == 403 and fetch(action, fields)[0] == 403 and fetch('/rrdcleaner.php')[0] == 403 and state() == before,
              'RRD Cleaner Utilities realm revocation refuses reads and writes')
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')

        harness.sql('ALTER TABLE data_source_purge_action ENGINE=MyISAM')
        status, body, _ = fetch(action, fields)
        check(status == 502 and 'uncertain' in body and state() == before, 'RRD Cleaner refuses a nontransactional queue table')
        harness.sql('ALTER TABLE data_source_purge_action ENGINE=InnoDB')

        status, _, url = fetch(action, fields)
        check(status == 200 and parse_qs(urlsplit(url).query).get('queued') == ['2'], 'RRD Cleaner queues the confirmed selection')
        check(state() == (f'{PROBE}-old.rrd:0,{PROBE}-used.rrd:1', f'{PROBE}-a<b>.rrd:1,{PROBE}-b.rrd:1'),
              'RRD Cleaner moves only the selected unused files to the delete queue')

        action, fields = form(BASE + '/actions/archive?all=1')
        status, _, url = fetch(action, fields)
        check(status == 200 and parse_qs(urlsplit(url).query).get('queued') == ['1'], 'RRD Cleaner archive-all queues the remaining unused file')
        check(state() == (f'{PROBE}-used.rrd:1', f'{PROBE}-a<b>.rrd:1,{PROBE}-b.rrd:1,{PROBE}-old.rrd:3'),
              'RRD Cleaner archive-all keeps earlier actions and leaves files in use')

        # The scan reads only names, sizes and times; the probe is an empty file in the test stack's RRA directory.
        harness.command('sh', '-c', f': > /var/www/html/rra/{PROBE}-scanned.rrd', check=True)
        action, fields = form(rescan)
        harness.sql("CREATE TRIGGER rrdcleaner_test_fail BEFORE INSERT ON data_source_purge_temp FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'")
        status, body, _ = fetch(action, fields)
        check(status == 502 and 'unchanged' in body and state()[1].count(':') == 3, 'RRD Cleaner failed rescan keeps the list and queue')
        harness.sql('DROP TRIGGER rrdcleaner_test_fail')
        status, _, url = fetch(action, fields)
        check(status == 200 and int(parse_qs(urlsplit(url).query)['scanned'][0]) >= 1, 'RRD Cleaner rescan reports the files found')
        temp, queued = state()
        check(f'{PROBE}-scanned.rrd:0' in temp.split(',') and queued in ('', 'NULL'), 'RRD Cleaner rescan lists new files and empties the queue: ' + repr((temp, queued)))
    finally:
        harness.command('sh', '-c', f'rm -f /var/www/html/rra/{PROBE}-scanned.rrd')
        harness.sql('DROP TRIGGER IF EXISTS rrdcleaner_test_fail')
        harness.sql('ALTER TABLE data_source_purge_action ENGINE=InnoDB')
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 15)')
        harness.sql(f"DELETE FROM data_source_purge_temp WHERE name LIKE '{PROBE}%'")
        harness.sql(f"DELETE FROM data_source_purge_action WHERE name LIKE '{PROBE}%'")


def verify_spike_removal(harness, session, user_id, check):
    legacy = '/spikekill.php'

    def post(query, origin=None, client=None, method='POST'):
        request = Request(harness.base + legacy + '?' + query, data=b'__csrf_magic=legacy' if method == 'POST' else None,
                          headers={'Origin': origin or harness.base}, method=method)
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode()

    graph = harness.sql('SELECT MIN(id) FROM graph_local').strip()
    harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 1043)')
    try:
        check(post('local_graph_id=1', client=Session(harness.base))[0] == 401, 'spike removal refuses anonymous requests')
        check(post('local_graph_id=1', method='GET')[0] == 405, 'spike removal refuses GET')
        check(post('local_graph_id=1', origin='https://attacker.invalid')[0] == 403, 'spike removal refuses cross-origin requests')
        status, body = post('local_graph_id=1&method=%3Cx%3E')
        check(status == 200 and body == "FATAL: Spike Kill method '&lt;x&gt;' is Invalid\n", 'spike removal reports an invalid method escaped')
        status, body = post('local_graph_id=999999999')
        check(status == 403 and json.loads(body) == {'local_graph_id': 999999999, 'results': 'Graph access denied'}, 'spike removal refuses an unknown graph')
        if graph not in ('', 'NULL'):
            status, body = post(f'local_graph_id={graph}&method=fill&dryrun=true')
            result = json.loads(body) if status == 200 else {}
            check(status == 200 and result.get('local_graph_id') == int(graph) and isinstance(result.get('results'), str),
                  'spike removal dry run answers the graph page JSON: ' + body[:200])
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id=1043')
        check(post('local_graph_id=1')[0] == 403, 'spike removal refuses without the Spike Handling realm')
    finally:
        harness.sql(f'REPLACE INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, 1043)')
