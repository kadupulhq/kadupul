<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

/** Starts an unscheduled discovery of networks, on the collector each network names. */
interface DiscoveryLauncher
{
    public const string STARTED = 'started';
    public const string RUNNING = 'running';
    public const string DISABLED = 'disabled';
    public const string MISSING = 'missing';
    public const string UNREACHABLE = 'unreachable';

    /**
     * A disabled network and one whose discovery is still running are not
     * started, as on the legacy page. A network on a remote Data Collector that
     * did not answer is reported as unreachable. The account's access is
     * rechecked before anything starts.
     *
     * @param non-empty-list<int> $ids ascending and distinct
     * @return array<int, self::STARTED|self::RUNNING|self::DISABLED|self::MISSING|self::UNREACHABLE> each network's outcome, in ID order
     * @throws \Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied when the account lost access
     * @throws \RuntimeException when the outcome could not be confirmed
     */
    public function discover(int $actorId, array $ids, bool $debug): array;
}
