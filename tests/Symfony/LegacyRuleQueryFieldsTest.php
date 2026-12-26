<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyRuleQueryFields;

use Kadupul\Automation\Application\Port\RuleQueryFields;
use Kadupul\Automation\Infrastructure\Legacy\LegacyRuleQueryFields;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryWorker;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;

// The handoff to bin/legacy-automation-rule-fields.php, with a stub worker in a temporary project directory.

const UNREADABLE = 'The data query XML file could not be read.';

beforeEach(function (): void {
    $this->directory = '';
    $this->directory = sys_get_temp_dir() . '/kadupul-rule-fields-' . bin2hex(random_bytes(6));
    mkdir($this->directory . '/bin', 0o700, true);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory . '/bin');
    rmdir($this->directory);
});

test('the input fields of the asked query are returned', function (): void {
    worker('echo "' . LegacyRuleQueryFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["query_id" => $c["snmp_query_id"],'
        . ' "fields" => ["ifIndex" => "ifIndex (Index)", "7" => "id " . $c["snmp_query_id"]]]]), PHP_EOL;');

    expect(fields(' ' . PHP_BINARY . ' ')->inputs(7))->toBe(['ifIndex' => 'ifIndex (Index)', '7' => 'id 7']);
});

test('malformed noisy or failed answers fail', function (): void {
    $line = static fn(array $value): string => 'echo "' . LegacyRuleQueryFields::MARKER . '=", ' . var_export(json_encode($value, JSON_THROW_ON_ERROR), true) . ', PHP_EOL;';
    $good = $line(['status' => 'ok', 'result' => ['query_id' => 7, 'fields' => []]]);
    foreach ([
        'nothing' => 'echo "no marker\n";',
        'broken' => 'echo "' . LegacyRuleQueryFields::MARKER . '=broken\n";',
        // Unlike the data query reader, anything beside the answer line is refused.
        'noise before' => 'echo "legacy output\n";' . $good,
        'noise after' => $good . ' echo "legacy output\n";',
        'exit' => $good . ' exit(1);',
        'failed' => $line(['status' => 'failed', 'result' => []]),
        'other query' => $line(['status' => 'ok', 'result' => ['query_id' => 8, 'fields' => []]]),
        'text query' => $line(['status' => 'ok', 'result' => ['query_id' => '7', 'fields' => []]]),
        'no fields' => $line(['status' => 'ok', 'result' => ['query_id' => 7]]),
        'nested' => $line(['status' => 'ok', 'result' => ['query_id' => 7, 'fields' => ['a' => ['b']]]]),
    ] as $case => $body) {
        worker($body);
        expect(fn() => fields(PHP_BINARY)->inputs(7))->toThrow(function (\RuntimeException $error) use (&$case): void {
            expect($error->getMessage())->toBe(UNREADABLE, $case);
        }, message: 'A malformed worker answer was accepted: ' . $case);
    }
});

test('the container wires the adapter', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        expect($kernel->getContainer()->get('test.service_container')->get(RuleQueryFields::class))->toBeInstanceOf(LegacyRuleQueryFields::class);
    } finally {
        $kernel->shutdown();
    }
});

function worker(string $body): void
{
    file_put_contents(test()->directory . '/bin/legacy-automation-rule-fields.php', '<?php $c = json_decode(stream_get_contents(STDIN), true); ' . $body);
}

function fields(string $configured): LegacyRuleQueryFields
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', $configured]);
    $database = test()->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);

    return new LegacyRuleQueryFields(new LegacyDataQueryWorker($database, test()->directory));
}
