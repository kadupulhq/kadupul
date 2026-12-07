<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 4) . '/tests/Helpers/PhpSource.php';

/*
 * pollers.php checks a submitted collector hostname against the existing
 * collectors. An address-shaped hostname reached the query as an SQL literal,
 * and is_ipaddress() once accepted any text after an IPv6 zone separator. The check
 * runs here from its real source against an SQLite copy of the poller table.
 */

/** @return array{duplicate: bool, sql: string, params: list<mixed>, rows: int} */
function poller_duplicate_address_run(string $hostname, string $column = 'hostname'): array
{
    $root = dirname(__DIR__, 4);
    $check = test_php_function_source((string) file_get_contents($root . '/pollers.php'), 'poller_check_duplicate_poller_id');
    $address = test_php_function_source((string) file_get_contents($root . '/lib/functions.php'), 'is_ipaddress');

    $program = '$db = new PDO("sqlite::memory:", null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db->exec("CREATE TABLE poller(id INTEGER, hostname TEXT, dbhost TEXT)");
$db->exec("INSERT INTO poller VALUES(1, \'fe80::1%eth0\', \'fe80::1%eth0\'), (2, \'192.0.2.9\', \'192.0.2.9\')");
$GLOBALS["db"] = $db;
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function db_qstr($value) { return $GLOBALS["db"]->quote((string) $value); }
function db_fetch_cell_prepared($sql, $params = array()) {
    $GLOBALS["trace"] = array("sql" => $sql, "params" => $params);
    $statement = $GLOBALS["db"]->prepare($sql);
    $statement->execute($params);
    $value = $statement->fetchColumn();
    return $value === false ? "" : $value;
}
' . $address . "\n" . $check . '
$duplicate = poller_check_duplicate_poller_id(9, $argv[1], $argv[2]);
print json_encode(array("duplicate" => $duplicate, "sql" => $GLOBALS["trace"]["sql"], "params" => $GLOBALS["trace"]["params"],
    "rows" => (int) $db->query("SELECT COUNT(*) FROM poller")->fetchColumn()), JSON_THROW_ON_ERROR);';

    $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $hostname, $column), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    expect(is_resource($process))->toBeTrue();
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0)
        ->and($err)->toBe('');

    return json_decode($out, true, 8, JSON_THROW_ON_ERROR);
}

test('an existing collector address is still reported as a duplicate', function (string $hostname, string $column): void {
    $run = poller_duplicate_address_run($hostname, $column);

    expect($run['duplicate'])->toBeTrue()
        ->and($run['params'])->toContain($hostname);
})->with(array(
    'zoned IPv6 hostname' => array('fe80::1%eth0', 'hostname'),
    'IPv4 database host' => array('192.0.2.9', 'dbhost'),
));

test('an unused address is not a duplicate', function (): void {
    expect(poller_duplicate_address_run('192.0.2.10')['duplicate'])->toBeFalse();
});

test('a zoned address stays a bound value', function (): void {
    $hostname = 'fe80::2%eth9';
    $run = poller_duplicate_address_run($hostname);

    expect($run['duplicate'])->toBeFalse()
        ->and($run['params'])->toContain($hostname)
        ->and(substr_count($run['sql'], '?'))->toBe(count($run['params']))
        ->and($run['rows'])->toBe(2);
});

test('text after a zone separator that is not an interface name is not an address', function (): void {
    // is_ipaddress() checks the whole string, so this never reaches the address query.
    $hostname = "fe80::2%x') OR 1=1 OR ('";
    $run = poller_duplicate_address_run($hostname);

    expect($run['sql'])->not->toContain('OR 1=1')
        ->and($run['params'])->not->toContain($hostname)
        ->and($run['rows'])->toBe(2);
});
