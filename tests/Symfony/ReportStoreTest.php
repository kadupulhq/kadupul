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

    /** @return list<int> */
    private function order(int $report): array
    {
        return array_map(static fn(array $row): int => (int) $row['id'], $this->store->items($report));
    }
}
