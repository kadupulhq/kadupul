# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Run the installed alert history prune command against the fixture database."""
import json

# Ids far above anything the fresh install or other scenarios create.
ENDED = 990001
ACTIVE = 990002
INCIDENTS = (ENDED, ACTIVE)


def assert_alerting_prune(harness):
    """Preview, then execute, one page through the real console and kernel."""
    _seed(harness)
    try:
        invalid = harness.php('bin/console', 'kadupul:alerting:prune', '--before=2020-02-30')
        if invalid['exit'] != 2 or _counts(harness) != (2, 2):
            raise RuntimeError('Invalid cutoff was not refused before touching history: ' + _diagnostic(invalid))

        after = str(ENDED - 1)
        preview = harness.php('bin/console', 'kadupul:alerting:prune', '--before=2020-01-02', '--after-id=' + after, '--limit=2')
        if preview['exit'] != 0 or 'Would delete: 1 incidents, 1 notifications; 2 incidents examined' not in preview['stdout']:
            raise RuntimeError('Alert history preview failed: ' + _diagnostic(preview))
        if _counts(harness) != (2, 2):
            raise RuntimeError('Alert history preview changed the database')

        audit_before = _prune_audit_lines(harness)
        execute = harness.php('bin/console', 'kadupul:alerting:prune', '--before=2020-01-02', '--after-id=' + after,
                              '--limit=2', '--execute')
        if execute['exit'] != 0 or 'Deleted: 1 incidents, 1 notifications' not in execute['stdout']:
            raise RuntimeError('Alert history execution failed: ' + _diagnostic(execute))
        remaining = harness.rows('SELECT JSON_ARRAY(id) FROM alert_incident WHERE id IN (%d, %d) ORDER BY id' % INCIDENTS)
        if remaining != [[ACTIVE]] or _counts(harness) != (1, 1):
            raise RuntimeError('Alert history execution removed the wrong rows: ' + json.dumps(remaining))

        audited = _prune_audit_lines(harness)[len(audit_before):]
        if (len(audited) != 1 or audited[0].get('actor') is not None or audited[0].get('outcome') != 'succeeded'
                or audited[0].get('target', {}).get('id') != '1577923200:%d:2' % (ENDED - 1)):
            raise RuntimeError('Alert history execution was not audited once as a trusted CLI success: ' + json.dumps(audited))
    finally:
        harness.sql('DELETE FROM alert_notification WHERE incident_id IN (%d, %d); '
                    'DELETE FROM alert_incident WHERE id IN (%d, %d);' % (INCIDENTS + INCIDENTS))
    print('PASS installed alert history prune: preview, execute, refusal and audit', flush=True)


def _seed(harness):
    # 2020-01-01 00:00 UTC is 1577836800; everything ended and settled before the cutoff.
    harness.sql(
        "INSERT INTO alert_incident (id, rule_id, status, active_rule_id, opened_at, ended_at, local_data_id, rrd_name, rule_kind) VALUES "
        "(%d, %d, 'closed', NULL, 1577836000, 1577836100, 1, 'traffic_in', 'threshold'), "
        "(%d, %d, 'open', %d, 1577836000, NULL, 1, 'traffic_in', 'threshold'); "
        "INSERT INTO alert_notification (incident_id, kind, status, queued_at, next_attempt_at, sent_at, observed_value, threshold) VALUES "
        "(%d, 'opened', 'sent', 1577836000, 1577836000, 1577836050, 1, 1), "
        "(%d, 'opened', 'sent', 1577836000, 1577836000, 1577836050, 1, 1);"
        % (ENDED, ENDED, ACTIVE, ACTIVE, ACTIVE, ENDED, ACTIVE))


def _counts(harness):
    row = harness.rows('SELECT JSON_ARRAY((SELECT COUNT(*) FROM alert_incident WHERE id IN (%d, %d)), '
                       '(SELECT COUNT(*) FROM alert_notification WHERE incident_id IN (%d, %d)))' % (INCIDENTS + INCIDENTS))
    return tuple(row[0])


def _prune_audit_lines(harness):
    result = harness.command('sh', '-c', 'cat log/kadupul-audit.jsonl 2>/dev/null || true')
    events = []
    for line in result['stdout'].splitlines():
        try:
            event = json.loads(line)
        except json.JSONDecodeError:
            continue
        if isinstance(event, dict) and event.get('action') == 'alerting.history.prune':
            events.append(event)
    return events


def _diagnostic(result):
    return json.dumps({'exit': result.get('exit'), 'stdout': (result.get('stdout') or '')[-600:],
                       'stderr': (result.get('stderr') or '')[-600:]})
