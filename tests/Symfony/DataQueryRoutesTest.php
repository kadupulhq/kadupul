<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataQueryRoutes;

use Kadupul\DataInput\Application\DataInputConflict;
use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\DataInput\Application\Port\DataQueryAccess;
use Kadupul\DataInput\Application\Port\DataQueryGateway;
use Kadupul\DataInput\Domain\DataInputNotFound;
use Kadupul\DataInput\Domain\DataQueryRejected;
use Kadupul\DataInput\Domain\DataQuerySettings;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const FIELDS = ['name' => 'Interfaces <b>', 'description' => 'Stored <i>', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml',
    'data_input_id' => '2', 'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->failure = null;
    $this->partial = false;
    $this->configuration = ['collector_id' => 1];
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(DataQueryAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new DataInputDenied() : $this->actor);
    $container->set(DataQueryAccess::class, $access);

    $gateway = $this->createMock(DataQueryGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actor, int $id): array {
        $this->reads++;
        $inputs = [2 => 'Get SNMP Data (Indexed)', 5 => 'Script <u>'];
        if ($id === 0) {
            return ['query' => null, 'revision' => '', 'xml' => 'none', 'inputs' => $inputs];
        }
        if ($id !== 7) {
            throw new DataInputNotFound('Data query not found.');
        }
        return ['query' => ['id' => 7, 'name' => 'Interfaces <b>', 'description' => 'Stored <i>', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml', 'data_input_id' => 2],
            'revision' => REVISION, 'xml' => 'missing', 'inputs' => $inputs];
    });
    $gateway->method('save')->willReturnCallback(function (int $actor, int $id, DataQuerySettings $settings, string $revision): array {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->writes[] = [$actor, $id, $settings, $revision];
        return ['id' => $id > 0 ? $id : 8, 'partial' => $this->partial];
    });
    $container->set(DataQueryGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => $this->configuration);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the worker', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/data-collection/queries/new', '/data-collection/queries/7/edit'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, FIELDS)->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('editor escapes stored text and links the associations', function (): void {
    $response = get('/data-collection/queries/7/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    foreach (['Data Queries [edit: Interfaces &lt;b&gt;]', 'value="Stored &lt;i&gt;"', 'Script &lt;u&gt;', 'Could not locate XML file.',
        'href="/data-collection/queries/7/graphs"', 'value="&lt;path_cacti&gt;/resource/snmp_queries/interface.xml"'] as $text) {
        expect($page)->toContain($text);
    }
    expect($page)->not->toContain('Interfaces <b>')
        ->toMatch('/<option value="2" selected="selected">Get SNMP Data \(Indexed\)<\/option>/');
    foreach (['/data-collection/queries/9/edit', '/data-collection/queries/0/edit', '/data-collection/queries/99999999/edit', '/data-collection/queries/999999999/edit'] as $missing) {
        expect(get($missing)->getStatusCode())->toBe(404, $missing);
    }
    $new = (string) get('/data-collection/queries/new')->getContent();
    expect($new)->toContain('Data Queries [new]');
    // Legacy offered the resource directory as the starting XML path.
    expect($new)->toContain('value="&lt;path_cacti&gt;/resource/"')
        ->not->toContain('data_queries.php?action=edit')
        ->and(get('/data-collection/queries/7/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and((string) get('/data-collection/queries/7/edit?saved=1')->getContent())->toContain('Data query saved.')
        ->and((string) get('/data-collection/queries/7/edit?saved=partial')->getContent())->toContain('Perform a Full Sync')
        ->and((string) $this->kernel->handle(Request::create('/data-collection/queries/7/edit', 'HEAD'))->getContent())->toBe('');
});

test('invalid submissions are refused before the worker', function (): void {
    $cases = [
        'missing token' => array_diff_key(FIELDS, ['_token' => true]),
        'extra field' => ['extra' => '1'] + FIELDS,
        'empty name' => ['name' => ' '] + FIELDS,
        'multi-line name' => ['name' => "a\nb"] + FIELDS,
        'name too long' => ['name' => str_repeat('é', 101)] + FIELDS,
        'description too long' => ['description' => str_repeat('d', 256)] + FIELDS,
        'empty XML path' => ['xml_path' => ''] + FIELDS,
        'unlisted Data Input Method' => ['data_input_id' => '3<script>'] + FIELDS,
        'no Data Input Method' => ['data_input_id' => ''] + FIELDS,
        'array where a scalar is expected' => ['xml_path' => ['x']] + FIELDS,
    ];
    foreach ($cases as $name => $fields) {
        $response = post('/data-collection/queries/7/edit', $fields);
        expect($response->getStatusCode())->toBe(422, $name)
            ->and((string) $response->getContent())->not->toInclude('<script>', $name);
    }
    expect($this->writes)->toBe([]);
});

test('worker outcomes map to responses', function (): void {
    $this->failure = new DataInputConflict('The data query changed since you opened this form. Reload before saving.');
    expect(post('/data-collection/queries/7/edit', FIELDS)->getStatusCode())->toBe(409);
    // The worker refuses an XML file outside the resource tree on its field.
    $this->failure = new DataQueryRejected('Enter the path of a readable XML file under the resource directory.', [], 'xml_path');
    $rejected = post('/data-collection/queries/7/edit', ['xml_path' => '/etc/passwd'] + FIELDS);
    expect($rejected->getStatusCode())->toBe(422)
        ->and((string) $rejected->getContent())->toContain('Enter the path of a readable XML file under the resource directory.');
    $this->failure = new DataInputNotFound('Data query not found.');
    expect(post('/data-collection/queries/7/edit', FIELDS)->getStatusCode())->toBe(404);
    $this->failure = new DataInputDenied();
    expect(post('/data-collection/queries/7/edit', FIELDS)->getStatusCode())->toBe(403);
    $this->failure = new \RuntimeException('Operation outcome is unknown. Reload before retrying.');
    $unknown = post('/data-collection/queries/7/edit', FIELDS);
    expect($unknown->getStatusCode())->toBe(502)
        ->and((string) $unknown->getContent())->toContain('Save outcome is uncertain.')
        ->and($this->writes)->toBe([]);
});

test('valid submissions save through the worker', function (): void {
    $saved = post('/data-collection/queries/7/edit', ['name' => ' Interfaces ', 'data_input_id' => '5'] + FIELDS);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/data-collection/queries/7/edit?saved=1');
    [$actor, $id, $settings, $revision] = $this->writes[0];
    expect([$actor, $id, $revision])->toBe([42, 7, REVISION])
        ->and($settings->columns())->toBe(['name' => 'Interfaces', 'description' => 'Stored <i>', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml', 'data_input_id' => 5]);

    $this->partial = true;
    $created = post('/data-collection/queries/new', ['revision' => ''] + FIELDS);
    expect($created->headers->get('Location'))->toBe('/data-collection/queries/8/edit?saved=partial')
        ->and([$this->writes[1][1], $this->writes[1][3]])->toBe([0, '']);
});

test('the editor renders in the configured locale', function (): void {
    // The locale subscriber selects the forced installation locale for a signed-in browser, as production does.
    $this->configuration['forced_locale'] = 'fr-FR';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    $page = (string) $this->kernel->handle(Request::create('/data-collection/queries/7/edit', 'GET', [], ['Cacti' => 'fixture']))->getContent();
    expect($page)->toContain('<html lang="fr">');
    foreach (['Requêtes de données [modifier : Interfaces &lt;b&gt;]', 'Méthode d’acquisition des données', 'Chemin XML', 'Impossible de trouver le fichier XML.'] as $text) {
        expect($page)->toContain($text);
    }
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', ['data_query' => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
