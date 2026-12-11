<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\SpikeRemovalRequest;

/** Runs the spikekill engine on every RRD file behind one graph. */
interface SpikeRemover
{
    /**
     * @return string the engine's HTML report for the graph's last data source, or '' when none was processed
     * @throws SpikeRemovalDenied when the account may no longer remove spikes or see the graph
     * @throws SpikeRemovalNotStarted when the engine could not be started; nothing changed
     * @throws \RuntimeException when the outcome is unknown
     */
    public function remove(int $actorId, SpikeRemovalRequest $request): string;
}
