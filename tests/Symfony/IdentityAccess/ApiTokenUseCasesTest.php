<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\ApiTokenUseCases;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Command\ApiTokenRefused;
use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Command\IssuedApiToken;
use Kadupul\IdentityAccess\Application\Command\RevokeApiToken;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Query\ListApiTokens;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\User;

// ADR 0016, decision 2: who may be issued a token, its limits, and that only
// a hash is stored.

const NOW = 1_800_000_000;
const USER = 7;
const ADMINISTRATOR = 1;

beforeEach(function (): void {
    $this->tokens = $this->createMock(ApiTokenStore::class);
    $this->accounts = $this->createStub(PasswordCredentialStore::class);
    $this->audit = $this->createStub(AuditTrail::class);
    $this->audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
        $this->events[] = $event;
        if ($this->auditFailure !== null) {
            throw $this->auditFailure;
        }
    });
    $this->events = [];
    $this->auditFailure = null;
    $this->clock = $this->createStub(Clock::class);
    $this->clock->method('now')->willReturn(new \DateTimeImmutable('@' . NOW));
});

test('an issued token stores its hash, generation and expiry', function (): void {
    account();
    $stored = [];
    $this->tokens->expects($this->once())->method('add')->willReturnCallback(function (mixed ...$arguments) use (&$stored): int {
        $stored = $arguments;

        return 41;
    });

    $issued = issue('  nightly export ', 90);

    expect($issued->id)->toBe(41)
        ->and($issued->expires)->toBe(NOW + 90 * 86400)
        ->and([$stored[0], $stored[1]])->toBe([USER, 'nightly export'])
        ->and($stored[2])->toBe($issued->secret->hash())
        ->and($stored[3]->toHex())->toBe(str_repeat('c', 64))
        ->and([$stored[4], $stored[5], $stored[6]])->toBe([NOW, NOW + 90 * 86400, 20])
        ->and(in_array($issued->secret->reveal(), $stored, true))->toBeFalse()
        ->and($this->events)->toHaveCount(1)
        ->and($this->events[0]->json())->not->toContain($issued->secret->reveal())
        ->and([$this->events[0]->actorId, $this->events[0]->action, $this->events[0]->targetId, $this->events[0]->recordedAt])
        ->toBe([ADMINISTRATOR, 'authentication.create_api_token', '41', '2027-01-15T08:00:00Z']);
});

dataset('accepted input', function (): iterable {
    yield 'one character, one day' => ['x', 1];
    yield 'hundred characters, a year' => [str_repeat("\u{00e9}", 100), 365];
});

test('names and lifetimes are accepted at their limits', function (string $name, int $days): void {
    account();
    $this->tokens->expects($this->once())->method('add')->willReturn(1);

    expect(issue($name, $days)->expires)->toBe(NOW + $days * 86400);
})->with('accepted input');

dataset('refused input', function (): iterable {
    yield 'empty name' => ['', 30, ApiTokenRefusal::Name];
    yield 'blank name' => ["  \t ", 30, ApiTokenRefusal::Name];
    yield 'long name' => [str_repeat("\u{00e9}", 101), 30, ApiTokenRefusal::Name];
    yield 'control character' => ["back\nup", 30, ApiTokenRefusal::Name];
    yield 'bidirectional override' => ["back\u{202e}up", 30, ApiTokenRefusal::Name];
    yield 'invalid UTF-8' => ["back\xffup", 30, ApiTokenRefusal::Name];
    yield 'no days' => ['backup', 0, ApiTokenRefusal::Lifetime];
    yield 'negative days' => ['backup', -1, ApiTokenRefusal::Lifetime];
    yield 'over a year' => ['backup', 366, ApiTokenRefusal::Lifetime];
});

test('input outside the limits is refused before anything is stored', function (string $name, int $days, ApiTokenRefusal $reason): void {
    account();
    $this->tokens->expects($this->never())->method('add');

    expect(refusal($name, $days))->toBe($reason);
})->with('refused input');

dataset('ineligible accounts', function (): iterable {
    yield 'disabled' => [['enabled' => false], false];
    yield 'locked' => [['locked' => true], false];
    yield 'must change its password' => [['mustChangePassword' => true], false];
    yield 'must change it but may not' => [['mustChangePassword' => true, 'passwordChangeAllowed' => false], false];
    yield 'guest' => [[], true];
});

test('an ineligible account gets no token', function (array $state, bool $guest): void {
    account($state, $guest);
    $this->tokens->expects($this->never())->method('add');

    expect(refusal('backup', 30))->toBe(ApiTokenRefusal::Account);
})->with('ineligible accounts');

test('an unknown account gets no token', function (): void {
    $this->accounts->method('findAccountById')->willReturn(null);
    $this->tokens->expects($this->never())->method('add');

    expect(refusal('backup', 30))->toBe(ApiTokenRefusal::Account);
});

test('a token is issued only for the generation whose password was confirmed', function (): void {
    account();
    $this->tokens->expects($this->once())->method('add')->willReturn(41);

    expect(issue('backup', 30, CredentialGeneration::fromHex(str_repeat('c', 64)))->id)->toBe(41)
        ->and(refusal('backup', 30, CredentialGeneration::fromHex(str_repeat('d', 64))))->toBe(ApiTokenRefusal::Credentials);
});

test('what the store refuses is not recorded as issued', function (ApiTokenRefusal $reason): void {
    account();
    $this->tokens->expects($this->once())->method('add')->willReturn($reason);

    expect(refusal('backup', 30))->toBe($reason)
        ->and($this->events)->toBe([]);
})->with([ApiTokenRefusal::Account, ApiTokenRefusal::NameTaken, ApiTokenRefusal::Limit]);

test('a token that cannot be recorded does not stay usable', function (): void {
    account();
    $this->auditFailure = new \RuntimeException('Audit sink is unavailable.');
    $this->tokens->method('add')->willReturn(41);
    $this->tokens->expects($this->once())->method('revoke')->with(USER, 41, NOW)->willReturn(true);

    expect(fn() => issue('backup', 30))->toThrow(\RuntimeException::class, 'Audit sink is unavailable.');
});

test('revoking and listing are scoped to the account', function (): void {
    account();
    $this->tokens->expects($this->exactly(2))->method('revoke')->with(USER, 41, NOW)->willReturn(true, false);
    $this->tokens->expects($this->once())->method('forUser')->with(USER, CredentialGeneration::fromHex(str_repeat('c', 64)))->willReturn([]);

    $revoke = new RevokeApiToken($this->tokens, $this->clock, $this->audit);
    expect($revoke(USER, 41, ADMINISTRATOR))->toBeTrue()
        ->and($revoke(USER, 41, ADMINISTRATOR))->toBeFalse()
        ->and(array_map(static fn(AuditEvent $event): array => [$event->actorId, $event->action, $event->targetId], $this->events))
        ->toBe([[ADMINISTRATOR, 'authentication.revoke_api_token', '41']])
        ->and((new ListApiTokens($this->tokens, $this->accounts))(USER))->toBe([]);
});

/** @param array<string, bool> $state */
function account(array $state = [], bool $guest = false): void
{
    $generation = CredentialGeneration::fromHex(str_repeat('c', 64));
    $user = new User(...['id' => USER, 'username' => 'operator', 'accountRealm' => 0, 'credentialGeneration' => $generation] + $state);
    test()->accounts->method('findAccountById')->willReturn(new LocalPasswordAccount($user, 'hash', $guest, $generation));
}

function issue(string $name, int $days, ?CredentialGeneration $confirmed = null): IssuedApiToken
{
    return (new IssueApiToken(test()->accounts, test()->tokens, test()->clock, test()->audit))(USER, $name, $days, ADMINISTRATOR, $confirmed);
}

function refusal(string $name, int $days, ?CredentialGeneration $confirmed = null): ?ApiTokenRefusal
{
    try {
        issue($name, $days, $confirmed);
    } catch (ApiTokenRefused $refused) {
        return $refused->reason;
    }

    return null;
}
