<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Domain\AuthMethod;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Event\LoginFormEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The login form, for the login route and for refusals the authenticator answers itself. */
final readonly class LoginPage
{
    public const string THROTTLED = 'Too many login attempts. Wait {count, plural, one {{number} minute} other {{number} minutes}} and try again.';
    public const string FORM_EXPIRED = 'This login form has expired. Sign in again.';

    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
        private LoginActivity $activity,
        private EventDispatcherInterface $events,
    ) {}

    public function render(Request $request, ?AuthenticationException $error, string $lastUsername, int $status = Response::HTTP_OK): Response
    {
        $message = $error === null ? null : $this->message($error);
        $event = $this->events->dispatch(new LoginFormEvent(
            $request,
            $this->translator->trans('Login to Kadupul', [], 'console'),
            $this->realms($request),
            $message,
        ));
        $response = $event->getResponse() ?? new Response($this->page($event, $lastUsername), $status, ['Cache-Control' => 'private, no-store']);
        if ($error instanceof TooManyLoginAttemptsAuthenticationException) {
            // Kept on a plugin's replacement page too.
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
            $retryAfter = $request->attributes->get(LoginThrottlingLimiter::RETRY_AFTER_ATTRIBUTE);
            if (is_int($retryAfter)) {
                $response->headers->set('Retry-After', (string) $retryAfter);
            }
        }

        return $response;
    }

    /**
     * The template escapes everything it prints. Plugin markup is placed
     * between its blocks here, unescaped, because plugins are trusted
     * in-process code that escapes its own output (LoginFormEvent).
     */
    private function page(LoginFormEvent $event, string $lastUsername): string
    {
        $template = $this->twig->load('identity_access/security/login.html.twig');
        $context = ['form' => $event, 'last_username' => $lastUsername];

        return $template->renderBlock('top', $context)
            . implode('', $event->before())
            . $template->renderBlock('credentials', $context)
            . implode('', $event->after())
            . $template->renderBlock('bottom', $context);
    }

    /**
     * Legacy wording; an unknown username, a wrong password and a disabled
     * account read the same.
     */
    private function message(AuthenticationException $error): string
    {
        return match (true) {
            $error instanceof TooManyLoginAttemptsAuthenticationException => $this->translator->trans(
                self::THROTTLED,
                ['count' => $minutes = self::minutes($error), 'number' => $minutes],
                'authentication+intl-icu',
            ),
            $error instanceof InvalidCsrfTokenException => $this->translator->trans(self::FORM_EXPIRED, [], 'authentication'),
            $error instanceof CustomUserMessageAuthenticationException,
            $error instanceof CustomUserMessageAccountStatusException => $this->translator->trans($error->getMessageKey(), [], 'console'),
            $error instanceof LockedException => $this->translator->trans(LocalLoginAuthenticator::ACCOUNT_LOCKED, [], 'console'),
            $error instanceof AccountStatusException => $this->translator->trans(LocalLoginAuthenticator::LOGIN_FAILED, [], 'console'),
            default => $this->translator->trans(LocalLoginAuthenticator::LOGIN_FAILED, [], 'console'),
        };
    }

    private static function minutes(TooManyLoginAttemptsAuthenticationException $error): int
    {
        $minutes = $error->getMessageData()['%minutes%'] ?? null;

        return is_int($minutes) && $minutes > 0 ? $minutes : 1;
    }

    /**
     * get_auth_realms(true) for the form: Local or LDAP under auth_method 3,
     * Local and every enabled domain under 4, preselecting the submitted one.
     *
     * @return array<array-key, array{name: string, selected: bool}>
     */
    private function realms(Request $request): array
    {
        $realms = match (AuthMethod::tryFrom($this->activity->authMethod())) {
            AuthMethod::Ldap => [
                '1' => ['name' => $this->translator->trans('Local', [], 'console'), 'selected' => false],
                '2' => ['name' => $this->translator->trans('LDAP', [], 'console'), 'selected' => true],
            ],
            AuthMethod::MultipleDomains => $this->domains(),
            default => [],
        };

        $submitted = $request->request->all()[LocalLoginAuthenticator::REALM_FIELD] ?? null;
        if (is_string($submitted) && isset($realms[$submitted])) {
            foreach ($realms as $value => $realm) {
                $realms[$value]['selected'] = (string) $value === $submitted;
            }
        }

        return $realms;
    }

    /** @return array<array-key, array{name: string, selected: bool}> */
    private function domains(): array
    {
        $domains = $this->activity->loginDomains();
        if ($domains === []) {
            return [];
        }

        $default = false;
        $realms = [];
        foreach ($domains as $domain) {
            $realms[1000 + $domain['id']] = ['name' => $domain['name'], 'selected' => $domain['default']];
            $default = $default || $domain['default'];
        }

        return [0 => ['name' => $this->translator->trans('Local', [], 'console'), 'selected' => !$default]] + $realms;

    }
}
