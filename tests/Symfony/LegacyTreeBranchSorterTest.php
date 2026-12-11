<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyTreeBranchSorter;
use PHPUnit\Framework\TestCase;

/** The sorter trusts only one ok result for the tree it asked about from the tree save worker. */
final class LegacyTreeBranchSorterTest extends TestCase
{
    private string $project;
    private Connection $database;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/kadupul-tree-sorter-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->project . '/bin', 0700, true));
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->database->executeStatement("CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
        // The worker runs under the configured CLI interpreter, as under a web SAPI.
        $this->database->insert('settings', ['name' => 'path_php_binary', 'value' => PHP_BINARY]);
    }

    protected function tearDown(): void
    {
        foreach (['bin/legacy-tree-save.php', 'request.json'] as $file) {
            if (is_file($this->project . '/' . $file)) {
                unlink($this->project . '/' . $file);
            }
        }
        rmdir($this->project . '/bin');
        rmdir($this->project);
    }

    public function testASortedTreeIsConfirmedByTheWorker(): void
    {
        $this->worker('print "KADUPUL_TREE_SAVE_RESULT=" . json_encode(["status" => "ok", "id" => 7]) . "\n";');
        (new LegacyTreeBranchSorter($this->database, $this->project))->resort(7);
        self::assertSame(['database' => 'local', 'kind' => 'resort', 'tree_id' => 7], json_decode((string) file_get_contents($this->project . '/request.json'), true, 4, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function unconfirmedOutcomes(): iterable
    {
        yield 'the worker died before reporting' => ['fwrite(STDERR, "PHP Fatal error"); exit(255);'];
        yield 'two results' => ['print "KADUPUL_TREE_SAVE_RESULT={\"status\":\"ok\",\"id\":7}\nKADUPUL_TREE_SAVE_RESULT={\"status\":\"ok\",\"id\":7}\n";'];
        yield 'a database failure' => ['print "KADUPUL_TREE_SAVE_RESULT=" . json_encode(["status" => "error", "id" => 7]) . "\n"; exit(1);'];
        yield 'another tree' => ['print "KADUPUL_TREE_SAVE_RESULT=" . json_encode(["status" => "ok", "id" => 8]) . "\n";'];
        yield 'an ok result with a failed exit' => ['print "KADUPUL_TREE_SAVE_RESULT=" . json_encode(["status" => "ok", "id" => 7]) . "\n"; exit(1);'];
        yield 'a result that is not an object' => ['print "KADUPUL_TREE_SAVE_RESULT={\"status\":}\n";'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfirmedOutcomes')]
    public function testAnUnconfirmedSortIsAFailure(string $body): void
    {
        $this->worker($body);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The tree branches could not be sorted.');
        (new LegacyTreeBranchSorter($this->database, $this->project))->resort(7);
    }

    private function worker(string $body): void
    {
        $source = "<?php\nfile_put_contents(__DIR__ . '/../request.json', stream_get_contents(STDIN));\n" . $body . "\n";
        self::assertNotFalse(file_put_contents($this->project . '/bin/legacy-tree-save.php', $source));
    }
}
