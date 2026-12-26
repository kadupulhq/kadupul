<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\AuthenticationGate;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AuthenticationGate;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/** @return iterable<string, array{string, string, ?int}> */
function requests(): iterable
{
    yield 'safe request elsewhere' => ['GET', 'identity_login', 303];
    yield 'unsafe request elsewhere' => ['POST', 'some_mutation', 403];
    yield 'the password change' => ['POST', 'identity_password', null];
    yield 'the logout' => ['POST', 'identity_logout', null];
    yield 'the logout confirmation' => ['GET', 'identity_logout_confirm', null];
}

dataset('request routes', function (): array {
    return array_map(static fn(array $case): array => array_slice($case, 0, 2), iterator_to_array(requests()));
});

test('a pending password change closes everything else', function (string $method, string $route, ?int $status): void {
    $event = event($method, $route, pending: true);

    (new AuthenticationGate(tokens(pending: true), urls()))->onRequest($event);

    expect($event->getResponse()?->getStatusCode())->toBe($status);
    if ($status === 303) {
        expect($event->getResponse()?->headers->get('Location'))->toBe('/account/password');
    }
})->with(requests(...));

test('a complete sign in and a sub request pass', function (): void {
    $complete = event('POST', 'some_mutation', pending: false);
    (new AuthenticationGate(tokens(pending: false), urls()))->onRequest($complete);
    expect($complete->getResponse())->toBeNull();

    $sub = new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST);
    (new AuthenticationGate(tokens(pending: true), urls()))->onRequest($sub);
    expect($sub->getResponse())->toBeNull();

    $anonymous = event('POST', 'some_mutation', pending: false);
    (new AuthenticationGate(new TokenStorage(), urls()))->onRequest($anonymous);
    expect($anonymous->getResponse())->toBeNull();
});

test('a token awaiting its second factor is left to access control', function (string $method, string $route): void {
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
    $event = event($method, $route, pending: true);

    (new AuthenticationGate($storage, urls()))->onRequest($event);

    expect($event->getResponse())->toBeNull();
})->with('request routes');

function event(string $method, string $route, bool $pending): RequestEvent
{
    $request = Request::create('/anything', $method);
    $request->attributes->set('_route', $route);

    return new RequestEvent(test()->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
}

function tokens(bool $pending): TokenStorage
{
    $token = new UsernamePasswordToken(new InMemoryUser('admin', null), 'main');
    if ($pending) {
        $token->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
    }
    $storage = new TokenStorage();
    $storage->setToken($token);

    return $storage;
}

function urls(): UrlGeneratorInterface
{
    $urls = test()->createStub(UrlGeneratorInterface::class);
    $urls->method('generate')->willReturn('/account/password');

    return $urls;
}
