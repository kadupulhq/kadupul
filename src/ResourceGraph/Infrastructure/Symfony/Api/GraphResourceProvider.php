<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\GetResource;
use Kadupul\ResourceGraph\Domain\GraphId;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;

/** @implements ProviderInterface<GraphNodeDetail> */
final readonly class GraphResourceProvider implements ProviderInterface
{
    public function __construct(private GetResource $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphNodeDetail
    {
        $query = GraphQuery::from($context, ['includeAliases', ...GraphQuery::TIMES]);
        $id = $uriVariables['resource'] ?? null;
        if (!is_string($id) || !GraphId::Resource->matches($id)) {
            throw new InvalidPageRequest('resource', 'resource is not a valid identifier.');
        }
        $selection = $query->selection();
        $result = GraphApiCall::run(fn() => ($this->query)($id, $selection));

        return GraphViews::nodeDetail($result->resource, $selection->includeAliases, $result->metadata);
    }
}
