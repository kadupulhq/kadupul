<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\ListResourceTypes;

/** @implements ProviderInterface<GraphResourceTypeList> */
final readonly class GraphResourceTypesProvider implements ProviderInterface
{
    public function __construct(private ListResourceTypes $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphResourceTypeList
    {
        GraphQuery::from($context, []);

        $catalog = GraphApiCall::run(fn() => ($this->query)());

        return new GraphResourceTypeList(array_map(GraphViews::resourceType(...), $catalog->types), GraphViews::metadata($catalog->metadata));
    }
}
