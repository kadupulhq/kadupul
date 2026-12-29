<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Application\ReadModel;

/**
 * Some rows of a list, and whether more follow.
 *
 * @template T
 */
final readonly class ListWindow
{
    /** @param list<T> $rows */
    private function __construct(public array $rows, public bool $hasNext) {}

    /**
     * @template R
     * @param list<R> $rows one row more than $limit when more follow
     * @return self<R>
     */
    public static function of(array $rows, int $limit): self
    {
        return new self(array_slice($rows, 0, $limit), count($rows) > $limit);
    }
}
