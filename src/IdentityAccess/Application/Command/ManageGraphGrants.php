<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\GraphGrantStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;
use Kadupul\IdentityAccess\Domain\GraphScopeId;

/**
 * Decides which account or group may read which scope. That is user
 * management (realm 1), on the main database, and every attempt is audited.
 */
final readonly class ManageGraphGrants
{
    public function __construct(
        private ConsoleOperator $operator,
        private GraphGrantStore $grants,
        private AuditTrail $audit,
        private Clock $clock,
    ) {}

    public function add(?string $as, GraphPrincipalType $type, string $name, string $scopeId, bool $deny, bool $inherit): GraphGrant
    {
        $actor = $this->authorize($as, 'graph.grant.add');
        $grant = new GraphGrant($type, $this->principal($type, $name), $this->scope($scopeId), $deny, $inherit, $name);
        $this->audited($actor, 'graph.grant.add', $grant, fn() => $this->grants->add($grant, $actor->id, $this->clock->now()->getTimestamp()));

        return $grant;
    }

    /** @return int how many grants were removed */
    public function remove(?string $as, GraphPrincipalType $type, string $name, string $scopeId, bool $deny, ?bool $inherit): int
    {
        $actor = $this->authorize($as, 'graph.grant.remove');
        $grant = new GraphGrant($type, $this->principal($type, $name), $this->scope($scopeId), $deny, $inherit ?? true, $name);

        return $this->audited($actor, 'graph.grant.remove', $grant, fn(): int => $this->grants->remove($type, $grant->principalId, $grant->scopeId, $deny, $inherit));
    }

    /** @return list<GraphGrant> */
    public function list(?string $as, ?GraphPrincipalType $type, ?string $name, ?string $scopeId): array
    {
        $this->authorize($as, 'graph.grant.list');

        return $this->grants->list(
            $type,
            $type === null || $name === null ? null : $this->principal($type, $name),
            $scopeId === null ? null : $this->scope($scopeId),
        );
    }

    private function authorize(?string $as, string $action): Actor
    {
        $actor = null;
        // select() reads '' as "no name" and would fall back to admin_user.
        if ($as !== '') {
            $this->operator->select($as, OperatorDatabase::Main);
            $actor = $this->operator->actor();
        }
        if ($actor === null || !$this->operator->canManageUsers($actor)) {
            $this->record($actor?->id, $action, 'installation', AuditEvent::DENIED, AuditEvent::DENIED);

            throw new GraphGrantRefused('User management access denied.');
        }

        return $actor;
    }

    private function principal(GraphPrincipalType $type, string $name): int
    {
        $ids = $name === '' ? [] : $this->grants->principalIds($type, $name);
        if (count($ids) !== 1) {
            throw new GraphGrantRefused($ids === []
                ? sprintf('No %s has that name.', $type->value)
                : sprintf('More than one %s has that name.', $type->value));
        }

        return $ids[0];
    }

    private function scope(string $scopeId): string
    {
        return GraphScopeId::isValid($scopeId) ? $scopeId : throw new GraphGrantRefused('--scope must be a scope id such as ks_ followed by 26 characters.');
    }

    /**
     * @template T
     * @param callable(): T $change
     * @return T
     */
    private function audited(Actor $actor, string $action, GraphGrant $grant, callable $change): mixed
    {
        $target = $grant->scopeId . ':' . $grant->principalType->value . ':' . $grant->principalId . ':' . ($grant->deny ? 'deny' : 'allow');
        $outcome = AuditEvent::FAILED;
        try {
            $result = $change();
            $outcome = AuditEvent::SUCCEEDED;

            return $result;
        } finally {
            $this->record($actor->id, $action, $target, AuditEvent::ALLOWED, $outcome);
        }
    }

    private function record(?int $actorId, string $action, string $target, string $decision, string $outcome): void
    {
        $event = new AuditEvent(bin2hex(random_bytes(16)), $actorId, $action, 'graph_scope_grant', $target, $decision, $outcome);
        try {
            $this->audit->record($event);
        } catch (\Throwable) {
            // The sink must not replace the command's result.
        }
    }
}
