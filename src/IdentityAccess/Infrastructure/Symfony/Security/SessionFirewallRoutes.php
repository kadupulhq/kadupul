<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Selects the session firewall (ADR 0015 stage b). It stays off in
 * production, where the legacy login is still the only issuer of sessions,
 * until stage e1 enables it for every page.
 */
final readonly class SessionFirewallRoutes implements RequestMatcherInterface
{
    // Exact paths: /logout/message and other existing routes stay on their firewalls.
    private const string PATTERN = '#\A/(?:login|login/two-factor|logout|logout/confirm|account/password|account/two-factor)\z#';

    public function __construct(
        #[Autowire(param: 'kadupul.security.session_firewall')]
        private bool $enabled,
    ) {}

    #[\Override]
    public function matches(Request $request): bool
    {
        return $this->enabled && preg_match(self::PATTERN, $request->getPathInfo()) === 1;
    }
}
