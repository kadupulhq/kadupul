<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * What an import would change. Every string is plain text for escaping by the
 * template; nothing here is markup.
 */
final readonly class ImportPreview
{
    public const array STATUSES = ['new', 'updated', 'unchanged', 'damaged'];

    /**
     * @param list<array{hash: string, type: string, name: string, status: string, met: int, unmet: int, differences: list<string>, orphans: list<string>}> $templates
     * @param list<array{name: string, statuses: list<string>}> $files package files with their preview statuses
     * @param array{name: string, author: string, homepage: string, email: string, version: string, copyright: string, class: string}|null $package
     * @param list<string> $messages why a template file did not validate
     */
    public function __construct(
        public array $templates,
        public array $files = [],
        public ?array $package = null,
        public array $messages = [],
    ) {}
}
