<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/** What the utilities_tab and custom_version_info hooks printed for a Technical Support view. */
final readonly class TechnicalSupportExtensions
{
    /** @param array<string, string> $policies */
    public function __construct(public string $tabs = '', public string $versionRows = '', public array $policies = []) {}

    public function isEmpty(): bool
    {
        return $this->tabs === '' && $this->versionRows === '';
    }
}
