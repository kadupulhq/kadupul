<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\Graph\Rpc\V1\AccessContext;
use Kadupul\Graph\Rpc\V1\Effect;
use Kadupul\Graph\Rpc\V1\PageRequest;
use Kadupul\Graph\Rpc\V1\ReadOptions;
use Kadupul\Graph\Rpc\V1\ScopeGrant;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;

/** The request parts both sockets share. */
final class Requests
{
    public static function access(GraphAccessGrants $access): AccessContext
    {
        $grants = array_map(static fn(GraphScopeGrant $grant): ScopeGrant => new ScopeGrant([
            'scope_id' => $grant->scopeId,
            'effect' => $grant->deny ? Effect::EFFECT_DENY : Effect::EFFECT_ALLOW,
            'inherit' => $grant->inherit,
        ]), $access->grants);

        return new AccessContext([
            'principal' => $access->principal,
            'grants' => $grants,
            'request_id' => self::id(),
            'policy_version' => $access->policyVersion,
        ]);
    }

    public static function options(ReadSelection $selection): ReadOptions
    {
        return new ReadOptions([
            'effective_time_ns' => $selection->effectiveTimeNs,
            'known_at_ns' => $selection->knownAtNs,
            'include_aliases' => $selection->includeAliases,
        ]);
    }

    public static function page(PageCursor $page): PageRequest
    {
        return new PageRequest(['page_size' => $page->size, 'page_token' => $page->token]);
    }

    public static function id(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function __construct() {}
}
