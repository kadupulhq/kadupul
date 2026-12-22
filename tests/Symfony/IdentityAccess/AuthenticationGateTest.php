<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony\IdentityAccess;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AuthenticationGate;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class AuthenticationGateTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?int}> */
    public static function requests(): iterable
    {
        yield 'safe request elsewhere' => ['GET', 'identity_login', 303];
        yield 'unsafe request elsewhere' => ['POST', 'some_mutation', 403];
        yield 'the password change' => ['POST', 'identity_password', null];
        yield 'the logout' => ['POST', 'identity_logout', null];
        yield 'the logout confirmation' => ['GET', 'identity_logout_confirm', null];
    }

    /** @return array<string, list<mixed>> The first two arguments of each requests case. */
    public static function requestRoutes(): array
    {
        return array_map(static fn(array $case): array => array_slice($case, 0, 2), iterator_to_array(self::requests()));
    }

    #[DataProvider('requests')]
    public function testAPendingPasswordChangeClosesEverythingElse(string $method, string $route, ?int $status): void
    {
        $event = $this->event($method, $route, pending: true);

        (new AuthenticationGate($this->tokens(pending: true), $this->urls()))->onRequest($event);

        self::assertSame($status, $event->getResponse()?->getStatusCode());
        if ($status === 303) {
            self::assertSame('/account/password', $event->getResponse()?->headers->get('Location'));
        }
    }

    public function testACompleteSignInAndASubRequestPass(): void
    {
        $complete = $this->event('POST', 'some_mutation', pending: false);
        (new AuthenticationGate($this->tokens(pending: false), $this->urls()))->onRequest($complete);
        self::assertNull($complete->getResponse());

        $sub = new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST);
        (new AuthenticationGate($this->tokens(pending: true), $this->urls()))->onRequest($sub);
        self::assertNull($sub->getResponse());

        $anonymous = $this->event('POST', 'some_mutation', pending: false);
        (new AuthenticationGate(new TokenStorage(), $this->urls()))->onRequest($anonymous);
        self::assertNull($anonymous->getResponse());
    }

    #[DataProvider('requestRoutes')]
    public function testATokenAwaitingItsSecondFactorIsLeftToAccessControl(string $method, string $route): void
    {
        // The forced change applies to the token the second factor issues, so the
        // code form stays reachable instead of bouncing to the password page.
        $pending = new TwoFactorPendingToken(
            new AccountUser(1, 'admin', 0, 'hash', true, false, false, CredentialGeneration::generate()),
            'main',
            100,
            false,
        );
        $pending->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
        $storage = new TokenStorage();
        $storage->setToken($pending);
        $event = $this->event($method, $route, pending: true);

        (new AuthenticationGate($storage, $this->urls()))->onRequest($event);

        self::assertNull($event->getResponse());
    }

    private function event(string $method, string $route, bool $pending): RequestEvent
    {
        $request = Request::create('/anything', $method);
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function tokens(bool $pending): TokenStorage
    {
        $token = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main');
        if ($pending) {
            $token->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
        }
        $storage = new TokenStorage();
        $storage->setToken($token);

        return $storage;
    }

    private function urls(): UrlGeneratorInterface
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/account/password');

        return $urls;
    }
}
