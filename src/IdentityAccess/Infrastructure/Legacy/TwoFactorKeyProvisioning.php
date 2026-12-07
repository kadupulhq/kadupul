<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;

/**
 * Creates the second-factor key file during installation and upgrade, on the
 * primary only, when none exists. A failure is reported, not fatal: without
 * the key the second factor fails closed, and the operator creates the key
 * with the console command the message names.
 */
final class TwoFactorKeyProvisioning
{
    private function __construct() {}

    /** @return string '' when the key exists or was created, otherwise a message for the installer log */
    public static function provision(mixed $configuredPath, string $installationRoot): string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $file = new TwoFactorKeyFile(
            TwoFactorKeyFile::configuredPath($configuredPath),
            $installationRoot,
            is_string($documentRoot) && $documentRoot !== '' ? $documentRoot : null,
        );
        try {
            if ($file->generate() && function_exists('posix_geteuid') && posix_geteuid() === 0) {
                return sprintf('WARNING: The second-factor key %s was created by root; change its owner to the web server account, or second-factor sign-in stays unavailable.', $file->path());
            }

            return '';
        } catch (TwoFactorUnavailable $error) {
            return 'WARNING: ' . $error->getMessage() . ' Second-factor sign-in is unavailable until the key exists; create it as the web server account with: php bin/console kadupul:security:two-factor-key generate';
        }
    }
}
