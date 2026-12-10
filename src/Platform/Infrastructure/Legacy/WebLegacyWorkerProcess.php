<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Contract\LegacyWorkerNotStarted;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs a bin/legacy-*.php worker from a web request. Under a web SAPI
 * PHP_BINARY names the server, so the worker runs under the configured CLI
 * interpreter (path_php_binary), as the other web-started workers do.
 */
#[AsAlias('kadupul.web_legacy_worker')]
final readonly class WebLegacyWorkerProcess implements LegacyWorkerRunner
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

    /** @throws LegacyWorkerNotStarted when the configured interpreter is missing; nothing has run */
    #[\Override]
    public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
    {
        $configured = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $binary = realpath($binary);
        if ($binary === false || !is_file($binary) || !is_executable($binary)) {
            throw new LegacyWorkerNotStarted('The configured PHP interpreter is unavailable.');
        }

        return (new LegacyWorkerProcess($this->projectDir, $binary))->run($script, $marker, $command, $timeout, $progress);
    }
}
