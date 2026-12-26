<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkRevocationCachedRealm;

use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Persistence\InstallationRealmGrantManager;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkStore;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Symfony\Component\Process\Process;

// Deleting a link through the store must expire the realm answers that an
// existing viewer session cached for it. The viewer requests run the real
// link.php, realm cache and session storage through the native link fixture.

beforeEach(function (): void {
    $this->server = null;
    $this->schema = null;
    $this->environment = [];
    $this->directory = sys_get_temp_dir() . '/native-link-revocation-' . bin2hex(random_bytes(8));
    mkdir($this->directory, 0700);
});

afterEach(function (): void {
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
});

test('deleted link expires every holder cached realm', function (string $storage): void {
    viewer($storage, 'init');
    $before = viewer($storage, 'viewer');
    expect($before['output'])->toContain('<iframe id="content"')
        ->and($before['realms'][10001])->toBeTrue();

    $db = connection($storage);
    // 11 holds the realm through group 3; 12 holds only another link's realm.
    $db->exec("INSERT INTO user_auth VALUES(11,'member','on','','','member-hash',0,0),(12,'other','on','','','other-hash',0,0)");
    $db->exec("INSERT INTO user_auth_group VALUES(3,'on')");
    $db->exec('INSERT INTO user_auth_group_realm VALUES(3,10001)');
    $db->exec('INSERT INTO user_auth_group_members VALUES(11,3)');
    $db->exec('INSERT INTO user_auth_realm VALUES(12,10002)');

    $store = store($db);
    $store->mutate(1, [1], 'delete', $store->snapshot()['revision']);
    expect($db->inTransaction())->toBeFalse()
        ->and((int) $db->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id=10001')->fetchColumn())->toBe(0)
        ->and((int) $db->query('SELECT COUNT(*) FROM user_auth_group_realm')->fetchColumn())->toBe(0)
        ->and((int) $db->query('SELECT COUNT(*) FROM user_auth_group_members')->fetchColumn())->toBe(1)
        ->and(array_map('intval', $db->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)))->toBe([9 => 1, 11 => 1, 12 => 0]);

    // A later link that receives the same identifier must not inherit the cached grant.
    $db->exec("INSERT INTO external_links VALUES(1,1,'Later link','https://example.com/later','TAB','','on',0)");

    $refresh = viewer($storage, 'viewer');
    expect($refresh['output'])->not->toContain('<iframe')
        ->toContain('cactiRedirect')
        ->and($refresh['actor'])->toBe(9)
        ->and($refresh['permission_key'])->toBe(1);

    $next = viewer($storage, 'viewer');
    expect($next['message'])->toBe('permission_denied')
        ->and($next['output'])->toBe('')
        ->and($next['realms'][10001])->toBeFalse();
})->with('storages');

dataset('storages', function (): iterable {
    yield 'file' => ['file'];
    yield 'database' => ['database'];
});

/** @return array<string, mixed> */
function viewer(string $storage, string $stage): array
{
    if ($storage === 'database' && test()->server === null) {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if ($dsn === false) {
            test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native database sessions.');
        }
        $adminUser = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER');
        $user = $adminUser !== false ? $adminUser : (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $adminPassword = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
        $password = $adminPassword !== false ? $adminPassword : (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        test()->server = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        test()->schema = 'link_revocation_' . bin2hex(random_bytes(8));
        test()->server->exec('CREATE DATABASE `' . test()->schema . '` CHARACTER SET utf8mb4');
        test()->environment = ['KADUPUL_LINK_TEST_DSN' => preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . test()->schema, 'KADUPUL_LINK_TEST_USER' => $user, 'KADUPUL_LINK_TEST_PASSWORD' => $password];
    }
    $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/legacy-link-session-native.php', 'current', test()->directory, $storage, $stage, ''], env: test()->environment, timeout: 60);
    $process->run();
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getErrorOutput())->toBe('');

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}

function connection(string $storage): \PDO
{
    $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];

    return $storage === 'database'
        ? new \PDO(test()->environment['KADUPUL_LINK_TEST_DSN'], test()->environment['KADUPUL_LINK_TEST_USER'], test()->environment['KADUPUL_LINK_TEST_PASSWORD'], $options)
        : new \PDO('sqlite:' . test()->directory . '/state.sqlite', options: $options);
}

function store(\PDO $db): LegacyLinkStore
{
    $database = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}

        #[\Override]
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $configuration = test()->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);

    // Link administration access is covered by LegacyLinkSessionTest; this test exercises the revocation.
    return new LegacyLinkStore($database, test()->createStub(LinkAccess::class), test()->createStub(AuditTrail::class), $configuration, PlatformConfiguration::fromBootstrap(dirname(__DIR__, 2) . '/include', 1, '/', PHP_OS), new InstallationRealmGrantManager($database));
}
