<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyPasswordHasher;

use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyPasswordHasher;
use Kadupul\Kernel;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

use function Kadupul\Tests\isolated;

test('native facades retain coercion and explicit options', function (): void {
    isolated(function (): void {
        require dirname(__DIR__, 2) . '/lib/functions.php';
        require dirname(__DIR__, 2) . '/lib/auth.php';
        expect(\compat_password_verify(null, null))->toBeFalse()
            ->and(\compat_password_needs_rehash(null, PASSWORD_DEFAULT))->toBeTrue();
        $hash = \compat_password_hash(null, PASSWORD_BCRYPT, ['cost' => 4]);
        expect(password_verify('', $hash))->toBeTrue()
            ->and(\compat_password_verify(null, $hash))->toBeTrue()
            ->and(\compat_password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 4]))->toBeFalse();
        $scalar = \compat_password_hash(1234, PASSWORD_BCRYPT, ['cost' => 4]);
        expect(\compat_password_verify(1234, $scalar))->toBeTrue()
            ->and(password_verify('1234', $scalar))->toBeTrue()
            ->and(password_verify('existing', \compat_password_hash('existing', PASSWORD_DEFAULT, false)))->toBeTrue();
    });
});

test('existing legacy records', function (string $hash, string $password, bool $expected): void {
    $hasher = new LegacyPasswordHasher();
    expect($hasher->verify($hash, $password))->toBe($expected)
        ->and($hasher->needsRehash($hash))->toBeTrue();
})->with('legacy records');

dataset('legacy records', function (): iterable {
    // Recorded legacy values, never newly generated MD5 credentials.
    yield 'matching' => ['7c4f29407893c334a6cb7a87bf045c0d', 'right', true];
    yield 'wrong' => ['7c4f29407893c334a6cb7a87bf045c0d', 'wrong', false];
    yield 'case remains significant' => ['7C4F29407893C334A6CB7A87BF045C0D', 'right', false];
    yield 'empty record' => ['', 'right', false];
    yield 'malformed record' => ['not-a-hash', 'right', false];
    yield 'empty password primitive' => ['d41d8cd98f00b204e9800998ecf8427e', '', true];
    yield 'NUL input is refused without padding failure' => ['', "\0", false];
});

test('bcrypt uses existing native bytes', function (string $password): void {
    $options = ['cost' => 4];
    $native = password_hash($password, PASSWORD_BCRYPT, $options);
    $hasher = new LegacyPasswordHasher(PASSWORD_BCRYPT, $options);
    expect($hasher->verify($native, $password))->toBeTrue();
    $migrated = $hasher->hash($password);
    expect(password_verify($password, $migrated))->toBeTrue()
        ->and(password_get_info($migrated))->toBe(password_get_info($native))
        ->and($hasher->needsRehash($native))->toBeFalse()
        ->and($hasher->verify($native, 'different'))->toBeFalse()
        ->and($hasher->verify($native, $password . "\0"))->toBe(password_verify($password . "\0", $native));
})->with('native passwords');

dataset('native passwords', function (): iterable {
    yield 'ordinary' => ['existing-passphrase'];
    yield 'empty primitive' => [''];
    yield '72 bytes' => [str_repeat('a', 72)];
    yield 'over 72 bytes' => [str_repeat('a', 73)];
    yield 'over Symfony default limit' => [str_repeat('a', 4097)];
    yield 'multibyte' => [str_repeat('é', 40)];
});

test('explicit algorithm options and rehash policy are preserved', function (): void {
    $hasher = new LegacyPasswordHasher(PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 2, 'threads' => 1]);
    $hash = $hasher->hash("native\0passphrase");
    expect(password_verify("native\0passphrase", $hash))->toBeTrue()
        ->and($hasher->verify($hash, "native\0passphrase"))->toBeTrue()
        ->and($hasher->needsRehash($hash))->toBeFalse()
        ->and((new LegacyPasswordHasher())->needsRehash($hash))->toBeTrue()
        ->and((new LegacyPasswordHasher(PASSWORD_BCRYPT, ['cost' => 5]))->needsRehash(password_hash('existing', PASSWORD_BCRYPT, ['cost' => 4])))->toBeTrue();
});

test('bcrypt hashing still rejects nul instead of changing password bytes', function (): void {
    $this->expectException(\ValueError::class);
    (new LegacyPasswordHasher())->hash("native\0passphrase");
});

test('invalid algorithm still fails', function (): void {
    $this->expectException(\ValueError::class);
    (new LegacyPasswordHasher('invalid'))->hash('passphrase');
});

test('symfony factory uses the compatibility hasher without native bootstrap', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $factory = $kernel->getContainer()->get('test.service_container')->get(PasswordHasherFactoryInterface::class);
        $hasher = $factory->getPasswordHasher('legacy_native');
        expect($hasher)->toBeInstanceOf(LegacyPasswordHasher::class);
        $password = str_repeat('a', 73);
        $hash = $hasher->hash($password);
        expect(password_verify($password, $hash))->toBeTrue()
            ->and($hasher->verify($hash, $password))->toBeTrue()
            ->and($hasher->needsRehash($hash))->toBeFalse()
            ->and(password_get_info($hash))->toBe(password_get_info(password_hash('native-policy', PASSWORD_DEFAULT)))
            ->and(defined('CACTI_VERSION'))->toBeFalse();
    } finally {
        $kernel->shutdown();
    }
});
