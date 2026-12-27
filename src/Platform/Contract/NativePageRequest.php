<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract;

/** Route and trusted attributes supplied by an admitted PHP entry point. */
final readonly class NativePageRequest
{
    /** @param array<string, object|int|string|bool> $attributes */
    public function __construct(
        public string $path,
        public array $attributes,
        public ?string $locale = null,
        public bool $throwOnDatabaseError = false,
    ) {}
}
