<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DbalSessionCredentialGeneration;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalSessionCredentialGeneration;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, password TEXT NOT NULL)');
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL)');
    $this->database->executeStatement("INSERT INTO user_auth VALUES (7, 'initial-hash')");
});

test('falls back to password fingerprint without mapping', function (): void {
    $expected = DbalSessionCredentialGeneration::key('initial-hash');
    expect(DbalSessionCredentialGeneration::forAccount($this->database, 7, 'initial-hash'))->toBe($expected);
});

test('returns mapped generation when fingerprint matches', function (): void {
    $fingerprint = DbalSessionCredentialGeneration::key('initial-hash');
    $generation = str_repeat('a', 64);
    $this->database->insert('settings_user', [
        'user_id' => 7,
        'name' => 'auth_credential_generation',
        'value' => $fingerprint . ':' . $generation,
    ]);

    expect(DbalSessionCredentialGeneration::forAccount($this->database, 7, 'initial-hash'))->toBe($generation);
});

test('rereads live password and mapping after concurrent rehash', function (): void {
    $rehashed = 'upgraded-argon2-hash';
    $generation = str_repeat('b', 64);
    $this->database->update('user_auth', ['password' => $rehashed], ['id' => 7]);
    $this->database->insert('settings_user', [
        'user_id' => 7,
        'name' => 'auth_credential_generation',
        'value' => DbalSessionCredentialGeneration::key($rehashed) . ':' . $generation,
    ]);

    expect(DbalSessionCredentialGeneration::forAccount($this->database, 7, 'initial-hash'))->toBe($generation);
});

test('returns empty string when rehash check finds missing account', function (): void {
    $generation = str_repeat('c', 64);
    $this->database->insert('settings_user', [
        'user_id' => 99,
        'name' => 'auth_credential_generation',
        'value' => str_repeat('d', 64) . ':' . $generation,
    ]);

    expect(DbalSessionCredentialGeneration::forAccount($this->database, 99, 'stale-hash'))->toBe('');
});

test('ignores malformed mapping row', function (): void {
    $this->database->insert('settings_user', [
        'user_id' => 7,
        'name' => 'auth_credential_generation',
        'value' => 'not-a-valid-mapping',
    ]);

    expect(DbalSessionCredentialGeneration::forAccount($this->database, 7, 'initial-hash'))->toBe(DbalSessionCredentialGeneration::key('initial-hash'));
});
