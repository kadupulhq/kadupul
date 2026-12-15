# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Log viewer, purge, external link and help pages through the Symfony routes
and their compatibility shims, against the real stack."""
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request
from device_edit_scenarios import Inputs
from harness import Session

ARCHIVE = 'cacti.log-20991231'


def verify_log_link_help(harness, session, user_id, check):
    def fetch(path, fields=None, origin=None, client=None):
        data = None if fields is None else urlencode(fields).encode()
        request = Request(harness.base + path, data=data, headers={'Origin': origin or harness.base})
        try:
            response = (client or session).opener.open(request)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.url

    def log_directory():
        path = harness.sql("SELECT value FROM settings WHERE name='path_cactilog'").strip() or '/var/www/html/log/cacti.log'
        return path.rsplit('/', 1)[0]

    def archive_exists():
        return harness.command('test', '-f', log_directory() + '/' + ARCHIVE)['exit'] == 0

    def realms(*grants):
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id IN (18,19)')
        for realm in grants:
            harness.sql(f'INSERT INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, {realm})')

    link_id = None
    try:
        realms(18)
        harness.command('sh', '-c', 'printf "%s\\n" "2099-12-31 ERROR: archived <b>probe</b>" > "$1"', 'sh', log_directory() + '/' + ARCHIVE, check=True)

        anonymous = Session(harness.base)
        for path in ('/app.php/logs', '/app.php/logs/user', '/clog.php', '/clog_user.php', '/app.php/logs/purge?filename=' + ARCHIVE):
            check(fetch(path, client=anonymous)[0] == 401, 'log pages refuse an anonymous visitor: ' + path)

        status, body, url = fetch('/clog.php?header=false&filename=' + ARCHIVE)
        check(status == 200 and urlsplit(url).path.endswith('/app.php/logs'), 'clog.php forwards to the Symfony log viewer')
        check('&lt;b&gt;probe&lt;/b&gt;' in body and '<b>probe</b>' not in body, 'log lines are escaped')
        status, body, _ = fetch('/app.php/logs?' + urlencode({'filename': ARCHIVE, 'rfilter': '(unclosed'}))
        check(status == 200 and '<b>probe</b>' not in body, 'an invalid search pattern is reported, not applied')

        check(fetch('/clog.php?' + urlencode({'purge_continue': '1', 'filename': ARCHIVE}))[0] == 405 and archive_exists(),
              'the legacy purge GET deletes nothing')
        check(fetch('/clog.php', {'purge_continue': '1', 'filename': ARCHIVE})[0] == 409 and archive_exists(),
              'the legacy purge POST deletes nothing')
        status, body, _ = fetch('/app.php/logs/purge?filename=' + ARCHIVE)
        parser = Inputs()
        parser.feed(body)
        check(status == 200 and '_token' in parser.fields and archive_exists(), 'the purge confirmation renders a CSRF form and deletes nothing')
        check(fetch('/app.php/logs/purge', {'filename': ARCHIVE})[0] == 403 and archive_exists(), 'a purge without a token is refused')
        check(fetch('/app.php/logs/purge', parser.fields, origin='https://attacker.invalid')[0] == 403 and archive_exists(),
              'a cross-origin purge is refused')

        realms(19)
        check(fetch('/app.php/logs')[0] == 403 and fetch('/app.php/logs/purge', parser.fields)[0] == 403 and archive_exists(),
              'Log Viewing alone cannot open the administrator log or purge')
        status, body, _ = fetch('/clog_user.php?header=false')
        check(status == 200 and 'logs/purge' not in body, 'clog_user.php serves the filtered log without purge controls')
        realms()
        check(fetch('/app.php/logs/user')[0] == 403, 'a viewer without a log realm is refused')

        realms(18)
        status, _, url = fetch('/app.php/logs/purge', parser.fields)
        check(status == 200 and 'purged=clog_remove' in url and not archive_exists(), 'a confirmed POST with its token purges the archive')

        harness.sql("INSERT INTO external_links (sortorder, title, contentfile, style, extendedstyle, enabled, refresh) "
                    "VALUES (99, 'Scenario <i>link</i>', 'https://example.org/?a=1&b=2', 'TAB', '', 'on', 0)")
        link_id = int(harness.sql("SELECT MAX(id) FROM external_links WHERE title='Scenario <i>link</i>'").strip())
        check(fetch(f'/app.php/links/{link_id}/view', client=anonymous)[0] == 401, 'the Symfony link route refuses an anonymous visitor')
        check(fetch(f'/app.php/links/{link_id}/view')[0] == 403, 'a link opens only with its own realm')
        harness.sql(f'INSERT INTO user_auth_realm (user_id, realm_id) VALUES ({user_id}, {link_id + 10000})')
        status, body, url = fetch(f'/app.php/links/{link_id}/view')
        check(status == 200 and urlsplit(url).path.endswith(f'/app.php/links/{link_id}/view'), 'the Symfony route serves URL links')
        check('src="https://example.org/?a=1&amp;b=2"' in body and 'Scenario &lt;i&gt;link&lt;/i&gt;' in body and 'sandbox=' in body,
              'the link page frames the URL and escapes its title')
        check(fetch(f'/app.php/links/view/legacy?id[]={link_id}')[0] == 404 and fetch('/app.php/links/99999999/view')[0] == 403,
              'malformed and unknown link IDs reveal nothing')
        harness.sql(f'DELETE FROM user_auth_realm WHERE user_id={user_id} AND realm_id={link_id + 10000}')
        check(fetch(f'/app.php/links/{link_id}/view')[0] == 403, 'a revoked link realm applies to the next request')

        status, body, _ = fetch('/help.php?page=Devices.html')
        check(status == 200 and '"status"' in body, 'help.php keeps its JSON page-help contract')
        status, _, url = fetch('/help.php')
        check(status == 200 and urlsplit(url).path.endswith('/app.php/help'), 'help.php without a page opens Help')
        check(fetch('/help.php?' + urlencode({'page': 'host.php', 'error': 'x'}))[0] == 400, 'an invalid error report is refused')
    finally:
        harness.command('rm', '-f', log_directory() + '/' + ARCHIVE)
        if link_id is not None:
            harness.sql(f'DELETE FROM user_auth_realm WHERE realm_id={link_id + 10000}')
            harness.sql(f'DELETE FROM external_links WHERE id={link_id}')
        realms(18, 19)
