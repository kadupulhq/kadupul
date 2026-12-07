<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\UtilityMaintenance;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs a maintenance action in bin/legacy-utilities-maintenance.php, the one writer for each. */
#[AsAlias(UtilityMaintenance::class)]
final readonly class LegacyUtilityMaintenance implements UtilityMaintenance
{
    public function __construct(private BrowserWorkerRunner $runner, private InstallationConfiguration $configuration) {}

    public function run(int $actorId, UtilityOperation $operation): void
    {
        try {
            $result = $this->runner->run('legacy-utilities-maintenance.php', [
                'page_path' => $this->configuration->urlPath() . '/utilities.php',
                'operation' => $operation->value,
            ], $actorId, $operation->timeout(), false, BrowserWorkerMode::Mutation);
        } catch (BrowserWorkerDenied) {
            throw new RrdCheckAccessDenied(false);
        }
        if (($result['outcome'] ?? null) !== 'done') {
            throw new \RuntimeException('The maintenance outcome could not be confirmed.');
        }
    }
}
