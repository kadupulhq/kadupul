<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryXmlFields;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/** The handoff to bin/legacy-data-query-fields.php, with a stub worker in a temporary project directory. */
final class LegacyDataQueryXmlFieldsTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-dq-fields-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/bin', 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/bin');
        rmdir($this->directory);
    }

    public function testFoundAndMissingFilesAreReported(): void
    {
        $this->worker('echo "legacy output\n", "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "found",'
            . ' "fields" => ["ifIndex" => "ifIndex (Index)", "7" => "id " . $c["snmp_query_id"]]]]), PHP_EOL;');
        self::assertSame(['ifIndex' => 'ifIndex (Index)', '7' => 'id 7'], $this->fields(PHP_BINARY)->outputs(7));
        $this->worker('echo "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "missing", "fields" => []]]), PHP_EOL;');
        self::assertNull($this->fields(PHP_BINARY)->outputs(7));
    }

    public function testMalformedOrFailedAnswersFail(): void
    {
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
            $this->worker($body);
            try {
                $this->fields(PHP_BINARY)->outputs(7);
                self::fail('A malformed worker answer was accepted: ' . $case);
            } catch (\RuntimeException $error) {
                self::assertSame('The data query XML file could not be read.', $error->getMessage(), $case);
            }
        }
    }

    public function testTheWorkerRunsUnderTheConfiguredOrDefaultInterpreter(): void
    {
        // The stub answers with the interpreter that ran it.
        $this->worker('echo "' . LegacyDataQueryXmlFields::MARKER . '=", json_encode(["status" => "ok", "result" => ["xml" => "found", "fields" => [PHP_BINARY => "x"]]]), PHP_EOL;');
        foreach ([' ' . PHP_BINARY . ' ' => PHP_BINARY, '' => PHP_BINDIR . '/php'] as $configured => $expected) {
            self::assertSame([realpath($expected)], array_map('realpath', array_keys((array) $this->fields($configured)->outputs(9))));
        }
    }

    public function testTheContainerWiresTheAdapter(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            self::assertInstanceOf(LegacyDataQueryXmlFields::class, $kernel->getContainer()->get('test.service_container')->get(DataQueryXmlFields::class));
        } finally {
            $kernel->shutdown();
        }
    }

    private function worker(string $body): void
    {
        file_put_contents($this->directory . '/bin/legacy-data-query-fields.php', '<?php $c = json_decode(stream_get_contents(STDIN), true); ' . $body);
    }

    private function fields(string $configured): LegacyDataQueryXmlFields
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', $configured]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        return new LegacyDataQueryXmlFields($database, $this->directory);
    }
}
