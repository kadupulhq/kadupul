<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** A change refused with a message for the user, and the field it concerns when there is one. */
interface EditRefusal extends \Throwable
{
    public ?string $field { get; }

    /** @var array<string, string|int> translation parameters for the message */
    public array $parameters { get; }
}
