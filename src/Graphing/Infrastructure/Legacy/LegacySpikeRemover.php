<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\SpikeRemovalDenied;
use Kadupul\Graphing\Application\Port\SpikeRemover;
use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the spikekill class in the legacy worker, which rechecks the realm and
 * the graph and keeps rrd_check_path() containment on every file.
 */
#[AsAlias(SpikeRemover::class)]
final readonly class LegacySpikeRemover implements SpikeRemover
{
    public const string MARKER = 'KADUPUL_SPIKE_REMOVAL_RESULT';

    public function __construct(
        // Started from a web request, so not under PHP_BINARY.
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
    ) {}

    #[\Override]
    public function remove(int $actorId, SpikeRemovalRequest $request): string
    {
        // No timeout: stopping the engine between its dump and restore is not safe to retry blind.
        $run = $this->worker->run('legacy-spike-removal.php', self::MARKER, [
            'actor' => $actorId,
            'graph' => $request->localGraphId,
            'method' => $request->method,
            'dryrun' => $request->dryrun,
            'avgnan' => $request->avgnan,
            'outlier_start' => $request->outlierStart,
            'outlier_end' => $request->outlierEnd,
        ], null);
        if (($run['result']['status'] ?? null) === 'denied') {
            throw new SpikeRemovalDenied('Graph access denied');
        }
        if (!$run['ok'] || !is_string($run['result']['results'] ?? null)) {
            throw new \RuntimeException('Spike removal outcome is unknown.');
        }
        return $run['result']['results'];
    }
}
