<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RrdCleanerPreferences;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Application\Port\RrdFileInventory;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupUnsupported;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The RRD Cleaner routes and the rrdcleaner.php forwarder, through the real firewall and realm voter. */
final class RrdCleanerRoutesTest extends TestCase
{
    private Kernel $kernel;
    private RrdCleanerPreferences&MockObject $preferences;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [8, 15];
    private bool $supported = true;
    private bool $writeFails = false;
    private bool $readFails = false;
    private bool $supportEndsBeforeWrite = false;
    /** @var array<int, RrdCleanerFile> */
    private array $files;
    /** @var list<RrdCleanerFilters> */
    private array $listed = [];
    /** @var list<array<string, string>> */
    private array $saved = [];
    /** @var list<array{string, int, mixed, mixed}> */
    private array $writes = [];
    /** @var list<RrdFileRecord>|null */
    private ?array $scan = null;
    private bool $listingStarted = false;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $preferences = new \PDO('sqlite::memory:');
        $preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($preferences);
        $container->set(DatabaseConnection::class, $database);
        $this->actor = new Actor(42, 'operator');
        // The native session adapter serves the firewall, the console menu and the session-only path.
        $session = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        $container->set(LegacyAuthenticatedSession::class, $session);
        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === 42 && in_array($realm, $this->realms, true));
        $container->set(RealmAccessChecker::class, $realms);
        $this->files = [
            7 => new RrdCleanerFile(7, 'router_<b>.rrd', 'Router <i>', 0, 3, null, '2026-10-07 10:00:00', 2048),
            9 => new RrdCleanerFile(9, 'switch.rrd', '', 12, 0, 'Interface', '2026-10-01 10:00:00', 1024),
        ];
        $store = $this->createMock(RrdCleanerStore::class);
        $store->method('defaultRows')->willReturn(30);
        $store->method('cleanupSupported')->willReturnCallback(fn(): bool => $this->supported);
        $store->method('countUnused')->willReturnCallback(fn(): int => $this->readFails ? throw new \RuntimeException('server has gone away') : 2);
        $store->method('list')->willReturnCallback(function (RrdCleanerFilters $filters): RrdCleanerPage {
            if ($this->readFails) {
                throw new \RuntimeException('server has gone away');
            }
            $this->listed[] = $filters;
            return new RrdCleanerPage(array_values($this->files), 60, 3 * 1024 * 1024, '2026-10-07 11:00:00', $filters);
        });
        $store->method('findUnused')->willReturnCallback(fn(array $ids): array => $this->readFails
            ? throw new \RuntimeException('server has gone away')
            : array_intersect_key($this->files, array_flip($ids)));
        $record = function (string $operation, int $actor, mixed $action, mixed $subject): int {
            if ($this->writeFails) {
                throw new \RuntimeException('lock wait timeout');
            }
            if (!$this->supported || $this->supportEndsBeforeWrite) {
                throw new RrdCleanupUnsupported();
            }
            $this->writes[] = [$operation, $actor, $action, $subject];
            return is_array($subject) ? count($subject) : 2;
        };
        $store->method('queue')->willReturnCallback(fn(int $actor, RrdCleanupAction $action, array $ids): int => $record('queue', $actor, $action, $ids));
        $store->method('queueAll')->willReturnCallback(fn(int $actor, RrdCleanupAction $action): int => $record('queueAll', $actor, $action, null));
        $store->method('replaceScan')->willReturnCallback(function (int $actor, iterable $files) use ($record): int {
            // The listing reaches the store unread, so it streams into the store's batches.
            self::assertInstanceOf(\Generator::class, $files);
            self::assertFalse($this->listingStarted, 'The listing was read before the store opened its transaction');
            $this->scan = iterator_to_array($files, false);
            return $record('replaceScan', $actor, null, $this->scan);
        });
        $container->set(RrdCleanerStore::class, $store);
        $inventory = $this->createMock(RrdFileInventory::class);
        $inventory->method('files')->willReturnCallback(function (): \Generator {
            $this->listingStarted = false;
            return (function (): \Generator {
                $this->listingStarted = true;
                yield new RrdFileRecord('orphan.rrd', 10, 1700000000);
            })();
        });
        $container->set(RrdFileInventory::class, $inventory);
        $this->preferences = $this->createMock(RrdCleanerPreferences::class);
        $this->preferences->method('save')->willReturnCallback(function (int $actor, array $filters): void {
            $this->saved[] = $filters;
        });
        $container->set(RrdCleanerPreferences::class, $this->preferences);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => $this->collector]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    private int $collector = 1;

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheStore(): void
    {
        $paths = ['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/actions/archive?all=1',
            '/utilities/rrd-cleaner/rescan', '/utilities/rrd-cleaner/legacy?action=remall&raction=1'];
        foreach ([[null, [8, 15], 401], [new Actor(42, 'operator'), [8], 403]] as [$actor, $realms, $status]) {
            $this->actor = $actor;
            $this->realms = $realms;
            foreach ($paths as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                if ($path !== '/utilities/rrd-cleaner') {
                    self::assertSame($status, $this->post($path, ['selection' => 'all', '_token' => 'csrf-token'])->getStatusCode(), $path);
                }
            }
        }
        // The admitted case: the same account with the Utilities realm reaches the list.
        $this->actor = new Actor(42, 'operator');
        $this->realms = [8, 15];
        self::assertSame(200, $this->get('/utilities/rrd-cleaner')->getStatusCode());
        self::assertCount(1, $this->listed);
        self::assertSame([], $this->writes);
    }

    public function testARemoteCollectorRefusesEveryRouteAfterAdmission(): void
    {
        $this->collector = 2;
        $this->actor = new Actor(42, 'operator');
        $this->realms = [8, 15];
        foreach (['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/rescan', '/utilities/rrd-cleaner/legacy?action=remall&raction=1'] as $path) {
            $response = $this->get($path);
            self::assertSame([409, 'The RRD Cleaner is available on the primary collector only.'], [$response->getStatusCode(), $response->getContent()], $path);
        }
        self::assertSame(409, $this->post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([[], []], [$this->listed, $this->writes]);
        // Admission still comes first: an anonymous request is refused as anywhere else.
        $this->actor = null;
        self::assertSame(401, $this->get('/utilities/rrd-cleaner')->getStatusCode());
    }

    public function testListEscapesStoredNamesAndKeepsTheFilters(): void
    {
        $response = $this->get('/utilities/rrd-cleaner?filter=router&age=2628000&rows=10&sort_column=size&sort_direction=DESC');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $html = (string) $response->getContent();
        foreach (['router_&lt;b&gt;.rrd', 'Router &lt;i&gt;', '<i>Deleted</i>', '<em>None</em>', '<td class="right">2</td>', '<option value="2628000" selected>',
            '<option value="10" selected>', 'name="ids[]" value="7"', 'formaction="/utilities/rrd-cleaner/actions/archive"', 'action="/utilities/rrd-cleaner/actions/delete"',
            'href="/utilities/rrd-cleaner/rescan"', 'href="/utilities/rrd-cleaner/actions/delete?all=1"', '<dd>3</dd>', '<dd>2026-10-07 11:00:00</dd>', 'rel="next"'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('<b>', $html);
        $filters = $this->listed[0];
        self::assertSame(['router', 2628000, 10, 'size', 'DESC'], [$filters->filter, $filters->age, $filters->rows, $filters->sortColumn, $filters->sortDirection]);
        self::assertSame([['filter' => 'router', 'rows' => '10', 'page' => '1', 'sort_column' => 'size', 'sort_direction' => 'DESC', 'age' => '2628000']], $this->saved);
    }

    public function testEmptyListAndUnsupportedCleanupHideTheActions(): void
    {
        $this->files = [];
        $this->supported = false;
        $html = (string) $this->get('/utilities/rrd-cleaner?queued=3&scanned=4')->getContent();
        foreach (['No unused RRD Files', 'role="alert"', '3 RRD files queued', 'Rescan complete: 4 RRD files found.'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        foreach (['Delete selected', 'actions/delete?all=1'] as $text) {
            self::assertStringNotContainsString($text, $html);
        }
    }

    public function testInvalidFiltersAreRejected(): void
    {
        foreach (['age=60', 'sort_column=rc.name', 'sort_direction=sideways', 'rows=0', 'rows=5001', 'page=0', 'filter[]=x', 'clear=2', 'queued=x', 'unknown=1'] as $query) {
            self::assertSame(400, $this->get('/utilities/rrd-cleaner?' . $query)->getStatusCode(), $query);
        }
        self::assertSame([], $this->listed);
    }

    public function testPlainVisitUsesSavedFiltersAndClearResetsThem(): void
    {
        $this->preferences->expects(self::once())->method('load')->with(42)->willReturn(['filter' => 'saved', 'age' => '604800']);
        self::assertSame(200, $this->get('/utilities/rrd-cleaner')->getStatusCode());
        self::assertSame(['saved', 604800], [$this->listed[0]->filter, $this->listed[0]->age]);
        self::assertSame([], $this->saved);
        self::assertSame(200, $this->get('/utilities/rrd-cleaner?clear=1')->getStatusCode());
        self::assertSame(['', 0], [$this->listed[1]->filter, $this->listed[1]->age]);
        self::assertSame('', $this->saved[0]['filter']);
    }

    public function testSelectedFilesAreQueuedOnlyAfterAConfirmedPost(): void
    {
        $path = '/utilities/rrd-cleaner/actions/archive?ids[]=9&ids[]=7&ids[]=9&ids[]=404';
        $confirmation = $this->get($path);
        self::assertSame(200, $confirmation->getStatusCode());
        $html = (string) $confirmation->getContent();
        foreach (['queue the following RRD files for archiving', '<li>router_&lt;b&gt;.rrd</li>', '<li>switch.rrd</li>', 'name="rrd_cleaner_confirm[selection]" value="[7,9]"',
            'action="/utilities/rrd-cleaner/actions/archive?ids%5B0%5D=7&amp;ids%5B1%5D=9"', 'name="rrd_cleaner_confirm[_token]"'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertSame(422, $this->post($path, ['selection' => '[7,9]'])->getStatusCode());
        self::assertSame(422, $this->post($path, ['selection' => '[7,9]', '_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame(422, $this->post($path, ['selection' => '[7,9]', '_token' => 'csrf-token', 'extra' => '1'])->getStatusCode());
        self::assertSame(409, $this->post($path, ['selection' => '[7]', '_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([], $this->writes);
        $response = $this->post($path, ['selection' => '[7,9]', '_token' => 'csrf-token']);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/utilities/rrd-cleaner?queued=2', $response->headers->get('Location'));
        self::assertSame([['queue', 42, RrdCleanupAction::Archive, [7, 9]]], $this->writes);
    }

    public function testQueueAllAndItsFailures(): void
    {
        $path = '/utilities/rrd-cleaner/actions/delete?all=1';
        self::assertStringContainsString('queue all 2 unused RRD files for deletion', (string) $this->get($path)->getContent());
        $this->writeFails = true;
        $failed = $this->post($path, ['selection' => 'all', '_token' => 'csrf-token']);
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringContainsString('queue outcome is uncertain', (string) $failed->getContent());
        self::assertStringNotContainsString('lock wait timeout', (string) $failed->getContent());
        $this->writeFails = false;
        $response = $this->post($path, ['selection' => 'all', '_token' => 'csrf-token']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame([['queueAll', 42, RrdCleanupAction::Delete, null]], $this->writes);
    }

    public function testUnsupportedCleanupQueuesNothing(): void
    {
        $this->supported = false;
        $response = $this->post('/utilities/rrd-cleaner/actions/delete?all=1', ['selection' => 'all', '_token' => 'csrf-token']);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('unavailable on Windows', (string) $response->getContent());
        self::assertStringNotContainsString('>Continue<', (string) $response->getContent());
        self::assertSame([], $this->writes);
    }

    public function testCleanupThatStopsBeingSupportedBeforeTheWriteQueuesNothing(): void
    {
        // The store rechecks support inside its write, after the confirmation was offered.
        $this->supportEndsBeforeWrite = true;
        $response = $this->post('/utilities/rrd-cleaner/actions/archive?ids[]=7', ['selection' => '[7]', '_token' => 'csrf-token']);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString(RrdCleanupUnsupported::MESSAGE, (string) $response->getContent());
        self::assertSame([], $this->writes);
    }

    public function testReadFailuresAreReportedWithoutTheirDetail(): void
    {
        $this->readFails = true;
        foreach (['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/actions/archive?all=1'] as $path) {
            $response = $this->get($path);
            self::assertSame([502, 'Unable to load the RRD Cleaner. Reload before retrying.'], [$response->getStatusCode(), $response->getContent()], $path);
        }
        self::assertSame(502, $this->post('/utilities/rrd-cleaner/actions/delete?ids[]=7', ['selection' => '[7]', '_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([[], [], []], [$this->listed, $this->saved, $this->writes]);
    }

    public function testInvalidSelectionsAreRejectedBeforeReading(): void
    {
        $ids = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, RrdCleanerStore::MAX_SELECTION + 1)));
        foreach (['', '?ids[]=0', '?ids[]=x', '?ids=7', '?ids[]=7&all=1', '?all=2', '?ids[]=4294967296', '?' . $ids, '?other=1'] as $query) {
            self::assertSame(400, $this->get('/utilities/rrd-cleaner/actions/delete' . $query)->getStatusCode(), $query);
        }
        self::assertSame(404, $this->get('/utilities/rrd-cleaner/actions/delete?ids[]=404')->getStatusCode());
        self::assertSame(404, $this->get('/utilities/rrd-cleaner/actions/purge?all=1')->getStatusCode());
    }

    public function testRescanNeedsAConfirmedPostAndReportsFailures(): void
    {
        $confirmation = $this->get('/utilities/rrd-cleaner/rescan');
        self::assertSame(200, $confirmation->getStatusCode());
        self::assertStringContainsString('rebuild the list of unused RRD files', (string) $confirmation->getContent());
        self::assertSame(400, $this->get('/utilities/rrd-cleaner/rescan?clear=1')->getStatusCode());
        self::assertSame(422, $this->post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan'])->getStatusCode());
        self::assertSame(422, $this->post('/utilities/rrd-cleaner/rescan', ['selection' => 'all', '_token' => 'csrf-token'])->getStatusCode());
        self::assertNull($this->scan);
        $this->writeFails = true;
        self::assertSame(502, $this->post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token'])->getStatusCode());
        $this->writeFails = false;
        $response = $this->post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/utilities/rrd-cleaner?clear=1&scanned=1', $response->headers->get('Location'));
        self::assertSame('orphan.rrd', $this->scan[0]->name ?? null);
        self::assertSame('replaceScan', $this->writes[0][0]);
    }

    public function testLegacyEntryOnlyNavigatesAndNeverWrites(): void
    {
        $redirects = [
            '' => '/utilities/rrd-cleaner',
            '?action=actions' => '/utilities/rrd-cleaner',
            '?header=false&clear=1' => '/utilities/rrd-cleaner?clear=1',
            '?header=false&rescan=1&clear=1' => '/utilities/rrd-cleaner/rescan',
            '?action=restart' => '/utilities/rrd-cleaner/rescan',
            '?header=false&action=remall&raction=1&clear=1' => '/utilities/rrd-cleaner/actions/delete?all=1',
            '?header=false&action=arcall&raction=3&clear=1' => '/utilities/rrd-cleaner/actions/archive?all=1',
            '?header=false&filter=disk&age=604800' => '/utilities/rrd-cleaner?filter=disk&age=604800',
        ];
        foreach ($redirects as $query => $location) {
            $response = $this->get('/utilities/rrd-cleaner/legacy' . $query);
            self::assertSame(302, $response->getStatusCode(), $query);
            self::assertSame($location, $response->headers->get('Location'), $query);
        }
        foreach (['action=delete', 'action[]=remall'] as $query) {
            self::assertSame(400, $this->get('/utilities/rrd-cleaner/legacy?' . $query)->getStatusCode(), $query);
        }
        $expired = $this->kernel->handle(Request::create('/utilities/rrd-cleaner/legacy', 'POST', ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], server: ['HTTP_ORIGIN' => 'http://localhost']));
        self::assertSame(409, $expired->getStatusCode());
        self::assertSame([], $this->writes);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, string> $fields */
    private function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', ['rrd_cleaner_confirm' => $fields], server: ['HTTP_ORIGIN' => $origin]));
    }
}
