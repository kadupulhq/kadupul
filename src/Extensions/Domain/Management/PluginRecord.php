<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Domain\Management;

/**
 * One row of the plugin list: a plugin_config record merged with the INFO file
 * found under plugins/, as plugins_load_temp_table() built it.
 */
final readonly class PluginRecord
{
    public function __construct(
        public int $id,
        public string $directory,
        public string $infoName,
        public string $description,
        public int $status,
        public int $remoteStatus,
        public ?string $capabilities,
        public string $author,
        public string $webpage,
        public string $version,
        public string $requires,
        /** api_plugin_can_install()'s reason, for a plugin that is not installed. */
        public ?string $installBlocker,
        /** plugin_is_compatible()'s requirement text, for an incompatible plugin. */
        public ?string $compatibility,
        public bool $hasSetup,
        public bool $hasInfo,
    ) {}

    /** Whether the plugin runs on remote collectors, as its INFO capabilities declare. */
    public function collectsRemotely(): bool
    {
        return $this->capabilities !== null
            && (str_contains($this->capabilities, 'remote_collect:1') || str_contains($this->capabilities, 'remote_poller:1'));
    }

    /** The recorded plugins whose INFO requires this one and that are active or installed. */
    public function requiredBy(PluginRecord ...$others): ?string
    {
        $names = [];
        foreach ($others as $other) {
            // plugin_required_for_others() matched `requires LIKE '%directory%'`.
            if (in_array($other->status, [1, 4], true) && $this->directory !== '' && stripos($other->requires, $this->directory) !== false) {
                $names[] = ucfirst($other->directory);
            }
        }

        return $names === [] ? null : implode(', ', $names);
    }
}
