<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Persistence\InstallationRealmGrantManager;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkStore;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PlatformConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deleting a link through the store must expire the realm answers that an
 * existing viewer session cached for it. The viewer requests run the real
 * link.php, realm cache and session storage through the native link fixture.
 */
final class LinkRevocationCachedRealmTest extends TestCase
{
    private string $directory;
    private ?\PDO $server = null;
    private ?string $schema = null;
    /** @var array<string, string> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/native-link-revocation-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null && $this->schema !== null) {
            $this->server->exec('DROP DATABASE `' . $this->schema . '`');
        }
        foreach ([...glob($this->directory . '/include/*') ?: [], ...glob($this->directory . '/*') ?: []] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->directory . '/include')) {
            rmdir($this->directory . '/include');
        }
        rmdir($this->directory);
    }

    #[DataProvider('storages')]
    public function testDeletedLinkExpiresEveryHolderCachedRealm(string $storage): void
    {
        $this->viewer($storage, 'init');
        $before = $this->viewer($storage, 'viewer');
        self::assertStringContainsString('<iframe id="content"', $before['output']);
        self::assertTrue($before['realms'][10001]);

        $db = $this->connection($storage);
        // 11 holds the realm through group 3; 12 holds only another link's realm.
        $db->exec("INSERT INTO user_auth VALUES(11,'member','on','','','member-hash',0,0),(12,'other','on','','','other-hash',0,0)");
        $db->exec("INSERT INTO user_auth_group VALUES(3,'on')");
        $db->exec('INSERT INTO user_auth_group_realm VALUES(3,10001)');
        $db->exec('INSERT INTO user_auth_group_members VALUES(11,3)');
        $db->exec('INSERT INTO user_auth_realm VALUES(12,10002)');

        $store = $this->store($db);
        $store->mutate(1, [1], 'delete', $store->snapshot()['revision']);
        self::assertFalse($db->inTransaction());
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id=10001')->fetchColumn());
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM user_auth_group_realm')->fetchColumn());
        self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM user_auth_group_members')->fetchColumn());
        self::assertSame([9 => 1, 11 => 1, 12 => 0], array_map('intval', $db->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)));

        // A later link that receives the same identifier must not inherit the cached grant.
        $db->exec("INSERT INTO external_links VALUES(1,1,'Later link','https://example.com/later','TAB','','on',0)");

        $refresh = $this->viewer($storage, 'viewer');
        self::assertStringNotContainsString('<iframe', $refresh['output']);
        self::assertStringContainsString('cactiRedirect', $refresh['output']);
        self::assertSame(9, $refresh['actor']);
        self::assertSame(1, $refresh['permission_key']);

        $next = $this->viewer($storage, 'viewer');
        self::assertSame('permission_denied', $next['message']);
        self::assertSame('', $next['output']);
        self::assertFalse($next['realms'][10001]);
    }

    /** @return iterable<string, array{string}> */
    public static function storages(): iterable
    {
        yield 'file' => ['file'];
        yield 'database' => ['database'];
    }

    /** @return array<string, mixed> */
    private function viewer(string $storage, string $stage): array
    {
        if ($storage === 'database' && $this->server === null) {
            $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
            if ($dsn === false) {
                self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native database sessions.');
            }
            $adminUser = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER');
            $user = $adminUser !== false ? $adminUser : (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
            $adminPassword = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
            $password = $adminPassword !== false ? $adminPassword : (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
            $this->server = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $this->schema = 'link_revocation_' . bin2hex(random_bytes(8));
            $this->server->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
            $this->environment = ['KADUPUL_LINK_TEST_DSN' => preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $this->schema, 'KADUPUL_LINK_TEST_USER' => $user, 'KADUPUL_LINK_TEST_PASSWORD' => $password];
        }
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/legacy-link-session-native.php', 'current', $this->directory, $storage, $stage, ''], env: $this->environment, timeout: 60);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame('', $process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function connection(string $storage): \PDO
    {
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];

        return $storage === 'database'
            ? new \PDO($this->environment['KADUPUL_LINK_TEST_DSN'], $this->environment['KADUPUL_LINK_TEST_USER'], $this->environment['KADUPUL_LINK_TEST_PASSWORD'], $options)
            : new \PDO('sqlite:' . $this->directory . '/state.sqlite', options: $options);
    }

    private function store(\PDO $db): LegacyLinkStore
    {
        $database = new readonly class ($db) implements DatabaseConnection {
            public function __construct(private \PDO $db) {}

            #[\Override]
            public function get(): \PDO
            {
                return $this->db;
            }
        };
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);

        // Link administration access is covered by LegacyLinkSessionTest; this test exercises the revocation.
        return new LegacyLinkStore($database, $this->createStub(LinkAccess::class), $this->createStub(AuditTrail::class), $configuration, PlatformConfiguration::fromBootstrap(dirname(__DIR__, 2) . '/include', 1, '/', PHP_OS), new InstallationRealmGrantManager($database));
    }
}
