<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateItemRoutes;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\GraphTemplateSnapshot;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Moving and removing the items of a graph template through the real kernel, with the gateway replaced by a
// recording double whose answers have the worker's shape. Every refusal is proved to stop before a write.

const REVISION = GraphTemplateSnapshot::ITEMS_REVISION;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->accessFailure = null;
    $this->readFailure = null;
    $this->failure = null;
    $this->reads = 0;
    $this->urlPath = '/';
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new GraphTemplateAccessDenied(false) : $this->actor));
    $container->set(GraphTemplateAccess::class, $access);

    $gateway = $this->createMock(GraphTemplateEditorGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actor, int $id): array {
        ++$this->reads;
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
        if ($id !== 3) {
            throw new GraphTemplateNotFound('Graph Template not found.');
        }

        return GraphTemplateSnapshot::find($id, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
    });
    foreach (['moveItemUp', 'moveItemDown', 'removeItem'] as $name) {
        $gateway->method($name)->willReturnCallback(function (int $actor, int $template, int $item, string $revision) use ($name): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = [$name, $actor, $template, $item, $revision];
        });
    }
    $container->set(GraphTemplateEditorGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the worker', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        expect(move(['moveUp' => '11'])->getStatusCode())->toBe($status)
            ->and(get('/templates/graphs/3/items/11/remove')->getStatusCode())->toBe($status)
            ->and(remove(11)->getStatusCode())->toBe($status);
    }
    // A grant that cannot be read at all is the caller's to retry.
    $this->actor = new Actor(42, 'operator');
    $this->denied = false;
    $this->accessFailure = new \RuntimeException('database down');
    expect(move(['moveUp' => '11'])->getStatusCode())->toBe(503)
        ->and(get('/templates/graphs/3/items/11/remove')->getStatusCode())->toBe(503)
        ->and(remove(11)->getStatusCode())->toBe(503)
        ->and([$this->reads, $this->writes])->toBe([0, []]);
});

test('a move sends the item and the revision the editor showed', function (): void {
    $up = move(['moveUp' => '12']);
    expect([$up->getStatusCode(), $up->headers->get('Location')])->toBe([303, '/templates/graphs/3/edit?item=moved'])
        ->and($up->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $down = move(['moveDown' => '11']);
    expect([$down->getStatusCode(), $down->headers->get('Location')])->toBe([303, '/templates/graphs/3/edit?item=moved'])
        ->and($this->writes)->toBe([['moveItemUp', 42, 3, 12, REVISION], ['moveItemDown', 42, 3, 11, REVISION]]);
    // The worker is not read to move: the editor's own revision is what it checks.
    expect($this->reads)->toBe(0);
});

dataset('foreign moves', function (): iterable {
    yield 'no button' => [[]];
    yield 'both buttons' => [['moveUp' => '11', 'moveDown' => '12']];
    yield 'item zero' => [['moveUp' => '0']];
    yield 'item with a leading zero' => [['moveUp' => '011']];
    yield 'item not a number' => [['moveDown' => '1e1']];
    yield 'item with a sign' => [['moveDown' => '+11']];
    yield 'item beyond the column' => [['moveUp' => '4294967296']];
    yield 'item far beyond the column' => [['moveUp' => '99999999999']];
    yield 'item as a list' => [['moveUp' => ['11']]];
    yield 'revision missing' => [['moveUp' => '11', 'revision' => null]];
    yield 'revision of another shape' => [['moveUp' => '11', 'revision' => 'stale']];
    yield 'revision in capitals' => [['moveUp' => '11', 'revision' => strtoupper(REVISION)]];
    yield 'extra field' => [['moveUp' => '11', 'extra' => '1']];
    yield 'no token' => [['moveUp' => '11', '_token' => null]];
    yield 'wrong token' => [['moveUp' => '11', '_token' => 'forged']];
});

test('a malformed or foreign move writes nothing', function (array $fields): void {
    $response = move($fields);
    expect([400, 422])->toInclude($response->getStatusCode(), (string) $response->getContent())
        ->and($this->writes)->toBe([])
        ->and($this->reads)->toBe(0);
})->with('foreign moves');

test('a move only answers a post of an id the column can hold', function (): void {
    expect(get('/templates/graphs/3/items/move')->getStatusCode())->toBe(405)
        ->and($this->kernel->handle(Request::create('/templates/graphs/3/items/move', 'PUT'))->getStatusCode())->toBe(405);
    foreach (['/templates/graphs/0/items/move', '/templates/graphs/03/items/move', '/templates/graphs/x/items/move', '/templates/graphs/12345678901/items/move'] as $malformed) {
        expect(post($malformed, ['moveUp' => '11'])->getStatusCode())->toBe(404, $malformed);
    }
    // A template id beyond its column is a 404 before the form is read.
    expect(post('/templates/graphs/16777216/items/move', ['moveUp' => '11'])->getStatusCode())->toBe(404)
        ->and(post('/templates/graphs/9999999999/items/move', ['moveUp' => '11'])->getStatusCode())->toBe(404)
        ->and($this->writes)->toBe([]);
});

dataset('refusals', function (): iterable {
    yield 'item gone' => [new GraphTemplateNotFound('x'), 404, 'Graph Template item not found.'];
    yield 'stale items' => [new GraphTemplateConflict(), 409, 'The items of the Graph Template changed since you opened this page. Reload before retrying.'];
    yield 'refused by the worker' => [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'];
    yield 'grant withdrawn' => [new GraphTemplateAccessDenied(false), 403, 'Access denied.'];
    yield 'session lost' => [new GraphTemplateAccessDenied(true), 401, 'Access denied.'];
});

test('a refused move is mapped to its status', function (\Throwable $failure, int $status, string $message): void {
    $this->failure = $failure;
    foreach (['moveUp', 'moveDown'] as $button) {
        $response = move([$button => '11']);
        expect([$response->getStatusCode(), (string) $response->getContent()])->toBe([$status, $message], $button);
    }
})->with('refusals');

test('a move whose outcome is unknown is not reported as done', function (): void {
    $this->failure = new \RuntimeException('worker died');
    $response = move(['moveUp' => '11']);
    expect([$response->getStatusCode(), (string) $response->getContent()])->toBe([502, 'Move outcome is uncertain. Reload before retrying.'])
        ->and($response->headers->get('Location'))->toBeNull();
});

test('the removal is confirmed before it is made', function (): void {
    $response = get('/templates/graphs/3/items/11/remove');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $page = (string) $response->getContent();
    foreach (['Remove Graph Item', 'Graph Template: Edge &lt;i&gt;', 'Item # 1', 'AREA', 'Traffic &lt;b&gt; (traffic_in)', 'action="/templates/graphs/3/items/11/remove"',
        'name="graph_template_item_remove[revision]" value="' . REVISION . '"', 'name="graph_template_item_remove[_token]"', 'href="/templates/graphs/3/edit"', 'Continue'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    expect($page)->not->toContain('Edge <i>')
        ->and((string) get('/templates/graphs/3/items/12/remove')->getContent())->toContain('Item # 2')
        ->and((string) $this->kernel->handle(Request::create('/templates/graphs/3/items/11/remove', 'HEAD'))->getContent())->toBe('');
    // Showing the page writes nothing, and reads once.
    expect([$this->writes, $this->reads])->toBe([[], 3]);
});

test('a removal sends the item and the revision the confirmation showed', function (): void {
    $response = remove(12);
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/templates/graphs/3/edit?item=removed'])
        ->and($this->writes)->toBe([['removeItem', 42, 3, 12, REVISION]]);
});

test('an item or template that is not there is answered 404 before any write', function (): void {
    // Item 99 is not one of template 3; template 9 does not exist.
    foreach (['/templates/graphs/3/items/99/remove', '/templates/graphs/9/items/11/remove'] as $path) {
        expect(get($path)->getStatusCode())->toBe(404, $path)
            ->and(post($path, ['revision' => REVISION], 'graph_template_item_remove')->getStatusCode())->toBe(404, $path);
    }
    // An id beyond its column never reaches the worker, and a route that is not a decimal id is not this page.
    $reads = $this->reads;
    foreach (['/templates/graphs/16777216/items/11/remove', '/templates/graphs/3/items/4294967296/remove'] as $beyond) {
        expect(get($beyond)->getStatusCode())->toBe(404, $beyond)
            ->and(post($beyond, ['revision' => REVISION], 'graph_template_item_remove')->getStatusCode())->toBe(404, $beyond);
    }
    expect($this->reads)->toBe($reads);
    foreach (['/templates/graphs/3/items/0/remove', '/templates/graphs/3/items/011/remove', '/templates/graphs/3/items/x/remove', '/templates/graphs/3/items/12345678901/remove'] as $malformed) {
        expect(get($malformed)->getStatusCode())->toBe(404, $malformed);
    }
    expect($this->writes)->toBe([]);
});

test('an unreadable template is the callers to retry', function (): void {
    $this->readFailure = new \RuntimeException('database down');
    $response = get('/templates/graphs/3/items/11/remove');
    expect([$response->getStatusCode(), $response->headers->get('Retry-After')])->toBe([503, '30'])
        ->and(remove(11)->getStatusCode())->toBe(503);
    $this->readFailure = new GraphTemplateAccessDenied(false);
    expect(get('/templates/graphs/3/items/11/remove')->getStatusCode())->toBe(403)
        ->and($this->writes)->toBe([]);
});

dataset('foreign removals', function (): iterable {
    yield 'revision missing' => [['revision' => null]];
    yield 'revision of another shape' => [['revision' => 'stale']];
    yield 'revision in capitals' => [['revision' => strtoupper(REVISION)]];
    yield 'extra field' => [['extra' => '1']];
    yield 'no token' => [['_token' => null]];
    yield 'wrong token' => [['_token' => 'forged']];
});

test('a malformed or foreign removal writes nothing', function (array $fields): void {
    $response = remove(11, $fields);
    expect($response->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);
})->with('foreign removals');

test('a refused removal shows its reason on the confirmation', function (): void {
    $cases = [
        [new GraphTemplateConflict(), 409, 'The items of the Graph Template changed since you opened this page. Reload before retrying.'],
        [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'],
        [new \RuntimeException('worker died'), 502, 'Remove outcome is uncertain. Reload before retrying.'],
    ];
    foreach ($cases as [$failure, $status, $message]) {
        $this->failure = $failure;
        $response = remove(11);
        expect($response->getStatusCode())->toBe($status, $message)
            ->and((string) $response->getContent())->toContain($message)
            ->and($response->headers->get('Location'))->toBeNull();
    }
    foreach ([[new GraphTemplateNotFound('x'), 404], [new GraphTemplateAccessDenied(false), 403], [new GraphTemplateAccessDenied(true), 401]] as [$failure, $status]) {
        $this->failure = $failure;
        expect(remove(11)->getStatusCode())->toBe($status);
    }
});

test('redirects and forms stay below the installation directory', function (): void {
    $this->urlPath = '/cacti/';
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $moved = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/move', 'POST', ['graph_template_item_move' => ['revision' => REVISION, 'moveDown' => '11', '_token' => 'csrf-token']], server: $server));
    expect([$moved->getStatusCode(), $moved->headers->get('Location')])->toBe([303, '/cacti/app.php/templates/graphs/3/edit?item=moved']);
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/11/remove', server: $server))->getContent();
    foreach (['action="/cacti/app.php/templates/graphs/3/items/11/remove"', 'href="/cacti/app.php/templates/graphs/3/edit"'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    $removed = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/11/remove', 'POST', ['graph_template_item_remove' => ['revision' => REVISION, '_token' => 'csrf-token']], server: $server));
    expect($removed->headers->get('Location'))->toBe('/cacti/app.php/templates/graphs/3/edit?item=removed');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function move(array $fields): Response
{
    return post('/templates/graphs/3/items/move', $fields);
}

/** @param array<string, mixed> $fields */
function remove(int $item, array $fields = []): Response
{
    return post('/templates/graphs/3/items/' . $item . '/remove', $fields, 'graph_template_item_remove');
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $form = 'graph_template_item_move'): Response
{
    // A null field is left out of the request, as a browser leaves out what it does not submit.
    $fields += ['revision' => REVISION, '_token' => 'csrf-token'];

    return test()->kernel->handle(Request::create($uri, 'POST', [$form => array_filter($fields, static fn(mixed $value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
