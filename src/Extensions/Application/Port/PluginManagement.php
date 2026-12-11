<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\Port;

use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\IdentityAccess\Contract\Actor;

/** Reads the plugin list and changes plugins through lib/plugins.php, which runs the plugins' own setup.php code. */
interface PluginManagement
{
    /**
     * Stores the requested filters in the session and returns every listed
     * plugin with the filters now in effect.
     *
     * @throws \RuntimeException when the list could not be read or confirmed
     */
    public function catalog(Actor $administrator, PluginListFilters $filters): PluginCatalog;

    /**
     * Runs one action. The caller has authorized the actor and checked the form's
     * CSRF token on a POST.
     *
     * @throws \RuntimeException when the worker failed after it may have started
     *                           the plugin's code, so the outcome is unknown
     */
    public function apply(Actor $administrator, PluginAction $action, PluginDirectory $directory): PluginActionResult;
}
