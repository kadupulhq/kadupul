<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\ResourceGraph\Application\Port\GraphAdministration;
use Kadupul\ResourceGraph\Domain\AdvertisedModel;
use Kadupul\ResourceGraph\Domain\DaemonStatus;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ScopeChange;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;
use Kadupul\ResourceGraph\Domain\Source;
use Kadupul\ResourceGraph\Domain\SourceChange;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourcePhase;
use Kadupul\ResourceGraph\Domain\SourceStatus;

final class FakeGraphAdministration implements GraphAdministration
{
    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];
    public ?\Throwable $failure = null;

    public function status(): DaemonStatus
    {
        $this->record(__FUNCTION__, []);

        return new DaemonStatus(['v1'], '0.1.0', '42', true, '3', '2', 'install-1', GraphFixtures::ROOT, false, 'full');
    }

    public function createScope(string $principal, string $idempotencyKey, string $parentId, string $name, string $kind): ScopeChange
    {
        $this->record(__FUNCTION__, func_get_args());

        return new ScopeChange(GraphFixtures::scope(), '43');
    }

    public function moveScope(string $principal, string $idempotencyKey, string $scopeId, string $parentId, string $expectedRevision): ScopeChange
    {
        $this->record(__FUNCTION__, func_get_args());

        return new ScopeChange(GraphFixtures::scope(), '44');
    }

    public function renameScope(string $principal, string $idempotencyKey, string $scopeId, string $name, string $expectedRevision): ScopeChange
    {
        $this->record(__FUNCTION__, func_get_args());

        return new ScopeChange(GraphFixtures::scope(name: $name), '45');
    }

    public function getScope(GraphAccessGrants $access, string $id): ScopeResult
    {
        $this->record(__FUNCTION__, func_get_args());

        return new ScopeResult(GraphFixtures::scope($id), GraphFixtures::metadata());
    }

    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page): ScopePage
    {
        $this->record(__FUNCTION__, func_get_args());
        // The root, then one child in two pages.
        [$scopes, $next] = match (true) {
            $parentId === '' => [[GraphFixtures::scope(GraphFixtures::ROOT, '', 'root')], ''],
            $parentId === GraphFixtures::ROOT && $page->token === '' => [[GraphFixtures::scope()], 'more'],
            $parentId === GraphFixtures::ROOT => [[GraphFixtures::scope(GraphFixtures::OTHER_SCOPE, GraphFixtures::ROOT, 'b')], ''],
            default => [[], ''],
        };

        return new ScopePage($scopes, $next, GraphFixtures::metadata());
    }

    public function upsertSource(string $principal, string $idempotencyKey, SourceDefinition $source): SourceChange
    {
        $this->record(__FUNCTION__, func_get_args());

        return new SourceChange(new Source(GraphFixtures::SOURCE, $source, '1'), '46');
    }

    public function listSources(): array
    {
        $this->record(__FUNCTION__, []);

        return [new Source(GraphFixtures::SOURCE, new SourceDefinition('sw', 'gnmi', GraphFixtures::SCOPE, 'sw:57400', 'file:sw.toml', [], true), '1')];
    }

    public function sourceStatus(string $source): SourceStatus
    {
        $this->record(__FUNCTION__, func_get_args());

        return new SourceStatus(GraphFixtures::SOURCE, SourcePhase::Degraded, null, null, '18446744073709551615', 'refused', '0', '9007199254740993', 'enum openconfig.interfaces/Interface admin-status', [
            new AdvertisedModel("openconfig-interfaces\e[31m<error>", 'OpenConfig working group', '3.0.0'),
        ], '2027-01-01T00:00:00Z');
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
