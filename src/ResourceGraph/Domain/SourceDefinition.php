<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** A connector instance as an operator declares it. It holds a credential reference, never a credential. */
final readonly class SourceDefinition
{
    /** @param array<string, string> $settings */
    public function __construct(
        public string $name,
        public string $connector,
        public string $scopeId,
        public string $endpoint,
        public string $credentialRef,
        public array $settings,
        public bool $enabled,
    ) {}
}
