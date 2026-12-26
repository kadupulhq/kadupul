<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\HostDataSubstitution;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    require dirname(__DIR__) . '/Fixtures/host-substitution-adapters.php';
    define('SQL_NO_CACHE', '');
    require dirname(__DIR__, 2) . '/lib/variables.php';
    require dirname(__DIR__, 2) . '/lib/api_aggregate.php';
    $this->database = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $this->host = [];
    foreach (['availability', 'avg_time', 'cur_time', 'description', 'external_id', 'hostname', 'id', 'location', 'max_oids', 'notes', 'ping_retries', 'polling_time', 'site_name', 'snmp_auth_protocol', 'snmp_community', 'snmp_context', 'snmp_engine_id', 'snmp_password', 'snmp_port', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_sysContact', 'snmp_sysDescr', 'snmp_sysLocation', 'snmp_sysName', 'snmp_sysObjectID', 'snmp_sysUpTimeInstance', 'snmp_timeout', 'snmp_username', 'snmp_version'] as $field) $this->host[$field] = 'value:' . $field;
    $this->host['id'] = '7';
    $columns = array_keys($this->host);
    $this->database->exec('CREATE TABLE host (' . implode(' TEXT, ', array_diff($columns, ['site_name'])) . ' TEXT, site_id INTEGER)');
    $this->database->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
    $this->database->exec("INSERT INTO sites VALUES (1,'value:site_name')");
    $values = $this->host;
    unset($values['site_name']);
    $this->database->prepare('INSERT INTO host (' . implode(',', array_keys($values)) . ',site_id) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ',1)')->execute(array_values($values));
    $GLOBALS['host_database'] = $this->database;
    $GLOBALS['database_hostname'] = 'host-test';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'host-test';
    $GLOBALS['database_sessions'] = ['host-test:0:host-test' => $this->database];
    $GLOBALS['host_hook_calls'] = $GLOBALS['host_uptime_calls'] = $GLOBALS['host_legacy_reads'] = [];
});

function adapters(): array
{
    return ['substitute_host_data', 'aggregate_graph_substitute_host_data'];
}

function originalTokens(): array
{
    return [
        ['host_management_ip', 'hostname'],
        ['host_id', 'id'],
        ['host_hostname', 'hostname'],
        ['host_description', 'description'],
        ['host_site', 'site_name'],
        ['host_notes', 'notes'],
        ['host_location', 'location'],
        ['host_polling_time', 'polling_time'],
        ['host_avg_time', 'avg_time'],
        ['host_cur_time', 'cur_time'],
        ['host_availability', 'availability'],
        ['host_uptime', null],
        ['host_snmp_community', 'snmp_community'],
        ['host_snmp_version', 'snmp_version'],
        ['host_snmp_username', 'snmp_username'],
        ['host_snmp_password', 'snmp_password'],
        ['host_snmp_auth_protocol', 'snmp_auth_protocol'],
        ['host_snmp_priv_passphrase', 'snmp_priv_passphrase'],
        ['host_snmp_priv_protocol', 'snmp_priv_protocol'],
        ['host_snmp_context', 'snmp_context'],
        ['host_snmp_engine_id', 'snmp_engine_id'],
        ['host_snmp_port', 'snmp_port'],
        ['host_snmp_timeout', 'snmp_timeout'],
        ['host_snmp_sysDescr', 'snmp_sysDescr'],
        ['host_snmp_sysObjectID', 'snmp_sysObjectID'],
        ['host_snmp_sysContact', 'snmp_sysContact'],
        ['host_snmp_sysLocation', 'snmp_sysLocation'],
        ['host_snmp_sysName', 'snmp_sysName'],
        ['host_snmp_sysUpTimeInstance', 'snmp_sysUpTimeInstance'],
        ['host_ping_retries', 'ping_retries'],
        ['host_max_oids', 'max_oids'],
        ['host_external_id', 'external_id'],
    ];
}

test('every original ordered token and hook payload', function (): void {
    isolated(function (): void {
        $tokens = originalTokens();
        expect($tokens)->toHaveCount(32);
        $input = implode(' / ', array_map(static fn($entry) => '[[' . $entry[0] . ']]', $tokens));
        $expected = implode(' / ', array_map(fn($entry) => $entry[1] === null ? 'observed uptime' : $this->host[$entry[1]], $tokens));
        foreach (adapters() as $adapter) {
            expect($adapter($input, '[[', ']]', '7'))->toBe($expected)
                ->and(end($GLOBALS['host_hook_calls']))->toBe(['substitute_host_data', ['string' => $expected, 'l_escape_string' => '[[', 'r_escape_string' => ']]', 'host_id' => '7']]);
        }
        expect($GLOBALS['host_uptime_calls'])->toHaveCount(2);
    });
});

test('ordered plan retains raw values aliases and uptime evaluation position', function (): void {
    isolated(function (): void {
        $host = $this->host;
        $host['id'] = 17;
        $host['notes'] = null;
        $host['polling_time'] = 1.5;
        $host['availability'] = false;
        [$search, $replace] = \Kadupul\Platform\Infrastructure\Legacy\HostDataSubstitution::replacements('[[', ']]', $host);
        $tokens = originalTokens();
        expect($search)->toBe(array_map(static fn($entry) => '[[' . $entry[0] . ']]', $tokens))
            ->and($replace)->toBe(array_map(static fn($entry) => $entry[1] === null ? 'observed uptime' : $host[$entry[1]], $tokens))
            ->and($replace[1])->toBe(17)
            ->and($replace[5])->toBeNull()
            ->and($replace[7])->toBe(1.5)
            ->and($replace[10])->toBeFalse()
            ->and($replace[11])->toBe('observed uptime');

        unset($host['availability'], $host['snmp_community']);
        $GLOBALS['host_evaluation_events'] = [];
        set_error_handler(static function (int $level, string $message): bool {
            expect($level)->toBe(E_WARNING);
            $GLOBALS['host_evaluation_events'][] = $message;
            return true;
        });
        try {
            \Kadupul\Platform\Infrastructure\Legacy\HostDataSubstitution::replacements('|', '|', $host);
        } finally {
            restore_error_handler();
        }
        expect($GLOBALS['host_evaluation_events'])->toBe(['Undefined array key "availability"', 'uptime', 'Undefined array key "snmp_community"']);
    });
});

test('empty and missing host keep input and skip plugin', function (): void {
    isolated(function (): void {
        foreach (adapters() as $adapter) {
            foreach ([0, '0', null, false, ''] as $id) expect($adapter(['|host_id|'], '|', '|', $id))->toBe(['|host_id|']);
            expect($adapter('unchanged', '|', '|', 99))->toBe('unchanged');
        }
        expect($GLOBALS['host_hook_calls'])->toBe([])
            ->and($GLOBALS['host_uptime_calls'])->toBe([])
            ->and($GLOBALS['host_legacy_reads'])->toBe([[99]]);
    });
});

test('ordered cascade nullable fields array input and mixed plugin return', function (): void {
    isolated(function (): void {
        $this->database->exec("UPDATE host SET hostname='|host_description|',description='cascaded',notes=NULL");
        foreach (adapters() as $adapter) {
            expect($adapter(['|host_management_ip| / |host_hostname| / |host_notes|', '|host_id|'], '|', '|', 7))->toBe(['cascaded / cascaded / ', '7']);
        }
        $GLOBALS['host_hook_result'] = ['plugin preserved mixed return'];
        foreach (adapters() as $adapter) expect($adapter('plain', '|', '|', 7))->toBe($GLOBALS['host_hook_result']);
        expect($GLOBALS['host_hook_calls'])->toHaveCount(4);
    });
});

test('each adapter retains its original builtin coercion context', function (): void {
    isolated(function (): void {
        foreach ([[null, ''], [0, '0'], [1, '1'], [false, ''], [true, '1'], [1.5, '1.5']] as [$subject, $expected]) {
            $errors = [];
            set_error_handler(static function (int $level, string $message) use (&$errors): bool {
                $errors[] = [$level, $message];
                return true;
            });
            try {
                expect(\substitute_host_data($subject, '|', '|', 7))->toBe($expected);
            } finally {
                restore_error_handler();
            }
            expect(count($errors))->toBe($subject === null ? 1 : 0);
            if ($subject === null) {
                expect($errors[0][0])->toBe(E_DEPRECATED)
                    ->and($errors[0][1])->toContain('str_replace()');
            }
            $before = count($GLOBALS['host_hook_calls']);
            try {
                \aggregate_graph_substitute_host_data($subject, '|', '|', 7);
                $this->fail('The checked adapter must retain strict subject validation.');
            } catch (\TypeError $error) {
                expect($error->getMessage())->toContain('str_replace()');
            }
            expect($GLOBALS['host_hook_calls'])->toHaveCount($before);
        }
        $subject = new class implements \Stringable {
            public function __toString(): string
            {
                return '|host_id|';
            }
        };
        expect(\substitute_host_data($subject, '|', '|', 7))->toBe('7');
        expect(fn() => \aggregate_graph_substitute_host_data($subject, '|', '|', 7))->toThrow(function (\TypeError $error): void {
            expect($error->getMessage())->toContain('str_replace()');
        }, message: 'Strict Stringable coercion must remain refused.');
        // Delimiter concatenation retains legacy scalar coercion in both paths.
        foreach (adapters() as $adapter) expect($adapter('1host_id', true, null, 7))->toBe('7');
    });
});

test('checked reader refuses real sql failure before transform and hook', function (): void {
    isolated(function (): void {
        $this->database->exec('DROP TABLE sites');
        expect(fn() => \aggregate_graph_substitute_host_data('|host_id|', '|', '|', 7))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('could not be confirmed');
        }, message: 'A failed native read must not produce substituted text.');
        expect($GLOBALS['host_hook_calls'])->toBe([])
            ->and($GLOBALS['host_uptime_calls'])->toBe([]);
    });
});
