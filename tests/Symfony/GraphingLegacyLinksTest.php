<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Where the old graphing script URLs lead, and what they refuse. */
final class GraphingLegacyLinksTest extends TestCase
{
    private const string AGGREGATES = '/management/aggregate-graphs/legacy';
    private const string DATA_SOURCES = '/management/data-sources/legacy';
    private const string DATA_TEMPLATES = '/templates/data-sources/legacy';
    private const string GRAPHS = '/management/graphs/legacy';
    private const string GRAPH_ITEMS = '/management/graphs/items/legacy';
    private const string NEW_GRAPHS = '/graphing/create/legacy';
    private const string TEMPLATE_ITEMS = '/templates/graphs/items/legacy';

    private Kernel $kernel;
    private bool $refused = false;

    protected function setUp(): void
    {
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        foreach ([self::AGGREGATES, self::DATA_SOURCES, self::DATA_TEMPLATES, self::GRAPHS, self::GRAPH_ITEMS, self::NEW_GRAPHS, self::TEMPLATE_ITEMS] as $script) {
            yield $script => [$script];
        }
    }

    #[DataProvider('scripts')]
    public function testAnOldUrlIsRefusedToAUserThePageRefuses(string $script): void
    {
        $this->refused = true;

        $response = $this->get($script);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Access denied.', $response->getContent());
        self::assertNull($response->headers->get('Location'));
    }

    /** @return iterable<string, array{string, string}> the old link and where it goes now */
    public static function followedLinks(): iterable
    {
        yield 'aggregate debug' => [self::AGGREGATES . '?action=edit&id=42&tab=nowhere&debug=1', '/graphing/aggregates/42/edit?debug=1'];
        yield 'data source item' => [self::DATA_SOURCES . '?action=ds_edit&id=21&view_rrd=31&info=1', '/graphing/data-sources/21/edit?view_rrd=31&info=1'];
        yield 'data sources cleared' => [self::DATA_SOURCES . '?clear=1&host_id=12', '/graphing/data-sources'];
        yield 'graph list' => [
            self::GRAPHS . '?template_id=cg_4&host_id=12&source=1&orphans=on&rfilter=eth&rows=50',
            '/graphing/graphs?host_id=12&template_id=cg_4&source=1&orphans=1&rfilter=eth&rows=50',
        ];
        yield 'graph list cleared' => [self::GRAPHS . '?action=list&clear=1&host_id=12', '/graphing/graphs'];
        yield 'graph lock' => [self::GRAPHS . '?action=lock&id=101&debug=1', '/graphing/graphs/101/edit?locked=1&debug=1'];
        yield 'new graph' => [self::GRAPHS . '?action=graph_edit&host_id=12', '/graphing/graphs/new?host_id=12'];
        yield 'graph item' => [self::GRAPHS . '?action=item_edit&id=101&graph_template_item_id=77', '/graphing/graphs/101/items/77/edit'];
        yield 'new graph item' => [self::GRAPHS . '?action=item_edit&id=101', '/graphing/graphs/101/items/new'];
        yield 'item link without an action' => [self::GRAPH_ITEMS . '?local_graph_id=101&host_id=12', '/graphing/graphs/101/items/new?host_id=12'];
        yield 'item data sources' => [self::GRAPH_ITEMS . '?action=ajax_graph_items&host_id=12', '/graphing/graphs/items/data-sources?host_id=12'];
        yield 'template editor' => [self::TEMPLATE_ITEMS . '?action=item&id=3', '/templates/graphs/3/edit'];
        yield 'template item filter' => [self::TEMPLATE_ITEMS . '?graph_template_id=3&data_template_id=4', '/templates/graphs/3/items/new?data_template_id=4'];
        yield 'template data sources' => [
            self::TEMPLATE_ITEMS . '?action=ajax_data_sources&data_template_id=4&task_item_id=6',
            '/templates/graphs/items/data-sources?data_template_id=4&task_item_id=6',
        ];
        yield 'new graphs with a device' => [self::NEW_GRAPHS . '?host_id=12&graph_type=abc&rows=50', '/graphing/create?host_id=12&rows=50'];
    }

    #[DataProvider('followedLinks')]
    public function testAnOldLinkLeadsToTheNewPage(string $link, string $location): void
    {
        $response = $this->get($link);

        self::assertSame(302, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($location, $response->headers->get('Location'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedLinks(): iterable
    {
        yield 'data source action' => [self::DATA_SOURCES . '?action=actions', 405];
        yield 'graph action' => [self::GRAPHS . '?action=actions', 405];
        yield 'graph item of no graph' => [self::GRAPHS . '?action=item_edit', 400];
        yield 'item action' => [self::GRAPH_ITEMS . '?action=item_remove', 405];
        yield 'item of no graph' => [self::GRAPH_ITEMS . '?action=item_edit', 400];
        yield 'template editor of no template' => [self::TEMPLATE_ITEMS . '?action=item', 400];
        yield 'template data sources as a list' => [self::TEMPLATE_ITEMS . '?action=ajax_data_sources&task_item_id[]=6', 400];
        yield 'new graphs action' => [self::NEW_GRAPHS . '?action=save', 405];
    }

    #[DataProvider('refusedLinks')]
    public function testALinkThePageNoLongerTakesIsRefused(string $link, int $status): void
    {
        $response = $this->get($link);

        self::assertSame($status, $response->getStatusCode());
        self::assertNull($response->headers->get('Location'));
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }
}
