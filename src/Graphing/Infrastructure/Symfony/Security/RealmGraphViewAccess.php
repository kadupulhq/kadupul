<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Security;

use Kadupul\Graphing\Application\Port\GraphViewAccess;
use Kadupul\Graphing\Application\Query\GraphViewDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class RealmGraphViewAccess implements GraphViewAccess
{
    public function __construct(private AuthenticatedAccess $access, private AuthorizationCheckerInterface $authorization) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->access->authenticatedActor() ?? throw new GraphViewDenied(true);

        // Realm 7 is View Graphs.
        return $this->authorization->isGranted('KADUPUL_REALM_7') ? $actor : throw new GraphViewDenied();
    }
}
