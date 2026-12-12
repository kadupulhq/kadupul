<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/** Builds the key file from $path_two_factor_key and the served document root. */
final readonly class TwoFactorKeyFileFactory
{
    public function __construct(
        private LegacyConfiguration $configuration,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        private RequestStack $requests,
    ) {}

    public function create(): TwoFactorKeyFile
    {
        $documentRoot = $this->requests->getMainRequest()?->server->get('DOCUMENT_ROOT');

        return new TwoFactorKeyFile(
            TwoFactorKeyFile::configuredPath($this->configuration->values()['path_two_factor_key'] ?? null),
            $this->projectDir,
            is_string($documentRoot) && $documentRoot !== '' ? $documentRoot : null,
        );
    }
}
