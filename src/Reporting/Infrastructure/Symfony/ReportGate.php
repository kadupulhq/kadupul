<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportScope;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The checks include/auth.php and cacti_authorize_resource() made: a signed-in
 * account, the page realm (21 for the admin page, 22 for the user page), and
 * for each report ownership or report administration, through the realm and
 * resource voters. Every refusal happens before a protected read or a write.
 */
final readonly class ReportGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private AuthenticatedAccess $identity,
        private AuthorizationCheckerInterface $authorization,
        private ReportStore $store,
        private TranslatorInterface $translator,
    ) {}

    /** The actor, or a 401 or 403 response. */
    public function admit(ReportScope $scope): Actor|Response
    {
        $actor = $this->identity->authenticatedActor();
        if ($actor === null) {
            return $this->refuse(401, 'Access denied.');
        }
        return $this->authorization->isGranted('KADUPUL_REALM_' . $scope->realm()) ? $actor : $this->refuse(403, 'Access denied.');
    }

    /** True when the actor may change a report owned by $ownerId. */
    public function manages(int $ownerId): bool
    {
        return $this->authorization->isGranted('KADUPUL_MANAGE_REPORT', $ownerId);
    }

    /** True when the actor administers every report (realm 21). */
    public function administers(): bool
    {
        return $this->authorization->isGranted('KADUPUL_REALM_21');
    }

    /**
     * The report row, or 404 when it does not exist and 403 when the actor may
     * not manage it.
     *
     * @return array<string, mixed>|Response
     */
    public function report(int $id): array|Response
    {
        $report = $this->store->find($id);
        if ($report === null) {
            return $this->refuse(404, 'Report not found.');
        }
        $owner = $report['user_id'] ?? null;
        return is_numeric($owner) && $this->manages((int) $owner) ? $report : $this->refuse(403, 'Access denied.');
    }

    /**
     * The ids the actor may manage, in the given order; legacy dropped the rest.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function manageable(array $ids): array
    {
        $owners = $this->store->owners($ids);
        $actor = $this->identity->authenticatedActor()?->id;
        // KADUPUL_MANAGE_REPORT depends only on the actor's realms and whether
        // the actor owns the report, so one decision per kind of owner covers
        // the selection instead of one realm lookup per report.
        $decisions = [];
        return array_values(array_filter($ids, function (int $id) use ($owners, $actor, &$decisions): bool {
            if (!isset($owners[$id])) {
                return false;
            }
            $own = $owners[$id] === $actor;
            return $decisions[$own ? 'own' : 'other'] ??= $this->manages($owners[$id]);
        }));
    }

    public function refuse(int $status, string $message): Response
    {
        return new Response($this->translator->trans($message, [], 'reporting'), $status, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
