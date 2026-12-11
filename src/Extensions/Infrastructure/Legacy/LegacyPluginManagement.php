<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Legacy;

use Kadupul\Extensions\Application\Port\PluginManagement;
use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Runs the plugin list and plugin changes in the authenticated browser worker,
 * where the native session keeps the list filters and lib/plugins.php loads.
 */
#[AsAlias(PluginManagement::class)]
final readonly class LegacyPluginManagement implements PluginManagement
{
    private const string UNCONFIRMED = 'The plugin list could not be confirmed.';

    public function __construct(private BrowserWorkerRunner $runner, private LegacyConfiguration $configuration) {}

    #[\Override]
    public function catalog(Actor $administrator, PluginListFilters $filters): PluginCatalog
    {
        $result = $this->runner->run('legacy-plugin-list.php', [
            'page_path' => $this->page(),
            'filters' => $filters->values,
            'clear' => $filters->clear,
        ], $administrator->id, 60, false);

        $rows = $result['rows'] ?? null;
        $integrated = $result['integrated'] ?? null;
        $stored = $result['filters'] ?? null;
        $collector = $result['collector'] ?? null;
        $defaultRows = $result['default_rows'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !is_array($integrated) || !array_is_list($integrated)
            || !is_array($stored) || !is_bool($collector) || !is_int($defaultRows)) {
            throw new \RuntimeException(self::UNCONFIRMED);
        }
        $records = array_map(self::record(...), $rows);
        $names = array_map(static fn(mixed $name): string => is_string($name) ? $name : throw new \RuntimeException(self::UNCONFIRMED), $integrated);
        $filterValues = [];
        foreach (PluginListFilters::KEYS as $key) {
            $value = $stored[$key] ?? null;
            if (!is_string($value)) {
                throw new \RuntimeException(self::UNCONFIRMED);
            }
            $filterValues[$key] = $value;
        }

        return new PluginCatalog($records, $collector, $names, $defaultRows, $filterValues);
    }

    #[\Override]
    public function apply(Actor $administrator, PluginAction $action, PluginDirectory $directory): PluginActionResult
    {
        $result = $this->runner->run('legacy-plugin-action.php', [
            'page_path' => $this->page(),
            'action' => $action->value,
            'directory' => $directory->value,
        ], $administrator->id, 120, false, BrowserWorkerMode::Mutation);

        $outcome = $result['outcome'] ?? null;
        $status = $result['plugin_status'] ?? null;
        $showInstalled = $result['show_installed'] ?? null;
        $messages = $result['messages'] ?? null;
        if (!in_array($outcome, PluginActionResult::OUTCOMES, true) || ($status !== null && !is_int($status))
            || !is_bool($showInstalled) || !is_array($messages) || !array_is_list($messages)) {
            throw new \RuntimeException('The plugin action outcome could not be confirmed.');
        }
        $read = [];
        foreach ($messages as $message) {
            if (!is_array($message) || !is_int($message['level'] ?? null) || !is_string($message['text'] ?? null)) {
                throw new \RuntimeException('The plugin action outcome could not be confirmed.');
            }
            $read[] = ['level' => $message['level'], 'text' => $message['text']];
        }

        return new PluginActionResult($outcome, $status, $showInstalled, $read);
    }

    private function page(): string
    {
        $path = $this->configuration->values()['url_path'] ?? '/';

        return rtrim(is_string($path) ? $path : '/', '/') . '/about.php';
    }

    private static function record(mixed $row): PluginRecord
    {
        if (!is_array($row)) {
            throw new \RuntimeException(self::UNCONFIRMED);
        }
        foreach (['directory', 'infoname', 'name', 'author', 'webpage', 'version', 'requires'] as $key) {
            if (!is_string($row[$key] ?? null)) {
                throw new \RuntimeException(self::UNCONFIRMED);
            }
        }
        foreach (['id', 'status', 'remote_status'] as $key) {
            if (!is_int($row[$key] ?? null)) {
                throw new \RuntimeException(self::UNCONFIRMED);
            }
        }
        if (!is_bool($row['has_setup'] ?? null) || !is_bool($row['has_info'] ?? null)) {
            throw new \RuntimeException(self::UNCONFIRMED);
        }

        return new PluginRecord(
            $row['id'],
            $row['directory'],
            $row['infoname'],
            $row['name'],
            $row['status'],
            $row['remote_status'],
            self::optional($row, 'capabilities'),
            $row['author'],
            $row['webpage'],
            $row['version'],
            $row['requires'],
            self::optional($row, 'install_blocker'),
            self::optional($row, 'compatibility'),
            $row['has_setup'],
            $row['has_info'],
        );
    }

    /** @param array<mixed> $row */
    private static function optional(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return $value === null || is_string($value) ? $value : throw new \RuntimeException(self::UNCONFIRMED);
    }
}
