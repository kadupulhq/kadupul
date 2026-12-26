<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AutomationTemplateStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\AutomationTemplateFilters;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationTemplatePreferences;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationTemplateStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalJsonFilterPreferences;

beforeEach(function (): void {
    $this->revoked = false;
    $this->checkedInTransaction = [];
    $this->audit = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        "CREATE TABLE automation_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, host_template INT NOT NULL DEFAULT 0, availability_method INT DEFAULT 2,
                sysDescr TEXT DEFAULT '', sysName TEXT DEFAULT '', sysOid TEXT DEFAULT '', sequence INT DEFAULT 0)",
        'CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        "INSERT INTO host_template VALUES (3, 'Linux <b>'), (4, 'Switch'), (5, 'Switch')",
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        $this->checkedInTransaction[] = $this->database->isTransactionActive();
        if ($this->revoked) {
            throw new AutomationTemplateAccessDenied();
        }
    });
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->audit[] = $event;
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new DbalAutomationTemplateStore($this->database, $access, $audit, $configuration);
});

test('create keeps the legacy storage and edits refuse stale forms', function (): void {
    $id = $this->store->save(7, null, 3, 0, '<b>Linux</b> & "x"', 'core-*', '1.3.6.1.4.1.8072', null);
    $row = $this->database->fetchAssociative('SELECT * FROM automation_templates WHERE id = ?', [$id]);
    // Only the description is HTML-encoded, as the legacy form stored it; it is the text discovery matches.
    expect(array_map('strval', [$row['host_template'], $row['availability_method'], $row['sysDescr'], $row['sysName'], $row['sysOid'], $row['sequence']]))->toBe(['3', '0', '&lt;b&gt;Linux&lt;/b&gt; &amp; &quot;x&quot;', 'core-*', '1.3.6.1.4.1.8072', '0']);
    $template = $this->store->find($id);
    expect($template->deviceTemplate)->toBe('Linux <b>');

    // The form shows the stored text; saving it unchanged must not encode it again.
    $this->store->save(7, $id, 4, 2, $template->sysDescr, 'edge', '', $template->revision);
    expect($this->database->fetchOne('SELECT sysDescr FROM automation_templates'))->toBe('&lt;b&gt;Linux&lt;/b&gt; &amp; &quot;x&quot;');
    foreach ([$template->revision, null, ''] as $stale) {
        try {
            $this->store->save(7, $id, 3, 2, 'stale', '', '', $stale);
            $this->fail('A stale automation template edit was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('changed since');
        }
    }
    expect(array_map('strval', array_values($this->database->fetchAssociative('SELECT host_template, sysName FROM automation_templates'))))->toBe(['4', 'edge']);
    expect(fn() => $this->store->save(7, 99, 3, 2, '', '', '', $template->revision))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Automation template not found.');
    }, message: 'A missing automation template was edited.');
    expect(array_slice($this->checkedInTransaction, 0, 2))->toBe([true, true])
        ->and([$this->audit[0]->action, $this->audit[0]->outcome])->toBe(['automation.template.create', AuditEvent::SUCCEEDED])
        ->and($this->audit[1]->action)->toBe('automation.template.edit');
});

test('invalid input is refused before any write', function (): void {
    foreach ([
        'unknown device template' => [999, 2, '', '', ''],
        'device template zero' => [0, 2, '', '', ''],
        'availability method' => [3, 7, '', '', ''],
        'negative availability method' => [3, -1, '', '', ''],
        'description over 255 once encoded' => [3, 2, str_repeat('&', 52), '', ''],
        'description over 255' => [3, 2, str_repeat('d', 256), '', ''],
        'name over 255' => [3, 2, '', str_repeat('n', 256), ''],
        'OID over 60' => [3, 2, '', '', str_repeat('1', 61)],
        'description with a newline' => [3, 2, "Linux\nx", '', ''],
        'name with NUL' => [3, 2, '', "core\0", ''],
        'invalid UTF-8' => [3, 2, "\xff", '', ''],
    ] as $case => [$hostTemplate, $availability, $sysDescr, $sysName, $sysOid]) {
        expect(fn() => $this->store->save(7, null, $hostTemplate, $availability, $sysDescr, $sysName, $sysOid, null))->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . $case);
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_templates'))->toBe(0);
    // Boundary values are accepted: 51 ampersands encode to exactly 255 characters.
    $this->store->save(7, null, 3, 6, str_repeat('&', 51), str_repeat('n', 255), str_repeat('1', 60), null);
    expect(mb_strlen((string) $this->database->fetchOne('SELECT sysDescr FROM automation_templates')))->toBe(255);
});

test('moves swap neighbours renumber densely and refuse boundaries and stale orders', function (): void {
    // Legacy left new templates at sequence 0, so ties and gaps exist in real tables.
    foreach ([[10, 7], [11, 0], [12, 0], [13, 3]] as [$id, $sequence]) {
        $this->database->insert('automation_templates', ['id' => $id, 'host_template' => 3, 'sequence' => $sequence]);
    }
    $page = $this->store->list(AutomationTemplateFilters::fromQuery([], 25));
    expect(array_map(static fn($template): int => $template->id, $page->templates))->toBe([11, 12, 13, 10])
        ->and([$page->first, $page->last])->toBe([11, 10]);

    $this->store->move(7, 12, 1, $page->order);
    expect(sequences())->toBe([[11, 1], [13, 2], [12, 3], [10, 4]]);
    try {
        $this->store->move(7, 13, -1, $page->order);
        $this->fail('A move against a stale order was accepted.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('changed since');
    }
    $order = $this->store->list(AutomationTemplateFilters::fromQuery([], 25))->order;
    foreach ([[11, -1], [10, 1], [99, 1], [13, 2], [13, 0]] as [$id, $offset]) {
        expect(fn() => $this->store->move(7, $id, $offset, $order))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Invalid automation template order.');
        }, message: "Moved $id by $offset.");
    }
    $this->store->move(7, 10, -1, $order);
    expect(sequences())->toBe([[11, 1], [13, 2], [10, 3], [12, 4]]);
    $this->store->move(7, 13, -1, $this->store->list(AutomationTemplateFilters::fromQuery([], 25))->order);
    expect(sequences())->toBe([[13, 1], [11, 2], [10, 3], [12, 4]])
        ->and(end($this->audit)->action)->toBe('automation.template.move');
});

test('delete checks every revision and refuses missing templates', function (): void {
    $first = $this->store->save(7, null, 3, 2, 'one', '', '', null);
    $second = $this->store->save(7, null, 4, 2, 'two', '', '', null);
    $third = $this->store->save(7, null, 5, 2, 'three', '', '', null);
    $listed = $this->store->findMany([$first, $second, $third, 99]);
    expect(array_keys($listed))->toBe([$first, $second, $third]);
    $revisions = array_map(static fn($template): string => $template->revision, $listed);

    $this->revoked = true;
    expect(fn() => $this->store->delete(7, [$first], [$first => $revisions[$first]]))->toThrow(AutomationTemplateAccessDenied::class, message: 'A revoked actor deleted a template.');
    $this->revoked = false;
    foreach ([
        [[$first, $second], [$first => $revisions[$first], $second => 'stale'], 'changed since'],
        [[$first, 99], [$first => $revisions[$first], 99 => $revisions[$first]], 'not found'],
        [[$first], [], 'changed since'],
    ] as [$ids, $expected, $message]) {
        expect(fn() => $this->store->delete(7, $ids, $expected))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
            expect($error->getMessage())->toContain($message);
        }, message: 'Deleted ' . json_encode($ids));
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_templates'))->toBe(3);
    foreach ([[], [$first, $first], [$second, $first], [0], range(1, 101)] as $invalid) {
        expect(fn() => $this->store->delete(7, $invalid, array_fill_keys($invalid, 'x')))->toThrow(\InvalidArgumentException::class, message: 'An invalid selection was accepted.');
    }

    $this->checkedInTransaction = [];
    $this->store->delete(7, [$first, $third], [$first => $revisions[$first], $third => $revisions[$third]]);
    expect($this->checkedInTransaction)->toBe([true])
        ->and(array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM automation_templates')))->toBe([$second])
        ->and([end($this->audit)->action, end($this->audit)->outcome])->toBe(['automation.template.delete', AuditEvent::SUCCEEDED]);
});

test('list searches name and matches with literal wildcards', function (): void {
    $this->store->save(7, null, 3, 2, 'Linux 5%', '', '', null);
    $this->store->save(7, null, 4, 3, 'Cisco IOS', 'core_1', '', null);
    $this->store->save(7, null, 5, 0, '', '', '1.3.6.1.4.1.9', null);
    $this->database->insert('automation_templates', ['host_template' => 42, 'sysDescr' => 'orphan', 'sequence' => 9]);

    $names = fn(array $query): array => array_map(static fn($template): ?string => $template->deviceTemplate, $this->store->list(AutomationTemplateFilters::fromQuery($query, 25))->templates);
    expect($names([]))->toBe(['Linux <b>', 'Switch', 'Switch', null])
        ->and($names(['filter' => 'linux']))->toBe(['Linux <b>'])
        ->and($names(['filter' => '%']))->toBe(['Linux <b>'])
        ->and($names(['filter' => 'core_']))->toBe(['Switch'])
        ->and($names(['filter' => 'e%1']))->toBe([])
        ->and($names(['filter' => '.4.1.9']))->toBe(['Switch'])
        ->and($names(['filter' => 'switch']))->toBe(['Switch', 'Switch']);
    $paged = $this->store->list(AutomationTemplateFilters::fromQuery(['rows' => '1', 'page' => '2'], 25));
    expect($paged->total)->toBe(4)
        ->and($paged->templates[0]->sysDescr)->toBe('Cisco IOS')
        ->and($paged->hasPrevious() && $paged->hasNext())->toBeTrue()
        ->and(array_keys($this->store->deviceTemplates()))->toBe([3, 4, 5]);
});

test('defaults come from settings within range', function (): void {
    expect([$this->store->defaultRows(), $this->store->defaultAvailability()])->toBe([25, 2]);
    $this->database->executeStatement("INSERT INTO settings VALUES ('num_rows_table', '50'), ('availability_method', '3')");
    expect([$this->store->defaultRows(), $this->store->defaultAvailability()])->toBe([50, 3]);
    $this->database->executeStatement("UPDATE settings SET value = '9'");
    expect($this->store->defaultAvailability())->toBe(2);
});

test('regex check refuses only patterns the database cannot compile', function (): void {
    $issued = [];
    $database = $this->createMock(Connection::class);
    $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
    $database->method('fetchOne')->willReturnCallback(function (string $sql, array $params) use (&$issued): mixed {
        $issued[] = [$sql, $params];
        throw match ($params[0]) {
            '(' => driverError(1139),
            '[z-a]' => driverError(3697),
            default => driverError(2006),
        };
    });
    $store = new DbalAutomationTemplateStore($database, $this->createMock(AutomationTemplateAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
    $compiles = new \ReflectionMethod($store, 'assertCompiles');
    $compiles->invoke($store, '', 'unused');
    expect($issued)->toBe([]);
    foreach (['(', '[z-a]'] as $pattern) {
        try {
            $compiles->invoke($store, $pattern, 'bad pattern');
            $this->fail('An uncompilable pattern was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe('bad pattern');
        }
    }
    // A lost connection is not the user's mistake and must stay uncertain.
    expect(fn() => $compiles->invoke($store, 'Linux', 'bad pattern'))->toThrow(function (DriverException $error): void {
        expect($error->getCode())->toBe(2006);
    }, message: 'A connection failure was reported as a bad pattern.');
    expect($issued[0])->toBe(["SELECT '' REGEXP CONCAT('/', ?, '/')", ['(']]);
});

test('stored filters out of range are ignored instead of breaking the list', function (): void {
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INT, name TEXT, value TEXT, PRIMARY KEY (user_id, name))');
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturn(new Actor(7, 'operator'));
    $preferences = new DbalAutomationTemplatePreferences($access, new DbalJsonFilterPreferences($this->database, $this->createMock(LegacyConfiguration::class)));
    foreach ([['rows' => '0'], ['rows' => '9000'], ['page' => '0'], ['sort_column' => 'id'], ['filter' => str_repeat('x', 201)], ['filter' => ['x']]] as $stored) {
        $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (7, ?, ?)', ['automation_template_filters', json_encode($stored)]);
        expect($preferences->load())->toBeNull(json_encode($stored));
    }
    $valid = ['filter' => 'linux', 'rows' => '50', 'page' => '2'];
    $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (7, ?, ?)', ['automation_template_filters', json_encode($valid)]);
    expect($preferences->load())->toBe($valid);
});

/** @return list<array{int, int}> */
function sequences(): array
{
    return array_map(static fn(array $row): array => [(int) $row['id'], (int) $row['sequence']], test()->database->fetchAllAssociative('SELECT id, sequence FROM automation_templates ORDER BY sequence, id'));
}

function driverError(int $code): DriverException
{
    $native = new \PDOException('fixture');
    $native->errorInfo = ['HY000', $code, 'fixture'];
    return new DriverException(\Doctrine\DBAL\Driver\PDO\Exception::new($native), null);
}
