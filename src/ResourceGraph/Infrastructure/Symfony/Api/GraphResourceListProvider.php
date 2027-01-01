<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\ListResources;
use Kadupul\ResourceGraph\Domain\GraphId;
use Kadupul\ResourceGraph\Domain\Resource;
use Kadupul\ResourceGraph\Domain\ResourceFilter;

/** @implements ProviderInterface<GraphNodeList> */
final readonly class GraphResourceListProvider implements ProviderInterface
{
    public function __construct(private ListResources $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphNodeList
    {
        $query = GraphQuery::from($context, ['type', 'scope', 'parent', 'includeDescendantScopes', 'includeAliases', 'pageSize', 'pageToken', ...GraphQuery::TIMES]);
        $filter = new ResourceFilter(
            $query->type(),
            $query->id('scope', GraphId::Scope, 'scopes'),
            $query->flag('includeDescendantScopes'),
            $query->id('parent', GraphId::Resource, 'resources'),
        );
        $cursor = $query->page();
        $selection = $query->selection();
        $page = GraphApiCall::run(fn() => ($this->query)($filter, $cursor, $selection), $cursor->token !== '');

        return new GraphNodeList(
            array_map(static fn(Resource $resource): GraphNode => GraphViews::node($resource, $selection->includeAliases), $page->resources),
            $page->nextPageToken === '' ? null : $page->nextPageToken,
            GraphViews::metadata($page->metadata),
        );
    }
}
