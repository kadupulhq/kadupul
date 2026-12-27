<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportRoutes;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Kadupul\Reporting\Application\Port\ReportEngine;
use Kadupul\Reporting\Application\Port\ReportSettings;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Legacy\LegacyReportEngine;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportManagementCatalog;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportStore;
use Kadupul\Tests\ReportSchema;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

// The report routes through the kernel, the firewall and the real realm and
// resource voters, with the real DbalReportStore on SQLite. The voters' ports
// apply the legacy rules: realm 21 manages every report and realm 22 its own.
// The legacy worker is replaced by a recording engine.

const REAL_ENGINE_CASE = 'the real engine runs the item save within the worker contract';
const USER = 7;
const OTHER = 8;

beforeEach(function (): void {
    $this->actor = null;
    $this->realms = [22];
    $this->engineCalls = [];
    $this->rejected = [];
    $this->hidden = null;
    $this->workers = [];
    $this->manageChecks = 0;
    $this->failing = [];
    $this->storeFaults = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->database = ReportSchema::connection();
    $this->database->insert('user_auth', ['id' => USER, 'username' => 'user']);
    $this->database->insert('user_auth', ['id' => OTHER, 'username' => 'other']);
    $this->own = ReportSchema::report($this->database, USER, 'Mine <b>', ['enabled' => 'on', 'intrvl' => 1, 'count' => 1, 'attachment_type' => 1, 'font_size' => 16, 'alignment' => 1, 'graph_columns' => 1, 'graph_width' => 300, 'graph_height' => 125]);
    $this->foreign = ReportSchema::report($this->database, OTHER, 'Theirs', ['enabled' => 'on']);
    $this->actor = new Actor(USER, 'user');

    $identity = $this->createStub(AuthenticatedAccess::class);
    $identity->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(AuthenticatedAccess::class, $identity);
    $realms = $this->createStub(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $this->actor?->id === $actor && in_array($realm, $this->realms, true));
    $container->set(RealmAccessChecker::class, $realms);
    $resources = $this->createStub(ResourceAccess::class);
    $resources->method('canManageReport')->willReturnCallback(function (int $actor, int $owner): bool {
        $this->manageChecks++;
        return in_array(21, $this->realms, true) || (in_array(22, $this->realms, true) && $actor === $owner);
    });
    $container->set(ResourceAccess::class, $resources);
    // The real store; a fault runs first only where a test injects one.
    $real = new DbalReportStore($this->database);
    $store = $this->createStub(ReportStore::class);
    foreach ((new \ReflectionClass(ReportStore::class))->getMethods() as $method) {
        $name = $method->getName();
        $store->method($name)->willReturnCallback(function (mixed ...$arguments) use ($real, $name): mixed {
            if (isset($this->storeFaults[$name])) {
                ($this->storeFaults[$name])(...$arguments);
            }
            return $real->{$name}(...$arguments);
        });
    }
    $container->set(ReportStore::class, $store);
    $container->set(DbalReportManagementCatalog::class, new DbalReportManagementCatalog($this->database));

    $settings = $this->createStub(ReportSettings::class);
    $settings->method('pollerInterval')->willReturn(300);
    $settings->method('defaults')->willReturnCallback(fn(): array => available('defaults', ['from_name' => 'Ops', 'from_email' => 'ops@example.test', 'attachment_type' => 1]));
    $settings->method('formatFiles')->willReturnCallback(fn(): array => available('formatFiles', ['default.format' => 'Default', 'literal.format' => 'Report Name']));
    $settings->method('attachmentTypes')->willReturn([1 => 'Inline PNG Image', 3 => 'Attached PNG Image']);
    $container->set(ReportSettings::class, $settings);

    $engine = $this->createStub(ReportEngine::class);
    $engine->method('preview')->willReturnCallback(function (ReportScope $scope, int $actor, int $id): string {
        available('preview');
        $this->engineCalls[] = ['preview', [$scope, $actor, $id]];
        return '<html><body><script>alert(1)</script>Preview</body></html>';
    });
    $engine->method('events')->willReturnCallback(function (ReportScope $scope, int $actor, int $id): array {
        available('events');
        $this->engineCalls[] = ['events', [$scope, $actor, $id]];
        return ['2026-12-07 08:00:00 - Monday'];
    });
    $engine->method('send')->willReturnCallback(function (ReportScope $scope, int $actor, array $ids): array {
        available('send');
        $this->engineCalls[] = ['send', [$scope, $actor, $ids]];
        return array_map(static fn(int $id): array => ['report' => $id, 'sent' => $id === 1, 'message' => $id === 1 ? "Report 'Mine <b>' Sent Successfully" : 'not-owner'], $ids);
    });
    $engine->method('itemChoices')->willReturnCallback(function (ReportScope $scope, int $actor, int $tree, array $selected): array {
        available('itemChoices');
        $this->engineCalls[] = ['itemChoices', [$tree, $selected]];
        return ['tree_id' => $tree > 0 ? $tree : 5, 'trees' => [5 => 'Allowed tree'], 'branches' => $tree === 5 || $tree === 0 ? [6 => 'Allowed branch'] : [],
            'sites' => [2 => 'Site'], 'device_templates' => [3 => 'Template'],
            'labels' => ['host_id' => $selected['host_id'] === 40 ? '#40' : 'Any', 'graph_template_id' => 'Any', 'local_graph_id' => 'None']];
    });
    $engine->method('rejectedItemFields')->willReturnCallback(function (ReportScope $scope, int $actor, array $ids): array {
        available('rejectedItemFields');
        $this->engineCalls[] = ['rejectedItemFields', $ids];
        return array_values(array_intersect($this->rejected, array_keys($ids)));
    });
    $engine->method('hiddenItemFields')->willReturnCallback(function (ReportScope $scope, int $actor, int $report): array {
        available('hiddenItemFields');
        $this->engineCalls[] = ['hiddenItemFields', $report];
        return $this->hidden ?? array_fill_keys(array_map(intval(...), $this->database->fetchFirstColumn('SELECT id FROM reports_items WHERE report_id = ?', [$report])), []);
    });
    $engine->method('options')->willReturnCallback(function (ReportScope $scope, int $actor, string $kind, string $term, array $filters): array {
        available('options');
        $this->engineCalls[] = ['options', [$kind, $term, $filters]];
        return [['id' => 4, 'label' => 'core <1>']];
    });
    $container->set(ReportEngine::class, $this->getPrintableTestCaseMethodName() === REAL_ENGINE_CASE ? realEngine($container->get('request_stack')) : $engine);
    // Theme and locale settings come from an empty settings table.
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $installation = $this->createStub(DatabaseConnection::class);
    $installation->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $installation);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before any read or write', function (): void {
    $before = snapshot();
    $paths = ['/reports/user', '/reports/user/new', '/reports/user/1', '/reports/user/1/preview', '/reports/user/1/items/new',
        '/reports/user/options/hosts', '/reports/user/action/delete?ids[]=1', '/reports/user/legacy?action=edit&id=1'];
    foreach ([[null, [22], 401], [new Actor(USER, 'user'), [], 403], [new Actor(USER, 'user'), [21], 403]] as [$actor, $realms, $status]) {
        $this->actor = $actor;
        $this->realms = $realms;
        foreach ($paths as $path) {
            $response = get($path);
            expect($response->getStatusCode())->toBe($status, $path)
                ->and((string) $response->headers->get('Cache-Control'))->toInclude('no-store', $path);
        }
        foreach (['/reports/user/1/send' => ['report_action' => ['selection' => '1', '_token' => 'csrf-token']],
            '/reports/user/action/delete' => ['report_action' => ['selection' => '1', '_token' => 'csrf-token']],
            '/reports/user/1/items/1/remove' => ['_token' => 'csrf-token']] as $path => $fields) {
            expect(post($path, $fields)->getStatusCode())->toBe($status, $path);
        }
    }
    // The admin page needs realm 21 even for the owner.
    $this->actor = new Actor(USER, 'user');
    $this->realms = [22];
    expect(get('/reports/admin/' . $this->own)->getStatusCode())->toBe(403);
    // As in include/auth.php, the Console admin realm (1) does not stand in for realm 21.
    $this->realms = [1, 22];
    expect(get('/reports/admin')->getStatusCode())->toBe(403)
        ->and(get('/reports/admin/' . $this->own)->getStatusCode())->toBe(403)
        ->and($this->engineCalls)->toBe([])
        ->and(snapshot())->toBe($before);
});

test('the user page acts only on the actors own reports', function (): void {
    $list = (string) get('/reports/user')->getContent();
    expect($list)->toContain('Mine &lt;b&gt;')
        ->not->toContain('Theirs')
        ->and(get('/reports/user/' . $this->own)->getStatusCode())->toBe(200)
        ->and(get('/reports/user/999')->getStatusCode())->toBe(404);
    $before = snapshot();
    foreach (['', '?tab=items', '?tab=events', '/preview', '/items/new'] as $suffix) {
        expect(get('/reports/user/' . $this->foreign . $suffix)->getStatusCode())->toBe(403, $suffix);
    }
    $revision = revision($this->foreign);
    expect(post('/reports/user/' . $this->foreign, ['report' => details('Stolen', $revision)])->getStatusCode())->toBe(403)
        ->and(post('/reports/user/' . $this->foreign . '/send', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode())->toBe(403);
    // A bulk action keeps only the reports the actor may manage, and refuses when none remain.
    expect(post('/reports/user/action/delete', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode())->toBe(403)
        ->and(get('/reports/user/action/delete?ids[]=' . $this->foreign)->getStatusCode())->toBe(403);
    // Take Ownership needs realm 21.
    expect(get('/reports/user/action/own?ids[]=' . $this->own)->getStatusCode())->toBe(403)
        ->and(post('/reports/user/action/own', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode())->toBe(403)
        ->and(snapshot())->toBe($before)
        ->and($this->engineCalls)->toBe([]);

    $confirm = (string) get('/reports/user/action/disable?ids[]=' . $this->own . '&ids[]=' . $this->foreign)->getContent();
    expect($confirm)->toContain('Mine &lt;b&gt;')
        ->not->toContain('Theirs');
    $done = post('/reports/user/action/disable', ['report_action' => ['selection' => $this->own . ',' . $this->foreign, '_token' => 'csrf-token']]);
    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toBe('/reports/user?done=disable')
        ->and([column($this->own, 'enabled'), column($this->foreign, 'enabled')])->toBe(['', 'on']);
});

test('the admin page manages every report and may take ownership', function (): void {
    $this->realms = [21];
    $list = (string) get('/reports/admin')->getContent();
    expect($list)->toContain('Theirs')
        ->toContain('value="own"')
        ->and(get('/reports/admin/' . $this->foreign . '?tab=items')->getStatusCode())->toBe(200);
    $saved = post('/reports/admin/' . $this->foreign, ['report' => details('Renamed', revision($this->foreign))]);
    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent());
    // An administrator's save keeps the owner.
    expect([column($this->foreign, 'name'), column($this->foreign, 'user_id')])->toBe(['Renamed', (string) OTHER])
        ->and(post('/reports/admin/action/own', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and(column($this->foreign, 'user_id'))->toBe((string) USER);
});

test('a bulk action decides ownership once per kind of owner', function (): void {
    $ids = [];
    for ($n = 0; $n < 1000; $n++) {
        $ids[] = ReportSchema::report($this->database, $n % 3 === 0 ? USER : OTHER + $n, 'Bulk ' . $n, ['enabled' => 'on']);
    }
    $this->manageChecks = 0;
    expect(post('/reports/user/action/disable', ['report_action' => ['selection' => implode(',', $ids), '_token' => 'csrf-token']])->getStatusCode())->toBe(303);
    // One check for the actor's own reports and one for everyone else's, not one per report.
    expect($this->manageChecks)->toBe(2)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = ''"))->toBe(334)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = 'on'"))->toBe(666);

    $this->realms = [21];
    $this->manageChecks = 0;
    expect(post('/reports/admin/action/disable', ['report_action' => ['selection' => implode(',', $ids), '_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and($this->manageChecks)->toBeLessThanOrEqual(2)
        ->and((int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = ''"))->toBe(1000);
});

test('details validate csrf input and the opened revision', function (): void {
    $path = '/reports/user/' . $this->own;
    $page = (string) get($path)->getContent();
    expect($page)->toContain('name="report[revision]"');
    $revision = revision($this->own);
    $before = snapshot();
    expect(post($path, ['report' => array_diff_key(details('X', $revision), ['_token' => true])])->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => details('X', $revision)], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => ['name' => ''] + details('X', $revision)])->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => ['subject' => str_repeat('s', 65)] + details('X', $revision)])->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => ['attachment_type' => '99'] + details('X', $revision)])->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => ['name' => str_repeat('n', 100)] + details('X', $revision)])->getStatusCode())->toBe(422);
    foreach (['subject', 'from_name', 'from_email'] as $header) {
        expect(post($path, ['report' => [$header => "a\r\nBcc: b@example.test"] + details('X', $revision)])->getStatusCode())->toBe(422, $header);
    }
    expect(post($path, ['report' => ['bcc' => str_repeat('b', 65536)] + details('X', $revision)])->getStatusCode())->toBe(422)
        ->and(post($path, ['report' => details('X', $revision) + ['user_id' => '8']])->getStatusCode())->toBe(422)
        ->and(post($path, ['other' => []])->getStatusCode())->toBe(400)
        ->and(get($path . '?tab=secrets')->getStatusCode())->toBe(400)
        ->and(snapshot())->toBe($before);

    $saved = post($path, ['report' => details('Renamed', $revision)]);
    expect($saved->getStatusCode())->toBe(303)
        ->and((string) $saved->headers->get('Location'))->toStartWith($path . '?')
        ->and([column($this->own, 'name'), column($this->own, 'subject')])->toBe(['Renamed', 'Renamed']);
    // Recipient lists may fill the TEXT column, as legacy stored them.
    $recipients = implode(',', array_map(static fn(int $n): string => 'person' . $n . '@example.test', range(1, 40)));
    expect(strlen($recipients))->toBeGreaterThan(255);
    $long = post($path, ['report' => ['email' => $recipients, 'bcc' => $recipients] + details('Renamed', revision($this->own))]);
    expect($long->getStatusCode())->toBe(303, (string) $long->getContent())
        ->and(column($this->own, 'bcc'))->toBe($recipients)
        ->and(post($path, ['report' => details('Renamed', revision($this->own))])->getStatusCode())->toBe(303);
    // The same form again carries a stale revision.
    $stale = post($path, ['report' => details('Lost', $revision)]);
    expect($stale->getStatusCode())->toBe(409)
        ->and(column($this->own, 'name'))->toBe('Renamed');

    $created = post('/reports/user/new', ['report' => details('Created', '')]);
    expect($created->getStatusCode())->toBe(303)
        ->and((string) $this->database->fetchOne("SELECT user_id FROM reports WHERE name = 'Created'"))->toBe((string) USER);
});

test('item saves accept only ids the actor may pick', function (): void {
    $base = '/reports/user/' . $this->own . '/items/';
    // A query tree the actor may not see is refused before anything renders.
    expect(get($base . 'new?tree_id=77')->getStatusCode())->toBe(400)
        ->and(get($base . 'new?tree_id=x')->getStatusCode())->toBe(400)
        ->and(get($base . 'new?tree_id=5')->getStatusCode())->toBe(200);

    $before = snapshot();
    $this->rejected = ['host_id'];
    $refused = post($base . 'new', ['report_item' => item(['host_id' => '40'])]);
    expect($refused->getStatusCode())->toBe(422)
        ->and(snapshot())->toBe($before)
        ->and(end($this->engineCalls))->toBe(['rejectedItemFields', ['tree_id' => 5, 'host_id' => 40]]);

    $this->rejected = [];
    $created = post($base . 'new', ['report_item' => item(['host_id' => '41', 'item_type' => '1', 'item_text' => 'dropped'])]);
    expect($created->getStatusCode())->toBe(303);
    $id = (int) $this->database->fetchOne('SELECT MAX(id) FROM reports_items');
    expect([(string) $this->database->fetchOne('SELECT host_id FROM reports_items WHERE id = ?', [$id]), $this->database->fetchOne('SELECT item_text FROM reports_items WHERE id = ?', [$id])])->toBe(['41', '']);

    // A stored id the actor can no longer see is kept unchanged without a check, and its name is not shown.
    $this->database->update('reports_items', ['host_id' => 40], ['id' => $id]);
    $this->rejected = ['host_id'];
    $page = (string) get($base . $id)->getContent();
    expect($page)->toContain('value="#40"');
    $this->engineCalls = [];
    $kept = post($base . $id, ['report_item' => item(['host_id' => '40', 'revision' => itemRevision($id)])]);
    expect($kept->getStatusCode())->toBe(303, (string) $kept->getContent())
        ->and(array_filter($this->engineCalls, static fn(array $call): bool => $call[0] === 'rejectedItemFields'))->toBe([]);

    // A branch-only change is checked against the tree it is saved under; that unchanged tree is not itself re-judged.
    $this->rejected = ['tree_id'];
    $branch = post($base . $id, ['report_item' => item(['host_id' => '40', 'branch_id' => '6', 'revision' => itemRevision($id)])]);
    expect($branch->getStatusCode())->toBe(303, (string) $branch->getContent())
        ->and(end($this->engineCalls))->toBe(['rejectedItemFields', ['branch_id' => 6, 'tree_id' => 5]])
        ->and((string) $this->database->fetchOne('SELECT branch_id FROM reports_items WHERE id = ?', [$id]))->toBe('6');

    // A new tree re-checks the branch kept from the old one.
    $this->database->update('reports_items', ['tree_id' => 9], ['id' => $id]);
    $this->rejected = ['branch_id'];
    $before = snapshot();
    $moved = post($base . $id . '?tree_id=5', ['report_item' => item(['host_id' => '40', 'branch_id' => '6', 'revision' => itemRevision($id)])]);
    expect($moved->getStatusCode())->toBe(422)
        ->and(end($this->engineCalls))->toBe(['rejectedItemFields', ['tree_id' => 5, 'branch_id' => 6]])
        ->and(snapshot())->toBe($before);

    $stale = post($base . $id, ['report_item' => item(['host_id' => '40', 'revision' => str_repeat('a', 64)])]);
    expect($stale->getStatusCode())->toBe(409)
        ->and(get($base . '999')->getStatusCode())->toBe(404);
});

test('the items tab shows only names the actor may see', function (): void {
    $this->database->insert('host', ['id' => 40, 'description' => 'Hidden device']);
    $this->database->insert('host', ['id' => 41, 'description' => 'Open <b>device</b>']);
    $this->database->insert('graph_tree', ['id' => 9, 'name' => 'Hidden tree']);
    $this->database->insert('graph_tree_items', ['id' => 19, 'title' => 'Hidden branch']);
    $this->database->insert('graph_templates_graph', ['id' => 1, 'local_graph_id' => 30, 'title_cache' => 'Hidden graph']);
    $hiddenDevice = ReportSchema::item($this->database, $this->own, 1, ['item_type' => 5, 'host_id' => 40, 'graph_template_id' => -1]);
    $openDevice = ReportSchema::item($this->database, $this->own, 2, ['item_type' => 5, 'host_id' => 41, 'graph_template_id' => -1]);
    ReportSchema::item($this->database, $this->own, 3, ['item_type' => 3, 'tree_id' => 9, 'branch_id' => 19]);
    $graph = ReportSchema::item($this->database, $this->own, 4, ['item_type' => 1, 'local_graph_id' => 30]);
    $tree = (int) $this->database->fetchOne('SELECT id FROM reports_items WHERE tree_id = 9');

    $this->hidden = [$hiddenDevice => ['host_id'], $openDevice => [], $tree => ['tree_id', 'branch_id']];
    $page = (string) get('/reports/user/' . $this->own . '?tab=items')->getContent();
    expect(end($this->engineCalls))->toBe(['hiddenItemFields', $this->own])
        ->and($page)->toContain('Device: #40');
    // Stored names are untrusted; the native list escaped them too.
    expect($page)->toContain('Device: Open &lt;b&gt;device&lt;/b&gt;')
        ->not->toContain('<b>device')
        ->toContain('Tree: #9, Branch: #19');
    // The graph item was not covered by the check, so its name stays hidden too.
    expect($page)->toContain('Graph: #30');
    foreach (['Hidden device', 'Hidden tree', 'Hidden branch', 'Hidden graph'] as $name) {
        expect($page)->not->toContain($name);
    }
    expect($graph)->toBeGreaterThan(0);
});

test('a duplicate name that would not fit is refused without writing', function (): void {
    $before = snapshot();
    $refused = post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name>' . str_repeat('x', 100), '_token' => 'csrf-token']]);
    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $refused->getContent())->toContain('This value is too long. It should have 100 characters or less.')
        ->and(snapshot())->toBe($before);

    $copied = post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name> (1)', '_token' => 'csrf-token']]);
    expect($copied->getStatusCode())->toBe(303);
});

// The item form runs the real engine against a runner that holds the
// BrowserWorkerRunner contract: read mode only on GET/HEAD, mutation mode
// only on POST. Saving an item re-reads its choices and checks its ids
// while handling the POST, which a stubbed engine never exercised.
test(REAL_ENGINE_CASE, function (): void {
    $base = '/reports/user/' . $this->own . '/items/';
    expect(get($base . 'new')->getStatusCode())->toBe(200);
    $saved = post($base . 'new', ['report_item' => item(['item_type' => '3', 'branch_id' => '6'])]);
    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent())
        ->and($this->workers)->toBe([['GET', 'choices', BrowserWorkerMode::Read], ['POST', 'choices', BrowserWorkerMode::Mutation], ['POST', 'check', BrowserWorkerMode::Mutation]])
        ->and((string) $this->database->fetchOne('SELECT branch_id FROM reports_items WHERE report_id = ? ORDER BY id DESC', [$this->own]))->toBe('6');
});

test('item operations need post and the token', function (): void {
    $first = ReportSchema::item($this->database, $this->own, 1);
    $second = ReportSchema::item($this->database, $this->own, 2);
    $path = '/reports/user/' . $this->own . '/items/' . $second . '/up';
    expect(get($path)->getStatusCode())->toBe(405)
        ->and(post($path, [])->getStatusCode())->toBe(400)
        ->and(post($path, ['_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode())->toBe(400)
        ->and(items())->toBe([$first, $second])
        ->and(post($path, ['_token' => 'csrf-token'])->getStatusCode())->toBe(303)
        ->and(items())->toBe([$second, $first])
        ->and(post('/reports/user/' . $this->own . '/items/999/remove', ['_token' => 'csrf-token'])->getStatusCode())->toBe(404)
        ->and(post('/reports/user/' . $this->own . '/items/' . $first . '/remove', ['_token' => 'csrf-token'])->getStatusCode())->toBe(303);
    expect(items())->toBe([$second]);
});

test('send reports each outcome as the mailer returned it', function (): void {
    expect($this->own)->toBe(1)
        ->and(post('/reports/user/1/send', ['report_action' => ['selection' => '1']])->getStatusCode())->toBe(400)
        ->and(post('/reports/user/1/send', ['report_action' => ['selection' => '2', '_token' => 'csrf-token']])->getStatusCode())->toBe(400)
        ->and(post('/reports/user/action/send', ['report_action' => ['selection' => implode(',', array_fill(0, 1001, '1')), '_token' => 'csrf-token']])->getStatusCode())->toBe(400)
        ->and(post('/reports/user/action/send', ['report_action' => ['selection' => '1,,2', '_token' => 'csrf-token']])->getStatusCode())->toBe(400)
        ->and($this->engineCalls)->toBe([]);
    $sent = (string) post('/reports/user/1/send', ['report_action' => ['selection' => '1', '_token' => 'csrf-token']])->getContent();
    expect($sent)->toContain('class="textInfo">Report &#039;Mine &lt;b&gt;&#039; Sent Successfully');
    $this->realms = [21];
    $bulk = (string) post('/reports/admin/action/send', ['report_action' => ['selection' => '1,2', '_token' => 'csrf-token']])->getContent();
    expect($bulk)->toContain('only its owner can send it now')
        ->and(end($this->engineCalls))->toBe(['send', [ReportScope::Admin, USER, [1, 2]]]);
});

test('options preview and events come from the engine for the actor', function (): void {
    expect(get('/reports/user/options/hosts?site_id=1;DROP')->getStatusCode())->toBe(400)
        ->and(get('/reports/user/options/hosts?other=1')->getStatusCode())->toBe(400);
    $options = get('/reports/user/options/graphs?term=co&host_id=4&site_id=-1');
    expect(json_decode((string) $options->getContent(), true))->toBe([['id' => 4, 'label' => 'core <1>']])
        ->and(end($this->engineCalls))->toBe(['options', ['graphs', 'co', ['site_id' => -1, 'host_id' => 4, 'host_template_id' => 0, 'graph_template_id' => 0, 'tree_id' => 0]]]);

    $preview = get('/reports/user/1/preview');
    expect((string) $preview->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and((string) $preview->headers->get('Content-Security-Policy'))->toContain('sandbox')
        ->and($preview->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN');
    // Every other page, and a refused preview, keeps the global policy.
    expect(get('/reports/user/1')->headers->get('X-Frame-Options'))->toBe('DENY');
    $refused = get('/reports/user/' . $this->foreign . '/preview');
    expect([$refused->getStatusCode(), $refused->headers->get('X-Frame-Options')])->toBe([403, 'DENY'])
        ->and((string) $refused->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    $tab = (string) get('/reports/user/1?tab=preview')->getContent();
    expect($tab)->toContain('sandbox="allow-same-origin"')
        ->not->toContain('alert(1)');
    $events = \Dom\HTMLDocument::createFromString((string) get('/reports/user/1?tab=events')->getContent(), LIBXML_NOERROR);
    $table = $events->querySelector('#report-edit table');
    expect($table)->not->toBeNull();
    // A one-column table still names its column for assistive technology.
    expect(array_map(static fn(\Dom\Element $th): string => $th->textContent, iterator_to_array($table->querySelectorAll('thead th[scope="col"]'))))->toBe(['Next Timestamp for Sending Mail Report'])
        ->and(array_map(static fn(\Dom\Element $td): string => $td->textContent, iterator_to_array($table->querySelectorAll('tbody td'))))->toBe(['2026-12-07 08:00:00 - Monday']);
});

test('legacy entry points redirect without changing anything', function (): void {
    $before = snapshot();
    $legacy = '/reports/user/legacy';
    expect(get($legacy)->headers->get('Location'))->toBe('/reports/user')
        ->and(get($legacy . '?action=edit&id=1&tab=items')->headers->get('Location'))->toBe('/reports/user/1?tab=items')
        ->and(get($legacy . '?action=edit&id=')->headers->get('Location'))->toBe('/reports/user/new')
        ->and(get($legacy . '?action=item_edit&id=1&item_id=')->headers->get('Location'))->toBe('/reports/user/1/items/new');
    foreach (['action=actions&drp_action=99&selected_items=1', 'action=item_remove&id=1&item_id=1', 'action=send&id=1', 'action=edit&id=x', 'action[]=edit'] as $query) {
        expect(get($legacy . '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(post($legacy, ['action' => 'actions', 'drp_action' => '99', 'selected_items' => '1'])->getStatusCode())->toBe(409)
        ->and(snapshot())->toBe($before)
        ->and($this->engineCalls)->toBe([]);
});

// Carries over the native controllers' rules: no mutation runs on GET on either page,
// and a mutation returns to the page it came from.
test('mutations need post and stay on their page in both scopes', function (): void {
    $this->realms = [21, 22];
    $first = ReportSchema::item($this->database, $this->own, 1);
    $second = ReportSchema::item($this->database, $this->own, 2);
    $before = snapshot();
    foreach (['admin', 'user'] as $scope) {
        expect(get('/reports/' . $scope . '/' . $this->own . '/send')->getStatusCode())->toBe(405, $scope);
        foreach (['up', 'down', 'remove'] as $operation) {
            expect(get('/reports/' . $scope . '/' . $this->own . '/items/' . $second . '/' . $operation)->getStatusCode())->toBe(405, $scope . ' ' . $operation);
        }
        // A GET of a bulk action only asks for confirmation.
        foreach (['send', 'duplicate', 'enable', 'disable', 'delete', 'own'] as $operation) {
            expect(get('/reports/' . $scope . '/action/' . $operation . '?ids[]=' . $this->own)->getStatusCode())->toBe(200, $scope . ' ' . $operation);
        }
        // The native mutation actions, bookmarked or linked, change nothing.
        foreach (['save', 'send', 'ajax_dnd', 'actions', 'item_movedown', 'item_moveup', 'item_remove'] as $action) {
            $query = http_build_query(['action' => $action, 'id' => $this->own, 'item_id' => $second, 'drp_action' => '1', 'selected_items' => (string) $this->own]);
            expect(get('/reports/' . $scope . '/legacy?' . $query)->getStatusCode())->toBe(400, $scope . ' ' . $action);
        }
    }
    expect(snapshot())->toBe($before)
        ->and(array_filter($this->engineCalls, static fn(array $call): bool => $call[0] === 'send'))->toBe([]);

    foreach (['admin', 'user'] as $scope) {
        // Up on one page and down on the other puts the items back.
        $moved = post('/reports/' . $scope . '/' . $this->own . '/items/' . $second . '/' . ($scope === 'admin' ? 'up' : 'down'), ['_token' => 'csrf-token']);
        expect($moved->getStatusCode())->toBe(303, $scope)
            ->and($moved->headers->get('Location'))->toBe('/reports/' . $scope . '/' . $this->own . '?tab=items');
        $done = post('/reports/' . $scope . '/action/disable', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']]);
        expect($done->headers->get('Location'))->toBe('/reports/' . $scope . '?done=disable');
    }
    expect(items())->toBe([$first, $second]);
});

test('subdirectory installs keep links and redirects below their path', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/reports/user/1?tab=items', server: $server))->getContent();
    expect($page)->toContain('href="/cacti/app.php/reports/user/1/items/new"')
        ->toContain('action="/cacti/app.php/reports/user/1/send"');
    $saved = $this->kernel->handle(Request::create('/cacti/app.php/reports/user/1', 'POST', ['report' => details('Moved', revision(1))], server: $server));
    expect((string) $saved->headers->get('Location'))->toStartWith('/cacti/app.php/reports/user/1?');
    $forwarded = LegacyPageForwarder::request(Request::create('/cacti/reports_user.php?action=edit&id=1', server: ['SCRIPT_NAME' => '/cacti/reports_user.php', 'SCRIPT_FILENAME' => '/srv/cacti/reports_user.php']), '/srv/cacti', '/reports/user/legacy');
    expect($this->kernel->handle($forwarded)->headers->get('Location'))->toBe('/cacti/app.php/reports/user/1');
});

test('pages follow the users french preference but not stored text', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-FR');
    $container->set(LocalePreference::class, $preference);
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn([]);
    $container->set(LegacyConfiguration::class, $configuration);
    $html = (string) $this->kernel->handle(Request::create('/reports/user/1', cookies: ['Cacti' => 'fixture']))->getContent();
    expect($html)->toContain('<html lang="fr">')
        ->toContain('Nom du rapport')
        ->toContain('>gauche</option>')
        ->toContain('>Report Name</option>')
        ->toContain('Mine &lt;b&gt;');
    $denied = $this->kernel->handle(Request::create('/reports/user/' . $this->foreign, cookies: ['Cacti' => 'fixture']));
    expect($denied->getContent())->toBe('Accès refusé.');
});

test('a malformed list query is 400 and an unreadable list is 502', function (): void {
    foreach (['/reports/user?rows=7', '/reports/user?other=1', '/reports/user?filter[]=x'] as $path) {
        expect([get($path)->getStatusCode(), get($path)->getContent()])->toBe([400, 'Invalid report selection.'], $path);
    }
    // A finished bulk action reports back through done=, which is not a filter.
    expect(get('/reports/user?done=disable&rows=10')->getStatusCode())->toBe(200);
    // The owner names come from user_auth, which nothing else here reads.
    $this->database->executeStatement('DROP TABLE user_auth');
    $unreadable = get('/reports/user');
    expect([$unreadable->getStatusCode(), $unreadable->getContent()])->toBe([502, 'Unable to load this list. Reload before retrying.']);
});

test('an unavailable worker or setting is a 502 and nothing is written', function (): void {
    $base = '/reports/user/' . $this->own;
    $item = ReportSchema::item($this->database, $this->own, 1);
    $before = snapshot();
    $load = 'Unable to load the report. Reload before retrying.';
    $this->failing = ['defaults'];
    expect(outcome(get('/reports/user/new')))->toBe([502, $load]);
    $this->failing = ['formatFiles'];
    expect(outcome(get('/reports/user/new')))->toBe([502, $load])
        ->and(outcome(get($base)))->toBe([502, $load])
        ->and(outcome(post($base, ['report' => details('Renamed', revision($this->own))])))->toBe([502, $load]);

    $this->failing = ['hiddenItemFields', 'events', 'preview', 'itemChoices'];
    foreach ([$base . '?tab=items', $base . '?tab=events', $base . '/preview', $base . '/items/new', $base . '/items/' . $item] as $path) {
        expect(outcome(get($path)))->toBe([502, $load], $path);
    }
    expect(outcome(post($base . '/items/' . $item, ['report_item' => item(['revision' => itemRevision($item)])])))->toBe([502, $load]);
    $this->failing = ['options'];
    expect(outcome(get('/reports/user/options/hosts?term=co')))->toBe([502, 'Unable to load this list. Reload before retrying.']);
    $this->failing = ['send'];
    expect(outcome(post($base . '/send', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']])))->toBe([502, 'The send outcome is uncertain. Check the log before sending again.']);
    // The item save re-reads its choices, then checks the ids it would store.
    $this->failing = ['rejectedItemFields'];
    expect(outcome(post($base . '/items/new', ['report_item' => item(['host_id' => '41'])])))->toBe([502, $load])
        ->and(end($this->engineCalls))->toBe(['itemChoices', [0, ['host_id' => -1, 'graph_template_id' => -1, 'local_graph_id' => 0]]])
        ->and(snapshot())->toBe($before);
});

test('stored choices the installation no longer offers stay selected', function (): void {
    $path = '/reports/user/' . $this->own;
    $this->database->update('reports', ['format_file' => 'retired.format', 'attachment_type' => 13], ['id' => $this->own]);
    $page = (string) get($path)->getContent();
    expect($page)->toContain('<option value="retired.format" selected="selected">retired.format</option>')
        ->toContain('<option value="13" selected="selected">13</option>');
    $saved = post($path, ['report' => ['format_file' => 'retired.format', 'attachment_type' => '13'] + details('Kept', revision($this->own))]);
    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent())
        ->and([column($this->own, 'format_file'), column($this->own, 'attachment_type')])->toBe(['retired.format', '13']);

    $item = ReportSchema::item($this->database, $this->own, 1, ['item_type' => 5, 'site_id' => 9, 'host_template_id' => 8]);
    $page = (string) get($path . '/items/' . $item)->getContent();
    expect($page)->toContain('<option value="9" selected="selected">#9</option>')
        ->toContain('<option value="8" selected="selected">#8</option>');
    $kept = post($path . '/items/' . $item, ['report_item' => item(['site_id' => '9', 'host_template_id' => '8', 'revision' => itemRevision($item)])]);
    expect($kept->getStatusCode())->toBe(303, (string) $kept->getContent())
        ->and(array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT site_id, host_template_id FROM reports_items WHERE id = ?', [$item]))))->toBe(['9', '8']);
});

test('a failed or lost save is never reported as done', function (): void {
    $path = '/reports/user/' . $this->own;
    $first = ReportSchema::item($this->database, $this->own, 1);
    $second = ReportSchema::item($this->database, $this->own, 2);
    $uncertain = [502, 'Save outcome is uncertain. Reload before retrying.'];
    $before = snapshot();
    $this->database->executeStatement("CREATE TRIGGER refuse_report_write BEFORE UPDATE ON reports BEGIN SELECT RAISE(ABORT, 'disk full'); END");
    $this->database->executeStatement("CREATE TRIGGER refuse_item_insert BEFORE INSERT ON reports_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
    $this->database->executeStatement("CREATE TRIGGER refuse_item_update BEFORE UPDATE ON reports_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
    expect(outcome(post($path, ['report' => details('Renamed', revision($this->own))])))->toBe($uncertain)
        ->and(outcome(post('/reports/user/action/disable', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']])))->toBe($uncertain)
        ->and(outcome(post($path . '/items/new', ['report_item' => item([])])))->toBe($uncertain)
        ->and(outcome(post($path . '/items/' . $second . '/up', ['_token' => 'csrf-token'])))->toBe($uncertain)
        ->and(snapshot())->toBe($before);
    foreach (['refuse_report_write', 'refuse_item_insert', 'refuse_item_update'] as $trigger) {
        $this->database->executeStatement('DROP TRIGGER ' . $trigger);
    }

    // Deleted by someone else after this request loaded it.
    $this->storeFaults['saveItem'] = fn(int $report, ?int $item): int => $this->database->delete('reports_items', ['id' => $item]);
    expect(outcome(post($path . '/items/' . $first, ['report_item' => item(['revision' => itemRevision($first)])])))->toBe([404, 'Report item not found.']);
    $this->storeFaults['save'] = fn(?int $id): int => $this->database->delete('reports', ['id' => $id]);
    expect(outcome(post($path, ['report' => details('Renamed', revision($this->own))])))->toBe([404, 'Report not found.'])
        ->and([$this->database->fetchAllAssociative('SELECT id FROM reports WHERE id = ?', [$this->own]), items()])->toBe([[], [$second]]);

    // An item of a report the actor may not manage is refused before any change.
    $foreign = ReportSchema::item($this->database, $this->foreign, 1);
    expect(outcome(post('/reports/user/' . $this->foreign . '/items/' . $foreign . '/remove', ['_token' => 'csrf-token'])))->toBe([403, 'Access denied.'])
        ->and((string) $this->database->fetchOne('SELECT id FROM reports_items WHERE id = ?', [$foreign]))->toBe((string) $foreign);
});

test('a duplicate refused for its name still needs the names it shows', function (): void {
    $this->storeFaults['names'] = static fn(): never => throw new \RuntimeException('The database is unavailable.');
    $before = snapshot();
    $refused = post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name>' . str_repeat('x', 100), '_token' => 'csrf-token']]);
    expect(outcome($refused))->toBe([502, 'Unable to load this list. Reload before retrying.'])
        ->and(snapshot())->toBe($before);
});

test('a bulk confirmation lists only valid manageable reports', function (): void {
    $action = '/reports/user/action/delete';
    // The list submits its chosen action as a field; the confirmation is that action's page.
    $chosen = get($action . '?operation=disable&ids[]=' . $this->own);
    expect([$chosen->getStatusCode(), $chosen->headers->get('Location')])->toBe([302, '/reports/user/action/disable?ids%5B0%5D=' . $this->own]);
    foreach (['?ids[]=0', '?ids[]=1x', '?ids[]=' . $this->own . '&ids[]=-1', '', '?ids=1', '?ids[a]=1'] as $query) {
        expect(outcome(get($action . $query)))->toBe([400, 'Invalid report selection.'], $query);
    }
    // A report that does not exist is dropped, as legacy dropped it.
    $page = (string) get($action . '?ids[]=' . $this->own . '&ids[]=999')->getContent();
    expect($page)->toContain('value="' . $this->own . '"')
        ->not->toContain('999')
        ->and(outcome(get($action . '?ids[]=999')))->toBe([403, 'Access denied.']);
    $this->storeFaults['owners'] = static fn(): never => throw new \RuntimeException('The database is unavailable.');
    expect(outcome(get($action . '?ids[]=' . $this->own)))->toBe([502, 'Unable to load this list. Reload before retrying.']);
});

test('details take only their own post and items their own form', function (): void {
    $before = snapshot();
    foreach (['items', 'preview', 'events'] as $tab) {
        expect(outcome(post('/reports/user/' . $this->own . '?tab=' . $tab, ['report' => details('X', revision($this->own))])))->toBe([405, 'Invalid report selection.'], $tab);
    }
    expect(outcome(post('/reports/user/' . $this->own . '/items/new', ['other' => []])))->toBe([400, 'The form was not submitted. Reload before retrying.']);
    foreach (['action=item_edit&id=&item_id=', 'action=item_edit&id=1&item_id=x', 'action=item_edit&id=1&item_id[]=1'] as $query) {
        expect(outcome(get('/reports/user/legacy?' . $query)))->toBe([400, 'Open Reports and use its current forms.'], $query);
    }
    expect(snapshot())->toBe($before);
});

/**
 * Throws as an unavailable worker or database would when the test made $method fail.
 *
 * @template T
 * @param T $answer
 * @return T
 */
function available(string $method, mixed $answer = null): mixed
{
    if (in_array($method, test()->failing, true)) {
        throw new \RuntimeException($method . ' is unavailable.');
    }
    return $answer;
}

/** @return array{int, string} */
function outcome(Response $response): array
{
    return [$response->getStatusCode(), (string) $response->getContent()];
}

/** @return array<string, string> */
function details(string $name, string $revision): array
{
    return ['name' => $name, 'enabled' => '1', 'format_file' => 'default.format', 'font_size' => '16', 'alignment' => '1', 'graph_columns' => '1',
        'graph_width' => '300', 'graph_height' => '125', 'mailtime' => '2030-01-01 08:00', 'intrvl' => '1', 'count' => '1', 'subject' => '',
        'from_name' => 'Ops', 'from_email' => 'ops@example.test', 'email' => 'team@example.test', 'bcc' => '', 'attachment_type' => '1',
        'revision' => $revision, '_token' => 'csrf-token'];
}

/**
 * @param array<string, string> $fields
 * @return array<string, string>
 */
/** The real engine over a runner double that holds the BrowserWorkerRunner method contract. */
function realEngine(RequestStack $requests): ReportEngine
{
    $runner = test()->createStub(BrowserWorkerRunner::class);
    $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $mode) use ($requests): array {
        $method = $requests->getCurrentRequest()?->getMethod();
        if (!($mode === BrowserWorkerMode::Mutation ? $method === 'POST' : in_array($method, ['GET', 'HEAD'], true))) {
            throw new \RuntimeException('Console compatibility requires the admitted native session.');
        }
        test()->workers = [...test()->workers, [(string) $method, (string) $entry['operation'], $mode]];
        return match ($entry['operation']) {
            'choices' => ['tree_id' => 5, 'trees' => [5 => 'Allowed tree'], 'branches' => [6 => 'Allowed branch'], 'sites' => [], 'device_templates' => [],
                'labels' => ['host_id' => 'Any', 'graph_template_id' => 'Any', 'local_graph_id' => 'None']],
            'check' => ['rejected' => []],
            default => throw new \LogicException('Unexpected worker operation.'),
        };
    });
    $configuration = test()->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => '/']);
    return new LegacyReportEngine($runner, $configuration, $requests);
}

function item(array $fields): array
{
    return $fields + ['item_type' => '5', 'tree_id' => '5', 'branch_id' => '0', 'graph_name_regexp' => '', 'site_id' => '-1', 'host_template_id' => '-1',
        'host_id' => '-1', 'graph_template_id' => '-1', 'local_graph_id' => '0', 'timespan' => '7', 'align' => '1', 'item_text' => '', 'font_size' => '10',
        'revision' => '', '_token' => 'csrf-token'];
}

function revision(int $id): string
{
    return (string) (test()->kernel->getContainer()->get('test.service_container')->get(ReportStore::class)->find($id)['revision'] ?? '');
}

function itemRevision(int $id): string
{
    return (string) (test()->kernel->getContainer()->get('test.service_container')->get(ReportStore::class)->item(test()->own, $id)['revision'] ?? '');
}

function column(int $id, string $column): string
{
    return (string) test()->database->fetchOne('SELECT ' . $column . ' FROM reports WHERE id = ?', [$id]);
}

/** @return list<int> */
function items(): array
{
    return array_map('intval', test()->database->fetchFirstColumn('SELECT id FROM reports_items WHERE report_id = ? ORDER BY sequence', [test()->own]));
}

/** @return array{list<array<string, mixed>>, list<array<string, mixed>>} */
function snapshot(): array
{
    return [test()->database->fetchAllAssociative('SELECT * FROM reports ORDER BY id'), test()->database->fetchAllAssociative('SELECT * FROM reports_items ORDER BY id')];
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
