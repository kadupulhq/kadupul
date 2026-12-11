<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyViewerAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/** Guest pages accept an established, eligible guest session and send every other session to AuthenticatedAccess. */
final class LegacyViewerAccessTest extends TestCase
{
    private const string GENERATION = 'abababababababababababababababababababababababababababababababab';
    private \PDO $pdo;
    private int $delegated = 0;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE settings(name TEXT, value TEXT); CREATE TABLE user_auth(id INTEGER, username TEXT, password TEXT, enabled TEXT, locked TEXT);'
            . 'CREATE TABLE settings_user(user_id INTEGER, name TEXT, value TEXT)');
        $this->pdo->exec("INSERT INTO settings VALUES('guest_user', 'guest'), ('auth_method', '1')");
        $this->pdo->exec("INSERT INTO user_auth VALUES(3, 'guest', 'guest-hash', 'on', ''), (9, 'admin', 'admin-hash', 'on', '')");
        $this->pdo->exec("INSERT INTO settings_user VALUES(3, 'auth_credential_generation', '" . hash('sha256', 'guest-hash') . ':' . self::GENERATION . "')");
    }

    public function testAnEstablishedGuestSessionIsAdmitted(): void
    {
        $actor = $this->access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => self::GENERATION]);
        self::assertEquals(new Actor(3, 'guest'), $actor);
        $this->pdo->exec("UPDATE settings SET value = '3' WHERE name = 'guest_user'");
        self::assertEquals(new Actor(3, 'guest'), $this->access()->fromSnapshot(['sess_user_id' => 3, 'sess_user_credential' => self::GENERATION]));
        self::assertSame(0, $this->delegated);
    }

    public function testIneligibleGuestSessionsAreRefused(): void
    {
        $access = $this->access();
        $base = ['sess_user_id' => '3', 'sess_user_credential' => self::GENERATION];
        foreach ([['sess_user_credential' => str_repeat('c', 64)], ['sess_user_credential' => 'not-hex'], ['sess_user_credential' => null], ['sess_change_password' => true]] as $change) {
            self::assertNull($access->fromSnapshot(array_replace($base, $change)), (string) json_encode($change));
        }
        foreach (["UPDATE user_auth SET locked = 'on' WHERE id = 3", "UPDATE settings SET value = '0' WHERE name = 'auth_method'"] as $sql) {
            $this->setUp();
            $this->pdo->exec($sql);
            self::assertNull($this->access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => self::GENERATION]), $sql);
        }
        self::assertSame(0, $this->delegated);
    }

    public function testAGuestDisabledForSignInStillServesGuestPages(): void
    {
        $this->pdo->exec("UPDATE user_auth SET enabled = '' WHERE id = 3");
        self::assertEquals(new Actor(3, 'guest'), $this->access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => self::GENERATION]));
        self::assertSame(0, $this->delegated);
    }

    public function testOtherSessionsUseTheAuthenticatedAccount(): void
    {
        self::assertEquals(new Actor(9, 'admin'), $this->access()->fromSnapshot(['sess_user_id' => '9', 'sess_user_credential' => self::GENERATION]));
        self::assertEquals(new Actor(9, 'admin'), $this->access()->fromSnapshot([]));
        $this->pdo->exec("DELETE FROM settings WHERE name = 'guest_user'");
        self::assertEquals(new Actor(9, 'admin'), $this->access()->fromSnapshot(['sess_user_id' => '3', 'sess_user_credential' => self::GENERATION]));
        self::assertSame(3, $this->delegated);
    }

    private function access(): LegacyViewerAccess
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($this->pdo);
        $authenticated = $this->createMock(AuthenticatedAccess::class);
        $authenticated->method('authenticatedActor')->willReturnCallback(function (): Actor {
            ++$this->delegated;
            return new Actor(9, 'admin');
        });
        // The snapshot is supplied directly; the shared session is never read.
        $session = (new \ReflectionClass(SharedSession::class))->newInstanceWithoutConstructor();

        return new LegacyViewerAccess($session, $database, $authenticated);
    }
}
