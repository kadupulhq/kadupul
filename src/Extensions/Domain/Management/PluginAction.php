<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Domain\Management;

/** The plugins.php `mode` values that change a plugin. Each runs the matching lib/plugins.php function. */
enum PluginAction: string
{
    case Install = 'install';
    case Uninstall = 'uninstall';
    case Enable = 'enable';
    case Disable = 'disable';
    case MoveUp = 'moveup';
    case MoveDown = 'movedown';
    case RemoteEnable = 'remote_enable';
    case RemoteDisable = 'remote_disable';

    /** Uninstalling removes the plugin's data and settings, so it is confirmed on its own page first. */
    public function needsConfirmation(): bool
    {
        return $this === self::Uninstall;
    }
}
