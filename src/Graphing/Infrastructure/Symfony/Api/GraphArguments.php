<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;

/** The arguments of the get_graph tool. */
final readonly class GraphArguments
{
    public function __construct(
        #[ApiProperty(description: 'The number in its name, such as 7 for graphs/7.', jsonSchemaContext: ['minimum' => 1, 'maximum' => 4294967295])]
        public int $graph,
    ) {}
}
