<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphingLegacyLinks;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Where the old graphing script URLs lead, and what they refuse.

const AGGREGATES = '/management/aggregate-graphs/legacy';
const DATA_SOURCES = '/management/data-sources/legacy';
const DATA_TEMPLATES = '/templates/data-sources/legacy';
const GRAPHS = '/management/graphs/legacy';
const GRAPH_ITEMS = '/management/graphs/items/legacy';
const NEW_GRAPHS = '/graphing/create/legacy';
const TEMPLATE_ITEMS = '/templates/graphs/items/legacy';

beforeEach(function (): void {
    $this->refused = false;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $actor = new Actor(42, 'operator');

    $console = new class ($actor) implements AuthenticatedSession, ConsoleAccess {
        public function __construct(private readonly Actor $actor) {}

        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $container->set(ConsoleAccess::class, $console);

    $realms = $this->createStub(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturn(true);
    $container->set(RealmAccessChecker::class, $realms);

    foreach ([
        AggregateTemplateEditorAccess::class => AggregateTemplateAccessDenied::class,
        DataSourceEditorAccess::class => DataSourceAccessDenied::class,
        DataTemplateAccess::class => DataTemplateAccessDenied::class,
        GraphTemplateAccess::class => GraphTemplateAccessDenied::class,
    ] as $port => $denial) {
        $access = $this->createStub($port);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->refused ? throw new $denial(false) : $actor);
        $container->set($port, $access);
    }
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

dataset('scripts', function (): iterable {
    foreach ([AGGREGATES, DATA_SOURCES, DATA_TEMPLATES, GRAPHS, GRAPH_ITEMS, NEW_GRAPHS, TEMPLATE_ITEMS] as $script) {
        yield $script => [$script];
    }
});

test('an old url is refused to a user the page refuses', function (string $script): void {
    $this->refused = true;

    $response = get($script);

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getContent())->toBe('Access denied.')
        ->and($response->headers->get('Location'))->toBeNull();
})->with('scripts');

dataset('followed links', function (): iterable {
    yield 'aggregate debug' => [AGGREGATES . '?action=edit&id=42&tab=nowhere&debug=1', '/graphing/aggregates/42/edit?debug=1'];
    yield 'data source item' => [DATA_SOURCES . '?action=ds_edit&id=21&view_rrd=31&info=1', '/graphing/data-sources/21/edit?view_rrd=31&info=1'];
    yield 'data sources cleared' => [DATA_SOURCES . '?clear=1&host_id=12', '/graphing/data-sources'];
    yield 'graph list' => [
        GRAPHS . '?template_id=cg_4&host_id=12&source=1&orphans=on&rfilter=eth&rows=50',
        '/graphing/graphs?host_id=12&template_id=cg_4&source=1&orphans=1&rfilter=eth&rows=50',
    ];
    yield 'graph list cleared' => [GRAPHS . '?action=list&clear=1&host_id=12', '/graphing/graphs'];
    yield 'graph lock' => [GRAPHS . '?action=lock&id=101&debug=1', '/graphing/graphs/101/edit?locked=1&debug=1'];
    yield 'new graph' => [GRAPHS . '?action=graph_edit&host_id=12', '/graphing/graphs/new?host_id=12'];
    yield 'graph item' => [GRAPHS . '?action=item_edit&id=101&graph_template_item_id=77', '/graphing/graphs/101/items/77/edit'];
    yield 'new graph item' => [GRAPHS . '?action=item_edit&id=101', '/graphing/graphs/101/items/new'];
    yield 'item link without an action' => [GRAPH_ITEMS . '?local_graph_id=101&host_id=12', '/graphing/graphs/101/items/new?host_id=12'];
    yield 'item data sources' => [GRAPH_ITEMS . '?action=ajax_graph_items&host_id=12', '/graphing/graphs/items/data-sources?host_id=12'];
    yield 'template editor' => [TEMPLATE_ITEMS . '?action=item&id=3', '/templates/graphs/3/edit'];
    yield 'template item filter' => [TEMPLATE_ITEMS . '?graph_template_id=3&data_template_id=4', '/templates/graphs/3/items/new?data_template_id=4'];
    yield 'template data sources' => [
        TEMPLATE_ITEMS . '?action=ajax_data_sources&data_template_id=4&task_item_id=6',
        '/templates/graphs/items/data-sources?data_template_id=4&task_item_id=6',
    ];
    yield 'new graphs with a device' => [NEW_GRAPHS . '?host_id=12&graph_type=abc&rows=50', '/graphing/create?host_id=12&rows=50'];
});

test('an old link leads to the new page', function (string $link, string $location): void {
    $response = get($link);

    expect($response->getStatusCode())->toBe(302, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe($location);
})->with('followed links');

dataset('refused links', function (): iterable {
    yield 'data source action' => [DATA_SOURCES . '?action=actions', 405];
    yield 'graph action' => [GRAPHS . '?action=actions', 405];
    yield 'graph item of no graph' => [GRAPHS . '?action=item_edit', 400];
    yield 'item action' => [GRAPH_ITEMS . '?action=item_remove', 405];
    yield 'item of no graph' => [GRAPH_ITEMS . '?action=item_edit', 400];
    yield 'template editor of no template' => [TEMPLATE_ITEMS . '?action=item', 400];
    yield 'template data sources as a list' => [TEMPLATE_ITEMS . '?action=ajax_data_sources&task_item_id[]=6', 400];
    yield 'new graphs action' => [NEW_GRAPHS . '?action=save', 405];
});

test('a link the page no longer takes is refused', function (string $link, int $status): void {
    $response = get($link);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->headers->get('Location'))->toBeNull();
})->with('refused links');

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}
