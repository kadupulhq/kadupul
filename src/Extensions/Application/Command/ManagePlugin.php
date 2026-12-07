<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\Command;

use Kadupul\Extensions\Application\Port\PluginManagement;
use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\IdentityAccess\Contract\Actor;

/** Installs, uninstalls, enables, disables or reorders one plugin. */
final readonly class ManagePlugin
{
    public function __construct(private PluginManagement $plugins) {}

    /**
     * The caller has admitted Plugin Management and verified the CSRF token.
     *
     * @throws \RuntimeException when the worker refused, never started or failed; its type says which
     */
    public function __invoke(Actor $administrator, PluginAction $action, PluginDirectory $directory): PluginActionResult
    {
        return $this->plugins->apply($administrator, $action, $directory);
    }
}
