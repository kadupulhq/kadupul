<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

use Kadupul\Platform\Domain\Utilities\UtilityOperation;

/**
 * One row of the System Utilities menu, as utilities.php printed it after the
 * utilities_array hook. A null href means the link was not a page of this
 * installation or an http(s) URL, so it is shown as text.
 */
final readonly class UtilityMenuEntry
{
    public function __construct(
        public string $title,
        public string $description,
        public ?string $href,
        public bool $post,
        public ?UtilityOperation $operation = null,
        public string $note = '',
        public string $noteClass = '',
        public bool $local = true,
    ) {}
}
