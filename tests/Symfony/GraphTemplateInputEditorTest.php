<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateInputEditor;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateInputEditor;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateInputColumn;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateAccess;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateInputCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateInputEditor;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Psr\Log\AbstractLogger;

beforeEach(function (): void {
    $this->revoked = false;
    $this->audit = [];
    $this->logged = [];
    $this->statements = [];
    $statements = &$this->statements;
    $logger = new class ($statements) extends AbstractLogger {
        /** @param list<string> $statements */
        public function __construct(private array &$statements) {}

        public function log($level, \Stringable|string $message, array $context = []): void
        {
            if (isset($context['sql']) && is_string($context['sql'])) {
                $this->statements[] = $context['sql'];
            }
        }
    };
    $configuration = new \Doctrine\DBAL\Configuration();
    $configuration->setMiddlewares([new Middleware($logger)]);
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
    foreach ([
        "CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, hash TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT '', graph_template_id INT NOT NULL DEFAULT 0, name TEXT NOT NULL DEFAULT '', description TEXT, column_name TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE graph_template_input_defs (graph_template_input_id INT NOT NULL, graph_template_item_id INT NOT NULL, PRIMARY KEY (graph_template_input_id, graph_template_item_id))',
        "CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_template_item_id INT NOT NULL DEFAULT 0, local_graph_id INT NOT NULL DEFAULT 0, graph_template_id INT NOT NULL DEFAULT 0,
                task_item_id INT NOT NULL DEFAULT 0, color_id INT NOT NULL DEFAULT 0, graph_type_id INT NOT NULL DEFAULT 0, consolidation_function_id INT NOT NULL DEFAULT 0,
                text_format TEXT DEFAULT '', sequence INT NOT NULL DEFAULT 0)",
        "INSERT INTO graph_templates VALUES (1, 'aaaa', 'Traffic <b>'), (2, 'bbbb', 'Other')",
        // Template 1 owns items 11 to 13; template 2 owns item 21.
        "INSERT INTO graph_templates_item (id, graph_template_id, graph_type_id, consolidation_function_id, sequence, text_format) VALUES
                (11, 1, 4, 1, 1, 'In'), (12, 1, 9, 4, 2, 'Cur'), (13, 1, 7, 3, 3, 'Max'), (21, 2, 4, 1, 1, 'Foreign')",
        // Graphs 100 and 101 were built from template 1.
        "INSERT INTO graph_templates_item (id, local_graph_template_item_id, local_graph_id, graph_template_id, task_item_id, text_format) VALUES
                (1011, 11, 100, 1, 7, 'Inbound'), (1012, 12, 100, 1, 0, 'Old 12'), (1013, 13, 100, 1, 0, 'Old 13'),
                (1111, 11, 101, 1, 0, 'Second'), (1112, 12, 101, 1, 5, 'Old 12b'), (1113, 13, 101, 1, 0, 'Old 13b')",
        "INSERT INTO graph_template_input VALUES (5, '0123456789abcdef0123456789abcdef', 1, 'Legend', 'Text', 'text_format'), (6, 'cccc', 2, 'Foreign', '', 'text_format')",
        'INSERT INTO graph_template_input_defs VALUES (5, 11), (6, 21)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        expect($this->database->isTransactionActive())->toBeTrue();
        if ($this->revoked) {
            throw new GraphTemplateAccessDenied(false);
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $logged = &$this->logged;
    $errors = new class ($logged) extends AbstractLogger {
        /** @param list<string> $logged */
        public function __construct(private array &$logged) {}

        public function log($level, \Stringable|string $message, array $context = []): void
        {
            $this->logged[] = $level . ': ' . $message;
        }
    };
    $this->editor = new DbalGraphTemplateInputEditor($this->database, $access, $audit, $configuration, $errors);
    $this->catalog = new DbalGraphTemplateInputCatalog($this->database);
});

test('the column choices are the legacy allowlist', function (): void {
    require_once dirname(__DIR__, 2) . '/lib/graph_template_input.php';
    foreach (GraphTemplateInputColumn::cases() as $column) {
        expect(\graph_template_input_column($column->value))->toBe($column->value);
    }
    foreach (['local_graph_id', 'id', 'hash', 'graph_template_id', 'local_graph_template_item_id', 'data_template_id'] as $refused) {
        expect(\graph_template_input_column($refused))->toBeNull($refused);
    }
    expect(GraphTemplateInputColumn::cases())->toHaveCount(17);
});

test('the catalog reads only the templates own items and inputs', function (): void {
    expect($this->catalog->templateName(1))->toBe('Traffic <b>')
        ->and($this->catalog->templateName(9))->toBeNull()
        ->and($this->catalog->find(1, 6))->toBeNull('an input of another template is not found');
    $input = $this->catalog->find(1, 5);
    expect([$input->id, $input->templateId, $input->name, $input->description, $input->column, $input->itemIds])->toBe([5, 1, 'Legend', 'Text', 'text_format', [11]]);
    $items = $this->catalog->items(1, 5);
    expect(array_map(static fn($item): array => [$item->id, $item->position, $item->selected, $item->typeName(), $item->consolidationName(), $item->emphasised()], $items))->toBe([[11, 1, true, 'LINE1', 'AVERAGE', true], [12, 2, false, 'GPRINT', 'LAST', false], [13, 3, false, 'AREA', 'MAX', true]])
        ->and(array_map(static fn($item): bool => $item->selected, $this->catalog->items(1, null)))->toBe([false, false, false]);
    $this->statements = [];
    $this->catalog->items(1, 5);
    expect($this->statements)->toHaveCount(1, 'the item list is one query');
});

test('creation stores the input with a fresh hash and its items', function (): void {
    $id = $this->editor->save(7, 1, null, '<i>Name</i>', '', 'color_id', [13, 11, 13], null);
    $row = $this->database->fetchAssociative('SELECT * FROM graph_template_input WHERE id = ?', [$id]);
    expect([$row['name'], $row['description'], $row['column_name'], (string) $row['graph_template_id']])->toBe(['<i>Name</i>', '', 'color_id', '1'])
        ->and($row['hash'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(defs($id))->toBe([11, 13])
        ->and(texts(100, [12, 13]))->toBe(['Old 12', 'Old 13'], 'a new input pushes nothing')
        ->and([$this->audit[0]->action, $this->audit[0]->decision, $this->audit[0]->outcome, $this->audit[0]->targetId])->toBe(['graphing.graph_template_input.create', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, '1']);
});

test('new members take the inputs current value on every graph', function (): void {
    $input = $this->catalog->find(1, 5);
    expect($this->editor->save(7, 1, 5, 'Renamed', 'Desc', 'text_format', [11, 12], $input->revision))->toBe(5)
        ->and(texts(100, [11, 12, 13]))->toBe(['Inbound', 'Inbound', 'Old 13'])
        ->and(texts(101, [11, 12, 13]))->toBe(['Second', 'Second', 'Old 13b'])
        ->and(defs(5))->toBe([11, 12])
        ->and($this->database->fetchOne('SELECT hash FROM graph_template_input WHERE id = 5'))->toBe('0123456789abcdef0123456789abcdef');
    // Dropping a member pushes nothing and leaves its graph values alone.
    $this->editor->save(7, 1, 5, 'Renamed', 'Desc', 'text_format', [12], $this->catalog->find(1, 5)->revision);
    expect(defs(5))->toBe([12])
        ->and(texts(100, [11, 12]))->toBe(['Inbound', 'Inbound']);
});

test('an empty data source is never pushed and a malformed hash is replaced', function (): void {
    $this->database->executeStatement("UPDATE graph_template_input SET hash = 'not-a-hash', column_name = 'task_item_id' WHERE id = 5");
    $this->editor->save(7, 1, 5, 'Source', '', 'task_item_id', [11, 12], $this->catalog->find(1, 5)->revision);
    // Graph 100 holds data source 7 on item 11; graph 101 holds none, so its item 12 keeps 5.
    expect(array_map(intval(...), $this->database->fetchFirstColumn('SELECT task_item_id FROM graph_templates_item WHERE local_graph_template_item_id = 12 ORDER BY local_graph_id')))->toBe([7, 5])
        ->and((string) $this->database->fetchOne('SELECT hash FROM graph_template_input WHERE id = 5'))->toMatch('/\A[0-9a-f]{32}\z/');
});

test('a malformed stored value stops the push out but not the save', function (): void {
    $this->database->executeStatement("UPDATE graph_templates_item SET text_format = ? WHERE id = 1111", [str_repeat('x', 300)]);
    $this->editor->save(7, 1, 5, 'Legend', 'Text', 'text_format', [11, 12], $this->catalog->find(1, 5)->revision);
    expect(defs(5))->toBe([11, 12])
        ->and(texts(100, [12]))->toBe(['Old 12'])
        ->and($this->logged)->toBe(['error: Graph item input push-out refused an invalid stored value.']);
});

dataset('refusals', function (): iterable {
    yield 'item of another template' => [[11, 21], 5, GraphTemplateInputEditor::RELATIONSHIP];
    yield 'local graph item' => [[1011], 5, GraphTemplateInputEditor::RELATIONSHIP];
    yield 'missing item' => [[99], 5, GraphTemplateInputEditor::RELATIONSHIP];
    yield 'input of another template' => [[11], 6, GraphTemplateInputEditor::NOT_FOUND];
    yield 'new input with a foreign item' => [[21], null, GraphTemplateInputEditor::RELATIONSHIP];
});

test('cross template references are refused and rolled back', function (array $items, ?int $inputId, string $message): void {
    $before = rows();
    $revision = $inputId === null ? null : ($this->catalog->find(1, $inputId)?->revision ?? 'none');
    expect(fn() => $this->editor->save(7, 1, $inputId, 'Forged', '', 'text_format', $items, $revision))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'A cross-template reference was saved.');
    expect(rows())->toBe($before)
        ->and([$this->audit[0]->decision, $this->audit[0]->outcome])->toBe([AuditEvent::ALLOWED, AuditEvent::FAILED]);
})->with('refusals');

test('a failed item rewrite leaves the input its items and graph values as they were', function (): void {
    $this->database->executeStatement("CREATE TRIGGER refuse_13 BEFORE INSERT ON graph_template_input_defs WHEN NEW.graph_template_item_id = 13 BEGIN SELECT RAISE(ABORT, 'refused'); END");
    $before = rows();
    expect(fn() => $this->editor->save(7, 1, 5, 'Changed', 'Changed', 'text_format', [11, 12, 13], $this->catalog->find(1, 5)->revision))->toThrow(\Doctrine\DBAL\Exception::class, message: 'The refused insert was ignored.');
    expect(rows())->toBe($before)
        ->and($this->database->isTransactionActive())->toBeFalse();
});

test('stale forms missing templates and invalid values write nothing', function (): void {
    $before = rows();
    $revision = $this->catalog->find(1, 5)->revision;
    foreach ([
        [1, 5, 'Legend', 'text_format', [11], 'stale', GraphTemplateInputEditor::STALE],
        [1, 5, 'Legend', 'text_format', [11], null, GraphTemplateInputEditor::STALE],
        [9, null, 'Legend', 'text_format', [], null, GraphTemplateInputEditor::TEMPLATE_NOT_FOUND],
        [1, 5, '', 'text_format', [11], $revision, 'Enter a name of 1 to 255 characters.'],
        [1, 5, str_repeat('é', 256), 'text_format', [11], $revision, 'Enter a name of 1 to 255 characters.'],
        [1, 5, "\xff", 'text_format', [11], $revision, 'Enter a name of 1 to 255 characters.'],
        [1, 5, 'Legend', 'local_graph_id', [11], $revision, 'Choose a field type.'],
        [1, 5, 'Legend', 'text_format, sleep(1)', [11], $revision, 'Choose a field type.'],
        [1, 5, 'Legend', 'text_format', [0], $revision, GraphTemplateInputEditor::RELATIONSHIP],
        [1, 5, 'Legend', 'text_format', ['11'], $revision, GraphTemplateInputEditor::RELATIONSHIP],
        [1, 5, 'Legend', 'text_format', [1 => 11], $revision, GraphTemplateInputEditor::RELATIONSHIP],
        [1, 5, 'Legend', 'text_format', range(1, 1001), $revision, GraphTemplateInputEditor::RELATIONSHIP],
    ] as [$template, $input, $name, $column, $items, $rev, $message]) {
        try {
            $this->editor->save(7, $template, $input, $name, '', $column, $items, $rev);
            $this->fail('Saved: ' . $message);
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe($message);
        }
    }
    expect(fn() => $this->editor->save(7, 1, 5, 'Legend', str_repeat('x', 65536), 'text_format', [], $revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Enter a description of at most 65535 bytes.');
    }, message: 'An oversized description was saved.');
    expect(rows())->toBe($before);
});

test('removal needs the current revision and deletes the input with its items', function (): void {
    $before = rows();
    foreach ([[1, 6, 'x', GraphTemplateInputEditor::NOT_FOUND], [1, 5, 'stale', GraphTemplateInputEditor::STALE], [2, 5, 'x', GraphTemplateInputEditor::NOT_FOUND]] as [$template, $input, $revision, $message]) {
        expect(fn() => $this->editor->remove(7, $template, $input, $revision))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
            expect($error->getMessage())->toBe($message);
        }, message: 'Removed: ' . $message);
    }
    expect(rows())->toBe($before);
    $this->editor->remove(7, 1, 5, $this->catalog->find(1, 5)->revision);
    expect($this->database->fetchOne('SELECT id FROM graph_template_input WHERE id = 5'))->toBeFalse()
        ->and(defs(5))->toBe([])
        ->and(defs(6))->toBe([21], 'another input keeps its items')
        ->and(end($this->audit)->action)->toBe('graphing.graph_template_input.delete');
});

test('an input can lose every item', function (): void {
    $this->editor->save(7, 1, 5, 'Legend', 'Text', 'text_format', [], $this->catalog->find(1, 5)->revision);
    expect(defs(5))->toBe([]);
});

test('unconfirmed creation and removal roll back', function (): void {
    // The next ID would not fit graph_template_input.id (mediumint unsigned).
    $this->database->executeStatement("INSERT INTO graph_template_input (id, graph_template_id, name) VALUES (16777215, 2, 'Last')");
    $before = rows();
    try {
        $this->editor->save(7, 1, null, 'Overflow', '', 'text_format', [11], null);
        $this->fail('An unrepresentable ID was accepted.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Graph Item Input creation was not confirmed.');
    }
    expect(rows())->toBe($before);

    $this->database->executeStatement('CREATE TRIGGER keep_5 BEFORE DELETE ON graph_template_input WHEN OLD.id = 5 BEGIN SELECT RAISE(IGNORE); END');
    expect(fn() => $this->editor->remove(7, 1, 5, $this->catalog->find(1, 5)->revision))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Graph Item Input removal was not confirmed.');
    }, message: 'An unconfirmed removal was reported.');
    expect(defs(5))->toBe([11]);
});

test('an unexpected stored row is refused instead of read', function (): void {
    $input = $this->catalog->find(1, 5);
    $this->database->executeStatement("UPDATE graph_templates_item SET local_graph_id = 'x' WHERE id = 1111");
    $before = rows();
    expect(fn() => $this->editor->save(7, 1, 5, 'Renamed', '', 'text_format', [11, 12], $input->revision))->toThrow(function (\UnexpectedValueException $error): void {
        expect($error->getMessage())->toBe('The graph template tables returned an unexpected row.');
    }, message: 'A malformed graph ID was read.');
    expect(rows())->toBe($before, 'the save rolled back');

    $this->database->executeStatement("UPDATE graph_templates_item SET graph_type_id = 'LINE1' WHERE id = 12");
    $this->expectException(\UnexpectedValueException::class);
    $this->catalog->items(1, 5);
});

test('revoked access writes nothing', function (): void {
    $this->revoked = true;
    $before = rows();
    foreach ([fn() => $this->editor->save(7, 1, null, 'Denied', '', 'text_format', [], null), fn() => $this->editor->remove(7, 1, 5, $this->catalog->find(1, 5)->revision)] as $write) {
        expect(fn() => $write())->toThrow(GraphTemplateAccessDenied::class, message: 'A revoked actor wrote.');
    }
    expect(rows())->toBe($before)
        ->and([$this->audit[0]->decision, $this->audit[0]->outcome])->toBe([AuditEvent::DENIED, AuditEvent::DENIED]);
});

test('access needs the templates realm and rechecks the console realm for writes', function (): void {
    foreach ([
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE user_auth (id INT PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT)',
        'CREATE TABLE user_auth_realm (user_id INT, realm_id INT)',
        'CREATE TABLE user_auth_group (id INT, enabled TEXT)',
        'CREATE TABLE user_auth_group_members (group_id INT, user_id INT)',
        'CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT)',
        "INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', 'guest')",
        "INSERT INTO user_auth VALUES (9, 'operator', 'on', '', ''), (10, 'guest', 'on', '', ''), (11, 'locked', 'on', 'on', '')",
        // Realm 9 (Data Source Profiles) is not the Graph Templates realm.
        'INSERT INTO user_auth_realm VALUES (9, 8), (9, 9), (10, 8), (10, 10), (11, 8), (11, 10)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $actor = new Actor(9, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(static function () use (&$actor): ?Actor {
        return $actor;
    });
    $access = new DbalGraphTemplateAccess($console, $this->database);
    $denied = static function (callable $check): bool {
        try {
            $check();
        } catch (GraphTemplateAccessDenied) {
            return true;
        }
        return false;
    };
    expect($denied(static fn() => $access->authorize()))->toBeTrue();
    $this->database->executeStatement("INSERT INTO user_auth_group VALUES (3, 'on'); INSERT INTO user_auth_group_members VALUES (3, 9); INSERT INTO user_auth_group_realm VALUES (3, 10)");
    expect($access->authorize()->id)->toBe(9);

    $this->database->beginTransaction();
    $access->assertCurrent(9);
    expect($denied(static fn() => $access->assertCurrent(10)))->toBeTrue('another account than the session');
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 8');
    expect($denied(static fn() => $access->assertCurrent(9)))->toBeTrue('the console realm is rechecked');
    $this->database->rollBack();

    foreach ([new Actor(10, 'guest'), new Actor(11, 'locked')] as $actor) {
        expect($denied(static fn() => $access->authorize()))->toBeTrue($actor->username);
    }
    $actor = new Actor(9, 'operator');
    $this->database->executeStatement("UPDATE settings SET value = '5' WHERE name = 'auth_method'");
    expect($denied(static fn() => $access->authorize()))->toBeTrue('an unknown authentication method');
    $actor = null;
    expect(fn() => $access->authorize())->toThrow(function (GraphTemplateAccessDenied $error): void {
        expect($error->unauthenticated)->toBeTrue();
    }, message: 'An anonymous request was admitted.');
    $this->expectException(\LogicException::class);
    $access->assertCurrent(9);
});

/** @return list<int> */
function defs(int $inputId): array
{
    return array_map(intval(...), test()->database->fetchFirstColumn('SELECT graph_template_item_id FROM graph_template_input_defs WHERE graph_template_input_id = ? ORDER BY 1', [$inputId]));
}

/**
 * @param list<int> $templateItems
 * @return list<string>
 */
function texts(int $graphId, array $templateItems): array
{
    return array_map(fn(int $item): string => (string) test()->database->fetchOne('SELECT text_format FROM graph_templates_item WHERE local_graph_id = ? AND local_graph_template_item_id = ?', [$graphId, $item]), $templateItems);
}

/** @return array<string, list<array<string, mixed>>> */
function rows(): array
{
    $rows = [];
    foreach (['graph_template_input', 'graph_template_input_defs', 'graph_templates_item'] as $table) {
        $rows[$table] = test()->database->fetchAllAssociative("SELECT * FROM $table ORDER BY 1, 2");
    }
    return $rows;
}
