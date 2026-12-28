<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\Query;

use Kadupul\Extensions\Application\Port\PluginManagement;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Application\ReadModel\PluginListPage;
use Kadupul\Extensions\Application\ReadModel\PluginListRow;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;
use Kadupul\IdentityAccess\Contract\Actor;

/**
 * Filters, sorts and pages the plugin list and decides each row's status text
 * and actions as update_show_current(), format_plugin_row() and
 * plugin_actions() in plugins.php did.
 */
final readonly class ViewPluginList
{
    private const array STATUS_NAMES = [
        0 => 'Not Installed',
        1 => 'Active',
        2 => 'Awaiting Configuration',
        3 => 'Awaiting Upgrade',
        4 => 'Installed',
    ];

    public function __construct(private PluginManagement $plugins) {}

    /** @throws \RuntimeException when the list could not be read */
    public function __invoke(Actor $administrator, PluginListFilters $filters): PluginListPage
    {
        return self::page($this->plugins->catalog($administrator, $filters));
    }

    public static function page(PluginCatalog $catalog): PluginListPage
    {
        $filters = self::effective($catalog->filters);
        $search = $filters['filter'];
        $state = (int) $filters['state'];
        $matching = array_values(array_filter($catalog->records, static fn(PluginRecord $record): bool => self::matches($record, $search, $state)));
        usort($matching, self::comparator($filters['sort_column'], $filters['sort_direction']));

        $perPage = $filters['rows'] === '-1' ? max(1, $catalog->defaultRows) : (int) $filters['rows'];
        $page = (int) $filters['page'];
        $slice = array_slice($matching, ($page - 1) * $perPage, $perPage);
        $ordering = $filters['sort_column'] === 'id';
        $rows = [];
        $first = true;
        foreach ($slice as $index => $record) {
            $next = $slice[$index + 1] ?? null;
            $orders = $ordering && $record->status > 0;
            // plugins.php ended the arrows at a following plugin with an error
            // status or at the end of the page.
            $last = $next === null || $next->status < 0;
            $rows[] = new PluginListRow(
                $record,
                self::status($record->status, $record->compatibility),
                $catalog->collector ? ($record->collectsRemotely() ? self::status($record->remoteStatus, $record->compatibility) : self::text('N/A')) : null,
                self::actions($record, $catalog),
                self::notices($record, $catalog),
                self::parts($record->infoName, $search),
                self::parts($record->description, $search),
                self::webpage($record->webpage),
                self::requires($record->requires),
                $orders,
                $orders && !$first,
                $orders && !$last,
            );
            if ($orders) {
                $first = false;
            }
        }

        return new PluginListPage($rows, count($matching), $page, $perPage, $catalog->defaultRows, $filters, $catalog->collector);
    }

    /**
     * The stored filters with any value the list cannot apply replaced by its
     * default, so a session written by another version still shows the list.
     *
     * @param array<string, string> $stored
     * @return array{rows: string, page: string, filter: string, sort_column: string, sort_direction: string, state: string}
     */
    public static function effective(array $stored): array
    {
        $defaults = ['rows' => '-1', 'page' => '1', 'filter' => '', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'state' => '-99'];
        foreach ($defaults as $key => $default) {
            $value = $stored[$key] ?? null;
            if (is_string($value) && PluginListFilters::accepts($key, $value)) {
                $defaults[$key] = $key === 'sort_direction' ? strtoupper($value) : $value;
            }
        }

        return $defaults;
    }

    private static function matches(PluginRecord $record, string $search, int $state): bool
    {
        if ($search !== '' && mb_stripos($record->description, $search) === false && mb_stripos($record->directory, $search) === false) {
            return false;
        }

        return match ($state) {
            -99 => true,
            -98 => $record->status < 0,
            5 => in_array($record->status, [1, 4], true),
            default => $record->status === $state,
        };
    }

    /** @return \Closure(PluginRecord, PluginRecord): int */
    private static function comparator(string $column, string $direction): \Closure
    {
        // plugins.php rewrote a descending load order to ascending.
        $sign = $direction === 'DESC' && $column !== 'id' ? -1 : 1;

        return static function (PluginRecord $a, PluginRecord $b) use ($column, $sign): int {
            $order = match ($column) {
                'directory' => strcasecmp($a->directory, $b->directory),
                'name' => strcasecmp($a->description, $b->description),
                'status' => $a->status <=> $b->status,
                'author' => strcasecmp($a->author, $b->author),
                'requires' => strcasecmp($a->requires, $b->requires),
                'version' => version_compare($a->version, $b->version),
                default => 0,
            };

            return $order !== 0 ? $sign * $order : $a->id <=> $b->id;
        };
    }

    /** @return array{key: string, parameters: array<string, string>} */
    private static function status(int $status, ?string $compatibility): array
    {
        if ($status === -1) {
            return self::text('Not Compatible, %requirement%', ['%requirement%' => $compatibility ?? '']);
        }

        return self::text(self::STATUS_NAMES[$status] ?? 'Plugin Error');
    }

    /** @return list<PluginAction> */
    private static function actions(PluginRecord $record, PluginCatalog $catalog): array
    {
        $required = in_array($record->status, [1, 3, 4], true) ? $record->requiredBy(...$catalog->records) : null;
        // A collector offers to enable locally a remote plugin that is active on the main but installed and inactive here.
        $remoteEnable = $catalog->collector && $record->collectsRemotely() && $record->remoteStatus === 4 ? [PluginAction::RemoteEnable] : [];

        return match ($record->status) {
            0 => $record->installBlocker === null ? [PluginAction::Install] : [],
            1 => [...($required === null ? [PluginAction::Uninstall] : []), PluginAction::Disable, ...$remoteEnable],
            2 => [PluginAction::Uninstall],
            3 => $required === null ? [PluginAction::Uninstall, PluginAction::Disable] : [PluginAction::Disable],
            4 => [...($required === null ? [PluginAction::Uninstall] : []), PluginAction::Enable],
            default => [],
        };
    }

    /** @return list<array{key: string, parameters: array<string, string>}> */
    private static function notices(PluginRecord $record, PluginCatalog $catalog): array
    {
        $required = in_array($record->status, [1, 3, 4], true) ? $record->requiredBy(...$catalog->records) : null;

        if ($required !== null) {
            return [self::text('Unable to Uninstall.  This Plugin is required by: %plugins%', ['%plugins%' => $required])];
        }

        return match ($record->status) {
            0 => $record->installBlocker === null ? [] : [self::text('Unable to Install Plugin: %reason%', ['%reason%' => ucfirst(trim($record->installBlocker))])],
            1, 2, 4 => [],
            -5 => [self::text('Plugin directory is missing!')],
            -4 => [self::text('Plugin is not compatible (Pre-1.x)')],
            -3 => [self::text('Plugin directories cannot include spaces')],
            -2 => [self::text("Plugin directory is not correct.  Should be '%expected%' but is '%actual%'", ['%expected%' => strtolower($record->infoName), '%actual%' => $record->directory])],
            default => match (true) {
                !$record->hasSetup => [self::text("Plugin directory '%directory%' is missing setup.php", ['%directory%' => $record->directory])],
                !$record->hasInfo => [self::text('Plugin is lacking an INFO file')],
                // plugins.php compared the description, not the directory, here.
                in_array($record->description, $catalog->integrated, true) => [self::text('Plugin is integrated into Kadupul core')],
                $record->status === 3 => [],
                default => [self::text('Plugin is not compatible')],
            },
        };
    }

    /** @return list<array{text: string, match: bool}> */
    private static function parts(string $value, string $search): array
    {
        if ($value === '') {
            return [];
        }
        if ($search === '') {
            return [['text' => $value, 'match' => false]];
        }
        $pieces = preg_split('/(' . preg_quote($search, '/') . ')/iu', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($pieces === false) {
            return [['text' => $value, 'match' => false]];
        }
        $parts = [];
        foreach ($pieces as $index => $piece) {
            if ($piece !== '') {
                $parts[] = ['text' => $piece, 'match' => $index % 2 === 1];
            }
        }

        return $parts;
    }

    private static function webpage(string $url): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    private static function requires(string $requires): string
    {
        if ($requires === '') {
            return '';
        }

        return implode(', ', array_map(ucfirst(...), explode(' ', $requires)));
    }

    /**
     * @param array<string, string> $parameters
     * @return array{key: string, parameters: array<string, string>}
     */
    private static function text(string $key, array $parameters = []): array
    {
        return ['key' => $key, 'parameters' => $parameters];
    }
}
