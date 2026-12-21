<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\AccountProfileGateway;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\Platform\Contract\InstallationPaths;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class AccountProfileController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'account_profile';
    private const string UNAVAILABLE = 'Account profile is temporarily unavailable. Reload before retrying.';

    /**
     * The login and second factor routes exist only while the session firewall is on
     * (config/routes/identity_access_security.yaml).
     */
    public function __construct(
        #[Autowire(param: 'kadupul.security.session_firewall')]
        private bool $sessionFirewall,
    ) {}

    #[Route('/account/profile', name: 'account_profile', methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function edit(
        Request $request,
        #[CurrentUser]
        ?SessionIdentity $user,
        AccountProfileGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        Environment $twig,
        TranslatorInterface $translator,
    ): Response {
        if ($user === null) {
            return $this->text('Access denied.', 401, $translator);
        }

        $query = $request->query->all();
        if ((isset($query['saved']) && !is_string($query['saved'])) || (isset($query['reset']) && !is_string($query['reset']))) {
            return $this->text('Invalid profile query.', 400, $translator);
        }
        $rawTab = $query['tab'] ?? 'general';
        if (!is_string($rawTab) || ($rawTab !== '' && preg_match('/\A[a-zA-Z_]{1,40}\z/D', $rawTab) !== 1)) {
            return $this->text('Invalid profile tab.', 400, $translator);
        }
        $tab = $rawTab !== '' ? $rawTab : 'general';

        try {
            $state = $gateway->find($user->actor->id, $tab, $request->isSecure());
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $status = 200;
        $errorMessage = null;
        $invalidField = null;
        $submittedFullName = $state->fullName;
        $submittedEmail = $state->emailAddress;
        /** @var array<string, string>|null $submittedSettings */
        $submittedSettings = null;

        if ($request->isMethod('POST')) {
            $status = 422;
            $post = $request->request->all();
            $token = $post['_token'] ?? null;
            $fullName = $post['full_name'] ?? '';
            $email = $post['email_address'] ?? '';
            $rawSettings = $post['settings'] ?? [];

            if (!is_string($fullName) || !is_string($email) || !is_array($rawSettings)) {
                return $this->text('Invalid account profile submission.', 400, $translator);
            }

            $parsedSettings = [];
            foreach ($rawSettings as $sk => $sv) {
                if (!is_string($sk) || !is_scalar($sv) || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $sk) !== 1) {
                    return $this->text('Invalid account profile submission.', 400, $translator);
                }
                if ($sk !== 'auth_credential_generation') {
                    $parsedSettings[$sk] = (string) $sv;
                }
            }

            $submittedFullName = trim($fullName);
            $submittedEmail = trim($email);
            $submittedSettings = $parsedSettings;

            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('account_profile_edit', $token))) {
                $errorMessage = $translator->trans('The form token is invalid. Reload the page and try again.', [], self::DOMAIN);
            } else {
                try {
                    $gateway->save($user->actor->id, $state->currentTab, $submittedFullName, $submittedEmail, $parsedSettings);

                    return new RedirectResponse($urls->generate('account_profile', [
                        'tab' => $state->currentTab,
                        'saved' => '1',
                    ]), 303, self::HEADERS);
                } catch (AccountProfileRejected $error) {
                    $errorMessage = $translator->trans($error->getMessage(), $error->parameters, self::DOMAIN);
                    $invalidField = $error->field;
                } catch (\Throwable) {
                    $status = 502;
                    $errorMessage = $translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN);
                }
            }
        }

        $saved = $request->isMethod('GET') && ($query['saved'] ?? null) === '1';
        $reset = $request->isMethod('GET') && ($query['reset'] ?? null) === '1';

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/account_profile.html.twig', [
            'state' => $state,
            'two_factor_available' => $this->sessionFirewall,
            'full_name' => $submittedFullName,
            'email_address' => $submittedEmail,
            'submitted_settings' => $submittedSettings,
            'error_message' => $errorMessage,
            'invalid_field' => $invalidField,
            'saved' => $saved,
            'reset' => $reset,
        ]), $status, self::HEADERS);
    }

    #[Route('/account/profile/reset', name: 'account_profile_reset', methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function reset(
        Request $request,
        #[CurrentUser]
        ?SessionIdentity $user,
        AccountProfileGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($user === null) {
            return $this->text('Access denied.', 401, $translator);
        }

        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $rawTab = $post['tab'] ?? 'general';
        $settingName = $post['setting_name'] ?? '';

        if (!is_string($rawTab) || !is_string($settingName) || preg_match('/\A[a-zA-Z_]{1,40}\z/D', $rawTab) !== 1) {
            return $this->text('Invalid user setting reset request.', 400, $translator);
        }
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('account_profile_reset', $token))) {
            return $this->text('The form token is invalid. Reload the page and try again.', 403, $translator);
        }

        try {
            if ($settingName !== '') {
                $gateway->resetSetting($user->actor->id, $rawTab, $settingName);
            } else {
                $gateway->resetAll($user->actor->id, $rawTab);
            }
        } catch (AccountProfileRejected $error) {
            return $this->text($error->getMessage(), 422, $translator);
        } catch (\Throwable) {
            return $this->text('Reset outcome is uncertain. Reload before retrying.', 502, $translator);
        }

        return new RedirectResponse($urls->generate('account_profile', [
            'tab' => $rawTab,
            'reset' => '1',
        ]), 303, self::HEADERS);
    }

    #[Route('/account/profile/logout-everywhere', name: 'account_profile_logout_everywhere', methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function logoutEverywhere(
        Request $request,
        #[CurrentUser]
        ?SessionIdentity $user,
        AccountProfileGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        InstallationPaths $paths,
        TranslatorInterface $translator,
    ): Response {
        if ($user === null) {
            return $this->text('Access denied.', 401, $translator);
        }

        $token = $request->request->all()['_token'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('account_profile_logout_everywhere', $token))) {
            return $this->text('The form token is invalid. Reload the page and try again.', 403, $translator);
        }

        if (!$gateway->logoutEverywhere($user->actor->id)) {
            return new Response($translator->trans('Logout Everywhere could not be completed. Try again.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        return new RedirectResponse(
            $this->sessionFirewall ? $urls->generate(LocalLoginAuthenticator::ROUTE) : $paths->path('login.php'),
            303,
            self::HEADERS,
        );
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
