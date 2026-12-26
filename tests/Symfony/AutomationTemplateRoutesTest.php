<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AutomationTemplateRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\AutomationTemplatePreferences;
use Kadupul\Automation\Application\Port\AutomationTemplateStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\AutomationTemplate;
use Kadupul\Automation\Domain\AutomationTemplateFilters;
use Kadupul\Automation\Domain\AutomationTemplatePage;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ORDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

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
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new AutomationTemplateAccessDenied(false) : $this->actor);
    $container->set(AutomationTemplateAccess::class, $access);
    $templates = [
        3 => new AutomationTemplate(3, 7, 'Linux <b>', 1, '&lt;b&gt;Linux', 'core-*', '', 1, REVISION),
        4 => new AutomationTemplate(4, 8, 'Switch', 3, 'Cisco', '', '1.3.6.1.4.1.9', 2, REVISION),
        5 => new AutomationTemplate(5, 99, null, 2, '', '', '', 3, REVISION),
    ];
    $this->store = $this->createMock(AutomationTemplateStore::class);
    $this->store->method('defaultRows')->willReturn(25);
    $this->store->method('defaultAvailability')->willReturn(2);
    $this->store->method('list')->willReturnCallback(function (AutomationTemplateFilters $filters) use ($templates): AutomationTemplatePage {
        $this->listed[] = $filters;
        return new AutomationTemplatePage(array_values($templates), 60, $filters, ORDER, 3, 9);
    });
    $this->store->method('find')->willReturnCallback(fn(int $id): ?AutomationTemplate => $templates[$id] ?? null);
    $this->store->method('findMany')->willReturnCallback(fn(array $ids): array => array_intersect_key($templates, array_flip($ids)));
    // Two device templates share a name; both must stay selectable.
    $this->store->method('deviceTemplates')->willReturn([7 => 'Linux <b>', 8 => 'Switch', 10 => 'Switch']);
    foreach (['save', 'move', 'delete'] as $method) {
        $this->store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): int {
            if (str_contains(json_encode($arguments, JSON_THROW_ON_ERROR), '"stale"')) {
                throw new \InvalidArgumentException('The automation template changed since you opened this form. Reload before saving.');
            }
            $this->writes[] = [$method, $arguments];
            return 3;
        });
    }
    $container->set(AutomationTemplateStore::class, $this->store);
    $this->preferences = $this->createMock(AutomationTemplatePreferences::class);
    $this->preferences->method('save')->willReturnCallback(function (array $filters): void {
        $this->saved[] = $filters;
    });
    $container->set(AutomationTemplatePreferences::class, $this->preferences);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1] + ($this->locale === null ? [] : ['forced_locale' => $this->locale]));
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = ['/automation/templates', '/automation/templates/new', '/automation/templates/3/edit',
        '/automation/templates/delete?ids[]=4', '/automation/templates/legacy'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
        }
        expect(post('/automation/templates/3/move/down', ['automation_template_order_3' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe($status)
            ->and(post('/automation/templates/3/edit', ['automation_template' => ['host_template' => '7', '_token' => 'csrf-token']])->getStatusCode())->toBe($status)
            ->and(post('/automation/templates/legacy', ['action' => 'actions'])->getStatusCode())->toBe($status);
    }
    expect($this->listed)->toBe([])
        ->and($this->writes)->toBe([]);
});

test('list shows match order escapes stored text and remembers filters', function (): void {
    $response = get('/automation/templates?filter=linux&rows=10');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    expect($html)->toContain('Linux &lt;b&gt;')
        ->not->toContain('Linux <b>');
    // The stored description is shown as stored, like the legacy list.
    expect($html)->toContain('<td>&amp;lt;b&amp;gt;Linux</td>')
        ->toContain('Ping and SNMP Uptime')
        ->toContain('Unknown Template')
        ->toContain('class="cactiTable"')
        ->toContain('<option value="10" selected>')
        ->toContain('name="automation_template_order_4[revision]" value="' . ORDER . '"');
    // The first template overall cannot move up; the last one is on another page.
    expect($html)->not->toContain('/automation/templates/3/move/up')
        ->toContain('/automation/templates/4/move/up')
        ->toContain('/automation/templates/5/move/down')
        ->toContain('form="automation-template-move-5"')
        ->and([$this->listed[0]->filter, $this->listed[0]->rows, $this->listed[0]->page])->toBe(['linux', 10, 1])
        ->and($this->saved[0])->toBe(['filter' => 'linux', 'rows' => '10', 'page' => '1']);
    foreach (['rows=0', 'page=0', 'filter[]=x', 'deleted=2', 'sort_column=sequence', 'unknown=1', 'filter=' . str_repeat('x', 201)] as $query) {
        expect(get('/automation/templates?' . $query)->getStatusCode())->toBe(400, $query);
    }
});

test('plain visit restores saved filters and clear resets them', function (): void {
    $this->preferences->expects($this->once())->method('load')->willReturn(['filter' => 'saved']);
    get('/automation/templates');
    expect($this->listed[0]->filter)->toBe('saved')
        ->and($this->saved)->toBe([]);
    get('/automation/templates?clear=1');
    expect($this->listed[1]->filter)->toBe('')
        ->and($this->saved[0]['filter'])->toBe('');
});

test('editor saves with csrf and revision and keeps duplicate names distinct', function (): void {
    $page = (string) get('/automation/templates/3/edit')->getContent();
    expect($page)->toContain('Automation Templates [edit: Linux &lt;b&gt;]')
        ->toContain('<option value="7" selected="selected">Linux &lt;b&gt;</option>')
        ->toContain('<option value="8">Switch</option>')
        ->toContain('<option value="10">Switch</option>')
        ->toContain('<option value="1" selected="selected">Ping and SNMP Uptime</option>')
        ->toContain('value="&amp;lt;b&amp;gt;Linux"')
        ->toContain('name="automation_template[revision]" value="' . REVISION . '"')
        ->and(get('/automation/templates/9/edit')->getStatusCode())->toBe(404);
    expect(get('/automation/templates/0/edit')->getStatusCode())->toBe(404);

    $orphan = (string) get('/automation/templates/5/edit')->getContent();
    expect($orphan)->toContain('Automation Templates for [Deleted Template]')
        ->not->toContain('selected="selected">Linux');

    $fields = ['host_template' => '10', 'availability_method' => '3', 'sysDescr' => '&lt;b&gt;Linux', 'sysName' => 'edge', 'sysOid' => '', 'revision' => REVISION, '_token' => 'csrf-token'];
    foreach ([
        'missing token' => ['automation_template' => array_diff_key($fields, ['_token' => true])],
        'extra field' => ['automation_template' => $fields + ['sequence' => '1']],
        'unknown device template' => ['automation_template' => ['host_template' => '99'] + $fields],
        'no device template' => ['automation_template' => ['host_template' => ''] + $fields],
        'array device template' => ['automation_template' => ['host_template' => ['7']] + $fields],
        'unknown availability' => ['automation_template' => ['availability_method' => '7'] + $fields],
        'array match' => ['automation_template' => ['sysName' => ['x']] + $fields],
    ] as $case => $body) {
        expect(post('/automation/templates/3/edit', $body)->getStatusCode())->toBe(422, $case);
    }
    expect(post('/automation/templates/3/edit', ['automation_template' => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([])
        ->and(post('/automation/templates/3/edit', ['automation_template' => ['revision' => 'stale'] + $fields])->getStatusCode())->toBe(409);
    $response = post('/automation/templates/3/edit', ['automation_template' => $fields]);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/automation/templates?saved=1')
        ->and($this->writes[0])->toBe(['save', [42, 3, 10, 3, '&lt;b&gt;Linux', 'edge', '', REVISION]]);

    $new = (string) get('/automation/templates/new')->getContent();
    expect($new)->toContain('Automation Templates [new]')
        ->toContain('<option value="2" selected="selected">SNMP Uptime</option>');
    $created = post('/automation/templates/new', ['automation_template' => ['revision' => ''] + $fields]);
    expect($created->getStatusCode())->toBe(303)
        ->and($this->writes[1])->toBe(['save', [42, null, 10, 3, '&lt;b&gt;Linux', 'edge', '', null]]);
});

test('move needs a post with the list order', function (): void {
    expect(get('/automation/templates/4/move/up')->getStatusCode())->toBe(405)
        ->and(post('/automation/templates/4/move/up', ['automation_template_order_4' => ['revision' => ORDER]])->getStatusCode())->toBe(422)
        ->and(post('/automation/templates/4/move/up', ['automation_template_order_3' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and(post('/automation/templates/4/move/up', ['automation_template_order_4' => ['revision' => 'stale', '_token' => 'csrf-token']])->getStatusCode())->toBe(409);
    $moved = post('/automation/templates/4/move/up', ['automation_template_order_4' => ['revision' => ORDER, '_token' => 'csrf-token']]);
    expect($moved->getStatusCode())->toBe(303)
        ->and($moved->headers->get('Location'))->toBe('/automation/templates')
        ->and($this->writes[0])->toBe(['move', [42, 4, -1, ORDER]]);
    post('/automation/templates/3/move/down', ['automation_template_order_3' => ['revision' => ORDER, '_token' => 'csrf-token']]);
    expect($this->writes[1])->toBe(['move', [42, 3, 1, ORDER]])
        ->and(post('/automation/templates/3/move/left', ['automation_template_order_3' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(404);
});

test('delete confirmation lists the selection and checks revisions', function (): void {
    $confirmation = (string) get('/automation/templates/delete?ids[]=4&ids[]=3')->getContent();
    expect($confirmation)->toContain('Click Continue to delete the following Automation Templates.')
        ->toContain('<li>Switch (Cisco)</li>')
        ->and(get('/automation/templates/delete?ids[]=9')->getStatusCode())->toBe(404)
        ->and(get('/automation/templates/delete')->getStatusCode())->toBe(400)
        ->and(get('/automation/templates/delete?ids[]=x')->getStatusCode())->toBe(400)
        ->and(get('/automation/templates/delete?ids=3')->getStatusCode())->toBe(400)
        ->and(get('/automation/templates/delete?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getStatusCode())->toBe(400);

    $one = ['selection' => '[4]', 'revisions' => json_encode(['4' => REVISION]), '_token' => 'csrf-token'];
    expect(post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => array_diff_key($one, ['_token' => true])])->getStatusCode())->toBe(422)
        ->and(post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => ['selection' => '[3]'] + $one])->getStatusCode())->toBe(422)
        ->and(post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => ['selection' => '{'] + $one])->getStatusCode())->toBe(422);
    // A confirmation that lost a hidden field, or carries a revision that is not text.
    foreach ([array_diff_key($one, ['selection' => true]), array_diff_key($one, ['revisions' => true]), ['revisions' => '{"4":7}'] + $one] as $fields) {
        $refused = post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => $fields]);
        expect($refused->getStatusCode())->toBe(422, json_encode($fields, JSON_THROW_ON_ERROR))
            ->and((string) $refused->getContent())->toContain('Invalid automation template selection.');
    }
    expect($this->writes)->toBe([])
        ->and(post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => ['revisions' => json_encode(['4' => 'stale'])] + $one])->getStatusCode())->toBe(409);
    $deleted = post('/automation/templates/delete?ids[]=4', ['automation_template_delete' => $one]);
    expect($deleted->headers->get('Location'))->toBe('/automation/templates?deleted=1')
        ->and($this->writes[0])->toBe(['delete', [42, [4], [4 => REVISION]]]);
});

test('legacy entry navigates and never writes', function (): void {
    $legacy = '/automation/templates/legacy';
    expect(post($legacy, ['action' => 'actions', 'drp_action' => '1', 'selected_items' => 'a:1:{i:0;s:1:"4";}'])->getStatusCode())->toBe(409)
        ->and(post($legacy, ['action' => 'ajax_dnd', 'template_ids' => ['line4', 'line3']])->getStatusCode())->toBe(409);
    foreach ([
        '?action=edit&id=3' => '/automation/templates/3/edit',
        '?action=edit' => '/automation/templates/new',
        '?action=edit&id=0&header=false' => '/automation/templates/new',
        '?header=false&id=3' => '/automation/templates',
        '?clear=1&header=false' => '/automation/templates?clear=1',
        '' => '/automation/templates',
    ] as $query => $location) {
        expect(get($legacy . $query)->headers->get('Location'))->toBe($location, $query);
    }
    expect((string) get($legacy . '?filter=linux&rows=-1&has_graphs=false')->headers->get('Location') ?? '')->toContain('filter=linux');
    foreach (['save', 'actions', 'remove', 'moveup', 'movedown', 'ajax_dnd'] as $action) {
        expect(get($legacy . '?action=' . $action . '&id=3')->getStatusCode())->toBe(405, $action);
    }
    foreach (['action=edit&id=x', 'action[]=edit', 'action=other', 'clear=2', 'rows=0'] as $query) {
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
    foreach (['/automation/templates', '/automation/templates/3/edit'] as $path) {
        $html = (string) $this->kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']))->getContent();
        expect($html)->toInclude('<html lang="fr">', $path)
            ->toInclude('Ping et uptime SNMP', $path)
            ->toInclude('Linux &lt;b&gt;', $path);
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
