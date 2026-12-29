<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\McpTool;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;

/** The graph operations of the REST API and the tools of the MCP server (ADR 0016). */
#[ApiResource(
    shortName: 'Graph',
    operations: [
        new Get(
            uriTemplate: '/graphs',
            uriVariables: [],
            name: 'api_graphs_list',
            output: GraphList::class,
            provider: GraphListProvider::class,
            openapi: new Operation(
                operationId: 'listGraphs',
                summary: 'List the graphs the account may view, by display name.',
                parameters: [
                    new Parameter('query', 'query', 'Text in the display name.', schema: ['type' => 'string', 'maxLength' => 200]),
                    new Parameter('device', 'query', 'Only graphs of this device, such as devices/7.', schema: ['type' => 'string', 'pattern' => '^devices/[1-9][0-9]*$']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graphs/{graph}',
            uriVariables: ['graph'],
            requirements: ['graph' => '[1-9][0-9]{0,9}'],
            name: 'api_graphs_get',
            output: ['class' => Graph::class, 'name' => 'GraphDetail'],
            provider: GraphProvider::class,
            openapi: new Operation(operationId: 'getGraph', summary: 'Get one graph.', parameters: [new Parameter('graph', 'path', 'The number in its name.', true, schema: ['type' => 'integer', 'minimum' => 1])]),
        ),
    ],
    mcp: [
        'list_graphs' => new McpTool(
            name: 'list_graphs',
            description: 'List the graphs the account may view, by display name.',
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            input: GraphListArguments::class,
            output: GraphList::class,
            provider: GraphListProvider::class,
        ),
        'get_graph' => new McpTool(
            name: 'get_graph',
            description: 'Get one graph.',
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            uriVariables: ['graph'],
            input: GraphArguments::class,
            output: ['class' => Graph::class, 'name' => 'GraphDetail'],
            provider: GraphProvider::class,
        ),
    ],
)]
final class GraphResource {}
