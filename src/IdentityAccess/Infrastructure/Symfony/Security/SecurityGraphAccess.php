<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\GraphGrantStore;
use Kadupul\IdentityAccess\Contract\GraphAccess;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\IdentityAccess\Domain\AuthRealm;
use Kadupul\IdentityAccess\Domain\GraphPolicyVersion;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** The graph read authority of the account the firewall authenticated. Nothing is cached between requests. */
final readonly class SecurityGraphAccess implements GraphAccess
{
    public function __construct(
        private SecurityActor $actor,
        private AuthorizationCheckerInterface $authorization,
        private GraphGrantStore $grants,
    ) {}

    #[\Override]
    public function forCurrentCaller(): ?GraphAccessGrants
    {
        $actor = $this->actor->current();
        if ($actor === null || !$this->authorization->isGranted(AuthRealm::GraphResources->securityAttribute())) {
            return null;
        }
        $effective = $this->grants->effective($actor->id);
        if ($effective === null) {
            return null;
        }

        return new GraphAccessGrants(
            'user:' . $actor->id,
            array_map(static fn(array $grant): GraphScopeGrant => new GraphScopeGrant($grant['scope'], $grant['deny'], $grant['inherit']), $effective['grants']),
            GraphPolicyVersion::of($actor->id, $effective['generation'], $effective['grants']),
        );
    }
}
