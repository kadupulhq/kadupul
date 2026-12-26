<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDataQueryXmlFields;

use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryXmlFields;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;

// The handoff to bin/legacy-data-query-fields.php, with a stub worker in a temporary project directory.

beforeEach(function (): void {
    $this->directory = '';
    $this->directory = sys_get_temp_dir() . '/kadupul-dq-fields-' . bin2hex(random_bytes(6));
    mkdir($this->directory . '/bin', 0o700, true);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory . '/bin');
    rmdir($this->directory);
});

test('found and missing files are reported', function (): void {
    worker('echo "legacy output\n", "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "found",'
        . ' "fields" => ["ifIndex" => "ifIndex (Index)", "7" => "id " . $c["snmp_query_id"]]]]), PHP_EOL;');
    expect(fields(PHP_BINARY)->outputs(7))->toBe(['ifIndex' => 'ifIndex (Index)', '7' => 'id 7']);
    worker('echo "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "missing", "fields" => []]]), PHP_EOL;');
    expect(fields(PHP_BINARY)->outputs(7))->toBeNull();
});

test('malformed or failed answers fail', function (): void {
    $answer = static fn(array $value): string => 'echo "' . LegacyDataQueryXmlFields::MARKER . '=", ' . var_export(json_encode($value, JSON_THROW_ON_ERROR), true) . ', PHP_EOL;';
    foreach ([
        'nothing' => 'echo "no marker\n";',
        'broken' => 'echo "' . LegacyDataQueryXmlFields::MARKER . '=broken\n";',
        'exit' => $answer(['status' => 'ok', 'result' => ['xml' => 'found', 'fields' => []]]) . ' exit(1);',
        'failed' => $answer(['status' => 'failed', 'result' => []]),
        'maybe' => $answer(['status' => 'ok', 'result' => ['xml' => 'maybe', 'fields' => []]]),
        'no fields' => $answer(['status' => 'ok', 'result' => ['xml' => 'found']]),
        'nested' => $answer(['status' => 'ok', 'result' => ['xml' => 'found', 'fields' => ['a' => ['b']]]]),
    ] as $case => $body) {
        worker($body);
        expect(fn() => fields(PHP_BINARY)->outputs(7))->toThrow(function (\RuntimeException $error) use (&$case): void {
            expect($error->getMessage())->toBe('The data query XML file could not be read.', $case);
        }, message: 'A malformed worker answer was accepted: ' . $case);
    }
});

test('the worker runs under the configured or default interpreter', function (): void {
    // The stub answers with the interpreter that ran it.
    worker('echo "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "found", "fields" => [PHP_BINARY => "x"]]]), PHP_EOL;');
    foreach ([' ' . PHP_BINARY . ' ' => PHP_BINARY, '' => PHP_BINDIR . '/php'] as $configured => $expected) {
        expect(array_map('realpath', array_keys((array) fields($configured)->outputs(9))))->toBe([realpath($expected)]);
    }
});

test('the container wires the adapter', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        expect($kernel->getContainer()->get('test.service_container')->get(DataQueryXmlFields::class))->toBeInstanceOf(LegacyDataQueryXmlFields::class);
    } finally {
        $kernel->shutdown();
    }
});

function worker(string $body): void
{
    file_put_contents(test()->directory . '/bin/legacy-data-query-fields.php', '<?php $c = json_decode(stream_get_contents(STDIN), true); ' . $body);
}

function fields(string $configured): LegacyDataQueryXmlFields
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', $configured]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    return new LegacyDataQueryXmlFields($database, test()->directory);
}
