<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkPreferences;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkPreferences;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

test('unconfirmed commit rolls back preference write', function (): void {
    $db = new class ('sqlite::memory:') extends \PDO {
        public function commit(): bool
        {
            return false;
        }
    };
    $db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT, PRIMARY KEY(user_id,name))');
    $db->exec("INSERT INTO settings_user VALUES (9, 'external_links_filters', '{\"filter\":\"before\"}')");
    $connection = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = $this->createMock(LinkAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'operator'));
    $preferences = new LegacyLinkPreferences($access, $connection, $this->createMock(LegacyConfiguration::class));
    $failure = null;
    try {
        $preferences->save(['filter' => 'after']);
    } catch (\RuntimeException $error) {
        $failure = $error;
    }
    expect($failure)->toBeInstanceOf(\RuntimeException::class)
        ->and($failure->getMessage())->toContain('commit')
        ->and($db->inTransaction())->toBeFalse()
        ->and($preferences->load())->toBe(['filter' => 'before']);
});

test('preferences stay with the current actor and reject corrupt data', function (): void {
    $db = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT, PRIMARY KEY(user_id,name))');
    $connection = new readonly class ($db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = $this->createMock(LinkAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'operator'));
    $configuration = $this->createMock(LegacyConfiguration::class);
    $preferences = new LegacyLinkPreferences($access, $connection, $configuration);
    expect($preferences->load())->toBeNull();
    $preferences->save(['filter' => '東京 & "', 'page' => '2']);
    expect($preferences->load())->toBe(['filter' => '東京 & "', 'page' => '2'])
        ->and((int) $db->query('SELECT user_id FROM settings_user')->fetchColumn())->toBe(9);
    $db->beginTransaction();
    $db->exec("INSERT INTO settings_user VALUES (10,'caller','before')");
    expect(fn() => $preferences->save(['filter' => 'change']))->toThrow(\RuntimeException::class, message: 'Caller transaction accepted');
    expect($db->inTransaction())->toBeTrue()
        ->and($db->query("SELECT value FROM settings_user WHERE user_id=10")->fetchColumn())->toBe('before');
    $db->rollBack();
    $db->exec("UPDATE settings_user SET value='corrupt'");
    expect($preferences->load())->toBeNull();
    $db->exec("UPDATE settings_user SET value='[\"value\"]'");
    expect($preferences->load())->toBeNull();
    foreach (['{"rows":true}', '{"filter":["x"]}'] as $stored) {
        $db->prepare('UPDATE settings_user SET value = ?')->execute([$stored]);
        expect($preferences->load())->toBeNull($stored);
    }
    $this->expectException(\InvalidArgumentException::class);
    $preferences->save(['return_url' => 'https://attacker.invalid']);
});
