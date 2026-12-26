<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\Phase1aWiring;

use Kadupul\IdentityAccess\Application\Command\AuthenticateDirectoryUser;
use Kadupul\IdentityAccess\Application\Command\AuthenticateLocalUser;
use Kadupul\IdentityAccess\Application\Command\ChangePassword;
use Kadupul\IdentityAccess\Application\Command\RevokeAllUserSessions;
use Kadupul\IdentityAccess\Application\Port\AuthDomainRepository;
use Kadupul\IdentityAccess\Application\Port\DirectoryAuthenticator;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimiter;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\PasswordVerifier;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\SessionCredentialRevoker;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\RealmVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ResourceAccessVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Validation\SymfonyIdentityInputValidator;
use Kadupul\Kernel;

// Verifies all Phase 1a IdentityAccess ports, use cases, LDAP/rate-limiter/validator
// adapters, and Security voters resolve from the compiled Symfony container without
// opening a database connection.

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $this->services = $this->kernel->getContainer()->get('test.service_container');
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('all phase1a services resolve from container', function (): void {
    expect($this->services->get('test.phase1a.directory_authenticator'))->toBeInstanceOf(DirectoryAuthenticator::class)
        ->and($this->services->get('test.phase1a.login_rate_limiter'))->toBeInstanceOf(LoginRateLimiter::class)
        ->and($this->services->get('test.phase1a.session_credential_revoker'))->toBeInstanceOf(SessionCredentialRevoker::class)
        ->and($this->services->get('test.phase1a.password_verifier'))->toBeInstanceOf(PasswordVerifier::class)
        ->and($this->services->get('test.phase1a.password_credential_store'))->toBeInstanceOf(PasswordCredentialStore::class)
        ->and($this->services->get('test.phase1a.auth_domain_repository'))->toBeInstanceOf(AuthDomainRepository::class)
        ->and($this->services->get('test.phase1a.realm_access_checker'))->toBeInstanceOf(RealmAccessChecker::class)
        ->and($this->services->get('test.phase1a.authenticate_directory_user'))->toBeInstanceOf(AuthenticateDirectoryUser::class);
    expect($this->services->get('test.phase1a.authenticate_local_user'))->toBeInstanceOf(AuthenticateLocalUser::class)
        ->and($this->services->get('test.phase1a.change_password'))->toBeInstanceOf(ChangePassword::class)
        ->and($this->services->get('test.phase1a.revoke_all_user_sessions'))->toBeInstanceOf(RevokeAllUserSessions::class)
        ->and($this->services->get('test.phase1a.input_validator'))->toBeInstanceOf(SymfonyIdentityInputValidator::class)
        ->and($this->services->get('test.phase1a.realm_voter'))->toBeInstanceOf(RealmVoter::class)
        ->and($this->services->get('test.phase1a.resource_access_voter'))->toBeInstanceOf(ResourceAccessVoter::class);
});
