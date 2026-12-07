<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\Platform\Contract\InstallationPaths;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Where a completed login lands, as auth_login_redirect() decided: the page
 * the user asked for, the console, or the graphs, by login_opts. A pending
 * password change or second factor takes precedence. A LoginSuccessEvent
 * listener may still replace the response (the login_options_navigate hook).
 */
final readonly class LoginRedirect
{
    use TargetPathTrait;

    public const string PASSWORD_ROUTE = 'identity_password';

    /** The console realm that decides between index.php and graph_view.php. */
    private const int CONSOLE_REALM = 8;
    private const int OPTION_REFERRER = 1;
    private const int OPTION_CONSOLE = 2;
    private const int OPTION_GRAPHS = 3;

    public function __construct(
        private LoginActivity $activity,
        private RealmAccessChecker $realms,
        private InstallationPaths $paths,
        private UrlGeneratorInterface $urls,
    ) {}

    public function afterLogin(Request $request, TokenInterface $token, string $firewallName): Response
    {
        if ($token->hasAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED)) {
            return new RedirectResponse($this->urls->generate(self::PASSWORD_ROUTE), Response::HTTP_SEE_OTHER);
        }

        return new RedirectResponse($this->landing($request, $token, $firewallName), Response::HTTP_SEE_OTHER);
    }

    private function landing(Request $request, TokenInterface $token, string $firewallName): string
    {
        $user = $token->getUser();
        if (!$user instanceof AccountUser || $user->guest) {
            return $this->paths->path('graph_view.php');
        }

        $console = $this->realms->hasRealm($user->id, self::CONSOLE_REALM);
        $requested = $request->hasSession() ? $this->getTargetPath($request->getSession(), $firewallName) : null;
        if ($request->hasSession()) {
            $this->removeTargetPath($request->getSession(), $firewallName);
        }

        return match ($this->activity->loginOptions($user->id)) {
            self::OPTION_REFERRER => $this->localTarget($request, $requested) ?? $this->home($console),
            self::OPTION_CONSOLE => $this->home($console),
            self::OPTION_GRAPHS => $this->paths->path('graph_view.php'),
            default => $this->home($console),
        };
    }

    private function home(bool $console): string
    {
        return $this->paths->path($console ? 'index.php' : 'graph_view.php');
    }

    /**
     * Only a same-origin path below the installation that is not a logout,
     * as validate_redirect_url() and auth_basename() allowed.
     */
    private function localTarget(Request $request, ?string $target): ?string
    {
        if ($target === null || $target === '') {
            return null;
        }
        $prefix = $request->getSchemeAndHttpHost();
        if (str_starts_with($target, $prefix . '/')) {
            $target = substr($target, strlen($prefix));
        }
        if (!str_starts_with($target, '/') || str_starts_with($target, '//') || str_contains($target, '\\')
            || preg_match('/[\x00-\x20]/', $target) === 1) {
            return null;
        }

        $root = rtrim($this->paths->path(''), '/') . '/';
        $path = (string) parse_url($target, PHP_URL_PATH);
        if (!str_starts_with($path, $root) || basename($path) === 'logout.php' || str_contains($path, '/logout')) {
            return null;
        }

        return $target;
    }
}
