<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateLegacyRoutes;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\Request;

// Where graph_templates.php sends the old links. Every target is a route, so a subdirectory install keeps working, and no old form writes.

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->failure = null;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->failure !== null ? throw $this->failure : ($this->denied ? throw new GraphTemplateAccessDenied(false) : $this->actor));
    $container->set(GraphTemplateAccess::class, $access);
    // A worker must never start for a compatibility redirect.
    $gateway = $this->createMock(GraphTemplateEditorGateway::class);
    $gateway->expects($this->never())->method($this->anything());
    $container->set(GraphTemplateEditorGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('old links forward to their route', function (string $query, string $location): void {
    $response = $this->kernel->handle(Request::create('/templates/graphs/legacy?' . $query));
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([302, $location], $query)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
})->with('redirects');

dataset('redirects', function (): iterable {
    // An old link names only what it carries; the rest is the user's remembered filters or the defaults.
    $list = '/templates/graphs';
    yield 'the list' => ['', $list];
    yield 'the list by name' => ['action=list', $list];
    yield 'the old page forwarded its own redirect parameter' => ['header=false', $list];
    yield 'the old clear flag forgets the remembered filters' => ['clear=true', $list . '?clear=1'];
    yield 'the clear flag wins over the filters sent with it' => ['has_graphs=true&clear=1', $list . '?clear=1'];
    yield 'the old has-graphs switch' => ['has_graphs=true&header=false', $list . '?has_graphs=true'];
    yield 'the old unchecked switch' => ['has_graphs=false', $list . '?has_graphs=false'];
    yield 'the old table-prefixed id sort' => ['sort_column=gt.id&sort_direction=DESC', $list . '?sort_column=id&sort_direction=DESC'];
    yield 'the old image format sort' => ['sort_column=image_format_id', $list . '?sort_column=image_format'];
    yield 'the graphs sort' => ['sort_column=graphs&sort_direction=DESC', $list . '?sort_column=graphs&sort_direction=DESC'];
    yield 'filter, size, page and sort' => ['filter=Edge&rows=50&page=2&sort_column=gt.id&sort_direction=DESC', $list . '?filter=Edge&rows=50&page=2&sort_column=id&sort_direction=DESC'];
    yield 'the default size by its old value' => ['rows=-1', $list . '?rows=-1'];
    yield 'a parameter the new list does not take is not forwarded' => ['has_graphs=true&nonsense=1&selected_items=x&drp_action=1', $list . '?has_graphs=true'];
    yield 'clear is a flag only when it is true or 1' => ['clear=0&has_graphs=true', $list . '?has_graphs=true'];
    yield 'clear on an edit link is not an edit' => ['action=template_edit&id=7&clear=1', '/templates/graphs/7/edit'];
    yield 'new template' => ['action=template_edit', '/templates/graphs/new'];
    yield 'new template by zero' => ['action=template_edit&id=0', '/templates/graphs/new'];
    yield 'the old header flag on an edit link' => ['action=template_edit&id=7&header=false&page=2', '/templates/graphs/7/edit'];
    yield 'edit' => ['action=template_edit&id=7', '/templates/graphs/7/edit'];
    yield 'the largest id of the column' => ['action=template_edit&id=16777215', '/templates/graphs/16777215/edit'];
    // The input links go to the input shim, which validates them and lands on the input routes.
    yield 'a graph item input to edit' => ['action=input_edit&graph_template_id=3&id=5&header=false', '/graphing/graph-templates/inputs/legacy?action=input_edit&graph_template_id=3&id=5'];
    yield 'a new graph item input' => ['action=input_edit&graph_template_id=3', '/graphing/graph-templates/inputs/legacy?action=input_edit&graph_template_id=3'];
    yield 'a graph item input to remove' => ['action=input_remove&graph_template_id=3&id=5&selected_items=x', '/graphing/graph-templates/inputs/legacy?action=input_remove&graph_template_id=3&id=5'];
});

test('a link outside the contract is refused', function (string $query, int $status): void {
    expect($this->kernel->handle(Request::create('/templates/graphs/legacy?' . $query))->getStatusCode())->toBe($status, $query);
})->with('refused links');

dataset('refused links', function (): iterable {
    yield 'unknown filter value' => ['rows=0', 400];
    yield 'page that is not a number' => ['page=x', 400];
    yield 'sort direction that is not one' => ['sort_direction=SIDEWAYS', 400];
    yield 'sort column the list does not show' => ['sort_column=nope', 400];
    yield 'has-graphs switch that is not true or false' => ['has_graphs=1', 400];
    yield 'filter as an array' => ['filter[]=x', 400];
    yield 'action as an array' => ['action[]=template_edit', 400];
    yield 'id that is not a number' => ['action=template_edit&id=x', 400];
    yield 'id with a leading zero' => ['action=template_edit&id=07', 400];
    yield 'id beyond the column' => ['action=template_edit&id=16777216', 400];
    yield 'id as an array' => ['action=template_edit&id[]=1', 400];
    foreach (['save', 'actions', 'nonsense', 'item_remove', 'item_edit'] as $action) {
        yield 'changing or unknown action ' . $action => ['action=' . $action, 405];
    }
});

test('no old form is replayed', function (): void {
    $post = Request::create('/templates/graphs/legacy?action=actions', 'POST', ['drp_action' => '1', 'selected_items' => serialize([1]), 'chk_1' => 'on']);
    $response = $this->kernel->handle($post);
    expect($response->getStatusCode())->toBe(409)
        ->and((string) $response->getContent())->toContain('This Graph Template form has expired.');
    $save = $this->kernel->handle(Request::create('/templates/graphs/legacy', 'POST', ['save_component_template' => '1', 'id' => '4', 'name' => 'Edge']));
    expect($save->getStatusCode())->toBe(409)
        ->and($this->kernel->handle(Request::create('/templates/graphs/legacy?action=template_edit&id=7', 'POST'))->getStatusCode())->toBe(409);
    foreach (['actions&drp_action=1', 'save', 'nonsense'] as $link) {
        $get = $this->kernel->handle(Request::create('/templates/graphs/legacy?action=' . $link));
        expect([$get->getStatusCode(), $get->headers->get('Allow')])->toBe([405, 'GET, HEAD'], $link);
    }
});

test('a head request is forwarded like a get', function (): void {
    $response = $this->kernel->handle(Request::create('/templates/graphs/legacy?action=template_edit&id=7', 'HEAD'));
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([302, '/templates/graphs/7/edit']);
});

test('anonymous and unauthorized requests are refused', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        // Before the link is read: a link that would be refused is refused for the session first.
        foreach (['action=template_edit&id=7', 'action[]=x', 'action=template_edit&id=zz', 'rows=0', 'action=input_edit&graph_template_id=3'] as $link) {
            expect($this->kernel->handle(Request::create('/templates/graphs/legacy?' . $link))->getStatusCode())->toBe($status, $link);
        }
        expect($this->kernel->handle(Request::create('/templates/graphs/legacy', 'POST'))->getStatusCode())->toBe($status);
    }
});

test('an unreachable database is a controlled service unavailable', function (): void {
    $this->failure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    $response = $this->kernel->handle(Request::create('/templates/graphs/legacy?action=template_edit&id=7'));
    expect([$response->getStatusCode(), $response->headers->get('Retry-After')])->toBe([503, '30'])
        ->and((string) $response->getContent())->not->toContain('secret');
});

test('redirects stay below the installation directory', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
    foreach (['action=template_edit&id=7' => '/cacti/app.php/templates/graphs/7/edit', 'action=template_edit' => '/cacti/app.php/templates/graphs/new', '' => '/cacti/app.php/templates/graphs',
        'action=input_edit&graph_template_id=3&id=5' => '/cacti/app.php/graphing/graph-templates/inputs/legacy?action=input_edit&graph_template_id=3&id=5'] as $query => $location) {
        $response = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/legacy?' . $query, server: $server));
        expect($response->headers->get('Location'))->toBe($location, $query);
    }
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
    $post = $this->kernel->handle(Request::create('/templates/graphs/legacy', 'POST', cookies: ['Cacti' => 'fixture']));
    expect($post->getContent())->toBe('Ce formulaire de modèle de graphique a expiré. Rouvrez les modèles de graphique et utilisez l’éditeur.')
        ->and($this->kernel->handle(Request::create('/templates/graphs/legacy?action=template_edit&id=x', cookies: ['Cacti' => 'fixture']))->getContent())->toBe('Lien de modèle de graphique non valide.')
        ->and($this->kernel->handle(Request::create('/templates/graphs/legacy?action=save', cookies: ['Cacti' => 'fixture']))->getContent())->toBe('Ouvrez les modèles de graphique et utilisez leurs formulaires actuels.');
});

test('the page is only a forwarder', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/graph_templates.php');
    expect($source)->toContain("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/templates/graphs/legacy');")
        ->not->toContain('db_execute')
        ->not->toContain('include(');
    // The route the shim names is the one served, below any installation directory.
    $request = LegacyPageForwarder::request(Request::create('/cacti/graph_templates.php?action=template_edit&id=7', server: ['SCRIPT_NAME' => '/cacti/graph_templates.php', 'SCRIPT_FILENAME' => '/var/www/cacti/graph_templates.php', 'PHP_SELF' => '/cacti/graph_templates.php']), dirname(__DIR__, 2), '/templates/graphs/legacy');
    $response = $this->kernel->handle($request);
    expect($response->headers->get('Location'))->toBe('/cacti/app.php/templates/graphs/7/edit');
});
