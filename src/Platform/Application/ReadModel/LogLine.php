<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/**
 * One log line as text and links. Identifiers the line names (Device[7],
 * DS[3] and plugin patterns) become links; everything else is plain text.
 */
final readonly class LogLine
{
    public const array CLASSES = ['clogError', 'clogWarning', 'clogSQL', 'clogDebug', 'clogStats', 'odd', 'even'];

    /** @param list<array{text: string, href: ?string}> $segments */
    public function __construct(public string $class, public array $segments) {}
}
