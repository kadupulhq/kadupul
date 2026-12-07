<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Legacy;

use Kadupul\Collection\Application\Port\CollectorSynchronizer;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Runs bin/legacy-collector-sync.php, which keeps replicate_out() and its
 * remote connections behind the legacy boundary. Each collector's outcome is
 * reported separately: a replication cannot be rolled back.
 */
#[AsAlias(CollectorSynchronizer::class)]
final readonly class LegacyCollectorSynchronizer implements CollectorSynchronizer
{
    public const string MARKER = 'KADUPUL_COLLECTOR_SYNC_RESULT';
    /** pollers.php raised its time limit to 900 seconds for a full sync. */
    public const float TIMEOUT = 900.0;

    public function __construct(private LegacyWorkerRunner $worker) {}

    public function synchronize(int $actorId, array $ids): array
    {
        $run = $this->worker->run('legacy-collector-sync.php', self::MARKER, ['actor' => $actorId, 'ids' => $ids], self::TIMEOUT);
        $result = $run['result'];
        $lists = [];
        foreach (['synchronized', 'failed', 'skipped'] as $key) {
            $list = $result[$key] ?? null;
            if (!is_array($list) || !array_is_list($list)) {
                throw new \RuntimeException('The synchronization outcome is unknown.');
            }
            $lists[$key] = [];
            foreach ($list as $id) {
                if (!is_int($id) || !in_array($id, $ids, true)) {
                    throw new \RuntimeException('The synchronization outcome is unknown.');
                }
                $lists[$key][] = $id;
            }
        }
        if (($result['status'] ?? null) !== 'ok' || !$run['ok']) {
            throw new \RuntimeException(($result['status'] ?? null) === 'not_primary'
                ? 'Data Collector synchronization must be initiated from the main Kadupul server.'
                : 'The synchronization outcome is unknown.');
        }
        return ['synchronized' => $lists['synchronized'], 'failed' => $lists['failed'], 'skipped' => $lists['skipped']];
    }
}
