<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PaletteColor;

use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Domain\PaletteCsv;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPaletteColorStore;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

beforeEach(function (): void {
    $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $this->db->exec("CREATE TABLE colors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, hex TEXT COLLATE NOCASE UNIQUE, read_only TEXT DEFAULT ''); CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, color_id INT, graph_template_id INT, local_graph_id INT); CREATE TABLE color_template_items (color_id INT); CREATE TABLE settings(name TEXT, value TEXT)");
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($this->db);
    $this->store = new LegacyPaletteColorStore($connection, $this->createMock(PaletteColorAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
});

test('writer does not roll back caller owned transaction', function (): void {
    $this->db->beginTransaction();
    $this->db->exec("INSERT INTO colors (name, hex, read_only) VALUES ('caller prior change','987','')");
    try {
        $this->store->save(1, null, 'nested write', '123', null);
        $this->fail('nested transaction accepted');
    } catch (\RuntimeException) {
        expect($this->db->inTransaction())->toBeTrue()
            ->and($this->db->query("SELECT name FROM colors WHERE hex='987'")->fetchColumn())->toBe('caller prior change')
            ->and((int) $this->db->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(1);
    } finally {
        $this->db->rollBack();
    }
    expect((int) $this->db->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(0);
});

test('csv round trip preserves quotes commas and newlines', function (): void {
    $name = "comma, quote\"\nand apostrophe'";
    expect(PaletteCsv::parse(PaletteCsv::export([new PaletteColor(1, $name, 'aBc', false)])))->toBe([['name' => $name, 'hex' => 'aBc']])
        ->and(PaletteCsv::parse("hex,name\r\n123456,\r\n"))->toBe([['hex' => '123456', 'name' => '']]);
});

test('spreadsheet exports are literal and round trip without changing legacy imports', function (): void {
    foreach (["=1+1", "+SUM(1,2)", "-1+2", "@SUM(1,2)", " =1+1", "\t=1+1", "\r=1+1", "\n=1+1", "'already literal", "''two apostrophes", ''] as $name) {
        $export = PaletteCsv::export([new PaletteColor(7, $name, 'aBc', false)]);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $export);
        rewind($stream);
        expect(fgetcsv($stream, null, ',', '"', ''))->toBe(['name', 'hex', PaletteCsv::LITERAL_MARKER])
            ->and(fgetcsv($stream, null, ',', '"', ''))->toBe(["'" . $name, "'aBc", '1']);
        fclose($stream);
        expect(PaletteCsv::parse($export))->toBe([['name' => $name, 'hex' => 'aBc']]);
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['name', 'hex'], ',', '"', '');
        fputcsv($stream, [$name, 'aBc'], ',', '"', '');
        rewind($stream);
        $legacy = stream_get_contents($stream);
        fclose($stream);
        expect(PaletteCsv::parse($legacy))->toBe([['name' => $name, 'hex' => 'aBc']]);
    }
});

test('unsupported or malformed literal markers fail before decoding names', function (): void {
    foreach ([
        "name,hex,kadupul_literal_v2\n'name,'abc,1\n",
        "name,hex,kadupul_literal_v1\n'name,'abc,2\n",
        "name,hex,kadupul_literal_v1\nname,'abc,1\n",
        "name,hex,kadupul_literal_v1\n'name,abc,1\n",
        "name,hex,kadupul_literal_v1\n'name,'abc,\n",
        "name,hex,kadupul_literal_v1\n'name,'abc,1,extra\n",
    ] as $csv) {
        expect(fn() => PaletteCsv::parse($csv))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toStartWith('CSV ');
        }, message: 'Unsupported or malformed marker was accepted.');
    }
});

test('more colors than one import may hold are refused', function (): void {
    $csv = "name,hex\n";
    for ($color = 0; $color <= 5000; ++$color) {
        $csv .= sprintf("c,%06X\n", $color);
    }
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('CSV may contain at most 5000 colors.');
    PaletteCsv::parse($csv);
});

test('invalid csv fails before writing', function (string $csv): void {
    $this->expectException(\InvalidArgumentException::class);
    PaletteCsv::parse($csv);
})->with('invalid csv');

dataset('invalid csv', function (): array {
    return [["name,hex\na\"b,123\n"], ["name,hex\n\"unfinished,123\n"], ["name,name\na,b\n"], ["name,hex,read_only\na,123,on\n"], ["name,hex\na,12\n"], ["name,hex\na,123\nb,123\n"], ["name,hex\na,abc\nb,ABC\n"], ["name,hex\na,123,extra\n"], ["name,hex\n"], ["name,hex\na,</x>\n"], ["name,hex\n" . str_repeat('x', 41) . ',123'], [str_repeat('x', PaletteCsv::MAX_BYTES + 1)]];
});

test('editable color can be unnamed and raw name persists', function (): void {
    $id = $this->store->save(1, null, '', 'AbC', null);
    $color = $this->store->find($id);
    expect($color->name)->toBe('');
    $name = "<tag>, \"quote\"";
    $this->store->save(1, $id, $name, '123456', $color->revision);
    expect($this->store->find($id)->name)->toBe($name);
});

test('duplicate hex create and edit are validation failures after rollback', function (): void {
    $first = $this->store->save(1, null, 'first', 'aBc', null);
    $second = $this->store->save(1, null, 'second', '123', null);
    foreach ([null, $second] as $id) {
        expect(fn() => $this->store->save(1, $id, 'replacement', 'ABC', $id === null ? null : $this->store->find($id)->revision))->toThrow(function (\InvalidArgumentException $error) use (&$first, &$second): void {
            expect($error->getMessage())->toBe('A Color with this hex value already exists.')
                ->and($error->getPrevious())->toBeInstanceOf(\PDOException::class)
                ->and($this->db->inTransaction())->toBeFalse()
                ->and((int) $this->db->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(2)
                ->and($this->store->find($first)->name)->toBe('first')
                ->and($this->store->find($second)->name)->toBe('second')
                ->and($this->store->find($second)->hex)->toBe('123');
        }, message: 'Duplicate hex was accepted.');
    }
    $this->store->save(1, $first, 'same identity', 'abc', $this->store->find($first)->revision);
    expect($this->store->find($first)->name)->toBe('same identity');
});

test('failed rollback cannot become duplicate hex validation', function (): void {
    foreach ([false, true] as $throw) {
        $db = new class ('sqlite::memory:') extends \PDO {
            public bool $throw = false;
            public function rollBack(): bool
            {
                if ($this->throw) {
                    throw new \PDOException('Injected rollback failure.');
                }
                return false;
            }
        };
        $db->throw = $throw;
        $db->exec("CREATE TABLE colors (id INTEGER PRIMARY KEY, name TEXT, hex TEXT UNIQUE, read_only TEXT); INSERT INTO colors VALUES (1,'original','abc','')");
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->method('get')->willReturn($db);
        $store = new LegacyPaletteColorStore($connection, $this->createMock(PaletteColorAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
        try {
            $store->save(1, null, 'duplicate', 'abc', null);
            $this->fail('An unconfirmed rollback was reported as validation.');
        } catch (\RuntimeException $error) {
            expect($error)->not->toBeInstanceOf(\InvalidArgumentException::class)
                ->and($error->getMessage())->toBe('Color operation rollback was not confirmed.')
                ->and($db->inTransaction())->toBeTrue()
                ->and($db->query('SELECT name FROM colors WHERE id=1')->fetchColumn())->toBe('original');
        } finally {
            $db->exec('ROLLBACK');
        }
    }
});

test('false mysql preconditions fail before beginning the owned transaction', function (): void {
    foreach (['engine', 'isolation'] as $failure) {
        $db = new class ('sqlite::memory:') extends \PDO {
            public string $failure = '';
            public bool $begun = false;
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
            }
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                if (str_starts_with($query, 'SHOW CREATE TABLE ')) {
                    return $this->failure === 'engine' ? false
                        : parent::query("SELECT 'fixture', " . $this->quote("CREATE TABLE fixture (\n) ENGINE=InnoDB"));
                }
                return parent::query($query);
            }
            public function exec(string $statement): int|false
            {
                return str_starts_with($statement, 'SET TRANSACTION ISOLATION') ? false : parent::exec($statement);
            }
            public function beginTransaction(): bool
            {
                $this->begun = true;
                return parent::beginTransaction();
            }
        };
        $db->failure = $failure;
        $db->exec('CREATE TABLE colors (id INTEGER PRIMARY KEY, name TEXT, hex TEXT)');
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->method('get')->willReturn($db);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $access = $this->createMock(PaletteColorAccess::class);
        $access->expects($this->never())->method('assertCurrent');
        $store = new LegacyPaletteColorStore($connection, $access, $this->createMock(AuditTrail::class), $configuration);
        expect(fn() => $store->save(1, null, 'refused', 'abc', null))->toThrow(function (\RuntimeException $error) use (&$failure, &$db): void {
            expect($error->getMessage())->toBe($failure === 'engine' ? 'Color writes require transactional tables.' : 'Color transaction isolation was not confirmed.')
                ->and($db->begun)->toBeFalse()
                ->and($db->inTransaction())->toBeFalse()
                ->and((int) $db->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(0);
        }, message: 'An unconfirmed transaction precondition was accepted.');
    }
});

test('stale edit does not overwrite', function (): void {
    $id = $this->store->save(1, null, 'before', '123', null);
    $revision = $this->store->find($id)->revision;
    $this->store->save(1, $id, 'fresh', '123', $revision);
    try {
        $this->store->save(1, $id, 'stale', '123', $revision);
        $this->fail('stale accepted');
    } catch (\InvalidArgumentException) {
        expect($this->store->find($id)->name)->toBe('fresh');
    }
});

test('named color cannot be changed or deleted', function (): void {
    $this->db->exec("INSERT INTO colors VALUES (1,'Built in','000000','on')");
    $color = $this->store->find(1);
    expect($color->isDeletable())->toBeFalse();
    foreach (['edit', 'delete'] as $action) {
        try {
            $action === 'edit' ? $this->store->save(1, 1, 'forged', '123', $color->revision) : $this->store->delete(1, [1], [1 => $color->revision]);
            $this->fail('named mutation accepted');
        } catch (\InvalidArgumentException) {
            expect($this->store->find(1)->name)->toBe('Built in');
        }
    }
});

test('references protect whole delete selection', function (): void {
    $a = $this->store->save(1, null, 'a', '123', null);
    $b = $this->store->save(1, null, 'b', '456', null);
    $this->db->exec("INSERT INTO color_template_items VALUES ($b)");
    expect($this->store->find($b)->isDeletable())->toBeFalse();
    try {
        $this->store->delete(1, [$a, $b], [$a => $this->store->find($a)->revision, $b => $this->store->find($b)->revision]);
        $this->fail('referenced delete accepted');
    } catch (\InvalidArgumentException) {
        expect($this->store->find($a))->not->toBeNull()
            ->and($this->store->find($b))->not->toBeNull();
    }
});

test('import skips built ins and existing rows unless updates allowed', function (): void {
    $this->db->exec("INSERT INTO colors VALUES (1,'Built in','000000','on'),(2,'Existing','123','')");
    $rows = PaletteCsv::parse("name,hex\nforged,000000\nupdate,123\nnew,456\n");
    expect($this->store->import(1, $rows, false, $this->store->snapshot()))->toBe(['inserted' => 1, 'updated' => 0, 'skipped' => 2])
        ->and($this->store->import(1, $rows, true, $this->store->snapshot()))->toBe(['inserted' => 0, 'updated' => 2, 'skipped' => 1])
        ->and($this->store->find(1)->name)->toBe('Built in')
        ->and($this->store->find(2)->name)->toBe('update');
});

test('import rollback on database failure restores earlier rows', function (): void {
    $this->db->exec("CREATE TRIGGER fail_insert BEFORE INSERT ON colors WHEN NEW.hex = '456' BEGIN SELECT RAISE(ABORT,'injected'); END");
    try {
        $this->store->import(1, PaletteCsv::parse("name,hex\na,123\nb,456\n"), false, $this->store->snapshot());
        $this->fail('trigger did not fail');
    } catch (\PDOException) {
        expect((int) $this->db->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(0);
    }
});

test('stale import snapshot rejects concurrent changes', function (): void {
    $snapshot = $this->store->snapshot();
    $this->store->save(1, null, 'concurrent', '789', null);
    $this->expectException(\InvalidArgumentException::class);
    $this->store->import(1, PaletteCsv::parse("name,hex\na,123\n"), true, $snapshot);
});

test('filter and usage counts match legacy and export ignores pagination', function (): void {
    $this->db->exec("INSERT INTO colors VALUES (1,'Named','000000','on'),(2,'Custom','123',''); INSERT INTO graph_templates_item VALUES (1,2,5,6),(2,2,5,6),(3,2,5,0)");
    $filters = PaletteColorFilters::fromQuery(['named' => 'false', 'has_graphs' => 'true', 'rows' => '1'], 25);
    $page = $this->store->list($filters);
    expect($page->total)->toBe(1)
        ->and($page->presets[0]->graphs)->toBe(1)
        ->and($page->presets[0]->templates)->toBe(1)
        ->and($this->store->export(PaletteColorFilters::fromQuery(['named' => 'false', 'rows' => '1'], 25)))->toHaveCount(2);
});

test('import refuses a blank line rather than skipping it', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('CSV contains an invalid row.');
    PaletteCsv::parse("name,hex\n\nred,FF0000\n");
});

dataset('unusable preferences', function (): array {
    return ['a flag stored as a boolean' => ['{"named":true}'], 'a list where text belongs' => ['{"rows":["25"]}']];
});

test('stored filters holding anything but text and numbers are ignored', function (string $json): void {
    $this->db->exec('CREATE TABLE settings_user(user_id INT, name TEXT, value TEXT)');
    $this->db->prepare("INSERT INTO settings_user VALUES (0, 'palette_colors_filters', ?)")->execute(['{"rows":25,"named":"true"}']);
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($this->db);
    $access = $this->createMock(PaletteColorAccess::class);
    $access->method('authorize')->willReturn(new \Kadupul\IdentityAccess\Contract\Actor(0, 'operator'));
    $preferences = new \Kadupul\Graphing\Infrastructure\Legacy\LegacyPaletteColorPreferences($access, $connection, $this->createMock(LegacyConfiguration::class));
    expect($preferences->load())->toBe(['rows' => '25', 'named' => 'true']);

    $this->db->prepare('UPDATE settings_user SET value = ?')->execute([$json]);

    expect($preferences->load())->toBeNull();
})->with('unusable preferences');
