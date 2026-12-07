<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

final readonly class HelpPageLocation
{
    /** @param string|null $location null when the page is not installed and only local help is allowed */
    public function __construct(public string $page, public ?string $location) {}
}
