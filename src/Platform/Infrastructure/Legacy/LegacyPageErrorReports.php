<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\PageErrorReports;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs help.php's report in the authenticated browser worker, which keeps its session debounce. */
#[AsAlias(PageErrorReports::class)]
final readonly class LegacyPageErrorReports implements PageErrorReports
{
    public function __construct(private BrowserWorkerRunner $runner, private InstallationConfiguration $configuration) {}

    #[\Override]
    public function report(Actor $viewer, string $page, int $status): void
    {
        $result = $this->runner->run('legacy-help-error.php', [
            'page_path' => $this->configuration->urlPath() . '/help.php',
            'report_page' => $page,
            'report_status' => $status,
        ], $viewer->id, 30, false);
        if (!is_bool($result['reported'] ?? null)) {
            throw new \RuntimeException('The page error report could not be confirmed.');
        }
    }
}
