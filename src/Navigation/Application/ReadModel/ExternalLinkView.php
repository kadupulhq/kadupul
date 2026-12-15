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
 * URL that failed validation, or a content page served by the native renderer.
 */
final readonly class ExternalLinkView
{
    public const string FRAME = 'frame';
    public const string BLOCKED = 'blocked';
    public const string CONTENT = 'content';

    public function __construct(public ExternalLink $link, public string $kind) {}
}
