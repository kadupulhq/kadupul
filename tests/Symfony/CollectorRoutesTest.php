<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Port\CollectorAddressResolver;
use Kadupul\Collection\Application\Port\CollectorConnectionTester;
use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Application\Port\CollectorSynchronizer;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Application\Query\CollectorRefused;
use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorRecord;
use Kadupul\Collection\Infrastructure\Persistence\DbalCollectorEditor;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The pollers.php editor and bulk actions through their Symfony routes. */
abstract class CollectorRoutesFixture extends TestCase
{
    protected const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected const string SECRET = 'stored-remote-password';

    protected const array FIELDS = ['name' => 'Edge', 'hostname' => 'edge.example.net', 'timezone' => 'UTC', 'notes' => '', 'processes' => '1', 'threads' => '1',
        'sync_interval' => '7200', 'dbhost' => 'db.example.net', 'dbdefault' => 'cacti', 'dbuser' => 'cactiuser', 'dbpass' => '', 'dbport' => '3306', 'dbretries' => '2',
        'dbsslkey' => '', 'dbsslcert' => '', 'dbsslca' => '', 'revision' => self::REVISION, '_token' => 'csrf-token'];

    protected Kernel $kernel;

    protected ?Actor $actor;

    protected bool $denied = false;

    protected int $collector = 1;

    protected bool $complete = true;

    protected int $reads = 0;

    /** @var list<list<mixed>> */
    protected array $writes = [];

    /** @var list<string> */
    protected array $tested = [];

    /** @var array<string, \Throwable> what each mocked port throws instead of answering */
    protected array $failures = [];

    /** Actors the realm check returns after the first one, for a recheck that finds a different account. */
    protected ?Actor $recheck = null;

    protected int $authorizations = 0;

    /** @var array<int, array<string, int|string>> the settings each save wrote */
    protected array $saved = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(CollectorAccess::class);
        $access->method('authorize')->willReturnCallback(function (): Actor {
            $this->failIfSet('authorize');
            if ($this->denied) {
                throw new CollectorAccessDenied(false);
            }
            return $this->authorizations++ > 0 && $this->recheck !== null ? $this->recheck : $this->actor;
        });
        $container->set(CollectorAccess::class, $access);
        $records = [
            1 => new CollectorRecord(1, false, ['name' => 'Main', 'hostname' => 'localhost', 'timezone' => '', 'notes' => '', 'processes' => 1, 'threads' => 1], false, self::REVISION),
            2 => new CollectorRecord(2, false, array_merge(array_diff_key(self::FIELDS, ['revision' => 1, '_token' => 1, 'dbpass' => 1]), ['name' => 'Edge <b>', 'dbport' => 3306, 'processes' => 1, 'threads' => 1, 'sync_interval' => 7200, 'dbretries' => 2, 'dbssl' => '']), true, self::REVISION),
        ];
        $editor = $this->createMock(CollectorEditor::class);
        $editor->method('find')->willReturnCallback(function (int $id) use ($records): ?CollectorRecord {
            $this->failIfSet('find');
            $this->reads++;
            return $records[$id] ?? null;
        });
        $editor->method('findSelection')->willReturnCallback(function (array $ids) use ($records): array {
            $this->failIfSet('findSelection');
            $this->reads++;
            return array_intersect_key($records, array_flip($ids));
        });
        $editor->method('timezones')->willReturnCallback(function (): array {
            $this->failIfSet('timezones');
            return ['Europe/Paris'];
        });
        $editor->method('storedPassword')->willReturn(self::SECRET);
        $editor->method('save')->willReturnCallback(function (int $actor, int $id, CollectorChange $change, string $revision): void {
            $this->failIfSet('save');
            $this->writes[] = ['save', $actor, $id, $change->password, $revision];
            $this->saved[$id] = $change->settings;
        });
        $editor->method('apply')->willReturnCallback(function (int $actor, string $operation, array $ids): bool {
            $this->failIfSet('apply');
            $this->writes[] = ['apply', $actor, $operation, $ids];
            return $this->complete;
        });
        $container->set(CollectorEditor::class, $editor);
        $resolver = $this->createMock(CollectorAddressResolver::class);
        $resolver->method('reverse')->willReturnArgument(0);
        $resolver->method('forward')->willReturnArgument(0);
        $resolver->method('records')->willReturn([]);
        // Names stay unresolved, so the test never touches DNS.
        $container->set(CollectorAddressResolver::class, $resolver);
        $tester = $this->createMock(CollectorConnectionTester::class);
        $tester->method('connects')->willReturnCallback(function (array $settings, string $password): bool {
            $this->failIfSet('connects');
            $this->tested[] = $password;
            return true;
        });
        $container->set(CollectorConnectionTester::class, $tester);
        $synchronizer = $this->createMock(CollectorSynchronizer::class);
        $synchronizer->method('synchronize')->willReturnCallback(function (int $actor, array $ids): array {
            $this->writes[] = ['sync', $actor, $ids];
            return ['synchronized' => [], 'failed' => [2], 'skipped' => []];
        });
        $container->set(CollectorSynchronizer::class, $synchronizer);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => $this->collector]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** Throws the failure set for a mocked port, once. */
    protected function failIfSet(string $port): void
    {
        $failure = $this->failures[$port] ?? null;
        unset($this->failures[$port]);
        if ($failure !== null) {
            throw $failure;
        }
    }

    protected function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    protected function post(string $uri, array $fields): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}

pest()->extend(CollectorRoutesFixture::class);

test('anonymous and unauthorized requests stop before any read', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/data-collection/collectors/2/edit', '/data-collection/collectors/timezones?term=Eu', '/data-collection/collectors/actions/delete?ids[]=2', '/data-collection/collectors/legacy?action=edit&id=2'] as $path) {
            expect($this->get($path)->getStatusCode())->toBe($status, $path);
        }
        expect($this->post('/data-collection/collectors/2/connection-test', ['collector' => self::FIELDS])->getStatusCode())->toBe($status);
    }
    expect($this->reads)->toBe(0);
    expect($this->writes)->toBe([]);
    expect($this->tested)->toBe([]);
});

test('the editor escapes data never renders the password and saves', function (): void {
    $page = (string) $this->get('/data-collection/collectors/2/edit')->getContent();
    expect($page)->toContain('Edge &lt;b&gt;');
    self::assertStringNotContainsString(self::SECRET, $page);
    expect($this->get('/data-collection/collectors/9/edit')->getStatusCode())->toBe(404);
    expect($this->post('/data-collection/collectors/2/edit', ['collector' => array_diff_key(self::FIELDS, ['_token' => 1])])->getStatusCode())->toBe(422);
    expect($this->post('/data-collection/collectors/2/edit', ['collector' => ['dbport' => '70000'] + self::FIELDS])->getStatusCode())->toBe(422);
    expect($this->writes)->toBe([]);
    $saved = $this->post('/data-collection/collectors/2/edit', ['collector' => self::FIELDS]);
    expect($saved->headers->get('Location'))->toBe('/data-collection/collectors/2/edit?saved=1');
    expect((string) $this->get('/data-collection/collectors/2/edit?saved=1')->getContent())->toContain('<output>Save Successful.</output>');
    // A blank password keeps the stored one.
    expect($this->writes)->toBe([['save', 42, 2, null, self::REVISION]]);
    // The clear box empties it, as blanking the old prefilled field did; a typed password wins.
    $this->post('/data-collection/collectors/2/edit', ['collector' => ['dbpass_clear' => '1'] + self::FIELDS]);
    $this->post('/data-collection/collectors/2/edit', ['collector' => ['dbpass_clear' => '1', 'dbpass' => 'typed-password'] + self::FIELDS]);
    expect([$this->writes[1][3], $this->writes[2][3]])->toBe(['', 'typed-password']);
});

test('the connection test is a post that never saves or echoes the password', function (): void {
    expect($this->get('/data-collection/collectors/2/connection-test')->getStatusCode())->toBe(405);
    expect($this->post('/data-collection/collectors/2/connection-test', ['collector' => array_diff_key(self::FIELDS, ['_token' => 1])])->getStatusCode())->toBe(422);
    expect($this->post('/data-collection/collectors/1/connection-test', ['collector' => self::FIELDS])->getStatusCode())->toBe(400);
    $page = $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbpass' => 'typed-password'] + self::FIELDS]);
    expect($page->getStatusCode())->toBe(200);
    self::assertStringNotContainsString('typed-password', (string) $page->getContent());
    expect((string) $page->getContent())->toContain('<output id="collector-connection-result">Connection Successful</output>');
    // Unchanged settings reuse the stored password.
    $this->post('/data-collection/collectors/2/connection-test', ['collector' => self::FIELDS]);
    expect($this->tested)->toBe(['typed-password', self::SECRET]);
    expect($this->writes)->toBe([]);
});

test('the stored password is only tested against the stored connection settings', function (): void {
    foreach (['dbhost' => 'other.example.net', 'dbport' => '3307', 'dbuser' => 'other', 'dbdefault' => 'other', 'dbssl' => '1', 'dbsslca' => '/tmp/ca.pem'] as $field => $value) {
        $page = $this->post('/data-collection/collectors/2/connection-test', ['collector' => [$field => $value] + self::FIELDS]);
        expect($page->getStatusCode())->toBe(422, $field);
        expect((string) $page->getContent())->toContain('Enter the remote database password to test changed connection settings.');
    }
    expect($this->tested)->toBe([]);
    $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbhost' => 'other.example.net', 'dbpass' => 'typed-password'] + self::FIELDS]);
    $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbhost' => 'other.example.net', 'dbpass_clear' => '1'] + self::FIELDS]);
    expect($this->tested)->toBe(['typed-password', '']);
});

test('bulk actions confirm then apply with csrf', function (): void {
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}'];
    expect($this->get('/data-collection/collectors/actions/disable?ids[]=2')->getStatusCode())->toBe(200);
    expect($this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields])->getStatusCode())->toBe(422);
    expect($this->get('/data-collection/collectors/actions/disable?ids[]=2%27')->getStatusCode())->toBe(400);
    expect($this->get('/data-collection/collectors/actions/disable?ids[]=9')->getStatusCode())->toBe(404);
    expect($this->writes)->toBe([]);
    $done = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['_token' => 'csrf-token']]);
    expect([$done->getStatusCode(), $this->writes])->toBe([303, [['apply', 42, 'disable', [2]]]]);
});

test('a committed change with a failed follow up is reported as saved', function (): void {
    $this->complete = false;
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
    $done = $this->post('/data-collection/collectors/actions/delete?ids[]=2', ['collection_collector_action' => $fields]);
    expect($done->getStatusCode())->toBe(200);
    expect((string) $done->getContent())->toContain('The change was saved, but a follow-up step failed. Check the log.');
    expect($this->writes)->toBe([['apply', 42, 'delete', [2]]]);
});

test('changes on a remote collector are refused before the form is processed', function (): void {
    $this->collector = 2;
    expect($this->get('/data-collection/collectors/2/edit')->getStatusCode())->toBe(200);
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
    foreach ([
        '/data-collection/collectors/2/edit' => ['collector' => self::FIELDS],
        '/data-collection/collectors/actions/disable?ids[]=2' => ['collection_collector_action' => $fields],
        '/data-collection/collectors/actions/delete?ids[]=2' => ['collection_collector_action' => $fields],
    ] as $path => $body) {
        $refused = $this->post($path, $body);
        expect($refused->getStatusCode())->toBe(409, $path);
        expect($refused->getContent())->toBe('Data Collectors can only be changed on the Main Data Collector.', $path);
    }
    expect($this->writes)->toBe([]);
});

test('full sync reports failures and runs only on the main collector', function (): void {
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
    $failed = $this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields]);
    expect($failed->getStatusCode())->toBe(502);
    expect((string) $failed->getContent())->toContain('Edge &lt;b&gt;');
    $this->collector = 2;
    expect($this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields])->getStatusCode())->toBe(409);
    expect($this->writes)->toBe([['sync', 42, [2]]]);
});

test('legacy urls reach the matching pages and old posts do not write', function (): void {
    expect($this->get('/data-collection/collectors/legacy?action=edit&id=2')->headers->get('Location'))->toBe('/data-collection/collectors/2/edit');
    $bulk = $this->post('/data-collection/collectors/legacy', ['action' => 'actions', 'drp_action' => '5', 'chk_2' => 'on']);
    expect([$bulk->getStatusCode(), $bulk->headers->get('Location')])->toBe([303, '/data-collection/collectors/actions/clear-statistics?ids%5B0%5D=2']);
    expect($this->post('/data-collection/collectors/legacy', ['action' => 'save', 'id' => '2'])->getStatusCode())->toBe(409);
    expect($this->get('/data-collection/collectors/legacy?action=ping&id=2')->getStatusCode())->toBe(400);
    expect($this->get('/data-collection/collectors/legacy?action=edit')->getStatusCode())->toBe(400);
    expect((string) $this->get('/data-collection/collectors/timezones?term=Eu')->getContent())->toBe('[{"label":"Europe\/Paris","value":"Europe\/Paris"}]');
    expect($this->writes)->toBe([]);
});

test('an unfinished realm check is a 502 and an expired sign in a 401 on every route', function (): void {
    $routes = [
        fn(): Response => $this->get('/data-collection/collectors/2/edit'),
        fn(): Response => $this->post('/data-collection/collectors/2/connection-test', ['collector' => self::FIELDS]),
        fn(): Response => $this->get('/data-collection/collectors/timezones?term=Eu'),
        fn(): Response => $this->get('/data-collection/collectors/actions/delete?ids[]=2'),
        fn(): Response => $this->get('/data-collection/collectors/legacy?action=edit&id=2'),
    ];
    foreach ([[new \RuntimeException('realm tables unavailable'), 502, 'Unable to load the Data Collector. Reload before retrying.'], [new CollectorAccessDenied(true), 401, 'Access denied.']] as [$failure, $status, $message]) {
        foreach ($routes as $index => $route) {
            $this->failures['authorize'] = $failure;
            $response = $route();
            expect([$response->getStatusCode(), $response->getContent()])->toBe([$status, $message], (string) $index);
            expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        }
    }
    expect([$this->reads, $this->writes, $this->tested])->toBe([0, [], []]);
});

test('failed reads are reported without writing', function (): void {
    $this->failures['find'] = new \RuntimeException('poller table unavailable');
    $failed = $this->get('/data-collection/collectors/2/edit');
    expect([$failed->getStatusCode(), $failed->getContent()])->toBe([502, 'Unable to load the Data Collector. Reload before retrying.']);
    expect($this->post('/data-collection/collectors/9/connection-test', ['collector' => self::FIELDS])->getStatusCode())->toBe(404);
    $this->failures['findSelection'] = new \RuntimeException('poller table unavailable');
    expect($this->get('/data-collection/collectors/actions/enable?ids[]=2')->getStatusCode())->toBe(502);
    $this->failures['timezones'] = new \RuntimeException('time zone tables unavailable');
    expect($this->get('/data-collection/collectors/timezones?term=Eu')->getStatusCode())->toBe(502);
    // The editor still opens without its time zone suggestions.
    $this->failures['timezones'] = new \RuntimeException('time zone tables unavailable');
    $page = $this->get('/data-collection/collectors/2/edit');
    expect($page->getStatusCode())->toBe(200);
    expect((string) $page->getContent())->toContain('<datalist id="collector-timezones"></datalist>');
    // A test that could not run is reported as a failed connection.
    $this->failures['connects'] = new \RuntimeException('driver missing');
    $tested = $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbpass' => 'typed-password'] + self::FIELDS]);
    expect($tested->getStatusCode())->toBe(200);
    expect((string) $tested->getContent())->toContain('Connection Failed');
    expect($this->writes)->toBe([]);
});

test('a time zone term must be short text', function (): void {
    foreach (['/data-collection/collectors/timezones?term[]=Eu', '/data-collection/collectors/timezones?term=' . str_repeat('e', 41)] as $path) {
        $refused = $this->get($path);
        expect([$refused->getStatusCode(), $refused->getContent()])->toBe([400, 'Invalid list filters.'], $path);
    }
    expect((string) $this->get('/data-collection/collectors/timezones?term=' . str_repeat('e', 40))->getContent())->toBe('[{"label":"Europe\/Paris","value":"Europe\/Paris"}]');
});

test('a head request sends no body', function (): void {
    $head = $this->kernel->handle(Request::create('/data-collection/collectors/2/edit', 'HEAD'));
    expect([$head->getStatusCode(), $head->getContent()])->toBe([200, '']);
});

test('each save outcome has its own status and message', function (): void {
    foreach ([
        [new CollectorAccessDenied(false), 403, 'Access denied.'],
        [new CollectorAccessDenied(true), 401, 'Access denied.'],
        [new CollectorRefused([['You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.', ['%hostname%' => 'edge.example.net']]]), 422, 'You have already used this hostname &#039;edge.example.net&#039;. Please enter a non-duplicate hostname.'],
        [new \InvalidArgumentException(DbalCollectorEditor::STALE), 409, 'The Data Collector changed since you opened this form. Reload before saving.'],
        [new \InvalidArgumentException('Data Collector not found.'), 404, 'Data Collector not found.'],
        [new \InvalidArgumentException('Invalid Data Collector settings.'), 422, 'Invalid Data Collector settings.'],
        [new \RuntimeException('connection lost'), 502, 'Save outcome is uncertain. Reload before retrying.'],
    ] as [$failure, $status, $message]) {
        $this->failures['save'] = $failure;
        $response = $this->post('/data-collection/collectors/2/edit', ['collector' => self::FIELDS]);
        expect($response->getStatusCode())->toBe($status, $message);
        expect((string) $response->getContent())->toContain($message);
    }
    $extra = $this->post('/data-collection/collectors/2/edit', ['collector' => self::FIELDS + ['disabled' => 'on']]);
    expect($extra->getStatusCode())->toBe(422);
    expect((string) $extra->getContent())->toContain('Unexpected fields were submitted.');
    expect($this->writes)->toBe([]);
});

test('the main collector shows the default zone and saves only its common fields', function (): void {
    $zone = ini_get('date.timezone');
    ini_set('date.timezone', 'America/Denver');
    try {
        $page = (string) $this->get('/data-collection/collectors/1/edit')->getContent();
    } finally {
        ini_set('date.timezone', (string) $zone);
    }
    self::assertMatchesRegularExpression('/name="collector\[timezone\]"[^>]*value="America\/Denver"/', $page);
    self::assertStringNotContainsString('collector[dbhost]', $page);
    $fields = array_intersect_key(self::FIELDS, array_flip(['timezone', 'notes', 'processes', 'threads', 'revision', '_token'])) + ['name' => 'Main', 'hostname' => 'main'];
    $saved = $this->post('/data-collection/collectors/1/edit', ['collector' => $fields]);
    // A short host name saves with the legacy insecurity warning.
    expect([$saved->getStatusCode(), $saved->headers->get('Location')])->toBe([303, '/data-collection/collectors/1/edit?saved=1&insecure=1']);
    expect($this->writes)->toBe([['save', 42, 1, null, self::REVISION]]);
    expect($this->saved[1])->toBe(['name' => 'Main', 'hostname' => 'main', 'timezone' => 'UTC', 'notes' => '', 'processes' => 1, 'threads' => 1]);
});

test('each bulk outcome has its own status and message', function (): void {
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
    foreach ([
        [new CollectorAccessDenied(true), 401, 'Access denied.'],
        [new \InvalidArgumentException(DbalCollectorEditor::SELECTION_CHANGED), 409, 'One or more selected Data Collectors changed since you opened this page. Reload before retrying.'],
        [new \InvalidArgumentException(DbalCollectorEditor::MISSING), 404, 'One or more selected Data Collectors no longer exist.'],
        [new \InvalidArgumentException('The Main Data Collector cannot be disabled.'), 422, 'The Main Data Collector cannot be disabled.'],
        [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the Data Collector list before retrying.'],
    ] as [$failure, $status, $message]) {
        $this->failures['apply'] = $failure;
        $response = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields]);
        expect($response->getStatusCode())->toBe($status, $message);
        expect((string) $response->getContent())->toContain($message);
    }
    $extra = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['operation' => 'delete']]);
    expect($extra->getStatusCode())->toBe(422);
    expect((string) $extra->getContent())->toContain('Unexpected fields were submitted.');
    expect($this->writes)->toBe([]);
});

test('full sync stops when the recheck finds another account', function (): void {
    $this->recheck = new Actor(43, 'other');
    $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
    $refused = $this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields]);
    expect([$refused->getStatusCode(), $refused->getContent()])->toBe([403, 'Access denied.']);
    expect($this->writes)->toBe([]);
});

test('legacy list urls keep only plain filters and refuse malformed actions', function (): void {
    $list = $this->get('/data-collection/collectors/legacy?filter=edge&rows=25&page=&sort_column[]=name&sort_direction=DESC&other=1');
    expect([$list->getStatusCode(), $list->headers->get('Location')])->toBe([302, '/data-collection/collectors?filter=edge&rows=25&sort_direction=DESC']);
    expect($this->get('/data-collection/collectors/legacy?action=ajax_tz&term=Eu')->headers->get('Location'))->toBe('/data-collection/collectors/timezones?term=Eu');
    expect($this->get('/data-collection/collectors/legacy?action[]=edit')->getStatusCode())->toBe(400);
    foreach ([['action' => 'actions', 'drp_action' => '9', 'chk_2' => 'on'], ['action' => 'actions', 'drp_action' => '1']] as $fields) {
        expect($this->post('/data-collection/collectors/legacy', $fields)->getStatusCode())->toBe(400);
    }
    expect($this->writes)->toBe([]);
});

test('a malformed selection is refused before any write', function (): void {
    $over = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, 101)));
    foreach (['ids[a]=2', $over, 'ids[]=0', 'ids=2'] as $query) {
        $refused = $this->get('/data-collection/collectors/actions/disable?' . $query);
        expect([$refused->getStatusCode(), $refused->getContent()])->toBe([400, 'Invalid Data Collector selection.'], $query);
    }
    expect($this->get('/data-collection/collectors/actions/disable')->getContent())->toBe('Select at least one Data Collector.');
    foreach ([
        'not JSON' => ['selection' => '[2', 'revisions' => '{"2":"' . self::REVISION . '"}'],
        'another selection' => ['selection' => '[3]', 'revisions' => '{"2":"' . self::REVISION . '"}'],
        'revision for another collector' => ['selection' => '[2]', 'revisions' => '{"3":"' . self::REVISION . '"}'],
        'revision that is not text' => ['selection' => '[2]', 'revisions' => '{"2":5}'],
    ] as $case => $fields) {
        $refused = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['_token' => 'csrf-token']]);
        expect($refused->getStatusCode())->toBe(422, $case);
        self::assertStringContainsString('Invalid Data Collector selection.', (string) $refused->getContent(), $case);
    }
    expect($this->writes)->toBe([]);
});
