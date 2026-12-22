<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Values of a new graph that its data inputs refuse. Nothing was created, and
 * the same values can be asked for again.
 */
final class GraphValuesRejected extends \DomainException
{
    /**
     * @param list<array{key: string, label: string, kind: string, value: string, choices: array<int|string, string>, max_length: ?int, stored: bool}> $prompts
     *     what was asked for, with the answers; a credential comes without its answer
     * @param list<string> $refused the keys of the refused ones
     * @param list<string> $retype the keys of the credentials that were answered or refused, and have to be typed again
     */
    public function __construct(
        string $message,
        public readonly array $prompts,
        public readonly array $refused,
        public readonly array $retype,
    ) {
        parent::__construct($message);
    }
}
