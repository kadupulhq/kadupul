<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Graphing\Application\Query\GraphViewDenied;
use Kadupul\Graphing\Application\Query\ListVisibleGraphs;
use Kadupul\Platform\Contract\Api\ListRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<GraphList> */
final readonly class GraphListProvider implements ProviderInterface
{
    public function __construct(private ListVisibleGraphs $graphs) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GraphList
    {
        $request = $context['request'] ?? null;
        $list = ListRequest::fromRequest('graphs', $request instanceof Request ? $request->query->all() : [], $context['mcp_data'] ?? null, ['query', 'device']);
        try {
            $page = ($this->graphs)($list->filter('query'), $list->resourceId('device', 'devices'), $list->window->offset, $list->window->limit);
        } catch (GraphViewDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }

        return new GraphList(array_map(Graph::from(...), $page->graphs), $list->window->next($page->hasNext));
    }
}
