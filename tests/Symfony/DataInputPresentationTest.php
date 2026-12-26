<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataInputPresentation;

use Kadupul\DataInput\Application\Port\DataInputAccess;
use Kadupul\DataInput\Application\Port\DataInputGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

test('french method editor escapes raw commands and uses session locale', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $actor = new Actor(9, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(DataInputAccess::class);
        $access->method('authorize')->willReturn($actor);
        $container->set(DataInputAccess::class, $access);
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->once())->method('execute')->with(9, 'find', 3, [])->willReturn(['method' => ['id' => 3, 'name' => '<script>method</script>', 'type_id' => 1, 'input_string' => '  perl <path_cacti>/script.pl <argument>  '], 'fields' => [], 'counts' => ['templates' => 0, 'data_sources' => 0], 'revision' => str_repeat('a', 64), 'whitelist' => 'disabled']);
        $container->set(DataInputGateway::class, $gateway);
        $config = $this->createMock(LegacyConfiguration::class);
        $config->method('values')->willReturn(['forced_locale' => 'fr']);
        $container->set(LegacyConfiguration::class, $config);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT,value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $locale = $this->createMock(LocalePreference::class);
        $locale->method('preferredLocale')->willReturn('fr');
        $container->set(LocalePreference::class, $locale);
        $response = $kernel->handle(Request::create('/data-inputs/3/edit?language=en', 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('<html lang="fr">')
            ->and($response->getContent())->toContain('Enregistrer')
            ->and($response->getContent())->toContain('&lt;script&gt;method&lt;/script&gt;')
            ->and($response->getContent())->toContain('  perl &lt;path_cacti&gt;/script.pl &lt;argument&gt;  ');
    } finally {
        $kernel->shutdown();
    }
});

test('partial bulk status includes retry links outside the visible page', function (): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->once())->method('execute')->with(9, 'list', 0, $this->anything())->willReturn(['items' => [], 'total' => 0, 'filter' => '', 'rows' => 10, 'default_rows' => false, 'page' => 1, 'sort' => 'name', 'direction' => 'ASC']);
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs?saved=partial&retry_ids=37,38'));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('role="alert"')
            ->and($response->getContent())->toContain('propagation is incomplete');
        foreach ([37, 38] as $id) {
            expect($response->getContent())->toContain('/data-inputs/' . $id . '/propagate')
                ->and($response->getContent())->toContain('Retry propagation for input ' . $id);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('whitelist confirmation rejects missing and forged tokens without mutation', function (): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->exactly(3))->method('execute')->with(9, 'find', 3, [])->willReturn(['method' => ['id' => 3, 'name' => 'Fixture', 'type_id' => 1, 'input_string' => '/usr/bin/printf 1'], 'fields' => [], 'counts' => ['templates' => 0, 'data_sources' => 0], 'revision' => str_repeat('a', 64), 'whitelist' => 'requires_update']);
        $container->set(DataInputGateway::class, $gateway);
        foreach ([null, 'forged', ['invalid']] as $token) {
            $payload = ['revision' => str_repeat('a', 64)];
            if ($token !== null) {
                $payload['_token'] = $token;
            }
            $response = $kernel->handle(Request::create('/data-inputs/3/whitelist?_token=query-only', 'POST', ['data_input_action' => $payload]));
            expect($response->getStatusCode())->toBe(422);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('new output fields default to updating rra', function (): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->method('execute')->willReturn(['method' => ['id' => 3, 'name' => 'Fixture', 'type_id' => 1, 'input_string' => '<x>'], 'fields' => [], 'revision' => str_repeat('a', 64)]);
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs/3/fields/0?direction=out'));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toMatch('/<input[^>]+name="data_input_field\[update_rra\]"[^>]+checked="checked"/');
    } finally {
        $kernel->shutdown();
    }
});

test('bulk confirmation uses one selection worker for one hundred inputs', function (): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $ids = range(1, 100);
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->once())->method('execute')->with(9, 'selection', 0, ['ids' => $ids])->willReturn(['selection' => array_fill_keys($ids, str_repeat('a', 64)), 'names' => array_map(static fn(int $id): string => 'Input ' . $id, $ids)]);
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs/actions/duplicate?' . http_build_query(['ids' => $ids])));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Input 100');
    } finally {
        $kernel->shutdown();
    }
});

test('field deletion confirmation names only the selected field and escapes its values', function (string $language, string $label): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $locale = $this->createMock(LocalePreference::class);
        $locale->method('preferredLocale')->willReturn($language);
        $container->set(LocalePreference::class, $locale);
        $config = $this->createMock(LegacyConfiguration::class);
        $config->method('values')->willReturn(['forced_locale' => $language]);
        $container->set(LegacyConfiguration::class, $config);
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->once())->method('execute')->willReturn(['method' => ['id' => 3, 'name' => 'Fixture'], 'fields' => [['id' => 7, 'name' => '<script>Friendly</script>', 'data_name' => '<selected>'], ['id' => 8, 'name' => 'Other field', 'data_name' => 'other']], 'revision' => str_repeat('a', 64)]);
        $container->set(DataInputGateway::class, $gateway);
        $request = Request::create('/data-inputs/3/field_delete?field=7', 'GET', [], ['Cacti' => 'fixture']);
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('&lt;script&gt;Friendly&lt;/script&gt;')
            ->and($response->getContent())->toContain('&lt;selected&gt;')
            ->and($response->getContent())->not->toContain('Other field')
            ->and($response->getContent())->toContain('<p>' . $label . ': Fixture</p>')
            ->and($response->getContent())->not->toContain('<p>field_delete:')
            ->and($request->getPathInfo())->toBe('/data-inputs/3/field_delete')
            ->and($request->query->get('field'))->toBe('7');
    } finally {
        $kernel->shutdown();
    }
})->with('field deletion locales');

dataset('field deletion locales', function (): iterable {
    yield 'English' => ['en', 'Delete field'];
    yield 'French' => ['fr', 'Supprimer le champ'];
});

test('handoff results report their operation without claiming local persistence', function (string $operation, bool $partial, string $message): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $state = ['method' => ['id' => 3, 'name' => 'Fixture', 'type_id' => 1, 'input_string' => '/usr/bin/printf 1'], 'fields' => [], 'counts' => ['templates' => 0, 'data_sources' => 0], 'revision' => str_repeat('a', 64), 'whitelist' => 'requires_update'];
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->exactly(3))->method('execute')->willReturnCallback(static function (int $actor, string $action, int $id, array $payload) use ($state, $operation, $partial): array {
            expect($actor)->toBe(9)
                ->and($id)->toBe(3);
            if ($action === 'find') {
                return $state;
            }
            expect($action)->toBe($operation)
                ->and($payload['revision'])->toBe($state['revision']);
            return ['id' => 3, 'partial' => $partial];
        });
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs/3/' . $operation, 'POST', ['data_input_action' => ['revision' => $state['revision'], '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost']));
        expect($response->getStatusCode())->toBe(303, $response->getContent());
        $location = $response->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        expect($query['operation'] ?? null)->toBe($operation)
            ->and($query['saved'])->toBe($partial ? 'partial' : '1');
        $page = $kernel->handle(Request::create($location));
        expect($page->getStatusCode())->toBe(200, $page->getContent())
            ->and($page->getContent())->toContain($message)
            ->and($page->getContent())->not->toContain('Data input saved.')
            ->and($page->getContent())->not->toContain('Local changes were saved.')
            ->and(str_contains($page->getContent(), 'role="alert"'))->toBe($partial);
    } finally {
        $kernel->shutdown();
    }
})->with('handoff results');

dataset('handoff results', function (): iterable {
    yield ['propagate', false, 'Collector propagation completed.'];
    yield ['propagate', true, 'Collector propagation is incomplete.'];
    yield ['whitelist', false, 'Whitelist verification and collector propagation completed.'];
    yield ['whitelist', true, 'Whitelist verification or collector propagation is incomplete.'];
});

test('french handoff results use translated operation messages', function (string $operation, bool $partial, string $message): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $locale = $this->createMock(LocalePreference::class);
        $locale->method('preferredLocale')->willReturn('fr');
        $container->set(LocalePreference::class, $locale);
        $config = $this->createMock(LegacyConfiguration::class);
        $config->method('values')->willReturn(['forced_locale' => 'fr']);
        $container->set(LegacyConfiguration::class, $config);
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->once())->method('execute')->with(9, 'find', 3, [])->willReturn(['method' => ['id' => 3, 'name' => 'Fixture', 'type_id' => 1, 'input_string' => '/usr/bin/printf 1'], 'fields' => [], 'counts' => ['templates' => 0, 'data_sources' => 0], 'revision' => str_repeat('a', 64), 'whitelist' => 'requires_update']);
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs/3/edit?' . http_build_query(['operation' => $operation, 'saved' => $partial ? 'partial' : '1']), 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('<html lang="fr">')
            ->and($response->getContent())->toContain($message)
            ->and($response->getContent())->not->toContain('Collector propagation')
            ->and($response->getContent())->not->toContain('Whitelist verification')
            ->and(str_contains($response->getContent(), 'role="alert"'))->toBe($partial);
    } finally {
        $kernel->shutdown();
    }
})->with('french handoff results');

dataset('french handoff results', function (): iterable {
    yield ['propagate', false, 'Propagation aux collecteurs terminée.'];
    yield ['propagate', true, 'La propagation aux collecteurs est incomplète.'];
    yield ['whitelist', false, 'Vérification de la liste blanche et propagation aux collecteurs terminées.'];
    yield ['whitelist', true, 'La vérification de la liste blanche ou la propagation aux collecteurs est incomplète.'];
});

test('bulk results preserve operation and localized completion message', function (string $operation, bool $partial, string $language, string $message): void {
    [$kernel, $container] = authorizedKernel();
    try {
        $locale = $this->createMock(LocalePreference::class);
        $locale->method('preferredLocale')->willReturn($language);
        $container->set(LocalePreference::class, $locale);
        $config = $this->createMock(LegacyConfiguration::class);
        $config->method('values')->willReturn(['forced_locale' => $language]);
        $container->set(LegacyConfiguration::class, $config);
        $selection = [3 => str_repeat('a', 64)];
        $gateway = $this->createMock(DataInputGateway::class);
        $gateway->expects($this->exactly(3))->method('execute')->willReturnCallback(static function (int $actor, string $action, int $id, array $payload) use ($selection, $operation, $partial): array {
            expect($actor)->toBe(9)
                ->and($id)->toBe(0);
            if ($action === 'selection') {
                expect($payload['ids'])->toBe([3]);
                return ['selection' => $selection, 'names' => ['Fixture']];
            }
            if ($action === 'list') {
                return ['items' => [], 'total' => 0, 'filter' => '', 'rows' => 10, 'default_rows' => false, 'page' => 1, 'sort' => 'name', 'direction' => 'ASC'];
            }
            expect($action)->toBe('bulk_' . $operation)
                ->and($payload['selection'])->toBe($selection);
            return ['ids' => $operation === 'duplicate' ? [37] : [3], 'partial' => $partial];
        });
        $container->set(DataInputGateway::class, $gateway);
        $response = $kernel->handle(Request::create('/data-inputs/actions/' . $operation . '?ids[]=3', 'POST', ['data_input_action' => ['revision' => json_encode($selection, JSON_THROW_ON_ERROR), '_token' => 'csrf-token'] + ($operation === 'duplicate' ? ['title' => '<input_title> (1)'] : [])], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
        expect($response->getStatusCode())->toBe(303, $response->getContent());
        $location = $response->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        expect($query['operation'] ?? null)->toBe('bulk_' . $operation)
            ->and($query['saved'])->toBe($partial ? 'partial' : '1');
        $page = $kernel->handle(Request::create($location, 'GET', [], ['Cacti' => 'fixture']));
        expect($page->getStatusCode())->toBe(200)
            ->and($page->getContent())->toContain('<html lang="' . $language . '">')
            ->and($page->getContent())->toContain($message)
            ->and($page->getContent())->not->toContain('Data input saved.')
            ->and($page->getContent())->not->toContain('Entrée de données enregistrée.')
            ->and(str_contains($page->getContent(), 'role="alert"'))->toBe($partial);
        if ($partial) {
            expect($page->getContent())->toContain('/data-inputs/37/propagate');
        }
    } finally {
        $kernel->shutdown();
    }
})->with('bulk results');

dataset('bulk results', function (): iterable {
    yield ['delete', false, 'en', 'Selected data input methods deleted.'];
    yield ['duplicate', false, 'en', 'Selected data input methods duplicated.'];
    yield ['duplicate', true, 'en', 'Selected data input methods duplicated. Collector or whitelist propagation is incomplete.'];
    yield ['delete', false, 'fr', 'Méthodes d’entrée de données sélectionnées supprimées.'];
    yield ['duplicate', false, 'fr', 'Méthodes d’entrée de données sélectionnées dupliquées.'];
    yield ['duplicate', true, 'fr', 'Méthodes d’entrée de données sélectionnées dupliquées. La propagation aux collecteurs ou à la liste blanche est incomplète.'];
});

function authorizedKernel(): array
{
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $actor = new Actor(9, 'operator');
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $container->set(ConsoleAccess::class, $console);
    $access = test()->createMock(DataInputAccess::class);
    $access->method('authorize')->willReturn($actor);
    $container->set(DataInputAccess::class, $access);
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT,value TEXT)');
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    return [$kernel, $container];
}
