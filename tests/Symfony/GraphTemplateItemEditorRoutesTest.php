<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class GraphTemplateItemEditorRoutesTest extends TestCase
{
    private const string REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $conflict = false;
    /** Thrown by the page's own permission check, after the route's realm check has passed. */
    private ?\Throwable $accessFailure = null;
    private ?\Throwable $catalogFailure = null;
    /** How many more times the session answers with its actor. */
    private int $sessionReads = PHP_INT_MAX;
    /** @var list<?int> */
    private array $filters = [];
    /** @var list<array{int, int, GraphTemplateItemEdit, string}> */
    private array $saves = [];

    protected function setUp(): void
    {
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
                'items_revision' => self::REVISION,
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
    }

    public function testDomainValidationMatchesFixedWidthsAndRenderingRules(): void
    {
        $line1 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '4', 'task_item_id' => '6', 'line_width' => '9']);
        self::assertSame('1.00', $line1->lineWidth);

        $line2 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '5', 'task_item_id' => '6']);
        self::assertSame('2.00', $line2->lineWidth);

        $line3 = GraphTemplateItemEdit::fromArray(['graph_type_id' => '6', 'task_item_id' => '6']);
        self::assertSame('3.00', $line3->lineWidth);

        $stack = GraphTemplateItemEdit::fromArray(['graph_type_id' => '20', 'task_item_id' => '6', 'line_width' => '2,50']);
        self::assertSame('2.50', $stack->lineWidth);

        $unshifted = GraphTemplateItemEdit::fromArray(['graph_type_id' => '7', 'value' => '|query_ifSpeed|', 'shift' => false]);
        self::assertSame('|query_ifSpeed|', $unshifted->value);

        foreach ([
            ['graph_type_id' => '4', 'alpha' => 'GG'],
            ['graph_type_id' => '4', 'dashes' => '5,,3'],
            ['graph_type_id' => '4', 'dash_offset' => '-1'],
            ['graph_type_id' => '20', 'line_width' => '0'],
            ['graph_type_id' => '7', 'shift' => true, 'value' => '|query_ifSpeed|'],
            ['graph_type_id' => '30', 'value' => 'NaN'],
        ] as $invalid) {
            try {
                GraphTemplateItemEdit::fromArray($invalid);
                self::fail('Expected GraphTemplateRejected for ' . json_encode($invalid));
            } catch (GraphTemplateRejected) {
            }
        }
    }

    public function testCreateEditSaveDataSourcesAndLegacyForwarding(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->get('/templates/graphs/3/items/new')->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        $this->denied = true;
        self::assertSame(403, $this->get('/templates/graphs/3/items/new')->getStatusCode());
        $this->denied = false;

        self::assertSame(404, $this->get('/templates/graphs/999/items/new')->getStatusCode());
        self::assertSame(404, $this->get('/templates/graphs/3/items/999/edit')->getStatusCode());
        self::assertSame(400, $this->get('/templates/graphs/3/items/new?data_template_id[]=1')->getStatusCode());

        $editPage = $this->get('/templates/graphs/3/items/11/edit');
        self::assertSame(200, $editPage->getStatusCode());
        $html = (string) $editPage->getContent();
        self::assertStringContainsString('Traffic &lt;b&gt;', $html);
        self::assertStringContainsString('Inbound &lt;i&gt;', $html);
        self::assertStringNotContainsString('Traffic <b>', $html);
        self::assertStringContainsString('include/js/graph-item-editor.js', $html);

        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        $token = (string) $xpath->query('//input[@name="graph_template_item_edit[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        self::assertNotSame('', $token);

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
                'revision' => self::REVISION,
                '_token' => $token,
            ],
        ];
        $saved = $this->post('/templates/graphs/3/items/11/edit', $postData);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/templates/graphs/3/edit?item=saved', $saved->headers->get('Location'));
        self::assertCount(1, $this->saves);
        self::assertSame('Updated item', $this->saves[0][2]->textFormat);

        $this->conflict = true;
        $stale = $this->post('/templates/graphs/3/items/11/edit', $postData);
        self::assertSame(409, $stale->getStatusCode());
        $this->conflict = false;

        $options = $this->get('/templates/graphs/items/data-sources?data_template_id=4&task_item_id=6&_task_item_id=0');
        self::assertSame(200, $options->getStatusCode());
        self::assertStringContainsString('Interface &lt;Traffic&gt; -  (traffic_in)', (string) $options->getContent());
        self::assertSame(400, $this->get('/templates/graphs/items/data-sources?data_template_id[]=4')->getStatusCode());

        // Legacy forwarding endpoint checks.
        self::assertSame(409, $this->post('/templates/graphs/items/legacy', ['action' => 'save'])->getStatusCode());
        foreach (['item_remove', 'item_movedown', 'item_moveup'] as $action) {
            $refused = $this->post('/templates/graphs/items/legacy', ['action' => $action, 'id' => '11', 'graph_template_id' => '3']);
            self::assertSame(409, $refused->getStatusCode(), $action);
            self::assertStringContainsString('This Graph Template form has expired.', (string) $refused->getContent(), $action);
            self::assertTrue($refused->headers->hasCacheControlDirective('no-store'), $action);
            $get = $this->get('/templates/graphs/items/legacy?action=' . $action . '&id=11&graph_template_id=3');
            self::assertSame([405, 'GET, HEAD'], [$get->getStatusCode(), $get->headers->get('Allow')], $action);
        }
        self::assertCount(1, $this->saves);
        self::assertSame(400, $this->get('/templates/graphs/items/legacy?action=item_edit')->getStatusCode());
        $redirectNew = $this->get('/templates/graphs/items/legacy?action=item_edit&graph_template_id=3');
        self::assertSame(302, $redirectNew->getStatusCode());
        self::assertSame('/templates/graphs/3/items/new', $redirectNew->headers->get('Location'));
        $redirectEdit = $this->get('/templates/graphs/items/legacy?action=item_edit&graph_template_id=3&id=11');
        self::assertSame(302, $redirectEdit->getStatusCode());
        self::assertSame('/templates/graphs/3/items/11/edit', $redirectEdit->headers->get('Location'));
    }

    /** @return iterable<string, array{string}> */
    public static function itemEditors(): iterable
    {
        yield 'create' => ['/templates/graphs/3/items/new'];
        yield 'edit' => ['/templates/graphs/3/items/11/edit'];
    }

    #[DataProvider('itemEditors')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path): void
    {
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
            'revision' => self::REVISION,
        ];
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            self::assertSame(422, $this->post($path, ['graph_template_item_edit' => $fields + $token])->getStatusCode(), $case);
            self::assertSame([], $this->saves, $case);
        }
        // With its token the same request is a change, so the token alone was refused above.
        self::assertSame(303, $this->post($path, ['graph_template_item_edit' => $fields + ['_token' => 'csrf-token']])->getStatusCode());
        self::assertCount(1, $this->saves);
    }

    /** @return iterable<string, array{?\Throwable, int, int}> the refusal, how often the session answers and the status */
    public static function pageRefusals(): iterable
    {
        yield 'session ended' => [new GraphTemplateAccessDenied(true), PHP_INT_MAX, 401];
        yield 'not permitted' => [new GraphTemplateAccessDenied(false), PHP_INT_MAX, 403];
        yield 'permission check unavailable' => [new \RuntimeException('private database detail'), PHP_INT_MAX, 503];
        // The route's realm check saw the session; the page no longer does.
        yield 'session gone after the route check' => [null, 1, 401];
    }

    #[DataProvider('pageRefusals')]
    public function testThePagesOwnPermissionCheckStopsEveryPage(?\Throwable $refusal, int $sessionReads, int $status): void
    {
        $this->accessFailure = $refusal;

        foreach (['/templates/graphs/3/items/11/edit', '/templates/graphs/items/data-sources'] as $path) {
            $this->sessionReads = $sessionReads;
            $response = $this->get($path);
            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent(), $path);
            self::assertStringNotContainsString('traffic_in', (string) $response->getContent(), $path);
        }
        self::assertSame([], $this->filters);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusedRequests(): iterable
    {
        $invalid = 'Invalid Graph Template item request.';
        yield 'template beyond the column' => ['/templates/graphs/16777216/items/new', 404, 'Graph Template not found.'];
        yield 'item beyond the column' => ['/templates/graphs/3/items/4294967296/edit', 404, 'Graph Template item not found.'];
        yield 'filter beyond the column' => ['/templates/graphs/3/items/new?data_template_id=16777216', 400, $invalid];
        yield 'data sources of a Data Template beyond the column' => ['/templates/graphs/items/data-sources?data_template_id=16777216', 400, $invalid];
        yield 'data source beyond the column' => ['/templates/graphs/items/data-sources?task_item_id=4294967296', 400, $invalid];
    }

    #[DataProvider('refusedRequests')]
    public function testARequestBeyondWhatTheColumnsHoldIsRefused(string $path, int $status, string $message): void
    {
        $response = $this->get($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
        self::assertSame([], $this->filters);
    }

    public function testTheEditorOffersTheDataSourcesOfTheChosenDataTemplate(): void
    {
        self::assertSame(200, $this->get('/templates/graphs/3/items/new?data_template_id=4')->getStatusCode());
        self::assertSame([4], $this->filters);
    }

    public function testDataSourcesThatCannotBeReadAreNotListed(): void
    {
        $this->catalogFailure = new \RuntimeException('private database detail');

        $response = $this->get('/templates/graphs/items/data-sources?data_template_id=4');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('Unable to load the Graph Template. Reload before retrying.', $response->getContent());
    }

    public function testAnItemIsNotSavedWithoutTheRevisionItWasDrawnFrom(): void
    {
        $response = $this->post('/templates/graphs/3/items/11/edit', ['graph_template_item_edit' => [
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

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Invalid Graph Template item request.', (string) $response->getContent());
        self::assertSame([], $this->saves);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
