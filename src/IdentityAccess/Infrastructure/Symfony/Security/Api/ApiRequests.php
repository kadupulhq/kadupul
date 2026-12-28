<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AuthenticatedActor;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Which requests the api firewall serves, and the account each one runs as. */
final readonly class ApiRequests
{
    public function __construct(
        private RequestStack $requests,
        private TokenStorageInterface $tokens,
        #[Autowire(service: 'security.firewall.map')]
        private FirewallMap $firewalls,
    ) {}

    public function matches(Request $request): bool
    {
        return $this->firewalls->getFirewallConfig($request)?->getName() === AuthenticatedActor::API_FIREWALL;
    }

    /**
     * The values a browser session would hold for the token's account, so the
     * session adapters apply their own account checks to it. Empty when the
     * request has no token, and null when it is not an API request.
     *
     * @return array<string, int|string>|null
     */
    public function sessionValues(): ?array
    {
        $request = $this->requests->getMainRequest();
        if ($request === null || !$this->matches($request)) {
            return null;
        }
        $token = $this->tokens->getToken();
        $user = $token?->getUser();

        return AuthenticatedActor::from($token) !== null && $user instanceof AccountUser
            ? ['sess_user_id' => $user->id, 'sess_user_credential' => $user->getCredentialGeneration()]
            : [];
    }
}
