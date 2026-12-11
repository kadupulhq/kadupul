<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller;

use Kadupul\IdentityAccess\Application\Command\ChangePassword;
use Kadupul\IdentityAccess\Application\Command\PasswordChangeResult;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserProvider;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginRedirect;
use Kadupul\Platform\Contract\InstallationPaths;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * auth_changepassword.php on the session firewall. A change ends every
 * other session and remembered login through the credential generation and
 * keeps this one under a new session ID (ADR 0015).
 */
final readonly class PasswordChangeController
{
    /** Stateless with same-origin evidence until the shared CSRF scheme makes it session-bound. */
    public const string CSRF_TOKEN_ID = 'password_change';
    private const string FIREWALL = 'main';

    public function __construct(
        private ChangePassword $changePassword,
        private PasswordCredentialStore $accounts,
        private AccountUserProvider $users,
        private TokenStorageInterface $tokens,
        private CsrfTokenManagerInterface $csrf,
        private ClientAddress $clientAddress,
        private LoginRedirect $redirect,
        private InstallationPaths $paths,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {}

    #[Route('/account/password', name: 'identity_password', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if ($token === null || !$user instanceof AccountUser) {
            return new RedirectResponse($this->urls->generate(LocalLoginAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
        }
        if ($user->guest) {
            return new RedirectResponse($this->paths->path('graph_view.php'), Response::HTTP_SEE_OTHER);
        }
        $post = $request->isMethod('POST');
        $fields = $request->request->all();
        if ($post) {
            $csrf = $fields[LocalLoginAuthenticator::CSRF_FIELD] ?? '';
            if (!is_string($csrf)) {
                throw new BadRequestHttpException('Malformed password change request.');
            }
            // Before any account read, so a cross-site POST changes nothing and ends nothing.
            if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $csrf))) {
                return $this->refusal($this->translator->trans('This form has expired. Submit it again.', [], 'authentication'));
            }
        }

        $account = $this->accounts->findAccountById($user->id);
        if ($account === null || !$account->user->passwordChangeAllowed && $account->user->accountRealm === 0) {
            $message = $account === null ? 'Unable to change password.  User account not found.' : 'You are not allowed to change your password.';

            // Legacy ended the session here; a GET only reports it, so a
            // cross-site link cannot sign anyone out.
            return $post ? $this->leave($request, $message) : $this->refusal($this->translator->trans($message, [], 'console'));
        }
        if ($account->user->accountRealm !== 0) {
            $this->flash($request, 'error', 'LDAP/AD based password change not supported.');

            return new RedirectResponse($this->paths->path('index.php'), Response::HTTP_SEE_OTHER);
        }

        $error = null;
        if ($post) {
            $current = $fields['current_password'] ?? '';
            $password = $fields['password'] ?? '';
            $confirm = $fields['password_confirm'] ?? '';
            if (!is_string($current) || !is_string($password) || !is_string($confirm)) {
                throw new BadRequestHttpException('Malformed password change request.');
            }

            $result = ($this->changePassword)($user->id, $current, $password, $confirm, $this->clientAddress->of($request) ?? '');
            if ($result->isChanged()) {
                return $this->changed($request, $user);
            }
            if ($result->status === PasswordChangeResult::STATUS_ACCOUNT_LOCKED
                || $result->status === PasswordChangeResult::STATUS_ACCOUNT_INELIGIBLE) {
                return $this->leave($request, LocalLoginAuthenticator::ACCOUNT_LOCKED);
            }
            if ($result->status === PasswordChangeResult::STATUS_NOT_ALLOWED) {
                return $this->leave($request, 'You are not allowed to change your password.');
            }
            $error = $this->message($result);
        }

        return $this->form($request, $token->hasAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED), $account->storedPasswordHash() !== '', $error);
    }

    private function refusal(string $message): Response
    {
        return new Response(
            $this->twig->render('identity_access/security/password_refused.html.twig', ['error' => $message]),
            Response::HTTP_FORBIDDEN,
            ['Cache-Control' => 'private, no-store']
        );
    }

    private function form(Request $request, bool $forced, bool $asksCurrent, ?string $error, int $status = Response::HTTP_OK): Response
    {
        $policy = $this->accounts->complexityPolicy();

        return new Response(
            $this->twig->render('identity_access/security/password_change.html.twig', [
                'forced' => $forced,
                'asks_current' => $asksCurrent,
                'error' => $error,
                'policy' => $policy,
                'history' => $this->accounts->passwordHistoryDepth(),
                'username' => $this->tokens->getToken()?->getUserIdentifier(),
            ]),
            $request->isMethod('POST') && $error !== null && $status === Response::HTTP_OK ? Response::HTTP_UNPROCESSABLE_ENTITY : $status,
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * The generation rotated, so the stored token no longer matches the
     * account: replace it with a fresh one and a new session ID, dropping the
     * forced-change mark with the old token.
     */
    private function changed(Request $request, AccountUser $user): Response
    {
        $refreshed = $this->users->loadUserByIdentifier((string) $user->id);
        $token = new PostAuthenticationToken($refreshed, self::FIREWALL, $refreshed->getRoles());
        $this->tokens->setToken($token);
        $session = $request->getSession();
        $session->migrate(true);
        $this->flash($request, 'info', 'Password successfully changed.');

        return $this->redirect->afterLogin($request, $token, self::FIREWALL);
    }

    /** Ends this session too, as legacy did for a lockout, a lost account or a withdrawn permission. */
    private function leave(Request $request, string $message): Response
    {
        $this->tokens->setToken(null);
        $session = $request->getSession();
        $session->invalidate();
        $session->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new CustomUserMessageAuthenticationException($message));

        return new RedirectResponse($this->urls->generate(LocalLoginAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
    }

    private function message(PasswordChangeResult $result): string
    {
        return match ($result->status) {
            PasswordChangeResult::STATUS_CURRENT_PASSWORD_INVALID => $this->translator->trans('Your current password is not correct. Please try again.', [], 'console'),
            PasswordChangeResult::STATUS_COMPLEXITY_VIOLATION => $this->complexityMessage($result->complexityViolations[0] ?? 'min_length'),
            PasswordChangeResult::STATUS_PASSWORD_IN_HISTORY => $this->translator->trans('You cannot use a previously entered password!', [], 'console'),
            PasswordChangeResult::STATUS_CONFIRMATION_MISMATCH => $this->translator->trans('Your new passwords do not match, please retype.', [], 'console'),
            PasswordChangeResult::STATUS_PASSWORD_REUSED => $this->translator->trans('Your new password cannot be the same as the old password. Please try again.', [], 'console'),
            default => $this->translator->trans('This form has expired. Submit it again.', [], 'authentication'),
        };
    }

    /** secpass_check_pass(): the first rule the password breaks. */
    private function complexityMessage(string $violation): string
    {
        return match ($violation) {
            'require_number' => $this->translator->trans('Your password must contain at least 1 numerical character!', [], 'console'),
            'require_mixed_case' => $this->translator->trans('Your password must contain a mix of lower case and upper case characters!', [], 'console'),
            'require_special' => $this->translator->trans('Your password must contain at least 1 special character!', [], 'console'),
            default => $this->translator->trans('Password must be at least %d characters!', ['%d' => $this->accounts->complexityPolicy()->minimumLength], 'console'),
        };
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($message, [], 'console'));
        }
    }
}
