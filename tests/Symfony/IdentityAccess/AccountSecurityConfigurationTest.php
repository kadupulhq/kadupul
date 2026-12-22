<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyPasswordHasher;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LegacyDigestPasswordHasher;
use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * Pins the compiled security configuration of stage (a): the account hasher
 * accepts every format the legacy hasher accepts, and /v1 is deny by default.
 */
final class AccountSecurityConfigurationTest extends TestCase
{
    private Kernel $kernel;
    private ContainerInterface $services;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $this->services = $this->kernel->getContainer()->get('test.service_container');
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function storedFormats(): iterable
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

    /** @return array<string, list<mixed>> The first argument of each storedFormats case. */
    public static function storedHashes(): array
    {
        return array_map(static fn(array $case): array => array_slice($case, 0, 1), iterator_to_array(self::storedFormats()));
    }

    #[DataProvider('storedFormats')]
    public function testAccountHasherVerifiesExactlyAsTheLegacyHasher(string $hash, string $password): void
    {
        $legacy = new LegacyPasswordHasher();

        $this->assertSame($legacy->verify($hash, $password), $this->accountHasher()->verify($hash, $password));
    }

    #[DataProvider('storedHashes')]
    public function testAccountHasherRehashesExactlyWhenTheLegacyHasherDoes(string $hash): void
    {
        $this->assertSame((new LegacyPasswordHasher())->needsRehash($hash), $this->accountHasher()->needsRehash($hash));
    }

    public function testNewHashesUsePhpDefaultOnRawBytes(): void
    {
        $long = str_repeat('x', 100);
        $hash = $this->accountHasher()->hash($long);

        $this->assertSame(password_get_info(password_hash('x', PASSWORD_DEFAULT))['algo'], password_get_info($hash)['algo']);
        // No prehash: PHP's own verify, as older releases use it, accepts it.
        $this->assertTrue(password_verify($long, $hash));
        $this->assertFalse($this->accountHasher()->needsRehash($hash));
    }

    public function testMd5RecordsAlwaysAskForARehash(): void
    {
        // The migrating hasher asks only the current hasher, so the legacy
        // one is asked directly: an MD5 record is never left in place.
        // A stored legacy record: the MD5 digest of "secret".
        $this->assertTrue((new LegacyDigestPasswordHasher())->needsRehash('5ebe2294ecd0e0f08eab7690d2a6ee69'));
    }

    public function testMd5IsNeverProduced(): void
    {
        $this->expectException(\LogicException::class);
        (new LegacyDigestPasswordHasher())->hash('secret');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function apiPaths(): iterable
    {
        yield 'root' => ['/v1', true];
        yield 'root slash' => ['/v1/', true];
        yield 'resource' => ['/v1/devices/7', true];
        yield 'other version prefix' => ['/v10/devices', false];
        yield 'similar word' => ['/v1devices', false];
        yield 'console' => ['/console', false];
    }

    #[DataProvider('apiPaths')]
    public function testRestRoutesRequireFullAuthentication(string $path, bool $guarded): void
    {
        $map = $this->services->get('security.access_map');
        $this->assertInstanceOf(AccessMapInterface::class, $map);

        [$attributes] = $map->getPatterns(Request::create($path));

        $this->assertSame($guarded ? ['IS_AUTHENTICATED_FULLY'] : null, $attributes);
    }

    public function testRestFirewallIsStatelessAndUsesTheAccountChecks(): void
    {
        $map = $this->services->get('security.firewall.map');
        $config = $map->getFirewallConfig(Request::create('/v1/devices'));

        $this->assertNotNull($config);
        $this->assertSame('api', $config->getName());
        $this->assertTrue($config->isStateless());
        $this->assertStringEndsWith('AccountUserProvider', (string) $config->getProvider());
        $this->assertStringEndsWith('AccountUserChecker', (string) $config->getUserChecker());
    }

    public function testSerializedAccountCarriesNoPasswordHash(): void
    {
        $user = new AccountUser(7, 'operator', 0, password_hash('secret', PASSWORD_DEFAULT), true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));

        $serialized = serialize($user);
        $restored = unserialize($serialized);

        $this->assertStringNotContainsString('$2y$', $serialized);
        $this->assertInstanceOf(AccountUser::class, $restored);
        $this->assertNull($restored->getPassword());
        $this->assertTrue($restored->isEqualTo($user));
    }

    public function testAnAccountNeedsAPositiveId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AccountUser(0, 'operator', 0, 'hash', true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedSessions(): iterable
    {
        $valid = ['id' => 7, 'username' => 'operator', 'accountRealm' => 0, 'enabled' => true, 'locked' => false, 'guest' => false, 'credentialGeneration' => str_repeat('a', 64)];
        yield 'zero id' => [['id' => 0] + $valid];
        yield 'string id' => [['id' => '7'] + $valid];
        yield 'missing username' => [array_diff_key($valid, ['username' => true])];
        yield 'string realm' => [['accountRealm' => '0'] + $valid];
        yield 'missing generation' => [array_diff_key($valid, ['credentialGeneration' => true])];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('malformedSessions')]
    public function testAMalformedStoredAccountIsRefused(array $data): void
    {
        $user = (new \ReflectionClass(AccountUser::class))->newInstanceWithoutConstructor();

        $this->expectException(\UnexpectedValueException::class);
        $user->__unserialize($data);
    }

    public function testErasingCredentialsIsADeprecatedNoOpThatKeepsTheHash(): void
    {
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $user = new AccountUser(7, 'operator', 0, $hash, true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
        $deprecations = [];
        // Symfony skips a #[\Deprecated] eraseCredentials(); the password upgrade after sign-in still needs the hash.
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);
        try {
            $user->eraseCredentials();
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $deprecations);
        $this->assertSame($hash, $user->getPassword());
    }

    private function accountHasher(): PasswordHasherInterface
    {
        $factory = $this->services->get('security.password_hasher_factory');
        $this->assertInstanceOf(PasswordHasherFactoryInterface::class, $factory);

        return $factory->getPasswordHasher(AccountUser::class);
    }
}
