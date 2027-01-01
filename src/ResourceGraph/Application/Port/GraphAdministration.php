<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Port;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\ResourceGraph\Domain\DaemonStatus;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ScopeChange;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;
use Kadupul\ResourceGraph\Domain\Source;
use Kadupul\ResourceGraph\Domain\SourceChange;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourceStatus;

/**
 * The daemon's administrative socket, which only console commands reach. No
 * change is retried: a caller repeats it with the same idempotency key.
 */
interface GraphAdministration
{
    public function status(): DaemonStatus;

    public function createScope(string $principal, string $idempotencyKey, string $parentId, string $name, string $kind): ScopeChange;

    public function moveScope(string $principal, string $idempotencyKey, string $scopeId, string $parentId, string $expectedRevision): ScopeChange;

    public function renameScope(string $principal, string $idempotencyKey, string $scopeId, string $name, string $expectedRevision): ScopeChange;

    public function getScope(GraphAccessGrants $access, string $id): ScopeResult;

    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page): ScopePage;

    public function upsertSource(string $principal, string $idempotencyKey, SourceDefinition $source): SourceChange;

    /** @return list<Source> */
    public function listSources(): array;

    /** @param string $source a source id or name */
    public function sourceStatus(string $source): SourceStatus;
}
