<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Application\Command\ConfirmSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Command\SecondFactorAccount;
use Kadupul\IdentityAccess\Application\Command\SecondFactorOutcome;
use Kadupul\IdentityAccess\Application\Command\SecondFactorResult;
use Kadupul\IdentityAccess\Application\Command\VerifySecondFactor;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Query\SecondFactorStatus;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserProvider;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginRedirect;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Twig\Environment;

/**
 * The second step of a sign-in: a code, a recovery code, the confirmation of
 * a new key, or (only within a grace period) postponing enrolment. It runs
 * only for a TwoFactorPendingToken that has not expired, checks the
 * session-bound two_factor CSRF token, reloads the account so that a lock or
 * a revocation since the password step refuses it, and issues the full token;
 * the firewall's migrate strategy then changes the session ID.
 */
final class TwoFactorAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    public const string ROUTE = 'identity_two_factor';
    /** The session-bound id the shared CSRF manager registers (CsrfTokenIds::TWO_FACTOR); also used by enrolment. */
    public const string CSRF_TOKEN_ID = 'two_factor';
    public const string CODE_FIELD = 'code';
    public const string ACTION_FIELD = 'action';
    public const string ACTION_VERIFY = 'verify';
    public const string ACTION_ENROL = 'enrol';
    public const string ACTION_SKIP = 'skip';

    public const string WRONG_CODE = 'The code is not valid. Try again.';
    public const string THROTTLED = 'Too many codes were entered. Wait {count, plural, one {{number} minute} other {{number} minutes}} and try again.';
    public const string UNAVAILABLE = 'Two-factor sign-in is unavailable. Contact your administrator.';
    public const string EXPIRED = 'The sign-in step expired. Sign in again.';
    public const string ENROLMENT_REQUIRED = 'Set up two-factor authentication to continue.';

    private const string RESULT = '_kadupul_two_factor_result';
    private const string RECOVERY_CODES = '_kadupul_two_factor_recovery_codes';
    public const string RETRY_AFTER = '_kadupul_two_factor_retry_after';

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly AccountUserProvider $users,
        private readonly VerifySecondFactor $verify,
        private readonly ConfirmSecondFactorEnrolment $confirm,
        private readonly SecondFactorStatus $status,
        private readonly Clock $clock,
        private readonly ClientAddress $clientAddress,
        private readonly LoginRedirect $redirect,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly OperatorLog $log,
    ) {}

    #[\Override]
    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && $request->attributes->get('_route') === self::ROUTE
            && $this->tokens->getToken() instanceof TwoFactorPendingToken;
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $pending = $this->tokens->getToken();
        if (!$pending instanceof TwoFactorPendingToken || !$pending->getUser() instanceof AccountUser) {
            throw new \LogicException('No second factor is pending.');
        }
        if ($pending->isExpired($this->clock->now()->getTimestamp())) {
            throw new CustomUserMessageAuthenticationException(self::EXPIRED);
        }
        $fields = $request->request->all();
        $code = $fields[self::CODE_FIELD] ?? '';
        $action = $fields[self::ACTION_FIELD] ?? self::ACTION_VERIFY;
        $csrf = $fields[LocalLoginAuthenticator::CSRF_FIELD] ?? '';
        if (!is_string($code) || !is_string($action) || !is_string($csrf)
            || !in_array($action, [self::ACTION_VERIFY, self::ACTION_ENROL, self::ACTION_SKIP], true)) {
            throw new BadRequestHttpException('Malformed second-factor request.');
        }
        $user = $pending->getUser();
        // The action must match what the password step decided; the mode is re-read below.
        if (($action === self::ACTION_VERIFY) === $pending->enrols()) {
            throw new BadRequestHttpException('This second-factor action does not apply.');
        }
        $account = new SecondFactorAccount($user->id, $user->username, $user->accountRealm, $this->clientAddress->of($request) ?? '');

        $passport = new Passport(
            new UserBadge((string) $user->id, $this->users->loadUserByIdentifier(...)),
            new CustomCredentials(function (mixed $code) use ($action, $account, $request): bool {
                $code = is_string($code) ? $code : '';
                $result = match ($action) {
                    self::ACTION_VERIFY => ($this->verify)($account, $code),
                    self::ACTION_ENROL => ($this->confirm)($account->userId, $code),
                    default => $this->skip($account->userId),
                };
                if ($result === null) {
                    $request->attributes->set(self::RESULT, new SecondFactorResult(SecondFactorOutcome::Wrong));

                    throw new CustomUserMessageAuthenticationException(self::ENROLMENT_REQUIRED);
                }
                if (is_array($result)) {
                    $request->attributes->set(self::RECOVERY_CODES, $result);

                    return true;
                }
                if ($action === self::ACTION_SKIP) {
                    // Postponing enrolment verifies nothing; without a result the success log says it was postponed.
                    return true;
                }
                $request->attributes->set(self::RESULT, $result);
                if ($result->verified()) {
                    return true;
                }

                throw new CustomUserMessageAuthenticationException(match ($result->outcome) {
                    SecondFactorOutcome::Locked => LocalLoginAuthenticator::ACCOUNT_LOCKED,
                    SecondFactorOutcome::RateLimited => self::THROTTLED,
                    SecondFactorOutcome::Unavailable, SecondFactorOutcome::NotEnrolled => self::UNAVAILABLE,
                    default => self::WRONG_CODE,
                });
            }, $code),
            [new CsrfTokenBadge(self::CSRF_TOKEN_ID, $csrf)],
        );

        return $passport;
    }

    #[\Override]
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $pending = $this->tokens->getToken();
        $user = $passport->getUser();
        $token = new PostAuthenticationToken($user, $firewallName, $user->getRoles());
        if ($pending instanceof TwoFactorPendingToken && $pending->hasAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED)) {
            $token->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
        }

        return $token;
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $user = $token->getUser();
        $address = $this->clientAddress->of($request) ?? '';
        if ($user instanceof AccountUser) {
            $result = $request->attributes->get(self::RESULT);
            $how = match (true) {
                $request->attributes->has(self::RECOVERY_CODES) => 'enrolled a second factor',
                $result instanceof SecondFactorResult && $result->outcome === SecondFactorOutcome::VerifiedWithRecoveryCode => 'used a recovery code',
                $result instanceof SecondFactorResult && $result->verified() => 'verified the second factor',
                default => 'postponed second-factor enrolment',
            };
            $this->log->record('AUTH', sprintf("LOGIN: User '%s' %s from IP Address '%s'", $user->username, $how, $address));
            $this->log->record('AUTH', sprintf("LOGIN: User '%s' authenticated from IP Address '%s'", $user->username, $address));
        }
        $next = $this->redirect->afterLogin($request, $token, $firewallName);
        $codes = $request->attributes->get(self::RECOVERY_CODES);
        if (is_array($codes) && $next instanceof RedirectResponse) {
            // Shown once, in this response only; they are stored as hashes.
            return new Response($this->twig->render('identity_access/security/two_factor_recovery_codes.html.twig', [
                'codes' => $codes,
                'continue' => $next->getTargetUrl(),
            ]), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
        }

        return $next;
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $result = $request->attributes->get(self::RESULT);
        $outcome = $result instanceof SecondFactorResult ? $result->outcome : null;
        $message = $exception instanceof CustomUserMessageAuthenticationException ? $exception->getMessageKey() : self::WRONG_CODE;
        if ($exception instanceof InvalidCsrfTokenException) {
            $message = TwoFactorPage::FORM_EXPIRED;
        }
        $user = $this->tokens->getToken()?->getUser();
        $username = $user instanceof AccountUser ? $user->username : '';
        $address = $this->clientAddress->of($request) ?? '';
        if ($outcome === SecondFactorOutcome::Wrong || $outcome === SecondFactorOutcome::Locked) {
            $this->log->record('AUTH', sprintf("LOGIN FAILED: Second factor failed for user '%s' from IP Address '%s'.", $username, $address));
        }
        if ($outcome === SecondFactorOutcome::Unavailable) {
            $this->log->record('AUTH', sprintf("LOGIN FAILED: The second factor of user '%s' is unavailable; check the second-factor key file.", $username));
        }

        // Start again from the password when the step expired, the account was
        // locked, refused on reload or no longer has the factor this step expected.
        $restart = match (true) {
            $exception instanceof InvalidCsrfTokenException => null,
            !$result instanceof SecondFactorResult, $result->verified() => $message === self::EXPIRED ? self::EXPIRED : LocalLoginAuthenticator::LOGIN_FAILED,
            $outcome === SecondFactorOutcome::Locked => LocalLoginAuthenticator::ACCOUNT_LOCKED,
            $outcome === SecondFactorOutcome::NotEnrolled => self::EXPIRED,
            default => null,
        };
        if ($restart !== null) {
            return $this->restart($request, $restart);
        }

        if ($outcome === SecondFactorOutcome::RateLimited) {
            $request->attributes->set(self::RETRY_AFTER, $result->retryAfterSeconds);
        }
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new CustomUserMessageAuthenticationException(
            $message,
            $outcome === SecondFactorOutcome::RateLimited ? ['retry_after' => $result->retryAfterSeconds] : [],
        ));

        return new RedirectResponse($this->urls->generate(self::ROUTE), Response::HTTP_SEE_OTHER);
    }

    /** End the half-signed-in session and return to the login form with $message. */
    public function restart(Request $request, string $message): Response
    {
        $this->tokens->setToken(null);
        $session = $request->getSession();
        $session->invalidate();
        $session->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new CustomUserMessageAuthenticationException($message));

        return new RedirectResponse($this->urls->generate(LocalLoginAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
    }

    #[\Override]
    public function isInteractive(): bool
    {
        return true;
    }

    /** Postponing is allowed only while the grace period lasts, checked again now. */
    private function skip(int $userId): ?SecondFactorResult
    {
        return $this->status->requirement($userId) === TwoFactorRequirement::EnrolWithinGrace
            ? new SecondFactorResult(SecondFactorOutcome::Verified) : null;
    }
}
