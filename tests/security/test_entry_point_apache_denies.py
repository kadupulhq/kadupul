# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Show that the inventory's Apache verdicts come from the .htaccess rules.

Each Apache-denied row must turn back into a gap when the .htaccess files on
its path are dropped, and the browser assets beside the denied PHP must stay
served. Opt-in rows must be denied only once .htaccess.dist is enabled. Without
this, a generator that always answered "denied" would pass.
"""
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import build_entry_point_inventory as inventory  # noqa: E402

ROOT = inventory.ROOT
SERVED = ['include/csrf.js', 'include/vendor/example/library.js', 'include/vendor/flag-icons/css/flag-icons.css',
          'include/vendor/flag-icons/flags/4x3/se.svg', 'include/layout.js',
          'include/themes/modern/main.css', 'index.php', 'include/auth.php']
# Denied by default beyond the baseline rows: static docs, a name in another
# case, a bootstrap-name prefix, editor backups and nested vendor paths.
DENIED = ['docs/Table-of-Contents.html', 'docs/html/install_unix.html', 'include/Config.php',
          'include/config.php.dist', 'include/.config.php.swp', 'include/#config.php#',
          'include/VENDOR/autoload.php', 'include/vendor/example/README.md', 'include/vendor/example/x.php.css',
          'include/vendor/example/X.PHTML.JS']
# Served even with .htaccess.dist enabled.
OPT_IN_SERVED = ['.well-known/acme-challenge/token', '.well-known/', 'index.php', 'include/js/jquery.js']
# Denied only with .htaccess.dist enabled; these have no baseline row. The
# nested .well-known checks that the ACME exception is anchored at the root.
OPT_IN_DENIED = ['composer.json', 'Composer.Lock', '.git/config', '.env', 'plugins/x/.well-known/token']


def main():
    rules = {f: inventory.htaccess_rules((ROOT / f).read_text()) for f in inventory.git_files('*.htaccess')}
    baseline = (ROOT / 'tests/security/baselines/entry_points.baseline.tsv').read_text().splitlines()[1:]
    denied = [row.split('\t')[0] for row in baseline if row.endswith('\tnginx; apache .htaccess')]
    failures = []
    if not denied:
        failures.append('no Apache-denied rows in the baseline')
    for entry in denied:
        if not inventory.apache_denied(entry, rules):
            failures.append(entry + ': baseline says denied, rules say served')
            continue
        probe = entry + 'index.php' if entry.endswith('/') else entry
        parts = probe.split('/')
        own = {('/'.join(parts[:i]) + '/' if i else '') + '.htaccess' for i in range(len(parts))}
        remaining = {f: r for f, r in rules.items() if f not in own}
        if inventory.apache_denied(entry, remaining):
            failures.append(entry + ': still denied with its .htaccess files removed')
    for path in SERVED:
        if inventory.apache_denied(path, rules):
            failures.append(path + ': served path is denied')
    for path in DENIED:
        if not inventory.apache_denied(path, rules):
            failures.append(path + ': denied path is served')

    enabled = {**rules, '.htaccess': inventory.htaccess_rules((ROOT / '.htaccess.dist').read_text())}
    opt_in = [row.split('\t')[0] for row in baseline if row.endswith('\tnginx; apache: opt-in via .htaccess.dist')]
    for path in opt_in + OPT_IN_DENIED:
        if inventory.apache_denied(path, rules):
            failures.append(path + ': opt-in path is denied by default')
        if not inventory.apache_denied(path, enabled):
            failures.append(path + ': opt-in path is served with .htaccess.dist enabled')
    for path in OPT_IN_SERVED:
        if inventory.apache_denied(path, enabled):
            failures.append(path + ': served path is denied with .htaccess.dist enabled')
    # Section forms the parser must read, or refuse, rather than take a
    # per-file Require as a directory-wide one.
    deny = '\n    Require all denied\n'
    if inventory.htaccess_rules('<Files x.php>' + deny + '</Files>\n')[0] is not None:
        failures.append('unquoted <Files> read as a directory-wide verdict')
    if not inventory.apache_denied('d/x.php', {'d/.htaccess': inventory.htaccess_rules('<FilesMatch ^x>' + deny + '</FilesMatch>\n')}):
        failures.append('unquoted <FilesMatch> deny not applied')
    # A conjunction with a negated clause, joined by || to a third clause.
    expr = '<If "%{REQUEST_FILENAME} =~ m#/v/#i && ! %{REQUEST_FILENAME} =~ m#\\.css$#i || %{REQUEST_URI} =~ m#\\.php\\.#i">'
    mixed = {'.htaccess': inventory.htaccess_rules(expr + deny + '</If>\n')}
    for path, expected in (('v/a.js', True), ('v/a.css', False), ('w/a.css', False), ('w/a.php.css', True)):
        if inventory.apache_denied(path, mixed) != expected:
            failures.append('<If> with && ! and || read %s as %s' % (path, 'served' if expected else 'denied'))
    try:
        inventory.htaccess_rules('<RequireAll>' + deny + '</RequireAll>\n')
        failures.append('unsupported <RequireAll> section accepted')
    except SystemExit:
        pass
    # A path Nginx denies and no Apache rule covers stops the generator by name.
    try:
        inventory.denied_rows(['lib/', 'newdir/'], rules, rules)
        failures.append('Nginx-only deny newdir/ did not stop the generator')
    except SystemExit as error:
        if 'newdir/' not in str(error) or 'lib/' in str(error):
            failures.append('gap report names the wrong paths: %s' % error)
    # A vhost without denies, or with one the parser cannot read, stops the
    # generator instead of dropping that deny from the inventory.
    parsed = 'location ~* ^/(lib)(/|$) {\n    return 404;\n}\n'
    vhosts = {
        'no deny locations': 'server {\n}\n',
        'deny with another status': parsed + 'location ~* ^/secret(/|$) {\n    return 403;\n}\n',
        'deny with its return on the opening line': parsed + 'location ~* ^/secret(/|$) { add_header X 1; return 404; }\n',
        'deny by prefix location': parsed + 'location ^~ /secret/ {\n    return 404;\n}\n',
        'deny all directive': parsed + 'location ~* ^/secret(/|$) {\n    deny all;\n}\n',
        'deny inside an if': parsed + 'if ($uri ~ ^/secret) {\n    return 404;\n}\n',
        'internal location': parsed + 'location ~* ^/secret(/|$) {\n    internal;\n}\n',
    }
    for case, vhost in vhosts.items():
        with tempfile.TemporaryDirectory() as directory:
            (Path(directory) / 'tests/e2e').mkdir(parents=True)
            (Path(directory) / 'tests/e2e/nginx.conf').write_text(vhost)
            saved, inventory.ROOT = inventory.ROOT, Path(directory)
            try:
                inventory.nginx_denies()
                failures.append('nginx.conf with %s was accepted' % case)
            except SystemExit:
                pass
            finally:
                inventory.ROOT = saved
    for failure in failures:
        print('FAIL ' + failure)
    if failures:
        return 1
    print('PASS: %d Apache-denied rows depend on their .htaccess; %d served paths stay served; %d opt-in rows need .htaccess.dist'
          % (len(denied), len(SERVED), len(opt_in) + len(OPT_IN_DENIED)))
    return 0


if __name__ == '__main__':
    sys.exit(main())
