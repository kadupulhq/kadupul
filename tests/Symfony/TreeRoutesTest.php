<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TreeRoutes;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeBranchSorter;
use Kadupul\Graphing\Application\Port\TreeSaved;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\TreeStoreFixture;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
/** The browser submission of tree 2's settings; an unticked Publish box is absent. */
const FIELDS = ['name' => 'Network <b>', 'sort_type' => '2', 'enabled' => '1', 'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->readFails = false;
    $this->sortFails = false;
    $this->reads = 0;
    $this->hidden = [];
    $this->writes = [];
    $this->resorted = [];
    $this->failure = null;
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
        2 => new GraphTree(2, 'Network <b>', false, true, '2026-02-01 00:00:00', 2, 2, 42, 42, 'operator', REVISION),
        3 => new GraphTree(3, 'Servers <i>', true, true, '2026-03-01 00:00:00', 1, 3, 42, 9, 'other <u>', REVISION),
        4 => new GraphTree(4, 'Spare', true, false, '0000-00-00 00:00:00', 1, 4, 5, 5, null, REVISION),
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
        refuse();
        $this->writes[] = ['save', ...$arguments];
        return new TreeSaved($arguments[1] ?? 8, $arguments[3] !== 1);
    });
    foreach (['lock', 'unlock', 'apply', 'move', 'sortByName'] as $method) {
        $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): void {
            refuse();
            $this->writes[] = [$method, ...$arguments];
        });
    }
    // A container service can be set only once, so routes reach the store through a delegate a test may retarget.
    $this->store = $store;
    $container->set(TreeStore::class, delegate(fn(): TreeStore => $this->store));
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/graphing/trees/new', '/graphing/trees/2/edit', '/graphing/trees/actions/delete?ids[]=2', '/graphing/trees/actions/unlock?ids[]=2'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, ['graph_tree' => FIELDS])->getStatusCode())->toBe($status, $path);
        }
        foreach (['/graphing/trees/2/lock', '/graphing/trees/2/unlock', '/graphing/trees/2/move/up', '/graphing/trees/sort/asc'] as $path) {
            expect(post($path, ['graph_tree_lock' => ['_token' => 'csrf-token'], 'graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('a tree outside the accounts tree permissions is neither shown nor changed', function (): void {
    $this->hidden = [2];
    $page = get('/graphing/trees/2/edit');
    expect($page->getStatusCode())->toBe(403)
        ->and((string) $page->getContent())->not->toContain('Network')
        ->and(post('/graphing/trees/2/edit', ['graph_tree' => FIELDS])->getStatusCode())->toBe(403);
    $confirm = get('/graphing/trees/actions/publish?ids[]=2&ids[]=4');
    expect($confirm->getStatusCode())->toBe(403)
        ->and((string) $confirm->getContent())->not->toContain('Spare');
    // A refused ID answers the same whether or not the tree exists.
    $this->hidden = [2, 9];
    expect(get('/graphing/trees/9/edit')->getStatusCode())->toBe(403)
        ->and(get('/graphing/trees/actions/publish?ids[]=9')->getStatusCode())->toBe(403);
    // A tree another account owns is not listed for a bulk action either.
    $this->hidden = [];
    expect(get('/graphing/trees/actions/delete?ids[]=4')->getStatusCode())->toBe(403);
    // The store refuses a write the same way when permissions change after the page opened.
    $this->failure = new TreeAccessDenied(false);
    expect(post('/graphing/trees/2/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode())->toBe(403)
        ->and(post('/graphing/trees/actions/publish?ids[]=2', ['graph_tree_action' => action([2])])->getStatusCode())->toBe(403)
        ->and(post('/graphing/trees/2/edit', ['graph_tree' => FIELDS])->getStatusCode())->toBe(403)
        ->and(post('/graphing/trees/2/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode())->toBe(403)
        ->and($this->writes)->toBe([])
        ->and($this->resorted)->toBe([], 'a refused save sorts nothing');
});

test('the editor shows the lock state and escapes stored text', function (): void {
    $response = get('/graphing/trees/3/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('Trees [edit: Servers &lt;i&gt;]')
        ->toContain('This tree has been locked for Editing on 2026-03-01 00:00:00 by other &lt;u&gt;.')
        ->toContain('To edit the tree, you must first unlock it and then lock it as yourself')
        ->not->toContain('<i>');
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($page))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
    // Locked by someone else: the settings are read-only and the only action releases the lock.
    expect($xpath->query('//form[@name="graph_tree"]//*[@disabled]')->length)->toBe(4)
        ->and($xpath->query('//form[@name="graph_tree"]//button')->length)->toBe(0)
        ->and($xpath->query('//form[@name="graph_tree_lock"]')->item(0)?->attributes?->getNamedItem('action')?->nodeValue)->toBe('/graphing/trees/3/unlock')
        ->and(trim((string) $xpath->query('//form[@name="graph_tree_lock"]/button')->item(0)?->textContent))->toBe('Finish Editing Tree');
    // The items open in the Symfony tree items editor.
    expect($xpath->query('//a[normalize-space()="Tree Items"]')->item(0)?->attributes?->getNamedItem('href')?->nodeValue)->toBe('/graphing/trees/3/items');

    $mine = (string) get('/graphing/trees/2/edit?saved=1')->getContent();
    expect($mine)->toContain('<output>Save Successful.</output>')
        ->not->toContain('you must first unlock it')
        ->toContain('<button type="submit">Save</button>')
        ->toMatch('/<option value="2" selected="selected">Alphabetic Ordering<\/option>/')
        ->not->toContain('Inherit Parent Sorting');

    // Tree 4 belongs to another account: no lock control and read-only settings.
    $unlocked = (string) get('/graphing/trees/4/edit')->getContent();
    expect($unlocked)->toContain('Only the owner of this tree or a user administrator can change it.')
        ->not->toContain('graph_tree_lock')
        ->not->toContain('<button type="submit">Save</button>');

    $new = (string) get('/graphing/trees/new')->getContent();
    expect($new)->toContain('Trees [new]')
        ->not->toContain('graph_tree[enabled]')
        ->not->toContain('graph_tree_lock');
    foreach (['/graphing/trees/9/edit', '/graphing/trees/0/edit', '/graphing/trees/999999/edit'] as $missing) {
        expect(get($missing)->getStatusCode())->toBe(404, $missing);
    }
    $this->readFails = true;
    expect(get('/graphing/trees/2/edit')->getStatusCode())->toBe(502);
});

test('invalid submissions are refused before the store', function (): void {
    $cases = [
        'missing token' => array_diff_key(FIELDS, ['_token' => true]),
        'extra field' => ['extra' => '1'] + FIELDS,
        'unlisted sorting' => ['sort_type' => '0'] + FIELDS,
        'array where a scalar is expected' => ['name' => ['x']] + FIELDS,
    ];
    foreach ($cases as $name => $fields) {
        expect(post('/graphing/trees/2/edit', ['graph_tree' => $fields])->getStatusCode())->toBe(422, $name);
    }
    // An untouched new form posts nothing but its token; the store's name check answers it.
    $this->failure = new \InvalidArgumentException('Enter a name for the tree.');
    $empty = post('/graphing/trees/new', ['graph_tree' => ['_token' => 'csrf-token']]);
    expect($empty->getStatusCode())->toBe(422)
        ->and((string) $empty->getContent())->toContain('Enter a name for the tree.')
        ->and(post('/graphing/trees/new', ['graph_tree' => ['enabled' => '1'] + FIELDS])->getStatusCode())->toBe(422)
        ->and(post('/graphing/trees/2/lock', ['graph_tree_lock' => []])->getStatusCode())->toBe(422);
    foreach (['', '1.5', '-1', '99999999999', 'x'] as $sequence) {
        $this->failure = null;
        expect(post('/graphing/trees/2/move/down', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => $sequence]])->getStatusCode())->toBe(422, $sequence);
    }
    expect(post('/graphing/trees/sort/asc', ['graph_tree_order' => ['sequence' => '1']])->getStatusCode())->toBe(422)
        ->and(get('/graphing/trees/2/lock')->getStatusCode())->toBe(405)
        ->and(get('/graphing/trees/sort/asc')->getStatusCode())->toBe(405)
        ->and(array_filter($this->writes, static fn(array $write): bool => $write[0] !== 'save'))->toBe([]);
});

test('refusals and uncertain outcomes keep their status', function (): void {
    foreach ([
        [new \InvalidArgumentException('The tree changed since you opened this form. Reload before saving.'), 409],
        [new \InvalidArgumentException('Lock the tree with Edit Tree before changing it.'), 409],
        [new \InvalidArgumentException('Another user has locked this tree. Unlock it before editing.'), 409],
        [new \InvalidArgumentException('Tree not found.'), 404],
        [new \RuntimeException('Trees must be changed on the primary collector.'), 502],
    ] as [$failure, $status]) {
        $this->failure = $failure;
        expect(post('/graphing/trees/2/edit', ['graph_tree' => FIELDS])->getStatusCode())->toBe($status, $failure->getMessage())
            ->and(post('/graphing/trees/2/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode())->toBe($status, $failure->getMessage())
            ->and(post('/graphing/trees/2/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode())->toBe($status, $failure->getMessage())
            ->and(post('/graphing/trees/actions/delete?ids[]=2', ['graph_tree_action' => action([2])])->getStatusCode())->toBe($status, $failure->getMessage());
    }
    // A saved tree whose branches could not be sorted reports that, not a failed save.
    $this->failure = null;
    $this->sortFails = true;
    $partial = post('/graphing/trees/2/edit', ['graph_tree' => FIELDS]);
    expect($partial->getStatusCode())->toBe(502)
        ->and((string) $partial->getContent())->toContain('The tree was saved, but its branches could not be sorted again.')
        ->and($this->writes)->toHaveCount(1);
});

test('valid submissions reach the store', function (): void {
    $saved = post('/graphing/trees/2/edit', ['graph_tree' => FIELDS]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/graphing/trees/2/edit?saved=1')
        ->and($this->writes[0])->toBe(['save', 42, 2, 'Network <b>', 2, true, REVISION])
        ->and($this->resorted)->toBe([2]);
    $created = post('/graphing/trees/new', ['graph_tree' => array_diff_key(['name' => ' New ', 'sort_type' => '1'] + FIELDS, ['enabled' => true, 'revision' => true])]);
    expect($created->headers->get('Location'))->toBe('/graphing/trees/8/edit?saved=1')
        ->and($this->writes[1])->toBe(['save', 42, null, ' New ', 1, false, null])
        ->and($this->resorted)->toBe([2], 'Manual ordering needs no sort.')
        ->and(post('/graphing/trees/2/edit', ['graph_tree' => array_diff_key(FIELDS, ['enabled' => true])])->getStatusCode())->toBe(303)
        ->and($this->writes[2][5])->toBeFalse();

    expect(post('/graphing/trees/3/unlock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->headers->get('Location'))->toBe('/graphing/trees/3/edit')
        ->and(post('/graphing/trees/4/lock', ['graph_tree_lock' => ['_token' => 'csrf-token']])->getStatusCode())->toBe(303);
    $moved = post('/graphing/trees/3/move/up', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '3']]);
    expect($moved->headers->get('Location'))->toBe('/graphing/trees?sort_column=sequence&sort_direction=ASC')
        ->and(post('/graphing/trees/2/move/down', ['graph_tree_order' => ['_token' => 'csrf-token', 'sequence' => '2']])->getStatusCode())->toBe(303)
        ->and(post('/graphing/trees/sort/desc', ['graph_tree_order' => ['_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and(array_slice($this->writes, 3))->toBe([['unlock', 42, 3], ['lock', 42, 4], ['move', 42, 3, -1, 3], ['move', 42, 2, 1, 2], ['sortByName', 42, true]]);
});

test('bulk actions confirm the selection then apply it', function (): void {
    $confirm = get('/graphing/trees/actions/delete?ids[]=3&ids[]=2&ids[]=3');
    expect($confirm->getStatusCode())->toBe(200);
    $page = (string) $confirm->getContent();
    expect($page)->toContain('Click Continue to delete the following Trees.')
        ->toContain('<li>Network &lt;b&gt;</li>')
        ->toContain('<li>Servers &lt;i&gt;</li>')
        ->toContain('action="/graphing/trees/actions/delete?ids%5B0%5D=2&amp;ids%5B1%5D=3"');
    foreach (['', '?ids=2', '?ids[]=0', '?ids[]=65536', '?ids[]=2x', '?ids[a]=2', '?' . http_build_query(['ids' => range(1, 101)])] as $query) {
        expect(get('/graphing/trees/actions/publish' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(get('/graphing/trees/actions/publish?ids[]=2&ids[]=9')->getStatusCode())->toBe(404)
        ->and(get('/graphing/trees/actions/rename?ids[]=2')->getStatusCode())->toBe(404);
    $this->readFails = true;
    expect(get('/graphing/trees/actions/publish?ids[]=2')->getStatusCode())->toBe(502);
    $this->readFails = false;

    foreach ([
        'another selection' => ['selection' => '[2,3]'] + action([2]),
        'missing token' => array_diff_key(action([2]), ['_token' => true]),
        'malformed revisions' => ['revisions' => '{'] + action([2]),
        'a revision that is not text' => ['revisions' => '{"2":2}'] + action([2]),
        'extra field' => ['extra' => '1'] + action([2]),
    ] as $name => $fields) {
        expect(post('/graphing/trees/actions/publish?ids[]=2', ['graph_tree_action' => $fields])->getStatusCode())->toBe(422, $name);
    }
    expect($this->writes)->toBe([]);
    foreach (TreeBulkOperation::cases() as $operation) {
        $applied = post('/graphing/trees/actions/' . $operation->value . '?ids[]=2&ids[]=3', ['graph_tree_action' => action([2, 3])]);
        expect($applied->headers->get('Location'))->toBe('/graphing/trees', $operation->value);
    }
    expect(array_slice($this->writes, 0, 1))->toBe([['apply', 42, TreeBulkOperation::Delete, [2, 3], [2 => REVISION, 3 => REVISION]]])
        ->and(array_column($this->writes, 2))->toBe([TreeBulkOperation::Delete, TreeBulkOperation::Publish, TreeBulkOperation::Unpublish, TreeBulkOperation::Unlock]);
});

test('only the owner or a user administrator may lock unlock or act on a tree', function (): void {
    // The real store over SQLite: tree 1 is owned by the administrator, tree 2 by account 7, who holds its lock.
    $database = TreeStoreFixture::database();
    $database->executeStatement("INSERT INTO user_auth VALUES (42, 'operator')");
    $database->executeStatement('INSERT INTO user_auth_realm VALUES (4, 42)');
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $access = $this->kernel->getContainer()->get('test.service_container')->get(TreeAccess::class);
    expect($access)->toBeInstanceOf(TreeAccess::class);
    $store = new DbalTreeStore($database, $access, $this->createMock(AuditTrail::class), $configuration);
    $this->store = $store;
    $state = static fn(): array => $database->fetchAllAssociative('SELECT id, enabled, locked, locked_date, modified_by, last_modified FROM graph_tree ORDER BY id');
    $lock = ['graph_tree_lock' => ['_token' => 'csrf-token']];

    // Account 42 has the Trees realm but neither owns these trees nor holds User Management.
    $before = $state();
    $page = (string) get('/graphing/trees/1/edit')->getContent();
    expect($page)->not->toInclude('graph_tree_lock', 'no lock control for a non-manager')
        ->toContain('Only the owner of this tree or a user administrator can change it.')
        ->not->toContain('<button type="submit">')
        ->and(post('/graphing/trees/1/lock', $lock)->getStatusCode())->toBe(403)
        ->and(post('/graphing/trees/2/unlock', $lock)->getStatusCode())->toBe(403)
        ->and(get('/graphing/trees/actions/unlock?ids[]=2')->getStatusCode())->toBe(403);
    $revision = (string) $store->find(2)?->revision;
    $fields = ['selection' => '[2]', 'revisions' => json_encode(['2' => $revision], JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
    expect(post('/graphing/trees/actions/unlock?ids[]=2', ['graph_tree_action' => $fields])->getStatusCode())->toBe(403)
        ->and($state())->toBe($before, 'a refused lock change writes nothing');

    // Once account 42 owns tree 1 the same requests are admitted.
    $database->executeStatement('UPDATE graph_tree SET user_id = 42 WHERE id = 1');
    expect((string) get('/graphing/trees/1/edit')->getContent())->toContain('action="/graphing/trees/1/lock"')
        ->and(post('/graphing/trees/1/lock', $lock)->getStatusCode())->toBe(303)
        ->and(array_map('strval', array_values((array) $database->fetchAssociative('SELECT locked, modified_by FROM graph_tree WHERE id = 1'))))->toBe(['1', '42'])
        ->and(post('/graphing/trees/1/unlock', $lock)->getStatusCode())->toBe(303)
        ->and((string) $database->fetchOne('SELECT locked FROM graph_tree WHERE id = 1'))->toBe('0');
    $database->executeStatement('UPDATE graph_tree SET locked = 1 WHERE id = 1');
    $revision = (string) $store->find(1)?->revision;
    $fields = ['selection' => '[1]', 'revisions' => json_encode(['1' => $revision], JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
    expect(post('/graphing/trees/actions/unlock?ids[]=1', ['graph_tree_action' => $fields])->getStatusCode())->toBe(303)
        ->and((string) $database->fetchOne('SELECT locked FROM graph_tree WHERE id = 1'))->toBe('0');
});

/**
 * @param list<int> $ids
 * @return array<string, string>
 */
function action(array $ids): array
{
    return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys(array_map('strval', $ids), REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), '_token' => 'csrf-token'];
}

/** @param \Closure(): TreeStore $target */
function delegate(\Closure $target): TreeStore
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

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $body */
function post(string $uri, array $body): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => 'http://localhost']));
}

function refuse(): void
{
    if (test()->failure !== null) {
        throw test()->failure;
    }
}
