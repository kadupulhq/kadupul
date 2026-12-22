<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

/** A bulk action stopped after it had settled some records of the selection. */
final class SelectionPartlyChanged extends \RuntimeException
{
    /**
     * @param list<int> $changed
     * @param list<array{id: int, name: string, message: string}> $skipped the records that it left as they were, each with the reason
     * @param \Throwable $reason what stopped it
     */
    public function __construct(public readonly array $changed, public readonly array $skipped, public readonly \Throwable $reason)
    {
        parent::__construct($reason->getMessage(), 0, $reason);
    }
}
