<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\Graph\Rpc\V1\GetResourceRequest;
use Kadupul\Graph\Rpc\V1\GetResourceResponse;
use Kadupul\Graph\Rpc\V1\ListResourcesRequest;
use Kadupul\Graph\Rpc\V1\ListResourcesResponse;
use Kadupul\Graph\Rpc\V1\ListResourceTypesRequest;
use Kadupul\Graph\Rpc\V1\ListResourceTypesResponse;
use Kadupul\Graph\Rpc\V1\ResolvePathRequest;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\ResourcePage;
use Kadupul\ResourceGraph\Domain\ResourceResult;
use Kadupul\ResourceGraph\Domain\ResourceTypeCatalog;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;

final readonly class GrpcGraphReader implements GraphReader
{
    public function __construct(private GrpcWebClient $client) {}

    #[\Override]
    public function getResource(GraphAccessGrants $access, string $id, ReadSelection $selection): ResourceResult
    {
        $response = new GetResourceResponse();
        $this->client->unary('kadupul.graph.v1.GraphRead/GetResource', new GetResourceRequest(['access' => Requests::access($access), 'id' => $id, 'options' => Requests::options($selection)]), $response);

        return new ResourceResult(MessageMapper::resource($response->getResource()), MessageMapper::metadata($response->getMetadata()));
    }

    #[\Override]
    public function resolvePath(GraphAccessGrants $access, string $path, ReadSelection $selection): ResourceResult
    {
        $response = new GetResourceResponse();
        $this->client->unary('kadupul.graph.v1.GraphRead/ResolvePath', new ResolvePathRequest(['access' => Requests::access($access), 'path' => $path, 'options' => Requests::options($selection)]), $response);

        return new ResourceResult(MessageMapper::resource($response->getResource()), MessageMapper::metadata($response->getMetadata()));
    }

    #[\Override]
    public function listResources(GraphAccessGrants $access, ResourceFilter $filter, PageCursor $page, ReadSelection $selection): ResourcePage
    {
        $response = new ListResourcesResponse();
        $this->client->unary('kadupul.graph.v1.GraphRead/ListResources', new ListResourcesRequest([
            'access' => Requests::access($access),
            'type' => $filter->type,
            'scope_id' => $filter->scopeId,
            'include_descendant_scopes' => $filter->includeDescendantScopes,
            'parent_id' => $filter->parentId,
            'options' => Requests::options($selection),
            'page' => Requests::page($page),
        ]), $response);
        $resources = [];
        foreach ($response->getResources() as $resource) {
            $resources[] = MessageMapper::resource($resource);
        }

        return new ResourcePage($resources, $response->getNextPageToken(), MessageMapper::metadata($response->getMetadata()));
    }

    #[\Override]
    public function getScope(GraphAccessGrants $access, string $id, ReadSelection $selection): ScopeResult
    {
        return ScopeCalls::get($this->client, $access, $id, $selection);
    }

    #[\Override]
    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page, ReadSelection $selection): ScopePage
    {
        return ScopeCalls::list($this->client, $access, $parentId, $page, $selection);
    }

    #[\Override]
    public function listResourceTypes(): ResourceTypeCatalog
    {
        $response = new ListResourceTypesResponse();
        $this->client->unary('kadupul.graph.v1.SchemaRegistry/ListResourceTypes', new ListResourceTypesRequest(), $response);
        $types = [];
        foreach ($response->getResourceTypes() as $type) {
            $types[] = MessageMapper::resourceType($type);
        }

        return new ResourceTypeCatalog($types, MessageMapper::metadata($response->getReadMetadata()));
    }
}
