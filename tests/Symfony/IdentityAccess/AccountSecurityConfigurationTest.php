<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\AccountSecurityConfiguration;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyPasswordHasher;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LegacyDigestPasswordHasher;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\EventListener\CheckCredentialsListener;

// Pins the compiled security configuration of stage (a): the account hasher
// accepts every format the legacy hasher accepts, and /v1 is deny by default.

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $this->services = $this->kernel->getContainer()->get('test.service_container');
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

/**
 * @return iterable<string, array{string, string}>
 */
function storedFormats(): iterable
{
    $bcrypt = password_hash('secret', PASSWORD_BCRYPT);
    yield 'current default' => [password_hash('secret', PASSWORD_DEFAULT), 'secret'];
    yield 'bcrypt cost 4' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]), 'secret'];
    yield 'bcrypt' => [$bcrypt, 'secret'];
    yield 'bcrypt wrong password' => [$bcrypt, 'Secret'];
    if (defined('PASSWORD_ARGON2ID')) {
        yield 'argon2id' => [password_hash('secret', PASSWORD_ARGON2ID), 'secret'];
    }
    yield 'crypt md5' => [crypt('secret', '$1$kadupul$'), 'secret'];
    yield 'crypt sha512' => [crypt('secret', '$6$rounds=5000$kadupul$'), 'secret'];
    yield 'crypt sha512 wrong password' => [crypt('secret', '$6$rounds=5000$kadupul$'), 'other'];
    yield 'md5' => [md5('secret'), 'secret'];
    yield 'md5 wrong password' => [md5('secret'), 'other'];
    yield 'uppercase md5' => [strtoupper(md5('secret')), 'secret'];
    yield 'empty hash' => ['', ''];
    yield 'empty hash md5 of empty' => [md5(''), ''];
    yield 'invalid hash' => ['not-a-hash', 'not-a-hash'];
    yield 'NUL in attempt' => [$bcrypt, "se\0cret"];
    yield 'NUL after valid prefix' => [$bcrypt, "secret\0"];
    yield 'NUL against md5' => [md5('secret'), "secret\0"];
    $long = str_repeat('x', 100);
    yield 'over 72 bytes' => [password_hash($long, PASSWORD_DEFAULT), $long];
    yield 'over 72 bytes truncated match' => [password_hash($long, PASSWORD_DEFAULT), str_repeat('x', 72) . 'y'];
}

dataset('stored hashes', function (): array {
    return array_map(static fn(array $case): array => array_slice($case, 0, 1), iterator_to_array(storedFormats()));
});

test('account hasher verifies exactly as the legacy hasher', function (string $hash, string $password): void {
    $legacy = new LegacyPasswordHasher();

    expect(accountHasher()->verify($hash, $password))->toBe($legacy->verify($hash, $password));
})->with(storedFormats(...));

test('account hasher rehashes exactly when the legacy hasher does', function (string $hash): void {
    expect(accountHasher()->needsRehash($hash))->toBe((new LegacyPasswordHasher())->needsRehash($hash));
})->with('stored hashes');

test('new hashes use php default on raw bytes', function (): void {
    $long = str_repeat('x', 100);
    $hash = accountHasher()->hash($long);

    expect(password_get_info($hash)['algo'])->toBe(password_get_info(password_hash('x', PASSWORD_DEFAULT))['algo']);
    // No prehash: PHP's own verify, as older releases use it, accepts it.
    expect(password_verify($long, $hash))->toBeTrue()
        ->and(accountHasher()->needsRehash($hash))->toBeFalse();
});

test('md5 records always ask for a rehash', function (): void {
    // The migrating hasher asks only the current hasher, so the legacy
    // one is asked directly: an MD5 record is never left in place.
    // A stored legacy record: the MD5 digest of "secret".
    expect((new LegacyDigestPasswordHasher())->needsRehash('5ebe2294ecd0e0f08eab7690d2a6ee69'))->toBeTrue();
});

test('md5 is never produced', function (): void {
    $this->expectException(\LogicException::class);
    (new LegacyDigestPasswordHasher())->hash('secret');
});

dataset('api paths', function (): iterable {
    yield 'root' => ['/v1', true];
    yield 'root slash' => ['/v1/', true];
    yield 'resource' => ['/v1/devices/7', true];
    yield 'other version prefix' => ['/v10/devices', false];
    yield 'similar word' => ['/v1devices', false];
    yield 'console' => ['/console', false];
});

test('rest routes require full authentication', function (string $path, bool $guarded): void {
    $map = $this->services->get('security.access_map');
    expect($map)->toBeInstanceOf(AccessMapInterface::class);

    [$attributes] = $map->getPatterns(Request::create($path));

    expect($attributes)->toBe($guarded ? ['IS_AUTHENTICATED_FULLY'] : null);
})->with('api paths');

test('rest firewall is stateless and uses the account checks', function (): void {
    $map = $this->services->get('security.firewall.map');
    $config = $map->getFirewallConfig(Request::create('/v1/devices'));

    expect($config)->not->toBeNull()
        ->and($config->getName())->toBe('api')
        ->and($config->isStateless())->toBeTrue()
        ->and((string) $config->getProvider())->toEndWith('AccountUserProvider')
        ->and((string) $config->getUserChecker())->toEndWith('AccountUserChecker');
});

test('serialized account carries no password hash', function (): void {
    $hash = password_hash('secret', PASSWORD_DEFAULT);
    $user = new AccountUser(7, 'operator', 0, $hash, true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));

    $serialized = serialize($user);
    $restored = unserialize($serialized);

    expect($user->getPassword())->toBe($hash)
        ->and($serialized)->not->toContain($hash)
        ->and($restored)->toBeInstanceOf(AccountUser::class)
        ->and($restored->getPassword())->toBeNull()
        ->and($restored->isEqualTo($user))->toBeTrue();
});

test('an account needs a positive id', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new AccountUser(0, 'operator', 0, 'hash', true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
});

dataset('malformed sessions', function (): iterable {
    $valid = ['id' => 7, 'username' => 'operator', 'accountRealm' => 0, 'enabled' => true, 'locked' => false, 'guest' => false, 'credentialGeneration' => str_repeat('a', 64)];
    yield 'zero id' => [['id' => 0] + $valid];
    yield 'string id' => [['id' => '7'] + $valid];
    yield 'missing username' => [array_diff_key($valid, ['username' => true])];
    yield 'string realm' => [['accountRealm' => '0'] + $valid];
    yield 'missing generation' => [array_diff_key($valid, ['credentialGeneration' => true])];
});

test('a malformed stored account is refused', function (array $data): void {
    $user = (new \ReflectionClass(AccountUser::class))->newInstanceWithoutConstructor();

    $this->expectException(\UnexpectedValueException::class);
    $user->__unserialize($data);
})->with('malformed sessions');

// Keep the original parity case name. Symfony 8 erases the submitted password
// on the passport while the live account still needs its hash for upgrades.
test('erasing credentials is a deprecated no op that keeps the hash', function (): void {
    $hash = accountHasher()->hash('secret');
    $user = new AccountUser(7, 'operator', 0, $hash, true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
    $credentials = new PasswordCredentials('secret');
    $passport = new Passport(new UserBadge('operator', static fn(): AccountUser => $user), $credentials);
    $listener = new CheckCredentialsListener($this->services->get('security.password_hasher_factory'));
    $listener->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));

    expect($credentials->isResolved())->toBeTrue()
        ->and($passport->getUser()->getPassword())->toBe($hash)
        ->and(fn() => $credentials->getPassword())->toThrow(\Symfony\Component\Security\Core\Exception\LogicException::class);
});

function accountHasher(): PasswordHasherInterface
{
    $factory = test()->services->get('security.password_hasher_factory');
    expect($factory)->toBeInstanceOf(PasswordHasherFactoryInterface::class);

    return $factory->getPasswordHasher(AccountUser::class);
}
