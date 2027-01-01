<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Cli;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphOperatorAccess;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Domain\GraphPolicyVersion;

final readonly class CliGraphOperatorAccess implements GraphOperatorAccess
{
    public function __construct(private ConsoleOperator $operator) {}

    #[\Override]
    public function administrator(?string $username): ?Actor
    {
        // select() reads '' as "no name" and would fall back to admin_user.
        if ($username === '') {
            return null;
        }
        $this->operator->select($username, OperatorDatabase::Main);
        $actor = $this->operator->actor();

        return $actor !== null && $this->operator->canAdministerInstallation($actor) ? $actor : null;
    }

    #[\Override]
    public function grantsFor(Actor $administrator, string $rootScopeId): GraphAccessGrants
    {
        $grants = [['scope' => $rootScopeId, 'deny' => false, 'inherit' => true]];

        return new GraphAccessGrants(
            'user:' . $administrator->id,
            [new GraphScopeGrant($rootScopeId, false, true)],
            GraphPolicyVersion::of($administrator->id, 'console', $grants),
        );
    }
}
