<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\AggregateTemplateEditing;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyAggregateTemplateEditorAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceEditorAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/** The grant is the console realm and Aggregate Templates realm 5, direct or through an enabled group, and a sound account. */
final class AggregateTemplateEditorAccessTest extends TestCase
{
    public function testDirectAndEnabledGroupGrantsAllowAndAnythingElseIsRefused(): void
    {
        [$db, $access, $console] = $this->access();
        self::assertDenied($access, false);
        $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,13)');
        self::assertDenied($access, false);
        // The realm of the page without the console realm is not enough either.
        $db->exec('DELETE FROM user_auth_realm WHERE realm_id = 8');
        $db->exec('INSERT INTO user_auth_realm VALUES (9,5)');
        self::assertDenied($access, false);
        $db->exec('INSERT INTO user_auth_realm VALUES (9,8)');
        self::assertSame(9, $access->authorize()->id);
        $db->exec('DELETE FROM user_auth_realm WHERE realm_id = 5');
        $db->exec("INSERT INTO user_auth_group VALUES (3,'on'); INSERT INTO user_auth_group_realm VALUES (3,5); INSERT INTO user_auth_group_members VALUES (3,9)");
        self::assertSame(9, $access->authorize()->id);
        $db->exec("UPDATE user_auth_group SET enabled=''");
        self::assertDenied($access, false);
        $console->actor = null;
        self::assertDenied($access, true);
    }

    public function testAccountPolicyRefusesDisabledLockedGuestAndForcedPasswordChange(): void
    {
        [$db, $access] = $this->access();
        $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
        self::assertSame(9, $access->authorize()->id);
        foreach ([
            "UPDATE user_auth SET enabled='' WHERE id=9" => "UPDATE user_auth SET enabled='on' WHERE id=9",
            "UPDATE user_auth SET locked='on' WHERE id=9" => "UPDATE user_auth SET locked='' WHERE id=9",
            "UPDATE settings SET value='9' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
            "UPDATE settings SET value='operator' WHERE name='guest_user'" => "UPDATE settings SET value='0' WHERE name='guest_user'",
            "UPDATE settings SET value='7' WHERE name='auth_method'" => "UPDATE settings SET value='1' WHERE name='auth_method'",
            // No authentication: nobody has signed in, so no editor opens.
            "UPDATE settings SET value='0' WHERE name='auth_method'" => "UPDATE settings SET value='1' WHERE name='auth_method'",
            "UPDATE user_auth SET must_change_password='on'" => "UPDATE user_auth SET must_change_password=''",
            'DELETE FROM user_auth WHERE id=9' => "INSERT INTO user_auth (id,username,enabled,locked,must_change_password) VALUES (9,'operator','on','','')",
        ] as $break => $repair) {
            $db->exec($break);
            self::assertDenied($access, false);
            $db->exec($repair);
            self::assertSame(9, $access->authorize()->id, $break);
        }
        // A forced change is not enforced where the built-in method does not apply.
        $db->exec("UPDATE user_auth SET must_change_password='on'");
        $db->exec("UPDATE settings SET value='3' WHERE name='auth_method'");
        self::assertSame(9, $access->authorize()->id);
        $db->exec('DELETE FROM settings WHERE name = \'auth_method\'');
        $db->exec("UPDATE user_auth SET must_change_password='on'");
        self::assertDenied($access, false);
    }

    public function testEveryUseCaseAuthorizesBeforeItReachesTheGateway(): void
    {
        [, $access, $console] = $this->access();
        $console->actor = null;
        $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
        $gateway->expects(self::never())->method(self::anything());
        $editing = new AggregateTemplateEditing($access, $gateway);
        foreach ([
            static fn() => $editing->select([1]),
            static fn() => $editing->delete(new AggregateTemplateSelection([1 => str_repeat('a', 64)])),
        ] as $call) {
            try {
                $call();
                self::fail('A use case reached the gateway without a console actor.');
            } catch (AggregateTemplateAccessDenied $error) {
                self::assertTrue($error->unauthenticated);
            }
        }
    }

    public function testAnAuthorizedActorIsPassedToTheGateway(): void
    {
        [$db, $access] = $this->access();
        $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
        $selection = new AggregateTemplateSelection([4 => str_repeat('a', 64)]);
        $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
        $gateway->expects(self::once())->method('select')->with(9, [4])->willReturn([['id' => 4, 'name' => 'a', 'graphs' => 0, 'revision' => str_repeat('a', 64)]]);
        $gateway->expects(self::once())->method('delete')->with(9, $selection);
        $editing = new AggregateTemplateEditing($access, $gateway);
        self::assertSame(4, $editing->select([4])[0]['id']);
        $editing->delete($selection);
    }

    public function testDataSourceEditingAppliesTheSameRulesWithTheDataSourceRealm(): void
    {
        [$db, , $console, $connection] = $this->access();
        $access = new LegacyDataSourceEditorAccess($console, $connection);
        $refused = static function (bool $anonymous) use ($access): void {
            try {
                $access->authorize();
                self::fail('An actor without the grant was authorized.');
            } catch (DataSourceAccessDenied $error) {
                self::assertSame($anonymous, $error->unauthenticated);
            }
        };
        // The Aggregate Templates realm does not open Data Sources.
        $db->exec('INSERT INTO user_auth_realm VALUES (9,8),(9,5)');
        $refused(false);
        $db->exec('INSERT INTO user_auth_realm VALUES (9,3)');
        self::assertSame(9, $access->authorize()->id);
        $db->exec("UPDATE user_auth SET locked='on' WHERE id=9");
        $refused(false);
        $console->actor = null;
        $refused(true);
    }

    private static function assertDenied(LegacyAggregateTemplateEditorAccess $access, bool $anonymous): void
    {
        try {
            $access->authorize();
            self::fail('An actor without the grant was authorized.');
        } catch (AggregateTemplateAccessDenied $error) {
            self::assertSame($anonymous, $error->unauthenticated);
        }
    }

    /** @return array{\PDO, LegacyAggregateTemplateEditorAccess, object{actor: ?Actor}, DatabaseConnection} */
    private function access(): array
    {
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
        $db->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT DEFAULT 'on')");
        $db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
        $db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
        $db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
        $db->exec("INSERT INTO user_auth (id,username,enabled,locked,must_change_password) VALUES (9,'operator','on','','')");
        $db->exec("INSERT INTO settings VALUES ('auth_method','1'),('guest_user','0')");
        $console = new class implements ConsoleAccess {
            public ?Actor $actor = null;

            public function consoleActor(): ?Actor
            {
                return $this->actor;
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        $console->actor = new Actor(9, 'operator');
        $connection = new readonly class ($db) implements DatabaseConnection {
            public function __construct(private \PDO $db) {}

            public function get(): \PDO
            {
                return $this->db;
            }
        };

        return [$db, new LegacyAggregateTemplateEditorAccess($console, $connection), $console, $connection];
    }
}
