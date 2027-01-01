<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\ResourcePage;
use Kadupul\ResourceGraph\Domain\ResourceResult;
use Kadupul\ResourceGraph\Domain\ResourceTypeCatalog;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;

/** Records what the API asked for, and answers with the fixtures or the failure set on it. */
final class FakeGraphReader implements GraphReader
{
    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];
    public ?\Throwable $failure = null;
    public string $nextPageToken = '';

    public function getResource(GraphAccessGrants $access, string $id, ReadSelection $selection): ResourceResult
    {
        $this->record(__FUNCTION__, [$access, $id, $selection]);

        return new ResourceResult(GraphFixtures::resource($id), GraphFixtures::metadata());
    }

    public function resolvePath(GraphAccessGrants $access, string $path, ReadSelection $selection): ResourceResult
    {
        $this->record(__FUNCTION__, [$access, $path, $selection]);

        return new ResourceResult(GraphFixtures::resource(), GraphFixtures::metadata());
    }

    public function listResources(GraphAccessGrants $access, ResourceFilter $filter, PageCursor $page, ReadSelection $selection): ResourcePage
    {
        $this->record(__FUNCTION__, [$access, $filter, $page, $selection]);

        return new ResourcePage([GraphFixtures::resource()], $this->nextPageToken, GraphFixtures::metadata());
    }

    public function getScope(GraphAccessGrants $access, string $id, ReadSelection $selection): ScopeResult
    {
        $this->record(__FUNCTION__, [$access, $id, $selection]);

        return new ScopeResult(GraphFixtures::scope($id), GraphFixtures::metadata());
    }

    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page, ReadSelection $selection): ScopePage
    {
        $this->record(__FUNCTION__, [$access, $parentId, $page, $selection]);

        return new ScopePage([GraphFixtures::scope()], $this->nextPageToken, GraphFixtures::metadata());
    }

    public function listResourceTypes(): ResourceTypeCatalog
    {
        $this->record(__FUNCTION__, []);

        return new ResourceTypeCatalog([GraphFixtures::resourceType()], GraphFixtures::metadata());
    }

    /** @param list<mixed> $arguments */
    private function record(string $method, array $arguments): void
    {
        $this->calls[] = [$method, $arguments];
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
