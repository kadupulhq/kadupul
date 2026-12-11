# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Checks the route authorization inventory against small route sets.

Route facts come from a JSON file, so each case controls exactly what the
kernel would have reported. The --facts cases run the real attribute and
token reading against fixture controllers.
"""
import hashlib
import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
SCRIPT = HERE / 'route_authorization_inventory.php'
FIXTURE = HERE / 'fixtures' / 'route_authorization_controllers.php'
NAMESPACE = 'Kadupul\\Tests\\Security\\RouteAuthorization\\Fixture\\'
PHP = os.environ.get('PHP', 'php')
BASELINE = 'tests/security/baselines/route_authorization.baseline.tsv'
ENTRY_POINTS = 'tests/security/baselines/entry_points.baseline.tsv'
HEADER = 'route\tstatus\tcontroller\treason\n'

ROUTES = {
    'health': {'path': '/healthz', 'controller': 'H::__invoke', 'declared': 'none'},
    'list': {'path': '/list', 'controller': 'L::list', 'declared': 'none'},
    'show': {'path': '/show/{id}', 'controller': 'S::show', 'declared': 'is-granted'},
}
BASE_BASELINE = HEADER + 'health\tpublic\tH::__invoke\tliveness probe\nlist\tlegacy\tL::list\timperative check in the action\n'
ENTRIES = ('entry\tgate\tdetail\n'
           'app.php/healthz\tsymfony:health\tmethods=GET; anonymous-allowed: liveness probe\n'
           'app.php/list\tsymfony:list\tmethods=GET; ConsoleAccess realm 8 + realm 3\n'
           'app.php/show/{id}\tsymfony:show\tmethods=GET; ConsoleAccess realm 8 + realm 3\n'
           'app.php/new\tsymfony:new\tmethods=GET; ConsoleAccess realm 8 + realm 3\n'
           'app.php/open\tsymfony:open\tmethods=GET; anonymous-allowed: reviewed\n')
SECURITY = 'security:\n    firewalls: {}\n'


def git(root, *args):
    subprocess.run(['git', '-C', str(root), *args], check=True, capture_output=True)


def write(root, files):
    for name, text in files.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text)


def run(routes=ROUTES, baseline=BASE_BASELINE, changes=None, base=True, base_baseline=BASE_BASELINE, check=True,
        script=SCRIPT, vendor=False):
    with tempfile.TemporaryDirectory(prefix='route-authorization-') as directory:
        root = Path(directory)
        git(root, 'init', '-q')
        git(root, 'config', 'user.email', 'test@example.invalid')
        git(root, 'config', 'user.name', 'test')
        git(root, 'config', 'commit.gpgsign', 'false')
        write(root, {ENTRY_POINTS: ENTRIES, 'config/packages/security.yaml': SECURITY})
        if base_baseline is not None:
            write(root, {BASELINE: base_baseline})
        git(root, 'add', '-A')
        git(root, 'commit', '-q', '-m', 'base')
        if baseline is None:
            (root / BASELINE).unlink(missing_ok=True)
        else:
            write(root, {BASELINE: baseline})
        write(root, changes or {})
        (root / 'routes.json').write_text(json.dumps(routes))
        if vendor:
            (root / 'include').mkdir()
            (root / 'include/vendor').symlink_to(SCRIPT.parents[2] / 'include/vendor')
        args = [PHP, str(script), '--root', str(root), '--routes', str(root / 'routes.json')]
        if check:
            args.append('--check')
        if base:
            args += ['--base', 'HEAD']
        return subprocess.run(args, capture_output=True, text=True)


def facts(target):
    result = subprocess.run([PHP, str(SCRIPT), '--facts', str(FIXTURE), NAMESPACE + target],
                            capture_output=True, text=True)
    return result.stdout.strip(), result.returncode, result.stderr


class RouteAuthorizationInventoryTest(unittest.TestCase):
    def assertFails(self, result, *needles):
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        for needle in needles:
            self.assertIn(needle, result.stderr)

    def test_declared_public_and_legacy_routes_pass(self):
        result = run()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('3 routes; 1 declared, 1 public, 1 legacy', result.stdout)

    def test_a_copy_outside_the_tree_finds_the_parser_in_the_root(self):
        # The ratchet runs the base tip's checker from a temporary directory.
        with tempfile.TemporaryDirectory(prefix='route-authorization-copy-') as directory:
            copy = Path(directory) / 'nested' / 'deeper' / SCRIPT.name
            copy.parent.mkdir(parents=True)
            shutil.copy(SCRIPT, copy)
            result = run(script=copy, vendor=True)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('3 routes; 1 declared, 1 public, 1 legacy', result.stdout)

    def test_inventory_lists_each_route(self):
        result = run(check=False, base=False)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(['health\tnone\t/healthz\tH::__invoke', 'list\tnone\t/list\tL::list',
                          'show\tis-granted\t/show/{id}\tS::show'], result.stdout.splitlines())

    def test_new_undeclared_route_fails_and_is_named(self):
        routes = dict(ROUTES, new={'path': '/new', 'controller': 'N::create', 'declared': 'none'})
        self.assertFails(run(routes), 'new (/new, N::create) declares no authorization')

    def test_adding_a_new_route_to_the_baseline_fails_against_the_base(self):
        routes = dict(ROUTES, new={'path': '/new', 'controller': 'N::create', 'declared': 'none'})
        grown = BASE_BASELINE + 'new\tlegacy\tN::create\timperative check in the action\n'
        ungated = ENTRIES.replace('symfony:new\tmethods=GET; ConsoleAccess realm 8 + realm 3',
                                  'symfony:new\tmethods=GET; reviewed by hand')
        self.assertFails(run(routes, grown, changes={ENTRY_POINTS: ungated}),
                         'new was added to the baseline as legacy without a classifier-proven gate')
        self.assertEqual(0, run(routes, grown, base=False, changes={ENTRY_POINTS: ungated}).returncode)

    def test_a_new_legacy_route_needs_a_classifier_proven_gate(self):
        routes = dict(ROUTES, new={'path': '/new', 'controller': 'N::create', 'declared': 'none'})
        grown = BASE_BASELINE + 'new\tlegacy\tN::create\timperative check in the action\n'
        self.assertEqual(0, run(routes, grown).returncode)
        mixed = ENTRIES + 'app.php/new2\tsymfony:new\tmethods=POST; anonymous-allowed: reviewed\n'
        self.assertFails(run(routes, grown, changes={ENTRY_POINTS: mixed}), 'new was added to the baseline as legacy')

    def test_public_rows_need_the_classifier_to_record_anonymous_access(self):
        routes = dict(ROUTES, new={'path': '/new', 'controller': 'N::create', 'declared': 'none'},
                      open={'path': '/open', 'controller': 'O::open', 'declared': 'none'})
        self.assertFails(run(routes, BASE_BASELINE + 'new\tpublic\tN::create\tnot really\nopen\tpublic\tO::open\treviewed\n'),
                         'new was added to the baseline as public')
        allowed = dict(ROUTES, open=routes['open'])
        self.assertEqual(0, run(allowed, BASE_BASELINE + 'open\tpublic\tO::open\treviewed\n').returncode)

    def test_moving_a_legacy_route_to_public_fails(self):
        moved = BASE_BASELINE.replace('list\tlegacy', 'list\tpublic')
        self.assertFails(run(baseline=moved), 'list moved from legacy to public')

    def test_a_declared_route_must_leave_the_baseline(self):
        routes = dict(ROUTES, list=dict(ROUTES['list'], declared='deny-access-unless-granted'))
        self.assertFails(run(routes), 'list declares deny-access-unless-granted; remove its legacy baseline row')
        self.assertEqual(0, run(routes, HEADER + 'health\tpublic\tH::__invoke\tliveness probe\n').returncode)

    def test_stale_and_inconsistent_rows_fail(self):
        self.assertFails(run(baseline=BASE_BASELINE + 'gone\tlegacy\tG::gone\tx\n', base=False),
                         'gone is in the baseline but is not a route')
        anonymous = BASE_BASELINE.replace('health\tpublic\tH::__invoke\tliveness probe', 'health\tlegacy\tH::__invoke\tx')
        self.assertFails(run(baseline=anonymous, base=False),
                         'health is legacy, but the entry-point classifier records it as anonymous')
        routes = dict(ROUTES, unknown={'path': '/u', 'controller': 'U::u', 'declared': 'none'})
        self.assertFails(run(routes, BASE_BASELINE + 'unknown\tlegacy\tU::u\tx\n', base=False),
                         'unknown has no row in tests/security/baselines/entry_points.baseline.tsv')

    def test_a_row_is_bound_to_its_controller(self):
        routes = dict(ROUTES, list=dict(ROUTES['list'], controller='Other::run'))
        self.assertFails(run(routes, base=False), 'list is listed for L::list but now runs Other::run')
        rebound = BASE_BASELINE.replace('L::list', 'Other::run')
        ungated = ENTRIES.replace('symfony:list\tmethods=GET; ConsoleAccess', 'symfony:list\tmethods=GET; Other')
        self.assertFails(run(routes, rebound, changes={ENTRY_POINTS: ungated}), 'list was added to the baseline as legacy')

    def test_access_control_is_not_credited(self):
        changes = {'config/packages/security.yaml': SECURITY + '    access_control:\n        - { path: ^/, roles: ROLE_USER }\n'}
        self.assertFails(run(changes=changes), 'configures access_control, which this inventory does not credit yet')

    def test_access_control_that_repeats_a_firewall_is_tolerated_without_credit(self):
        message = 'configures access_control, which this inventory does not credit yet'
        name = 'config/packages/security.yaml'
        firewall = 'security:\n    firewalls:\n        api: { pattern: ^/v1, stateless: true }\n'
        key = '    access_control:\n'
        deny = '        - { path: ^/v1, roles: IS_AUTHENTICATED_FULLY }\n'
        bad = '            - { path: ^/v1/open, roles: PUBLIC_ACCESS }\n'
        self.assertEqual(run(changes={name: firewall + key + deny}).returncode, 0)
        self.assertEqual(run(changes={name: firewall + key + deny.replace('IS_AUTHENTICATED_FULLY', '[IS_AUTHENTICATED_FULLY]')}).returncode, 0)
        # The rule credits nothing: an undeclared route still needs its baseline row.
        routes = dict(ROUTES, api={'path': '/v1/x', 'controller': 'A::x', 'declared': 'none'})
        self.assertFails(run(routes, changes={name: firewall + key + deny}), 'api (/v1/x, A::x) declares no authorization')
        rejected = {
            'another path': firewall + key + '        - { path: ^/v2, roles: IS_AUTHENTICATED_FULLY }\n',
            'a role': firewall + key + '        - { path: ^/v1, roles: ROLE_USER }\n',
            'public': firewall + key + '        - { path: ^/v1, roles: PUBLIC_ACCESS }\n',
            'an extra option': firewall + key + '        - { path: ^/v1, roles: IS_AUTHENTICATED_FULLY, ips: [127.0.0.1] }\n',
            'two roles': firewall + key + '        - { path: ^/v1, roles: [IS_AUTHENTICATED_FULLY, ROLE_USER] }\n',
            'a second rule': firewall + key + deny + '        - { path: ^/, roles: ROLE_USER }\n',
            'no rules': firewall + '    access_control: []\n',
            'a map of rules': firewall + key + '        first: { path: ^/v1, roles: IS_AUTHENTICATED_FULLY }\n',
            'a firewall that runs no listeners': firewall.replace('stateless: true', 'security: false') + key + deny,
            'a path that is not a firewall pattern': 'security:\n    firewalls:\n        api: { host: ^/v1 }\n' + key + deny,
            'only an environment': 'when@test:\n' + (firewall + key + deny).replace('\n', '\n    ').rstrip(' ').replace('security:', '    security:', 1),
            'a second key in an environment': firewall + key + deny + 'when@prod:\n    security:\n        access_control:\n' + bad,
            'a dashed key': firewall + key + deny + 'when@prod:\n    security:\n        access-control:\n' + bad,
            'an escaped key': firewall + key + deny + 'when@prod:\n    security:\n        "access\\x5fcontrol":\n' + bad,
            'a dashed key alone': firewall + '    access-control:\n' + deny,
            'an alias': 'security: &s\n' + (firewall + key + deny).split('\n', 1)[1] + 'when@prod:\n    security: *s\n',
            'a comment': firewall + key + deny + '# access_control\n',
            'unparseable': firewall + key + deny + '  - [\n',
        }
        for case, text in rejected.items():
            with self.subTest(case=case):
                self.assertFails(run(changes={name: text}), message)
        # Only security.yaml's own top-level section counts, wherever the conforming rule is copied.
        elsewhere = (firewall + key + deny).replace('security:', 'other:', 1)
        self.assertFails(run(changes={'config/packages/extra.yaml': elsewhere}), message)
        self.assertFails(run(changes={'config/packages/extra.php': '<?php // access-control\n'}), message)
        # The accepted file must hold the only security section, so nothing can switch its firewall off.
        off = 'security:\n    firewalls:\n        api: { security: false }\n'
        for case, changes in {
            'a when@ section': {name: firewall + key + deny + 'when@prod:\n    ' + off.replace('\n    ', '\n        ')},
            'a second packages file': {name: firewall + key + deny, 'config/packages/zz.yaml': off},
            'an environment directory': {name: firewall + key + deny, 'config/packages/prod/security.yaml': off},
            'a file outside packages': {name: firewall + key + deny, 'config/services.yaml': off},
            'a rule key': {name: firewall + '    rule:\n' + deny + key + deny},
            'an import': {name: firewall + key + deny, 'config/packages/zz.yaml': 'imports:\n    - { resource: ../extra/more.yaml }\n'},
            'a PHP file naming security': {name: firewall + key + deny, 'config/packages/zz.php': "<?php return ['security' => []];\n"},
            'an environment directory holding the rule': {'config/packages/test/security.yaml': firewall + key + deny},
        }.items():
            with self.subTest(case=case):
                self.assertFails(run(changes=changes), message)
        self.assertEqual(run(changes={name: firewall + key + deny, 'config/services.yaml': 'services:\n    security: ~\n'}).returncode, 0)
        # The accepted file must hold the only security section, so nothing can switch its firewall off.
        off = 'security:\n    firewalls:\n        api: { security: false }\n'
        for case, changes in {
            'a when@ section': {name: firewall + key + deny + 'when@prod:\n    ' + off.replace('\n    ', '\n        ')},
            'a second packages file': {name: firewall + key + deny, 'config/packages/zz.yaml': off},
            'an environment directory': {name: firewall + key + deny, 'config/packages/prod/security.yaml': off},
            'a file outside packages': {name: firewall + key + deny, 'config/services.yaml': off},
            'a rule key': {name: firewall + '    rule:\n' + deny + key + deny},
            'an import': {name: firewall + key + deny, 'config/packages/zz.yaml': 'imports:\n    - { resource: ../extra/more.yaml }\n'},
            'a PHP file naming security': {name: firewall + key + deny, 'config/packages/zz.php': "<?php return ['security' => []];\n"},
            'an environment directory holding the rule': {'config/packages/test/security.yaml': firewall + key + deny},
        }.items():
            with self.subTest(case=case):
                self.assertFails(run(changes=changes), message)
        self.assertEqual(run(changes={name: firewall + key + deny, 'config/services.yaml': 'services:\n    security: ~\n'}).returncode, 0)

    def test_other_access_control_needs_the_classifier_to_pin_the_file(self):
        message = 'configures access_control, which this inventory does not credit yet'
        name, classifier = 'config/packages/security.yaml', 'tests/security/classify_entry_points.php'
        text = 'security:\n    firewalls:\n        main: { pattern: ^/ }\n    access_control:\n        - { path: ^/login$, roles: PUBLIC_ACCESS }\n'
        digest = hashlib.sha256(text.encode()).hexdigest()
        pin = "<?php const A = [\n    '%s' => '%s',\n];\n"
        self.assertEqual(run(changes={name: text, classifier: pin % (name, digest)}).returncode, 0)
        self.assertEqual(run(changes={name: text, classifier: (pin % (name, digest)) * 2}).returncode, 0)
        self.assertFails(run(changes={name: text}), message)
        self.assertFails(run(changes={name: text, classifier: pin % (name, '0' * 64)}), message)
        self.assertFails(run(changes={name: text, classifier: pin % (name, digest) + pin % (name, '0' * 64)}), message)
        self.assertFails(run(changes={name: text + '# edited\n', classifier: pin % (name, digest)}), message)
        self.assertFails(run(changes={name: text, classifier: "<?php // '%s' => '%s',\n" % (name, digest)}), message)
        self.assertFails(run(changes={name: text, classifier: pin % (name, digest), 'config/packages/zz.yaml': 'security:\n    firewalls:\n        main: { security: false }\n'}), message)
        # The pin covers security.yaml only, one top-level key only.
        other = 'config/packages/extra.yaml'
        moved = text.replace('security:', 'other:', 1)
        self.assertFails(run(changes={other: moved, classifier: pin % (other, hashlib.sha256(moved.encode()).hexdigest())}), message)
        twice = text + 'when@prod:\n    security:\n        access-control:\n            - { path: ^/, roles: PUBLIC_ACCESS }\n'
        self.assertFails(run(changes={name: twice, classifier: pin % (name, hashlib.sha256(twice.encode()).hexdigest())}), message)

    def test_missing_or_malformed_inputs_fail(self):
        self.assertFails(run(baseline=None), 'cannot read')
        self.assertFails(run(base_baseline=None), 'at HEAD')
        self.assertFails(run(routes={}), 'no routes found')
        self.assertFails(run(routes={'x': {'path': '/x'}}), 'route x is malformed')
        for text, needle in (
            ('route\tstatus\treason\n', 'does not start with the route/status/controller/reason header'),
            (HEADER + 'list\tunknown\tL::list\tx\n', 'line 2 is malformed'),
            (HEADER + 'list\tlegacy\tL::list\t \n', 'line 2 is malformed'),
            (HEADER + 'list\tlegacy\tL::list\tx\nlist\tlegacy\tL::list\tx\n', 'line 3 repeats route list'),
        ):
            with self.subTest(needle=needle):
                self.assertFails(run(baseline=text, base=False), needle)

    def test_reads_attributes_and_calls_from_the_action(self):
        cases = {
            'ActionAttributeController::list': 'is-granted',
            'ActionAttributeController::other': 'none',
            'ClassAttributeController': 'is-granted',
            'CallsController::denies': 'deny-access-unless-granted',
            'CallsController::onlyAsks': 'none',
            'CallsController::mentions': 'none',
            'CallsController::elsewhere': 'none',
            'CallsController::after': 'none',
            'CallsController::public': 'none',
            'CallsController::onAnother': 'none',
            'CallsController::computed': 'none',
            'CallsController::inClosure': 'none',
            'PublicController::open': 'none',
            'PublicController::expression': 'none',
            'PublicController::named': 'is-granted',
            'PlainController::denies': 'none',
            'NarrowController::postOnly': 'none',
            'NarrowController::subclass': 'none',
            'OverridingController::denies': 'none',
        }
        for target, expected in cases.items():
            with self.subTest(target=target):
                self.assertEqual((expected, 0, ''), facts(target))

    def test_unknown_controllers_fail(self):
        output, code, error = facts('Missing::run')
        self.assertEqual(1, code)
        self.assertIn('does not exist', error)
        output, code, error = facts('CallsController::missing')
        self.assertEqual(1, code)
        self.assertIn('has no method missing', error)


if __name__ == '__main__':
    unittest.main()
