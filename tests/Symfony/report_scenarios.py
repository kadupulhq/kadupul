# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later

"""Report administration script in a real browser against the full stack."""
import json
from pathlib import Path
import subprocess
import urllib.parse
import urllib.request
import uuid

FRONTS = ('/app.php', '/public/index.php')
ITEM_TEXT = 'browser report ☃ 😁'


def verify_reports(harness, session, user_id, check):
    tag = 'report-browser-' + uuid.uuid4().hex[:12]
    # The admin page needs realm 21; earlier steps may have revoked and restored others.
    harness.sql(f'INSERT IGNORE INTO user_auth_realm (realm_id,user_id) VALUES (21,{user_id}),(22,{user_id})')
    harness.sql("INSERT INTO reports (user_id,name,cformat,format_file,font_size,alignment,graph_linked,intrvl,`count`,`offset`,mailtime,"
                "subject,from_name,from_email,email,bcc,attachment_type,graph_height,graph_width,graph_columns,thumbnails,lastsent,enabled) "
                f"VALUES ({user_id},'{tag}','','default.format',16,1,'',1,1,0,0,'','Ops','ops@example.test','team@example.test','',1,125,300,1,'',0,'')")
    report_id = int(harness.sql(f"SELECT id FROM reports WHERE name='{tag}'").strip())
    harness.sql(f"INSERT INTO graph_tree (enabled,name,sequence,locked_date,last_modified) VALUES ('on','{tag}',99,NOW(),NOW())")
    tree_id = int(harness.sql(f"SELECT id FROM graph_tree WHERE name='{tag}'").strip())
    harness.sql(f"INSERT INTO host (description,hostname) VALUES ('{tag}','{tag}.example')")
    device_id = int(harness.sql(f"SELECT id FROM host WHERE description='{tag}'").strip())
    try:
        # Bookmarked native URLs pass through the root shims to the Symfony pages.
        for script, scope in (('reports_admin.php', 'admin'), ('reports_user.php', 'user')):
            forwarded = session.request(f'/{script}?' + urllib.parse.urlencode({'action': 'edit', 'id': report_id, 'tab': 'items'}))
            target = urllib.parse.urlparse(forwarded['url'].removeprefix('<BASE>'))
            reached = (forwarded['status'] == 200 and target.path == f'/app.php/reports/{scope}/{report_id}'
                       and urllib.parse.parse_qs(target.query) == {'tab': ['items']})
            message = f'Report native bookmark reaches the {scope} page'
            # A failure names where the bookmark ended, which is all a CI log can show.
            check(reached, message if reached else f'{message} (HTTP {forwarded["status"]} at {target.path})')
        # The picker shows whatever label the options route gives the device.
        options = session.request('/app.php/reports/admin/options/hosts?' + urllib.parse.urlencode({'term': tag}))
        labels = [option['label'] for option in options.get('json') or [] if option.get('id') == device_id]
        check(options['status'] == 200 and len(labels) == 1, 'Report device options list the fixture device')
        cookies = [{'name': cookie.name, 'value': cookie.value, 'url': harness.base + '/'}
                   for handler in session.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor)
                   for cookie in handler.cookiejar]
        text_hex = ITEM_TEXT.encode('utf8').hex()
        passed = []
        for front in FRONTS:
            try:
                browser = subprocess.run(['mise', 'exec', 'node@22.22.2', '--', 'node', str(Path(__file__).with_name('report_browser_probe.cjs'))],
                                         input=json.dumps({'base': harness.base, 'front': front, 'reportId': report_id, 'treeId': tree_id,
                                                           'deviceId': device_id, 'deviceName': labels[0], 'cookies': cookies}),
                                         capture_output=True, text=True, timeout=90)
            except subprocess.TimeoutExpired as error:
                diagnostic = error.stderr.decode('utf8', 'replace') if isinstance(error.stderr, bytes) else error.stderr
                raise RuntimeError(f'Report browser fixture timed out for {front}: {diagnostic}') from error
            if browser.returncode != 0:
                raise RuntimeError(f'Report browser fixture failed for {front}: {browser.stderr}')
            check(json.loads(browser.stdout) == {'csp_script_executed': True, 'item_saved': True, 'script_measured': True, 'tree_reload_measured': True},
                  'Report browser script verified: ' + front)
            saved = harness.sql(f'SELECT COUNT(*) FROM reports_items WHERE report_id={report_id} AND item_type=2 AND tree_id={tree_id} '
                                f'AND BINARY item_text=0x{text_hex}').strip()
            check(saved == '1', 'Report browser item keeps four-byte text in MariaDB: ' + front)
            harness.sql(f'DELETE FROM reports_items WHERE report_id={report_id}')
            passed.append(front)
        check(tuple(passed) == FRONTS, 'Report browser script, picker, tree reload and save pass under CSP')
    finally:
        harness.sql(f'DELETE FROM reports_items WHERE report_id={report_id}; DELETE FROM reports WHERE id={report_id}; '
                    f'DELETE FROM graph_tree WHERE id={tree_id}; DELETE FROM host WHERE id={device_id}')
