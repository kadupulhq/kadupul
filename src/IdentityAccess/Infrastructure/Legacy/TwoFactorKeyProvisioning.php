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

    /**
     * Provision from the installation's own include/config.php, read in an
     * isolated scope as the Symfony configuration does, so the installer and
     * the upgrade need no global state. A remote collector ($poller_id > 1)
     * does nothing: the operator copies the primary's key there.
     *
     * @return string '' when nothing is needed or the key exists or was created, otherwise a message for the installer log
     */
    public static function forInstallation(string $installationRoot): string
    {
        $settings = self::settings($installationRoot . '/include/config.php');
        if ($settings === null) {
            return 'WARNING: include/config.php could not be read, so the second-factor key was not created. Create it as the web server account with: php bin/console kadupul:security:two-factor-key generate';
        }
        // The same uncast comparison global.php makes, so whatever it treats as
        // a collector (including a non-numeric value) never creates a key.
        if (isset($settings['poller_id']) && $settings['poller_id'] > 1) {
            return '';
        }

        return self::provision($settings['path_two_factor_key'] ?? null, $installationRoot);
    }

    /** @return string '' when the key exists or was created, otherwise a message for the installer log */
    public static function provision(mixed $configuredPath, string $installationRoot, ?int $effectiveUser = null): string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $file = new TwoFactorKeyFile(
            TwoFactorKeyFile::configuredPath($configuredPath),
            $installationRoot,
            is_string($documentRoot) && $documentRoot !== '' ? $documentRoot : null,
        );
        try {
            if ($file->generate() && TwoFactorKeyFile::runsAsRoot($effectiveUser)) {
                return sprintf('WARNING: The second-factor key %s was created by root; change its owner to the web server account, or second-factor sign-in stays unavailable.', $file->path());
            }

            return '';
        } catch (TwoFactorUnavailable $error) {
            return 'WARNING: ' . $error->getMessage() . ' Second-factor sign-in is unavailable until the key exists; create it as the web server account with: php bin/console kadupul:security:two-factor-key generate';
        }
    }

    /** @return ?array<string, mixed> the variables config.php defines, or null when it is missing */
    private static function settings(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        return (static function (string $__path): array {
            // config.php may write into $config, as it does under global.php.
            $config = [];
            require $__path;
            unset($__path);

            return get_defined_vars();
        })($path);
    }
}
