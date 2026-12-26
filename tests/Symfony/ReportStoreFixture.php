<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportNameTooLong;
use Kadupul\Reporting\Domain\ReportOperation;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportStore;
use PHPUnit\Framework\TestCase;

/** DbalReportStore against SQLite; ReportStoreNativeTest repeats it on the shipped MySQL tables. */
abstract class ReportStoreFixture extends TestCase
{
    protected Connection $database;

    protected DbalReportStore $store;

    protected function setUp(): void
    {
        $this->database = $this->connection();
        $this->store = new DbalReportStore($this->database);
    }

    protected function connection(): Connection
    {
        return ReportSchema::connection();
    }

    /**
     * Values as text: MySQL and SQLite drivers return numbers differently.
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, ?string>
     */
    protected static function text(array $row): array
    {
        ksort($row);

        return array_map(static fn(mixed $value): ?string => is_scalar($value) ? (string) $value : null, $row);
    }

    /** @return list<int> */
    protected function order(int $report): array
    {
        return array_map(static fn(array $row): int => (int) $row['id'], $this->store->items($report));
    }
}

function registerReportStoreTest(): void
{
    test('saves check the revision the form was opened with', function (): void {
        $id = $this->store->save(null, 7, ['name' => 'Daily', 'from_name' => '', 'from_email' => '', 'email' => 'a@example.test', 'bcc' => '']);
        $report = $this->store->find($id);
        self::assertNotNull($report);
        expect([$report['name'], (int) $report['user_id']])->toBe(['Daily', 7]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $report['revision']);

        $this->store->save($id, 7, ['name' => 'Renamed'], $report['revision']);
        expect($this->store->find($id)['name'] ?? null)->toBe('Renamed');
        try {
            // The first form's revision is stale now.
            $this->store->save($id, 7, ['name' => 'Lost update'], $report['revision']);
            self::fail('A stale revision was accepted.');
        } catch (ReportChanged) {
        }
        expect($this->store->find($id)['name'] ?? null)->toBe('Renamed');
        $this->expectException(\InvalidArgumentException::class);
        $this->store->save($id + 100, 7, ['name' => 'Missing']);
    });

    test('items append renumber and stay inside their report', function (): void {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        $other = ReportSchema::report($this->database, 8, 'Other');
        $foreign = ReportSchema::item($this->database, $other, 1);
        ReportSchema::item($this->database, $report, 5);
        $first = $this->store->saveItem($report, null, ['item_type' => 2, 'item_text' => 'Hello', 'report_id' => $other, 'sequence' => 99]);
        expect(array_map(static fn(array $row): int => (int) $row['sequence'], $this->store->items($report)))->toBe([1, 2]);
        $row = $this->database->fetchAssociative('SELECT report_id, sequence, item_text FROM reports_items WHERE id = ?', [$first]);
        // report_id and sequence come from the store, never from the fields.
        expect([(int) $row['report_id'], (int) $row['sequence'], $row['item_text']])->toBe([$report, 2, 'Hello']);

        $item = $this->store->item($report, $first);
        self::assertNotNull($item);
        $this->store->saveItem($report, $first, ['item_text' => 'Changed'], $item['revision']);
        try {
            $this->store->saveItem($report, $first, ['item_text' => 'Lost'], $item['revision']);
            self::fail('A stale item revision was accepted.');
        } catch (ReportChanged) {
        }
        expect($this->store->item($report, $first)['item_text'] ?? null)->toBe('Changed');
        expect($this->store->item($report, $foreign))->toBeNull();
        try {
            $this->store->saveItem($report, $foreign, ['item_text' => 'x']);
            self::fail('An item of another report was changed.');
        } catch (\InvalidArgumentException) {
        }
        expect($this->store->removeItem($report, $foreign))->toBeFalse();
        expect($this->store->moveItem($report, $foreign, true))->toBeFalse();
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE id = ?', [$foreign]))->toBe(1);
    });

    test('moving renumbers items that share a sequence', function (): void {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        // Legacy data can leave equal sequences; swapping them would change nothing.
        $a = ReportSchema::item($this->database, $report, 3);
        $b = ReportSchema::item($this->database, $report, 3);
        $c = ReportSchema::item($this->database, $report, 3);
        expect($this->store->moveItem($report, $b, true))->toBeTrue();
        expect($this->order($report))->toBe([$b, $a, $c]);
        expect(array_map(static fn(array $row): int => (int) $row['sequence'], $this->store->items($report)))->toBe([1, 2, 3]);
        expect($this->store->moveItem($report, $b, true))->toBeTrue('The first item stays in place.');
        expect($this->store->moveItem($report, $c, false))->toBeTrue('The last item stays in place.');
        expect($this->order($report))->toBe([$b, $a, $c]);
        expect($this->store->moveItem($report, $b, false))->toBeTrue();
        expect($this->order($report))->toBe([$a, $b, $c]);
        expect($this->store->removeItem($report, $b))->toBeTrue();
        expect($this->order($report))->toBe([$a, $c]);
    });

    test('bulk operations change only the given reports', function (): void {
        $kept = ReportSchema::report($this->database, 9, 'Kept', ['enabled' => 'on']);
        $daily = ReportSchema::report($this->database, 7, 'Daily', ['enabled' => 'on', 'subject' => 'Ops']);
        ReportSchema::item($this->database, $daily, 1, ['item_text' => 'one']);
        ReportSchema::item($this->database, $daily, 2, ['item_text' => 'two']);

        $this->store->apply(ReportOperation::Disable, [$daily], 3, '');
        expect([$this->store->find($daily)['enabled'] ?? null, $this->store->find($kept)['enabled'] ?? null])->toBe(['', 'on']);
        $this->store->apply(ReportOperation::Enable, [$daily], 3, '');
        expect($this->store->find($daily)['enabled'] ?? null)->toBe('on');

        $this->store->apply(ReportOperation::Duplicate, [$daily], 3, '<name> (copy)');
        $copy = (int) $this->database->fetchOne("SELECT id FROM reports WHERE name = 'Daily (copy)'");
        $row = $this->store->find($copy);
        self::assertNotNull($row);
        // duplicate_reports(): the copy is disabled, owned by the actor, and keeps the items.
        expect([$row['enabled'], (int) $row['user_id'], $row['subject']])->toBe(['', 3, 'Ops']);
        expect(array_column($this->store->items($copy), 'item_text'))->toBe(['one', 'two']);

        // A copy whose name would overflow varchar(100) refuses the whole batch before any write.
        $long = ReportSchema::report($this->database, 7, str_repeat('é', 95));
        $reports = (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports');
        try {
            $this->store->apply(ReportOperation::Duplicate, [$daily, $long], 3, '<name> (copy)');
            self::fail('A 102-character copy name was accepted.');
        } catch (ReportNameTooLong) {
        }
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports'))->toBe($reports);
        // Exactly 100 characters, counted as characters rather than bytes, still fits.
        $this->store->apply(ReportOperation::Duplicate, [$long], 3, '<name> (2)');
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports WHERE name = ?', [str_repeat('é', 95) . ' (2)']))->toBe(1);
        $this->store->apply(ReportOperation::Delete, [$long, (int) $this->database->fetchOne('SELECT MAX(id) FROM reports')], 3, '');

        $this->store->apply(ReportOperation::Own, [$daily], 3, '');
        expect($this->store->owners([$daily, $kept]))->toEqual([$daily => 3, $kept => 9]);

        $this->store->apply(ReportOperation::Delete, [$daily], 3, '');
        expect($this->store->find($daily))->toBeNull();
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$daily]))->toBe(0);
        expect($this->store->names([$copy, $kept, $daily]))->toBe([$kept => 'Kept', $copy => 'Daily (copy)']);

        $this->expectException(\InvalidArgumentException::class);
        $this->store->apply(ReportOperation::Send, [$kept], 3, '');
    });

    test('saving writes every form column and ignores any other key', function (): void {
        $fields = ['name' => 'Daily', 'email' => 'a@example.test', 'enabled' => 'on', 'cformat' => 'on', 'format_file' => 'x.format',
            'font_size' => 9, 'alignment' => 2, 'graph_linked' => 'on', 'graph_columns' => 3, 'graph_width' => 500, 'graph_height' => 150,
            'thumbnails' => 'on', 'intrvl' => 3, 'count' => 2, 'offset' => 60, 'mailtime' => 1700000000, 'subject' => 'Ops',
            'from_name' => 'NOC', 'from_email' => 'noc@example.test', 'bcc' => 'b@example.test', 'attachment_type' => 2, 'lastsent' => 1690000000];
        // Keys outside the form never reach the SQL: neither the key nor the owner, nor a column that does not exist.
        $id = $this->store->save(null, 7, $fields + ['id' => 999, 'user_id' => 1, 'unknown' => 'x']);
        self::assertNotSame(999, $id);
        expect(self::text(array_diff_key($this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$id]) ?: [], ['id' => true])))->toBe(self::text(['user_id' => 7] + $fields));

        $revision = $this->store->find($id)['revision'] ?? '';
        $this->store->save($id, 7, ['subject' => 'Changed', 'user_id' => 1, 'unknown' => 'x'], $revision);
        expect(self::text([$this->store->find($id)['subject'] ?? null, $this->store->find($id)['user_id'] ?? null]))->toBe(['Changed', '7']);
        $item = $this->store->saveItem($id, null, ['item_text' => 'Hello', 'unknown' => 'x']);
        expect($this->store->item($id, $item)['item_text'] ?? null)->toBe('Hello');
    });

    test('duplicating copies the form columns and every item column', function (): void {
        $report = ['user_id' => 7, 'name' => 'Daily', 'cformat' => 'on', 'format_file' => 'x.format', 'font_size' => 9, 'alignment' => 2,
            'graph_linked' => 'on', 'intrvl' => 3, 'count' => 2, 'offset' => 60, 'mailtime' => 1700000000, 'subject' => 'Ops', 'from_name' => 'NOC',
            'from_email' => 'noc@example.test', 'email' => 'a@example.test', 'bcc' => 'b@example.test', 'attachment_type' => 2, 'graph_height' => 150,
            'graph_width' => 500, 'graph_columns' => 3, 'thumbnails' => 'on', 'lastsent' => 1690000000, 'enabled' => 'on'];
        // OFFSET is a reserved word in MariaDB, and insert() writes keys as given.
        $this->database->insert('reports', ['`offset`' => $report['offset']] + array_diff_key($report, ['offset' => true]));
        $source = (int) $this->database->lastInsertId();
        $item = ['item_type' => 3, 'tree_id' => 11, 'branch_id' => 12, 'tree_cascade' => 'on', 'graph_name_regexp' => '^web', 'site_id' => 13,
            'host_template_id' => 14, 'host_id' => 15, 'graph_template_id' => 16, 'local_graph_id' => 17, 'timespan' => 18, 'align' => 2,
            'item_text' => 'Heading', 'font_size' => 19, 'sequence' => 4];
        $this->database->insert('reports_items', ['report_id' => $source] + $item);
        $this->database->insert('reports_items', ['report_id' => $source] + ['item_text' => 'Second', 'sequence' => 5] + $item);
        // Every column of both tables carries a non-default value, so a column added to the schema must be added here and to the store.
        $stored = $this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$source]) ?: [];
        self::assertEqualsCanonicalizing(['id', ...array_keys($report)], array_keys($stored));
        $items = $this->database->fetchAllAssociative('SELECT * FROM reports_items WHERE report_id = ? ORDER BY id', [$source]);
        self::assertEqualsCanonicalizing(['id', 'report_id', ...array_keys($item)], array_keys($items[0]));

        $this->store->apply(ReportOperation::Duplicate, [$source], 3, '<name> (copy)');
        $copy = (int) $this->database->fetchOne("SELECT id FROM reports WHERE name = 'Daily (copy)'");
        // duplicate_reports() copied the form's fields; the copy is disabled, owned by the actor, and has not been sent.
        $expected = ['user_id' => 3, 'name' => 'Daily (copy)', 'offset' => 0, 'lastsent' => 0, 'enabled' => ''] + $report;
        expect(self::text(array_diff_key($this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$copy]) ?: [], ['id' => true])))->toBe(self::text($expected));
        $copies = $this->database->fetchAllAssociative('SELECT * FROM reports_items WHERE report_id = ? ORDER BY id', [$copy]);
        $strip = static fn(array $row): array => self::text(array_diff_key($row, ['id' => true, 'report_id' => true]));
        expect(array_map($strip, $copies))->toBe(array_map($strip, $items));
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$source]))->toBe(2);
    });

    test('a report that is gone changes nothing', function (): void {
        $daily = ReportSchema::report($this->database, 7, 'Daily');
        ReportSchema::item($this->database, $daily, 1, ['item_text' => 'one']);
        $missing = $daily + 100;
        expect($this->store->owners([]))->toBe([]);
        expect($this->store->owners([$missing]))->toBe([]);
        try {
            $this->store->saveItem($missing, null, ['item_text' => 'orphan']);
            self::fail('An item was added to a missing report.');
        } catch (\InvalidArgumentException) {
        }
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$missing]))->toBe(0);
        // A report deleted since the selection was made is skipped; the rest are copied.
        $this->store->apply(ReportOperation::Duplicate, [$missing, $daily], 3, '<name> (copy)');
        expect($this->database->fetchFirstColumn('SELECT name FROM reports ORDER BY id'))->toBe(['Daily', 'Daily (copy)']);
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items'))->toBe(2);
    });

    test('items carry the names the items tab shows', function (): void {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        $this->database->insert('host', ['id' => 4, 'description' => 'core <1>']);
        $this->database->insert('graph_templates_graph', ['id' => 1, 'local_graph_id' => 12, 'title_cache' => 'Traffic']);
        $this->database->insert('graph_tree', ['id' => 2, 'name' => 'Main']);
        $this->database->insert('graph_tree_items', ['id' => 3, 'title' => 'Branch']);
        ReportSchema::item($this->database, $report, 1, ['host_id' => 4, 'local_graph_id' => 12, 'tree_id' => 2, 'branch_id' => 3]);
        $item = $this->store->items($report)[0];
        expect([$item['host_name'], $item['graph_name'], $item['tree_name'], $item['branch_name']])->toBe(['core <1>', 'Traffic', 'Main', 'Branch']);
    });
}
