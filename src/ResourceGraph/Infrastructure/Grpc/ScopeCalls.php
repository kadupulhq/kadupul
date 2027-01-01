<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\Graph\Rpc\V1\GetScopeRequest;
use Kadupul\Graph\Rpc\V1\GetScopeResponse;
use Kadupul\Graph\Rpc\V1\ListScopesRequest;
use Kadupul\Graph\Rpc\V1\ListScopesResponse;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;

/** GetScope and ListScopes, which both sockets serve. */
final class ScopeCalls
{
    public static function get(GrpcWebClient $client, GraphAccessGrants $access, string $id, ReadSelection $selection): ScopeResult
    {
        $response = new GetScopeResponse();
        $client->unary('kadupul.graph.v1.GraphRead/GetScope', new GetScopeRequest(['access' => Requests::access($access), 'id' => $id, 'options' => Requests::options($selection)]), $response);

        return new ScopeResult(MessageMapper::scope($response->getScope()), MessageMapper::metadata($response->getMetadata()));
    }

    public static function list(GrpcWebClient $client, GraphAccessGrants $access, string $parentId, PageCursor $page, ReadSelection $selection): ScopePage
    {
        $response = new ListScopesResponse();
        $client->unary('kadupul.graph.v1.GraphRead/ListScopes', new ListScopesRequest([
            'access' => Requests::access($access),
            'parent_id' => $parentId,
            'options' => Requests::options($selection),
            'page' => Requests::page($page),
        ]), $response);
        $scopes = [];
        foreach ($response->getScopes() as $scope) {
            $scopes[] = MessageMapper::scope($scope);
        }

        return new ScopePage($scopes, $response->getNextPageToken(), MessageMapper::metadata($response->getMetadata()));
    }

    private function __construct() {}
}
