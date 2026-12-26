<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateItemEditorRoutes;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateInputCatalog;
use Kadupul\Graphing\Application\Port\GraphTemplateItemEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->conflict = false;
    $this->accessFailure = null;
    $this->catalogFailure = null;
    $this->sessionReads = PHP_INT_MAX;
    $this->filters = [];
    $this->saves = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');

    $console = new class (fn(): ?Actor => $this->sessionReads-- > 0 ? $this->actor : null) implements AuthenticatedSession, ConsoleAccess {
        /** @param \Closure(): ?Actor $actor */
        public function __construct(private readonly \Closure $actor) {}

        public function consoleActor(): ?Actor
        {
            return ($this->actor)();
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $container->set(ConsoleAccess::class, $console);

    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [8, 10], true));
    $container->set(RealmAccessChecker::class, $realms);

    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->accessFailure !== null => throw $this->accessFailure,
        $this->actor === null => throw new GraphTemplateAccessDenied(true),
        $this->denied => throw new GraphTemplateAccessDenied(false),
        default => $this->actor,
    });
    $container->set(GraphTemplateAccess::class, $access);

    $gateway = $this->createMock(GraphTemplateItemEditorGateway::class);
    $gateway->method('findItem')->willReturnCallback(function (int $actorId, int $templateId, int $itemId, ?int $filter): array {
        $this->filters[] = $filter;
        if ($templateId === 999) {
            throw new GraphTemplateNotFound('Graph Template not found.');
        }
        if ($itemId === 999) {
            throw new GraphTemplateNotFound('Graph Template item not found.');
        }

        return [
            'template' => ['id' => $templateId, 'name' => 'Traffic <b>'],
            'item' => $itemId === 0 ? null : [
                'id' => $itemId,
                'graph_type_id' => 20,
                'task_item_id' => 6,
                'color_id' => 2,
                'alpha' => 'CC',
                'consolidation_function_id' => 1,
                'cdef_id' => 0,
                'vdef_id' => 0,
                'shift' => false,
                'value' => '',
                'gprint_id' => 2,
                'textalign' => '',
                'text_format' => 'Inbound <i>',
                'hard_return' => true,
                'line_width' => '2.50',
                'dashes' => '5,3',
                'dash_offset' => '1',
            ],
            'data_template_id' => $filter ?? 4,
            'default_task_item_id' => 6,
            'items_revision' => REVISION,
            'choices' => [
                'data_templates' => ['0' => 'Any', '4' => 'Interface - Traffic'],
                'data_sources' => ['0' => 'None', '6' => 'Interface - Traffic - (traffic_in)'],
                'colors' => ['0' => 'None', '2' => 'Green (00FF00)'],
                'alphas' => ['FF' => '100%', 'CC' => '80%'],
                'graph_types' => ['1' => 'COMMENT', '4' => 'LINE1', '5' => 'LINE2', '6' => 'LINE3', '7' => 'AREA', '10' => 'LEGEND', '20' => 'LINE:STACK', '30' => 'TICK'],
                'consolidation_functions' => ['1' => 'AVERAGE', '2' => 'MIN', '3' => 'MAX', '4' => 'LAST'],
                'cdefs' => ['0' => 'None'],
                'vdefs' => ['0' => 'None'],
                'gprints' => ['2' => 'Normal'],
                'textaligns' => ['' => 'None', 'left' => 'Left'],
            ],
        ];
    });
    $gateway->method('saveItem')->willReturnCallback(function (int $actorId, int $templateId, int $itemId, GraphTemplateItemEdit $edit, string $revision): int {
        if ($this->conflict) {
            throw new GraphTemplateConflict();
        }
        $this->saves[] = [$templateId, $itemId, $edit, $revision];

        return $itemId > 0 ? $itemId : 55;
    });
    $container->set(GraphTemplateItemEditorGateway::class, $gateway);

    $catalog = $this->createMock(GraphTemplateInputCatalog::class);
    $catalog->method('dataSources')->willReturnCallback(fn(): array => $this->catalogFailure !== null ? throw $this->catalogFailure : [
        ['id' => 6, 'template' => 'Interface <Traffic>', 'source' => 'traffic_in'],
    ]);
    $container->set(GraphTemplateInputCatalog::class, $catalog);
});

test('domain validation matches fixed widths and rendering rules', function (): void {
    $line1 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '4', 'task_item_id' => '6', 'line_width' => '9']);
    expect($line1->lineWidth)->toBe('1.00');

    $line2 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '5', 'task_item_id' => '6']);
    expect($line2->lineWidth)->toBe('2.00');

    $line3 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '6', 'task_item_id' => '6']);
    expect($line3->lineWidth)->toBe('3.00');

    $stack = GraphTemplateItemEdit::fromArray(['graph_type_id' => '20', 'task_item_id' => '6', 'line_width' => '2,50']);
    expect($stack->lineWidth)->toBe('2.50');

    $unshifted = GraphTemplateItemEdit::fromArray(['graph_type_id' => '7', 'value' => '|query_ifSpeed|', 'shift' => false]);
    expect($unshifted->value)->toBe('|query_ifSpeed|');

    foreach ([
        ['graph_type_id' => '4', 'alpha' => 'GG'],
        ['graph_type_id' => '4', 'dashes' => '5,,3'],
        ['graph_type_id' => '4', 'dash_offset' => '-1'],
        ['graph_type_id' => '20', 'line_width' => '0'],
        ['graph_type_id' => '7', 'shift' => true, 'value' => '|query_ifSpeed|'],
        ['graph_type_id' => '30', 'value' => 'NaN'],
    ] as $invalid) {
        expect(fn() => GraphTemplateItemEdit::fromArray($invalid))->toThrow(GraphTemplateRejected::class, message: 'Expected GraphTemplateRejected for ' . json_encode($invalid));
    }
});

test('create edit save data sources and legacy forwarding', function (): void {
    $this->actor = null;
    expect(get('/templates/graphs/3/items/new')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    expect(get('/templates/graphs/3/items/new')->getStatusCode())->toBe(403);
    $this->denied = false;

    expect(get('/templates/graphs/999/items/new')->getStatusCode())->toBe(404)
        ->and(get('/templates/graphs/3/items/999/edit')->getStatusCode())->toBe(404)
        ->and(get('/templates/graphs/3/items/new?data_template_id[]=1')->getStatusCode())->toBe(400);

    $editPage = get('/templates/graphs/3/items/11/edit');
    expect($editPage->getStatusCode())->toBe(200);
    $html = (string) $editPage->getContent();
    expect($html)->toContain('Traffic &lt;b&gt;')
        ->toContain('Inbound &lt;i&gt;')
        ->not->toContain('Traffic <b>')
        ->toContain('include/js/graph-item-editor.js');

    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
    $token = (string) $xpath->query('//input[@name="graph_template_item_edit[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    expect($token)->not->toBe('');

    $postData = [
        'graph_template_item_edit' => [
            'data_template_id' => '4',
            'graph_type_id' => '20',
            'task_item_id' => '6',
            'color_id' => '2',
            'alpha' => 'CC',
            'consolidation_function_id' => '1',
            'cdef_id' => '0',
            'vdef_id' => '0',
            'value' => '',
            'gprint_id' => '2',
            'textalign' => '',
            'text_format' => 'Updated item',
            'hard_return' => '1',
            'line_width' => '2.50',
            'dashes' => '5,3',
            'dash_offset' => '1',
            'revision' => REVISION,
            '_token' => $token,
        ],
    ];
    $saved = post('/templates/graphs/3/items/11/edit', $postData);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/templates/graphs/3/edit?item=saved')
        ->and($this->saves)->toHaveCount(1)
        ->and($this->saves[0][2]->textFormat)->toBe('Updated item');

    $this->conflict = true;
    $stale = post('/templates/graphs/3/items/11/edit', $postData);
    expect($stale->getStatusCode())->toBe(409);
    $this->conflict = false;

    $options = get('/templates/graphs/items/data-sources?data_template_id=4&task_item_id=6&_task_item_id=0');
    expect($options->getStatusCode())->toBe(200)
        ->and((string) $options->getContent())->toContain('Interface &lt;Traffic&gt; -  (traffic_in)')
        ->and(get('/templates/graphs/items/data-sources?data_template_id[]=4')->getStatusCode())->toBe(400);

    // Legacy forwarding endpoint checks.
    expect(post('/templates/graphs/items/legacy', ['action' => 'save'])->getStatusCode())->toBe(409);
    foreach (['item_remove', 'item_movedown', 'item_moveup'] as $action) {
        $refused = post('/templates/graphs/items/legacy', ['action' => $action, 'id' => '11', 'graph_template_id' => '3']);
        expect($refused->getStatusCode())->toBe(409, $action)
            ->and((string) $refused->getContent())->toInclude('This Graph Template form has expired.', $action)
            ->and($refused->headers->hasCacheControlDirective('no-store'))->toBeTrue($action);
        $get = get('/templates/graphs/items/legacy?action=' . $action . '&id=11&graph_template_id=3');
        expect([$get->getStatusCode(), $get->headers->get('Allow')])->toBe([405, 'GET, HEAD'], $action);
    }
    expect($this->saves)->toHaveCount(1)
        ->and(get('/templates/graphs/items/legacy?action=item_edit')->getStatusCode())->toBe(400);
    $redirectNew = get('/templates/graphs/items/legacy?action=item_edit&graph_template_id=3');
    expect($redirectNew->getStatusCode())->toBe(302)
        ->and($redirectNew->headers->get('Location'))->toBe('/templates/graphs/3/items/new');
    $redirectEdit = get('/templates/graphs/items/legacy?action=item_edit&graph_template_id=3&id=11');
    expect($redirectEdit->getStatusCode())->toBe(302)
        ->and($redirectEdit->headers->get('Location'))->toBe('/templates/graphs/3/items/11/edit');
});

dataset('item editors', function (): iterable {
    yield 'create' => ['/templates/graphs/3/items/new'];
    yield 'edit' => ['/templates/graphs/3/items/11/edit'];
});

test('a change with a missing or wrong token is refused', function (string $path): void {
    $fields = [
        'data_template_id' => '4',
        'graph_type_id' => '20',
        'task_item_id' => '6',
        'color_id' => '2',
        'alpha' => 'CC',
        'consolidation_function_id' => '1',
        'cdef_id' => '0',
        'vdef_id' => '0',
        'value' => '',
        'gprint_id' => '2',
        'textalign' => '',
        'text_format' => 'Updated item',
        'line_width' => '2.50',
        'dashes' => '5,3',
        'dash_offset' => '1',
        'revision' => REVISION,
    ];
    foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
        expect(post($path, ['graph_template_item_edit' => $fields + $token])->getStatusCode())->toBe(422, $case)
            ->and($this->saves)->toBe([], $case);
    }
    // With its token the same request is a change, so the token alone was refused above.
    expect(post($path, ['graph_template_item_edit' => $fields + ['_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and($this->saves)->toHaveCount(1);
})->with('item editors');

dataset('page refusals', function (): iterable {
    yield 'session ended' => [new GraphTemplateAccessDenied(true), PHP_INT_MAX, 401];
    yield 'not permitted' => [new GraphTemplateAccessDenied(false), PHP_INT_MAX, 403];
    yield 'permission check unavailable' => [new \RuntimeException('private database detail'), PHP_INT_MAX, 503];
    // The route's realm check saw the session; the page no longer does.
    yield 'session gone after the route check' => [null, 1, 401];
});

test('the pages own permission check stops every page', function (?\Throwable $refusal, int $sessionReads, int $status): void {
    $this->accessFailure = $refusal;

    foreach (['/templates/graphs/3/items/11/edit', '/templates/graphs/items/data-sources'] as $path) {
        $this->sessionReads = $sessionReads;
        $response = get($path);
        expect($response->getStatusCode())->toBe($status, $path)
            ->and((string) $response->getContent())->not->toInclude('private database detail', $path)
            ->and((string) $response->getContent())->not->toInclude('traffic_in', $path);
    }
    expect($this->filters)->toBe([]);
})->with('page refusals');

dataset('refused requests', function (): iterable {
    $invalid = 'Invalid Graph Template item request.';
    yield 'template beyond the column' => ['/templates/graphs/16777216/items/new', 404, 'Graph Template not found.'];
    yield 'item beyond the column' => ['/templates/graphs/3/items/4294967296/edit', 404, 'Graph Template item not found.'];
    yield 'filter beyond the column' => ['/templates/graphs/3/items/new?data_template_id=16777216', 400, $invalid];
    yield 'data sources of a Data Template beyond the column' => ['/templates/graphs/items/data-sources?data_template_id=16777216', 400, $invalid];
    yield 'data source beyond the column' => ['/templates/graphs/items/data-sources?task_item_id=4294967296', 400, $invalid];
});

test('a request beyond what the columns hold is refused', function (string $path, int $status, string $message): void {
    $response = get($path);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message)
        ->and($this->filters)->toBe([]);
})->with('refused requests');

test('the editor offers the data sources of the chosen data template', function (): void {
    expect(get('/templates/graphs/3/items/new?data_template_id=4')->getStatusCode())->toBe(200)
        ->and($this->filters)->toBe([4]);
});

test('data sources that cannot be read are not listed', function (): void {
    $this->catalogFailure = new \RuntimeException('private database detail');

    $response = get('/templates/graphs/items/data-sources?data_template_id=4');

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('Unable to load the Graph Template. Reload before retrying.');
});

test('an item is not saved without the revision it was drawn from', function (): void {
    $response = post('/templates/graphs/3/items/11/edit', ['graph_template_item_edit' => [
        'data_template_id' => '4',
        'graph_type_id' => '20',
        'task_item_id' => '6',
        'color_id' => '2',
        'alpha' => 'CC',
        'consolidation_function_id' => '1',
        'cdef_id' => '0',
        'vdef_id' => '0',
        'gprint_id' => '2',
        'line_width' => '2.50',
        'revision' => 'old',
        '_token' => 'csrf-token',
    ]]);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Invalid Graph Template item request.')
        ->and($this->saves)->toBe([]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
}
