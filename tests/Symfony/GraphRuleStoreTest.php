<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphRuleStore;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\GraphRuleChange;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\Automation\Infrastructure\Persistence\DbalGraphRuleStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Psr\Log\AbstractLogger;

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $statements = new class extends AbstractLogger {
        /** @var list<string> */
        public array $sql = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            if (is_string($context['sql'] ?? null)) {
                $this->sql[] = $context['sql'];
            }
        }
    };
    $this->statements = $statements;
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => GraphRuleIdentityLessConnection::class], (new Configuration())->setMiddlewares([new Middleware($statements)]));
    // The cacti.sql columns, with their defaults, and the rule cacti.sql seeds.
    foreach ([
        "CREATE TABLE automation_graph_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', snmp_query_id INT NOT NULL DEFAULT 0,
                graph_type_id INT NOT NULL DEFAULT 0, enabled TEXT DEFAULT '')",
        "INSERT INTO automation_graph_rules VALUES (1, 'Traffic 64 bit Server', 1, 12, 'on')",
        "CREATE TABLE automation_graph_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0,
                operation INT NOT NULL DEFAULT 0, field TEXT NOT NULL DEFAULT '', operator INT NOT NULL DEFAULT 0, pattern TEXT NOT NULL DEFAULT '')",
        "INSERT INTO automation_graph_rule_items (id, rule_id, field) VALUES (5, 1, 'ifOperStatus')",
        "CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, rule_type INT NOT NULL DEFAULT 0,
                sequence INT NOT NULL DEFAULT 0, operation INT NOT NULL DEFAULT 0, field TEXT NOT NULL DEFAULT '', operator INT NOT NULL DEFAULT 0, pattern TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INT, name TEXT)',
        "INSERT INTO snmp_query VALUES (1, 'SNMP - Interface Statistics'), (3, 'Host MIB - Disks')",
        "INSERT INTO snmp_query_graph VALUES (12, 1, 'In/Out Bits (64-bit)'), (2, 1, 'In/Out Bits'), (17, 3, 'Used Space')",
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new AutomationTemplateAccessDenied(false);
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalGraphRuleStore($this->database, $access, $audit, $configuration);
});

test('the seeded rule loads and saves unchanged', function (): void {
    $rule = $this->store->find(1);
    expect($rule)->not->toBeNull()
        ->and([$rule->name, $rule->snmpQueryId, $rule->graphTypeId, $rule->enabled])->toBe(['Traffic 64 bit Server', 1, 12, true]);
    $before = $this->database->fetchAllAssociative('SELECT * FROM automation_graph_rules');
    expect($this->store->save(7, 1, new GraphRuleChange($rule->name, $rule->snmpQueryId, $rule->graphTypeId, $rule->enabled), $rule->revision))->toBe(1)
        ->and($this->database->fetchAllAssociative('SELECT * FROM automation_graph_rules'))->toEqual($before)
        ->and($this->store->find(2))->toBeNull()
        ->and($this->audit[0]->action)->toBe('automation.graph_rule.edit')
        ->and($this->checkedInTransaction)->toBe([true]);
    // Ordered by name, as the legacy drop-down was.
    expect($this->store->choices()['queries'])->toBe([3 => 'Host MIB - Disks', 1 => 'SNMP - Interface Statistics'])
        ->and(array_keys($this->store->choices()['graphTypes']))->toBe([2, 12, 17]);
});

test('rules are created and edited in the legacy storage formats', function (): void {
    $id = $this->store->save(7, null, new GraphRuleChange('  Disks <b>  ', 3, 17, false), null);
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative(
        'SELECT name, snmp_query_id, graph_type_id, enabled FROM automation_graph_rules WHERE id = ?',
        [$id]
    ))))->toBe(['Disks <b>', '3', '17', ''])
        ->and($this->audit[0]->action)->toBe('automation.graph_rule.create');
    $rule = $this->store->find(1);
    $this->store->save(7, 1, new GraphRuleChange('Traffic', 1, 2, false), $rule?->revision);
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative(
        'SELECT name, snmp_query_id, graph_type_id, enabled FROM automation_graph_rules WHERE id = 1'
    ))))->toBe(['Traffic', '1', '2', '']);
    // Criteria items are edited on the legacy page and stay untouched.
    expect($this->database->fetchOne('SELECT field FROM automation_graph_rule_items WHERE id = 5'))->toBe('ifOperStatus');
});

test('a graph type must belong to an existing data query', function (): void {
    $rule = $this->store->find(1);
    $before = $this->database->fetchAllAssociative('SELECT * FROM automation_graph_rules');
    foreach ([[1, 17, 'graph_type_id'], [1, 99, 'graph_type_id'], [2, 12, 'snmp_query_id'], [3, 12, 'graph_type_id']] as [$query, $type, $field]) {
        foreach ([[1, $rule?->revision], [null, null]] as [$id, $revision]) {
            expect(fn() => $this->store->save(7, $id, new GraphRuleChange('Rule', $query, $type, true), $revision))->toThrow(function (GraphRuleRejected $error) use (&$field): void {
                expect($error->field)->toBe($field);
            }, message: 'A mismatched Data Query and Graph Type were accepted.');
        }
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM automation_graph_rules'))->toEqual($before);
    // Each refusal is audited as a failed attempt.
    expect($this->audit)->toHaveCount(8)
        ->and(array_values(array_unique(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->audit))))->toBe(['failed']);
});

test('stale missing and revoked saves write nothing', function (): void {
    $rule = $this->store->find(1);
    expect($rule)->not->toBeNull();
    $change = new GraphRuleChange('Changed', 1, 12, true);
    $this->database->update('automation_graph_rules', ['enabled' => ''], ['id' => 1]);
    foreach ([$rule->revision, null, ''] as $stale) {
        try {
            $this->store->save(7, 1, $change, $stale);
            $this->fail('A stale graph rule edit was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('changed since');
        }
    }
    expect(fn() => $this->store->save(7, 9, $change, $rule->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Graph rule not found.');
    }, message: 'A missing graph rule was saved.');
    $current = $this->store->find(1);
    $this->revoked = true;
    expect(fn() => $this->store->save(7, 1, $change, $current?->revision))->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked administrator saved a graph rule.');
    expect($this->database->fetchOne('SELECT name FROM automation_graph_rules WHERE id = 1'))->toBe('Traffic 64 bit Server')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_graph_rules'))->toBe(1);
});

test('changes are validated before the store is called', function (): void {
    foreach ([
        ['', 1, 12, 'name'], ['   ', 1, 12, 'name'], ["Two\nlines", 1, 12, 'name'], ["Bad\xff", 1, 12, 'name'], [str_repeat('é', 256), 1, 12, 'name'],
        ['Rule', 0, 12, 'snmp_query_id'], ['Rule', 65536, 12, 'snmp_query_id'], ['Rule', 1, 0, 'graph_type_id'], ['Rule', 1, -1, 'graph_type_id'],
    ] as [$name, $query, $type, $field]) {
        expect(fn() => new GraphRuleChange($name, $query, $type, true))->toThrow(function (GraphRuleRejected $error) use (&$field): void {
            expect($error->field)->toBe($field);
        }, message: 'An invalid graph rule was accepted: ' . json_encode([$name, $query, $type], JSON_INVALID_UTF8_SUBSTITUTE));
    }
    expect(mb_strlen((new GraphRuleChange(str_repeat('é', 255), 1, 12, true))->name))->toBe(255);
});

test('bulk delete removes rules with their criteria and keeps tree rule items', function (): void {
    [$traffic, $disks, $kept] = rules(['Traffic', 'Disks', 'Kept']);
    // A tree rule with the same ID keeps its match items: they are rule_type 3.
    $this->database->insert('automation_match_rule_items', ['rule_id' => $traffic, 'rule_type' => 3, 'sequence' => 1, 'field' => 'h.description', 'pattern' => 'tree']);
    $revisions = revisions([$traffic, $disks]);
    expect(array_keys($this->store->findRules([$disks, 999, $traffic])))->toBe([$traffic, $disks])
        ->and($this->store->findRules([]))->toBe([]);

    $before = count($this->statements->sql);
    $this->store->deleteRules(7, [$traffic, $disks], $revisions);
    $two = count($this->statements->sql) - $before;
    expect(column('SELECT id FROM automation_graph_rules ORDER BY id'))->toBe(['1', (string) $kept])
        ->and(column('SELECT DISTINCT rule_id FROM automation_graph_rule_items ORDER BY rule_id'))->toBe(['1', (string) $kept])
        ->and(column("SELECT DISTINCT rule_id || ':' || rule_type FROM automation_match_rule_items ORDER BY rule_id, rule_type"))->toBe([(string) $traffic . ':3', (string) $kept . ':1']);
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.graph_rule.delete', AuditEvent::SUCCEEDED])
        ->and($this->checkedInTransaction[array_key_last($this->checkedInTransaction)])->toBeTrue();

    // Fifty rules cost the same statements as two: nothing runs per selected row.
    $many = rules(array_map(static fn(int $number): string => 'Rule ' . $number, range(1, 50)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->deleteRules(7, $many, $revisions);
    expect(count($this->statements->sql) - $before)->toBe($two)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_graph_rules'))->toBe(2);
});

test('bulk actions refuse stale missing and malformed selections without writing', function (): void {
    [$traffic, $disks] = rules(['Traffic', 'Disks']);
    $revisions = revisions([$traffic, $disks]);
    $checks = count($this->checkedInTransaction);
    $writes = [
        'delete' => fn(array $ids, array $given) => $this->store->deleteRules(7, $ids, $given),
        'duplicate' => fn(array $ids, array $given) => $this->store->duplicateRules(7, $ids, $given, GraphRule::NAME_FORMAT),
        'enable' => fn(array $ids, array $given) => $this->store->setEnabled(7, $ids, $given, true),
    ];
    $before = state();
    foreach ($writes as $operation => $write) {
        foreach ([
            'empty' => [[], []],
            'unsorted' => [[$disks, $traffic], $revisions],
            'repeated' => [[$traffic, $traffic], [$traffic => $revisions[$traffic]]],
            'zero' => [[0], [0 => 'x']],
            'beyond the column' => [[16777216], [16777216 => 'x']],
            'text id' => [['1'], [1 => 'x']],
            'too many' => [range(1, 101), array_fill(1, 101, 'x')],
            'missing revision' => [[$traffic, $disks], [$traffic => $revisions[$traffic]]],
            'non-text revision' => [[$traffic], [$traffic => 1]],
        ] as $case => [$ids, $given]) {
            expect(fn() => $write($ids, $given))->toThrow(\InvalidArgumentException::class, message: 'Accepted selection: ' . $operation . ' ' . $case);
        }
    }
    // A malformed selection is refused before a transaction or an actor check starts.
    expect($this->checkedInTransaction)->toHaveCount($checks);

    $this->database->update('automation_graph_rules', ['name' => 'Renamed'], ['id' => $disks]);
    $renamed = state();
    foreach ($writes as $operation => $write) {
        foreach ([[[$traffic, $disks], $revisions, 'changed since'], [[$traffic, 999], [$traffic => $revisions[$traffic], 999 => 'x'], 'no longer exist']] as [$ids, $given, $message]) {
            try {
                $write($ids, $given);
                $this->fail('Accepted a selection that should report: ' . $operation . ' ' . $message);
            } catch (\InvalidArgumentException $error) {
                expect($error->getMessage())->toContain($message);
            }
        }
    }
    expect(state())->toBe($renamed)
        ->and($renamed)->not->toBe($before);

    // The criteria go first; when the rule rows cannot be removed, they come back.
    $this->database->executeStatement("CREATE TRIGGER refuse_rule_delete BEFORE DELETE ON automation_graph_rules BEGIN SELECT RAISE(ABORT, 'refused'); END");
    try {
        $this->store->deleteRules(7, [$traffic], [$traffic => $revisions[$traffic]]);
        $this->fail('A failed deletion reported success.');
    } catch (\InvalidArgumentException $error) {
        $this->fail('A database failure was reported as a correctable refusal: ' . $error->getMessage());
    } catch (\Throwable) {
    }
    expect(state())->toBe($renamed)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    $this->revoked = true;
    foreach (['delete' => fn() => $this->store->deleteRules(7, [$traffic], [$traffic => $revisions[$traffic]]),
        'disable' => fn() => $this->store->setEnabled(7, [$traffic], [$traffic => $revisions[$traffic]], false)] as $operation => $write) {
        expect(fn() => $write())->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked actor could ' . $operation . '.');
        expect($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::DENIED);
    }
    expect(state())->toBe($renamed);
});

test('unconfirmed deletion and duplication roll back and are audited', function (): void {
    [$traffic, $disks] = rules(['Traffic', 'Disks']);
    $revisions = revisions([$traffic, $disks]);
    $before = state();

    // A rule row that survives its DELETE leaves the count short of the selection.
    $this->database->executeStatement('CREATE TRIGGER keep_traffic BEFORE DELETE ON automation_graph_rules WHEN OLD.id = ' . $traffic . ' BEGIN SELECT RAISE(IGNORE); END');
    try {
        $this->store->deleteRules(7, [$traffic, $disks], $revisions);
        $this->fail('An unconfirmed deletion was reported as done.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Graph Rule deletion was not confirmed.');
    }
    expect(state())->toBe($before)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    // MySQL answers 0 when an insert generated no ID; that is not a copy.
    $this->database->executeStatement('DROP TRIGGER keep_traffic');
    expect($this->database)->toBeInstanceOf(GraphRuleIdentityLessConnection::class);
    $this->database->identityLess = true;
    expect(fn() => $this->store->duplicateRules(7, [$traffic], [$traffic => $revisions[$traffic]], GraphRule::NAME_FORMAT))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Graph Rule duplication was not confirmed.');
    }, message: 'An unconfirmed duplication was reported as done.');
    expect(state())->toBe($before)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);
});

test('duplicate copies both kinds of criteria and starts disabled', function (): void {
    [$traffic, $empty] = rules(['Traffic', 'Empty']);
    $this->database->executeStatement('DELETE FROM automation_graph_rule_items WHERE rule_id = ?', [$empty]);
    $this->database->executeStatement('DELETE FROM automation_match_rule_items WHERE rule_id = ?', [$empty]);
    // The tree rule of the same ID owns this item; it is not a criterion of the graph rule.
    $this->database->insert('automation_match_rule_items', ['rule_id' => $traffic, 'rule_type' => 3, 'sequence' => 1, 'field' => 'h.description', 'pattern' => 'tree']);
    expect($this->database->fetchOne('SELECT enabled FROM automation_graph_rules WHERE id = ?', [$traffic]))->toBe('on');
    $matches = items('automation_match_rule_items', $traffic, 1);
    $actions = items('automation_graph_rule_items', $traffic);

    $revisions = revisions([$traffic, $empty]);
    $before = count($this->statements->sql);
    $this->store->duplicateRules(7, [$traffic, $empty], $revisions, GraphRule::NAME_FORMAT);
    $two = count($this->statements->sql) - $before;
    $copies = $this->database->fetchAllAssociative('SELECT id, name, snmp_query_id, graph_type_id, enabled FROM automation_graph_rules WHERE id > ? ORDER BY id', [$empty]);
    expect(array_map(static fn(array $row): array => array_map('strval', [$row['name'], $row['snmp_query_id'], $row['graph_type_id'], $row['enabled']]), $copies))->toBe([['Traffic (1)', '1', '12', ''], ['Empty (1)', '1', '12', '']]);
    $copy = (int) $copies[0]['id'];
    expect(items('automation_match_rule_items', $copy, 1))->toBe($matches)
        ->and(items('automation_match_rule_items', $copy, 3))->toBe([])
        ->and(items('automation_graph_rule_items', $copy))->toBe($actions)
        ->and(items('automation_graph_rule_items', (int) $copies[1]['id']))->toBe([]);
    // The originals are untouched.
    expect(items('automation_match_rule_items', $traffic, 1))->toBe($matches)
        ->and($this->database->fetchOne('SELECT enabled FROM automation_graph_rules WHERE id = ?', [$traffic]))->toBe('on');
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.graph_rule.duplicate', AuditEvent::SUCCEEDED]);

    // One insert per copied rule, and nothing else grows with the selection.
    $many = rules(array_map(static fn(int $number): string => 'Rule ' . $number, range(1, 40)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->duplicateRules(7, $many, $revisions, '<rule_name> copy');
    // Lock, one insert per rule and one statement for each kind of criteria.
    expect($two)->toBe(5)
        ->and(count($this->statements->sql) - $before)->toBe(43)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_graph_rules WHERE name LIKE 'Rule % copy'"))->toBe(40)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_match_rule_items i INNER JOIN automation_graph_rules r ON r.id = i.rule_id WHERE r.name LIKE 'Rule % copy'"))->toBe(80)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_graph_rule_items i INNER JOIN automation_graph_rules r ON r.id = i.rule_id WHERE r.name LIKE 'Rule % copy'"))->toBe(40);
});

test('duplicate names follow the legacy format and must fit the column', function (): void {
    expect(GraphRule::copyName('<rule_name> (1)', 'Traffic'))->toBe('Traffic (1)')
        ->and(GraphRule::copyName('<rule_name>/<rule_name>', 'Traffic'))->toBe('Traffic/Traffic');
    // Without the token every copy gets the same name, as on the legacy page; other tokens are literal text.
    expect(GraphRule::copyName('Fixed <name>', 'Traffic'))->toBe('Fixed <name>')
        ->and(GraphRule::copyName('<rule_name> (1)', str_repeat('é', 251)))->toBe(str_repeat('é', 251) . ' (1)');
    foreach ([['<rule_name> (1)', str_repeat('n', 252)], ['', 'Traffic'], ['<rule_name>', ''], [str_repeat('x', 256), 'Traffic'], ["<rule_name>\n", 'Traffic'], ["<rule_name>\0", 'Traffic'], ["\xff<rule_name>", 'Traffic']] as [$format, $name]) {
        expect(fn() => GraphRule::copyName($format, $name))->toThrow(\InvalidArgumentException::class, message: 'Accepted the name format ' . json_encode($format, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    [$short, $long] = rules(['Short', str_repeat('n', 252)]);
    $revisions = revisions([$short, $long]);
    $before = state();
    foreach ([
        'one name too long for the column' => fn() => $this->store->duplicateRules(7, [$short, $long], $revisions, '<rule_name> (1)'),
        'empty format' => fn() => $this->store->duplicateRules(7, [$short], [$short => $revisions[$short]], ''),
        'stale' => fn() => $this->store->duplicateRules(7, [$short], [$short => 'stale'], '<rule_name> (1)'),
    ] as $case => $write) {
        expect(fn() => $write())->toThrow(\InvalidArgumentException::class, message: 'Duplicated with ' . $case);
    }
    // A refusal for one rule leaves no copy of another.
    expect(state())->toBe($before);
});

test('enable and disable write the legacy values in one statement', function (): void {
    [$traffic, $disks] = rules(['Traffic', 'Disks']);
    $this->database->update('automation_graph_rules', ['enabled' => ''], ['id' => $disks]);
    $items = state();

    $revisions = revisions([$traffic, $disks]);
    $before = count($this->statements->sql);
    $this->store->setEnabled(7, [$traffic, $disks], $revisions, true);
    expect(count($this->statements->sql) - $before)->toBe(2)
        ->and(column('SELECT enabled FROM automation_graph_rules WHERE id IN (?, ?) ORDER BY id', [$traffic, $disks]))->toBe(['on', 'on'])
        ->and([$this->audit[array_key_last($this->audit)]->action, $this->audit[array_key_last($this->audit)]->outcome])->toBe(['automation.graph_rule.enable', AuditEvent::SUCCEEDED]);
    // A rule that already had the value is not an error.
    $this->store->setEnabled(7, [$traffic], revisions([$traffic]), true);

    $this->store->setEnabled(7, [$disks], revisions([$disks]), false);
    expect(column('SELECT enabled FROM automation_graph_rules WHERE id IN (?, ?) ORDER BY id', [$traffic, $disks]))->toBe(['on', ''])
        ->and($this->audit[array_key_last($this->audit)]->action)->toBe('automation.graph_rule.disable');
    // Only the enabled column changes; the criteria and the other settings stay.
    expect(array_diff_key(state(), ['automation_graph_rules' => true]))->toBe(array_diff_key($items, ['automation_graph_rules' => true]))
        ->and(column('SELECT name FROM automation_graph_rules WHERE id IN (?, ?) ORDER BY id', [$traffic, $disks]))->toBe(['Traffic', 'Disks']);
});

/**
 * Each rule gets the seeded rule's settings, one Device Selection Criterion,
 * one Graph Creation Criterion and a second criterion after a bracket.
 *
 * @param list<string> $names
 * @return list<int>
 */
function rules(array $names): array
{
    $ids = [];
    foreach ($names as $name) {
        test()->database->insert('automation_graph_rules', ['name' => $name, 'snmp_query_id' => 1, 'graph_type_id' => 12, 'enabled' => 'on']);
        $ids[] = $id = (int) test()->database->lastInsertId();
        test()->database->insert('automation_match_rule_items', ['rule_id' => $id, 'rule_type' => 1, 'sequence' => 1, 'operation' => 0, 'field' => 'h.description', 'operator' => 1, 'pattern' => $name]);
        test()->database->insert('automation_match_rule_items', ['rule_id' => $id, 'rule_type' => 1, 'sequence' => 2, 'operation' => 1, 'field' => 'ht.name', 'operator' => 7, 'pattern' => 'Linux']);
        test()->database->insert('automation_graph_rule_items', ['rule_id' => $id, 'sequence' => 1, 'operation' => 0, 'field' => 'ifOperStatus', 'operator' => 7, 'pattern' => 'Up']);
    }
    return $ids;
}

/**
 * @param list<int> $ids
 * @return array<int, string>
 */
function revisions(array $ids): array
{
    return array_map(static fn(GraphRule $rule): string => $rule->revision, test()->store->findRules($ids));
}

/** @return list<array<string, string>> a rule's criteria without their ID and rule */
function items(string $table, int $rule, ?int $type = null): array
{
    return array_map(
        static fn(array $row): array => array_map(static fn(mixed $value): string => (string) $value, array_diff_key($row, ['id' => true, 'rule_id' => true])),
        test()->database->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE rule_id = ?' . ($type === null ? '' : ' AND rule_type = ' . $type) . ' ORDER BY sequence, id', [$rule]),
    );
}

/**
 * @param list<mixed> $parameters
 * @return list<string>
 */
function column(string $sql, array $parameters = []): array
{
    return array_map(static fn(mixed $value): string => (string) $value, test()->database->fetchFirstColumn($sql, $parameters));
}

/** @return array<string, list<array<string, mixed>>> every row of the three tables */
function state(): array
{
    $state = [];
    foreach (['automation_graph_rules', 'automation_graph_rule_items', 'automation_match_rule_items'] as $table) {
        $state[$table] = test()->database->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
    }
    return $state;
}

/** A connection whose last insert ID can be made to read 0, as MySQL reports an insert that generated none. */
final class GraphRuleIdentityLessConnection extends Connection
{
    public bool $identityLess = false;

    public function lastInsertId(): int|string
    {
        return $this->identityLess ? 0 : parent::lastInsertId();
    }
}
