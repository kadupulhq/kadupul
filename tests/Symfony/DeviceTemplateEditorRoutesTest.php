<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DeviceTemplateEditorRoutesTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private bool $emptyLists = false;
    /** @var list<array{string, mixed...}> */
    private array $writes = [];

    protected function setUp(): void
    {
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

            return ['template' => ['id' => 3, 'name' => 'Edge <i>', 'class' => 'router'], 'revision' => self::REVISION, 'classes' => $classes] + $lists;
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        $paths = ['/templates/devices/new', '/templates/devices/3/edit', '/templates/devices/3/graph-templates/add', '/templates/devices/3/data-queries/6/remove'];
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach ($paths as $path) {
                if (!str_ends_with($path, '/add')) {
                    self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                }
                self::assertSame($status, $this->post($path, ['item' => '7'])->getStatusCode(), $path);
            }
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testEditorEscapesStoredTextAndListsTheLinks(): void
    {
        $response = $this->get('/templates/devices/3/edit');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
        $page = (string) $response->getContent();
        foreach (['Device Templates [edit: Edge &lt;i&gt;]', 'Traffic &lt;b&gt;', 'Interfaces', 'Plugin &lt;class&gt;', 'value="Edge &lt;i&gt;"',
            '/templates/devices/3/graph-templates/5/remove', '/templates/devices/3/data-queries/6/remove', 'Add Graph Template', 'Add Data Query'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('Edge <i>', $page);
        self::assertMatchesRegularExpression('/<option value="router" selected="selected">Network Router<\/option>/', $page);
        self::assertMatchesRegularExpression('/<option value="7">CPU<\/option>/', $page);
        self::assertSame(1, $this->reads, 'one worker read per page');
        $reads = $this->reads;
        foreach (['/templates/devices/16777216/edit', '/templates/devices/16777216/graph-templates/5/remove'] as $beyond) {
            self::assertSame(404, $this->get($beyond)->getStatusCode(), $beyond);
        }
        self::assertSame(404, $this->post('/templates/devices/16777216/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode());
        self::assertSame($reads, $this->reads, 'an id beyond the column range never reaches the worker');
        foreach (['/templates/devices/9/edit', '/templates/devices/0/edit', '/templates/devices/99999999/edit', '/templates/devices/999999999/edit'] as $missing) {
            self::assertSame(404, $this->get($missing)->getStatusCode(), $missing);
        }
        $new = (string) $this->get('/templates/devices/new')->getContent();
        self::assertStringContainsString('Device Templates [new]', $new);
        self::assertStringContainsString('Save the device template first', $new);
        self::assertStringNotContainsString('/graph-templates/add', $new);
        self::assertSame(200, $this->get('/templates/devices/3/edit?saved[]=1')->getStatusCode());
        foreach (['1' => 'Device template saved.', 'linked' => 'Item added to the device template.', 'unlinked' => 'Item removed from the device template.'] as $flag => $message) {
            self::assertStringContainsString('<output>' . $message . '</output>', (string) $this->get('/templates/devices/3/edit?saved=' . $flag)->getContent());
        }
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/devices/3/edit', 'HEAD'))->getContent());
    }

    public function testAnEditorWithNothingToAddOrRemoveSaysSo(): void
    {
        $this->emptyLists = true;
        $page = (string) $this->get('/templates/devices/3/edit')->getContent();

        self::assertStringContainsString('No associated graph templates.', $page);
        self::assertStringContainsString('No associated data queries.', $page);
        self::assertStringNotContainsString('Add Graph Template', $page);
    }

    public function testInvalidSubmissionsAreRefusedBeforeAnyWrite(): void
    {
        $fields = ['name' => 'Edge', 'class' => 'switch', 'revision' => self::REVISION, '_token' => 'csrf-token'];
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
                $response = $this->post($path, $submitted, 'device_template');
                self::assertSame(422, $response->getStatusCode(), $name . ' ' . $path);
                self::assertStringNotContainsString('<script>', (string) $response->getContent(), $name);
            }
        }
        self::assertSame([], $this->writes);
    }

    public function testWorkerOutcomesMapToResponses(): void
    {
        $fields = ['name' => 'Edge', 'class' => 'switch', 'revision' => self::REVISION, '_token' => 'csrf-token'];
        $this->failure = new DeviceTemplateConflict();
        self::assertSame(409, $this->post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode());
        $this->failure = new DeviceTemplateRejected('Choose a valid device class.', [], 'class');
        $rejected = $this->post('/templates/devices/3/edit', $fields, 'device_template');
        self::assertSame(422, $rejected->getStatusCode());
        self::assertStringContainsString('Choose a valid device class.', (string) $rejected->getContent());
        $this->failure = new DeviceTemplateRejected('Invalid command.');
        self::assertStringContainsString('Invalid command.', (string) $this->post('/templates/devices/3/edit', $fields, 'device_template')->getContent());
        $this->failure = new DeviceTemplateNotFound('gone');
        self::assertSame(404, $this->post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode());
        $this->failure = new InventoryAccessDenied(false);
        self::assertSame(403, $this->post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode());
        $this->failure = new InventoryAccessDenied(true);
        self::assertSame(401, $this->post('/templates/devices/3/edit', $fields, 'device_template')->getStatusCode());
        $this->failure = new \RuntimeException('Operation outcome is unknown. Reload before retrying.');
        $unknown = $this->post('/templates/devices/3/edit', $fields, 'device_template');
        self::assertSame(502, $unknown->getStatusCode());
        self::assertStringContainsString('Save outcome is uncertain.', (string) $unknown->getContent());
        self::assertSame([], $this->writes);
    }

    public function testValidSubmissionsSaveThroughTheWorker(): void
    {
        $saved = $this->post('/templates/devices/3/edit', ['name' => ' Edge ', 'class' => 'switch', 'revision' => self::REVISION, '_token' => 'csrf-token'], 'device_template');
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/templates/devices/3/edit?saved=1', $saved->headers->get('Location'));
        self::assertSame(['save', 42, 3, ['name' => 'Edge', 'class' => 'switch'], self::REVISION], $this->writes[0]);

        $created = $this->post('/templates/devices/new', ['name' => 'New', 'class' => 'router', 'revision' => '', '_token' => 'csrf-token'], 'device_template');
        self::assertSame('/templates/devices/9/edit?saved=1', $created->headers->get('Location'));
        self::assertSame(['save', 42, 0, ['name' => 'New', 'class' => 'router'], ''], $this->writes[1]);
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $request = Request::create(
            '/cacti/app.php/templates/devices/3/edit',
            'POST',
            ['device_template' => ['name' => 'Edge', 'class' => 'switch', 'revision' => self::REVISION, '_token' => 'csrf-token']],
            server: ['HTTP_ORIGIN' => 'http://localhost', 'SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']
        );
        $response = $this->kernel->handle($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/cacti/app.php/templates/devices/3/edit?saved=1', $response->headers->get('Location'));
    }

    public function testAddingAnItemAcceptsOnlyAnOfferedCandidate(): void
    {
        $linked = $this->post('/templates/devices/3/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item');
        self::assertSame(303, $linked->getStatusCode());
        self::assertSame('/templates/devices/3/edit?saved=linked', $linked->headers->get('Location'));
        $this->post('/templates/devices/3/data-queries/add', ['item' => '8', '_token' => 'csrf-token'], 'device_template_item');
        self::assertSame([['link', 42, 3, 'graph-template', 7], ['link', 42, 3, 'data-query', 8]], $this->writes);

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
            $response = $this->post('/templates/devices/3/graph-templates/add', $fields, 'device_template_item');
            self::assertSame(422, $response->getStatusCode(), $name);
            self::assertStringNotContainsString('<script>', (string) $response->getContent(), $name);
        }
        self::assertSame($before, $this->writes);
        self::assertSame(405, $this->get('/templates/devices/3/graph-templates/add')->getStatusCode());
        self::assertSame(404, $this->post('/templates/devices/9/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode());
        self::assertSame(404, $this->get('/templates/devices/3/hosts/5/remove')->getStatusCode());
    }

    public function testChangeOutcomesMapToResponses(): void
    {
        $fields = ['item' => '7', '_token' => 'csrf-token'];
        foreach ([[new InventoryAccessDenied(false), 403], [new InventoryAccessDenied(true), 401], [new DeviceTemplateConflict(), 409], [new DeviceTemplateNotFound('x'), 404],
            [new DeviceTemplateRejected('x'), 422], [new \RuntimeException('Operation failed.'), 502]] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->post('/templates/devices/3/graph-templates/add', $fields, 'device_template_item')->getStatusCode(), $failure::class);
            self::assertSame($status, $this->post('/templates/devices/3/graph-templates/5/remove', ['_token' => 'csrf-token'], 'device_template_remove')->getStatusCode(), $failure::class);
        }
        self::assertSame([], $this->writes);
    }

    public function testRemovalNeedsAConfirmationThatTheGetNeverApplies(): void
    {
        $page = $this->get('/templates/devices/3/graph-templates/5/remove');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertStringContainsString('Graph Template Name: Traffic &lt;b&gt;', $html);
        self::assertStringContainsString('Continue', $html);
        self::assertSame([], $this->writes);
        self::assertStringContainsString('Data Query Name: Interfaces', (string) $this->get('/templates/devices/3/data-queries/6/remove')->getContent());
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/devices/3/graph-templates/5/remove', 'HEAD'))->getContent());

        $removed = $this->post('/templates/devices/3/graph-templates/5/remove', ['_token' => 'csrf-token'], 'device_template_remove');
        self::assertSame(303, $removed->getStatusCode());
        self::assertSame('/templates/devices/3/edit?saved=unlinked', $removed->headers->get('Location'));
        self::assertSame([['unlink', 42, 3, 'graph-template', 5]], $this->writes);

        foreach (['missing token' => [], 'extra field' => ['extra' => '1', '_token' => 'csrf-token']] as $name => $fields) {
            self::assertSame(422, $this->post('/templates/devices/3/graph-templates/5/remove', $fields, 'device_template_remove')->getStatusCode(), $name);
        }
        // An item that is not linked, in either kind, or beyond the id range, has nothing to remove.
        foreach (['/templates/devices/3/graph-templates/6/remove', '/templates/devices/3/data-queries/5/remove', '/templates/devices/9/graph-templates/5/remove', '/templates/devices/3/graph-templates/16777216/remove'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        self::assertCount(1, $this->writes);
    }

    public function testAnUnreachableMainDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        foreach (['/templates/devices/new', '/templates/devices/3/edit', '/templates/devices/3/graph-templates/5/remove'] as $path) {
            $response = $this->get($path);
            self::assertSame(503, $response->getStatusCode(), $path);
            self::assertSame('30', $response->headers->get('Retry-After'), $path);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $path);
        }
        self::assertSame(503, $this->post('/templates/devices/3/graph-templates/add', ['item' => '7', '_token' => 'csrf-token'], 'device_template_item')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testFrenchIsSelectedFromTheUserPreference(): void
    {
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
            self::assertSame('fr', $request->getLocale(), $path);
            self::assertStringContainsString('<html lang="fr">', $page, $path);
            foreach ($texts as $text) {
                self::assertStringContainsString($text, $page, $path . ' ' . $text);
            }
        }
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields, string $prefix = 'device_template'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', [$prefix => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
