<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Domain;

/**
 * The fields pollers.php saved for a Data Collector. The primary collector
 * (id 1) saves only the common fields; a remote collector also saves its
 * sync interval and remote database connection. A null password keeps the
 * stored one, because the editor never shows it.
 */
final readonly class CollectorChange
{
    /** Columns every collector saves. */
    public const array COMMON = ['name', 'hostname', 'timezone', 'notes', 'processes', 'threads'];

    /** Columns only a remote collector saves; dbpass is handled separately. */
    public const array REMOTE = ['sync_interval', 'dbdefault', 'dbhost', 'dbuser', 'dbport', 'dbretries', 'dbssl', 'dbsslkey', 'dbsslcert', 'dbsslca'];

    /** poller.dbpass is varchar(64). */
    public const int PASSWORD_LENGTH = 64;

    /**
     * @param array<string, int|string> $settings the COMMON columns, plus the REMOTE ones for a remote collector
     */
    public function __construct(
        public array $settings,
        #[\SensitiveParameter]
        public ?string $password,
    ) {
        if (array_diff(self::COMMON, array_keys($settings)) !== [] || array_diff(array_keys($settings), [...self::COMMON, ...self::REMOTE]) !== []) {
            throw new \InvalidArgumentException('Invalid Data Collector settings.');
        }
        if ($password !== null && strlen($password) > self::PASSWORD_LENGTH) {
            throw new \InvalidArgumentException('Invalid Data Collector settings.');
        }
    }

    public function isRemote(): bool
    {
        return array_key_exists('dbhost', $this->settings);
    }

    /** @return array<string, int|string> the columns to write, with the password only when a new one was entered */
    public function columns(): array
    {
        return $this->settings + ($this->isRemote() && $this->password !== null ? ['dbpass' => $this->password] : []);
    }
}
