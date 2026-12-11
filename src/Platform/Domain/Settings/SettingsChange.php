<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * What one settings save would do. A change with errors writes nothing; the
 * codes are settings.php's raise_message() IDs, plus INTERVAL for the poller
 * interval rule the legacy page enforced only in the browser.
 */
final readonly class SettingsChange
{
    public const int INPUT = 3;
    public const int PASSWORDS = 4;
    public const int DIRECTORY = 8;
    public const int LOG_EXTENSION = 9;
    public const int FILE = 36;
    public const string INTERVAL = 'interval';

    /**
     * @param list<array{name: string, value: string, local: bool}> $writes rows for the settings table; local rows
     *     stay on this collector's own database and are never replicated
     * @param list<int|string> $errors
     * @param list<string> $invalid the request names the errors point at
     */
    public function __construct(
        public array $writes,
        public array $errors,
        public array $invalid,
        public bool $clearAuthCache,
        public ?int $templateUser,
    ) {}

    public function valid(): bool
    {
        return $this->errors === [];
    }

    /** @return list<array{name: string, value: string}> the rows every remote collector receives */
    public function replicated(): array
    {
        $rows = [];
        foreach ($this->writes as $write) {
            if (!$write['local']) {
                $rows[] = ['name' => $write['name'], 'value' => $write['value']];
            }
        }

        return $rows;
    }
}
