<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Application\ReadModel\ExportedTemplate;
use Kadupul\Platform\Application\ReadModel\ImportOutcome;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Application\ReadModel\PackageFileDiff;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;

/**
 * Runs lib/export.php and lib/import.php. Each call rechecks the account and
 * its realm before it reads or writes, so a revocation after the page opened
 * still refuses.
 */
interface TemplateExchangeWorker
{
    /** @throws TemplateExchangeDenied|\RuntimeException */
    public function export(int $actorId, ExportType $type, int $id, bool $dependencies): ExportedTemplate;

    /**
     * @param string $path a staged file; packages are already verified
     * @throws TemplateExchangeDenied|\RuntimeException
     * @throws \InvalidArgumentException when the worker refuses the request
     */
    public function preview(int $actorId, ImportKind $kind, string $path, ImportOptions $options): ImportPreview;

    /**
     * @param list<string> $hashes templates to import, none for all
     * @param list<string> $files package files to write, none for all
     * @throws TemplateExchangeDenied|\RuntimeException
     */
    public function import(int $actorId, ImportKind $kind, string $path, ImportOptions $options, array $hashes, array $files): ImportOutcome;

    /**
     * @throws TemplateExchangeDenied|\RuntimeException
     * @throws \InvalidArgumentException when the file is not one the package carries
     */
    public function packageFileDiff(int $actorId, string $path, string $file): PackageFileDiff;
}
