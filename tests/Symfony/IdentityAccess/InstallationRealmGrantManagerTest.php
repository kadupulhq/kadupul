<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Infrastructure\Persistence\InstallationRealmGrantManager;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

final class InstallationRealmGrantManagerTest extends TestCase
{
    private \PDO $pdo;
    private InstallationRealmGrantManager $manager;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, reset_perms INTEGER NOT NULL DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE user_auth_realm (user_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (user_id, realm_id))');
        $this->pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))');
        $this->pdo->exec('INSERT INTO user_auth (id, reset_perms) VALUES (1, 0), (2, 4294967295)');

        $connection = new readonly class ($this->pdo) implements DatabaseConnection {
            public function __construct(private \PDO $pdo) {}

            #[\Override]
            public function get(): \PDO
            {
                return $this->pdo;
            }
        };

        $this->manager = new InstallationRealmGrantManager($connection);
    }

    public function testGrantsRealmAndIncrementsResetPermsWithUint32Wrap(): void
    {
        $this->manager->lockActorForGrant(1);
        $this->manager->grantRealmAndInvalidateCache(1, 10005);

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = 1 AND realm_id = 10005')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT reset_perms FROM user_auth WHERE id = 1')->fetchColumn());

        $this->manager->grantRealmAndInvalidateCache(2, 10006);
        $this->assertSame(1, (int) $this->pdo->query('SELECT reset_perms FROM user_auth WHERE id = 2')->fetchColumn());
    }

    public function testRevokesDirectAndGroupGrantsAndAdvancesEveryHolderOnce(): void
    {
        // 1 holds the realm directly and through group 3, 2 through group 3 at the
        // uint32 ceiling, 4 through group 5; 6 holds only another realm, 7 belongs
        // to a group without the realm, and 99 is a grant row without an account.
        $this->pdo->exec('INSERT INTO user_auth (id, reset_perms) VALUES (4, 7), (6, 7), (7, 7)');
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (1, 10009), (1, 10010), (6, 10010), (99, 10009)');
        $this->pdo->exec('INSERT INTO user_auth_group_realm VALUES (3, 10009), (3, 10010), (5, 10009), (8, 10010)');
        $this->pdo->exec('INSERT INTO user_auth_group_members VALUES (3, 1), (3, 2), (5, 4), (8, 7)');

        $this->manager->revokeRealm(10009);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id = 10009')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_realm WHERE realm_id = 10009')->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id = 10010')->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_realm WHERE realm_id = 10010')->fetchColumn());
        $this->assertSame(4, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_members')->fetchColumn());
        $this->assertSame([1 => 1, 2 => 1, 4 => 8, 6 => 7, 7 => 7], $this->epochs());
    }

    public function testRevokingARealmWithoutAnExistingHolderLeavesEveryGenerationUnchanged(): void
    {
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (1, 10010)');
        $this->manager->revokeRealm(10009);
        $this->assertSame([1 => 0, 2 => 4294967295], $this->epochs());

        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (99, 10009)');
        $this->manager->revokeRealm(10009);
        $this->assertSame([1 => 0, 2 => 4294967295], $this->epochs());
        $this->assertSame([[1, 10010]], array_map(static fn(array $row): array => array_map('intval', $row), $this->pdo->query('SELECT user_id, realm_id FROM user_auth_realm')->fetchAll(\PDO::FETCH_NUM)));
    }

    public function testRejectsNonPositiveIdentifiers(): void
    {
        foreach ([fn() => $this->manager->revokeRealm(0), fn() => $this->manager->grantRealmAndInvalidateCache(0, 10005)] as $call) {
            try {
                $call();
                self::fail('A non-positive identifier was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([1 => 0, 2 => 4294967295], $this->epochs());
    }

    public function testGrantRequiresAnExistingAccount(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Permission generation unavailable.'));
        $this->manager->grantRealmAndInvalidateCache(42, 10005);
    }

    public function testRevocationRejectsAStoredGenerationOutsideItsRange(): void
    {
        $this->pdo->exec('UPDATE user_auth SET reset_perms = -1 WHERE id = 1');
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (1, 10009)');

        $this->expectExceptionObject(new \RuntimeException('Permission generation unavailable.'));
        $this->manager->revokeRealm(10009);
    }

    public function testRevocationFailsWhenTheGenerationWriteIsNotApplied(): void
    {
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (1, 10009)');
        $this->pdo->exec('CREATE TRIGGER skip_epoch BEFORE UPDATE OF reset_perms ON user_auth BEGIN SELECT RAISE(IGNORE); END');

        $this->expectExceptionObject(new \RuntimeException('Permission invalidation was not confirmed.'));
        $this->manager->revokeRealm(10009);
    }

    public function testRevocationFailsWhenTheStoredGenerationDiffers(): void
    {
        $this->pdo->exec('INSERT INTO user_auth_group_realm VALUES (3, 10009)');
        $this->pdo->exec('INSERT INTO user_auth_group_members VALUES (3, 1)');
        $this->pdo->exec('CREATE TRIGGER coerce_epoch AFTER UPDATE OF reset_perms ON user_auth WHEN NEW.reset_perms != OLD.reset_perms BEGIN UPDATE user_auth SET reset_perms = OLD.reset_perms WHERE id = NEW.id; END');

        $this->expectExceptionObject(new \RuntimeException('Permission invalidation readback changed.'));
        $this->manager->revokeRealm(10009);
    }

    /** @return array<int, int> */
    private function epochs(): array
    {
        return array_map('intval', $this->pdo->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
