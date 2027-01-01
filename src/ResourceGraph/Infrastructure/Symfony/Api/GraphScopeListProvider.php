<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\ListScopes;
use Kadupul\ResourceGraph\Domain\GraphId;

/** @implements ProviderInterface<GraphScopeList> */
final readonly class GraphScopeListProvider implements ProviderInterface
{
    public function __construct(private ListScopes $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphScopeList
    {
        $query = GraphQuery::from($context, ['parent', 'pageSize', 'pageToken', ...GraphQuery::TIMES]);
        $parent = $query->id('parent', GraphId::Scope, 'scopes');
        $cursor = $query->page();
        $selection = $query->selection();
        $page = GraphApiCall::run(fn() => ($this->query)($parent, $cursor, $selection), $cursor->token !== '');

        return new GraphScopeList(
            array_map(GraphViews::scope(...), $page->scopes),
            $page->nextPageToken === '' ? null : $page->nextPageToken,
            GraphViews::metadata($page->metadata),
        );
    }
}
