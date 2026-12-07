<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\ReadModel;

use Kadupul\Navigation\Domain\ExternalLink;

/**
 * What a link page shows: a sandboxed frame for a valid URL, a refusal for a
 * URL that failed validation, a content file's output, or a missing file.
 */
final readonly class ExternalLinkView
{
    public const string FRAME = 'frame';
    public const string BLOCKED = 'blocked';
    public const string CONTENT = 'content';
    public const string MISSING = 'missing';

    public function __construct(public ExternalLink $link, public string $kind, public ?string $html = null) {}
}
