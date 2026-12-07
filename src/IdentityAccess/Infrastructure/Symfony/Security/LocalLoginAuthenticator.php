<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Command\AdmitLocalLogin;
use Kadupul\IdentityAccess\Application\Command\LocalLoginAdmission;
use Kadupul\IdentityAccess\Application\Command\RecordLocalLoginFailure;
use Kadupul\IdentityAccess\Application\Command\RecoverExpiredLockout;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\PasswordVerifier;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Query\IsAccountLocked;
use Kadupul\IdentityAccess\Application\Query\SecondFactorStatus;
use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;
use Kadupul\IdentityAccess\Domain\AuthMethod;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * The local account login form (realm 0), replacing local_auth_login_process()
 * and the parts of auth_login.php that follow it.
 *
 * Kept from legacy, in its order: the expired lockout is recovered, a locked
 * account is refused before its password is checked, a disabled account is
 * refused without counting a failure, an unknown username costs a dummy hash,
 * a wrong password counts toward secpass_lockfailed, and a verified password
 * still passes secpass_forceold and auth_user_has_access(). Every attempt,
 * including a throttled one, takes at least the login timing floor.
 */
final class LocalLoginAuthenticator extends AbstractLoginFormAuthenticator
{
    public const string ROUTE = 'identity_login';
    public const string USERNAME_FIELD = 'login_username';
    public const string PASSWORD_FIELD = 'login_password';
    public const string REALM_FIELD = 'realm';
    public const string CSRF_FIELD = '_csrf_token';
    /** Stateless, with same-origin evidence (framework.yaml stateless_token_ids). */
    public const string CSRF_TOKEN_ID = 'authenticate';

    /** Token attribute: every page but the password change is closed until it changes. */
    public const string PASSWORD_CHANGE_REQUIRED = 'kadupul_password_change_required';

    public const string LOGIN_FAILED = 'Access Denied!  Login Failed.';
    public const string ACCOUNT_LOCKED = 'Your account has been locked.  Please contact your Administrator.';
    public const string NO_ACCESS = 'You do not have access to any area of Kadupul.  Contact your administrator.';

    private const string ACCOUNT_ATTRIBUTE = '_kadupul_login_account';
    private const string ADDRESS_ATTRIBUTE = '_kadupul_login_address';
    private const string PASSWORD_ATTRIBUTE = '_kadupul_login_password';
    private const string REASON = 'reason';
    private const string DISABLED = 'disabled';
    private const string LOCKED = 'locked';
    private const string ADMISSION = 'admission';
    private const int LOCAL_REALM = 0;

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly PasswordCredentialStore $accounts,
        private readonly AccountUserProvider $users,
        private readonly RecoverExpiredLockout $recoverLockout,
        private readonly IsAccountLocked $isLocked,
        private readonly RecordLocalLoginFailure $recordFailure,
        private readonly AdmitLocalLogin $admit,
        private readonly LoginActivity $activity,
        private readonly PasswordVerifier $padding,
        private readonly LoginTimingFloor $floor,
        private readonly ClientAddress $clientAddress,
        private readonly LoginRedirect $redirect,
        private readonly LoginPage $page,
        private readonly LoginThrottlingLimiter $throttle,
        private readonly OperatorLog $log,
        private readonly SecondFactorStatus $secondFactor,
        private readonly Clock $clock,
    ) {}

    #[\Override]
    protected function getLoginUrl(Request $request): string
    {
        return $this->urls->generate(self::ROUTE);
    }

    /**
     * Only a local realm choice reaches this authenticator; Web Basic never
     * shows the form, and directory realms belong to the LDAP authenticator.
     */
    #[\Override]
    public function supports(Request $request): bool
    {
        if (!$request->isMethod('POST') || $request->attributes->get('_route') !== self::ROUTE) {
            return false;
        }

        $realm = $request->request->all()[self::REALM_FIELD] ?? '0';

        return match (AuthMethod::tryFrom($this->activity->authMethod())) {
            AuthMethod::Builtin => true,
            AuthMethod::Ldap => in_array($realm, ['0', '1'], true),
            AuthMethod::MultipleDomains => $realm === '0',
            default => false,
        };
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $fields = $request->request->all();
        $username = $fields[self::USERNAME_FIELD] ?? '';
        $password = $fields[self::PASSWORD_FIELD] ?? '';
        $csrf = $fields[self::CSRF_FIELD] ?? '';
        // Refuse malformed shapes before any account work, as auth_login.php
        // did; an error page that echoes the request would expose the password.
        if (!is_string($username) || !is_string($password) || !is_string($csrf)) {
            throw new BadRequestHttpException('Malformed login request.');
        }

        $this->floor->start($request);
        // secpass_login_process() treated a blank password as none given.
        $password = trim($password) === '' ? '' : $password;
        $username = self::normalizeUsername($username);
        if ($username === '') {
            $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, '');
            // No passport, so the firewall's throttle would not see this attempt.
            $limit = $this->throttle->consume($request);
            if (!$limit->isAccepted()) {
                throw new TooManyLoginAttemptsAuthenticationException(max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time()) / 60)));
            }

            throw new CustomUserMessageAuthenticationException(self::LOGIN_FAILED);
        }

        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $username);
        $passport = new Passport(
            new UserBadge($username, function (string $identifier) use ($request, &$passport): AccountUser {
                $account = $this->loadAccount($identifier, $request);
                // The loader runs during the passport check, after $passport is assigned.
                if (!$passport instanceof Passport) {
                    throw new \LogicException('The login passport is not ready.');
                }
                $passport->setAttribute(self::ACCOUNT_ATTRIBUTE, $account);

                return $this->users->loadUserByIdentifier((string) $account->user->id);
            }),
            new PasswordCredentials($password),
            [
                new CsrfTokenBadge(self::CSRF_TOKEN_ID, $csrf),
                new PasswordUpgradeBadge($password, $this->users),
            ],
        );
        $passport->setAttribute(self::ADDRESS_ATTRIBUTE, $this->address($request));
        // CheckCredentialsListener erases the credentials once verified, but
        // admission still checks the submitted password against secpass_forceold.
        $passport->setAttribute(self::PASSWORD_ATTRIBUTE, new \SensitiveParameterValue($password));

        return $passport;
    }

    /**
     * Runs only after the password was verified. Admission writes the success
     * row and may still refuse, so a refusal here is an authentication failure
     * and no token is stored.
     */
    #[\Override]
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $account = $passport->getAttribute(self::ACCOUNT_ATTRIBUTE);
        $address = $passport->getAttribute(self::ADDRESS_ATTRIBUTE);
        $password = $passport->getAttribute(self::PASSWORD_ATTRIBUTE);
        if (!$account instanceof LocalPasswordAccount || !is_string($address) || !$password instanceof \SensitiveParameterValue
            || !is_string($password->getValue())) {
            throw new \LogicException('The login passport lost its account.');
        }

        $username = $passport->getBadge(UserBadge::class)?->getUserIdentifier() ?? '';
        $admission = ($this->admit)($account, $username, $password->getValue(), $address);
        if ($admission === LocalLoginAdmission::ComplexityDenied) {
            $this->log->record('AUTH', sprintf('LOGIN FAILED: User %s has a password that fails the complexity rules and may not change it.', $username));

            throw new CustomUserMessageAuthenticationException(self::LOGIN_FAILED, [self::ADMISSION => $admission->name]);
        }
        if ($admission === LocalLoginAdmission::NoAccess) {
            $this->log->record('AUTH', sprintf("LOGIN: User '%s' authenticated from IP Address '%s'", $account->user->username, $address));
            $this->log->record('AUTH', sprintf('LOGIN FAILED: User %s with id %d does not have access to any area of Kadupul.', $account->user->username, $account->user->id));

            throw new CustomUserMessageAuthenticationException(self::NO_ACCESS, [self::ADMISSION => $admission->name]);
        }

        // An enrolled account, or one a policy or a reset requires to enrol,
        // gets the restricted token until TwoFactorAuthenticator replaces it.
        $requirement = $this->secondFactor->requirement($account->user->id);
        $user = $passport->getUser();
        $token = $requirement !== TwoFactorRequirement::Optional && $user instanceof AccountUser
            ? new TwoFactorPendingToken($user, $firewallName, $this->clock->now()->getTimestamp(), $requirement !== TwoFactorRequirement::Verify)
            : parent::createToken($passport, $firewallName);
        if ($admission === LocalLoginAdmission::AdmittedPasswordChangeRequired) {
            $token->setAttribute(self::PASSWORD_CHANGE_REQUIRED, true);
        }

        return $token;
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $user = $token->getUser();
        if ($token instanceof TwoFactorPendingToken) {
            if ($user instanceof AccountUser) {
                $this->log->record('AUTH', sprintf("LOGIN: User '%s' verified the password from IP Address '%s'; the second factor is pending", $user->username, $this->address($request)));
            }

            return new RedirectResponse($this->urls->generate(TwoFactorAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
        }
        if ($user instanceof AccountUser) {
            $this->log->record('AUTH', sprintf("LOGIN: User '%s' authenticated from IP Address '%s'", $user->username, $this->address($request)));
        }

        return $this->redirect->afterLogin($request, $token, $firewallName);
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $username = $request->attributes->get(SecurityRequestAttributes::LAST_USERNAME);
        $username = is_string($username) ? $username : '';

        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            // The limiter is additive: no lockout count and no user_log row.
            $this->log->record('AUTH', sprintf("LOGIN FAILED: Login attempts for user '%s' from IP Address '%s' exceeded the rate limit.", $username, $this->address($request)));

            return $this->refuse($request, $exception, $username, Response::HTTP_TOO_MANY_REQUESTS);
        }
        if ($exception instanceof InvalidCsrfTokenException) {
            return $this->refuse($request, $exception, $username, Response::HTTP_FORBIDDEN);
        }

        $message = $this->recordFailure($request, $exception, $username);
        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $username);
        $request->getSession()->set(
            SecurityRequestAttributes::AUTHENTICATION_ERROR,
            $message === null ? $exception : new CustomUserMessageAuthenticationException($message, [], 0, $exception),
        );

        return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->getLoginUrl($request)]);
    }

    /**
     * sanitize_search_string(), which auth_get_username() applied to every
     * submitted username; an account whose name it changes cannot sign in.
     */
    public static function normalizeUsername(string $username): string
    {
        $username = (string) preg_replace('/[\n\r]/is', ' ', $username);
        $username = (string) preg_replace('/\b&[a-z]+;\b/', ' ', $username);
        $username = (string) preg_replace('/\b[a-z0-9]+:\/\/[a-z0-9\.\-]+(\/[a-z0-9\?\.%_\-\+=&\/]+)?/', ' ', $username);

        return str_replace(
            ['(', ')', '^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*'],
            ['', '', ' ', ' ', ' ', ' ', '', '', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' '],
            $username,
        );
    }

    private function loadAccount(string $username, Request $request): LocalPasswordAccount
    {
        ($this->recoverLockout)($username, self::LOCAL_REALM);
        $account = $this->accounts->findLocalAccountByUsername($username);
        if ($account === null) {
            throw new UserNotFoundException('Account not found.');
        }
        $request->attributes->set(self::ACCOUNT_ATTRIBUTE, $account);
        if (($this->isLocked)($username, self::LOCAL_REALM)) {
            throw new CustomUserMessageAccountStatusException(self::ACCOUNT_LOCKED, [self::REASON => self::LOCKED]);
        }
        if (!$account->user->enabled) {
            throw new CustomUserMessageAccountStatusException(self::LOGIN_FAILED, [self::REASON => self::DISABLED]);
        }

        return $account;
    }

    /**
     * One user_log row and, for a wrong password, one lockout count per
     * failure. A refusal that did not hash the submitted password pays for a
     * dummy hash instead, so an unknown, locked, disabled or hashless account
     * costs what a wrong password costs.
     *
     * @return string|null a message that replaces the exception's, if any
     */
    private function recordFailure(Request $request, AuthenticationException $exception, string $username): ?string
    {
        $cause = $exception->getPrevious() instanceof AuthenticationException ? $exception->getPrevious() : $exception;
        $data = $cause instanceof CustomUserMessageAuthenticationException || $cause instanceof CustomUserMessageAccountStatusException
            ? $cause->getMessageData() : [];
        $account = $request->attributes->get(self::ACCOUNT_ATTRIBUTE);
        $userId = $account instanceof LocalPasswordAccount ? $account->user->id : 0;
        $address = $this->address($request);

        if (($data[self::ADMISSION] ?? null) === LocalLoginAdmission::NoAccess->name) {
            // Admission recorded the verified password as a success, as legacy did.
            return null;
        }
        if (isset($data[self::ADMISSION]) || $cause instanceof AccountStatusException && !isset($data[self::REASON])) {
            // The password was verified; admission or the user checker refused.
            $this->activity->recordAttempt($username, $userId, AuthenticationLogResult::Failed, $address);
            $this->log->record('AUTH', sprintf("LOGIN FAILED: Local Login Failed for user '%s' from IP Address '%s'.", $username, $address));

            return $cause instanceof LockedException ? self::ACCOUNT_LOCKED : null;
        }

        if (!$account instanceof LocalPasswordAccount || isset($data[self::REASON])
            || $account->storedPasswordHash() === '' || $this->submittedPassword($request) === '') {
            $this->padding->padUnknownUserTiming();
        }

        $failed = sprintf("LOGIN FAILED: Local Login Failed for user '%s' from IP Address '%s'.", $username, $address);
        if (!$account instanceof LocalPasswordAccount) {
            $this->log->record('AUTH', $username === ''
                ? 'LOGIN FAILED: Empty Local Username provided'
                : sprintf('LOGIN FAILED: Invalid user %s specified.', $username));
        } elseif (($data[self::REASON] ?? null) === self::DISABLED) {
            $this->log->record('AUTH', sprintf('LOGIN FAILED: User %s, account disabled.', $username));
        } elseif (!isset($data[self::REASON])) {
            if ($this->submittedPassword($request) === '') {
                $this->log->record('AUTH', sprintf('LOGIN FAILED: No password provided for user %s', $username));
            }
            $failure = ($this->recordFailure)($username, self::LOCAL_REALM, time(), $address);
            if ($failure !== null && $failure->accountFound && !$failure->disabled) {
                // RecordLocalLoginFailure logged its progress and wrote the user_log row.
                $this->log->record('AUTH', $failed . ($failure->locked ? '  Account is locked out.' : ''));

                return $failure->locked ? self::ACCOUNT_LOCKED : null;
            }
        }

        // auth_login.php logged and audited every refusal before a verified password once.
        $this->activity->recordAttempt($username, $userId, AuthenticationLogResult::Failed, $address);
        $this->log->record('AUTH', $failed);

        return null;
    }

    private function refuse(Request $request, AuthenticationException $exception, string $username, int $status): Response
    {
        return $this->page->render($request, $exception, $username, $status);
    }

    private function submittedPassword(Request $request): string
    {
        $password = $request->request->all()[self::PASSWORD_FIELD] ?? '';

        return is_string($password) && trim($password) !== '' ? $password : '';
    }

    private function address(Request $request): string
    {
        return $this->clientAddress->of($request) ?? '';
    }
}
