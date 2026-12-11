<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * The import result. $messages are English msgids, in the shipped gettext
 * catalog, of lib/import.php messages explaining a failure; $files maps
 * package file names to write status.
 */
final readonly class ImportOutcome
{
    /**
     * @param list<string> $messages
     * @param array<string, string> $files
     */
    public function __construct(public bool $succeeded, public array $messages = [], public array $files = []) {}
}
