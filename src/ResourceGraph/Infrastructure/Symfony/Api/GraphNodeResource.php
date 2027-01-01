<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;

/** The Kadupul Graph operations of the REST API (ADR 0016). Reads only. */
#[ApiResource(
    shortName: 'GraphNode',
    operations: [
        new Get(
            uriTemplate: '/graph/resources',
            uriVariables: [],
            name: 'api_graph_resources_list',
            output: GraphNodeList::class,
            provider: GraphResourceListProvider::class,
            openapi: new Operation(
                operationId: 'listGraphResources',
                summary: 'List the graph resources the account may see, by id.',
                parameters: [
                    new Parameter('type', 'query', 'Only this resource type, such as ietf.network/Node.', schema: ['type' => 'string']),
                    new Parameter('scope', 'query', 'Only resources of this scope, as its id or resource name.', schema: ['type' => 'string']),
                    new Parameter('parent', 'query', 'Only resources contained by this resource.', schema: ['type' => 'string']),
                    new Parameter('includeDescendantScopes', 'query', 'With scope, also its descendant scopes.', schema: ['type' => 'boolean']),
                    new Parameter('includeAliases', 'query', 'Include the aliases valid at the time.', schema: ['type' => 'boolean']),
                    new Parameter('effectiveTime', 'query', 'What was true at this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter('knownAt', 'query', 'What was recorded by this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graph/resources:resolve',
            uriVariables: [],
            name: 'api_graph_resources_resolve',
            output: GraphNodeDetail::class,
            provider: GraphResolveProvider::class,
            openapi: new Operation(
                operationId: 'resolveGraphResource',
                summary: 'Get the resource a scoped path names.',
                parameters: [
                    new Parameter('path', 'query', 'The scoped human-readable path.', true, schema: ['type' => 'string']),
                    new Parameter('includeAliases', 'query', 'Include the aliases valid at the time.', schema: ['type' => 'boolean']),
                    new Parameter('effectiveTime', 'query', 'What was true at this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter('knownAt', 'query', 'What was recorded by this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graph/resources/{resource}',
            uriVariables: ['resource'],
            name: 'api_graph_resources_get',
            output: GraphNodeDetail::class,
            provider: GraphResourceProvider::class,
            openapi: new Operation(
                operationId: 'getGraphResource',
                summary: 'Get one graph resource.',
                parameters: [
                    new Parameter('resource', 'path', 'The resource id.', true, schema: ['type' => 'string', 'pattern' => '^kr_[0-9a-hjkmnp-tv-z]{26}$']),
                    new Parameter('includeAliases', 'query', 'Include the aliases valid at the time.', schema: ['type' => 'boolean']),
                    new Parameter('effectiveTime', 'query', 'What was true at this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter('knownAt', 'query', 'What was recorded by this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graph/scopes',
            uriVariables: [],
            name: 'api_graph_scopes_list',
            output: GraphScopeList::class,
            provider: GraphScopeListProvider::class,
            openapi: new Operation(
                operationId: 'listGraphScopes',
                summary: 'List the graph scopes the account may see.',
                parameters: [
                    new Parameter('parent', 'query', 'The children of this scope. Without it, the visible scopes that have no visible parent.', schema: ['type' => 'string']),
                    new Parameter('effectiveTime', 'query', 'What was true at this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter('knownAt', 'query', 'What was recorded by this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graph/scopes/{scope}',
            uriVariables: ['scope'],
            name: 'api_graph_scopes_get',
            output: GraphScopeDetail::class,
            provider: GraphScopeProvider::class,
            openapi: new Operation(
                operationId: 'getGraphScope',
                summary: 'Get one graph scope.',
                parameters: [
                    new Parameter('scope', 'path', 'The scope id.', true, schema: ['type' => 'string', 'pattern' => '^ks_[0-9a-hjkmnp-tv-z]{26}$']),
                    new Parameter('effectiveTime', 'query', 'What was true at this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter('knownAt', 'query', 'What was recorded by this time.', schema: ['type' => 'string', 'format' => 'date-time']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/graph/resourceTypes',
            uriVariables: [],
            name: 'api_graph_resource_types_list',
            output: GraphResourceTypeList::class,
            provider: GraphResourceTypesProvider::class,
            openapi: new Operation(operationId: 'getGraphResourceTypes', summary: 'List the registered graph resource types.'),
        ),
    ],
)]
final class GraphNodeResource {}
