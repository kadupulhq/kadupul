<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Application\Port\RrdCleanerPreferences;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The account's own settings_user row; the caller has already authorized the account. */
#[AsAlias(RrdCleanerPreferences::class)]
final readonly class DbalRrdCleanerPreferences implements RrdCleanerPreferences
{
    private const string NAME = 'rrdcleaner_filters';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    public function load(int $actorId): ?array
    {
        $json = $this->database->fetchOne('SELECT value FROM settings_user WHERE user_id = ? AND name = ?', [$actorId, self::NAME]);
        if (!is_string($json) || $json === '') {
            return null;
        }
        try {
            $filters = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($filters) || !self::valid($filters)) {
            return null;
        }
        $valid = [];
        foreach ($filters as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $valid[$key] = $value;
            }
        }
        return $valid;
    }

    public function save(int $actorId, array $filters): void
    {
        if ($actorId < 1 || !self::valid($filters)) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
        }
        $this->database->executeStatement(
            'REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)',
            [$actorId, self::NAME, json_encode($filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    /** @param array<array-key, mixed> $filters */
    private static function valid(array $filters): bool
    {
        return array_diff(array_keys($filters), RrdCleanerFilters::KEYS) === []
            && array_filter($filters, static fn(mixed $value): bool => !is_string($value)) === [];
    }
}
