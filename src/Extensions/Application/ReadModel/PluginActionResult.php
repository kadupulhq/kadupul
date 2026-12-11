<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\ReadModel;

/** What one plugin action did, read back after lib/plugins.php returned. */
final readonly class PluginActionResult
{
    public const string DONE = 'done';
    /** The installation was refused by its dependency or compatibility check before any plugin code ran. */
    public const string REFUSED = 'refused';
    /** plugin_config does not record the plugin, so the action did nothing, as plugins.php did. */
    public const string UNKNOWN = 'unknown';
    /** The plugin is built into Kadupul, so its load order cannot change. */
    public const string INTEGRATED = 'integrated';
    /** lib/plugins.php or the plugin reported that the action failed; plugin code may have changed state. */
    public const string FAILED = 'failed';
    /** Collector plugin status changes only on a Remote Data Collector, so nothing was written. */
    public const string NOT_COLLECTOR = 'not_collector';
    public const array OUTCOMES = [self::DONE, self::REFUSED, self::UNKNOWN, self::INTEGRATED, self::FAILED, self::NOT_COLLECTOR];

    /**
     * @param int|null $status plugin_config.status after the action, or null when no row remains
     * @param list<array{level: int, text: string}> $messages messages lib/plugins.php or the plugin raised
     */
    public function __construct(
        public string $outcome,
        public ?int $status,
        public bool $showInstalled,
        public array $messages,
    ) {}
}
