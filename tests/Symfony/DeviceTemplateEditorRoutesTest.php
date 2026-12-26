<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateEditorRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->readFailure = null;
    $this->failure = null;
    $this->emptyLists = false;
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(DeviceTemplateEditorAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new InventoryAccessDenied(false) : $this->actor);
    $container->set(DeviceTemplateEditorAccess::class, $access);

    $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actor, int $id): array {
        $this->reads++;
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
        $lists = $this->emptyLists ? ['graph_templates' => [], 'data_queries' => [], 'available_graph_templates' => [], 'available_data_queries' => []] : ['graph_templates' => [['id' => 5, 'name' => 'Traffic <b>']], 'data_queries' => [['id' => 6, 'name' => 'Interfaces']],
            'available_graph_templates' => [['id' => 7, 'name' => 'CPU']], 'available_data_queries' => [['id' => 8, 'name' => 'Disks']]];
        $classes = ['router' => 'Network Router', 'switch' => 'Network Switch', 'x-plugin' => 'Plugin <class>'];
        if ($id === 0) {
            return ['template' => null, 'revision' => '', 'classes' => $classes, 'graph_templates' => [], 'data_queries' => [], 'available_graph_templates' => [], 'available_data_queries' => []];
        }
        if ($id !== 3) {
            throw new DeviceTemplateNotFound('Device template not found.');
        }

        return ['template' => ['id' => 3, 'name' => 'Edge <i>', 'class' => 'router'], 'revision' => REVISION, 'classes' => $classes] + $lists;
    });
    $gateway->method('save')->willReturnCallback(function (int $actor, int $id, DeviceTemplateSettings $settings, string $revision): array {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->writes[] = ['save', $actor, $id, $settings->columns(), $revision];

        return ['id' => $id > 0 ? $id : 9];
    });
    foreach (['link', 'unlink'] as $method) {
        $gateway->method($method)->willReturnCallback(function (int $actor, int $id, string $kind, int $item) use ($method): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = [$method, $actor, $id, $kind, $item];
        });
    }
    $container->set(DeviceTemplateEditorGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the worker', function (): void {
    $paths = ['/templates/devices/new', '/templates/devices/3/edit', '/templates/devices/3/graph-templates/add', '/templates/devices/3/data-queries/6/remove'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            if (!str_ends_with($path, '/add')) {
                expect(get($path)->getStatusCode())->toBe($status, $path);
            }
            expect(post($path, ['item' => '7'])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('editor escapes stored text and lists the links', function (): void {
    $response = get('/templates/devices/3/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
    $page = (string) $response->getContent();
    foreach (['Device Templates [edit: Edge &lt;i&gt;]', 'Traffic &lt;b&gt;', 'Interfaces', 'Plugin &lt;class&gt;', 'value="Edge &lt;i&gt;"',
        '/templates/devices/3/graph-templates/5/remove', '/templates/devices/3/data-queries/6/remove', 'Add Graph Template', 'Add Data Query'] as $text) {
        expect($page)->toContain($text);
    }
    expect($page)->not->toContain('Edge <i>')
        ->toMatch('/<option value="router" selected="selected">Network Router<\/option>/')
        ->toMatch('/<option value="7">CPU<\/option>/')
        ->and($this->reads)->toBe(1, 'one worker read per page');
    $reads = $this->reads;
    foreach (['/templates/devices/16777216/edit', '/templates/devices/16777216/graph-templates/5/remove'] as $beyond) {
        expect(get($beyond)->getStatusCode())->toBe(404, $beyond);
    }
    expect(post('/templates/devices/16777216/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode())->toBe(404)
        ->and($this->reads)->toBe($reads, 'an id beyond the column range never reaches the worker');
    foreach (['/templates/devices/9/edit', '/templates/devices/0/edit', '/templates/devices/99999999/edit', '/templates/devices/999999999/edit'] as $missing) {
        expect(get($missing)->getStatusCode())->toBe(404, $missing);
    }
    $new = (string) get('/templates/devices/new')->getContent();
    expect($new)->toContain('Device Templates [new]')
        ->toContain('Save the device template first')
        ->not->toContain('/graph-templates/add')
        ->and(get('/templates/devices/3/edit?saved[]=1')->getStatusCode())->toBe(200);
    foreach (['1' => 'Device template saved.', 'linked' => 'Item added to the device template.', 'unlinked' => 'Item removed from the device template.'] as $flag => $message) {
        expect((string) get('/templates/devices/3/edit?saved=' . $flag)->getContent())->toContain('<output>' . $message . '</output>');
    }
    expect((string) $this->kernel->handle(Request::create('/templates/devices/3/edit', 'HEAD'))->getContent())->toBe('');
});

test('an editor with nothing to add or remove says so', function (): void {
    $this->emptyLists = true;
    $page = (string) get('/templates/devices/3/edit')->getContent();

    expect($page)->toContain('No associated graph templates.')
        ->toContain('No associated data queries.')
        ->not->toContain('Add Graph Template');
});

test('invalid submissions are refused before any write', function (): void {
    $fields = ['name' => 'Edge', 'class' => 'switch', 'revision' => REVISION, '_token' => 'csrf-token'];
    $cases = [
        'missing token' => array_diff_key($fields, ['_token' => true]),
        'extra field' => ['extra' => '1'] + $fields,
        'empty name' => ['name' => ' '] + $fields,
        'multi-line name' => ['name' => "a\nb"] + $fields,
        'name too long' => ['name' => str_repeat('é', 101)] + $fields,
        'class not offered' => ['class' => 'nonesuch<script>'] + $fields,
        'no class' => ['class' => ''] + $fields,
        'array where a scalar is expected' => ['name' => ['x']] + $fields,
    ];
    foreach ($cases as $name => $submitted) {
        foreach (['/templates/devices/3/edit', '/templates/devices/new'] as $path) {
            $response = post($path, $submitted, 'device_template');
            expect($response->getStatusCode())->toBe(422, $name . ' ' . $path)
                ->and((string) $response->getContent())->not->toInclude('<script>', $name);
        }
    }
    expect($this->writes)->toBe([]);
});

test('worker outcomes map to responses', function (): void {
    $fields = ['name' => 'Edge', 'class' => 'switch', 'revision' => REVISION, '_token' => 'csrf-token'];
    $this->failure = new DeviceTemplateConflict();
    expect(post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode())->toBe(409);
    $this->failure = new DeviceTemplateRejected('Choose a valid device class.', [], 'class');
    $rejected = post('/templates/devices/3/edit', $fields, 'device_template');
    expect($rejected->getStatusCode())->toBe(422)
        ->and((string) $rejected->getContent())->toContain('Choose a valid device class.');
    $this->failure = new DeviceTemplateRejected('Invalid command.');
    expect((string) post('/templates/devices/3/edit', $fields, 'device_template')->getContent())->toContain('Invalid command.');
    $this->failure = new DeviceTemplateNotFound('gone');
    expect(post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode())->toBe(404);
    $this->failure = new InventoryAccessDenied(false);
    expect(post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode())->toBe(403);
    $this->failure = new InventoryAccessDenied(true);
    expect(post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode())->toBe(401);
    $this->failure = new \RuntimeException('Operation outcome is unknown. Reload before retrying.');
    $unknown = post('/templates/devices/3/edit', $fields, 'device_template');
    expect($unknown->getStatusCode())->toBe(502)
        ->and((string) $unknown->getContent())->toContain('Save outcome is uncertain.')
        ->and($this->writes)->toBe([]);
});

test('valid submissions save through the worker', function (): void {
    $saved = post('/templates/devices/3/edit', ['name' => ' Edge ', 'class' => 'switch', 'revision' => REVISION, '_token' => 'csrf-token'], 'device_template');
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/templates/devices/3/edit?saved=1')
        ->and($this->writes[0])->toBe(['save', 42, 3, ['name' => 'Edge', 'class' => 'switch'], REVISION]);

    $created = post('/templates/devices/new', ['name' => 'New', 'class' => 'router', 'revision' => '', '_token' => 'csrf-token'], 'device_template');
    expect($created->headers->get('Location'))->toBe('/templates/devices/9/edit?saved=1')
        ->and($this->writes[1])->toBe(['save', 42, 0, ['name' => 'New', 'class' => 'router'], '']);
});

test('redirects stay below the installation directory', function (): void {
    $request = Request::create(
        '/cacti/app.php/templates/devices/3/edit',
        'POST',
        ['device_template' => ['name' => 'Edge', 'class' => 'switch', 'revision' => REVISION, '_token' => 'csrf-token']],
        server: ['HTTP_ORIGIN' => 'http://localhost', 'SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']
    );
    $response = $this->kernel->handle($request);

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/cacti/app.php/templates/devices/3/edit?saved=1');
});

test('adding an item accepts only an offered candidate', function (): void {
    $linked = post('/templates/devices/3/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item');
    expect($linked->getStatusCode())->toBe(303)
        ->and($linked->headers->get('Location'))->toBe('/templates/devices/3/edit?saved=linked');
    post('/templates/devices/3/data-queries/add', ['item' => '8', '_token' => 'csrf-token'], 'device_template_item');
    expect($this->writes)->toBe([['link', 42, 3, 'graph-template', 7], ['link', 42, 3, 'data-query', 8]]);

    $before = $this->writes;
    $cases = [
        'already linked' => ['item' => '5', '_token' => 'csrf-token'],
        'another kind\'s candidate' => ['item' => '8', '_token' => 'csrf-token'],
        'not a number' => ['item' => '7<script>', '_token' => 'csrf-token'],
        'array' => ['item' => ['7'], '_token' => 'csrf-token'],
        'empty' => ['item' => '', '_token' => 'csrf-token'],
        'extra field' => ['item' => '7', 'extra' => '1', '_token' => 'csrf-token'],
        'missing token' => ['item' => '7'],
    ];
    foreach ($cases as $name => $fields) {
        $response = post('/templates/devices/3/graph-templates/add', $fields, 'device_template_item');
        expect($response->getStatusCode())->toBe(422, $name)
            ->and((string) $response->getContent())->not->toInclude('<script>', $name);
    }
    expect($this->writes)->toBe($before)
        ->and(get('/templates/devices/3/graph-templates/add')->getStatusCode())->toBe(405)
        ->and(post('/templates/devices/9/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode())->toBe(404)
        ->and(get('/templates/devices/3/hosts/5/remove')->getStatusCode())->toBe(404);
});

test('change outcomes map to responses', function (): void {
    $fields = ['item' => '7', '_token' => 'csrf-token'];
    foreach ([[new InventoryAccessDenied(false), 403], [new InventoryAccessDenied(true), 401], [new DeviceTemplateConflict(), 409], [new DeviceTemplateNotFound('x'), 404],
        [new DeviceTemplateRejected('x'), 422], [new \RuntimeException('Operation failed.'), 502]] as [$failure, $status]) {
        $this->failure = $failure;
        expect(post('/templates/devices/3/graph-templates/add', $fields, 'device_template_item')->getStatusCode())->toBe($status, $failure::class)
            ->and(post('/templates/devices/3/graph-templates/5/remove', ['_token' => 'csrf-token'], 'device_template_remove')->getStatusCode())->toBe($status, $failure::class);
    }
    expect($this->writes)->toBe([]);
});

test('removal needs a confirmation that the get never applies', function (): void {
    $page = get('/templates/devices/3/graph-templates/5/remove');
    expect($page->getStatusCode())->toBe(200);
    $html = (string) $page->getContent();
    expect($html)->toContain('Graph Template Name: Traffic &lt;b&gt;')
        ->toContain('Continue')
        ->and($this->writes)->toBe([])
        ->and((string) get('/templates/devices/3/data-queries/6/remove')->getContent())->toContain('Data Query Name: Interfaces')
        ->and((string) $this->kernel->handle(Request::create('/templates/devices/3/graph-templates/5/remove', 'HEAD'))->getContent())->toBe('');

    $removed = post('/templates/devices/3/graph-templates/5/remove', ['_token' => 'csrf-token'], 'device_template_remove');
    expect($removed->getStatusCode())->toBe(303)
        ->and($removed->headers->get('Location'))->toBe('/templates/devices/3/edit?saved=unlinked')
        ->and($this->writes)->toBe([['unlink', 42, 3, 'graph-template', 5]]);

    foreach (['missing token' => [], 'extra field' => ['extra' => '1', '_token' => 'csrf-token']] as $name => $fields) {
        expect(post('/templates/devices/3/graph-templates/5/remove', $fields, 'device_template_remove')->getStatusCode())->toBe(422, $name);
    }
    // An item that is not linked, in either kind, or beyond the id range, has nothing to remove.
    foreach (['/templates/devices/3/graph-templates/6/remove', '/templates/devices/3/data-queries/5/remove', '/templates/devices/9/graph-templates/5/remove', '/templates/devices/3/graph-templates/16777216/remove'] as $path) {
        expect(get($path)->getStatusCode())->toBe(404, $path);
    }
    expect($this->writes)->toHaveCount(1);
});

test('an unreachable main database is a controlled service unavailable', function (): void {
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    foreach (['/templates/devices/new', '/templates/devices/3/edit', '/templates/devices/3/graph-templates/5/remove'] as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe(503, $path)
            ->and($response->headers->get('Retry-After'))->toBe('30', $path)
            ->and((string) $response->getContent())->not->toInclude('secret', $path);
    }
    expect(post('/templates/devices/3/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode())->toBe(503)
        ->and($this->writes)->toBe([]);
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
    foreach (['/templates/devices/3/edit' => ['Modèles d’équipement [modifier : Edge &lt;i&gt;]', 'Modèles de graphique associés', 'Ajouter une requête de données', 'Routeur réseau', 'Plugin &lt;class&gt;'],
        '/templates/devices/3/graph-templates/5/remove' => ['Retirer un élément du modèle d’équipement', 'Nom du modèle de graphique : Traffic &lt;b&gt;', 'Annuler']] as $path => $texts) {
        $request = Request::create($path, cookies: ['Cacti' => 'fixture']);
        $page = (string) $this->kernel->handle($request)->getContent();
        expect($request->getLocale())->toBe('fr', $path)
            ->and($page)->toInclude('<html lang="fr">', $path);
        foreach ($texts as $text) {
            expect($page)->toInclude($text, $path . ' ' . $text);
        }
    }
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $prefix = 'device_template'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', [$prefix => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
