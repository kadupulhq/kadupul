<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TreeRuleStore;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\Automation\Domain\TreeRuleChange;
use Kadupul\Automation\Domain\TreeRuleRejected;
use Kadupul\Automation\Infrastructure\Persistence\DbalTreeRuleStore;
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
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => TreeRuleIdentityLessConnection::class], (new Configuration())->setMiddlewares([new Middleware($statements)]));
    // The cacti.sql columns, with their defaults, and the rules cacti.sql seeds.
    foreach ([
        "CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', tree_id INT NOT NULL DEFAULT 0,
                tree_item_id INT NOT NULL DEFAULT 0, leaf_type INT NOT NULL DEFAULT 0, host_grouping_type INT NOT NULL DEFAULT 0, enabled TEXT DEFAULT '')",
        "INSERT INTO automation_tree_rules VALUES (1, 'New Device', 1, 0, 3, 1, 'on'), (2, 'New Graph', 1, 0, 2, 1, '')",
        "CREATE TABLE automation_tree_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0,
                field TEXT NOT NULL DEFAULT '', sort_type INT NOT NULL DEFAULT 0, propagate_changes TEXT DEFAULT '', search_pattern TEXT NOT NULL DEFAULT '',
                replace_pattern TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY AUTOINCREMENT, rule_id INT NOT NULL DEFAULT 0, rule_type INT NOT NULL DEFAULT 0,
                sequence INT NOT NULL DEFAULT 0, operation INT NOT NULL DEFAULT 0, field TEXT NOT NULL DEFAULT '', operator INT NOT NULL DEFAULT 0, pattern TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INT, parent INT, position INT, title TEXT, local_graph_id INT DEFAULT 0, host_id INT DEFAULT 0, site_id INT DEFAULT 0)',
        "INSERT INTO graph_tree VALUES (1, 'Default Tree'), (2, 'Network <b>')",
        // Tree 2: Core > Routers, Edge; a device, a graph, a site and an empty-title row are not headers.
        "INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title, local_graph_id, host_id, site_id) VALUES
                (10, 2, 0, 2, 'Edge', 0, 0, 0), (11, 2, 0, 1, 'Core', 0, 0, 0), (12, 2, 11, 1, 'Routers', 0, 0, 0), (13, 2, 11, 2, '', 0, 5, 0), (14, 2, 12, 1, '', 9, 0, 0),
                (16, 2, 11, 3, 'Site Row', 0, 0, 4), (17, 2, 11, 4, '', 0, 0, 0),
                (20, 1, 0, 1, 'Servers', 0, 0, 0)",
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
    $this->store = new DbalTreeRuleStore($this->database, $access, $audit, $configuration);
});

test('the seeded rules load and save unchanged', function (): void {
    foreach ([1, 2] as $id) {
        $rule = $this->store->find($id);
        expect($rule)->not->toBeNull();
        $before = $this->database->fetchAllAssociative('SELECT * FROM automation_tree_rules');
        expect($this->store->save(7, $id, new TreeRuleChange($rule->name, $rule->treeId, $rule->treeItemId, $rule->leafType, $rule->hostGroupingType, $rule->enabled), $rule->revision))->toBe($id)
            ->and($this->database->fetchAllAssociative('SELECT * FROM automation_tree_rules'))->toEqual($before);
    }
    $device = $this->store->find(1);
    expect([$device?->name, $device?->treeId, $device?->treeItemId, $device?->leafType, $device?->hostGroupingType, $device?->enabled])->toBe(['New Device', 1, 0, 3, 1, true])
        ->and($this->store->find(3))->toBeNull()
        ->and(array_map(static fn(AuditEvent $event): string => $event->action, $this->audit))->toBe(['automation.tree_rule.edit', 'automation.tree_rule.edit'])
        ->and($this->checkedInTransaction)->toBe([true, true]);
});

test('choices list each trees headers in tree order', function (): void {
    $choices = $this->store->choices();
    expect($choices['trees'])->toBe([1 => 'Default Tree', 2 => 'Network <b>'])
        ->and($choices['headers'])->toBe([
            20 => ['tree' => 1, 'title' => 'Servers', 'depth' => 1],
            11 => ['tree' => 2, 'title' => 'Core', 'depth' => 1],
            12 => ['tree' => 2, 'title' => 'Routers', 'depth' => 2],
            10 => ['tree' => 2, 'title' => 'Edge', 'depth' => 1],
        ]);
    // A parent cycle in damaged data neither loops nor duplicates a header.
    $this->database->executeStatement('UPDATE graph_tree_items SET parent = 12 WHERE id = 11');
    $this->database->executeStatement("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title) VALUES (15, 2, 15, 1, 'Self')");
    expect(array_keys($this->store->choices()['headers']))->toBe([20, 10]);
});

test('rules are created and placed under a header of their tree', function (): void {
    $id = $this->store->save(7, null, new TreeRuleChange('  Routers <b>  ', 2, 12, 2, 2, false), null);
    expect(array_map('strval', array_values((array) $this->database->fetchAssociative(
        'SELECT name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled FROM automation_tree_rules WHERE id = ?',
        [$id]
    ))))->toBe(['Routers <b>', '2', '12', '2', '2', ''])
        ->and($this->audit[0]->action)->toBe('automation.tree_rule.create');
    $before = $this->database->fetchAllAssociative('SELECT * FROM automation_tree_rules');
    $rule = $this->store->find(1);
    // Another tree's header, a device item, a graph item, a site item, an empty-title row, a missing item and a missing tree are refused.
    foreach ([[1, 12, 'tree_item_id'], [2, 13, 'tree_item_id'], [2, 14, 'tree_item_id'], [2, 16, 'tree_item_id'], [2, 17, 'tree_item_id'], [2, 99, 'tree_item_id'], [3, 0, 'tree_id']] as [$tree, $item, $field]) {
        foreach ([[1, $rule?->revision], [null, null]] as [$target, $revision]) {
            expect(fn() => $this->store->save(7, $target, new TreeRuleChange('Rule', $tree, $item, 3, 1, true), $revision))->toThrow(function (TreeRuleRejected $error) use (&$field): void {
                expect($error->field)->toBe($field);
            }, message: 'A misplaced tree rule was accepted.');
        }
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM automation_tree_rules'))->toEqual($before);
});

test('a change to device leaves removes only this rules graph criteria when confirmed', function (): void {
    $this->database->executeStatement("INSERT INTO automation_tree_rule_items (id, rule_id, field) VALUES (1, 2, 'gtg.title_cache'), (2, 2, 'gt.name'), (3, 2, 'h.description'), (4, 1, 'gt.name')");
    // Match item 8 belongs to graph rule 2, which shares the ID; legacy removed it too.
    $this->database->executeStatement("INSERT INTO automation_match_rule_items (id, rule_id, rule_type, field) VALUES (5, 2, 3, 'gt.name'), (6, 2, 3, 'h.hostname'), (7, 1, 3, 'gtg.title'), (8, 2, 1, 'gt.name')");
    $rule = $this->store->find(2);
    expect($rule)->not->toBeNull();
    expect(fn() => $this->store->save(7, 2, new TreeRuleChange('New Graph', 1, 0, 3, 1, false), $rule->revision))->toThrow(function (TreeRuleRejected $error): void {
        expect([$error->field, $error->parameters])->toBe(['remove_graph_criteria', ['%count%' => '3']]);
    }, message: 'Criteria were removed without confirmation.');
    expect((int) $this->database->fetchOne('SELECT leaf_type FROM automation_tree_rules WHERE id = 2'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_tree_rule_items') + (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_match_rule_items'))->toBe(8);

    $this->store->save(7, 2, new TreeRuleChange('New Graph', 1, 0, 3, 1, false, true), $rule->revision);
    expect((int) $this->database->fetchOne('SELECT leaf_type FROM automation_tree_rules WHERE id = 2'))->toBe(3)
        ->and(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_tree_rule_items ORDER BY id')))->toBe([3, 4])
        ->and(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_match_rule_items ORDER BY id')))->toBe([6, 7, 8]);

    // Rule 1 already has Device leaves, so saving it neither asks nor removes anything.
    $device = $this->store->find(1);
    $this->store->save(7, 1, new TreeRuleChange('New Device', 1, 0, 3, 1, true), $device?->revision);
    expect(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_tree_rule_items ORDER BY id')))->toBe([3, 4]);
});

test('stale missing and revoked saves write nothing', function (): void {
    $rule = $this->store->find(1);
    expect($rule)->not->toBeNull();
    $change = new TreeRuleChange('Changed', 1, 0, 3, 1, true);
    $this->database->update('automation_tree_rules', ['host_grouping_type' => 2], ['id' => 1]);
    foreach ([$rule->revision, null, ''] as $stale) {
        try {
            $this->store->save(7, 1, $change, $stale);
            $this->fail('A stale tree rule edit was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('changed since');
        }
    }
    expect(fn() => $this->store->save(7, 9, $change, $rule->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Tree rule not found.');
    }, message: 'A missing tree rule was saved.');
    $current = $this->store->find(1);
    $this->revoked = true;
    expect(fn() => $this->store->save(7, 1, $change, $current?->revision))->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked administrator saved a tree rule.');
    expect($this->database->fetchOne('SELECT name FROM automation_tree_rules WHERE id = 1'))->toBe('New Device')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_tree_rules'))->toBe(2)
        ->and(array_values(array_unique(array_map(static fn(AuditEvent $event): string => $event->outcome, array_slice($this->audit, 0, 4)))))->toBe(['failed']);
});

test('changes are validated before the store is called', function (): void {
    foreach ([
        ['', 1, 0, 3, 1, 'name'], ["Two\nlines", 1, 0, 3, 1, 'name'], ["Bad\xff", 1, 0, 3, 1, 'name'], [str_repeat('é', 256), 1, 0, 3, 1, 'name'],
        ['Rule', 0, 0, 3, 1, 'tree_id'], ['Rule', 65536, 0, 3, 1, 'tree_id'], ['Rule', 1, -1, 3, 1, 'tree_item_id'],
        ['Rule', 1, 0, 1, 1, 'leaf_type'], ['Rule', 1, 0, 0, 1, 'leaf_type'], ['Rule', 1, 0, 3, 0, 'host_grouping_type'], ['Rule', 1, 0, 3, 3, 'host_grouping_type'],
    ] as [$name, $tree, $item, $leaf, $grouping, $field]) {
        expect(fn() => new TreeRuleChange($name, $tree, $item, $leaf, $grouping, true))->toThrow(function (TreeRuleRejected $error) use (&$field): void {
            expect($error->field)->toBe($field);
        }, message: 'An invalid tree rule was accepted: ' . json_encode([$name, $tree, $item, $leaf, $grouping], JSON_INVALID_UTF8_SUBSTITUTE));
    }
    expect((new TreeRuleChange('Bigint Branch', 1, 5000000000, 3, 1, true))->treeItemId)->toBe(5000000000)
        ->and(mb_strlen((new TreeRuleChange(str_repeat('é', 255), 1, 0, 2, 2, false))->name))->toBe(255);
});

test('bulk delete removes rules with their criteria and keeps graph rule items', function (): void {
    [$devices, $graphs, $kept] = rules(['Devices', 'Graphs', 'Kept']);
    // #1533: a graph rule with the same ID keeps its Device Selection Criteria; they are rule_type 1.
    $this->database->insert('automation_match_rule_items', ['rule_id' => $devices, 'rule_type' => 1, 'sequence' => 1, 'field' => 'h.description', 'pattern' => 'graph']);
    $this->database->insert('automation_match_rule_items', ['rule_id' => $graphs, 'rule_type' => 1, 'sequence' => 1, 'field' => 'ht.name', 'pattern' => 'Linux']);
    $revisions = revisions([$devices, $graphs]);
    expect(array_keys($this->store->findRules([$graphs, 999, $devices])))->toBe([$devices, $graphs])
        ->and($this->store->findRules([]))->toBe([]);

    $before = count($this->statements->sql);
    $this->store->deleteRules(7, [$devices, $graphs], $revisions);
    $two = count($this->statements->sql) - $before;
    expect(column('SELECT id FROM automation_tree_rules ORDER BY id'))->toBe(['1', '2', (string) $kept])
        ->and(column('SELECT DISTINCT rule_id FROM automation_tree_rule_items ORDER BY rule_id'))->toBe([(string) $kept])
        ->and(column("SELECT DISTINCT rule_id || ':' || rule_type FROM automation_match_rule_items ORDER BY rule_id, rule_type"))->toBe([$devices . ':1', $graphs . ':1', $kept . ':3'])
        ->and(array_map(
            static fn(array $row): array => [(string) $row['field'], (string) $row['pattern']],
            $this->database->fetchAllAssociative('SELECT field, pattern FROM automation_match_rule_items WHERE rule_type = 1 ORDER BY rule_id')
        ))->toBe([['h.description', 'graph'], ['ht.name', 'Linux']]);
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.tree_rule.delete', AuditEvent::SUCCEEDED])
        ->and($this->checkedInTransaction[array_key_last($this->checkedInTransaction)])->toBeTrue();

    // Fifty rules cost the same statements as two: nothing runs per selected row.
    $many = rules(array_map(static fn(int $number): string => 'Rule ' . $number, range(1, 50)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->deleteRules(7, $many, $revisions);
    expect(count($this->statements->sql) - $before)->toBe($two)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_tree_rules'))->toBe(3);
});

test('bulk actions refuse stale missing and malformed selections without writing', function (): void {
    [$devices, $graphs] = rules(['Devices', 'Graphs']);
    $revisions = revisions([$devices, $graphs]);
    $checks = count($this->checkedInTransaction);
    $writes = [
        'delete' => fn(array $ids, array $given) => $this->store->deleteRules(7, $ids, $given),
        'duplicate' => fn(array $ids, array $given) => $this->store->duplicateRules(7, $ids, $given, TreeRule::NAME_FORMAT),
        'enable' => fn(array $ids, array $given) => $this->store->setEnabled(7, $ids, $given, true),
    ];
    $before = state();
    foreach ($writes as $operation => $write) {
        foreach ([
            'empty' => [[], []],
            'unsorted' => [[$graphs, $devices], $revisions],
            'repeated' => [[$devices, $devices], [$devices => $revisions[$devices]]],
            'zero' => [[0], [0 => 'x']],
            'beyond the column' => [[16777216], [16777216 => 'x']],
            'text id' => [['1'], [1 => 'x']],
            'too many' => [range(1, 101), array_fill(1, 101, 'x')],
            'missing revision' => [[$devices, $graphs], [$devices => $revisions[$devices]]],
            'non-text revision' => [[$devices], [$devices => 1]],
        ] as $case => [$ids, $given]) {
            expect(fn() => $write($ids, $given))->toThrow(\InvalidArgumentException::class, message: 'Accepted selection: ' . $operation . ' ' . $case);
        }
    }
    // A malformed selection is refused before a transaction or an actor check starts.
    expect($this->checkedInTransaction)->toHaveCount($checks);

    $this->database->update('automation_tree_rules', ['tree_item_id' => 20], ['id' => $graphs]);
    $moved = state();
    foreach ($writes as $operation => $write) {
        foreach ([[[$devices, $graphs], $revisions, 'changed since'], [[$devices, 999], [$devices => $revisions[$devices], 999 => 'x'], 'no longer exist']] as [$ids, $given, $message]) {
            try {
                $write($ids, $given);
                $this->fail('Accepted a selection that should report: ' . $operation . ' ' . $message);
            } catch (\InvalidArgumentException $error) {
                expect($error->getMessage())->toContain($message);
            }
        }
    }
    expect(state())->toBe($moved)
        ->and($moved)->not->toBe($before);

    // The criteria go first; when the rule rows cannot be removed, they come back.
    $this->database->executeStatement("CREATE TRIGGER refuse_rule_delete BEFORE DELETE ON automation_tree_rules BEGIN SELECT RAISE(ABORT, 'refused'); END");
    try {
        $this->store->deleteRules(7, [$devices], [$devices => $revisions[$devices]]);
        $this->fail('A failed deletion reported success.');
    } catch (\InvalidArgumentException $error) {
        $this->fail('A database failure was reported as a correctable refusal: ' . $error->getMessage());
    } catch (\Throwable) {
    }
    expect(state())->toBe($moved)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    $this->revoked = true;
    foreach (['delete' => fn() => $this->store->deleteRules(7, [$devices], [$devices => $revisions[$devices]]),
        'disable' => fn() => $this->store->setEnabled(7, [$devices], [$devices => $revisions[$devices]], false)] as $operation => $write) {
        expect(fn() => $write())->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked actor could ' . $operation . '.');
        expect($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::DENIED);
    }
    expect(state())->toBe($moved);
});

test('unconfirmed deletion and duplication roll back and are audited', function (): void {
    [$devices, $graphs] = rules(['Devices', 'Graphs']);
    $revisions = revisions([$devices, $graphs]);
    $before = state();

    // A rule row that survives its DELETE leaves the count short of the selection.
    $this->database->executeStatement('CREATE TRIGGER keep_devices BEFORE DELETE ON automation_tree_rules WHEN OLD.id = ' . $devices . ' BEGIN SELECT RAISE(IGNORE); END');
    try {
        $this->store->deleteRules(7, [$devices, $graphs], $revisions);
        $this->fail('An unconfirmed deletion was reported as done.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Tree Rule deletion was not confirmed.');
    }
    expect(state())->toBe($before)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);

    // MySQL answers 0 when an insert generated no ID; that is not a copy.
    $this->database->executeStatement('DROP TRIGGER keep_devices');
    expect($this->database)->toBeInstanceOf(TreeRuleIdentityLessConnection::class);
    $this->database->identityLess = true;
    expect(fn() => $this->store->duplicateRules(7, [$devices], [$devices => $revisions[$devices]], TreeRule::NAME_FORMAT))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Tree Rule duplication was not confirmed.');
    }, message: 'An unconfirmed duplication was reported as done.');
    expect(state())->toBe($before)
        ->and($this->audit[array_key_last($this->audit)]->outcome)->toBe(AuditEvent::FAILED);
});

test('duplicate copies both kinds of criteria and starts disabled', function (): void {
    [$devices, $empty] = rules(['Devices', 'Empty']);
    $this->database->executeStatement('DELETE FROM automation_tree_rule_items WHERE rule_id = ?', [$empty]);
    $this->database->executeStatement('DELETE FROM automation_match_rule_items WHERE rule_id = ?', [$empty]);
    // The graph rule of the same ID owns this item; it is not a criterion of the tree rule.
    $this->database->insert('automation_match_rule_items', ['rule_id' => $devices, 'rule_type' => 1, 'sequence' => 1, 'field' => 'h.description', 'pattern' => 'graph']);
    expect($this->database->fetchOne('SELECT enabled FROM automation_tree_rules WHERE id = ?', [$devices]))->toBe('on');
    $matches = items('automation_match_rule_items', $devices, 3);
    $actions = items('automation_tree_rule_items', $devices);

    $revisions = revisions([$devices, $empty]);
    $before = count($this->statements->sql);
    $this->store->duplicateRules(7, [$devices, $empty], $revisions, TreeRule::NAME_FORMAT);
    $two = count($this->statements->sql) - $before;
    $copies = $this->database->fetchAllAssociative('SELECT id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled FROM automation_tree_rules WHERE id > ? ORDER BY id', [$empty]);
    expect(array_map(
        static fn(array $row): array => array_map('strval', [$row['name'], $row['tree_id'], $row['tree_item_id'], $row['leaf_type'], $row['host_grouping_type'], $row['enabled']]),
        $copies
    ))->toBe([['Devices (1)', '2', '12', '3', '2', ''], ['Empty (1)', '2', '12', '3', '2', '']]);
    $copy = (int) $copies[0]['id'];
    expect(items('automation_match_rule_items', $copy, 3))->toBe($matches)
        ->and(items('automation_match_rule_items', $copy, 1))->toBe([])
        ->and(items('automation_tree_rule_items', $copy))->toBe($actions)
        ->and(items('automation_tree_rule_items', (int) $copies[1]['id']))->toBe([]);
    // The originals are untouched.
    expect(items('automation_match_rule_items', $devices, 3))->toBe($matches)
        ->and($this->database->fetchOne('SELECT enabled FROM automation_tree_rules WHERE id = ?', [$devices]))->toBe('on');
    $event = $this->audit[array_key_last($this->audit)];
    expect([$event->action, $event->outcome])->toBe(['automation.tree_rule.duplicate', AuditEvent::SUCCEEDED]);

    // One insert per copied rule, and nothing else grows with the selection.
    $many = rules(array_map(static fn(int $number): string => 'Rule ' . $number, range(1, 40)));
    $revisions = revisions($many);
    $before = count($this->statements->sql);
    $this->store->duplicateRules(7, $many, $revisions, '<rule_name> copy');
    // Lock, one insert per rule and one statement for each kind of criteria.
    expect($two)->toBe(5)
        ->and(count($this->statements->sql) - $before)->toBe(43)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_tree_rules WHERE name LIKE 'Rule % copy'"))->toBe(40)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_match_rule_items i INNER JOIN automation_tree_rules r ON r.id = i.rule_id WHERE r.name LIKE 'Rule % copy'"))->toBe(80)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM automation_tree_rule_items i INNER JOIN automation_tree_rules r ON r.id = i.rule_id WHERE r.name LIKE 'Rule % copy'"))->toBe(80);
});

test('duplicate names follow the legacy format and must fit the column', function (): void {
    expect(TreeRule::copyName('<rule_name> (1)', 'Devices'))->toBe('Devices (1)')
        ->and(TreeRule::copyName('<rule_name>/<rule_name>', 'Devices'))->toBe('Devices/Devices');
    // Without the token every copy gets the same name, as on the legacy page; other tokens are literal text.
    expect(TreeRule::copyName('Fixed <name>', 'Devices'))->toBe('Fixed <name>')
        ->and(TreeRule::copyName('<rule_name> (1)', str_repeat('é', 251)))->toBe(str_repeat('é', 251) . ' (1)');
    foreach ([['<rule_name> (1)', str_repeat('n', 252)], ['', 'Devices'], ['<rule_name>', ''], [str_repeat('x', 256), 'Devices'], ["<rule_name>\n", 'Devices'], ["<rule_name>\0", 'Devices'], ["\xff<rule_name>", 'Devices']] as [$format, $name]) {
        expect(fn() => TreeRule::copyName($format, $name))->toThrow(\InvalidArgumentException::class, message: 'Accepted the name format ' . json_encode($format, JSON_INVALID_UTF8_SUBSTITUTE));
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
    [$devices, $graphs] = rules(['Devices', 'Graphs']);
    $this->database->update('automation_tree_rules', ['enabled' => ''], ['id' => $graphs]);
    $items = state();

    $revisions = revisions([$devices, $graphs]);
    $before = count($this->statements->sql);
    $this->store->setEnabled(7, [$devices, $graphs], $revisions, true);
    expect(count($this->statements->sql) - $before)->toBe(2)
        ->and(column('SELECT enabled FROM automation_tree_rules WHERE id IN (?, ?) ORDER BY id', [$devices, $graphs]))->toBe(['on', 'on'])
        ->and([$this->audit[array_key_last($this->audit)]->action, $this->audit[array_key_last($this->audit)]->outcome])->toBe(['automation.tree_rule.enable', AuditEvent::SUCCEEDED]);
    // A rule that already had the value is not an error.
    $this->store->setEnabled(7, [$devices], revisions([$devices]), true);

    $this->store->setEnabled(7, [$graphs], revisions([$graphs]), false);
    expect(column('SELECT enabled FROM automation_tree_rules WHERE id IN (?, ?) ORDER BY id', [$devices, $graphs]))->toBe(['on', ''])
        ->and($this->audit[array_key_last($this->audit)]->action)->toBe('automation.tree_rule.disable');
    // Only the enabled column changes; the criteria and the other settings stay.
    expect(array_diff_key(state(), ['automation_tree_rules' => true]))->toBe(array_diff_key($items, ['automation_tree_rules' => true]))
        ->and(column('SELECT name FROM automation_tree_rules WHERE id IN (?, ?) ORDER BY id', [$devices, $graphs]))->toBe(['Devices', 'Graphs']);
});

/**
 * Each rule is a Device rule under Routers of tree 2 with two Object
 * Selection Criteria and two Tree Creation Criteria.
 *
 * @param list<string> $names
 * @return list<int>
 */
function rules(array $names): array
{
    $ids = [];
    foreach ($names as $name) {
        test()->database->insert('automation_tree_rules', ['name' => $name, 'tree_id' => 2, 'tree_item_id' => 12, 'leaf_type' => 3, 'host_grouping_type' => 2, 'enabled' => 'on']);
        $ids[] = $id = (int) test()->database->lastInsertId();
        test()->database->insert('automation_match_rule_items', ['rule_id' => $id, 'rule_type' => 3, 'sequence' => 1, 'operation' => 0, 'field' => 'h.description', 'operator' => 1, 'pattern' => $name]);
        test()->database->insert('automation_match_rule_items', ['rule_id' => $id, 'rule_type' => 3, 'sequence' => 2, 'operation' => 1, 'field' => 'ht.name', 'operator' => 7, 'pattern' => 'Linux']);
        test()->database->insert('automation_tree_rule_items', ['rule_id' => $id, 'sequence' => 1, 'field' => 'ht.name', 'sort_type' => 1, 'propagate_changes' => '',
            'search_pattern' => '^(.*)\s*Linux\s*(.*)$', 'replace_pattern' => '${1}\n${2}']);
        test()->database->insert('automation_tree_rule_items', ['rule_id' => $id, 'sequence' => 2, 'field' => '0', 'sort_type' => 2, 'propagate_changes' => 'on',
            'search_pattern' => $name, 'replace_pattern' => '']);
    }
    return $ids;
}

/**
 * @param list<int> $ids
 * @return array<int, string>
 */
function revisions(array $ids): array
{
    return array_map(static fn(TreeRule $rule): string => $rule->revision, test()->store->findRules($ids));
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
    foreach (['automation_tree_rules', 'automation_tree_rule_items', 'automation_match_rule_items'] as $table) {
        $state[$table] = test()->database->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
    }
    return $state;
}

/** A connection whose last insert ID can be made to read 0, as MySQL reports an insert that generated none. */
final class TreeRuleIdentityLessConnection extends Connection
{
    public bool $identityLess = false;

    public function lastInsertId(): int|string
    {
        return $this->identityLess ? 0 : parent::lastInsertId();
    }
}
