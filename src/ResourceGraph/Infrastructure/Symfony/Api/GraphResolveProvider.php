<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\ResourceGraph\Application\Query\ResolveResourcePath;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;

/** @implements ProviderInterface<GraphNodeDetail> */
final readonly class GraphResolveProvider implements ProviderInterface
{
    public function __construct(private ResolveResourcePath $query) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphNodeDetail
    {
        $query = GraphQuery::from($context, ['path', 'includeAliases', ...GraphQuery::TIMES]);
        $path = $query->text('path');
        if ($path === '') {
            throw new InvalidPageRequest('path', 'path is required.');
        }
        $selection = $query->selection();
        $result = GraphApiCall::run(fn() => ($this->query)($path, $selection));

        return GraphViews::nodeDetail($result->resource, $selection->includeAliases, $result->metadata);
    }
}
