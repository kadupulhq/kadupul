<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Query;

/**
 * A save or bulk action refused for reasons the operator can correct. Each
 * reason is an untranslated message with its placeholders, so several can
 * be shown together as pollers.php raised them.
 */
final class CollectorRefused extends \InvalidArgumentException
{
    /** @param non-empty-list<array{string, array<string, string>}> $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct($reasons[0][0]);
    }
}
