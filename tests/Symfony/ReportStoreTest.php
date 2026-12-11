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
class ReportStoreTest extends TestCase
{
    protected Connection $database;
    private DbalReportStore $store;

    protected function setUp(): void
    {
        $this->database = $this->connection();
        $this->store = new DbalReportStore($this->database);
    }

    protected function connection(): Connection
    {
        return ReportSchema::connection();
    }

    public function testSavesCheckTheRevisionTheFormWasOpenedWith(): void
    {
        $id = $this->store->save(null, 7, ['name' => 'Daily', 'from_name' => '', 'from_email' => '', 'email' => 'a@example.test', 'bcc' => '']);
        $report = $this->store->find($id);
        self::assertNotNull($report);
        self::assertSame(['Daily', 7], [$report['name'], (int) $report['user_id']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $report['revision']);

        $this->store->save($id, 7, ['name' => 'Renamed'], $report['revision']);
        self::assertSame('Renamed', $this->store->find($id)['name'] ?? null);
        try {
            // The first form's revision is stale now.
            $this->store->save($id, 7, ['name' => 'Lost update'], $report['revision']);
            self::fail('A stale revision was accepted.');
        } catch (ReportChanged) {
        }
        self::assertSame('Renamed', $this->store->find($id)['name'] ?? null);
        $this->expectException(\InvalidArgumentException::class);
        $this->store->save($id + 100, 7, ['name' => 'Missing']);
    }

    public function testItemsAppendRenumberAndStayInsideTheirReport(): void
    {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        $other = ReportSchema::report($this->database, 8, 'Other');
        $foreign = ReportSchema::item($this->database, $other, 1);
        ReportSchema::item($this->database, $report, 5);
        $first = $this->store->saveItem($report, null, ['item_type' => 2, 'item_text' => 'Hello', 'report_id' => $other, 'sequence' => 99]);
        self::assertSame([1, 2], array_map(static fn(array $row): int => (int) $row['sequence'], $this->store->items($report)));
        $row = $this->database->fetchAssociative('SELECT report_id, sequence, item_text FROM reports_items WHERE id = ?', [$first]);
        // report_id and sequence come from the store, never from the fields.
        self::assertSame([$report, 2, 'Hello'], [(int) $row['report_id'], (int) $row['sequence'], $row['item_text']]);

        $item = $this->store->item($report, $first);
        self::assertNotNull($item);
        $this->store->saveItem($report, $first, ['item_text' => 'Changed'], $item['revision']);
        try {
            $this->store->saveItem($report, $first, ['item_text' => 'Lost'], $item['revision']);
            self::fail('A stale item revision was accepted.');
        } catch (ReportChanged) {
        }
        self::assertSame('Changed', $this->store->item($report, $first)['item_text'] ?? null);
        self::assertNull($this->store->item($report, $foreign));
        try {
            $this->store->saveItem($report, $foreign, ['item_text' => 'x']);
            self::fail('An item of another report was changed.');
        } catch (\InvalidArgumentException) {
        }
        self::assertFalse($this->store->removeItem($report, $foreign));
        self::assertFalse($this->store->moveItem($report, $foreign, true));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE id = ?', [$foreign]));
    }

    public function testMovingRenumbersItemsThatShareASequence(): void
    {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        // Legacy data can leave equal sequences; swapping them would change nothing.
        $a = ReportSchema::item($this->database, $report, 3);
        $b = ReportSchema::item($this->database, $report, 3);
        $c = ReportSchema::item($this->database, $report, 3);
        self::assertTrue($this->store->moveItem($report, $b, true));
        self::assertSame([$b, $a, $c], $this->order($report));
        self::assertSame([1, 2, 3], array_map(static fn(array $row): int => (int) $row['sequence'], $this->store->items($report)));
        self::assertTrue($this->store->moveItem($report, $b, true), 'The first item stays in place.');
        self::assertTrue($this->store->moveItem($report, $c, false), 'The last item stays in place.');
        self::assertSame([$b, $a, $c], $this->order($report));
        self::assertTrue($this->store->moveItem($report, $b, false));
        self::assertSame([$a, $b, $c], $this->order($report));
        self::assertTrue($this->store->removeItem($report, $b));
        self::assertSame([$a, $c], $this->order($report));
    }

    public function testBulkOperationsChangeOnlyTheGivenReports(): void
    {
        $kept = ReportSchema::report($this->database, 9, 'Kept', ['enabled' => 'on']);
        $daily = ReportSchema::report($this->database, 7, 'Daily', ['enabled' => 'on', 'subject' => 'Ops']);
        ReportSchema::item($this->database, $daily, 1, ['item_text' => 'one']);
        ReportSchema::item($this->database, $daily, 2, ['item_text' => 'two']);

        $this->store->apply(ReportOperation::Disable, [$daily], 3, '');
        self::assertSame(['', 'on'], [$this->store->find($daily)['enabled'] ?? null, $this->store->find($kept)['enabled'] ?? null]);
        $this->store->apply(ReportOperation::Enable, [$daily], 3, '');
        self::assertSame('on', $this->store->find($daily)['enabled'] ?? null);

        $this->store->apply(ReportOperation::Duplicate, [$daily], 3, '<name> (copy)');
        $copy = (int) $this->database->fetchOne("SELECT id FROM reports WHERE name = 'Daily (copy)'");
        $row = $this->store->find($copy);
        self::assertNotNull($row);
        // duplicate_reports(): the copy is disabled, owned by the actor, and keeps the items.
        self::assertSame(['', 3, 'Ops'], [$row['enabled'], (int) $row['user_id'], $row['subject']]);
        self::assertSame(['one', 'two'], array_column($this->store->items($copy), 'item_text'));

        // A copy whose name would overflow varchar(100) refuses the whole batch before any write.
        $long = ReportSchema::report($this->database, 7, str_repeat('é', 95));
        $reports = (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports');
        try {
            $this->store->apply(ReportOperation::Duplicate, [$daily, $long], 3, '<name> (copy)');
            self::fail('A 102-character copy name was accepted.');
        } catch (ReportNameTooLong) {
        }
        self::assertSame($reports, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports'));
        // Exactly 100 characters, counted as characters rather than bytes, still fits.
        $this->store->apply(ReportOperation::Duplicate, [$long], 3, '<name> (2)');
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports WHERE name = ?', [str_repeat('é', 95) . ' (2)']));
        $this->store->apply(ReportOperation::Delete, [$long, (int) $this->database->fetchOne('SELECT MAX(id) FROM reports')], 3, '');

        $this->store->apply(ReportOperation::Own, [$daily], 3, '');
        self::assertEquals([$daily => 3, $kept => 9], $this->store->owners([$daily, $kept]));

        $this->store->apply(ReportOperation::Delete, [$daily], 3, '');
        self::assertNull($this->store->find($daily));
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$daily]));
        self::assertSame([$kept => 'Kept', $copy => 'Daily (copy)'], $this->store->names([$copy, $kept, $daily]));

        $this->expectException(\InvalidArgumentException::class);
        $this->store->apply(ReportOperation::Send, [$kept], 3, '');
    }

    public function testSavingWritesEveryFormColumnAndIgnoresAnyOtherKey(): void
    {
        $fields = ['name' => 'Daily', 'email' => 'a@example.test', 'enabled' => 'on', 'cformat' => 'on', 'format_file' => 'x.format',
            'font_size' => 9, 'alignment' => 2, 'graph_linked' => 'on', 'graph_columns' => 3, 'graph_width' => 500, 'graph_height' => 150,
            'thumbnails' => 'on', 'intrvl' => 3, 'count' => 2, 'offset' => 60, 'mailtime' => 1700000000, 'subject' => 'Ops',
            'from_name' => 'NOC', 'from_email' => 'noc@example.test', 'bcc' => 'b@example.test', 'attachment_type' => 2, 'lastsent' => 1690000000];
        // Keys outside the form never reach the SQL: neither the key nor the owner, nor a column that does not exist.
        $id = $this->store->save(null, 7, $fields + ['id' => 999, 'user_id' => 1, 'unknown' => 'x']);
        self::assertNotSame(999, $id);
        self::assertSame(self::text(['user_id' => 7] + $fields), self::text(array_diff_key($this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$id]) ?: [], ['id' => true])));

        $revision = $this->store->find($id)['revision'] ?? '';
        $this->store->save($id, 7, ['subject' => 'Changed', 'user_id' => 1, 'unknown' => 'x'], $revision);
        self::assertSame(['Changed', '7'], self::text([$this->store->find($id)['subject'] ?? null, $this->store->find($id)['user_id'] ?? null]));
        $item = $this->store->saveItem($id, null, ['item_text' => 'Hello', 'unknown' => 'x']);
        self::assertSame('Hello', $this->store->item($id, $item)['item_text'] ?? null);
    }

    public function testDuplicatingCopiesTheFormColumnsAndEveryItemColumn(): void
    {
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
        self::assertSame(self::text($expected), self::text(array_diff_key($this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$copy]) ?: [], ['id' => true])));
        $copies = $this->database->fetchAllAssociative('SELECT * FROM reports_items WHERE report_id = ? ORDER BY id', [$copy]);
        $strip = static fn(array $row): array => self::text(array_diff_key($row, ['id' => true, 'report_id' => true]));
        self::assertSame(array_map($strip, $items), array_map($strip, $copies));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$source]));
    }

    public function testAReportThatIsGoneChangesNothing(): void
    {
        $daily = ReportSchema::report($this->database, 7, 'Daily');
        ReportSchema::item($this->database, $daily, 1, ['item_text' => 'one']);
        $missing = $daily + 100;
        self::assertSame([], $this->store->owners([]));
        self::assertSame([], $this->store->owners([$missing]));
        try {
            $this->store->saveItem($missing, null, ['item_text' => 'orphan']);
            self::fail('An item was added to a missing report.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items WHERE report_id = ?', [$missing]));
        // A report deleted since the selection was made is skipped; the rest are copied.
        $this->store->apply(ReportOperation::Duplicate, [$missing, $daily], 3, '<name> (copy)');
        self::assertSame(['Daily', 'Daily (copy)'], $this->database->fetchFirstColumn('SELECT name FROM reports ORDER BY id'));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items'));
    }

    public function testItemsCarryTheNamesTheItemsTabShows(): void
    {
        $report = ReportSchema::report($this->database, 7, 'Daily');
        $this->database->insert('host', ['id' => 4, 'description' => 'core <1>']);
        $this->database->insert('graph_templates_graph', ['id' => 1, 'local_graph_id' => 12, 'title_cache' => 'Traffic']);
        $this->database->insert('graph_tree', ['id' => 2, 'name' => 'Main']);
        $this->database->insert('graph_tree_items', ['id' => 3, 'title' => 'Branch']);
        ReportSchema::item($this->database, $report, 1, ['host_id' => 4, 'local_graph_id' => 12, 'tree_id' => 2, 'branch_id' => 3]);
        $item = $this->store->items($report)[0];
        self::assertSame(['core <1>', 'Traffic', 'Main', 'Branch'], [$item['host_name'], $item['graph_name'], $item['tree_name'], $item['branch_name']]);
    }

    /**
     * Values as text: MySQL and SQLite drivers return numbers differently.
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, ?string>
     */
    private static function text(array $row): array
    {
        ksort($row);

        return array_map(static fn(mixed $value): ?string => is_scalar($value) ? (string) $value : null, $row);
    }

    /** @return list<int> */
    private function order(int $report): array
    {
        return array_map(static fn(array $row): int => (int) $row['id'], $this->store->items($report));
    }
}
