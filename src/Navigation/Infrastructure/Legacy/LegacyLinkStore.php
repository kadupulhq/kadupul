<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\Navigation\Application\Port\LinkStore;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Domain\LinkConflict;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\RealmGrantManager;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PlatformConfiguration;

/** External links in the legacy external_links table. Every write runs in one audited transaction, is checked against the list revision and keeps the per-link permission realm (10000 plus the link id) in step. */
final readonly class LegacyLinkStore implements LinkStore
{
    /** Wires the database, access check, audit trail, configuration and realm grant manager. */
    public function __construct(
        private DatabaseConnection $database,
        private LinkAccess $access,
        private AuditTrail $audit,
        private LegacyConfiguration $configuration,
        private PlatformConfiguration $platform,
        private RealmGrantManager $realmGrants,
    ) {}
    /**
     * Lists the regular files in include/content, sorted by name, skipping links, README and index.php.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $directory = $this->platform->basePath . '/include/content';
        $files = [];
        $entries = is_dir($directory) ? scandir($directory) : false;
        foreach ($entries === false ? [] : $entries as $name) {
            $path = $directory . '/' . $name;
            if (is_file($path) && !is_link($path) && !in_array($name, ['README', 'index.php'], true)
                && preg_match('/^[A-Za-z0-9_.-]+$/D', $name) === 1) {
                $files[] = $name;
            }
        }
        sort($files, SORT_STRING);
        return $files;
    }
    /** The num_rows_table setting, or 25 when it is unset or outside 1 to 5000. */
    public function defaultRows(): int
    {
        $statement = $this->database->get()->query("SELECT value FROM settings WHERE name = 'num_rows_table'");
        $rows = $statement === false ? false : filter_var(
            $statement->fetchColumn(),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 5000]]
        );
        return $rows === false ? 25 : $rows;
    }
    /**
     * Queries one page of links with the filter, sort and paging in $filters.
     *
     * @param array{filter: string, rows?: string, page: int|string, sort_column: string, sort_direction: string, limit: int} $filters
     * @return array{links: list<ExternalLink>, total: int}
     * @throws \InvalidArgumentException when the sort column or direction is not allowed
     */
    public function list(array $filters): array
    {
        $sort = $filters['sort_column'];
        if (!in_array($sort, ['sortorder', 'title', 'contentfile', 'style', 'enabled'], true) || !in_array($filters['sort_direction'], ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Invalid link list filters.');
        }
        $where = $filters['filter'] === '' ? '' : ' WHERE title LIKE ? OR contentfile LIKE ?';
        $params = $where === '' ? [] : ['%' . $filters['filter'] . '%', '%' . $filters['filter'] . '%'];
        $db = $this->database->get();
        $count = $db->prepare('SELECT COUNT(*) FROM external_links' . $where);
        $count->execute($params);
        $query = $db->prepare('SELECT id, sortorder, title, contentfile, style, extendedstyle, enabled, refresh FROM external_links' . $where . ' ORDER BY ' . $sort . ' ' . $filters['sort_direction'] . ', id ASC LIMIT ? OFFSET ?');
        $query->execute([...$params, $filters['limit'], ((int) $filters['page'] - 1) * $filters['limit']]);
        $links = array_values(array_map(fn(mixed $row): ExternalLink => $this->hydrate(self::normalizeRow($row)), $query->fetchAll(\PDO::FETCH_ASSOC)));
        $total = $count->fetchColumn();
        return ['links' => $links, 'total' => is_scalar($total) ? (int) $total : 0];
    }
    /**
     * Reads every link and computes the revision from the rows.
     *
     * @return array{links: list<ExternalLink>, revision: string}
     */
    public function snapshot(): array
    {
        $rows = $this->rows(false);
        return ['links' => array_map($this->hydrate(...), $rows), 'revision' => $this->revision($rows)];
    }
    /**
     * Validates the fields, then inserts or updates the link inside a locked transaction and gives the actor the link's realm.
     * A saved link always moves to the end of the order, as the legacy editor does.
     *
     * @param array<string, mixed> $fields
     * @throws \InvalidArgumentException when the fields or the console section are invalid
     * @throws \Kadupul\Navigation\Domain\LinkConflict when the revision is stale or the link no longer exists
     * @throws \RuntimeException when a write or the commit cannot be confirmed
     */
    public function save(int $actorId, ?int $id, array $fields, string $revision): int
    {
        $values = ExternalLink::validate($fields, $this->files());
        return $this->write($actorId, 'save', function (\PDO $db) use ($actorId, $id, $values, $revision, $fields): int {
            $rows = $this->checkedRows($revision);
            if ($values['style'] === 'CONSOLE' && $fields['consolesection'] !== ExternalLink::NEW_SECTION_SELECTION && $fields['consolesection'] !== ''
                && !in_array($fields['consolesection'], ['External Links', ...array_column($rows, 'extendedstyle')], true)) {
                throw new \InvalidArgumentException('Invalid console section.');
            }
            $ids = array_column($rows, 'id');
            if ($id !== null && !in_array($id, $ids, true)) {
                throw new LinkConflict('Link no longer exists.');
            }
            // Legacy saves append even edited links to the end; keep that visible ordering contract.
            $orders = array_column($rows, 'sortorder');
            $order = ($orders === [] ? 0 : max($orders)) + 1;
            if ($order > 4294967295) {
                throw new \RuntimeException('Link order capacity exceeded.');
            }
            if ($id === null) {
                $db->prepare('INSERT INTO external_links (title, contentfile, style, extendedstyle, enabled, refresh, sortorder) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([...array_values($values), $order]);
                $id = (int) $db->lastInsertId();
            } else {
                $db->prepare('UPDATE external_links SET title = ?, contentfile = ?, style = ?, extendedstyle = ?, enabled = ?, refresh = ?, sortorder = ? WHERE id = ?')
                    ->execute([...array_values($values), $order, $id]);
            }
            if ($id < 1 || $id > 16767215) {
                throw new \RuntimeException('Link authorization realm capacity exceeded.');
            }
            // The viewer caches denied realms too; delegate grant and epoch bump to IdentityAccess.
            $this->realmGrants->grantRealmAndInvalidateCache($actorId, $id + 10000);
            return $id;
        });
    }
    /**
     * Applies the operation inside a locked transaction; up and down move one link and renumber the order, and delete also removes the link's realm grants.
     *
     * @param array<int, mixed> $ids
     * @throws \InvalidArgumentException when the operation or selection is invalid
     * @throws \Kadupul\Navigation\Domain\LinkConflict when the revision is stale or a link no longer exists
     */
    public function mutate(int $actorId, array $ids, string $operation, string $revision): void
    {
        if (!in_array($operation, ['delete', 'enable', 'disable', 'up', 'down'], true) || $ids === [] || count($ids) > 100) {
            throw new \InvalidArgumentException('Invalid link selection.');
        }
        $validatedIds = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || $id > 16767215) {
                throw new \InvalidArgumentException('Invalid link selection.');
            }
            $validatedIds[] = $id;
        }
        if (count(array_unique($validatedIds)) !== count($validatedIds)
            || (in_array($operation, ['up', 'down'], true) && count($validatedIds) !== 1)) {
            throw new \InvalidArgumentException('Invalid link selection.');
        }
        $this->write($actorId, $operation, function (\PDO $db) use ($validatedIds, $operation, $revision): void {
            $rows = $this->checkedRows($revision);
            if (array_diff($validatedIds, array_column($rows, 'id')) !== []) {
                throw new LinkConflict('Link no longer exists.');
            }
            if (in_array($operation, ['up', 'down'], true)) {
                $ordered = $rows;
                usort($ordered, static fn(array $a, array $b): int => [$a['sortorder'], $a['id']] <=> [$b['sortorder'], $b['id']]);
                $step = $operation === 'up' ? -1 : 1;
                // The check above already established that the selected link is one of these rows.
                foreach ($ordered as $index => $selected) {
                    $next = $index + $step;
                    if ($selected['id'] !== $validatedIds[0] || !isset($ordered[$next])) {
                        continue;
                    }
                    [$ordered[$index], $ordered[$next]] = [$ordered[$next], $ordered[$index]];
                    // Consecutive positions repair historical gaps/duplicates while preserving every other row's relative order.
                    foreach ($ordered as $i => $row) {
                        $db->prepare('UPDATE external_links SET sortorder = ? WHERE id = ?')->execute([$i + 1, $row['id']]);
                    }
                    break;
                }
                return;
            }
            foreach ($validatedIds as $id) {
                if ($operation === 'delete') {
                    $db->prepare('DELETE FROM external_links WHERE id = ?')->execute([$id]);
                    $this->realmGrants->revokeRealm($id + 10000);
                } else {
                    $db->prepare('UPDATE external_links SET enabled = ? WHERE id = ?')->execute([$operation === 'enable' ? 'on' : '', $id]);
                }
            }
            // Bulk deletion intentionally keeps surviving legacy sort values.
        });
    }
    /**
     * Runs $operation in a transaction after rechecking access, then records an audit event; an audit failure does not change the result.
     *
     * @template T
     * @param callable(\PDO): T $operation
     * @return T
     */
    private function write(int $actorId, string $action, callable $operation): mixed
    {
        $db = $this->database->get();
        $started = false;
        $decision = AuditEvent::DENIED;
        $outcome = AuditEvent::DENIED;
        try {
            $this->assertTransactional($db);
            if ($db->inTransaction() || !$db->beginTransaction()) {
                throw new \RuntimeException('Link transaction unavailable.');
            }
            $started = true;
            // Link writers queue on the link rows before any account lock, so a
            // delete that advances other holders' generations cannot meet another
            // link write holding those accounts' locks in the opposite order.
            if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $db->prepare('SELECT id FROM external_links FOR UPDATE')->execute();
            }
            if ($action === 'save' || $action === 'delete') {
                // Acquire the actor's exclusive lock before authorization's
                // shared reads, avoiding a shared-to-exclusive lock upgrade.
                $this->realmGrants->lockActorForGrant($actorId);
            }
            $this->access->assertCurrent($actorId);
            $decision = AuditEvent::ALLOWED;
            $outcome = AuditEvent::FAILED;
            $result = $operation($db);
            if (!$db->commit()) {
                throw new \RuntimeException('Link commit was not confirmed.');
            }
            $outcome = AuditEvent::SUCCEEDED;
            return $result;
        } catch (\Throwable $error) {
            if ($started && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        } finally {
            try {
                $this->audit->record(new AuditEvent(bin2hex(random_bytes(16)), $actorId, 'navigation.link.' . $action, 'links', 'links', $decision, $outcome));
            } catch (\Throwable) { /* Audit failure cannot change a confirmed persistence result. */
            }
        }
    }
    /**
     * On MySQL, requires the primary collector and InnoDB tables so the transaction is real.
     *
     * @throws \RuntimeException when either is not the case
     */
    private function assertTransactional(\PDO $db): void
    {
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        if (($this->configuration->values()['collector_id'] ?? null) !== 1) {
            throw new \RuntimeException('Links must be changed on the primary collector.');
        }
        $query = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        foreach (['external_links', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'] as $table) {
            $query->execute([$table]);
            if (strcasecmp((string) $query->fetchColumn(), 'InnoDB') !== 0) {
                throw new \RuntimeException('Link writes require transactional tables.');
            }
        }
    }
    /**
     * Reads every link row in id order; $lock adds FOR UPDATE on MySQL.
     *
     * @return list<array{id: int, sortorder: int, title: string, contentfile: string, style: string, extendedstyle: string, enabled: string, refresh: int}>
     */
    private function rows(bool $lock): array
    {
        $suffix = $lock && $this->database->get()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $this->database->get()->query('SELECT id, sortorder, title, contentfile, style, extendedstyle, enabled, refresh FROM external_links ORDER BY id' . $suffix);
        if ($statement === false) {
            throw new \RuntimeException('Link rows could not be read.');
        }
        return array_values(array_map(self::normalizeRow(...), $statement->fetchAll(\PDO::FETCH_ASSOC)));
    }
    /**
     * Reads the rows with a lock and compares their revision with the one the caller holds.
     *
     * @return list<array{id: int, sortorder: int, title: string, contentfile: string, style: string, extendedstyle: string, enabled: string, refresh: int}>
     * @throws \Kadupul\Navigation\Domain\LinkConflict when the links changed since $revision
     */
    private function checkedRows(string $revision): array
    {
        $rows = $this->rows(true);
        if (!hash_equals($this->revision($rows), $revision)) {
            throw new LinkConflict('Links changed since you opened this form. Reload before saving.');
        }
        return $rows;
    }
    /**
     * A SHA-256 over the rows, so any change to any link changes the revision.
     *
     * @param list<array{id: int, sortorder: int, title: string, contentfile: string, style: string, extendedstyle: string, enabled: string, refresh: int}> $rows
     */
    private function revision(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
    /**
     * Builds a link from a row.
     *
     * @param array{id: int, sortorder: int, title: string, contentfile: string, style: string, extendedstyle: string, enabled: string, refresh: int} $row
     */
    private function hydrate(array $row): ExternalLink
    {
        return new ExternalLink($row['id'], $row['sortorder'], $row['title'], $row['contentfile'], $row['style'], $row['extendedstyle'], $row['enabled'] === 'on', $row['refresh']);
    }

    /**
     * @return array{id: int, sortorder: int, title: string, contentfile: string, style: string, extendedstyle: string, enabled: string, refresh: int}
     */
    private static function normalizeRow(mixed $row): array
    {
        $values = is_array($row) ? $row : [];
        return [
            'id' => is_scalar($values['id'] ?? null) ? (int) $values['id'] : 0,
            'sortorder' => is_scalar($values['sortorder'] ?? null) ? (int) $values['sortorder'] : 0,
            'title' => is_scalar($values['title'] ?? null) ? (string) $values['title'] : '',
            'contentfile' => is_scalar($values['contentfile'] ?? null) ? (string) $values['contentfile'] : '',
            'style' => is_scalar($values['style'] ?? null) ? (string) $values['style'] : '',
            'extendedstyle' => is_scalar($values['extendedstyle'] ?? null) ? (string) $values['extendedstyle'] : '',
            'enabled' => is_scalar($values['enabled'] ?? null) ? (string) $values['enabled'] : '',
            'refresh' => is_scalar($values['refresh'] ?? null) ? (int) $values['refresh'] : 0,
        ];
    }
}
