<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\GetScope;
use Kadupul\ResourceGraph\Domain\GraphId;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;

/** @implements ProviderInterface<GraphScopeDetail> */
final readonly class GraphScopeProvider implements ProviderInterface
{
    public function __construct(private GetScope $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphScopeDetail
    {
        $query = GraphQuery::from($context, GraphQuery::TIMES);
        $id = $uriVariables['scope'] ?? null;
        if (!is_string($id) || !GraphId::Scope->matches($id)) {
            throw new InvalidPageRequest('scope', 'scope is not a valid identifier.');
        }
        $selection = $query->selection();
        $result = GraphApiCall::run(fn() => ($this->query)($id, $selection));

        return GraphViews::scopeDetail($result->scope, $result->metadata);
    }
}
