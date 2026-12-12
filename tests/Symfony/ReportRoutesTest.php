<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * The report routes through the kernel, the firewall and the real realm and
 * resource voters, with the real DbalReportStore on SQLite. The voters' ports
 * apply the legacy rules: realm 21 manages every report and realm 22 its own.
 * The legacy worker is replaced by a recording engine.
 */
final class ReportRoutesTest extends TestCase
{
    private const int USER = 7;
    private const int OTHER = 8;

    private Kernel $kernel;
    private Connection $database;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [22];
    /** @var list<array{string, mixed}> */
    private array $engineCalls = [];
    /** @var list<string> */
    private array $rejected = [];
    /** @var array<int, list<string>>|null item fields the actor may not see; null leaves every item visible */
    private ?array $hidden = null;
    /** @var list<array{string, string, BrowserWorkerMode}> worker runs the real engine made: request method, operation, mode */
    private array $workers = [];
    /** Calls to the report ownership check, each a set of realm queries in production. */
    private int $manageChecks = 0;
    private int $own;
    private int $foreign;
    /** @var list<string> engine and settings methods that fail as an unavailable worker or database would */
    private array $failing = [];
    /** @var array<string, \Closure> store methods that run this first: a concurrent change or a failure */
    private array $storeFaults = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->database = ReportSchema::connection();
        $this->database->insert('user_auth', ['id' => self::USER, 'username' => 'user']);
        $this->database->insert('user_auth', ['id' => self::OTHER, 'username' => 'other']);
        $this->own = ReportSchema::report($this->database, self::USER, 'Mine <b>', ['enabled' => 'on', 'intrvl' => 1, 'count' => 1, 'attachment_type' => 1, 'font_size' => 16, 'alignment' => 1, 'graph_columns' => 1, 'graph_width' => 300, 'graph_height' => 125]);
        $this->foreign = ReportSchema::report($this->database, self::OTHER, 'Theirs', ['enabled' => 'on']);
        $this->actor = new Actor(self::USER, 'user');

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
        $settings->method('defaults')->willReturnCallback(fn(): array => $this->available('defaults', ['from_name' => 'Ops', 'from_email' => 'ops@example.test', 'attachment_type' => 1]));
        $settings->method('formatFiles')->willReturnCallback(fn(): array => $this->available('formatFiles', ['default.format' => 'Default']));
        $settings->method('attachmentTypes')->willReturn([1 => 'Inline PNG Image', 3 => 'Attached PNG Image']);
        $container->set(ReportSettings::class, $settings);

        $engine = $this->createStub(ReportEngine::class);
        $engine->method('preview')->willReturnCallback(function (ReportScope $scope, int $actor, int $id): string {
            $this->available('preview');
            $this->engineCalls[] = ['preview', [$scope, $actor, $id]];
            return '<html><body><script>alert(1)</script>Preview</body></html>';
        });
        $engine->method('events')->willReturnCallback(function (ReportScope $scope, int $actor, int $id): array {
            $this->available('events');
            $this->engineCalls[] = ['events', [$scope, $actor, $id]];
            return ['2026-12-07 08:00:00 - Monday'];
        });
        $engine->method('send')->willReturnCallback(function (ReportScope $scope, int $actor, array $ids): array {
            $this->available('send');
            $this->engineCalls[] = ['send', [$scope, $actor, $ids]];
            return array_map(static fn(int $id): array => ['report' => $id, 'sent' => $id === 1, 'message' => $id === 1 ? "Report 'Mine <b>' Sent Successfully" : 'not-owner'], $ids);
        });
        $engine->method('itemChoices')->willReturnCallback(function (ReportScope $scope, int $actor, int $tree, array $selected): array {
            $this->available('itemChoices');
            $this->engineCalls[] = ['itemChoices', [$tree, $selected]];
            return ['tree_id' => $tree > 0 ? $tree : 5, 'trees' => [5 => 'Allowed tree'], 'branches' => $tree === 5 || $tree === 0 ? [6 => 'Allowed branch'] : [],
                'sites' => [2 => 'Site'], 'device_templates' => [3 => 'Template'],
                'labels' => ['host_id' => $selected['host_id'] === 40 ? '#40' : 'Any', 'graph_template_id' => 'Any', 'local_graph_id' => 'None']];
        });
        $engine->method('rejectedItemFields')->willReturnCallback(function (ReportScope $scope, int $actor, array $ids): array {
            $this->available('rejectedItemFields');
            $this->engineCalls[] = ['rejectedItemFields', $ids];
            return array_values(array_intersect($this->rejected, array_keys($ids)));
        });
        $engine->method('hiddenItemFields')->willReturnCallback(function (ReportScope $scope, int $actor, int $report): array {
            $this->available('hiddenItemFields');
            $this->engineCalls[] = ['hiddenItemFields', $report];
            return $this->hidden ?? array_fill_keys(array_map(intval(...), $this->database->fetchFirstColumn('SELECT id FROM reports_items WHERE report_id = ?', [$report])), []);
        });
        $engine->method('options')->willReturnCallback(function (ReportScope $scope, int $actor, string $kind, string $term, array $filters): array {
            $this->available('options');
            $this->engineCalls[] = ['options', [$kind, $term, $filters]];
            return [['id' => 4, 'label' => 'core <1>']];
        });
        $container->set(ReportEngine::class, $this->name() === 'testTheRealEngineRunsTheItemSaveWithinTheWorkerContract' ? $this->realEngine($container->get('request_stack')) : $engine);
        // Theme and locale settings come from an empty settings table.
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $installation = $this->createStub(DatabaseConnection::class);
        $installation->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $installation);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeAnyReadOrWrite(): void
    {
        $before = $this->snapshot();
        $paths = ['/reports/user', '/reports/user/new', '/reports/user/1', '/reports/user/1/preview', '/reports/user/1/items/new',
            '/reports/user/options/hosts', '/reports/user/action/delete?ids[]=1', '/reports/user/legacy?action=edit&id=1'];
        foreach ([[null, [22], 401], [new Actor(self::USER, 'user'), [], 403], [new Actor(self::USER, 'user'), [21], 403]] as [$actor, $realms, $status]) {
            $this->actor = $actor;
            $this->realms = $realms;
            foreach ($paths as $path) {
                $response = $this->get($path);
                self::assertSame($status, $response->getStatusCode(), $path);
                self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $path);
            }
            foreach (['/reports/user/1/send' => ['report_action' => ['selection' => '1', '_token' => 'csrf-token']],
                '/reports/user/action/delete' => ['report_action' => ['selection' => '1', '_token' => 'csrf-token']],
                '/reports/user/1/items/1/remove' => ['_token' => 'csrf-token']] as $path => $fields) {
                self::assertSame($status, $this->post($path, $fields)->getStatusCode(), $path);
            }
        }
        // The admin page needs realm 21 even for the owner.
        $this->actor = new Actor(self::USER, 'user');
        $this->realms = [22];
        self::assertSame(403, $this->get('/reports/admin/' . $this->own)->getStatusCode());
        // As in include/auth.php, the Console admin realm (1) does not stand in for realm 21.
        $this->realms = [1, 22];
        self::assertSame(403, $this->get('/reports/admin')->getStatusCode());
        self::assertSame(403, $this->get('/reports/admin/' . $this->own)->getStatusCode());
        self::assertSame([], $this->engineCalls);
        self::assertSame($before, $this->snapshot());
    }

    public function testTheUserPageActsOnlyOnTheActorsOwnReports(): void
    {
        $list = (string) $this->get('/reports/user')->getContent();
        self::assertStringContainsString('Mine &lt;b&gt;', $list);
        self::assertStringNotContainsString('Theirs', $list);
        self::assertSame(200, $this->get('/reports/user/' . $this->own)->getStatusCode());
        self::assertSame(404, $this->get('/reports/user/999')->getStatusCode());
        $before = $this->snapshot();
        foreach (['', '?tab=items', '?tab=events', '/preview', '/items/new'] as $suffix) {
            self::assertSame(403, $this->get('/reports/user/' . $this->foreign . $suffix)->getStatusCode(), $suffix);
        }
        $revision = $this->revision($this->foreign);
        self::assertSame(403, $this->post('/reports/user/' . $this->foreign, ['report' => $this->details('Stolen', $revision)])->getStatusCode());
        self::assertSame(403, $this->post('/reports/user/' . $this->foreign . '/send', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode());
        // A bulk action keeps only the reports the actor may manage, and refuses when none remain.
        self::assertSame(403, $this->post('/reports/user/action/delete', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(403, $this->get('/reports/user/action/delete?ids[]=' . $this->foreign)->getStatusCode());
        // Take Ownership needs realm 21.
        self::assertSame(403, $this->get('/reports/user/action/own?ids[]=' . $this->own)->getStatusCode());
        self::assertSame(403, $this->post('/reports/user/action/own', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame($before, $this->snapshot());
        self::assertSame([], $this->engineCalls);

        $confirm = (string) $this->get('/reports/user/action/disable?ids[]=' . $this->own . '&ids[]=' . $this->foreign)->getContent();
        self::assertStringContainsString('Mine &lt;b&gt;', $confirm);
        self::assertStringNotContainsString('Theirs', $confirm);
        $done = $this->post('/reports/user/action/disable', ['report_action' => ['selection' => $this->own . ',' . $this->foreign, '_token' => 'csrf-token']]);
        self::assertSame(303, $done->getStatusCode());
        self::assertSame('/reports/user?done=disable', $done->headers->get('Location'));
        self::assertSame(['', 'on'], [$this->column($this->own, 'enabled'), $this->column($this->foreign, 'enabled')]);
    }

    public function testTheAdminPageManagesEveryReportAndMayTakeOwnership(): void
    {
        $this->realms = [21];
        $list = (string) $this->get('/reports/admin')->getContent();
        self::assertStringContainsString('Theirs', $list);
        self::assertStringContainsString('value="own"', $list);
        self::assertSame(200, $this->get('/reports/admin/' . $this->foreign . '?tab=items')->getStatusCode());
        $saved = $this->post('/reports/admin/' . $this->foreign, ['report' => $this->details('Renamed', $this->revision($this->foreign))]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getContent());
        // An administrator's save keeps the owner.
        self::assertSame(['Renamed', (string) self::OTHER], [$this->column($this->foreign, 'name'), $this->column($this->foreign, 'user_id')]);
        self::assertSame(303, $this->post('/reports/admin/action/own', ['report_action' => ['selection' => (string) $this->foreign, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame((string) self::USER, $this->column($this->foreign, 'user_id'));
    }

    public function testABulkActionDecidesOwnershipOncePerKindOfOwner(): void
    {
        $ids = [];
        for ($n = 0; $n < 1000; $n++) {
            $ids[] = ReportSchema::report($this->database, $n % 3 === 0 ? self::USER : self::OTHER + $n, 'Bulk ' . $n, ['enabled' => 'on']);
        }
        $this->manageChecks = 0;
        self::assertSame(303, $this->post('/reports/user/action/disable', ['report_action' => ['selection' => implode(',', $ids), '_token' => 'csrf-token']])->getStatusCode());
        // One check for the actor's own reports and one for everyone else's, not one per report.
        self::assertSame(2, $this->manageChecks);
        self::assertSame(334, (int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = ''"));
        self::assertSame(666, (int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = 'on'"));

        $this->realms = [21];
        $this->manageChecks = 0;
        self::assertSame(303, $this->post('/reports/admin/action/disable', ['report_action' => ['selection' => implode(',', $ids), '_token' => 'csrf-token']])->getStatusCode());
        self::assertLessThanOrEqual(2, $this->manageChecks);
        self::assertSame(1000, (int) $this->database->fetchOne("SELECT COUNT(*) FROM reports WHERE name LIKE 'Bulk %' AND enabled = ''"));
    }

    public function testDetailsValidateCsrfInputAndTheOpenedRevision(): void
    {
        $path = '/reports/user/' . $this->own;
        $page = (string) $this->get($path)->getContent();
        self::assertStringContainsString('name="report[revision]"', $page);
        $revision = $this->revision($this->own);
        $before = $this->snapshot();
        self::assertSame(422, $this->post($path, ['report' => array_diff_key($this->details('X', $revision), ['_token' => true])])->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => $this->details('X', $revision)], 'https://attacker.invalid')->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => ['name' => ''] + $this->details('X', $revision)])->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => ['subject' => str_repeat('s', 65)] + $this->details('X', $revision)])->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => ['attachment_type' => '99'] + $this->details('X', $revision)])->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => ['name' => str_repeat('n', 100)] + $this->details('X', $revision)])->getStatusCode());
        foreach (['subject', 'from_name', 'from_email'] as $header) {
            self::assertSame(422, $this->post($path, ['report' => [$header => "a\r\nBcc: b@example.test"] + $this->details('X', $revision)])->getStatusCode(), $header);
        }
        self::assertSame(422, $this->post($path, ['report' => ['bcc' => str_repeat('b', 65536)] + $this->details('X', $revision)])->getStatusCode());
        self::assertSame(422, $this->post($path, ['report' => $this->details('X', $revision) + ['user_id' => '8']])->getStatusCode());
        self::assertSame(400, $this->post($path, ['other' => []])->getStatusCode());
        self::assertSame(400, $this->get($path . '?tab=secrets')->getStatusCode());
        self::assertSame($before, $this->snapshot());

        $saved = $this->post($path, ['report' => $this->details('Renamed', $revision)]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertStringStartsWith($path . '?', (string) $saved->headers->get('Location'));
        self::assertSame(['Renamed', 'Renamed'], [$this->column($this->own, 'name'), $this->column($this->own, 'subject')]);
        // Recipient lists may fill the TEXT column, as legacy stored them.
        $recipients = implode(',', array_map(static fn(int $n): string => 'person' . $n . '@example.test', range(1, 40)));
        self::assertGreaterThan(255, strlen($recipients));
        $long = $this->post($path, ['report' => ['email' => $recipients, 'bcc' => $recipients] + $this->details('Renamed', $this->revision($this->own))]);
        self::assertSame(303, $long->getStatusCode(), (string) $long->getContent());
        self::assertSame($recipients, $this->column($this->own, 'bcc'));
        self::assertSame(303, $this->post($path, ['report' => $this->details('Renamed', $this->revision($this->own))])->getStatusCode());
        // The same form again carries a stale revision.
        $stale = $this->post($path, ['report' => $this->details('Lost', $revision)]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('Renamed', $this->column($this->own, 'name'));

        $created = $this->post('/reports/user/new', ['report' => $this->details('Created', '')]);
        self::assertSame(303, $created->getStatusCode());
        self::assertSame((string) self::USER, (string) $this->database->fetchOne("SELECT user_id FROM reports WHERE name = 'Created'"));
    }

    public function testItemSavesAcceptOnlyIdsTheActorMayPick(): void
    {
        $base = '/reports/user/' . $this->own . '/items/';
        // A query tree the actor may not see is refused before anything renders.
        self::assertSame(400, $this->get($base . 'new?tree_id=77')->getStatusCode());
        self::assertSame(400, $this->get($base . 'new?tree_id=x')->getStatusCode());
        self::assertSame(200, $this->get($base . 'new?tree_id=5')->getStatusCode());

        $before = $this->snapshot();
        $this->rejected = ['host_id'];
        $refused = $this->post($base . 'new', ['report_item' => $this->item(['host_id' => '40'])]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame($before, $this->snapshot());
        self::assertSame(['rejectedItemFields', ['tree_id' => 5, 'host_id' => 40]], end($this->engineCalls));

        $this->rejected = [];
        $created = $this->post($base . 'new', ['report_item' => $this->item(['host_id' => '41', 'item_type' => '1', 'item_text' => 'dropped'])]);
        self::assertSame(303, $created->getStatusCode());
        $id = (int) $this->database->fetchOne('SELECT MAX(id) FROM reports_items');
        self::assertSame(['41', ''], [(string) $this->database->fetchOne('SELECT host_id FROM reports_items WHERE id = ?', [$id]), $this->database->fetchOne('SELECT item_text FROM reports_items WHERE id = ?', [$id])]);

        // A stored id the actor can no longer see is kept unchanged without a check, and its name is not shown.
        $this->database->update('reports_items', ['host_id' => 40], ['id' => $id]);
        $this->rejected = ['host_id'];
        $page = (string) $this->get($base . $id)->getContent();
        self::assertStringContainsString('value="#40"', $page);
        $this->engineCalls = [];
        $kept = $this->post($base . $id, ['report_item' => $this->item(['host_id' => '40', 'revision' => $this->itemRevision($id)])]);
        self::assertSame(303, $kept->getStatusCode(), (string) $kept->getContent());
        self::assertSame([], array_filter($this->engineCalls, static fn(array $call): bool => $call[0] === 'rejectedItemFields'));

        // A branch-only change is checked against the tree it is saved under; that unchanged tree is not itself re-judged.
        $this->rejected = ['tree_id'];
        $branch = $this->post($base . $id, ['report_item' => $this->item(['host_id' => '40', 'branch_id' => '6', 'revision' => $this->itemRevision($id)])]);
        self::assertSame(303, $branch->getStatusCode(), (string) $branch->getContent());
        self::assertSame(['rejectedItemFields', ['branch_id' => 6, 'tree_id' => 5]], end($this->engineCalls));
        self::assertSame('6', (string) $this->database->fetchOne('SELECT branch_id FROM reports_items WHERE id = ?', [$id]));

        // A new tree re-checks the branch kept from the old one.
        $this->database->update('reports_items', ['tree_id' => 9], ['id' => $id]);
        $this->rejected = ['branch_id'];
        $before = $this->snapshot();
        $moved = $this->post($base . $id . '?tree_id=5', ['report_item' => $this->item(['host_id' => '40', 'branch_id' => '6', 'revision' => $this->itemRevision($id)])]);
        self::assertSame(422, $moved->getStatusCode());
        self::assertSame(['rejectedItemFields', ['tree_id' => 5, 'branch_id' => 6]], end($this->engineCalls));
        self::assertSame($before, $this->snapshot());

        $stale = $this->post($base . $id, ['report_item' => $this->item(['host_id' => '40', 'revision' => str_repeat('a', 64)])]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame(404, $this->get($base . '999')->getStatusCode());
    }

    public function testTheItemsTabShowsOnlyNamesTheActorMaySee(): void
    {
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
        $page = (string) $this->get('/reports/user/' . $this->own . '?tab=items')->getContent();
        self::assertSame(['hiddenItemFields', $this->own], end($this->engineCalls));
        self::assertStringContainsString('Device: #40', $page);
        // Stored names are untrusted; the native list escaped them too.
        self::assertStringContainsString('Device: Open &lt;b&gt;device&lt;/b&gt;', $page);
        self::assertStringNotContainsString('<b>device', $page);
        self::assertStringContainsString('Tree: #9, Branch: #19', $page);
        // The graph item was not covered by the check, so its name stays hidden too.
        self::assertStringContainsString('Graph: #30', $page);
        foreach (['Hidden device', 'Hidden tree', 'Hidden branch', 'Hidden graph'] as $name) {
            self::assertStringNotContainsString($name, $page);
        }
        self::assertGreaterThan(0, $graph);
    }

    public function testADuplicateNameThatWouldNotFitIsRefusedWithoutWriting(): void
    {
        $before = $this->snapshot();
        $refused = $this->post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name>' . str_repeat('x', 100), '_token' => 'csrf-token']]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('no-store', (string) $refused->headers->get('Cache-Control'));
        self::assertStringContainsString('This value is too long. It should have 100 characters or less.', (string) $refused->getContent());
        self::assertSame($before, $this->snapshot());

        $copied = $this->post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name> (1)', '_token' => 'csrf-token']]);
        self::assertSame(303, $copied->getStatusCode());
    }

    /**
     * The item form runs the real engine against a runner that holds the
     * BrowserWorkerRunner contract: read mode only on GET/HEAD, mutation mode
     * only on POST. Saving an item re-reads its choices and checks its ids
     * while handling the POST, which a stubbed engine never exercised.
     */
    public function testTheRealEngineRunsTheItemSaveWithinTheWorkerContract(): void
    {
        $base = '/reports/user/' . $this->own . '/items/';
        self::assertSame(200, $this->get($base . 'new')->getStatusCode());
        $saved = $this->post($base . 'new', ['report_item' => $this->item(['item_type' => '3', 'branch_id' => '6'])]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getContent());
        self::assertSame([['GET', 'choices', BrowserWorkerMode::Read], ['POST', 'choices', BrowserWorkerMode::Mutation], ['POST', 'check', BrowserWorkerMode::Mutation]], $this->workers);
        self::assertSame('6', (string) $this->database->fetchOne('SELECT branch_id FROM reports_items WHERE report_id = ? ORDER BY id DESC', [$this->own]));
    }

    public function testItemOperationsNeedPostAndTheToken(): void
    {
        $first = ReportSchema::item($this->database, $this->own, 1);
        $second = ReportSchema::item($this->database, $this->own, 2);
        $path = '/reports/user/' . $this->own . '/items/' . $second . '/up';
        self::assertSame(405, $this->get($path)->getStatusCode());
        self::assertSame(400, $this->post($path, [])->getStatusCode());
        self::assertSame(400, $this->post($path, ['_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame([$first, $second], $this->items());
        self::assertSame(303, $this->post($path, ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([$second, $first], $this->items());
        self::assertSame(404, $this->post('/reports/user/' . $this->own . '/items/999/remove', ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame(303, $this->post('/reports/user/' . $this->own . '/items/' . $first . '/remove', ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([$second], $this->items());
    }

    public function testSendReportsEachOutcomeAsTheMailerReturnedIt(): void
    {
        self::assertSame(1, $this->own);
        self::assertSame(400, $this->post('/reports/user/1/send', ['report_action' => ['selection' => '1']])->getStatusCode());
        self::assertSame(400, $this->post('/reports/user/1/send', ['report_action' => ['selection' => '2', '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(400, $this->post('/reports/user/action/send', ['report_action' => ['selection' => implode(',', array_fill(0, 1001, '1')), '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(400, $this->post('/reports/user/action/send', ['report_action' => ['selection' => '1,,2', '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([], $this->engineCalls);
        $sent = (string) $this->post('/reports/user/1/send', ['report_action' => ['selection' => '1', '_token' => 'csrf-token']])->getContent();
        self::assertStringContainsString('class="textInfo">Report &#039;Mine &lt;b&gt;&#039; Sent Successfully', $sent);
        $this->realms = [21];
        $bulk = (string) $this->post('/reports/admin/action/send', ['report_action' => ['selection' => '1,2', '_token' => 'csrf-token']])->getContent();
        self::assertStringContainsString('only its owner can send it now', $bulk);
        self::assertSame(['send', [ReportScope::Admin, self::USER, [1, 2]]], end($this->engineCalls));
    }

    public function testOptionsPreviewAndEventsComeFromTheEngineForTheActor(): void
    {
        self::assertSame(400, $this->get('/reports/user/options/hosts?site_id=1;DROP')->getStatusCode());
        self::assertSame(400, $this->get('/reports/user/options/hosts?other=1')->getStatusCode());
        $options = $this->get('/reports/user/options/graphs?term=co&host_id=4&site_id=-1');
        self::assertSame([['id' => 4, 'label' => 'core <1>']], json_decode((string) $options->getContent(), true));
        self::assertSame(['options', ['graphs', 'co', ['site_id' => -1, 'host_id' => 4, 'host_template_id' => 0, 'graph_template_id' => 0, 'tree_id' => 0]]], end($this->engineCalls));

        $preview = $this->get('/reports/user/1/preview');
        self::assertStringContainsString("default-src 'none'", (string) $preview->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('sandbox', (string) $preview->headers->get('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $preview->headers->get('X-Frame-Options'));
        // Every other page, and a refused preview, keeps the global policy.
        self::assertSame('DENY', $this->get('/reports/user/1')->headers->get('X-Frame-Options'));
        $refused = $this->get('/reports/user/' . $this->foreign . '/preview');
        self::assertSame([403, 'DENY'], [$refused->getStatusCode(), $refused->headers->get('X-Frame-Options')]);
        self::assertStringContainsString("frame-ancestors 'none'", (string) $refused->headers->get('Content-Security-Policy'));
        $tab = (string) $this->get('/reports/user/1?tab=preview')->getContent();
        self::assertStringContainsString('sandbox="allow-same-origin"', $tab);
        self::assertStringNotContainsString('alert(1)', $tab);
        $events = \Dom\HTMLDocument::createFromString((string) $this->get('/reports/user/1?tab=events')->getContent(), LIBXML_NOERROR);
        $table = $events->querySelector('#report-edit table');
        self::assertNotNull($table);
        // A one-column table still names its column for assistive technology.
        self::assertSame(['Next Timestamp for Sending Mail Report'], array_map(static fn(\Dom\Element $th): string => $th->textContent, iterator_to_array($table->querySelectorAll('thead th[scope="col"]'))));
        self::assertSame(['2026-12-07 08:00:00 - Monday'], array_map(static fn(\Dom\Element $td): string => $td->textContent, iterator_to_array($table->querySelectorAll('tbody td'))));
    }

    public function testLegacyEntryPointsRedirectWithoutChangingAnything(): void
    {
        $before = $this->snapshot();
        $legacy = '/reports/user/legacy';
        self::assertSame('/reports/user', $this->get($legacy)->headers->get('Location'));
        self::assertSame('/reports/user/1?tab=items', $this->get($legacy . '?action=edit&id=1&tab=items')->headers->get('Location'));
        self::assertSame('/reports/user/new', $this->get($legacy . '?action=edit&id=')->headers->get('Location'));
        self::assertSame('/reports/user/1/items/new', $this->get($legacy . '?action=item_edit&id=1&item_id=')->headers->get('Location'));
        foreach (['action=actions&drp_action=99&selected_items=1', 'action=item_remove&id=1&item_id=1', 'action=send&id=1', 'action=edit&id=x', 'action[]=edit'] as $query) {
            self::assertSame(400, $this->get($legacy . '?' . $query)->getStatusCode(), $query);
        }
        self::assertSame(409, $this->post($legacy, ['action' => 'actions', 'drp_action' => '99', 'selected_items' => '1'])->getStatusCode());
        self::assertSame($before, $this->snapshot());
        self::assertSame([], $this->engineCalls);
    }

    /**
     * Carries over the native controllers' rules: no mutation runs on GET on either page,
     * and a mutation returns to the page it came from.
     */
    public function testMutationsNeedPostAndStayOnTheirPageInBothScopes(): void
    {
        $this->realms = [21, 22];
        $first = ReportSchema::item($this->database, $this->own, 1);
        $second = ReportSchema::item($this->database, $this->own, 2);
        $before = $this->snapshot();
        foreach (['admin', 'user'] as $scope) {
            self::assertSame(405, $this->get('/reports/' . $scope . '/' . $this->own . '/send')->getStatusCode(), $scope);
            foreach (['up', 'down', 'remove'] as $operation) {
                self::assertSame(405, $this->get('/reports/' . $scope . '/' . $this->own . '/items/' . $second . '/' . $operation)->getStatusCode(), $scope . ' ' . $operation);
            }
            // A GET of a bulk action only asks for confirmation.
            foreach (['send', 'duplicate', 'enable', 'disable', 'delete', 'own'] as $operation) {
                self::assertSame(200, $this->get('/reports/' . $scope . '/action/' . $operation . '?ids[]=' . $this->own)->getStatusCode(), $scope . ' ' . $operation);
            }
            // The native mutation actions, bookmarked or linked, change nothing.
            foreach (['save', 'send', 'ajax_dnd', 'actions', 'item_movedown', 'item_moveup', 'item_remove'] as $action) {
                $query = http_build_query(['action' => $action, 'id' => $this->own, 'item_id' => $second, 'drp_action' => '1', 'selected_items' => (string) $this->own]);
                self::assertSame(400, $this->get('/reports/' . $scope . '/legacy?' . $query)->getStatusCode(), $scope . ' ' . $action);
            }
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame([], array_filter($this->engineCalls, static fn(array $call): bool => $call[0] === 'send'));

        foreach (['admin', 'user'] as $scope) {
            // Up on one page and down on the other puts the items back.
            $moved = $this->post('/reports/' . $scope . '/' . $this->own . '/items/' . $second . '/' . ($scope === 'admin' ? 'up' : 'down'), ['_token' => 'csrf-token']);
            self::assertSame(303, $moved->getStatusCode(), $scope);
            self::assertSame('/reports/' . $scope . '/' . $this->own . '?tab=items', $moved->headers->get('Location'));
            $done = $this->post('/reports/' . $scope . '/action/disable', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']]);
            self::assertSame('/reports/' . $scope . '?done=disable', $done->headers->get('Location'));
        }
        self::assertSame([$first, $second], $this->items());
    }

    public function testSubdirectoryInstallsKeepLinksAndRedirectsBelowTheirPath(): void
    {
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/reports/user/1?tab=items', server: $server))->getContent();
        self::assertStringContainsString('href="/cacti/app.php/reports/user/1/items/new"', $page);
        self::assertStringContainsString('action="/cacti/app.php/reports/user/1/send"', $page);
        $saved = $this->kernel->handle(Request::create('/cacti/app.php/reports/user/1', 'POST', ['report' => $this->details('Moved', $this->revision(1))], server: $server));
        self::assertStringStartsWith('/cacti/app.php/reports/user/1?', (string) $saved->headers->get('Location'));
        $forwarded = LegacyPageForwarder::request(Request::create('/cacti/reports_user.php?action=edit&id=1', server: ['SCRIPT_NAME' => '/cacti/reports_user.php', 'SCRIPT_FILENAME' => '/srv/cacti/reports_user.php']), '/srv/cacti', '/reports/user/legacy');
        self::assertSame('/cacti/app.php/reports/user/1', $this->kernel->handle($forwarded)->headers->get('Location'));
    }

    public function testPagesFollowTheUsersFrenchPreferenceButNotStoredText(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn([]);
        $container->set(LegacyConfiguration::class, $configuration);
        $html = (string) $this->kernel->handle(Request::create('/reports/user/1', cookies: ['Cacti' => 'fixture']))->getContent();
        self::assertStringContainsString('<html lang="fr">', $html);
        self::assertStringContainsString('Nom du rapport', $html);
        self::assertStringContainsString('Mine &lt;b&gt;', $html);
        $denied = $this->kernel->handle(Request::create('/reports/user/' . $this->foreign, cookies: ['Cacti' => 'fixture']));
        self::assertSame('Accès refusé.', $denied->getContent());
    }

    public function testAMalformedListQueryIs400AndAnUnreadableListIs502(): void
    {
        foreach (['/reports/user?rows=7', '/reports/user?other=1', '/reports/user?filter[]=x'] as $path) {
            self::assertSame([400, 'Invalid report selection.'], [$this->get($path)->getStatusCode(), $this->get($path)->getContent()], $path);
        }
        // A finished bulk action reports back through done=, which is not a filter.
        self::assertSame(200, $this->get('/reports/user?done=disable&rows=10')->getStatusCode());
        // The owner names come from user_auth, which nothing else here reads.
        $this->database->executeStatement('DROP TABLE user_auth');
        $unreadable = $this->get('/reports/user');
        self::assertSame([502, 'Unable to load this list. Reload before retrying.'], [$unreadable->getStatusCode(), $unreadable->getContent()]);
    }

    public function testAnUnavailableWorkerOrSettingIsA502AndNothingIsWritten(): void
    {
        $base = '/reports/user/' . $this->own;
        $item = ReportSchema::item($this->database, $this->own, 1);
        $before = $this->snapshot();
        $load = 'Unable to load the report. Reload before retrying.';
        $this->failing = ['defaults'];
        self::assertSame([502, $load], $this->outcome($this->get('/reports/user/new')));
        $this->failing = ['formatFiles'];
        self::assertSame([502, $load], $this->outcome($this->get('/reports/user/new')));
        self::assertSame([502, $load], $this->outcome($this->get($base)));
        self::assertSame([502, $load], $this->outcome($this->post($base, ['report' => $this->details('Renamed', $this->revision($this->own))])));

        $this->failing = ['hiddenItemFields', 'events', 'preview', 'itemChoices'];
        foreach ([$base . '?tab=items', $base . '?tab=events', $base . '/preview', $base . '/items/new', $base . '/items/' . $item] as $path) {
            self::assertSame([502, $load], $this->outcome($this->get($path)), $path);
        }
        self::assertSame([502, $load], $this->outcome($this->post($base . '/items/' . $item, ['report_item' => $this->item(['revision' => $this->itemRevision($item)])])));
        $this->failing = ['options'];
        self::assertSame([502, 'Unable to load this list. Reload before retrying.'], $this->outcome($this->get('/reports/user/options/hosts?term=co')));
        $this->failing = ['send'];
        self::assertSame([502, 'The send outcome is uncertain. Check the log before sending again.'], $this->outcome($this->post($base . '/send', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']])));
        // The item save re-reads its choices, then checks the ids it would store.
        $this->failing = ['rejectedItemFields'];
        self::assertSame([502, $load], $this->outcome($this->post($base . '/items/new', ['report_item' => $this->item(['host_id' => '41'])])));
        self::assertSame(['itemChoices', [0, ['host_id' => -1, 'graph_template_id' => -1, 'local_graph_id' => 0]]], end($this->engineCalls));
        self::assertSame($before, $this->snapshot());
    }

    public function testStoredChoicesTheInstallationNoLongerOffersStaySelected(): void
    {
        $path = '/reports/user/' . $this->own;
        $this->database->update('reports', ['format_file' => 'retired.format', 'attachment_type' => 13], ['id' => $this->own]);
        $page = (string) $this->get($path)->getContent();
        self::assertStringContainsString('<option value="retired.format" selected="selected">retired.format</option>', $page);
        self::assertStringContainsString('<option value="13" selected="selected">13</option>', $page);
        $saved = $this->post($path, ['report' => ['format_file' => 'retired.format', 'attachment_type' => '13'] + $this->details('Kept', $this->revision($this->own))]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getContent());
        self::assertSame(['retired.format', '13'], [$this->column($this->own, 'format_file'), $this->column($this->own, 'attachment_type')]);

        $item = ReportSchema::item($this->database, $this->own, 1, ['item_type' => 5, 'site_id' => 9, 'host_template_id' => 8]);
        $page = (string) $this->get($path . '/items/' . $item)->getContent();
        self::assertStringContainsString('<option value="9" selected="selected">#9</option>', $page);
        self::assertStringContainsString('<option value="8" selected="selected">#8</option>', $page);
        $kept = $this->post($path . '/items/' . $item, ['report_item' => $this->item(['site_id' => '9', 'host_template_id' => '8', 'revision' => $this->itemRevision($item)])]);
        self::assertSame(303, $kept->getStatusCode(), (string) $kept->getContent());
        self::assertSame(['9', '8'], array_map('strval', array_values((array) $this->database->fetchAssociative('SELECT site_id, host_template_id FROM reports_items WHERE id = ?', [$item]))));
    }

    public function testAFailedOrLostSaveIsNeverReportedAsDone(): void
    {
        $path = '/reports/user/' . $this->own;
        $first = ReportSchema::item($this->database, $this->own, 1);
        $second = ReportSchema::item($this->database, $this->own, 2);
        $uncertain = [502, 'Save outcome is uncertain. Reload before retrying.'];
        $before = $this->snapshot();
        $this->database->executeStatement("CREATE TRIGGER refuse_report_write BEFORE UPDATE ON reports BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->database->executeStatement("CREATE TRIGGER refuse_item_insert BEFORE INSERT ON reports_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $this->database->executeStatement("CREATE TRIGGER refuse_item_update BEFORE UPDATE ON reports_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        self::assertSame($uncertain, $this->outcome($this->post($path, ['report' => $this->details('Renamed', $this->revision($this->own))])));
        self::assertSame($uncertain, $this->outcome($this->post('/reports/user/action/disable', ['report_action' => ['selection' => (string) $this->own, '_token' => 'csrf-token']])));
        self::assertSame($uncertain, $this->outcome($this->post($path . '/items/new', ['report_item' => $this->item([])])));
        self::assertSame($uncertain, $this->outcome($this->post($path . '/items/' . $second . '/up', ['_token' => 'csrf-token'])));
        self::assertSame($before, $this->snapshot());
        foreach (['refuse_report_write', 'refuse_item_insert', 'refuse_item_update'] as $trigger) {
            $this->database->executeStatement('DROP TRIGGER ' . $trigger);
        }

        // Deleted by someone else after this request loaded it.
        $this->storeFaults['saveItem'] = fn(int $report, ?int $item): int => $this->database->delete('reports_items', ['id' => $item]);
        self::assertSame([404, 'Report item not found.'], $this->outcome($this->post($path . '/items/' . $first, ['report_item' => $this->item(['revision' => $this->itemRevision($first)])])));
        $this->storeFaults['save'] = fn(?int $id): int => $this->database->delete('reports', ['id' => $id]);
        self::assertSame([404, 'Report not found.'], $this->outcome($this->post($path, ['report' => $this->details('Renamed', $this->revision($this->own))])));
        self::assertSame([[], [$second]], [$this->database->fetchAllAssociative('SELECT id FROM reports WHERE id = ?', [$this->own]), $this->items()]);

        // An item of a report the actor may not manage is refused before any change.
        $foreign = ReportSchema::item($this->database, $this->foreign, 1);
        self::assertSame([403, 'Access denied.'], $this->outcome($this->post('/reports/user/' . $this->foreign . '/items/' . $foreign . '/remove', ['_token' => 'csrf-token'])));
        self::assertSame((string) $foreign, (string) $this->database->fetchOne('SELECT id FROM reports_items WHERE id = ?', [$foreign]));
    }

    public function testADuplicateRefusedForItsNameStillNeedsTheNamesItShows(): void
    {
        $this->storeFaults['names'] = static fn(): never => throw new \RuntimeException('The database is unavailable.');
        $before = $this->snapshot();
        $refused = $this->post('/reports/user/action/duplicate', ['report_action' => ['selection' => (string) $this->own, 'name_format' => '<name>' . str_repeat('x', 100), '_token' => 'csrf-token']]);
        self::assertSame([502, 'Unable to load this list. Reload before retrying.'], $this->outcome($refused));
        self::assertSame($before, $this->snapshot());
    }

    public function testABulkConfirmationListsOnlyValidManageableReports(): void
    {
        $action = '/reports/user/action/delete';
        // The list submits its chosen action as a field; the confirmation is that action's page.
        $chosen = $this->get($action . '?operation=disable&ids[]=' . $this->own);
        self::assertSame([302, '/reports/user/action/disable?ids%5B0%5D=' . $this->own], [$chosen->getStatusCode(), $chosen->headers->get('Location')]);
        foreach (['?ids[]=0', '?ids[]=1x', '?ids[]=' . $this->own . '&ids[]=-1', '', '?ids=1', '?ids[a]=1'] as $query) {
            self::assertSame([400, 'Invalid report selection.'], $this->outcome($this->get($action . $query)), $query);
        }
        // A report that does not exist is dropped, as legacy dropped it.
        $page = (string) $this->get($action . '?ids[]=' . $this->own . '&ids[]=999')->getContent();
        self::assertStringContainsString('value="' . $this->own . '"', $page);
        self::assertStringNotContainsString('999', $page);
        self::assertSame([403, 'Access denied.'], $this->outcome($this->get($action . '?ids[]=999')));
        $this->storeFaults['owners'] = static fn(): never => throw new \RuntimeException('The database is unavailable.');
        self::assertSame([502, 'Unable to load this list. Reload before retrying.'], $this->outcome($this->get($action . '?ids[]=' . $this->own)));
    }

    public function testDetailsTakeOnlyTheirOwnPostAndItemsTheirOwnForm(): void
    {
        $before = $this->snapshot();
        foreach (['items', 'preview', 'events'] as $tab) {
            self::assertSame([405, 'Invalid report selection.'], $this->outcome($this->post('/reports/user/' . $this->own . '?tab=' . $tab, ['report' => $this->details('X', $this->revision($this->own))])), $tab);
        }
        self::assertSame([400, 'The form was not submitted. Reload before retrying.'], $this->outcome($this->post('/reports/user/' . $this->own . '/items/new', ['other' => []])));
        foreach (['action=item_edit&id=&item_id=', 'action=item_edit&id=1&item_id=x', 'action=item_edit&id=1&item_id[]=1'] as $query) {
            self::assertSame([400, 'Open Reports and use its current forms.'], $this->outcome($this->get('/reports/user/legacy?' . $query)), $query);
        }
        self::assertSame($before, $this->snapshot());
    }

    /**
     * Throws as an unavailable worker or database would when the test made $method fail.
     *
     * @template T
     * @param T $answer
     * @return T
     */
    private function available(string $method, mixed $answer = null): mixed
    {
        if (in_array($method, $this->failing, true)) {
            throw new \RuntimeException($method . ' is unavailable.');
        }
        return $answer;
    }

    /** @return array{int, string} */
    private function outcome(Response $response): array
    {
        return [$response->getStatusCode(), (string) $response->getContent()];
    }

    /** @return array<string, string> */
    private function details(string $name, string $revision): array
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
    private function realEngine(RequestStack $requests): ReportEngine
    {
        $runner = $this->createStub(BrowserWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $mode) use ($requests): array {
            $method = $requests->getCurrentRequest()?->getMethod();
            if (!($mode === BrowserWorkerMode::Mutation ? $method === 'POST' : in_array($method, ['GET', 'HEAD'], true))) {
                throw new \RuntimeException('Console compatibility requires the admitted native session.');
            }
            $this->workers[] = [(string) $method, (string) $entry['operation'], $mode];
            return match ($entry['operation']) {
                'choices' => ['tree_id' => 5, 'trees' => [5 => 'Allowed tree'], 'branches' => [6 => 'Allowed branch'], 'sites' => [], 'device_templates' => [],
                    'labels' => ['host_id' => 'Any', 'graph_template_id' => 'Any', 'local_graph_id' => 'None']],
                'check' => ['rejected' => []],
                default => throw new \LogicException('Unexpected worker operation.'),
            };
        });
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/']);
        return new LegacyReportEngine($runner, $configuration, $requests);
    }

    private function item(array $fields): array
    {
        return $fields + ['item_type' => '5', 'tree_id' => '5', 'branch_id' => '0', 'graph_name_regexp' => '', 'site_id' => '-1', 'host_template_id' => '-1',
            'host_id' => '-1', 'graph_template_id' => '-1', 'local_graph_id' => '0', 'timespan' => '7', 'align' => '1', 'item_text' => '', 'font_size' => '10',
            'revision' => '', '_token' => 'csrf-token'];
    }

    private function revision(int $id): string
    {
        return (string) ($this->kernel->getContainer()->get('test.service_container')->get(ReportStore::class)->find($id)['revision'] ?? '');
    }

    private function itemRevision(int $id): string
    {
        return (string) ($this->kernel->getContainer()->get('test.service_container')->get(ReportStore::class)->item($this->own, $id)['revision'] ?? '');
    }

    private function column(int $id, string $column): string
    {
        return (string) $this->database->fetchOne('SELECT ' . $column . ' FROM reports WHERE id = ?', [$id]);
    }

    /** @return list<int> */
    private function items(): array
    {
        return array_map('intval', $this->database->fetchFirstColumn('SELECT id FROM reports_items WHERE report_id = ? ORDER BY sequence', [$this->own]));
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} */
    private function snapshot(): array
    {
        return [$this->database->fetchAllAssociative('SELECT * FROM reports ORDER BY id'), $this->database->fetchAllAssociative('SELECT * FROM reports_items ORDER BY id')];
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
    }
}
