<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RrdCleanerRoutes;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RrdCleanerPreferences;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Application\Port\RrdFileInventory;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupUnsupported;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The RRD Cleaner routes and the rrdcleaner.php forwarder, through the real firewall and realm voter.

beforeEach(function (): void {
    $this->actor = null;
    $this->realms = [8, 15];
    $this->supported = true;
    $this->writeFails = false;
    $this->readFails = false;
    $this->supportEndsBeforeWrite = false;
    $this->listed = [];
    $this->saved = [];
    $this->writes = [];
    $this->scan = null;
    $this->listingStarted = false;
    $this->collector = 1;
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
        expect($files)->toBeInstanceOf(\Generator::class)
            ->and($this->listingStarted)->toBeFalse('The listing was read before the store opened its transaction');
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = ['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/actions/archive?all=1',
        '/utilities/rrd-cleaner/rescan', '/utilities/rrd-cleaner/legacy?action=remall&raction=1'];
    foreach ([[null, [8, 15], 401], [new Actor(42, 'operator'), [8], 403]] as [$actor, $realms, $status]) {
        $this->actor = $actor;
        $this->realms = $realms;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
            if ($path !== '/utilities/rrd-cleaner') {
                expect(post($path, ['selection' => 'all', '_token' => 'csrf-token'])->getStatusCode())->toBe($status, $path);
            }
        }
    }
    // The admitted case: the same account with the Utilities realm reaches the list.
    $this->actor = new Actor(42, 'operator');
    $this->realms = [8, 15];
    expect(get('/utilities/rrd-cleaner')->getStatusCode())->toBe(200)
        ->and($this->listed)->toHaveCount(1)
        ->and($this->writes)->toBe([]);
});

test('a remote collector refuses every route after admission', function (): void {
    $this->collector = 2;
    $this->actor = new Actor(42, 'operator');
    $this->realms = [8, 15];
    foreach (['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/rescan', '/utilities/rrd-cleaner/legacy?action=remall&raction=1'] as $path) {
        $response = get($path);
        expect([$response->getStatusCode(), $response->getContent()])->toBe([409, 'The RRD Cleaner is available on the primary collector only.'], $path);
    }
    expect(post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token'])->getStatusCode())->toBe(409)
        ->and([$this->listed, $this->writes])->toBe([[], []]);
    // Admission still comes first: an anonymous request is refused as anywhere else.
    $this->actor = null;
    expect(get('/utilities/rrd-cleaner')->getStatusCode())->toBe(401);
});

test('list escapes stored names and keeps the filters', function (): void {
    $response = get('/utilities/rrd-cleaner?filter=router&age=2628000&rows=10&sort_column=size&sort_direction=DESC');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $html = (string) $response->getContent();
    foreach (['router_&lt;b&gt;.rrd', 'Router &lt;i&gt;', '<i>Deleted</i>', '<em>None</em>', '<td class="right">2</td>', '<option value="2628000" selected>',
        '<option value="10" selected>', 'name="ids[]" value="7"', 'formaction="/utilities/rrd-cleaner/actions/archive"', 'action="/utilities/rrd-cleaner/actions/delete"',
        'href="/utilities/rrd-cleaner/rescan"', 'href="/utilities/rrd-cleaner/actions/delete?all=1"', '<dd>3</dd>', '<dd>2026-10-07 11:00:00</dd>', 'rel="next"'] as $text) {
        expect($html)->toContain($text);
    }
    expect($html)->not->toContain('<b>');
    $filters = $this->listed[0];
    expect([$filters->filter, $filters->age, $filters->rows, $filters->sortColumn, $filters->sortDirection])->toBe(['router', 2628000, 10, 'size', 'DESC'])
        ->and($this->saved)->toBe([['filter' => 'router', 'rows' => '10', 'page' => '1', 'sort_column' => 'size', 'sort_direction' => 'DESC', 'age' => '2628000']]);
});

test('empty list and unsupported cleanup hide the actions', function (): void {
    $this->files = [];
    $this->supported = false;
    $html = (string) get('/utilities/rrd-cleaner?queued=3&scanned=4')->getContent();
    foreach (['No unused RRD Files', 'role="alert"', '3 RRD files queued', 'Rescan complete: 4 RRD files found.'] as $text) {
        expect($html)->toContain($text);
    }
    foreach (['Delete selected', 'actions/delete?all=1'] as $text) {
        expect($html)->not->toContain($text);
    }
});

test('invalid filters are rejected', function (): void {
    foreach (['age=60', 'sort_column=rc.name', 'sort_direction=sideways', 'rows=0', 'rows=5001', 'page=0', 'filter[]=x', 'clear=2', 'queued=x', 'unknown=1'] as $query) {
        expect(get('/utilities/rrd-cleaner?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->listed)->toBe([]);
});

test('plain visit uses saved filters and clear resets them', function (): void {
    $this->preferences->expects($this->once())->method('load')->with(42)->willReturn(['filter' => 'saved', 'age' => '604800']);
    expect(get('/utilities/rrd-cleaner')->getStatusCode())->toBe(200)
        ->and([$this->listed[0]->filter, $this->listed[0]->age])->toBe(['saved', 604800])
        ->and($this->saved)->toBe([])
        ->and(get('/utilities/rrd-cleaner?clear=1')->getStatusCode())->toBe(200)
        ->and([$this->listed[1]->filter, $this->listed[1]->age])->toBe(['', 0])
        ->and($this->saved[0]['filter'])->toBe('');
});

test('selected files are queued only after a confirmed post', function (): void {
    $path = '/utilities/rrd-cleaner/actions/archive?ids[]=9&ids[]=7&ids[]=9&ids[]=404';
    $confirmation = get($path);
    expect($confirmation->getStatusCode())->toBe(200);
    $html = (string) $confirmation->getContent();
    foreach (['queue the following RRD files for archiving', '<li>router_&lt;b&gt;.rrd</li>', '<li>switch.rrd</li>', 'name="rrd_cleaner_confirm[selection]" value="[7,9]"',
        'action="/utilities/rrd-cleaner/actions/archive?ids%5B0%5D=7&amp;ids%5B1%5D=9"', 'name="rrd_cleaner_confirm[_token]"'] as $text) {
        expect($html)->toContain($text);
    }
    expect(post($path, ['selection' => '[7,9]'])->getStatusCode())->toBe(422)
        ->and(post($path, ['selection' => '[7,9]', '_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and(post($path, ['selection' => '[7,9]', '_token' => 'csrf-token', 'extra' => '1'])->getStatusCode())->toBe(422)
        ->and(post($path, ['selection' => '[7]', '_token' => 'csrf-token'])->getStatusCode())->toBe(409)
        ->and($this->writes)->toBe([]);
    $response = post($path, ['selection' => '[7,9]', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/utilities/rrd-cleaner?queued=2')
        ->and($this->writes)->toBe([['queue', 42, RrdCleanupAction::Archive, [7, 9]]]);
});

test('queue all and its failures', function (): void {
    $path = '/utilities/rrd-cleaner/actions/delete?all=1';
    expect((string) get($path)->getContent())->toContain('queue all 2 unused RRD files for deletion');
    $this->writeFails = true;
    $failed = post($path, ['selection' => 'all', '_token' => 'csrf-token']);
    expect($failed->getStatusCode())->toBe(502)
        ->and((string) $failed->getContent())->toContain('queue outcome is uncertain')
        ->and((string) $failed->getContent())->not->toContain('lock wait timeout');
    $this->writeFails = false;
    $response = post($path, ['selection' => 'all', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303)
        ->and($this->writes)->toBe([['queueAll', 42, RrdCleanupAction::Delete, null]]);
});

test('unsupported cleanup queues nothing', function (): void {
    $this->supported = false;
    $response = post('/utilities/rrd-cleaner/actions/delete?all=1', ['selection' => 'all', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(409)
        ->and((string) $response->getContent())->toContain('unavailable on Windows')
        ->and((string) $response->getContent())->not->toContain('>Continue<')
        ->and($this->writes)->toBe([]);
});

test('cleanup that stops being supported before the write queues nothing', function (): void {
    // The store rechecks support inside its write, after the confirmation was offered.
    $this->supportEndsBeforeWrite = true;
    $response = post('/utilities/rrd-cleaner/actions/archive?ids[]=7', ['selection' => '[7]', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(409)
        ->and((string) $response->getContent())->toContain(RrdCleanupUnsupported::MESSAGE)
        ->and($this->writes)->toBe([]);
});

test('read failures are reported without their detail', function (): void {
    $this->readFails = true;
    foreach (['/utilities/rrd-cleaner', '/utilities/rrd-cleaner/actions/delete?ids[]=7', '/utilities/rrd-cleaner/actions/archive?all=1'] as $path) {
        $response = get($path);
        expect([$response->getStatusCode(), $response->getContent()])->toBe([502, 'Unable to load the RRD Cleaner. Reload before retrying.'], $path);
    }
    expect(post('/utilities/rrd-cleaner/actions/delete?ids[]=7', ['selection' => '[7]', '_token' => 'csrf-token'])->getStatusCode())->toBe(502)
        ->and([$this->listed, $this->saved, $this->writes])->toBe([[], [], []]);
});

test('invalid selections are rejected before reading', function (): void {
    $ids = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, RrdCleanerStore::MAX_SELECTION + 1)));
    foreach (['', '?ids[]=0', '?ids[]=x', '?ids=7', '?ids[]=7&all=1', '?all=2', '?ids[]=4294967296', '?' . $ids, '?other=1'] as $query) {
        expect(get('/utilities/rrd-cleaner/actions/delete' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(get('/utilities/rrd-cleaner/actions/delete?ids[]=404')->getStatusCode())->toBe(404)
        ->and(get('/utilities/rrd-cleaner/actions/purge?all=1')->getStatusCode())->toBe(404);
});

test('rescan needs a confirmed post and reports failures', function (): void {
    $confirmation = get('/utilities/rrd-cleaner/rescan');
    expect($confirmation->getStatusCode())->toBe(200)
        ->and((string) $confirmation->getContent())->toContain('rebuild the list of unused RRD files')
        ->and(get('/utilities/rrd-cleaner/rescan?clear=1')->getStatusCode())->toBe(400)
        ->and(post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan'])->getStatusCode())->toBe(422)
        ->and(post('/utilities/rrd-cleaner/rescan', ['selection' => 'all', '_token' => 'csrf-token'])->getStatusCode())->toBe(422)
        ->and($this->scan)->toBeNull();
    $this->writeFails = true;
    expect(post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token'])->getStatusCode())->toBe(502);
    $this->writeFails = false;
    $response = post('/utilities/rrd-cleaner/rescan', ['selection' => 'rescan', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/utilities/rrd-cleaner?clear=1&scanned=1')
        ->and($this->scan[0]->name ?? null)->toBe('orphan.rrd')
        ->and($this->writes[0][0])->toBe('replaceScan');
});

test('legacy entry only navigates and never writes', function (): void {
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
        $response = get('/utilities/rrd-cleaner/legacy' . $query);
        expect($response->getStatusCode())->toBe(302, $query)
            ->and($response->headers->get('Location'))->toBe($location, $query);
    }
    foreach (['action=delete', 'action[]=remall'] as $query) {
        expect(get('/utilities/rrd-cleaner/legacy?' . $query)->getStatusCode())->toBe(400, $query);
    }
    $expired = $this->kernel->handle(Request::create('/utilities/rrd-cleaner/legacy', 'POST', ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], server: ['HTTP_ORIGIN' => 'http://localhost']));
    expect($expired->getStatusCode())->toBe(409)
        ->and($this->writes)->toBe([]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, string> $fields */
function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', ['rrd_cleaner_confirm' => $fields], server: ['HTTP_ORIGIN' => $origin]));
}
