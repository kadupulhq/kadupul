<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\Navigation\Application\Port\LinkPreferences;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

/** Keeps a user's link list filters in the legacy per-user settings table. */
final readonly class LegacyLinkPreferences implements LinkPreferences
{
    /** Wires the access check, the database and the legacy configuration. */
    public function __construct(private LinkAccess $access, private DatabaseConnection $database, private LegacyConfiguration $configuration) {}

    /**
     * Returns the stored filters as strings, or null when none are stored or the stored value is not valid.
     *
     * @return array<string, string>|null
     * @throws \Kadupul\Navigation\Application\Query\LinkAccessDenied when the user may not manage links
     */
    public function load(): ?array
    {
        $actor = $this->access->authorize();
        $query = $this->database->get()->prepare("SELECT value FROM settings_user WHERE user_id = ? AND name = 'external_links_filters'");
        $query->execute([$actor->id]);
        $json = $query->fetchColumn();
        if (!is_string($json) || $json === '') {
            return null;
        }
        try {
            $filters = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $allowed = ['rows', 'page', 'filter', 'sort_column', 'sort_direction'];
        if (!is_array($filters) || array_diff(array_keys($filters), $allowed) !== []) {
            return null;
        }
        $loaded = [];
        foreach ($filters as $key => $value) {
            if (!is_string($key) || (!is_int($value) && !is_string($value))) {
                return null;
            }
            $loaded[$key] = (string) $value;
        }
        return $loaded;
    }

    /**
     * Stores the filters in one transaction after rechecking access.
     *
     * @param array<string, mixed> $filters
     * @throws \InvalidArgumentException when a key or value is not allowed
     * @throws \RuntimeException when this is not the primary collector, the tables are not transactional, or the commit is not confirmed
     */
    public function save(array $filters): void
    {
        $allowed = ['rows', 'page', 'filter', 'sort_column', 'sort_direction'];
        if (array_diff(array_keys($filters), $allowed) !== [] || array_any($filters, static fn(mixed $value): bool => !is_int($value) && !is_string($value))) {
            throw new \InvalidArgumentException('Invalid link filter preferences.');
        }
        $db = $this->database->get();
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            if (($this->configuration->values()['collector_id'] ?? null) !== 1) {
                throw new \RuntimeException('Filter preferences require the primary collector.');
            }
            $engines = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            foreach (['settings_user', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'] as $table) {
                $engines->execute([$table]);
                if (strcasecmp((string) $engines->fetchColumn(), 'InnoDB') !== 0) {
                    throw new \RuntimeException('Filter preferences require transactional tables.');
                }
            }
        }
        if ($db->inTransaction() || !$db->beginTransaction()) {
            throw new \RuntimeException('Filter preference transaction unavailable.');
        }
        try {
            $actor = $this->access->authorize();
            $this->access->assertCurrent($actor->id);
            $query = $db->prepare("REPLACE INTO settings_user (user_id, name, value) VALUES (?, 'external_links_filters', ?)");
            $query->execute([$actor->id, json_encode($filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            if (!$db->commit()) {
                throw new \RuntimeException('Filter preference commit was not confirmed.');
            }
        } catch (\Throwable $error) {
            self::rollbackIfActive($db);
            throw $error;
        }
    }

    private static function rollbackIfActive(\PDO $db): void
    {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
