<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataSourceRepairer;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs dsdebug_apply_repair() in the legacy worker; a worker that does not report is an unknown outcome. */
#[AsAlias(DataSourceRepairer::class)]
final readonly class LegacyDataSourceRepairer implements DataSourceRepairer
{
    public const string MARKER = 'KADUPUL_DATA_SOURCE_REPAIR_RESULT';

    public function __construct(private LegacyWorkerRunner $worker) {}

    #[\Override]
    public function repair(int $dataSourceId): bool
    {
        // Bounded: each tune command is a short local rrdtool run.
        // The worker runs inside the store's write transaction; a budget under
        // InnoDB's default 50 second lock wait keeps other writers from timing out.
        $run = $this->worker->run('legacy-data-source-repair.php', self::MARKER, ['data_source' => $dataSourceId], 30.0);
        if (!$run['ok'] || ($run['result']['status'] ?? null) !== 'ok' || !is_bool($run['result']['repaired'] ?? null)) {
            throw new \RuntimeException('Data Source repair outcome is unknown.');
        }

        return $run['result']['repaired'];
    }
}
