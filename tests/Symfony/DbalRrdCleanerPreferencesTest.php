<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalRrdCleanerPreferences;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Infrastructure\Persistence\DbalRrdCleanerPreferences;

// The RRD Cleaner filters an account keeps in settings_user, as rrdcleaner.php kept them in its session.

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
});

test('saved filters are the accounts own', function (): void {
    $preferences = new DbalRrdCleanerPreferences($this->database);
    expect($preferences->load(7))->toBeNull('an account that saved nothing restores nothing');
    $preferences->save(7, ['filter' => 'disk', 'age' => '604800']);
    $preferences->save(8, ['filter' => 'other']);
    $preferences->save(7, ['filter' => 'router', 'rows' => '50']);

    expect($preferences->load(7))->toBe(['filter' => 'router', 'rows' => '50'])
        ->and($preferences->load(8))->toBe(['filter' => 'other'])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(2);
});

dataset('unusable values', function (): iterable {
    yield 'empty' => [''];
    yield 'not JSON' => ['{"filter":'];
    yield 'nested too deep' => [str_repeat('[', 9) . str_repeat(']', 9)];
    yield 'not an object' => ['"disk"'];
    yield 'unknown key' => ['{"filter":"disk","drp_action":"1"}'];
    yield 'non-string value' => ['{"filter":["disk"]}'];
});

test('a stored value that is not a filter set is ignored', function (string $value): void {
    $this->database->insert('settings_user', ['user_id' => 7, 'name' => 'rrdcleaner_filters', 'value' => $value]);

    expect((new DbalRrdCleanerPreferences($this->database))->load(7))->toBeNull();
})->with('unusable values');

dataset('refused saves', function (): iterable {
    yield 'no account' => [0, ['filter' => 'disk']];
    yield 'unknown key' => [7, ['filter' => 'disk', 'action' => 'remall']];
    yield 'non-string value' => [7, ['rows' => 50]];
});

test('only an accounts known filters are saved', function (int $actorId, array $filters): void {
    expect(fn() => (new DbalRrdCleanerPreferences($this->database))->save($actorId, $filters))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Invalid RRD Cleaner filters.');
    }, message: 'The filters were saved.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(0);
})->with('refused saves');
