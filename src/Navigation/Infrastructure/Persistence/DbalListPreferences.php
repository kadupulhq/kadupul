<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Port\ListPreferences;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\JsonFilterPreferences;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Keeps a user's administration list filters in the per-user settings table, one row per list. */
#[AsAlias(ListPreferences::class)]
final readonly class DbalListPreferences implements ListPreferences
{
    /** Wires the console actor, the screen access check and the shared filter preference storage. */
    public function __construct(
        private ConsoleAccess $console,
        private AdministrationListAccess $access,
        private JsonFilterPreferences $preferences,
        private LegacyConfiguration $configuration,
    ) {}

    public function load(ListScreen $screen): ?array
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new AdministrationListDenied(true);
        }

        return $this->preferences->load(
            $actor->id,
            self::name($screen),
            self::keys($screen),
            static fn(array $filters) => ListFilters::fromQuery($screen, $filters),
        );
    }

    public function save(ListScreen $screen, array $filters): void
    {
        ListFilters::fromQuery($screen, $filters);
        // The legacy settings table belongs to the primary collector; a remote collector's view just is not remembered.
        if (($this->configuration->values()['collector_id'] ?? null) !== 1) {
            return;
        }
        $this->preferences->save(self::name($screen), $filters, self::keys($screen), 'Invalid list filters.', function () use ($screen): int {
            $actor = $this->console->consoleActor();
            if ($actor === null) {
                throw new AdministrationListDenied(true);
            }
            $this->access->assertCurrent($screen, $actor->id);

            return $actor->id;
        });
    }

    /** The settings_user name; the column holds 50 characters. */
    private static function name(ListScreen $screen): string
    {
        return 'list_filters_' . str_replace('-', '_', $screen->value);
    }

    /** @return list<string> */
    private static function keys(ListScreen $screen): array
    {
        return ['filter', 'rows', 'page', 'sort_column', 'sort_direction', ...array_keys($screen->extraFilters())];
    }
}
