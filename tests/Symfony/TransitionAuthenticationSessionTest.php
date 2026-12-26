<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TransitionAuthenticationSession;

use Kadupul\IdentityAccess\Application\Command\TransitionAuthenticationSession;
use Kadupul\IdentityAccess\Application\Port\AuthenticationTransitionAccounts;
use Kadupul\IdentityAccess\Application\Port\AuthenticationTransitionSession;

test('login checks eligibility before rotating and binding', function (): void {
    $events = [];
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->expects($this->once())->method('find')->with(42)->willReturn(['enabled' => 'on', 'locked' => '', 'password' => 'stored']);
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->expects($this->once())->method('takeCookieCredential')->willReturnCallback(static function () use (&$events): null {
        $events[] = 'take';
        return null;
    });
    $session->expects($this->once())->method('isActive')->willReturnCallback(static function () use (&$events): bool {
        $events[] = 'active';
        return true;
    });
    $session->expects($this->once())->method('regenerate')->willReturnCallback(static function () use (&$events): bool {
        $events[] = 'regenerate';
        return true;
    });
    $session->expects($this->once())->method('clearPermissionCaches')->willReturnCallback(static function () use (&$events): void {
        $events[] = 'clear';
    });
    $session->expects($this->once())->method('bindCredential')->with(42)->willReturnCallback(static function () use (&$events): void {
        $events[] = 'bind';
    });
    $session->expects($this->once())->method('logCompleted')->with(42, 'login')->willReturnCallback(static function () use (&$events): void {
        $events[] = 'log';
    });

    expect((new TransitionAuthenticationSession($accounts, $session))(42, 'login'))->toBeTrue()
        ->and($events)->toBe(['take', 'active', 'regenerate', 'clear', 'bind', 'log']);
});

test('locked account is refused before any session mutation', function (): void {
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->method('find')->willReturn(['enabled' => 'on', 'locked' => 'on', 'password' => 'stored']);
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->method('takeCookieCredential')->willReturn(null);
    $session->expects($this->once())->method('logBlocked')->with(42, 'basic_auth');
    $session->expects($this->never())->method('regenerate');
    $session->expects($this->never())->method('clearPermissionCaches');
    $session->expects($this->never())->method('bindCredential');

    expect((new TransitionAuthenticationSession($accounts, $session))(42, 'basic_auth'))->toBeFalse();
});

test('disabled guest retains the native exception', function (): void {
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->method('find')->willReturn(['enabled' => '', 'locked' => '', 'password' => '']);
    $accounts->method('guestId')->willReturn(7);
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->method('takeCookieCredential')->willReturn(null);
    $session->method('isActive')->willReturn(false);
    $session->expects($this->never())->method('regenerate');
    $session->expects($this->once())->method('bindCredential')->with(7);

    expect((new TransitionAuthenticationSession($accounts, $session))(7, 'guest'))->toBeTrue();
});

test('cookie restore requires the exact admitted binding and keeps it', function (): void {
    $generation = str_repeat('a', 64);
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->method('find')->willReturn(['enabled' => 'on', 'locked' => '', 'password' => 'stored']);
    $accounts->expects($this->once())->method('credentialGeneration')->with(42, 'stored')->willReturn($generation);
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->method('takeCookieCredential')->willReturn(['user_id' => 42, 'generation' => $generation]);
    $session->method('isActive')->willReturn(true);
    $session->expects($this->once())->method('regenerate')->willReturn(true);
    $session->expects($this->once())->method('bindRestoredCredential')->with($generation);
    $session->expects($this->never())->method('bindCredential');

    expect((new TransitionAuthenticationSession($accounts, $session))(42, 'cookie_restore'))->toBeTrue();
});

test('cookie credential mismatch refuses before rotation', function (): void {
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->method('find')->willReturn(['enabled' => 'on', 'locked' => '', 'password' => 'stored']);
    $accounts->expects($this->never())->method('credentialGeneration');
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->method('takeCookieCredential')->willReturn(['user_id' => 9, 'generation' => str_repeat('a', 64)]);
    $session->expects($this->never())->method('regenerate');
    $session->expects($this->never())->method('clearPermissionCaches');

    expect((new TransitionAuthenticationSession($accounts, $session))(42, 'cookie_restore'))->toBeFalse();
});

test('failed session regeneration does not bind an identity', function (): void {
    $accounts = $this->createMock(AuthenticationTransitionAccounts::class);
    $accounts->method('find')->willReturn(['enabled' => 'on', 'locked' => '', 'password' => 'stored']);
    $session = $this->createMock(AuthenticationTransitionSession::class);
    $session->method('takeCookieCredential')->willReturn(null);
    $session->method('isActive')->willReturn(true);
    $session->method('regenerate')->willReturn(false);
    $session->expects($this->once())->method('logTransitionFailure')->with(42, 'login');
    $session->expects($this->never())->method('clearPermissionCaches');
    $session->expects($this->never())->method('bindCredential');
    $session->expects($this->never())->method('logCompleted');

    expect((new TransitionAuthenticationSession($accounts, $session))(42, 'login'))->toBeFalse();
});
