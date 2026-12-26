<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateActionRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Delete, Duplicate and Sync Devices on the device template list: one confirmation, one worker read and one worker write per selection.

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->readFailure = null;
    $this->failure = null;
    $this->accessFailure = null;
    $this->warnings = 0;
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(DeviceTemplateEditorAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new InventoryAccessDenied(false) : $this->actor));
    $container->set(DeviceTemplateEditorAccess::class, $access);

    $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
    $gateway->method('select')->willReturnCallback(function (int $actor, array $ids): array {
        $this->reads++;
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
        if (in_array(404, $ids, true)) {
            throw new DeviceTemplateNotFound('One or more selected device templates no longer exist.');
        }

        return array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Edge <' . $id . '>', 'class' => 'router', 'devices' => $id % 3, 'revision' => hash('sha256', (string) $id)], $ids);
    });
    $gateway->method('delete')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection): void {
        change(['delete', $actor, $selection->revisions]);
    });
    $gateway->method('duplicate')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection, string $format): array {
        change(['duplicate', $actor, $selection->revisions, $format]);

        return array_map(static fn(int $id): int => $id + 1000, $selection->ids());
    });
    $gateway->method('synchronize')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection): int {
        change(['sync', $actor, $selection->revisions]);

        return $this->warnings;
    });
    $container->set(DeviceTemplateEditorGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

/** @param array<mixed> $write */
function change(array $write): void
{
    if (test()->failure !== null) {
        throw test()->failure;
    }
    test()->writes = [...test()->writes, $write];
}

test('anonymous and unauthorized requests stop before any worker', function (string $operation): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        expect(get($operation, [1, 2])->getStatusCode())->toBe($status)
            ->and(post($operation, [1, 2], ['selection' => '[1,2]', 'revisions' => '{}'])->getStatusCode())->toBe($status);
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
})->with('operations');

dataset('operations', function (): iterable {
    yield 'delete' => ['delete'];
    yield 'duplicate' => ['duplicate'];
    yield 'sync' => ['sync'];
});

test('a selection outside the contract is refused before any read', function (): void {
    $cases = [
        'none' => [null, 400, 'Select at least one Device Template.'],
        'empty list' => [[], 400, 'Select at least one Device Template.'],
        'over the limit' => [array_map('strval', range(1, 101)), 400, 'Select at most 100 Device Templates at a time.'],
        'not a list' => [['a' => '1'], 400, 'Invalid Device Template selection.'],
        'scalar' => ['1', 400, 'Invalid Device Template selection.'],
        'nested' => [[['1']], 400, 'Invalid Device Template selection.'],
        'zero' => [['0'], 400, 'Invalid Device Template selection.'],
        'leading zero' => [['01'], 400, 'Invalid Device Template selection.'],
        'not a number' => [['x'], 400, 'Invalid Device Template selection.'],
        'beyond the column' => [['16777216'], 400, 'Invalid Device Template selection.'],
        'too many digits' => [['123456789'], 400, 'Invalid Device Template selection.'],
    ];
    foreach (['delete', 'duplicate', 'sync'] as $operation) {
        foreach ($cases as $name => [$ids, $status, $message]) {
            $query = $ids === null ? '' : '?' . http_build_query(['ids' => $ids]);
            $response = $this->kernel->handle(Request::create('/templates/devices/actions/' . $operation . $query));
            expect($response->getStatusCode())->toBe($status, $operation . ' ' . $name)
                ->and($response->getContent())->toBe($message, $operation . ' ' . $name);
        }
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
});

test('a repeated checkbox is one template and the maximum selection is one read', function (): void {
    $ids = array_map('strval', range(1, 100));
    $response = $this->kernel->handle(Request::create('/templates/devices/actions/delete?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
    expect($response->getStatusCode())->toBe(200);
    $page = (string) $response->getContent();
    expect(substr_count($page, 'Edge &lt;'))->toBe(99);
    // The query budget of the page: one worker read for the whole selection, however many rows.
    expect($this->reads)->toBe(1)
        ->and($this->writes)->toBe([])
        ->and(substr_count((string) $this->kernel->handle(Request::create('/templates/devices/actions/duplicate?' . http_build_query(['ids' => $ids])))->getContent(), 'Edge &lt;'))->toBe(100)
        ->and($this->reads)->toBe(2);
});

test('the confirmation names each template with the devices it would detach', function (): void {
    $response = get('delete', [3, 4, 5]);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
    $page = (string) $response->getContent();
    foreach (['Delete Device Templates', 'Edge &lt;3&gt; (Devices using it: 0)', 'Edge &lt;4&gt; (Devices using it: 1)', 'Edge &lt;5&gt; (Devices using it: 2)',
        'name="device_template_action[selection]"', 'name="device_template_action[revisions]"', 'name="device_template_action[_token]"', '/templates/devices/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=4&amp;ids%5B2%5D=5'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    expect($page)->not->toContain('Edge <3>')
        ->not->toContain('title_format');
    // A template that a device references keeps the whole selection: the page says so and offers no Continue.
    expect($page)->toContain('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.')
        ->not->toContain('<button type="submit">Continue</button>');
    $free = (string) get('delete', [3])->getContent();
    expect($free)->toContain('<button type="submit">Continue</button>')
        ->not->toContain('cannot be Deleted')
        ->and((string) $this->kernel->handle(Request::create('/templates/devices/actions/delete?ids[]=3', 'HEAD'))->getContent())->toBe('');

    $duplicate = (string) get('duplicate', [3])->getContent();
    expect($duplicate)->toContain('name="device_template_action[title_format]"')
        ->toContain('value="&lt;template_title&gt; (1)"')
        ->not->toContain('Devices using it');
    $sync = (string) get('sync', [3])->getContent();
    expect($sync)->toContain('This may take some time')
        ->not->toContain('title_format');
});

test('each operation runs once for the whole selection and returns to the list', function (): void {
    $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
    $fields = ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)];
    $delete = post('delete', [5, 3], $fields);
    expect([$delete->getStatusCode(), $delete->headers->get('Location')])->toBe([303, '/templates/devices']);
    $duplicate = post('duplicate', [3, 5], $fields + ['title_format' => '<template_title> (copy)']);
    expect([$duplicate->getStatusCode(), $duplicate->headers->get('Location')])->toBe([303, '/templates/devices']);
    $sync = post('sync', [3, 5], $fields);
    expect([$sync->getStatusCode(), $sync->headers->get('Location')])->toBe([303, '/templates/devices'])
        ->and($this->writes)->toBe([['delete', 42, $revisions], ['duplicate', 42, $revisions, '<template_title> (copy)'], ['sync', 42, $revisions]]);
    // One read for each confirmation shown before its write: the budget is two worker calls per action.
    expect($this->reads)->toBe(3);
});

test('a sync that could not reach a collector says so', function (): void {
    $this->warnings = 2;
    $revisions = [3 => hash('sha256', '3')];
    $response = post('sync', [3], ['selection' => '[3]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)]);
    expect($response->getStatusCode())->toBe(200);
    $page = (string) $response->getContent();
    expect($page)->toContain('The devices were synchronized.')
        ->toContain('collectors that could not be reached (2). Run a full sync')
        ->toContain('href="/templates/devices"')
        ->and($this->writes)->toHaveCount(1);
});

test('a malformed or foreign submission writes nothing', function (): void {
    $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
    $cases = [
        'selection of another list' => ['selection' => '[3,4]', 'revisions' => $revisions],
        'selection not JSON' => ['selection' => 'x', 'revisions' => $revisions],
        'revisions for other ids' => ['selection' => '[3]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)],
        'revisions not JSON' => ['selection' => '[3]', 'revisions' => 'x'],
        'revisions not hashes' => ['selection' => '[3]', 'revisions' => json_encode([3 => 'stale'], JSON_FORCE_OBJECT)],
        'nested revisions' => ['selection' => '[3]', 'revisions' => json_encode([3 => [1]], JSON_FORCE_OBJECT)],
        'revision not text' => ['selection' => '[3]', 'revisions' => '{"3":7}'],
        'extra field' => ['selection' => '[3]', 'revisions' => $revisions, 'extra' => '1'],
        'no token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => null],
        'wrong token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'forged'],
    ];
    foreach (['delete', 'duplicate', 'sync'] as $operation) {
        foreach ($cases as $name => $fields) {
            $response = post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
            expect($response->getStatusCode())->toBe(422, $operation . ' ' . $name);
        }
    }
    expect($this->writes)->toBe([]);
});

test('refusals are mapped to their status', function (): void {
    $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
    $fields = ['selection' => '[3]', 'revisions' => $revisions];
    $cases = [
        'stale' => [new DeviceTemplateConflict(), 409, 'The selected Device Templates changed since you opened this page. Reload before retrying.'],
        'gone' => [new DeviceTemplateNotFound('x'), 404, 'One or more selected Device Templates no longer exist.'],
        'denied at write time' => [new InventoryAccessDenied(false), 403, 'Access denied.'],
        'unauthenticated at write time' => [new InventoryAccessDenied(true), 401, 'Access denied.'],
        'unknown selection' => [new \InvalidArgumentException('x'), 422, 'Invalid Device Template selection.'],
    ];
    foreach (['delete', 'duplicate', 'sync'] as $operation) {
        foreach ($cases as $name => [$failure, $status, $message]) {
            $this->failure = $failure;
            $response = post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
            expect($response->getStatusCode())->toBe($status, $operation . ' ' . $name)
                ->and((string) $response->getContent())->toInclude($message, $operation . ' ' . $name);
        }
        $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
        $uncertain = post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
        expect($uncertain->getStatusCode())->toBe(502, $operation)
            ->and((string) $uncertain->getContent())->toContain('outcome is uncertain')
            ->and((string) $uncertain->getContent())->not->toContain('secret');
    }
    // A refused title format is shown against its field and the form stays open.
    $this->failure = new DeviceTemplateRejected('Each new name may have at most %count% characters.', ['%count%' => '100'], 'title_format');
    $rejected = post('duplicate', [3], $fields + ['title_format' => str_repeat('x', 200)]);
    expect($rejected->getStatusCode())->toBe(422)
        ->and((string) $rejected->getContent())->toContain('Each new name may have at most 100 characters.');
    // A refusal that names no field of this form is shown on the form.
    $this->failure = new DeviceTemplateRejected('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.');
    $inUse = post('delete', [3], $fields);
    expect($inUse->getStatusCode())->toBe(422)
        ->and((string) $inUse->getContent())->toContain('cannot be Deleted');
    $this->failure = new DeviceTemplateRejected('Enter a value.', [], 'name');
    expect((string) post('delete', [3], $fields)->getContent())->toContain('Enter a value.')
        ->and($this->writes)->toBe([]);
});

test('an unreachable main database is a controlled service unavailable', function (): void {
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    foreach (['delete', 'duplicate', 'sync'] as $operation) {
        $response = get($operation, [3]);
        expect($response->getStatusCode())->toBe(503, $operation)
            ->and($response->headers->get('Retry-After'))->toBe('30', $operation)
            ->and((string) $response->getContent())->not->toInclude('secret', $operation)
            ->and(post($operation, [3], ['selection' => '[3]', 'revisions' => '{}'])->getStatusCode())->toBe(503, $operation);
    }
    $this->readFailure = new InventoryAccessDenied(false);
    expect(get('delete', [3])->getStatusCode())->toBe(403);
    $this->readFailure = null;
    expect(get('delete', [404])->getStatusCode())->toBe(404);
    $this->accessFailure = new \RuntimeException('database down');
    expect(get('delete', [3])->getStatusCode())->toBe(503);
    $this->accessFailure = null;
    expect($this->writes)->toBe([]);
});

test('redirects stay below the installation directory', function (): void {
    $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
    $request = Request::create(
        '/cacti/app.php/templates/devices/actions/delete?ids[]=3',
        'POST',
        ['device_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']],
        server: ['HTTP_ORIGIN' => 'http://localhost', 'SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']
    );
    $response = $this->kernel->handle($request);

    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/cacti/app.php/templates/devices']);
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/devices/actions/delete?ids[]=3', server: ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']))->getContent();
    expect($page)->toContain('action="/cacti/app.php/templates/devices/actions/delete?ids%5B0%5D=3"')
        ->toContain('href="/cacti/app.php/templates/devices"');
});

test('french is selected from the user preference', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-FR');
    $container->set(LocalePreference::class, $preference);
    foreach (['delete' => ['Supprimer des modèles d’équipement', 'Équipements qui l’utilisent : 2', 'Les modèles d’équipement utilisés ne peuvent pas être supprimés.', 'Annuler'], 'duplicate' => ['Dupliquer des modèles d’équipement', 'Format du titre'], 'sync' => ['Synchroniser les équipements']] as $operation => $texts) {
        $request = Request::create('/templates/devices/actions/' . $operation . '?ids[]=5', cookies: ['Cacti' => 'fixture']);
        $page = (string) $this->kernel->handle($request)->getContent();
        expect($request->getLocale())->toBe('fr', $operation)
            ->and($page)->toInclude('<html lang="fr">', $operation);
        foreach ($texts as $text) {
            expect($page)->toInclude($text, $operation . ' ' . $text);
        }
    }
    $denied = $this->kernel->handle(Request::create('/templates/devices/actions/delete', cookies: ['Cacti' => 'fixture']));
    expect($denied->getContent())->toBe('Sélectionnez au moins un modèle d’équipement.');
});

/** @param list<int> $ids */
function get(string $operation, array $ids): Response
{
    return test()->kernel->handle(Request::create('/templates/devices/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)])));
}

/**
 * @param list<int> $ids
 * @param array<string, mixed> $fields
 */
function post(string $operation, array $ids, array $fields): Response
{
    $fields += ['_token' => 'csrf-token'];

    return test()->kernel->handle(Request::create('/templates/devices/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['device_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
