<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Port;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\ResourcePage;
use Kadupul\ResourceGraph\Domain\ResourceResult;
use Kadupul\ResourceGraph\Domain\ResourceType;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;

/** The daemon's read socket, which the web tier uses. Every failure is a GraphRpcException. */
interface GraphReader
{
    public function getResource(GraphAccessGrants $access, string $id, ReadSelection $selection): ResourceResult;

    public function resolvePath(GraphAccessGrants $access, string $path, ReadSelection $selection): ResourceResult;

    public function listResources(GraphAccessGrants $access, ResourceFilter $filter, PageCursor $page, ReadSelection $selection): ResourcePage;

    public function getScope(GraphAccessGrants $access, string $id, ReadSelection $selection): ScopeResult;

    /** @param string $parentId empty lists the visible scopes that have no visible parent */
    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page, ReadSelection $selection): ScopePage;

    /** @return list<ResourceType> the registry describes types, never instances, so it takes no access context */
    public function listResourceTypes(): array;
}
