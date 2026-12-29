<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Graphing\Application\Query\FindVisibleGraph;
use Kadupul\Graphing\Application\Query\GraphViewDenied;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<Graph> */
final readonly class GraphProvider implements ProviderInterface
{
    public function __construct(private FindVisibleGraph $graphs) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Graph
    {
        $id = $uriVariables['graph'] ?? null;
        try {
            $graph = is_numeric($id) ? ($this->graphs)((int) $id) : null;
        } catch (GraphViewDenied $error) {
            throw new HttpException($error->unauthenticated ? 401 : 403, previous: $error);
        }

        return $graph === null ? null : Graph::from($graph);
    }
}
