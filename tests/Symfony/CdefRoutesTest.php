<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CdefRoutes;

use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Port\CdefPreferences;
use Kadupul\GraphDefinition\Application\Port\CdefStore;
use Kadupul\GraphDefinition\Application\Query\CdefAccessDenied;
use Kadupul\GraphDefinition\Domain\Cdef;
use Kadupul\GraphDefinition\Domain\CdefFilters;
use Kadupul\GraphDefinition\Domain\CdefFunctions;
use Kadupul\GraphDefinition\Domain\CdefItem;
use Kadupul\GraphDefinition\Domain\CdefPage;
use Kadupul\GraphDefinition\Domain\CdefSummary;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->locale = null;
    $this->writes = [];
    $this->listed = [];
    $this->saved = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(CdefAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new CdefAccessDenied(false) : $this->actor);
    $container->set(CdefAccess::class, $access);
    $this->store = $this->createMock(CdefStore::class);
    $this->store->method('defaultRows')->willReturn(25);
    $this->store->method('defaultHasGraphs')->willReturn(false);
    $this->store->method('list')->willReturnCallback(function (CdefFilters $filters): CdefPage {
        $this->listed[] = $filters;
        return new CdefPage([new CdefSummary(3, 'Bits <b>', 2, 1, 0), new CdefSummary(4, 'Free', 0, 0, 0)], 60, $filters);
    });
    $this->store->method('find')->willReturnCallback(fn(int $id): ?Cdef => $id === 3 ? new Cdef(3, 'Bits <b>', REVISION, [
        new CdefItem(10, 1, CdefFunctions::SPECIAL_DATA_SOURCE, 'CURRENT_DATA_SOURCE', 'Current Graph Item Data Source'),
        new CdefItem(11, 2, CdefFunctions::CUSTOM_STRING, '8', '8'),
        new CdefItem(12, 3, CdefFunctions::OPERATOR, '3', '*'),
    ], 'CURRENT_DATA_SOURCE,8,*') : null);
    $this->store->method('findMany')->willReturnCallback(fn(array $ids): array => array_intersect_key([
        3 => ['summary' => new CdefSummary(3, 'Bits <b>', 2, 1, 0), 'revision' => REVISION],
        4 => ['summary' => new CdefSummary(4, 'Free', 0, 0, 0), 'revision' => REVISION],
    ], array_flip($ids)));
    $this->store->method('functions')->willReturn(['1' => 'SIN', '42' => 'ABS']);
    $this->store->method('references')->willReturn(['4' => 'Free']);
    foreach (['save', 'saveItem', 'deleteItem', 'moveItem', 'duplicate', 'delete'] as $method) {
        $this->store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): int {
            if (str_contains(json_encode($arguments, JSON_THROW_ON_ERROR), '"stale"')) {
                throw new \InvalidArgumentException('The CDEF changed since you opened this form. Reload before saving.');
            }
            $this->writes[] = [$method, $arguments];
            return 3;
        });
    }
    $container->set(CdefStore::class, $this->store);
    $this->preferences = $this->createMock(CdefPreferences::class);
    $this->preferences->method('save')->willReturnCallback(function (array $filters): void {
        $this->saved[] = $filters;
    });
    $container->set(CdefPreferences::class, $this->preferences);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1] + ($this->locale === null ? [] : ['forced_locale' => $this->locale]));
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = ['/graph-definitions/cdefs', '/graph-definitions/cdefs/new', '/graph-definitions/cdefs/3/edit',
        '/graph-definitions/cdefs/3/items/0', '/graph-definitions/cdefs/3/items/10/delete',
        '/graph-definitions/cdefs/actions/delete?ids[]=4', '/graph-definitions/cdefs/legacy'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
        }
        expect(post('/graph-definitions/cdefs/3/items/10/move/up', ['cdef_item_change_10' => ['revision' => REVISION, '_token' => 'csrf-token']])->getStatusCode())->toBe($status)
            ->and(post('/graph-definitions/cdefs/legacy', ['action' => 'actions'])->getStatusCode())->toBe($status);
    }
    expect($this->listed)->toBe([])
        ->and($this->writes)->toBe([]);
});

test('list escapes names marks usage and remembers filters', function (): void {
    $response = get('/graph-definitions/cdefs?filter=bits&rows=10&sort_column=graphs&sort_direction=DESC&has_graphs=true');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    expect($html)->toContain('Bits &lt;b&gt;')
        ->not->toContain('Bits <b>')
        ->toContain('class="cactiTable"')
        ->toContain('class="filterTable"')
        ->toContain('<option value="10" selected>')
        ->toContain('rel="next"')
        ->toMatch('#<td>Bits &lt;b&gt;</a></td>|<td>No</td>#')
        ->and([$this->listed[0]->filter, $this->listed[0]->rows, $this->listed[0]->sortColumn, $this->listed[0]->sortDirection, $this->listed[0]->hasGraphs])->toBe(['bits', 10, 'graphs', 'DESC', true]);
    expect($this->saved[0]['filter'])->toBe('bits');
    foreach (['sort_column=c.name', 'sort_direction=up', 'rows=0', 'filter[]=x', 'has_graphs=yes', 'deleted=2', 'unknown=1'] as $query) {
        expect(get('/graph-definitions/cdefs?' . $query)->getStatusCode())->toBe(400, $query);
    }
});

test('plain visit restores saved filters and clear resets them', function (): void {
    $this->preferences->expects($this->once())->method('load')->willReturn(['filter' => 'saved']);
    get('/graph-definitions/cdefs');
    expect($this->listed[0]->filter)->toBe('saved')
        ->and($this->saved)->toBe([]);
    get('/graph-definitions/cdefs?clear=1');
    expect($this->listed[1]->filter)->toBe('')
        ->and($this->saved[0]['filter'])->toBe('');
});

test('editor saves with csrf and revision and renders items', function (): void {
    $page = (string) get('/graph-definitions/cdefs/3/edit')->getContent();
    expect($page)->toContain('cdef=CURRENT_DATA_SOURCE,8,*')
        ->toContain('Current Graph Item Data Source')
        ->toContain('name="cdef[revision]" value="' . REVISION . '"')
        ->toContain('/graph-definitions/cdefs/3/items/11/move/up')
        ->and(get('/graph-definitions/cdefs/9/edit')->getStatusCode())->toBe(404);

    $fields = ['name' => 'Renamed', 'revision' => REVISION, '_token' => 'csrf-token'];
    expect(post('/graph-definitions/cdefs/3/edit', ['cdef' => ['name' => 'Renamed', 'revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post('/graph-definitions/cdefs/3/edit', ['cdef' => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and(post('/graph-definitions/cdefs/3/edit', ['cdef' => $fields + ['system' => '1']])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([])
        ->and(post('/graph-definitions/cdefs/3/edit', ['cdef' => ['revision' => 'stale'] + $fields])->getStatusCode())->toBe(409);
    $response = post('/graph-definitions/cdefs/3/edit', ['cdef' => $fields]);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/graph-definitions/cdefs/3/edit?saved=1')
        ->and($this->writes[0])->toBe(['save', [42, 3, 'Renamed', REVISION]]);
    $created = post('/graph-definitions/cdefs/new', ['cdef' => ['name' => 'New', 'revision' => '', '_token' => 'csrf-token']]);
    expect($created->getStatusCode())->toBe(303)
        ->and($this->writes[1])->toBe(['save', [42, null, 'New', null]]);
});

test('item type comes from the page not the submitted form', function (): void {
    $page = (string) get('/graph-definitions/cdefs/3/items/0?type=2')->getContent();
    expect($page)->toContain('<option value="2" selected>')
        ->toContain('<option value="3">*</option>')
        ->not->toContain('name="cdef_item[type]"')
        ->and(get('/graph-definitions/cdefs/3/items/0?type=3')->getStatusCode())->toBe(400)
        ->and(get('/graph-definitions/cdefs/3/items/99')->getStatusCode())->toBe(404);

    $path = '/graph-definitions/cdefs/3/items/0?type=2';
    expect(post($path, ['cdef_item' => ['value' => '3', 'revision' => REVISION, 'type' => '1', '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and(post($path, ['cdef_item' => ['value' => '42', 'revision' => REVISION, '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([])
        ->and(post($path, ['cdef_item' => ['value' => '3', 'revision' => REVISION, '_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and($this->writes[0])->toBe(['saveItem', [42, 3, null, CdefFunctions::OPERATOR, '3', REVISION]]);
    // An existing item opens with its own type and value.
    expect((string) get('/graph-definitions/cdefs/3/items/11')->getContent())->toContain('value="8"')
        ->and((string) get('/graph-definitions/cdefs/3/items/0?type=5')->getContent())->toContain('<option value="4">Free</option>');
});

test('item delete and move need a post with the revision', function (): void {
    $confirmation = (string) get('/graph-definitions/cdefs/3/items/12/delete')->getContent();
    expect($confirmation)->toContain('Click Continue to delete the following CDEF Item.')
        ->toContain('<strong>*</strong>')
        ->and(post('/graph-definitions/cdefs/3/items/12/delete', ['cdef_item_change' => ['revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post('/graph-definitions/cdefs/3/items/12/delete', ['cdef_item_change' => ['revision' => 'stale', '_token' => 'csrf-token']])->getStatusCode())->toBe(409)
        ->and(post('/graph-definitions/cdefs/3/items/12/delete', ['cdef_item_change' => ['revision' => REVISION, '_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and($this->writes[0])->toBe(['deleteItem', [42, 3, 12, REVISION]]);

    expect(get('/graph-definitions/cdefs/3/items/11/move/up')->getStatusCode())->toBe(405)
        ->and(post('/graph-definitions/cdefs/3/items/11/move/up', ['cdef_item_change_11' => ['revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post('/graph-definitions/cdefs/3/items/11/move/down', ['cdef_item_change_11' => ['revision' => REVISION, '_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and($this->writes[1])->toBe(['moveItem', [42, 3, 11, 1, REVISION]]);
});

test('delete and duplicate confirmations', function (): void {
    $delete = (string) get('/graph-definitions/cdefs/actions/delete?ids[]=4')->getContent();
    expect($delete)->not->toContain('title_format')
        ->toContain('Continue');
    $used = (string) get('/graph-definitions/cdefs/actions/delete?ids[]=3&ids[]=4')->getContent();
    expect($used)->toContain('cannot be deleted')
        ->not->toContain('<button type="submit">Continue')
        ->and(get('/graph-definitions/cdefs/actions/delete?ids[]=9')->getStatusCode())->toBe(404)
        ->and(get('/graph-definitions/cdefs/actions/delete?ids[]=x')->getStatusCode())->toBe(400)
        ->and(get('/graph-definitions/cdefs/actions/delete?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getStatusCode())->toBe(400);

    $selection = ['selection' => '[3,4]', 'revisions' => json_encode(['3' => REVISION, '4' => REVISION]), '_token' => 'csrf-token'];
    expect(post('/graph-definitions/cdefs/actions/delete?ids[]=3&ids[]=4', ['cdef_action' => $selection])->getStatusCode())->toBe(422);
    $one = ['selection' => '[4]', 'revisions' => json_encode(['4' => REVISION]), '_token' => 'csrf-token'];
    expect(post('/graph-definitions/cdefs/actions/delete?ids[]=4', ['cdef_action' => ['selection' => '[3]'] + $one])->getStatusCode())->toBe(422)
        ->and(post('/graph-definitions/cdefs/actions/delete?ids[]=4', ['cdef_action' => ['revisions' => json_encode(['4' => 'stale'])] + $one])->getStatusCode())->toBe(409)
        ->and(post('/graph-definitions/cdefs/actions/delete?ids[]=4', ['cdef_action' => ['revisions' => '{"4":7}'] + $one])->getStatusCode())->toBe(409)
        ->and($this->writes)->toBe([]);
    $deleted = post('/graph-definitions/cdefs/actions/delete?ids[]=4', ['cdef_action' => $one]);
    expect($deleted->headers->get('Location'))->toBe('/graph-definitions/cdefs?deleted=1')
        ->and($this->writes[0])->toBe(['delete', [42, [4], [4 => REVISION]]]);

    expect((string) get('/graph-definitions/cdefs/actions/duplicate?ids[]=3')->getContent())->toContain('value="&lt;cdef_title&gt; (1)"');
    $duplicated = post('/graph-definitions/cdefs/actions/duplicate?ids[]=3', ['cdef_action' => ['selection' => '[3]', 'revisions' => json_encode(['3' => REVISION]), 'title_format' => '<cdef_title> copy', '_token' => 'csrf-token']]);
    expect($duplicated->headers->get('Location'))->toBe('/graph-definitions/cdefs?duplicated=1')
        ->and($this->writes[1])->toBe(['duplicate', [42, [3], [3 => REVISION], '<cdef_title> copy']]);
});

test('legacy entry navigates and never writes', function (): void {
    $legacy = '/graph-definitions/cdefs/legacy';
    expect(post($legacy, ['action' => 'actions', 'drp_action' => '1', 'selected_items' => 'a:1:{i:0;s:1:"4";}'])->getStatusCode())->toBe(409);
    foreach ([
        '?action=edit&id=3' => '/graph-definitions/cdefs/3/edit',
        '?action=edit' => '/graph-definitions/cdefs/new',
        '?action=item_edit&cdef_id=3&id=11&header=false' => '/graph-definitions/cdefs/3/items/11',
        '?action=item_edit&cdef_id=3&type_select=5' => '/graph-definitions/cdefs/3/items/0?type=5',
        '?action=item_remove_confirm&id=3&cdef_id=12' => '/graph-definitions/cdefs/3/items/12/delete',
        '?clear=1&header=false' => '/graph-definitions/cdefs?clear=1',
        '' => '/graph-definitions/cdefs',
    ] as $query => $location) {
        expect(get($legacy . $query)->headers->get('Location'))->toBe($location, $query);
    }
    expect((string) get($legacy . '?filter=bits&rows=-1')->headers->get('Location'))->toContain('filter=bits')
        ->and(get($legacy . '?action=item_remove&id=3&cdef_id=12')->getStatusCode())->toBe(405);
    foreach (['action=edit&id=x', 'action=item_edit&id=1', 'action[]=edit', 'action=other', 'clear=2', 'sort_column=id'] as $query) {
        expect(get($legacy . '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->writes)->toBe([]);
});

test('french requests translate labels but not stored text', function (): void {
    $this->locale = 'fr';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    foreach (['/graph-definitions/cdefs/3/edit', '/graph-definitions/cdefs/3/items/10/delete'] as $path) {
        $html = (string) $this->kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']))->getContent();
        expect($html)->toInclude('<html lang="fr">', $path)
            ->toInclude('Source de données de l’élément de graphique courant', $path)
            ->toInclude('Bits &lt;b&gt;', $path);
    }
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
