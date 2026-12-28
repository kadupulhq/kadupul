<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/** Asks the configured command-line PHP which extensions and settings it has. */
final readonly class PhpCliCheck
{
    public function __construct(
        private string $projectDir,
        private LegacyCommandOutput $commands = new LegacyCommandOutput(),
    ) {}

    /** The path comes from the settings table, so only a PHP executable may run. */
    public static function accepts(string $binary): bool
    {
        return $binary !== '' && is_executable($binary)
            && preg_match('/\Aphp[0-9.]*(?:-cgi|-fpm)?(?:\.exe)?\z/i', basename($binary)) === 1;
    }

    /**
     * @param string $section extensions, recommends or optionals
     * @return array<array-key, mixed>|null null when the script printed no JSON object
     */
    public function report(string $binary, string $section): ?array
    {
        $lines = $this->commands->linesFromArguments([$binary, '-q', $this->projectDir . '/install/cli_check.php', $section]);
        $report = json_decode(implode("\n", $lines), true);

        return is_array($report) ? $report : null;
    }
}
