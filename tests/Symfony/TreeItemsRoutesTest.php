<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TreeItemsRoutesTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $revoked = false;
    /** @var list<int> */
    private array $hiddenTrees = [];
    /** @var list<TreeNodeOperation> */
    private array $operations = [];
    /** Thrown by the page's own permission check, after the route's realm check has passed. */
    private ?\Throwable $accessFailure = null;
    private ?\Throwable $storeFailure = null;
    public ?\Throwable $readFailure = null;
    public ?\Throwable $writeFailure = null;
    /** Replaces what the editor answers to an operation. */
    public ?string $answer = null;
    /** How many more times the session answers with its actor. */
    private int $sessionReads = PHP_INT_MAX;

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
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [4, 8], true));
        $container->set(RealmAccessChecker::class, $realms);

        $access = $this->createMock(TreeAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
            $this->accessFailure !== null => throw $this->accessFailure,
            $this->actor === null => throw new TreeAccessDenied(true),
            $this->denied, $this->revoked => throw new TreeAccessDenied(false),
            default => $this->actor,
        });
        $access->method('allowsTree')->willReturnCallback(fn(int $actor, int $tree): bool => !in_array($tree, $this->hiddenTrees, true));
        $container->set(TreeAccess::class, $access);

        $trees = [
            2 => new GraphTree(2, 'Locked By Actor <b>', true, true, '2026-03-01 00:00:00', 2, 1, 42, 42, 'operator', self::REVISION),
            3 => new GraphTree(3, 'Locked By Other', true, true, '2026-03-02 00:00:00', 1, 2, 42, 9, 'other <script>', self::REVISION),
            4 => new GraphTree(4, 'Unlocked Tree', true, false, '0000-00-00 00:00:00', 1, 3, 42, 42, null, self::REVISION),
            5 => new GraphTree(5, 'Foreign Owner', true, true, '2026-03-03 00:00:00', 1, 4, 99, 99, 'owner', self::REVISION),
        ];

        $store = $this->createMock(TreeStore::class);
        $store->method('find')->willReturnCallback(fn(int $id): ?GraphTree => $this->storeFailure !== null ? throw $this->storeFailure : $trees[$id] ?? null);
        $store->method('canManage')->willReturnCallback(static fn(int $actor, GraphTree $tree): bool => $tree->ownerId === $actor);
        $container->set(TreeStore::class, $store);

        $editor = new class ($this) implements TreeNodeEditor {
            public function __construct(private readonly TreeItemsRoutesTest $test) {}

            public function treeOf(int $actorId, string $branch): int
            {
                return match ($branch) {
                    '21', '22', '23', '18446744073709551615' => 2,
                    '31' => 3,
                    default => 0,
                };
            }

            public function canView(int $actorId, int $tree): bool
            {
                return $test = $this->test->canViewTree($tree);
            }

            public function holdsEditingLock(int $actorId, int $tree): bool
            {
                return $actorId === 42 && $tree === 2;
            }

            public function nodeIdInTree(int $actorId, int $tree, string $branch): ?string
            {
                if ($tree !== 2) {
                    return $tree === 3 && $branch === '31' ? 'tbranch:31' : null;
                }

                return match ($branch) {
                    '21', '23', '18446744073709551615' => 'tbranch:' . $branch,
                    '22' => 'tbranch:22_thost:7',
                    default => null,
                };
            }

            public function isDescendantInTree(int $actorId, int $tree, string $branch, string $candidate): bool
            {
                return $tree === 2 && $branch === '21' && in_array($candidate, ['21', '22', '23'], true);
            }

            public function perform(int $actorId, TreeNodeOperation $operation): string
            {
                if ($this->test->writeFailure !== null) {
                    throw $this->test->writeFailure;
                }
                $this->test->record($operation);
                if ($this->test->answer !== null) {
                    return $this->test->answer;
                }

                return match ($operation->action) {
                    TreeNodeAction::Children => "<ul><li id='tbranch:21'>Core &amp; Edge</li></ul>",
                    TreeNodeAction::Create => json_encode(['id' => 'tbranch:25', 'text' => $operation->text !== '' ? $operation->text : 'New Branch'], JSON_THROW_ON_ERROR),
                    TreeNodeAction::Rename => json_encode(['id' => $operation->id, 'result' => 'true'], JSON_THROW_ON_ERROR),
                    TreeNodeAction::Copy => json_encode(['id' => 'tbranch:26'], JSON_THROW_ON_ERROR),
                    TreeNodeAction::HostGrouping => 'hsgt',
                    TreeNodeAction::BranchOrder => 'alpha',
                    default => '',
                };
            }

            public function items(int $actorId, int $tree): array
            {
                if ($this->test->readFailure !== null) {
                    throw $this->test->readFailure;
                }

                return [
                    [
                        'id' => '21',
                        'node_id' => 'tbranch:21',
                        'parent' => '#',
                        'position' => 1,
                        'kind' => 'branch',
                        'label' => 'Branch <img src=x>',
                        'sort_type' => 'alpha',
                        'host_grouping' => 'hsgt',
                        'depth' => 0,
                    ],
                    [
                        'id' => '22',
                        'node_id' => 'tbranch:22_thost:7',
                        'parent' => 'tbranch:21',
                        'position' => 1,
                        'kind' => 'device',
                        'label' => 'Core Router (10.0.0.1)',
                        'sort_type' => 'inherit',
                        'host_grouping' => 'hsdq',
                        'depth' => 1,
                    ],
                    [
                        'id' => '23',
                        'node_id' => 'tbranch:23',
                        'parent' => 'tbranch:21',
                        'position' => 2,
                        'kind' => 'branch',
                        'label' => 'Child Subbranch',
                        'sort_type' => 'inherit',
                        'host_grouping' => 'hsgt',
                        'depth' => 1,
                    ],
                    [
                        'id' => '24',
                        'node_id' => 'tbranch:24',
                        'parent' => '#',
                        'position' => 2,
                        'kind' => 'branch',
                        'label' => '   ',
                        'sort_type' => 'inherit',
                        'host_grouping' => 'hsgt',
                        'depth' => 0,
                    ],
                ];
            }

            public function available(int $actorId, string $kind, string $filter, string $siteIds = '', string $hostIds = ''): array
            {
                if ($this->test->readFailure !== null) {
                    throw $this->test->readFailure;
                }

                return match ($kind) {
                    'sites' => [
                        'html' => "<ul><li id='tsite:1' data-jstree='{ \"type\" : \"site\"}'>North &amp; HQ</li></ul>\n",
                        'items' => [['node_id' => 'tsite:1', 'id' => 1, 'label' => 'North & HQ']],
                    ],
                    'hosts' => [
                        'html' => "<ul><li id='thost:7' data-jstree='{ \"type\" : \"device\"}'>Core Router (10.0.0.1)</li></ul>\n",
                        'items' => [['node_id' => 'thost:7', 'id' => 7, 'label' => 'Core Router (10.0.0.1)']],
                    ],
                    default => [
                        'html' => "<ul><li id='tgraph:41' data-jstree='{ \"type\": \"graph\" }'>Traffic &lt;in&gt;</li></ul>",
                        'items' => [['node_id' => 'tgraph:41', 'id' => 41, 'label' => 'Traffic <in>']],
                    ],
                };
            }
        };
        $container->set(TreeNodeEditor::class, $editor);

        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $database = $this->createStub(\Kadupul\Platform\Contract\DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(\Kadupul\Platform\Contract\DatabaseConnection::class, $database);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function canViewTree(int $tree): bool
    {
        return !in_array($tree, $this->hiddenTrees, true);
    }

    public function record(TreeNodeOperation $operation): void
    {
        $this->operations[] = $operation;
    }

    public function testAnonymousAndUnauthorizedRequestsAreRefusedBeforeReadingNodes(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->get('/graphing/trees/2/items')->getStatusCode());
            self::assertSame($status, $this->get('/graphing/trees/nodes/get_node?tree_id=2&id=%23')->getStatusCode());
            self::assertSame($status, $this->get('/graphing/trees/available/sites')->getStatusCode());
            self::assertSame($status, $this->get('/graphing/trees/legacy?action=edit&id=2')->getStatusCode());
            self::assertSame($status, $this->post('/graphing/trees/nodes/create_node', ['tree_id' => '2', 'id' => '#', 'position' => '0', 'text' => 'Root', '_token' => 'csrf-token'])->getStatusCode());
        }
        self::assertSame([], $this->operations);
    }

    public function testTheLegacyAddressRefusesAnAccountWhoseTreeAccessEndedAfterTheRouteGrant(): void
    {
        $this->revoked = true;

        self::assertSame(403, $this->get('/graphing/trees/legacy?action=edit&id=2')->getStatusCode());
    }

    public function testTreePermissionsAndLockStatesControlTheItemsEditor(): void
    {
        $this->hiddenTrees = [2];
        self::assertSame(403, $this->get('/graphing/trees/2/items')->getStatusCode());
        $this->hiddenTrees = [];

        self::assertSame(404, $this->get('/graphing/trees/99/items')->getStatusCode());

        // Locked by actor: editable controls and escaped labels, zero inline scripts/handlers.
        $locked = $this->get('/graphing/trees/2/items?saved=1');
        self::assertSame(200, $locked->getStatusCode());
        $html = (string) $locked->getContent();
        self::assertStringContainsString('Trees [edit: Locked By Actor &lt;b&gt;]', $html);
        self::assertStringContainsString('<output>Save Successful.</output>', $html);
        self::assertStringContainsString('Branch &lt;img src=x&gt;', $html);
        self::assertStringNotContainsString('<img src=x>', $html);
        self::assertStringContainsString('Add Branch', $html);
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        // Move dropdown for branch 21 omits both itself and its descendant 23, while 23 can move to Root or 21.
        // Untitled branch 24 stays visible in the table row for repair/deletion but is excluded from all parent dropdowns.
        self::assertSame(1, $xpath->query('//tr[@data-node-id="tbranch:24"]')->length);
        self::assertSame(0, $xpath->query('//select/option[@value="tbranch:24"]')->length);
        self::assertSame(0, $xpath->query('//select[@id="move-parent-21"]/option[@value="tbranch:21" or @value="tbranch:23"]')->length);
        self::assertSame(1, $xpath->query('//select[@id="move-parent-23"]/option[@value="tbranch:21"]')->length);

        // Locked by another user: read-only items and warning message.
        $other = (string) $this->get('/graphing/trees/3/items')->getContent();
        self::assertStringContainsString('other &lt;script&gt;', $other);
        self::assertStringContainsString('To edit the tree, you must first unlock it and then lock it as yourself', $other);
        self::assertStringNotContainsString('operation" value="create_node"', $other);

        // Unlocked tree: read-only items and prompt to lock first; POST returns 409 without writing.
        $unlocked = (string) $this->get('/graphing/trees/4/items')->getContent();
        self::assertStringContainsString('To Edit this tree, you must first lock it by pressing the Edit Tree button.', $unlocked);
        $refused = $this->post('/graphing/trees/4/items', [
            '_token' => 'csrf-token',
            'operation' => 'create_node',
            'id' => '#',
            'position' => '0',
            'text' => 'Blocked',
        ]);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame([], $this->operations);
    }

    public function testHtmlFormAndNodeEndpointsValidateCsrfMethodsAndForgedSuffixes(): void
    {
        // Missing CSRF token on HTML form -> 422, on AJAX node endpoint -> 403.
        self::assertSame(422, $this->post('/graphing/trees/2/items', [
            'operation' => 'create_node',
            'id' => '#',
            'position' => '0',
            'text' => 'No Token',
        ])->getStatusCode());
        self::assertSame(403, $this->post('/graphing/trees/nodes/create_node', [
            'tree_id' => '2',
            'id' => '#',
            'position' => '0',
            'text' => 'No Token',
        ])->getStatusCode());

        // Method enforcement on node and available endpoints.
        self::assertSame(405, $this->get('/graphing/trees/nodes/delete_node?tree_id=2&id=tbranch:21')->getStatusCode());
        self::assertSame(405, $this->post('/graphing/trees/nodes/get_node', ['tree_id' => '2', 'id' => '#'])->getStatusCode());
        self::assertSame(405, $this->post('/graphing/trees/available/sites', [])->getStatusCode());

        // Forged leaf suffix on a branch must be refused with 403 so recursive branch deletion cannot be bypassed.
        self::assertSame(403, $this->post('/graphing/trees/nodes/delete_node', [
            '_token' => 'csrf-token',
            'tree_id' => '2',
            'id' => 'tbranch:21_thost:7',
        ])->getStatusCode());

        // Cross-tree branch reference on tree 2's item form is refused.
        self::assertSame(403, $this->post('/graphing/trees/2/items', [
            '_token' => 'csrf-token',
            'operation' => 'set_branch_sort',
            'nodeid' => 'tbranch:31',
            'type' => 'alpha',
        ])->getStatusCode());
        self::assertSame([], $this->operations);

        // Unsigned 64-bit BIGINT branch identifier succeeds when locked by actor.
        $renamed = $this->post('/graphing/trees/nodes/rename_node', [
            '_token' => 'csrf-token',
            'tree_id' => '2',
            'id' => 'tbranch:18446744073709551615',
            'text' => 'Bigint Branch',
        ]);
        self::assertSame(200, $renamed->getStatusCode());
        self::assertSame('{"id":"tbranch:18446744073709551615","result":"true"}', $renamed->getContent());

        // HTML form create_node redirects 303 back to items page.
        $created = $this->post('/graphing/trees/2/items', [
            '_token' => 'csrf-token',
            'operation' => 'create_node',
            'id' => '#',
            'position' => '0',
            'text' => 'Core Network',
        ]);
        self::assertSame(303, $created->getStatusCode());
        self::assertSame('/graphing/trees/2/items?saved=1', $created->headers->get('Location'));
        self::assertCount(2, $this->operations);

        // Read endpoints return expected payloads.
        self::assertSame('hsgt', $this->get('/graphing/trees/nodes/get_host_sort?nodeid=tbranch:22_thost:7')->getContent());
        self::assertSame('alpha', $this->get('/graphing/trees/nodes/get_branch_sort?nodeid=tbranch:21')->getContent());
        self::assertStringContainsString('North &amp; HQ', (string) $this->get('/graphing/trees/available/sites')->getContent());

        // Cycle moves, blank renames, bare-branch copies and mismatched sort node kinds are rejected before editor->perform().
        $beforeCount = count($this->operations);
        self::assertSame(400, $this->post('/graphing/trees/nodes/move_node', [
            '_token' => 'csrf-token',
            'tree_id' => '2',
            'id' => 'tbranch:21',
            'parent' => 'tbranch:23',
            'position' => '0',
        ])->getStatusCode());
        self::assertSame(422, $this->post('/graphing/trees/2/items', [
            '_token' => 'csrf-token',
            'operation' => 'move_node',
            'id' => 'tbranch:21',
            'parent' => 'tbranch:23',
            'position' => '0',
        ])->getStatusCode());
        self::assertSame(400, $this->post('/graphing/trees/nodes/rename_node', [
            '_token' => 'csrf-token',
            'tree_id' => '2',
            'id' => 'tbranch:21',
            'text' => '   ',
        ])->getStatusCode());
        self::assertSame(400, $this->post('/graphing/trees/nodes/copy_node', [
            '_token' => 'csrf-token',
            'tree_id' => '2',
            'id' => 'tbranch:21',
            'parent' => '#',
            'position' => '0',
        ])->getStatusCode());
        self::assertSame(400, $this->post('/graphing/trees/nodes/set_host_sort', [
            '_token' => 'csrf-token',
            'nodeid' => 'tbranch:21',
            'type' => 'hsdq',
        ])->getStatusCode());
        self::assertSame(400, $this->post('/graphing/trees/nodes/set_branch_sort', [
            '_token' => 'csrf-token',
            'nodeid' => 'tbranch:22',
            'type' => 'alpha',
        ])->getStatusCode());
        self::assertCount($beforeCount, $this->operations);
    }

    public function testLegacyTreesEndpointRedirectsGetsAndExpiresPosts(): void
    {
        self::assertSame('/graphing/trees?filter=alpha&rows=50&page=2', $this->get('/graphing/trees/legacy?filter=alpha&rows=50&page=2&header=false')->headers->get('Location'));
        self::assertSame('/graphing/trees', $this->get('/graphing/trees/legacy?clear=true&filter=alpha')->headers->get('Location'));
        self::assertSame('/graphing/trees/new', $this->get('/graphing/trees/legacy?action=edit')->headers->get('Location'));
        self::assertSame('/graphing/trees/2/items', $this->get('/graphing/trees/legacy?action=edit&id=2')->headers->get('Location'));
        self::assertSame('/graphing/trees/available/hosts?filter=core&site_id=1', $this->get('/graphing/trees/legacy?action=hosts&filter=core&site_id=1')->headers->get('Location'));
        self::assertSame('/graphing/trees/nodes/get_node?tree_id=2&id=%23', $this->get('/graphing/trees/legacy?action=get_node&tree_id=2&id=%23')->headers->get('Location'));

        foreach (['save', 'actions', 'lock', 'unlock', 'sortasc', 'tree_up', 'ajax_dnd'] as $expired) {
            self::assertSame(409, $this->get('/graphing/trees/legacy?action=' . $expired)->getStatusCode(), $expired);
            self::assertSame(409, $this->post('/graphing/trees/legacy?action=' . $expired, ['action' => $expired])->getStatusCode(), $expired);
        }
        self::assertSame(409, $this->post('/graphing/trees/legacy', ['action' => 'delete_node'])->getStatusCode());
        self::assertSame(405, $this->get('/graphing/trees/legacy?action=delete_node&id=tbranch:21')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/trees/legacy?action=edit&id=bad')->getStatusCode());
    }

    /** @return iterable<string, array{?\Throwable, int, int, int}> the refusal, how often the session answers and the statuses */
    public static function pageRefusals(): iterable
    {
        yield 'session ended' => [new TreeAccessDenied(true), PHP_INT_MAX, 401, 401];
        yield 'not permitted' => [new TreeAccessDenied(false), PHP_INT_MAX, 403, 403];
        yield 'permission check unavailable' => [new \RuntimeException('private database detail'), PHP_INT_MAX, 502, 502];
        // The route's realm check saw the session; the page no longer does.
        yield 'session gone after the route check' => [null, 1, 401, 401];
    }

    #[DataProvider('pageRefusals')]
    public function testThePagesOwnPermissionCheckStopsEveryEndpoint(?\Throwable $refusal, int $sessionReads, int $items, int $endpoints): void
    {
        $this->accessFailure = $refusal;

        foreach ([
            '/graphing/trees/2/items' => $items,
            '/graphing/trees/nodes/get_node?tree_id=2&id=%23' => $endpoints,
            '/graphing/trees/available/sites' => $endpoints,
        ] as $path => $status) {
            $this->sessionReads = $sessionReads;
            $response = $this->get($path);
            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent(), $path);
            self::assertStringNotContainsString('North', (string) $response->getContent(), $path);
        }
        self::assertSame([], $this->operations);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusedRequests(): iterable
    {
        $filter = 'Invalid tree item filter.';
        yield 'tree beyond the column' => ['/graphing/trees/65536/items', 404, 'Tree not found.'];
        yield 'search as a list' => ['/graphing/trees/2/items?sfilter[]=x', 400, $filter];
        yield 'site ids' => ['/graphing/trees/2/items?site_id=abc', 400, $filter];
        yield 'device id beyond the column' => ['/graphing/trees/2/items?host_id=1,16777216', 400, $filter];
        yield 'available: search as a list' => ['/graphing/trees/available/graphs?filter[]=x', 400, ''];
    }

    #[DataProvider('refusedRequests')]
    public function testARequestForSomethingThePageDoesNotOfferIsRefused(string $path, int $status, string $message): void
    {
        $response = $this->get($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
    }

    /** @return iterable<string, array{string, \Throwable, int, string}> */
    public static function failedReads(): iterable
    {
        $broken = new \RuntimeException('private database detail');
        $unavailable = 'Unable to load the tree. Reload before retrying.';
        yield 'items: not permitted' => ['/graphing/trees/2/items', new TreeAccessDenied(false), 403, 'Access denied.'];
        yield 'items: filter' => ['/graphing/trees/2/items', new \InvalidArgumentException(), 400, 'Invalid tree item filter.'];
        yield 'items: unavailable' => ['/graphing/trees/2/items', $broken, 502, $unavailable];
        yield 'available: session ended' => ['/graphing/trees/available/sites', new TreeAccessDenied(true), 401, 'Access denied.'];
        yield 'available: filter' => ['/graphing/trees/available/sites', new \InvalidArgumentException(), 400, ''];
        yield 'available: unavailable' => ['/graphing/trees/available/sites', $broken, 502, ''];
    }

    #[DataProvider('failedReads')]
    public function testAReadThatFailsIsReportedWithoutItsDetail(string $path, \Throwable $failure, int $status, string $message): void
    {
        $this->readFailure = $failure;

        $response = $this->get($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
    }

    public function testATreeThatCannotBeReadIsNotShown(): void
    {
        $this->storeFailure = new \RuntimeException('private database detail');

        $response = $this->get('/graphing/trees/2/items');

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('Unable to load the tree. Reload before retrying.', $response->getContent());
    }

    /** @return iterable<string, array{int, array<string, string>, ?\Throwable, int, string}> */
    public static function refusedItemChanges(): iterable
    {
        $rename = ['operation' => 'rename_node', 'id' => 'tbranch:21', 'text' => 'Renamed'];
        yield 'unknown action' => [2, ['operation' => 'explode'], null, 422, 'Choose a valid tree item action.'];
        yield 'read action' => [2, ['operation' => 'get_node'] + $rename, null, 422, 'Choose a valid tree item action.'];
        yield "another owner's tree" => [5, $rename, null, 403, 'Access denied.'];
        yield 'locked by someone else' => [3, $rename, null, 409, 'Another user has locked this tree. Unlock it before editing.'];
        yield 'not permitted' => [2, $rename, new TreeAccessDenied(false), 403, 'Access denied.'];
        yield 'invalid' => [2, $rename, new \InvalidArgumentException('Enter a valid branch title.'), 422, 'Enter a valid branch title.'];
        yield 'invalid without a reason' => [2, $rename, new \InvalidArgumentException(), 422, 'Invalid tree item request.'];
        yield 'unknown outcome' => [2, $rename, new \RuntimeException('private database detail'), 502, 'Save outcome is uncertain. Reload before retrying.'];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('refusedItemChanges')]
    public function testARefusedItemChangeSaysWhy(int $tree, array $fields, ?\Throwable $failure, int $status, string $message): void
    {
        $this->writeFailure = $failure;

        $response = $this->post('/graphing/trees/' . $tree . '/items', $fields + ['_token' => 'csrf-token']);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertStringNotContainsString('private database detail', (string) $response->getContent());
        self::assertNull($response->headers->get('Location'));
        self::assertSame([], $this->operations);
    }

    public function testASavedItemChangeKeepsTheSearchPanesFilters(): void
    {
        $response = $this->post('/graphing/trees/2/items?sfilter=north&site_id=1,2&gfilter=', [
            'operation' => 'rename_node',
            'id' => 'tbranch:21',
            'text' => 'Renamed',
            '_token' => 'csrf-token',
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/graphing/trees/2/items?saved=1&sfilter=north&site_id=1,2', str_replace('%2C', ',', (string) $response->headers->get('Location')));
    }

    /** @return iterable<string, array{\Throwable, int}> */
    public static function failedNodeOperations(): iterable
    {
        yield 'not permitted' => [new TreeAccessDenied(false), 403];
        yield 'session ended' => [new TreeAccessDenied(true), 401];
        yield 'invalid' => [new \InvalidArgumentException('private detail'), 400];
        yield 'unknown outcome' => [new \RuntimeException('private detail'), 502];
    }

    #[DataProvider('failedNodeOperations')]
    public function testAFailedNodeOperationAnswersWithItsStatusAlone(\Throwable $failure, int $status): void
    {
        $this->writeFailure = $failure;

        $response = $this->node('rename_node', ['id' => 'tbranch:21', 'text' => 'Renamed']);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($status === 400 || $status === 502 ? '' : 'Access denied.', $response->getContent());
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function unusableAnswers(): iterable
    {
        yield 'not a result' => ['create_node', ['id' => '#', 'position' => '0', 'text' => 'Root'], 'saved'];
        yield 'another node renamed' => ['rename_node', ['id' => 'tbranch:21', 'text' => 'Renamed'], '{"id":"tbranch:99","result":"true"}'];
        yield 'rename not confirmed' => ['rename_node', ['id' => 'tbranch:21', 'text' => 'Renamed'], '{"id":"tbranch:21","result":"false"}'];
        yield 'created without its title' => ['create_node', ['id' => '#', 'position' => '0', 'text' => 'Root'], '{"id":"tbranch:25"}'];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('unusableAnswers')]
    public function testAnAnswerThatDoesNotConfirmTheChangeIsAFailure(string $action, array $fields, string $answer): void
    {
        $this->answer = $answer;

        $response = $this->node($action, $fields);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    public function testACopyAndAChildListAnswerInTheirOwnForms(): void
    {
        $this->answer = 'tbranch:26';
        $copy = $this->node('copy_node', ['id' => 'tbranch:22_thost:7', 'parent' => '#', 'position' => '0']);
        self::assertSame(['tbranch:26', 'text/plain; charset=UTF-8'], [$copy->getContent(), $copy->headers->get('Content-Type')]);

        $head = $this->kernel->handle(Request::create('/graphing/trees/nodes/get_node?tree_id=2&id=%23', 'HEAD'));
        self::assertSame([200, ''], [$head->getStatusCode(), $head->getContent()]);
    }

    /** @param array<string, string> $fields */
    private function node(string $action, array $fields): Response
    {
        return $this->post('/graphing/trees/nodes/' . $action, $fields + ['tree_id' => '2', '_token' => 'csrf-token']);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
