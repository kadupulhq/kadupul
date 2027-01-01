#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Concrete route samples must preserve parent-child bindings and fail closed."""
import re
import unittest
from unittest.mock import patch
from entry_point_authorization import admitted, api_probe_gaps, api_token_only, authentication_only, BASELINE, Client, entries, forward_target, sample, route_fixtures, has_feature_realm, probe_api_token_route, probe_mcp_endpoint, probe_guarded_fragment


class RouteSamples(unittest.TestCase):
    def test_inventory_header_precedes_every_real_route(self):
        lines = BASELINE.read_text().splitlines()
        self.assertEqual('entry\tgate\tdetail', lines[0])
        rows = entries()
        self.assertEqual(len(lines) - 1, len(rows))
        self.assertEqual(lines[1].split('\t')[0], rows[0][0])
        self.assertNotIn(('entry', 'gate', 'detail'), rows)

    def test_every_forwarder_carries_exactly_one_target_routes_gate(self):
        rows = entries()
        routes = {entry: (gate, detail) for entry, gate, detail in rows}
        forwards = [(entry, detail) for entry, gate, detail in rows if gate == 'symfony:forward']
        self.assertTrue(forwards)
        for entry, detail in forwards:
            gate, _ = forward_target(routes, 'app.php' + detail.rsplit('app.php', 1)[1])
            self.assertTrue(gate.startswith('symfony:') and gate != 'symfony:forward', entry)
        # One shim per value of a route placeholder, matched under its requirements.
        self.assertEqual('symfony:reporting_reports_legacy', forward_target(routes, 'app.php/reports/admin/legacy')[0])
        self.assertEqual('symfony:reporting_reports_legacy', forward_target(routes, 'app.php/reports/user/legacy')[0])
        for missing in ('app.php/reports/other/legacy', 'app.php/reports/admin/0', 'app.php/nowhere'):
            with self.assertRaises(KeyError):
                forward_target(routes, missing)

    def test_feature_pages_are_probed_without_console_only_shortcut(self):
        for entry in ('app.php/data-inputs/actions/delete', 'app.php/links',
                      'app.php/graph-definitions/vdefs/{id}/items',
                      'app.php/graph-definitions/cdefs', 'app.php/graphing/colors/import',
                      'app.php/automation/templates/{id}/move/{direction}', 'automation_templates.php',
                      'app.php/automation/snmp-options/actions/{operation}', 'app.php/automation/snmp-options/legacy', 'automation_snmp.php',
                      'app.php/automation/networks/actions/{operation}', 'app.php/automation/networks/legacy', 'automation_networks.php',
                      'app.php/automation/discovered-devices/actions/{operation}', 'app.php/automation/discovered-devices/export', 'app.php/automation/discovered-devices/purge',
                      'app.php/automation/discovered-devices/legacy', 'automation_devices.php',
                      'app.php/automation/graph-rules/actions/{operation}', 'app.php/automation/tree-rules/actions/{operation}',
                      'app.php/templates/devices', 'app.php/templates/graphs', 'app.php/templates/data-sources',
                      'app.php/templates/aggregates', 'app.php/data-collection/queries', 'app.php/automation/snmp-options',
                      'app.php/automation/graph-rules', 'app.php/automation/tree-rules', 'app.php/automation/networks',
                      'app.php/utilities/notification-receivers',
                      'app.php/administration/users', 'app.php/administration/user-groups', 'app.php/administration/domains', 'app.php/automation/discovered-devices', 'app.php/data-collection/collectors', 'app.php/graphing/trees', 'app.php/utilities/rrd-candidates', 'app.php/utilities/snmp-objects', 'app.php/utilities/snmp-notifications', 'app.php/utilities/login-history',
                      'app.php/inventory/device-templates/action/delete',
                      'app.php/aggregate-templates/new',
                      'app.php/graphing/gprint-presets/new',
                      'app.php/graphing/color-templates/new',
                      'app.php/graphing/color-template-items/legacy',
                      'app.php/utilities/rrd-check/purge', 'app.php/management/graphs', 'app.php/management/graph-template-items/{id}', 'app.php/utilities/system', 'app.php/utilities/system/poller-cache',
                      'app.php/graphing/data-source-profiles/{id}/rras/{rraId}/edit',
                      'data_source_profiles.php', 'data_input.php', 'links.php', 'host_templates.php', 'rrdcheck.php',
                      'templates_export.php', 'templates_import.php', 'package_import.php', 'app.php/templates/export',
                      'app.php/templates/import/confirm', 'app.php/templates/packages', 'app.php/templates/packages/diff',
                      'rrdcleaner.php', 'spikekill.php', 'app.php/utilities/rrd-cleaner', 'app.php/utilities/rrd-cleaner/actions/{operation}',
                      'app.php/utilities/rrd-cleaner/rescan', 'app.php/utilities/rrd-cleaner/legacy', 'app.php/graphing/spike-removal', 'app.php/graphing/spike-removal/legacy'):
            with self.subTest(entry=entry):
                self.assertTrue(has_feature_realm(entry))
        for entry in ('app.php/about', 'about.php', 'app.php/configuration-other', 'app.php/usage-other', 'app.php/report-plugin-other', 'app.php/operations-other', 'app.php/references-other', 'app.php/graph-presentation-other', 'app.php/queue-inspection-other', 'app.php/collection-references-other', 'app.php/function-references-other', 'app.php/template-dependencies-other', 'app.php/graphing/colors-other',
                      'app.php/inventory/devices/{id}', 'app.php/links-extra',
                      'app.php/utilities/rrd-checker', 'app.php/templates/exports', 'app.php/templates/packages-other', 'app.php/utilities/rrd-cleaners', 'app.php/graphing/spike-removals', 'app.php/management-extra', 'app.php/utilities/system-extra', 'app.php/automation/templates-other',
                      'automation_snmp_items.php', 'app.php/automation/snmp-options-other', 'app.php/graphing/data-source-profiles-other', 'app.php/administration/users-other'):
            with self.subTest(entry=entry):
                self.assertFalse(has_feature_realm(entry))

    def test_personal_report_feature_denials_are_not_skipped_as_authenticated_only(self):
        self.assertFalse(authentication_only('app.php/management/my-reports', 'symfony:management_my_reports',
                                             'AuthenticatedAccess signed-in account + realm 22'))
        self.assertTrue(authentication_only('app.php/about', 'symfony:platform_about',
                                            'AuthenticatedAccess signed-in account; no realm required'))
        self.assertTrue(authentication_only('auth_profile.php', 'authenticated', 'own session'))

    def test_every_inventoried_route_has_a_concrete_fixture(self):
        class Rig:
            def sql(self, statement):
                if 'data_source_name FROM data_template_rrd' in statement:
                    return '41\tentry_sweep'
                if 'snmpagent_cache' in statement:
                    return '.1.3.6.1'
                return '37\t41' if re.match(r'SELECT \w+,\w+ FROM', statement) else '37'
        rows, ids = entries(), {'devices': 7, 'sites': 9}
        route_fixtures(Rig(), rows, ids)
        for entry, _, detail in rows:
            if entry.startswith('app.php/'):
                with self.subTest(entry=entry):
                    self.assertNotIn('{', sample(entry, detail, ids))

    def test_api_routes_are_probed_for_a_token(self):
        rows = [row for row in entries() if row[0].startswith('app.php/v1/')]
        self.assertEqual(14, len(rows))
        for entry, _, detail in rows:
            with self.subTest(entry=entry):
                self.assertTrue(api_token_only(detail))
        self.assertFalse(api_token_only('AuthenticatedAccess signed-in account; no realm required'))

    def test_api_routes_must_refuse_every_browser_session(self):
        class Session:
            def __init__(self, status):
                self.status = status

            def request(self, path):
                return {'status': self.status}

        failures, observed = [], {}
        clients = [(name, Session(401)) for name in ('anonymous', 'admin')]
        self.assertEqual(4, probe_api_token_route('app.php/v1/devices', clients, failures, observed))
        self.assertEqual([], failures)
        self.assertEqual({name + ' API status:401': ['app.php/v1/devices', 'public/index.php/v1/devices'] for name in ('anonymous', 'admin')}, observed)
        # An open route, a session that counts, a wrong refusal and a missing route.
        for status in (200, 403, 404, 302):
            with self.subTest(status=status):
                failures = []
                probe_api_token_route('app.php/v1/devices', [('admin', Session(status))], failures, {})
                self.assertEqual(['admin GET %s: expected HTTP 401 without a token, got HTTP %d' % (path, status)
                                  for path in ('app.php/v1/devices', 'public/index.php/v1/devices')], failures)

    def test_the_mcp_server_is_off_until_it_is_configured(self):
        class Session:
            def __init__(self, status):
                self.status = status

            def request(self, _path, _body=None):
                return {'status': self.status}

        rows = [row for row in entries() if row[0].startswith('app.php/mcp')]
        self.assertEqual(8, len(rows))
        # A tool has no URL of its own, and neither row counts as a REST route.
        self.assertEqual(['app.php/mcp'], [entry for entry, _, _ in rows if '#' not in entry])
        self.assertFalse(any(api_token_only(detail) for _, _, detail in rows))
        failures, observed = [], {}
        self.assertEqual(4, probe_mcp_endpoint([(name, Session(404)) for name in ('anonymous', 'admin')], failures, observed))
        self.assertEqual([], failures)
        for status in (200, 401, 405, 302):
            with self.subTest(status=status):
                failures = []
                probe_mcp_endpoint([('admin', Session(status))], failures, {})
                self.assertEqual(['admin GET %s: expected HTTP 404 while MCP is off, got HTTP %d' % (path, status)
                                  for path in ('app.php/mcp', 'public/index.php/mcp')], failures)

    def test_a_sweep_that_skips_api_probes_fails(self):
        rows = [('app.php/v1/devices', 'symfony:api_devices_list', 'methods=GET; API token firewall'),
                ('app.php/about', 'symfony:platform_about', 'methods=GET; AuthenticatedAccess')]
        paths = ['app.php/v1/devices', 'public/index.php/v1/devices']
        observed = {name + ' API status:401': list(paths) for name in ('anonymous', 'norealm', 'console', 'admin')}
        self.assertEqual([], api_probe_gaps(rows, observed))
        self.assertEqual(4, len(api_probe_gaps(rows, {})))
        observed['admin API status:401'].pop()
        self.assertEqual(['admin: 1 of 2 API probes were refused with HTTP 401'], api_probe_gaps(rows, observed))
        # An inventory without API routes would leave nothing to probe.
        self.assertEqual(['the inventory has no API routes'], api_probe_gaps(rows[1:], observed))

    def test_account_pages_are_probed_without_their_realm(self):
        rows = [row for row in entries() if row[0].startswith(('app.php/account/profile', 'app.php/account/api-tokens'))]
        self.assertEqual(6, len(rows))
        for entry, gate, detail in rows:
            with self.subTest(entry=entry):
                self.assertFalse(authentication_only(entry, gate, detail))
                self.assertFalse(authentication_only('auth_profile.php', gate, detail))

    def test_management_parent_routes_use_actual_installed_parent_ids(self):
        class Rig:
            def sql(self, statement):
                return {'SELECT MIN(id) FROM graph_templates': '17',
                        'SELECT MIN(id) FROM host_template': '23',
                        'SELECT MIN(id) FROM snmp_query': '31'}[statement]
        rows = [('app.php/management/' + name + '/{id}', 'symfony:management', '') for name in
                ('graph-template-items', 'graph-template-inputs', 'device-template-graphs', 'data-query-graphs')]
        ids = {'devices': 1, 'sites': 1}
        route_fixtures(Rig(), rows, ids)
        for name, expected in [('graph-template-items', 17), ('graph-template-inputs', 17),
                               ('device-template-graphs', 23), ('data-query-graphs', 31)]:
            self.assertEqual('app.php/management/' + name + '/' + str(expected),
                             sample('app.php/management/' + name + '/{id}', '', ids))

    def test_missing_management_parent_is_a_fixture_failure(self):
        class Rig:
            def sql(self, statement): return ''
        with self.assertRaisesRegex(RuntimeError, 'Missing concrete management parent'):
            route_fixtures(Rig(), [('app.php/management/graph-template-items/{id}', 'symfony:management', '')],
                           {'devices': 1, 'sites': 1})
    def test_alerting_routes_bind_a_seeded_rule_and_incident(self):
        class Rig:
            def __init__(self, series):
                self.series, self.statements = series, []
            def sql(self, statement):
                self.statements.append(statement)
                if statement.startswith('SELECT local_data_id'):
                    return self.series
                if statement.startswith('INSERT INTO data_local'):
                    return '41\tentry_sweep'
                if statement.startswith('INSERT INTO alert_rule'):
                    return '5'
                if statement.startswith('INSERT INTO alert_incident'):
                    return '6'
                raise AssertionError('unexpected statement: ' + statement)
        rows = [('app.php/alerting/rules/{id}/edit', 'symfony:alerting_rule_edit', ''),
                ('app.php/alerting/incidents/{id}', 'symfony:alerting_incident_show', '')]
        for series, source, rrd in (('12\ttraffic_in', 12, 'traffic_in'), ('', 41, 'entry_sweep')):
            with self.subTest(series=series):
                rig, fixtures = Rig(series), {'devices': 7, 'sites': 9}
                route_fixtures(rig, rows, fixtures)
                self.assertEqual('app.php/alerting/rules/5/edit', sample('app.php/alerting/rules/{id}/edit', '', fixtures))
                self.assertEqual('app.php/alerting/incidents/6', sample('app.php/alerting/incidents/{id}', '', fixtures))
                rule = next(s for s in rig.statements if s.startswith('INSERT INTO alert_rule'))
                incident = next(s for s in rig.statements if s.startswith('INSERT INTO alert_incident'))
                self.assertIn("(%d,'%s','threshold','gt',1e300,1e299,1)" % (source, rrd), rule)
                self.assertIn("(5,'closed',", incident)
                self.assertIn(",%d,'%s','threshold')" % (source, rrd), incident)
                self.assertEqual(series == '', any(s.startswith('INSERT INTO data_local (host_id) VALUES (7)') for s in rig.statements))
        self.assertTrue(has_feature_realm('app.php/alerting/incidents/{id}'))
        self.assertFalse(has_feature_realm('app.php/alerting-other'))

    def test_alerting_series_must_be_a_safe_rrd_name(self):
        class Rig:
            def sql(self, statement):
                return "12\tx');DROP" if statement.startswith('SELECT') else '1'
        with self.assertRaisesRegex(RuntimeError, 'Missing concrete alerting series'):
            route_fixtures(Rig(), [('app.php/alerting/rules/{id}/edit', '', '')], {'devices': 7, 'sites': 9})

    def test_relationship_routes_bind_existing_parents(self):
        class Rig:
            def sql(self, statement):
                self.statement = statement
                return '37'
        routes = ['device-template-queries', 'data-template-definitions', 'aggregate-template-items',
                  'snmp-option-entries', 'graph-rule-device-criteria', 'graph-rule-query-criteria',
                  'tree-rule-device-criteria', 'tree-rule-steps', 'receiver-subscriptions', 'receiver-history']
        routes += ['user-group-memberships', 'group-members', 'user-graphs-permissions', 'user-devices-permissions', 'user-templates-permissions', 'user-trees-permissions', 'group-graphs-permissions', 'group-devices-permissions', 'group-templates-permissions', 'group-trees-permissions']
        routes += ['user-realm-grants', 'user-display-preferences', 'user-graph-preferences', 'user-time-preferences', 'user-login-options', 'group-realm-grants', 'group-display-preferences', 'group-graph-preferences', 'group-time-preferences', 'group-login-options']
        for route in routes:
            entry = 'app.php/relationships/' + route + '/{id}'
            rig = Rig()
            fixtures = {'devices': 7, 'sites': 9}
            route_fixtures(rig, [(entry, 'symfony:relationships_' + route, '')], fixtures)
            self.assertTrue(rig.statement.startswith('SELECT MIN(id) FROM '))
            self.assertEqual(entry.replace('{id}', '37'), sample(entry, 'methods=GET', fixtures))
            self.assertTrue(has_feature_realm(entry))
        class Missing:
            def sql(self, statement):
                return 'NULL'
        with self.assertRaisesRegex(ValueError, 'Missing concrete relationship parent'):
            route_fixtures(Missing(), [(entry, '', '')], {'devices': 7, 'sites': 9})

    def test_relationships_sample_after_aggregate_creation(self):
        class Rig:
            created = False
            def sql(self, statement):
                if statement.startswith('INSERT INTO aggregate_graph_templates ('):
                    self.created = True
                    return '43'
                if statement.startswith('INSERT INTO aggregate_graph_templates_graph '):
                    return ''
                if statement == 'SELECT MIN(id) FROM aggregate_graph_templates':
                    return '43' if self.created else 'NULL'
                raise AssertionError(statement)
        rig = Rig()
        ids = {'devices': 7, 'sites': 9}
        entry = 'app.php/relationships/aggregate-template-items/{id}'
        route_fixtures(rig, [('app.php/aggregate-templates/{id}', '', ''), (entry, '', '')], ids)
        self.assertTrue(rig.created)
        self.assertEqual('app.php/relationships/aggregate-template-items/43', sample(entry, '', ids))

    def test_empty_rule_and_receiver_catalogs_get_real_inserted_ids(self):
        tables = {'aggregate-template-items': 'aggregate_graph_templates', 'device-template-queries': 'host_template', 'data-template-definitions': 'data_template', 'snmp-option-entries': 'automation_snmp', 'graph-rule-device-criteria': 'automation_graph_rules',
                  'tree-rule-steps': 'automation_tree_rules', 'receiver-history': 'snmpagent_managers'}
        for route, table in tables.items():
            class Rig:
                created = False
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table:
                        return '57' if self.created else 'NULL'
                    if 'INSERT INTO ' + table + ' ' in statement:
                        self.created = True
                        self.insert = statement
                        return '57'
                    raise AssertionError(statement)
            rig = Rig()
            ids = {'devices': 7, 'sites': 9}
            entry = 'app.php/relationships/' + route + '/{id}'
            route_fixtures(rig, [(entry, '', '')], ids)
            self.assertTrue(rig.created)
            self.assertEqual(entry.replace('{id}', '57'), sample(entry, '', ids))
            if table == 'snmpagent_managers':
                self.assertIn("'on'", rig.insert)

    def test_receiver_forwarding_samples_carry_a_real_notification_selection(self):
        forwarding = 'app.php/utilities/notification-receivers/{id}/notifications/{operation}'
        edit = 'app.php/utilities/notification-receivers/{id}/edit'
        detail = 'methods=GET|HEAD|POST requirements=id=[1-9][0-9]{0,9} operation=forward|stop'
        # cactiNotify as the installer's MIB cache stores it, and the fallback row.
        for cached, expected in (('.1.3.6.1.4.1.23925.3.2.1', '.1.3.6.1.4.1.23925.3.2.1'), ('NULL', '.1.3.6.1.4.1.8072.9999.9999.1')):
            class Rig:
                inserted = False
                existing = cached
                def sql(self, statement):
                    if 'INSERT INTO snmpagent_managers ' in statement:
                        return '41'
                    if statement.startswith("SELECT MIN(oid) FROM snmpagent_cache WHERE kind = 'Notification'"):
                        return self.existing
                    if 'INSERT INTO snmpagent_cache ' in statement:
                        self.inserted = True
                        return '.1.3.6.1.4.1.8072.9999.9999.1'
                    raise AssertionError(statement)
            with self.subTest(cached=cached):
                rig, ids = Rig(), {'devices': 7, 'sites': 9}
                route_fixtures(rig, [(edit, '', ''), (forwarding, detail, '')], ids)
                self.assertEqual(cached == 'NULL', rig.inserted)
                # PHP reads the encoded brackets back as the oids list.
                self.assertEqual('app.php/utilities/notification-receivers/41/notifications/forward?oids%5B%5D=' + expected,
                                 sample(forwarding, detail, ids))
                self.assertEqual('app.php/utilities/notification-receivers/41/edit', sample(edit, '', ids))

    def test_malformed_notification_oid_fails_before_http_probes(self):
        forwarding = 'app.php/utilities/notification-receivers/{id}/notifications/{operation}'
        class Rig:
            def sql(self, statement):
                return '41' if 'snmpagent_managers' in statement else '1.3.6.x'
        with self.assertRaisesRegex(RuntimeError, 'notification oid'):
            route_fixtures(Rig(), [(forwarding, '', '')], {'devices': 7, 'sites': 9})

    def test_mapping_and_mib_routes_bind_existing_or_created_parents(self):
        routes = {'graph-input-items': 'graph_template_input', 'query-data-sources': 'snmp_query_graph',
                  'query-graph-suggestions': 'snmp_query_graph', 'query-data-suggestions': 'snmp_query_graph',
                  'query-device-templates': 'snmp_query', 'graph-device-templates': 'graph_templates',
                  'mib-objects': 'snmpagent_mibs', 'mib-conventions': 'snmpagent_mibs', 'mib-notification-attributes': 'snmpagent_mibs'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement.startswith('SELECT MIN(id) FROM ' + table): return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/management/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))
        for route in ['graph-input-items', 'query-data-sources', 'mib-objects']:
            class Empty:
                def sql(self, statement): return 'NULL' if statement.startswith('SELECT MIN') else '61'
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/management/' + route + '/{id}'
            route_fixtures(Empty(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '61'), sample(entry, '', ids))

    def test_every_scoped_management_route_has_a_concrete_sample(self):
        class Rig:
            def sql(self, statement): return '37'
        rows = [row for row in entries() if row[0].startswith('app.php/management/') and '{' in row[0]]
        self.assertGreaterEqual(len(rows), 23)
        ids = {'devices': 7, 'sites': 9}
        route_fixtures(Rig(), rows, ids)
        for entry, _, detail in rows:
            with self.subTest(entry=entry):
                self.assertNotIn('{', sample(entry, detail, ids))

    def test_instance_routes_create_missing_parents_and_reuse_shared_ids(self):
        kinds = {
            'graph-items': 'graph_local', 'graph-data-sources': 'graph_local',
            'aggregate-members': 'aggregate_graphs', 'data-source-definitions': 'data_local',
            'data-source-graphs': 'data_local', 'report-items': 'reports',
            'my-report-items': 'reports', 'tree-items': 'graph_tree',
            'network-devices': 'automation_networks',
        }
        for route, table in kinds.items():
            class Rig:
                statements = None
                def sql(self, statement):
                    if statement.startswith('SELECT MIN'):
                        return 'NULL'
                    self.statements = statement
                    return '61'
            rig = Rig()
            entry = 'app.php/management/' + route + '/{id}'
            ids = {'devices': 7, 'sites': 9}
            route_fixtures(rig, [(entry, '', '')], ids)
            self.assertIn('INSERT INTO ' + table + ' ', rig.statements)
            self.assertEqual(entry.replace('{id}', '61'), sample(entry, '', ids))
        class Existing:
            statements = []
            def sql(self, statement):
                self.statements.append(statement)
                return '43'
        rig = Existing()
        rows = [('app.php/management/' + name + '/{id}', '', '') for name in kinds]
        ids = {'devices': 7, 'sites': 9}
        route_fixtures(rig, rows, ids)
        self.assertEqual(6, len(rig.statements))
        for entry, _, _ in rows:
            self.assertEqual(entry.replace('{id}', '43'), sample(entry, '', ids))

    def test_missing_instance_parent_fails_before_http_probes(self):
        class Missing:
            def sql(self, statement): return 'NULL'
        for route in ('collector-devices', 'graph-items', 'my-report-items'):
            with self.subTest(route=route), self.assertRaisesRegex(RuntimeError, 'Missing concrete instance parent'):
                route_fixtures(Missing(), [('app.php/management/' + route + '/{id}', '', '')],
                               {'devices': 7, 'sites': 9})

    def test_template_details_bind_existing_parents_and_require_feature_probes(self):
        routes = {'data-settings': 'data_template', 'data-input-fields': 'data_template',
                  'data-graph-templates': 'data_template', 'data-query-mappings': 'data_template',
                  'graph-settings': 'graph_templates', 'graph-data-sources': 'graph_templates',
                  'graph-query-mappings': 'graph_templates', 'graph-aggregate-templates': 'graph_templates',
                  'aggregate-settings': 'aggregate_graph_templates', 'aggregate-graph-settings': 'aggregate_graph_templates'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/template-details/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_empty_detail_parent_catalogs_get_disabled_fixture_parents(self):
        routes = {'template-details/aggregate-settings': ('aggregate_graph_templates', 'id'),
                  'configuration/authentication-domains': ('user_domains', 'domain_id'),
                  'configuration/notification-receivers': ('snmpagent_managers', 'id'),
                  'configuration/discovery-settings': ('automation_networks', 'id'),
                  'usage/tree-items': ('graph_tree', 'id'),
                  'references/domain-accounts': ('user_domains', 'domain_id')}
        for route, (table, key) in routes.items():
            class Rig:
                created = False
                def sql(self, statement):
                    if statement == 'SELECT MIN(' + key + ') FROM ' + table:
                        return '58' if self.created else 'NULL'
                    if 'INSERT INTO ' + table + ' ' in statement:
                        self.created = True
                        self.insert = statement
                        return '58'
                    raise AssertionError(statement)
            rig = Rig()
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/' + route + '/{id}'
            route_fixtures(rig, [(entry, '', '')], ids)
            self.assertTrue(rig.created, route)
            self.assertEqual(entry.replace('{id}', '58'), sample(entry, '', ids))
            if table == 'snmpagent_managers':
                self.assertIn("'on'", rig.insert)
            elif table in ('user_domains', 'automation_networks', 'graph_tree'):
                self.assertIn("'entry-sweep',''", rig.insert)

    def test_detail_parent_that_cannot_be_created_fails_before_http_probes(self):
        class Rig:
            def sql(self, statement): return 'NULL'
        with self.assertRaisesRegex(RuntimeError, 'Missing concrete template parent'):
            route_fixtures(Rig(), [('app.php/template-details/aggregate-settings/{id}', '', '')], {'devices': 1, 'sites': 1})

    def test_configuration_views_use_real_primary_keys_and_feature_probes(self):
        routes = {'device-templates': 'host_template', 'data-queries': 'snmp_query',
                  'graph-rules': 'automation_graph_rules', 'tree-rules': 'automation_tree_rules',
                  'discovery-settings': 'automation_networks', 'discovery-schedules': 'automation_networks',
                  'collectors': 'poller', 'graph-trees': 'graph_tree',
                  'authentication-domains': 'user_domains', 'notification-receivers': 'snmpagent_managers'}
        for route, table in routes.items():
            key = 'domain_id' if table == 'user_domains' else 'id'
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(' + key + ') FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/configuration/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_usage_views_bind_real_owners_and_require_feature_probes(self):
        routes = {'device-template-devices': 'host_template', 'data-template-instances': 'data_template', 'graph-template-instances': 'graph_templates', 'aggregate-template-instances': 'aggregate_graph_templates', 'query-devices': 'snmp_query', 'snmp-option-networks': 'automation_snmp', 'tree-rule-destination': 'automation_tree_rules', 'tree-items': 'graph_tree', 'collector-devices': 'poller', 'network-discoveries': 'automation_networks'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/usage/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_report_plugin_fixtures_use_owned_reports_and_registered_plugin_ids(self):
        class Rig:
            def sql(self, statement):
                if statement.startswith('INSERT INTO reports '): return '53'
                if statement.startswith('INSERT INTO plugin_config '): return '54'
                raise AssertionError(statement)
        routes = ['report-settings', 'report-schedules', 'report-items', 'my-report-settings', 'my-report-schedules', 'my-report-items', 'plugin-details', 'plugin-hooks', 'plugin-realms', 'plugin-database-changes']
        rows = [('app.php/report-plugin/' + route + '/{id}', '', '') for route in routes]
        ids = {'devices': 1, 'sites': 1}
        route_fixtures(Rig(), rows, ids)
        for entry, _, _ in rows:
            expected = 54 if '/plugin-' in entry else 53
            self.assertEqual(entry.replace('{id}', str(expected)), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))
            self.assertFalse(authentication_only(entry, 'symfony:report_plugin', 'AuthenticatedAccess signed-in account + realm 22'))

    def test_operational_views_bind_real_owners_and_require_feature_probes(self):
        routes = {'network-notifications': 'automation_networks', 'network-last-run': 'automation_networks', 'network-scan-queue': 'automation_networks', 'network-processes': 'automation_networks', 'collector-timings': 'poller', 'collector-networks': 'poller', 'collector-discovery-processes': 'poller', 'collector-command-summary': 'poller', 'collector-polling-statistics': 'poller', 'collector-synchronization': 'poller'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/operations/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_reference_views_bind_real_owner_keys_and_require_feature_probes(self):
        routes = {'domain-directory-settings': ('user_domains', 'domain_id'), 'domain-accounts': ('user_domains', 'domain_id'), 'user-login-history': ('user_auth', 'id'), 'user-owned-reports': ('user_auth', 'id'), 'data-template-output-fields': ('data_template', 'id'), 'graph-template-colors': ('graph_templates', 'id'), 'graph-template-source-definitions': ('graph_templates', 'id'), 'graph-template-input-bindings': ('graph_templates', 'id'), 'graph-template-print-formats': ('graph_templates', 'id'), 'aggregate-template-color-items': ('aggregate_graph_templates', 'id')}
        for route, (table, key) in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(' + key + ') FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/references/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_template_dependencies_bind_real_owners_and_require_feature_probes(self):
        routes = {'device-template-automation-selectors': 'host_template', 'data-template-profile-settings': 'data_template', 'data-template-consolidation-functions': 'data_template', 'data-template-retention': 'data_template', 'data-template-output-mappings': 'data_template', 'graph-template-query-suggestions': 'graph_templates', 'graph-template-data-suggestions': 'graph_templates', 'data-template-query-suggestions': 'data_template', 'device-template-print-formats': 'host_template', 'device-template-source-definitions': 'host_template'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/template-dependencies/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_function_references_bind_real_owners_and_require_feature_probes(self):
        routes = {'graph-template-cdefs': 'graph_templates', 'graph-template-vdefs': 'graph_templates', 'device-template-cdefs': 'host_template', 'device-template-vdefs': 'host_template', 'data-template-cdefs': 'data_template', 'data-template-vdefs': 'data_template', 'query-cdefs': 'snmp_query', 'query-vdefs': 'snmp_query', 'aggregate-base-cdefs': 'aggregate_graph_templates', 'aggregate-override-cdefs': 'aggregate_graph_templates'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/function-references/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_collection_references_bind_real_owners_and_require_feature_probes(self):
        routes = {'collector-sites': 'poller', 'collector-device-templates': 'poller', 'collector-query-assignments': 'poller', 'collector-data-templates': 'poller', 'collector-graph-templates': 'poller', 'collector-reindex-summary': 'poller', 'query-reindex-summary': 'snmp_query', 'tree-automation-rules': 'graph_tree', 'graph-template-automation-rules': 'graph_templates', 'query-automation-rules': 'snmp_query'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/collection-references/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_graph_presentation_bind_real_owners_and_require_feature_probes(self):
        routes = {'graph-scaling': 'graph_templates', 'graph-grid': 'graph_templates', 'graph-axes': 'graph_templates', 'graph-legend': 'graph_templates', 'graph-units': 'graph_templates', 'aggregate-scaling': 'aggregate_graph_templates', 'aggregate-grid': 'aggregate_graph_templates', 'aggregate-axes': 'aggregate_graph_templates', 'aggregate-legend': 'aggregate_graph_templates', 'aggregate-units': 'aggregate_graph_templates'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/graph-presentation/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_queue_inspection_bind_real_owners_and_require_feature_probes(self):
        routes = {'collector-polling-cache': 'poller', 'collector-polling-schedules': 'poller', 'collector-pending-samples': 'poller', 'collector-rejected-samples': 'poller', 'collector-boost-backlog': 'poller', 'data-template-polling-cache': 'data_template', 'data-template-polling-schedules': 'data_template', 'data-template-pending-samples': 'data_template', 'data-template-rejected-samples': 'data_template', 'data-template-boost-backlog': 'data_template'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/queue-inspection/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_graph_presentation_bind_real_owners_and_require_feature_probes(self):
        routes = {'graph-scaling': 'graph_templates', 'graph-grid': 'graph_templates', 'graph-axes': 'graph_templates', 'graph-legend': 'graph_templates', 'graph-units': 'graph_templates', 'aggregate-scaling': 'aggregate_graph_templates', 'aggregate-grid': 'aggregate_graph_templates', 'aggregate-axes': 'aggregate_graph_templates', 'aggregate-legend': 'aggregate_graph_templates', 'aggregate-units': 'aggregate_graph_templates'}
        for route, table in routes.items():
            class Rig:
                def sql(self, statement):
                    if statement == 'SELECT MIN(id) FROM ' + table: return '53'
                    raise AssertionError(statement)
            ids = {'devices': 1, 'sites': 1}
            entry = 'app.php/graph-presentation/' + route + '/{id}'
            route_fixtures(Rig(), [(entry, '', '')], ids)
            self.assertEqual(entry.replace('{id}', '53'), sample(entry, '', ids))
            self.assertTrue(has_feature_realm(entry))

    def test_parent_child_and_enum_parameters(self):
        fixtures = {'graphing/color-templates': {'id': 12, 'itemId': 31},
                    'graph-definitions/vdefs': {'vdefId': 4, 'itemId': 5},
                    'inventory/devices': 8}
        cases = [
            ('app.php/graphing/color-templates/{id}/items/{itemId}/delete', 'methods=GET|POST requirements=id=[1-9][0-9]{0,9} itemId=[1-9][0-9]{0,9}', 'app.php/graphing/color-templates/12/items/31/delete'),
            ('app.php/graph-definitions/vdefs/{vdefId<\\d+>}/items/{itemId<\\d+>}', 'methods=GET requirements=vdefId=[1-9][0-9]+ itemId=[0-9]+', 'app.php/graph-definitions/vdefs/4/items/5'),
            ('app.php/inventory/devices/{id}/{operation}', 'methods=GET requirements=operation=delete|disable', 'app.php/inventory/devices/8/delete'),
        ]
        for entry, detail, expected in cases:
            with self.subTest(entry=entry):
                self.assertEqual(expected, sample(entry, detail, fixtures))

    def test_data_input_field_binds_to_its_actual_parent(self):
        class Rig:
            def sql(self, statement):
                if 'INSERT INTO data_input (' in statement:
                    return '12'
                if 'INSERT INTO data_input_fields ' in statement:
                    self.statement = statement
                    return '31'
                raise AssertionError(statement)
        rig = Rig()
        fixtures = {'devices': 7, 'sites': 9}
        route_fixtures(rig, [('app.php/data-inputs/{id}/fields/{field}', 'symfony:data_input_field', '')], fixtures)
        self.assertIn("VALUES (12,'Value','value','in',1)", rig.statement)
        self.assertEqual('app.php/data-inputs/12/fields/31', sample('app.php/data-inputs/{id}/fields/{field}', 'methods=GET', fixtures))

    def test_device_template_editor_routes_bind_a_template_and_its_linked_item(self):
        class Rig:
            statements = []

            def sql(self, statement):
                self.statements.append(statement)
                if 'INSERT INTO host_template ' in statement:
                    return '41'
                if 'INSERT INTO graph_templates ' in statement:
                    return '53'
                if 'INSERT INTO host_template_graph ' in statement:
                    return ''
                raise AssertionError(statement)
        rig = Rig()
        fixtures = {'devices': 7, 'sites': 9}
        rows = [row for row in entries() if row[0].startswith('app.php/templates/devices/')]
        self.assertTrue(any('{item}' in entry for entry, _, _ in rows))
        route_fixtures(rig, rows, fixtures)
        self.assertIn('VALUES (41,53)', rig.statements[-1])
        for entry, _, detail in rows:
            with self.subTest(entry=entry):
                self.assertNotIn('{', sample(entry, detail, fixtures))
        self.assertEqual('app.php/templates/devices/41/graph-templates/53/remove',
                         sample('app.php/templates/devices/{id}/{kind}/{item}/remove',
                                'methods=GET requirements=id=[1-9][0-9]{0,7},kind=graph-templates|data-queries,item=[1-9][0-9]{0,7};', fixtures))

    def test_graph_rule_criterion_routes_bind_an_item_of_the_sampled_rule(self):
        class Rig:
            statements = []

            def sql(self, statement):
                self.statements.append(statement)
                if 'INSERT INTO automation_graph_rules ' in statement:
                    return '61'
                if 'INSERT INTO automation_match_rule_items ' in statement:
                    return '73'
                raise AssertionError(statement)
        rig = Rig()
        fixtures = {'devices': 7, 'sites': 9}
        rows = [row for row in entries() if row[0].startswith('app.php/automation/graph-rules/')]
        self.assertTrue(any('{item}' in entry for entry, _, _ in rows))
        route_fixtures(rig, rows, fixtures)
        self.assertIn('VALUES (61,1,1,', rig.statements[-1])
        for entry, _, detail in rows:
            with self.subTest(entry=entry):
                self.assertNotIn('{', sample(entry, detail, fixtures))
        self.assertEqual('app.php/automation/graph-rules/61/criteria/device/73/delete',
                         sample('app.php/automation/graph-rules/{id}/criteria/{kind}/{item}/delete',
                                'methods=GET requirements=id=[1-9][0-9]{0,9},kind=device,item=[1-9][0-9]{0,9};', fixtures))

    def test_every_data_source_profile_route_binds_a_real_profile_and_archive(self):
        class Rig:
            def sql(self, statement):
                self.statement = statement
                return '3\t13'
        rig = Rig()
        fixtures = {'devices': 7, 'sites': 9}
        rows = [row for row in entries() if row[0].startswith('app.php/graphing/data-source-profiles')]
        self.assertTrue(any('{' in entry for entry, _, _ in rows))
        route_fixtures(rig, rows, fixtures)
        self.assertIn('FROM data_source_profiles_rra', rig.statement)
        for entry, _, detail in rows:
            with self.subTest(entry=entry):
                self.assertNotIn('{', sample(entry, detail, fixtures))
        self.assertEqual('app.php/graphing/data-source-profiles/3/rras/13/delete',
                         sample('app.php/graphing/data-source-profiles/{id}/rras/{rraId}/delete', 'methods=GET', fixtures))

    def test_missing_fixture_refuses_instead_of_using_arbitrary_id(self):
        with self.assertRaisesRegex(ValueError, 'Missing concrete route fixture'):
            sample('app.php/new-module/{id}', 'methods=GET', {})

    def test_existing_inventory_fixtures_keep_full_route_prefixes(self):
        class Rig:
            def sql(self, sql):
                raise AssertionError('No unrelated fixtures should be inserted: ' + sql)
        ids = {'devices': 7, 'sites': 9}
        route_fixtures(Rig(), [('app.php/inventory/devices/{id}', 'symfony:device', '')], ids)
        self.assertEqual('app.php/inventory/devices/7', sample('app.php/inventory/devices/{id}', '', ids))
        self.assertEqual('app.php/inventory/sites/9', sample('app.php/inventory/sites/{id}', '', ids))


class GuardedFragments(unittest.TestCase):
    def test_every_actor_and_method_reaches_the_direct_guard(self):
        clients = [(name, unittest.mock.Mock()) for name in ('anonymous', 'norealm', 'console', 'guest')]
        for _, client in clients:
            client.request.return_value = {'status': 404, 'body': '', 'admin_layout': False}
        failures, observed = [], {}
        self.assertEqual(8, probe_guarded_fragment('install/installer-bootstrap.php', clients, failures, observed))
        self.assertEqual([], failures)
        self.assertEqual(8, len(observed))
        for _, client in clients:
            self.assertEqual([unittest.mock.call('install/installer-bootstrap.php', None),
                              unittest.mock.call('install/installer-bootstrap.php', {})], client.request.call_args_list)

    def test_status_content_and_rendering_must_all_match_the_guard(self):
        for response in ({'status': 200, 'body': '', 'admin_layout': False},
                         {'status': 403, 'body': '', 'admin_layout': False},
                         {'status': 404, 'body': 'bootstrap output', 'admin_layout': False},
                         {'status': 404, 'body': '', 'admin_layout': True}):
            with self.subTest(response=response):
                client = unittest.mock.Mock()
                client.request.return_value = response
                failures = []
                probe_guarded_fragment('install/installer-bootstrap.php', [('anonymous', client)], failures, {})
                self.assertEqual(2, len(failures))


class AdminControls(unittest.TestCase):
    class Native:
        base = 'http://127.0.0.1:8080/kadupul'

        def __init__(self, response):
            self.response, self.requested = response, []

        def request(self, path, fields=None):
            self.requested.append(path)
            return self.response

    @staticmethod
    def response(status, location='', body=''):
        return {'status': status, 'location': location, 'body': body, 'symfony': False, 'admin_layout': False}

    def test_an_id_route_is_admitted_by_http_200_alone(self):
        client = self.Native(self.response(200))
        self.assertTrue(admitted(client, 'app.php/links/1/edit', self.response(200)))
        self.assertFalse(admitted(client, 'app.php/links/1/edit', self.response(302, '/link.php?id=1')))
        self.assertFalse(admitted(client, 'app.php/links/1/view', self.response(403)))
        self.assertEqual([], client.requested)

    def test_an_installed_content_link_is_admitted_through_its_native_page(self):
        client = self.Native(self.response(200, body='content'))
        self.assertTrue(admitted(client, 'app.php/links/1/view', self.response(302, '/kadupul/link.php?id=1')))
        self.assertTrue(admitted(client, 'app.php/links/1/view', self.response(302, 'http://127.0.0.1:8080/kadupul/link.php?id=1')))
        self.assertEqual(['link.php?id=1', 'link.php?id=1'], client.requested)

    def test_any_other_redirect_or_a_refusing_native_page_is_not_admission(self):
        for location in ('/index.php', '/link.php?id=2', '/link.php', '/link.php?id=1&next=1', 'https://kadupul.example/link.php?id=1', '//kadupul.example/link.php?id=1'):
            client = self.Native(self.response(200))
            self.assertFalse(admitted(client, 'app.php/links/1/view', self.response(302, location)), location)
            self.assertEqual([], client.requested)
        for native in (self.response(302, '/index.php'), self.response(403),
                       self.response(200, body='You are not permitted to access this section')):
            self.assertFalse(admitted(self.Native(native), 'app.php/links/1/view', self.response(302, '/link.php?id=1')))


class LiveLoginSetup(unittest.TestCase):
    def test_local_login_posts_the_actual_local_form_without_a_realm_selector(self):
        client = Client('http://fixture.invalid')
        response = {'status': 302, 'body': '', 'location': 'index.php'}
        with patch.object(client, 'request', side_effect=[{'status': 200}, response]) as request:
            self.assertIs(response, client.login('fixture-user', 'fixture-password'))
        self.assertEqual(('index.php',), request.call_args_list[0].args)
        self.assertEqual(('index.php', {'action': 'login', 'login_username': 'fixture-user',
                         'login_password': 'fixture-password'}), request.call_args_list[1].args)

    def test_console_redirect_posts_to_the_native_login_page(self):
        client = Client('http://fixture.invalid/kadupul')
        response = {'status': 302, 'body': '', 'location': 'index.php'}
        with patch.object(client, 'request', side_effect=[
                {'status': 302, 'location': '/kadupul/login.php'}, {'status': 200}, response]) as request:
            self.assertIs(response, client.login('fixture-user', 'fixture-password'))
        self.assertEqual(('login.php',), request.call_args_list[1].args)
        self.assertEqual('login.php', request.call_args_list[2].args[0])

    def test_console_login_refuses_foreign_or_unexpected_redirects(self):
        for location in ('https://foreign.invalid/login.php', '/outside/login.php', '/kadupul/other.php'):
            client = Client('http://fixture.invalid/kadupul')
            with patch.object(client, 'request', return_value={'status': 302, 'location': location}) as request:
                with self.assertRaises(RuntimeError):
                    client.login('fixture-user', 'fixture-password')
            self.assertEqual(1, request.call_count)

    def test_failed_login_status_never_starts_the_authorization_sweep(self):
        for status in (400, 401, 403, 500):
            with self.subTest(status=status):
                client = Client('http://fixture.invalid')
                with patch.object(client, 'request', side_effect=[{'status': 200}, {'status': status, 'body': 'Refused'}]):
                    with self.assertRaisesRegex(RuntimeError, 'Login failed for fixture-user'):
                        client.login('fixture-user', 'fixture-password')

    def test_existing_http_200_login_form_refusal_remains_an_error(self):
        client = Client('http://fixture.invalid')
        with patch.object(client, 'request', side_effect=[{'status': 200}, {'status': 200, 'body': 'login_username'}]):
            with self.assertRaisesRegex(RuntimeError, 'Login failed for fixture-user'):
                client.login('fixture-user', 'fixture-password')


if __name__ == '__main__':
    unittest.main()
