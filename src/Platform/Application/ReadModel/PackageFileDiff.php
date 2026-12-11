<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * Line differences between an installed file and its package copy, as
 * phpdiff opcode groups. A missing side has no lines.
 */
final readonly class PackageFileDiff
{
    /**
     * @param list<list<array{tag: string, old: list<string>, new: list<string>}>> $groups
     */
    public function __construct(public string $file, public bool $installed, public bool $packaged, public array $groups) {}
}
