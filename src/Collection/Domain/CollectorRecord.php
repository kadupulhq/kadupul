<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Domain;

/**
 * A Data Collector as its editor and confirmation pages show it. The stored
 * database password is deliberately absent: only whether one is set.
 */
final readonly class CollectorRecord
{
    /** Columns the revision covers: what the editor and bulk actions change, not the polling statistics. */
    public const array REVISION_COLUMNS = ['id', 'disabled', 'name', 'hostname', 'timezone', 'notes', 'processes', 'threads', 'sync_interval',
        'dbdefault', 'dbhost', 'dbuser', 'dbpass', 'dbport', 'dbretries', 'dbssl', 'dbsslkey', 'dbsslcert', 'dbsslca'];

    /** @param array<string, int|string> $settings CollectorChange::COMMON and CollectorChange::REMOTE values */
    public function __construct(
        public int $id,
        public bool $disabled,
        public array $settings,
        public bool $hasPassword,
        public string $revision,
    ) {}

    public function isPrimary(): bool
    {
        return $this->id === CollectorId::PRIMARY_ID;
    }

    public function name(): string
    {
        return (string) ($this->settings['name'] ?? '');
    }

    /**
     * An HMAC of the editable columns, so a stale form or confirmation is
     * refused without showing the stored password in the page.
     *
     * @param array<string, mixed> $row
     */
    public static function revisionOf(#[\SensitiveParameter] array $row, #[\SensitiveParameter] string $key): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null && !is_scalar($value)) {
                throw new \UnexpectedValueException('The Data Collector row is incomplete.');
            }
            $values[] = $value === null ? null : (string) $value;
        }
        return hash_hmac('sha256', "collector-v1\0" . json_encode($values, JSON_THROW_ON_ERROR), $key);
    }
}
