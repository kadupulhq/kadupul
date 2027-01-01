<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Command;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\GraphOperatorAccess;
use Kadupul\ResourceGraph\Application\Port\GraphAdministration;
use Kadupul\ResourceGraph\Domain\DaemonStatus;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\Scope;
use Kadupul\ResourceGraph\Domain\ScopeChange;
use Kadupul\ResourceGraph\Domain\Source;
use Kadupul\ResourceGraph\Domain\SourceChange;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourceStatus;

/**
 * Scope and source administration by an installation administrator. The daemon
 * keeps its own journal; each change is audited here as well, without the
 * endpoint, credential reference or settings.
 */
final readonly class AdministerGraph
{
    /** A scope list walks the tree; a larger one is refused rather than cut silently. */
    private const int MAX_SCOPES = 10000;

    public function __construct(
        private GraphOperatorAccess $access,
        private GraphAdministration $graph,
        private AuditTrail $audit,
    ) {}

    public function status(?string $as): DaemonStatus
    {
        $this->authorize($as, 'graph.status');

        return $this->graph->status();
    }

    public function createScope(?string $as, string $idempotencyKey, string $name, string $kind, string $parentId): ScopeChange
    {
        $actor = $this->authorize($as, 'graph.scope.create');

        return $this->audited($actor, 'graph.scope.create', 'graph_scope', static fn(ScopeChange $change): string => $change->scope->id, $parentId, fn(): ScopeChange => $this->graph->createScope('user:' . $actor->id, $idempotencyKey, $parentId, $name, $kind));
    }

    /** @param ?string $expectedRevision the revision the operator read, or null to read it now */
    public function moveScope(?string $as, string $idempotencyKey, string $scopeId, string $parentId, ?string $expectedRevision): ScopeChange
    {
        $actor = $this->authorize($as, 'graph.scope.move');
        $revision = $expectedRevision ?? $this->revision($actor, $scopeId);

        return $this->audited($actor, 'graph.scope.move', 'graph_scope', static fn(): string => $scopeId, $scopeId, fn(): ScopeChange => $this->graph->moveScope('user:' . $actor->id, $idempotencyKey, $scopeId, $parentId, $revision));
    }

    public function renameScope(?string $as, string $idempotencyKey, string $scopeId, string $name, ?string $expectedRevision): ScopeChange
    {
        $actor = $this->authorize($as, 'graph.scope.rename');
        $revision = $expectedRevision ?? $this->revision($actor, $scopeId);

        return $this->audited($actor, 'graph.scope.rename', 'graph_scope', static fn(): string => $scopeId, $scopeId, fn(): ScopeChange => $this->graph->renameScope('user:' . $actor->id, $idempotencyKey, $scopeId, $name, $revision));
    }

    /** @return list<Scope> the whole tree below and including the installation root */
    public function scopes(?string $as): array
    {
        $actor = $this->authorize($as, 'graph.scope.list');
        $access = $this->access->grantsFor($actor, $this->graph->status()->rootScopeId);
        $found = [];
        $parents = [''];
        for ($next = 0; $next < count($parents); ++$next) {
            $token = '';
            do {
                $page = $this->graph->listScopes($access, $parents[$next], new PageCursor(500, $token));
                foreach ($page->scopes as $scope) {
                    if (!isset($found[$scope->id])) {
                        $found[$scope->id] = $scope;
                        $parents[] = $scope->id;
                    }
                }
                if (count($found) > self::MAX_SCOPES) {
                    throw new \RuntimeException('There are more scopes than this command lists.');
                }
                $token = $page->nextPageToken;
            } while ($token !== '');
        }

        return array_values($found);
    }

    public function upsertSource(?string $as, string $idempotencyKey, SourceDefinition $source): SourceChange
    {
        $actor = $this->authorize($as, 'graph.source.upsert');

        return $this->audited($actor, 'graph.source.upsert', 'graph_source', static fn(SourceChange $change): string => $change->source->id, $source->scopeId, fn(): SourceChange => $this->graph->upsertSource('user:' . $actor->id, $idempotencyKey, $source));
    }

    /** @return list<Source> */
    public function sources(?string $as): array
    {
        $this->authorize($as, 'graph.source.list');

        return $this->graph->listSources();
    }

    public function sourceStatus(?string $as, string $source): SourceStatus
    {
        $this->authorize($as, 'graph.source.status');

        return $this->graph->sourceStatus($source);
    }

    private function revision(Actor $actor, string $scopeId): string
    {
        return $this->graph->getScope($this->access->grantsFor($actor, $this->graph->status()->rootScopeId), $scopeId)->scope->revision;
    }

    private function authorize(?string $as, string $action): Actor
    {
        $actor = $this->access->administrator($as);
        if ($actor === null) {
            $this->record(null, $action, 'installation', 'local', AuditEvent::DENIED, AuditEvent::DENIED);

            throw new GraphOperatorDenied('Installation administration access denied.');
        }

        return $actor;
    }

    /**
     * @template T
     * @param callable(T): string $target the changed object's id
     * @param string $attempted the id named when the change fails
     * @param callable(): T $change
     * @return T
     */
    private function audited(Actor $actor, string $action, string $type, callable $target, string $attempted, callable $change): mixed
    {
        try {
            $result = $change();
        } catch (\Throwable $error) {
            $this->record($actor->id, $action, $type, $attempted, AuditEvent::ALLOWED, AuditEvent::FAILED);

            throw $error;
        }
        $this->record($actor->id, $action, $type, $target($result), AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);

        return $result;
    }

    private function record(?int $actorId, string $action, string $type, string $target, string $decision, string $outcome): void
    {
        try {
            // A target that is not an id, such as an empty parent, names the installation.
            $target = preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $target) === 1 ? $target : 'installation';
            $this->audit->record(new AuditEvent(bin2hex(random_bytes(16)), $actorId, $action, $type, $target, $decision, $outcome));
        } catch (\Throwable) {
            // The sink must not replace the command's result.
        }
    }
}
