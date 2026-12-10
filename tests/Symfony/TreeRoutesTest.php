<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeBranchSorter;
use Kadupul\Graphing\Application\Port\TreeSaved;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeStore;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TreeRoutesTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    /** The browser submission of tree 2's settings; an unticked Publish box is absent. */
    private const array FIELDS = ['name' => 'Network <b>', 'sort_type' => '2', 'enabled' => '1', 'revision' => self::REVISION, '_token' => 'csrf-token'];

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $readFails = false;
    private bool $sortFails = false;
    private int $reads = 0;
    /** @var list<int> trees the actor's tree permissions exclude */
    private array $hidden = [];
    /** @var list<array<int|string, mixed>> */
    private array $writes = [];
    /** @var list<int> */
    private array $resorted = [];
    private ?\Throwable $failure = null;
    private TreeStore $store;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(TreeAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
            $this->actor === null => throw new TreeAccessDenied(true),
            $this->denied => throw new TreeAccessDenied(false),
            default => $this->actor,
        });
        $access->method('allowsTree')->willReturnCallback(fn(int $actor, int $tree): bool => !in_array($tree, $this->hidden, true));
        $container->set(TreeAccess::class, $access);

        $trees = [
            2 => new GraphTree(2, 'Network <b>', false, true, '2026-02-01 00:00:00', 2, 2, 42, 42, 'operator', self::REVISION),
            3 => new GraphTree(3, 'Servers <i>', true, true, '2026-03-01 00:00:00', 1, 3, 42, 9, 'other <u>', self::REVISION),
            4 => new GraphTree(4, 'Spare', true, false, '0000-00-00 00:00:00', 1, 4, 5, 5, null, self::REVISION),
        ];
        $store = $this->createMock(TreeStore::class);
        $store->method('find')->willReturnCallback(function (int $id) use ($trees): ?GraphTree {
            $this->reads++;
            if ($this->readFails) {
                throw new \RuntimeException('database unavailable');
            }
            return $trees[$id] ?? null;
        });
        $store->method('findMany')->willReturnCallback(function (array $ids) use ($trees): array {
            $this->reads++;
            if ($this->readFails) {
                throw new \RuntimeException('database unavailable');
            }
            return array_intersect_key($trees, array_flip($ids));
        });
        $store->method('canManage')->willReturnCallback(static fn(int $actor, GraphTree $tree): bool => $tree->ownerId === $actor);
        $store->method('save')->willReturnCallback(function (mixed ...$arguments): TreeSaved {
            $this->refuse();
            $this->writes[] = ['save', ...$arguments];
            return new TreeSaved($arguments[1] ?? 8, $arguments[3] !== 1);
        });
        foreach (['lock', 'unlock', 'apply', 'move', 'sortByName'] as $method) {
            $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): void {
                $this->refuse();
                $this->writes[] = [$method, ...$arguments];
            });
        }
        // A container service can be set only once, so routes reach the store through a delegate a test may retarget.
        $this->store = $store;
        $container->set(TreeStore::class, self::delegate(fn(): TreeStore => $this->store));
        $sorter = $this->createMock(TreeBranchSorter::class);
        $sorter->method('resort')->willReturnCallback(function (int $tree): void {
            if ($this->sortFails) {
                throw new \RuntimeException('worker failed');
            }
            $this->resorted[] = $tree;
        });
        $container->set(TreeBranchSorter::class, $sorter);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheStore(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach (['/graphing/trees/new', '/graphing/trees/2/edit', '/graphing/trees/actions/delete?ids[]=2', '/graphing/trees/actions/unlock?ids[]=2'] as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                self::assertSame($status, $this->post($path, ['graph_tree' => self::FIELDS])->getStatusCode(), $path);
            }
            foreach (['/graphing/trees/2/lock', '/graphing/trees/2/unlock', '/graphing/trees/2/move/up', '/graphing/trees/sort/asc'] as $path) {
                self::assertSame($status, $this->post($path, ['graph_tree_lock' => ['_token' => 'csrf-token'], 'graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode(), $path);
            }
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testATreeOutsideTheAccountsTreePermissionsIsNeitherShownNorChanged(): void
    {
        $this->hidden = [2];
        $page = $this->get('/graphing/trees/2/edit');
        self::assertSame(403, $page->getStatusCode());
        self::assertStringNotContainsString('Network', (string) $page->getContent());
        self::assertSame(403, $this->post('/graphing/trees/2/edit', ['graph_tree' => self::FIELDS])->getStatusCode());
        $confirm = $this->get('/graphing/trees/actions/publish?ids[]=2&ids[]=4');
        self::assertSame(403, $confirm->getStatusCode());
        self::assertStringNotContainsString('Spare', (string) $confirm->getContent());
        // A refused ID answers the same whether or not the tree exists.
        $this->hidden = [2, 9];
        self::assertSame(403, $this->get('/graphing/trees/9/edit')->getStatusCode());
        self::assertSame(403, $this->get('/graphing/trees/actions/publish?ids[]=9')->getStatusCode());
        // A tree another account owns is not listed for a bulk action either.
        $this->hidden = [];
        self::assertSame(403, $this->get('/graphing/trees/actions/delete?ids[]=4')->getStatusCode());
        // The store refuses a write the same way when permissions change after the page opened.
        $this->failure = new TreeAccessDenied(false);
        self::assertSame(403, $this->post('/graphing/trees/2/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(403, $this->post('/graphing/trees/actions/publish?ids[]=2', ['graph_tree_action' => self::action([2])])->getStatusCode());
        self::assertSame(403, $this->post('/graphing/trees/2/edit', ['graph_tree' => self::FIELDS])->getStatusCode());
        self::assertSame(403, $this->post('/graphing/trees/2/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode());
        self::assertSame([], $this->writes);
        self::assertSame([], $this->resorted, 'a refused save sorts nothing');
    }

    public function testTheEditorShowsTheLockStateAndEscapesStoredText(): void
    {
        $response = $this->get('/graphing/trees/3/edit');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $page = (string) $response->getContent();
        self::assertStringContainsString('Trees [edit: Servers &lt;i&gt;]', $page);
        self::assertStringContainsString('This tree has been locked for Editing on 2026-03-01 00:00:00 by other &lt;u&gt;.', $page);
        self::assertStringContainsString('To edit the tree, you must first unlock it and then lock it as yourself', $page);
        self::assertStringNotContainsString('<i>', $page);
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($page));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        // Locked by someone else: the settings are read-only and the only action releases the lock.
        self::assertSame(4, $xpath->query('//form[@name="graph_tree"]//*[@disabled]')->length);
        self::assertSame(0, $xpath->query('//form[@name="graph_tree"]//button')->length);
        self::assertSame('/graphing/trees/3/unlock', $xpath->query('//form[@name="graph_tree_lock"]')->item(0)?->attributes?->getNamedItem('action')?->nodeValue);
        self::assertSame('Finish Editing Tree', trim((string) $xpath->query('//form[@name="graph_tree_lock"]/button')->item(0)?->textContent));
        // The items are still edited on the legacy page.
        self::assertSame('/tree.php?action=edit&id=3', $xpath->query('//a[normalize-space()="Tree Items"]')->item(0)?->attributes?->getNamedItem('href')?->nodeValue);

        $mine = (string) $this->get('/graphing/trees/2/edit?saved=1')->getContent();
        self::assertStringContainsString('<output>Save Successful.</output>', $mine);
        self::assertStringNotContainsString('you must first unlock it', $mine);
        self::assertStringContainsString('<button type="submit">Save</button>', $mine);
        self::assertMatchesRegularExpression('/<option value="2" selected="selected">Alphabetic Ordering<\/option>/', $mine);
        self::assertStringNotContainsString('Inherit Parent Sorting', $mine);

        // Tree 4 belongs to another account: no lock control and read-only settings.
        $unlocked = (string) $this->get('/graphing/trees/4/edit')->getContent();
        self::assertStringContainsString('Only the owner of this tree or a user administrator can change it.', $unlocked);
        self::assertStringNotContainsString('graph_tree_lock', $unlocked);
        self::assertStringNotContainsString('<button type="submit">Save</button>', $unlocked);

        $new = (string) $this->get('/graphing/trees/new')->getContent();
        self::assertStringContainsString('Trees [new]', $new);
        self::assertStringNotContainsString('graph_tree[enabled]', $new);
        self::assertStringNotContainsString('graph_tree_lock', $new);
        foreach (['/graphing/trees/9/edit', '/graphing/trees/0/edit', '/graphing/trees/999999/edit'] as $missing) {
            self::assertSame(404, $this->get($missing)->getStatusCode(), $missing);
        }
        $this->readFails = true;
        self::assertSame(502, $this->get('/graphing/trees/2/edit')->getStatusCode());
    }

    public function testInvalidSubmissionsAreRefusedBeforeTheStore(): void
    {
        $cases = [
            'missing token' => array_diff_key(self::FIELDS, ['_token' => true]),
            'extra field' => ['extra' => '1'] + self::FIELDS,
            'unlisted sorting' => ['sort_type' => '0'] + self::FIELDS,
            'array where a scalar is expected' => ['name' => ['x']] + self::FIELDS,
        ];
        foreach ($cases as $name => $fields) {
            self::assertSame(422, $this->post('/graphing/trees/2/edit', ['graph_tree' => $fields])->getStatusCode(), $name);
        }
        // An untouched new form posts nothing but its token; the store's name check answers it.
        $this->failure = new \InvalidArgumentException('Enter a name for the tree.');
        $empty = $this->post('/graphing/trees/new', ['graph_tree' => ['_token' => 'csrf-token']]);
        self::assertSame(422, $empty->getStatusCode());
        self::assertStringContainsString('Enter a name for the tree.', (string) $empty->getContent());
        self::assertSame(422, $this->post('/graphing/trees/new', ['graph_tree' => ['enabled' => '1'] + self::FIELDS])->getStatusCode());
        self::assertSame(422, $this->post('/graphing/trees/2/lock', ['graph_tree_lock' => []])->getStatusCode());
        foreach (['', '1.5', '-1', '99999999999', 'x'] as $sequence) {
            $this->failure = null;
            self::assertSame(422, $this->post('/graphing/trees/2/move/down', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => $sequence]])->getStatusCode(), $sequence);
        }
        self::assertSame(422, $this->post('/graphing/trees/sort/asc', ['graph_tree_order' => ['sequence' => '1']])->getStatusCode());
        self::assertSame(405, $this->get('/graphing/trees/2/lock')->getStatusCode());
        self::assertSame(405, $this->get('/graphing/trees/sort/asc')->getStatusCode());
        self::assertSame([], array_filter($this->writes, static fn(array $write): bool => $write[0] !== 'save'));
    }

    public function testRefusalsAndUncertainOutcomesKeepTheirStatus(): void
    {
        foreach ([
            [new \InvalidArgumentException('The tree changed since you opened this form. Reload before saving.'), 409],
            [new \InvalidArgumentException('Lock the tree with Edit Tree before changing it.'), 409],
            [new \InvalidArgumentException('Another user has locked this tree. Unlock it before editing.'), 409],
            [new \InvalidArgumentException('Tree not found.'), 404],
            [new \RuntimeException('Trees must be changed on the primary collector.'), 502],
        ] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->post('/graphing/trees/2/edit', ['graph_tree' => self::FIELDS])->getStatusCode(), $failure->getMessage());
            self::assertSame($status, $this->post('/graphing/trees/2/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode(), $failure->getMessage());
            self::assertSame($status, $this->post('/graphing/trees/2/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode(), $failure->getMessage());
            self::assertSame($status, $this->post('/graphing/trees/actions/delete?ids[]=2', ['graph_tree_action' => self::action([2])])->getStatusCode(), $failure->getMessage());
        }
        // A saved tree whose branches could not be sorted reports that, not a failed save.
        $this->failure = null;
        $this->sortFails = true;
        $partial = $this->post('/graphing/trees/2/edit', ['graph_tree' => self::FIELDS]);
        self::assertSame(502, $partial->getStatusCode());
        self::assertStringContainsString('The tree was saved, but its branches could not be sorted again.', (string) $partial->getContent());
        self::assertCount(1, $this->writes);
    }

    public function testValidSubmissionsReachTheStore(): void
    {
        $saved = $this->post('/graphing/trees/2/edit', ['graph_tree' => self::FIELDS]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/graphing/trees/2/edit?saved=1', $saved->headers->get('Location'));
        self::assertSame(['save', 42, 2, 'Network <b>', 2, true, self::REVISION], $this->writes[0]);
        self::assertSame([2], $this->resorted);
        $created = $this->post('/graphing/trees/new', ['graph_tree' => array_diff_key(['name' => ' New ', 'sort_type' => '1'] + self::FIELDS, ['enabled' => true, 'revision' => true])]);
        self::assertSame('/graphing/trees/8/edit?saved=1', $created->headers->get('Location'));
        self::assertSame(['save', 42, null, ' New ', 1, false, null], $this->writes[1]);
        self::assertSame([2], $this->resorted, 'Manual ordering needs no sort.');
        self::assertSame(303, $this->post('/graphing/trees/2/edit', ['graph_tree' => array_diff_key(self::FIELDS, ['enabled' => true])])->getStatusCode());
        self::assertFalse($this->writes[2][5]);

        self::assertSame('/graphing/trees/3/edit', $this->post('/graphing/trees/3/unlock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->headers->get('Location'));
        self::assertSame(303, $this->post('/graphing/trees/4/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode());
        $moved = $this->post('/graphing/trees/3/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '3']]);
        self::assertSame('/graphing/trees?sort_column=sequence&sort_direction=ASC', $moved->headers->get('Location'));
        self::assertSame(303, $this->post('/graphing/trees/2/move/down', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode());
        self::assertSame(303, $this->post('/graphing/trees/sort/desc', ['graph_tree_order' => ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([['unlock', 42, 3], ['lock', 42, 4], ['move', 42, 3, -1, 3], ['move', 42, 2, 1, 2], ['sortByName', 42, true]], array_slice($this->writes, 3));
    }

    public function testBulkActionsConfirmTheSelectionThenApplyIt(): void
    {
        $confirm = $this->get('/graphing/trees/actions/delete?ids[]=3&ids[]=2&ids[]=3');
        self::assertSame(200, $confirm->getStatusCode());
        $page = (string) $confirm->getContent();
        self::assertStringContainsString('Click Continue to delete the following Trees.', $page);
        self::assertStringContainsString('<li>Network &lt;b&gt;</li>', $page);
        self::assertStringContainsString('<li>Servers &lt;i&gt;</li>', $page);
        self::assertStringContainsString('action="/graphing/trees/actions/delete?ids%5B0%5D=2&amp;ids%5B1%5D=3"', $page);
        foreach (['', '?ids=2', '?ids[]=0', '?ids[]=65536', '?ids[]=2x', '?ids[a]=2', '?' . http_build_query(['ids' => range(1, 101)])] as $query) {
            self::assertSame(400, $this->get('/graphing/trees/actions/publish' . $query)->getStatusCode(), $query);
        }
        self::assertSame(404, $this->get('/graphing/trees/actions/publish?ids[]=2&ids[]=9')->getStatusCode());
        self::assertSame(404, $this->get('/graphing/trees/actions/rename?ids[]=2')->getStatusCode());
        $this->readFails = true;
        self::assertSame(502, $this->get('/graphing/trees/actions/publish?ids[]=2')->getStatusCode());
        $this->readFails = false;

        foreach ([
            'another selection' => ['selection' => '[2,3]'] + self::action([2]),
            'missing token' => array_diff_key(self::action([2]), ['_token' => true]),
            'malformed revisions' => ['revisions' => '{'] + self::action([2]),
            'a revision that is not text' => ['revisions' => '{"2":2}'] + self::action([2]),
            'extra field' => ['extra' => '1'] + self::action([2]),
        ] as $name => $fields) {
            self::assertSame(422, $this->post('/graphing/trees/actions/publish?ids[]=2', ['graph_tree_action' => $fields])->getStatusCode(), $name);
        }
        self::assertSame([], $this->writes);
        foreach (TreeBulkOperation::cases() as $operation) {
            $applied = $this->post('/graphing/trees/actions/' . $operation->value . '?ids[]=2&ids[]=3', ['graph_tree_action' => self::action([2, 3])]);
            self::assertSame('/graphing/trees', $applied->headers->get('Location'), $operation->value);
        }
        self::assertSame([['apply', 42, TreeBulkOperation::Delete, [2, 3], [2 => self::REVISION, 3 => self::REVISION]]], array_slice($this->writes, 0, 1));
        self::assertSame([TreeBulkOperation::Delete, TreeBulkOperation::Publish, TreeBulkOperation::Unpublish, TreeBulkOperation::Unlock], array_column($this->writes, 2));
    }

    public function testOnlyTheOwnerOrAUserAdministratorMayLockUnlockOrActOnATree(): void
    {
        // The real store over SQLite: tree 1 is owned by the administrator, tree 2 by account 7, who holds its lock.
        $database = TreeStoreTest::database();
        $database->executeStatement("INSERT INTO user_auth VALUES (42, 'operator')");
        $database->executeStatement('INSERT INTO user_auth_realm VALUES (4, 42)');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $access = $this->kernel->getContainer()->get('test.service_container')->get(TreeAccess::class);
        self::assertInstanceOf(TreeAccess::class, $access);
        $store = new DbalTreeStore($database, $access, $this->createMock(AuditTrail::class), $configuration);
        $this->store = $store;
        $state = static fn(): array => $database->fetchAllAssociative('SELECT id, enabled, locked, locked_date, modified_by, last_modified FROM graph_tree ORDER BY id');
        $lock = ['graph_tree_lock' => ['_token' => 'csrf-token']];

        // Account 42 has the Trees realm but neither owns these trees nor holds User Management.
        $before = $state();
        $page = (string) $this->get('/graphing/trees/1/edit')->getContent();
        self::assertStringNotContainsString('graph_tree_lock', $page, 'no lock control for a non-manager');
        self::assertStringContainsString('Only the owner of this tree or a user administrator can change it.', $page);
        self::assertStringNotContainsString('<button type="submit">', $page);
        self::assertSame(403, $this->post('/graphing/trees/1/lock', $lock)->getStatusCode());
        self::assertSame(403, $this->post('/graphing/trees/2/unlock', $lock)->getStatusCode());
        self::assertSame(403, $this->get('/graphing/trees/actions/unlock?ids[]=2')->getStatusCode());
        $revision = (string) $store->find(2)?->revision;
        $fields = ['selection' => '[2]', 'revisions' => json_encode(['2' => $revision], JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
        self::assertSame(403, $this->post('/graphing/trees/actions/unlock?ids[]=2', ['graph_tree_action' => $fields])->getStatusCode());
        self::assertSame($before, $state(), 'a refused lock change writes nothing');

        // Once account 42 owns tree 1 the same requests are admitted.
        $database->executeStatement('UPDATE graph_tree SET user_id = 42 WHERE id = 1');
        self::assertStringContainsString('action="/graphing/trees/1/lock"', (string) $this->get('/graphing/trees/1/edit')->getContent());
        self::assertSame(303, $this->post('/graphing/trees/1/lock', $lock)->getStatusCode());
        self::assertSame(['1', '42'], array_map('strval', array_values((array) $database->fetchAssociative('SELECT locked, modified_by FROM graph_tree WHERE id = 1'))));
        self::assertSame(303, $this->post('/graphing/trees/1/unlock', $lock)->getStatusCode());
        self::assertSame('0', (string) $database->fetchOne('SELECT locked FROM graph_tree WHERE id = 1'));
        $database->executeStatement('UPDATE graph_tree SET locked = 1 WHERE id = 1');
        $revision = (string) $store->find(1)?->revision;
        $fields = ['selection' => '[1]', 'revisions' => json_encode(['1' => $revision], JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
        self::assertSame(303, $this->post('/graphing/trees/actions/unlock?ids[]=1', ['graph_tree_action' => $fields])->getStatusCode());
        self::assertSame('0', (string) $database->fetchOne('SELECT locked FROM graph_tree WHERE id = 1'));
    }

    /**
     * @param list<int> $ids
     * @return array<string, string>
     */
    private static function action(array $ids): array
    {
        return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys(array_map('strval', $ids), self::REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), '_token' => 'csrf-token'];
    }

    /** @param \Closure(): TreeStore $target */
    private static function delegate(\Closure $target): TreeStore
    {
        return new class ($target) implements TreeStore {
            /** @param \Closure(): TreeStore $target */
            public function __construct(private \Closure $target) {}

            public function find(int $id): ?GraphTree
            {
                return ($this->target)()->find($id);
            }

            public function findMany(array $ids): array
            {
                return ($this->target)()->findMany($ids);
            }

            public function canManage(int $actorId, GraphTree $tree): bool
            {
                return ($this->target)()->canManage($actorId, $tree);
            }

            public function save(int $actorId, ?int $id, string $name, int $sortType, bool $published, ?string $revision): TreeSaved
            {
                return ($this->target)()->save($actorId, $id, $name, $sortType, $published, $revision);
            }

            public function lock(int $actorId, int $id): void
            {
                ($this->target)()->lock($actorId, $id);
            }

            public function unlock(int $actorId, int $id): void
            {
                ($this->target)()->unlock($actorId, $id);
            }

            public function apply(int $actorId, TreeBulkOperation $operation, array $ids, array $revisions): void
            {
                ($this->target)()->apply($actorId, $operation, $ids, $revisions);
            }

            public function move(int $actorId, int $id, int $offset, int $sequence): void
            {
                ($this->target)()->move($actorId, $id, $offset, $sequence);
            }

            public function sortByName(int $actorId, bool $descending): void
            {
                ($this->target)()->sortByName($actorId, $descending);
            }
        };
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

    private function refuse(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
