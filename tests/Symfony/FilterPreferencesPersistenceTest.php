<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FilterPreferencesPersistence;

use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationTemplatePreferences;
use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DbalCdefPreferences;
use Kadupul\Graphing\Application\Port\DataSourceProfileAccess;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataSourceProfilePreferences;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalJsonFilterPreferences;

beforeEach(function (): void {
    $this->denied = false;
    $this->revoked = false;
    $this->events = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INT, name TEXT, value TEXT, PRIMARY KEY (user_id, name))');
});

dataset('features', function (): iterable {
    yield 'automation' => [0, 'automation_template_filters'];
    yield 'CDEF' => [1, 'cdef_filters'];
    yield 'profile' => [2, 'data_source_profiles_filters'];
});

test('actual persistence keeps feature keys and load save validation asymmetry', function (int $feature, string $name): void {
    $preferences = preferences($feature);
    expect($preferences->load())->toBeNull();
    $this->database->insert('settings_user', ['user_id' => 8, 'name' => $name, 'value' => 'other actor']);
    $valid = ['filter' => 'réseau', 'rows' => '50', 'page' => '2'];
    $preferences->save($valid);
    expect($preferences->load())->toBe($valid)
        ->and(stored($name))->toBe(json_encode($valid, JSON_UNESCAPED_UNICODE))
        ->and($this->database->fetchOne('SELECT value FROM settings_user WHERE user_id = 8'))->toBe('other actor');
    $rowId = $this->database->fetchOne('SELECT rowid FROM settings_user WHERE user_id = 7 AND name = ?', [$name]);
    $this->events = [];
    $preferences->save($valid);
    expect($this->database->fetchOne('SELECT rowid FROM settings_user WHERE user_id = 7 AND name = ?', [$name]))->not->toBe($rowId)
        ->and($this->events)->toBe(['authorize:transaction', 'current:7:transaction'])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(2);
    // Save accepts string-shaped values; the list's domain parser rejects stale ranges on load.
    $preferences->save(['rows' => '9000']);
    expect(stored($name))->toBe('{"rows":"9000"}')
        ->and($preferences->load())->toBeNull();
    foreach (['broken', 'null', '{"unknown":"x"}', '{"filter":[]}', '{"filter":1}'] as $json) {
        $this->database->executeStatement('UPDATE settings_user SET value = ? WHERE user_id = 7 AND name = ?', [$json, $name]);
        expect($preferences->load())->toBeNull();
    }
})->with('features');

test('empty preferences remain raw instead of receiving domain defaults', function (int $feature, string $name): void {
    $preferences = preferences($feature);
    $preferences->save([]);
    expect(stored($name))->toBe('[]')
        ->and($preferences->load())->toBe([])
        ->and($this->events)->toBe(['authorize:transaction', 'current:7:transaction', 'authorize:outside']);
})->with('features');

test('stored validation returns raw values and only treats domain rejection as stale', function (): void {
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->expects($this->never())->method('values');
    $preferences = new DbalJsonFilterPreferences($this->database, $configuration);
    $this->database->insert('settings_user', ['user_id' => 7, 'name' => 'protocol', 'value' => '{"filter":"0"}']);
    $received = [];
    $raw = $preferences->load(7, 'protocol', ['filter'], static function (array $filters) use (&$received): array {
        $received = $filters;
        return ['filter' => 'normalized', 'rows' => '1'];
    });
    expect($received)->toBe(['filter' => '0'])
        ->and($raw)->toBe($received)
        ->and($preferences->load(7, 'protocol', ['filter'], static function (array $filters): never {
            throw new \InvalidArgumentException('stored domain value is stale');
        }))->toBeNull();
    try {
        $preferences->load(7, 'protocol', ['filter'], static function (array $filters): never {
            throw new \RuntimeException('domain dependency unavailable');
        });
        $this->fail('Unexpected validator failure was hidden as an empty preference.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('domain dependency unavailable');
    }
    $called = false;
    try {
        $preferences->save('protocol', ['filter' => []], ['filter'], 'feature shape rejected', static function () use (&$called): int {
            $called = true;
            return 7;
        });
        $this->fail('Malformed map was admitted.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toBe('feature shape rejected')
            ->and($called)->toBeFalse()
            ->and($this->database->isTransactionActive())->toBeFalse()
            ->and(stored('protocol'))->toBe('{"filter":"0"}');
    }
});

test('read authorization precedes protected lookup', function (int $feature, string $name): void {
    $preferences = preferences($feature);
    $this->database->executeStatement('DROP TABLE settings_user');
    $this->denied = true;
    expect(fn() => $preferences->load())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('denied')
            ->and($this->events)->toBe(['authorize:outside']);
    }, message: 'Denied read was admitted.');
})->with('features');

test('validation collector and caller transaction guards precede authorization', function (int $feature, string $name): void {
    foreach ([['unknown' => 'x'], ['filter' => []]] as $invalid) {
        try {
            preferences($feature)->save($invalid);
            $this->fail('Invalid shape was admitted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe(['Invalid automation template filters.', 'Invalid CDEF filters.', 'Invalid profile filters.'][$feature]);
        }
    }
    foreach ([2, '1', null] as $collector) {
        try {
            preferences($feature, $collector)->save([]);
            $this->fail('Non-primary collector was admitted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Filter preferences require the primary collector.');
        }
    }
    $this->database->beginTransaction();
    $this->database->insert('settings_user', ['user_id' => 9, 'name' => 'caller', 'value' => 'retained']);
    try {
        preferences($feature)->save([]);
        $this->fail('Caller transaction was admitted.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('Filter preference transaction unavailable.')
            ->and($this->database->isTransactionActive())->toBeTrue()
            ->and($this->database->fetchOne('SELECT value FROM settings_user WHERE user_id = 9'))->toBe('retained');
    } finally {
        $this->database->rollBack();
    }
    expect($this->events)->toBe([]);
})->with('features');

test('denied revoked and actual write failure rollback without publishing preferences', function (int $feature, string $name): void {
    $preferences = preferences($feature);
    $preferences->save(['filter' => 'original']);
    foreach (['denied', 'revoked', 'encoding', 'write'] as $failure) {
        $this->events = [];
        $this->denied = $failure === 'denied';
        $this->revoked = $failure === 'revoked';
        if ($failure === 'write') $this->database->executeStatement("CREATE TRIGGER refuse_preferences BEFORE INSERT ON settings_user BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        expect(fn() => $preferences->save(['filter' => $failure === 'encoding' ? "\xff" : 'changed']))->toThrow(function (\Throwable $error) use (&$name, &$failure): void {
            expect($error instanceof \PHPUnit\Framework\AssertionFailedError)->toBeFalse()
                ->and($this->database->isTransactionActive())->toBeFalse()
                ->and(stored($name))->toBe('{"filter":"original"}')
                ->and($this->events)->toBe($failure === 'denied' ? ['authorize:transaction'] : ['authorize:transaction', 'current:7:transaction']);
        }, message: 'Failed save was reported as successful.');
    }
})->with('features');

test('container uses the same web connection and configuration for all feature preferences', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set('doctrine.dbal.web_connection', $this->database);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
        foreach ([AutomationTemplateAccess::class, CdefAccess::class, DataSourceProfileAccess::class] as $accessClass) {
            $access = $this->createMock($accessClass);
            $access->method('authorize')->willReturn(new Actor(7, 'operator'));
            $access->expects($this->once())->method('assertCurrent')->with(7);
            $container->set($accessClass, $access);
        }
        foreach ([\Kadupul\Automation\Application\Port\AutomationTemplatePreferences::class,
            \Kadupul\GraphDefinition\Application\Port\CdefPreferences::class,
            \Kadupul\Graphing\Application\Port\DataSourceProfilePreferences::class] as $preferencesClass) {
            $preferences = $container->get($preferencesClass);
            $preferences->save(['filter' => 'wired']);
            expect($preferences->load())->toBe(['filter' => 'wired']);
        }
        expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(3);
    } finally {
        $kernel->shutdown();
    }
});

function preferences(int $feature, mixed $collector = 1): DbalAutomationTemplatePreferences|DbalCdefPreferences|DbalDataSourceProfilePreferences
{
    $class = [AutomationTemplateAccess::class, CdefAccess::class, DataSourceProfileAccess::class][$feature];
    $access = test()->createMock($class);
    $access->method('authorize')->willReturnCallback(function (): Actor {
        test()->events = [...test()->events, 'authorize:' . (test()->database->isTransactionActive() ? 'transaction' : 'outside')];
        if (test()->denied) throw new \RuntimeException('denied');
        return new Actor(7, 'operator');
    });
    $access->method('assertCurrent')->willReturnCallback(function (int $id): void {
        test()->events = [...test()->events, 'current:' . $id . ':' . (test()->database->isTransactionActive() ? 'transaction' : 'outside')];
        if (test()->revoked) throw new \RuntimeException('revoked');
    });
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => $collector]);
    $implementation = [DbalAutomationTemplatePreferences::class, DbalCdefPreferences::class, DbalDataSourceProfilePreferences::class][$feature];
    return new $implementation($access, new DbalJsonFilterPreferences(test()->database, $configuration));
}

function stored(string $name): mixed
{
    return test()->database->fetchOne('SELECT value FROM settings_user WHERE user_id = 7 AND name = ?', [$name]);
}
