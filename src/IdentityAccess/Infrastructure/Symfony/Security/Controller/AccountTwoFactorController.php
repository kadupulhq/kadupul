<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller;

use Kadupul\IdentityAccess\Application\Command\BeginSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Command\ConfirmSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Command\RegenerateRecoveryCodes;
use Kadupul\IdentityAccess\Application\Command\RemoveSecondFactor;
use Kadupul\IdentityAccess\Application\Command\SecondFactorAccount;
use Kadupul\IdentityAccess\Application\Command\SecondFactorOutcome;
use Kadupul\IdentityAccess\Application\Command\SecondFactorResult;
use Kadupul\IdentityAccess\Application\Command\VerifySecondFactor;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Application\Query\SecondFactorStatus;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPage;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * An account's own second factor: enrol, replace the recovery codes, or remove
 * it when no policy applies. Replacing and removing need a current code, so a
 * session alone cannot weaken the factor. Every POST carries the
 * session-bound two_factor token.
 */
final readonly class AccountTwoFactorController
{
    public const string ROUTE = 'identity_account_two_factor';
    public const string ACTION_REGENERATE = 'regenerate';
    public const string ACTION_REMOVE = 'remove';
    private const string TEMPLATE = 'identity_access/security/two_factor_account.html.twig';

    public function __construct(
        private TokenStorageInterface $tokens,
        private SecondFactorStatus $status,
        private BeginSecondFactorEnrolment $begin,
        private ConfirmSecondFactorEnrolment $confirm,
        private VerifySecondFactor $verify,
        private RegenerateRecoveryCodes $regenerate,
        private RemoveSecondFactor $remove,
        private CsrfTokenManagerInterface $csrf,
        private ClientAddress $clientAddress,
        private TwoFactorPage $page,
        private UrlGeneratorInterface $urls,
        private OperatorLog $log,
    ) {}

    #[Route('/account/two-factor', name: 'identity_account_two_factor', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof AccountUser) {
            throw new \LogicException('The firewall admits only a signed-in account here.');
        }
        if (!$request->isMethod('POST')) {
            return $this->show($user, null);
        }

        $fields = $request->request->all();
        $action = $fields[TwoFactorAuthenticator::ACTION_FIELD] ?? '';
        $code = $fields[TwoFactorAuthenticator::CODE_FIELD] ?? '';
        $token = $fields[LocalLoginAuthenticator::CSRF_FIELD] ?? '';
        if (!is_string($action) || !is_string($code) || !is_string($token)) {
            return $this->show($user, TwoFactorPage::FORM_EXPIRED, Response::HTTP_BAD_REQUEST);
        }
        if (!$this->csrf->isTokenValid(new CsrfToken(TwoFactorAuthenticator::CSRF_TOKEN_ID, $token))) {
            return $this->show($user, TwoFactorPage::FORM_EXPIRED, Response::HTTP_FORBIDDEN);
        }

        try {
            return match ($action) {
                TwoFactorAuthenticator::ACTION_ENROL => $this->enrol($user, $code),
                self::ACTION_REGENERATE, self::ACTION_REMOVE => $this->change($request, $user, $action, $code),
                default => $this->show($user, null, Response::HTTP_BAD_REQUEST),
            };
        } catch (TwoFactorUnavailable) {
            return $this->show($user, TwoFactorAuthenticator::UNAVAILABLE, Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function enrol(AccountUser $user, string $code): Response
    {
        $result = ($this->confirm)($user->id, $code);
        if ($result instanceof SecondFactorResult) {
            return $this->refused($user, $result);
        }
        $this->log->record('AUTH', sprintf("User '%s' enrolled a second factor.", $user->username));

        return $this->codes($result);
    }

    private function change(Request $request, AccountUser $user, string $action, string $code): Response
    {
        $result = ($this->verify)(new SecondFactorAccount($user->id, $user->username, $user->accountRealm, $this->clientAddress->of($request) ?? ''), $code);
        if (!$result->verified()) {
            return $this->refused($user, $result);
        }
        if ($action === self::ACTION_REGENERATE) {
            $codes = ($this->regenerate)($user->id);
            if ($codes === null) {
                return $this->show($user, null, Response::HTTP_CONFLICT);
            }
            $this->log->record('AUTH', sprintf("User '%s' replaced the second-factor recovery codes.", $user->username));

            return $this->codes($codes);
        }
        if (!($this->remove)($user->id)) {
            return $this->show($user, null, Response::HTTP_FORBIDDEN);
        }
        $this->log->record('AUTH', sprintf("User '%s' removed the second factor.", $user->username));

        return $this->show($user, null);
    }

    private function refused(AccountUser $user, SecondFactorResult $result): Response
    {
        $error = new CustomUserMessageAuthenticationException(match ($result->outcome) {
            SecondFactorOutcome::RateLimited => TwoFactorAuthenticator::THROTTLED,
            SecondFactorOutcome::Unavailable => TwoFactorAuthenticator::UNAVAILABLE,
            SecondFactorOutcome::Locked => LocalLoginAuthenticator::ACCOUNT_LOCKED,
            default => TwoFactorAuthenticator::WRONG_CODE,
        }, ['retry_after' => $result->retryAfterSeconds]);

        return $this->show($user, $this->page->message($error), $this->page->status($error), true);
    }

    /** @param list<string> $codes */
    private function codes(array $codes): Response
    {
        return $this->page->render('identity_access/security/two_factor_recovery_codes.html.twig', [
            'codes' => $codes,
            'continue' => $this->urls->generate(self::ROUTE),
        ]);
    }

    private function show(AccountUser $user, ?string $error, int $status = Response::HTTP_OK, bool $translated = false): Response
    {
        if ($error !== null && !$translated) {
            $error = $this->page->message(new CustomUserMessageAuthenticationException($error));
        }
        $enrolled = $this->status->enrolled($user->id);
        $challenge = null;
        if (!$enrolled) {
            try {
                $challenge = ($this->begin)($user->id, $user->username);
            } catch (TwoFactorUnavailable) {
                $error ??= $this->page->message(new CustomUserMessageAuthenticationException(TwoFactorAuthenticator::UNAVAILABLE));
                $status = Response::HTTP_SERVICE_UNAVAILABLE;
            }
        }
        $policy = $this->status->policy($user->id);

        return $this->page->render(self::TEMPLATE, [
            'username' => $user->username,
            'enrolled' => $enrolled,
            'challenge' => $challenge,
            'removable' => $policy->allowsRemoval(),
            'deadline' => $policy->deadline(),
            'error' => $error,
        ], $status);
    }
}
