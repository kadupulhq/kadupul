<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportNameTooLong;
use Kadupul\Reporting\Domain\ReportOperation;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Each write is one transaction on the web connection; every value is bound. */
#[AsAlias(ReportStore::class)]
final readonly class DbalReportStore implements ReportStore
{
    /** The columns duplicate_reports() copied: the report form's fields. */
    private const array DUPLICATED = ['name', 'enabled', 'cformat', 'format_file', 'font_size', 'alignment', 'graph_linked',
        'graph_columns', 'graph_width', 'graph_height', 'thumbnails', 'mailtime', 'intrvl', 'count', 'subject', 'from_name',
        'from_email', 'email', 'bcc', 'attachment_type'];

    private const array ITEM_COLUMNS = ['item_type', 'tree_id', 'branch_id', 'tree_cascade', 'graph_name_regexp', 'site_id',
        'host_template_id', 'host_id', 'graph_template_id', 'local_graph_id', 'timespan', 'align', 'item_text', 'font_size'];

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    #[\Override]
    public function find(int $id): ?array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$id]);
        return $row === false ? null : $row + ['revision' => self::revision($row)];
    }

    #[\Override]
    public function owners(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $owners = [];
        foreach ($this->database->fetchAllNumeric('SELECT id, user_id FROM reports WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]) as [$id, $owner]) {
            $owners[self::int($id)] = self::int($owner);
        }
        return $owners;
    }

    #[\Override]
    public function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($this->database->fetchAllNumeric('SELECT id, name FROM reports WHERE id IN (?) ORDER BY id', [$ids], [ArrayParameterType::INTEGER]) as [$id, $name]) {
            $names[self::int($id)] = is_scalar($name) ? (string) $name : '';
        }
        return $names;
    }

    #[\Override]
    public function save(?int $id, int $ownerId, array $fields, string $revision = ''): int
    {
        return $this->database->transactional(function () use ($id, $ownerId, $fields, $revision): int {
            if ($id === null) {
                $this->database->insert('reports', ['user_id' => $ownerId] + $fields);
                $created = (int) $this->database->lastInsertId();
                if ($created < 1) {
                    throw new \RuntimeException('Report creation was not confirmed.');
                }
                return $created;
            }
            $current = $this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?' . $this->lock(), [$id]);
            if ($current === false) {
                throw new \InvalidArgumentException('Report not found.');
            }
            if (!hash_equals(self::revision($current), $revision)) {
                throw new ReportChanged('The report changed since you opened this form. Reload before saving.');
            }
            $this->database->update('reports', $fields, ['id' => $id]);
            return $id;
        });
    }

    #[\Override]
    public function items(int $reportId): array
    {
        // The names display_reports_items() showed beside each item.
        return $this->database->fetchAllAssociative('SELECT ri.*, h.description AS host_name, gtg.title_cache AS graph_name,
            gt.name AS tree_name, gti.title AS branch_name, ht.name AS host_template_name, gtp.name AS graph_template_name, s.name AS site_name
            FROM reports_items AS ri
            LEFT JOIN host AS h ON h.id = ri.host_id
            LEFT JOIN graph_templates_graph AS gtg ON gtg.local_graph_id = ri.local_graph_id AND ri.local_graph_id > 0
            LEFT JOIN graph_tree AS gt ON gt.id = ri.tree_id
            LEFT JOIN graph_tree_items AS gti ON gti.id = ri.branch_id
            LEFT JOIN host_template AS ht ON ht.id = ri.host_template_id
            LEFT JOIN graph_templates AS gtp ON gtp.id = ri.graph_template_id
            LEFT JOIN sites AS s ON s.id = ri.site_id
            WHERE ri.report_id = ? ORDER BY ri.sequence, ri.id', [$reportId]);
    }

    #[\Override]
    public function item(int $reportId, int $itemId): ?array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM reports_items WHERE id = ? AND report_id = ?', [$itemId, $reportId]);
        return $row === false ? null : $row + ['revision' => self::revision($row)];
    }

    #[\Override]
    public function saveItem(int $reportId, ?int $itemId, array $fields, string $revision = ''): int
    {
        $fields = array_intersect_key($fields, array_flip(self::ITEM_COLUMNS));
        return $this->database->transactional(function () use ($reportId, $itemId, $fields, $revision): int {
            if ($this->database->fetchOne('SELECT id FROM reports WHERE id = ?' . $this->lock(), [$reportId]) === false) {
                throw new \InvalidArgumentException('Report not found.');
            }
            if ($itemId === null) {
                $next = self::int($this->database->fetchOne('SELECT COALESCE(MAX(sequence), 0) + 1 FROM reports_items WHERE report_id = ?', [$reportId]));
                $this->database->insert('reports_items', ['report_id' => $reportId, 'sequence' => $next] + $fields);
                $itemId = (int) $this->database->lastInsertId();
                if ($itemId < 1) {
                    throw new \RuntimeException('Report item creation was not confirmed.');
                }
            } else {
                $current = $this->database->fetchAssociative('SELECT * FROM reports_items WHERE id = ? AND report_id = ?' . $this->lock(), [$itemId, $reportId]);
                if ($current === false) {
                    throw new \InvalidArgumentException('Report item not found.');
                }
                if (!hash_equals(self::revision($current), $revision)) {
                    throw new ReportChanged('The report changed since you opened this form. Reload before saving.');
                }
                $this->database->update('reports_items', $fields, ['id' => $itemId, 'report_id' => $reportId]);
            }
            $this->resequence($reportId);
            return $itemId;
        });
    }

    #[\Override]
    public function moveItem(int $reportId, int $itemId, bool $up): bool
    {
        return $this->database->transactional(function () use ($reportId, $itemId, $up): bool {
            $items = $this->database->fetchAllNumeric('SELECT id, sequence FROM reports_items WHERE report_id = ? ORDER BY sequence, id' . $this->lock(), [$reportId]);
            $ids = array_map(static fn(array $row): int => self::int($row[0]), $items);
            $sequences = array_combine($ids, array_map(static fn(array $row): int => self::int($row[1]), $items));
            $position = array_search($itemId, $ids, true);
            if ($position === false) {
                return false;
            }
            $neighbour = $up ? $position - 1 : $position + 1;
            // The first item cannot move up nor the last down; legacy left them in place.
            if (!isset($ids[$neighbour])) {
                return true;
            }
            [$ids[$position], $ids[$neighbour]] = [$ids[$neighbour], $ids[$position]];
            // Renumbering from 1 also separates items that legacy left with equal sequences.
            foreach ($ids as $index => $id) {
                if ($sequences[$id] !== $index + 1) {
                    $this->database->update('reports_items', ['sequence' => $index + 1], ['id' => $id]);
                }
            }
            return true;
        });
    }

    #[\Override]
    public function removeItem(int $reportId, int $itemId): bool
    {
        return $this->database->delete('reports_items', ['id' => $itemId, 'report_id' => $reportId]) === 1;
    }

    #[\Override]
    public function apply(ReportOperation $operation, array $ids, int $actorId, string $nameFormat): void
    {
        if ($ids === [] || $operation === ReportOperation::Send) {
            throw new \InvalidArgumentException('Nothing to apply.');
        }
        $types = [ArrayParameterType::INTEGER];
        $this->database->transactional(function () use ($operation, $ids, $actorId, $nameFormat, $types): void {
            match ($operation) {
                ReportOperation::Delete => [
                    $this->database->executeStatement('DELETE FROM reports_items WHERE report_id IN (?)', [$ids], $types),
                    $this->database->executeStatement('DELETE FROM reports WHERE id IN (?)', [$ids], $types),
                ],
                ReportOperation::Own => $this->database->executeStatement('UPDATE reports SET user_id = ? WHERE id IN (?)', [$actorId, $ids], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER]),
                ReportOperation::Enable => $this->database->executeStatement("UPDATE reports SET enabled = 'on' WHERE id IN (?)", [$ids], $types),
                ReportOperation::Disable => $this->database->executeStatement("UPDATE reports SET enabled = '' WHERE id IN (?)", [$ids], $types),
                // Duplicate; Send was refused above.
                default => array_map(fn(int $id): int => $this->duplicate($id, $actorId, $nameFormat), $ids),
            };
        });
    }

    private function duplicate(int $id, int $actorId, string $nameFormat): int
    {
        $report = $this->database->fetchAssociative('SELECT * FROM reports WHERE id = ?', [$id]);
        if ($report === false) {
            return 0;
        }
        $copy = array_intersect_key($report, array_flip(self::DUPLICATED));
        $copy['name'] = str_replace('<name>', is_scalar($report['name']) ? (string) $report['name'] : '', $nameFormat);
        // Strict mode would refuse the row anyway; refusing first rolls back every earlier copy with a clear reason.
        if (mb_strlen($copy['name']) > ReportNameTooLong::LIMIT) {
            throw new ReportNameTooLong();
        }
        // A copy starts disabled and belongs to whoever made it.
        $copy['enabled'] = '';
        $copy['user_id'] = $actorId;
        $this->database->insert('reports', $copy);
        $created = (int) $this->database->lastInsertId();
        if ($created < 1) {
            throw new \RuntimeException('Report duplication was not confirmed.');
        }
        foreach ($this->database->fetchAllAssociative('SELECT * FROM reports_items WHERE report_id = ? ORDER BY id', [$id]) as $item) {
            unset($item['id']);
            $item['report_id'] = $created;
            $this->database->insert('reports_items', $item);
        }
        return $created;
    }

    private function resequence(int $reportId): void
    {
        $sequence = 1;
        foreach ($this->database->fetchFirstColumn('SELECT id FROM reports_items WHERE report_id = ? ORDER BY sequence, id', [$reportId]) as $id) {
            $this->database->update('reports_items', ['sequence' => $sequence++], ['id' => self::int($id)]);
        }
    }

    /**
     * A digest of the stored row. Values are compared as text, so MySQL and
     * SQLite drivers that return numbers differently give the same revision.
     *
     * @param array<string, mixed> $row
     */
    private static function revision(array $row): string
    {
        ksort($row);
        return hash('sha256', json_encode(array_map(static fn(mixed $value): ?string => is_scalar($value) ? (string) $value : null, $row), JSON_THROW_ON_ERROR));
    }

    private function lock(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
