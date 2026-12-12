<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;
use Kadupul\IdentityAccess\Domain\PasswordComplexity;

/**
 * The checks the legacy login applied after a local password was verified, in
 * its order: secpass_forceold, lastlogin, the user_log success row, then
 * auth_user_has_access(). It issues no session.
 */
final readonly class AdmitLocalLogin
{
    public function __construct(
        private PasswordCredentialStore $store,
        private PasswordComplexity $complexity,
        private LoginActivity $activity,
    ) {}

    /** @param string $submittedUsername logged as typed, as user_log always recorded it */
    public function __invoke(
        LocalPasswordAccount $account,
        string $submittedUsername,
        #[\SensitiveParameter]
        string $password,
        string $address,
    ): LocalLoginAdmission {
        $user = $account->user;
        $forced = false;
        if ($this->activity->forcesComplexityOnLogin()
            && !$this->store->complexityPolicy()->isSatisfiedBy($password, $this->complexity)) {
            if (!$user->passwordChangeAllowed) {
                return LocalLoginAdmission::ComplexityDenied;
            }
            $this->store->requirePasswordChange($user->id);
            $forced = true;
        }

        $this->activity->recordLastLogin($user->id);
        // Legacy recorded the success before the access check below.
        $this->activity->recordAttempt($submittedUsername, $user->id, AuthenticationLogResult::Password, $address);
        if (!$this->activity->hasAnyAccess($user->id)) {
            return LocalLoginAdmission::NoAccess;
        }

        return $forced || $user->requiresForcedPasswordChange()
            ? LocalLoginAdmission::AdmittedPasswordChangeRequired
            : LocalLoginAdmission::Admitted;
    }
}
