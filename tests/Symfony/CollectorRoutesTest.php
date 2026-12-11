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
final class CollectorRoutesTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string SECRET = 'stored-remote-password';
    private const array FIELDS = ['name' => 'Edge', 'hostname' => 'edge.example.net', 'timezone' => 'UTC', 'notes' => '', 'processes' => '1', 'threads' => '1',
        'sync_interval' => '7200', 'dbhost' => 'db.example.net', 'dbdefault' => 'cacti', 'dbuser' => 'cactiuser', 'dbpass' => '', 'dbport' => '3306', 'dbretries' => '2',
        'dbsslkey' => '', 'dbsslcert' => '', 'dbsslca' => '', 'revision' => self::REVISION, '_token' => 'csrf-token'];

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $collector = 1;
    private bool $complete = true;
    private int $reads = 0;
    /** @var list<list<mixed>> */
    private array $writes = [];
    /** @var list<string> */
    private array $tested = [];
    /** @var array<string, \Throwable> what each mocked port throws instead of answering */
    private array $failures = [];
    /** Actors the realm check returns after the first one, for a recheck that finds a different account. */
    private ?Actor $recheck = null;
    private int $authorizations = 0;
    /** @var array<int, array<string, int|string>> the settings each save wrote */
    private array $saved = [];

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

    public function testAnonymousAndUnauthorizedRequestsStopBeforeAnyRead(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach (['/data-collection/collectors/2/edit', '/data-collection/collectors/timezones?term=Eu', '/data-collection/collectors/actions/delete?ids[]=2', '/data-collection/collectors/legacy?action=edit&id=2'] as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
            }
            self::assertSame($status, $this->post('/data-collection/collectors/2/connection-test', ['collector' => self::FIELDS])->getStatusCode());
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->tested);
    }

    public function testTheEditorEscapesDataNeverRendersThePasswordAndSaves(): void
    {
        $page = (string) $this->get('/data-collection/collectors/2/edit')->getContent();
        self::assertStringContainsString('Edge &lt;b&gt;', $page);
        self::assertStringNotContainsString(self::SECRET, $page);
        self::assertSame(404, $this->get('/data-collection/collectors/9/edit')->getStatusCode());
        self::assertSame(422, $this->post('/data-collection/collectors/2/edit', ['collector' => array_diff_key(self::FIELDS, ['_token' => 1])])->getStatusCode());
        self::assertSame(422, $this->post('/data-collection/collectors/2/edit', ['collector' => ['dbport' => '70000'] + self::FIELDS])->getStatusCode());
        self::assertSame([], $this->writes);
        $saved = $this->post('/data-collection/collectors/2/edit', ['collector' => self::FIELDS]);
        self::assertSame('/data-collection/collectors/2/edit?saved=1', $saved->headers->get('Location'));
        self::assertStringContainsString('<output>Save Successful.</output>', (string) $this->get('/data-collection/collectors/2/edit?saved=1')->getContent());
        // A blank password keeps the stored one.
        self::assertSame([['save', 42, 2, null, self::REVISION]], $this->writes);
        // The clear box empties it, as blanking the old prefilled field did; a typed password wins.
        $this->post('/data-collection/collectors/2/edit', ['collector' => ['dbpass_clear' => '1'] + self::FIELDS]);
        $this->post('/data-collection/collectors/2/edit', ['collector' => ['dbpass_clear' => '1', 'dbpass' => 'typed-password'] + self::FIELDS]);
        self::assertSame(['', 'typed-password'], [$this->writes[1][3], $this->writes[2][3]]);
    }

    public function testTheConnectionTestIsAPostThatNeverSavesOrEchoesThePassword(): void
    {
        self::assertSame(405, $this->get('/data-collection/collectors/2/connection-test')->getStatusCode());
        self::assertSame(422, $this->post('/data-collection/collectors/2/connection-test', ['collector' => array_diff_key(self::FIELDS, ['_token' => 1])])->getStatusCode());
        self::assertSame(400, $this->post('/data-collection/collectors/1/connection-test', ['collector' => self::FIELDS])->getStatusCode());
        $page = $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbpass' => 'typed-password'] + self::FIELDS]);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString('typed-password', (string) $page->getContent());
        self::assertStringContainsString('<output id="collector-connection-result">Connection Successful</output>', (string) $page->getContent());
        // Unchanged settings reuse the stored password.
        $this->post('/data-collection/collectors/2/connection-test', ['collector' => self::FIELDS]);
        self::assertSame(['typed-password', self::SECRET], $this->tested);
        self::assertSame([], $this->writes);
    }

    public function testTheStoredPasswordIsOnlyTestedAgainstTheStoredConnectionSettings(): void
    {
        foreach (['dbhost' => 'other.example.net', 'dbport' => '3307', 'dbuser' => 'other', 'dbdefault' => 'other', 'dbssl' => '1', 'dbsslca' => '/tmp/ca.pem'] as $field => $value) {
            $page = $this->post('/data-collection/collectors/2/connection-test', ['collector' => [$field => $value] + self::FIELDS]);
            self::assertSame(422, $page->getStatusCode(), $field);
            self::assertStringContainsString('Enter the remote database password to test changed connection settings.', (string) $page->getContent());
        }
        self::assertSame([], $this->tested);
        $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbhost' => 'other.example.net', 'dbpass' => 'typed-password'] + self::FIELDS]);
        $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbhost' => 'other.example.net', 'dbpass_clear' => '1'] + self::FIELDS]);
        self::assertSame(['typed-password', ''], $this->tested);
    }

    public function testBulkActionsConfirmThenApplyWithCsrf(): void
    {
        $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}'];
        self::assertSame(200, $this->get('/data-collection/collectors/actions/disable?ids[]=2')->getStatusCode());
        self::assertSame(422, $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields])->getStatusCode());
        self::assertSame(400, $this->get('/data-collection/collectors/actions/disable?ids[]=2%27')->getStatusCode());
        self::assertSame(404, $this->get('/data-collection/collectors/actions/disable?ids[]=9')->getStatusCode());
        self::assertSame([], $this->writes);
        $done = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['_token' => 'csrf-token']]);
        self::assertSame([303, [['apply', 42, 'disable', [2]]]], [$done->getStatusCode(), $this->writes]);
    }

    public function testACommittedChangeWithAFailedFollowUpIsReportedAsSaved(): void
    {
        $this->complete = false;
        $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
        $done = $this->post('/data-collection/collectors/actions/delete?ids[]=2', ['collection_collector_action' => $fields]);
        self::assertSame(200, $done->getStatusCode());
        self::assertStringContainsString('The change was saved, but a follow-up step failed. Check the log.', (string) $done->getContent());
        self::assertSame([['apply', 42, 'delete', [2]]], $this->writes);
    }

    public function testChangesOnARemoteCollectorAreRefusedBeforeTheFormIsProcessed(): void
    {
        $this->collector = 2;
        self::assertSame(200, $this->get('/data-collection/collectors/2/edit')->getStatusCode());
        $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
        foreach ([
            '/data-collection/collectors/2/edit' => ['collector' => self::FIELDS],
            '/data-collection/collectors/actions/disable?ids[]=2' => ['collection_collector_action' => $fields],
            '/data-collection/collectors/actions/delete?ids[]=2' => ['collection_collector_action' => $fields],
        ] as $path => $body) {
            $refused = $this->post($path, $body);
            self::assertSame(409, $refused->getStatusCode(), $path);
            self::assertSame('Data Collectors can only be changed on the Main Data Collector.', $refused->getContent(), $path);
        }
        self::assertSame([], $this->writes);
    }

    public function testFullSyncReportsFailuresAndRunsOnlyOnTheMainCollector(): void
    {
        $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
        $failed = $this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields]);
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringContainsString('Edge &lt;b&gt;', (string) $failed->getContent());
        $this->collector = 2;
        self::assertSame(409, $this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields])->getStatusCode());
        self::assertSame([['sync', 42, [2]]], $this->writes);
    }

    public function testLegacyUrlsReachTheMatchingPagesAndOldPostsDoNotWrite(): void
    {
        self::assertSame('/data-collection/collectors/2/edit', $this->get('/data-collection/collectors/legacy?action=edit&id=2')->headers->get('Location'));
        $bulk = $this->post('/data-collection/collectors/legacy', ['action' => 'actions', 'drp_action' => '5', 'chk_2' => 'on']);
        self::assertSame([303, '/data-collection/collectors/actions/clear-statistics?ids%5B0%5D=2'], [$bulk->getStatusCode(), $bulk->headers->get('Location')]);
        self::assertSame(409, $this->post('/data-collection/collectors/legacy', ['action' => 'save', 'id' => '2'])->getStatusCode());
        self::assertSame(400, $this->get('/data-collection/collectors/legacy?action=ping&id=2')->getStatusCode());
        self::assertSame(400, $this->get('/data-collection/collectors/legacy?action=edit')->getStatusCode());
        self::assertSame('[{"label":"Europe\/Paris","value":"Europe\/Paris"}]', (string) $this->get('/data-collection/collectors/timezones?term=Eu')->getContent());
        self::assertSame([], $this->writes);
    }

    public function testAnUnfinishedRealmCheckIsA502AndAnExpiredSignInA401OnEveryRoute(): void
    {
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
                self::assertSame([$status, $message], [$response->getStatusCode(), $response->getContent()], (string) $index);
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            }
        }
        self::assertSame([0, [], []], [$this->reads, $this->writes, $this->tested]);
    }

    public function testFailedReadsAreReportedWithoutWriting(): void
    {
        $this->failures['find'] = new \RuntimeException('poller table unavailable');
        $failed = $this->get('/data-collection/collectors/2/edit');
        self::assertSame([502, 'Unable to load the Data Collector. Reload before retrying.'], [$failed->getStatusCode(), $failed->getContent()]);
        self::assertSame(404, $this->post('/data-collection/collectors/9/connection-test', ['collector' => self::FIELDS])->getStatusCode());
        $this->failures['findSelection'] = new \RuntimeException('poller table unavailable');
        self::assertSame(502, $this->get('/data-collection/collectors/actions/enable?ids[]=2')->getStatusCode());
        $this->failures['timezones'] = new \RuntimeException('time zone tables unavailable');
        self::assertSame(502, $this->get('/data-collection/collectors/timezones?term=Eu')->getStatusCode());
        // The editor still opens without its time zone suggestions.
        $this->failures['timezones'] = new \RuntimeException('time zone tables unavailable');
        $page = $this->get('/data-collection/collectors/2/edit');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<datalist id="collector-timezones"></datalist>', (string) $page->getContent());
        // A test that could not run is reported as a failed connection.
        $this->failures['connects'] = new \RuntimeException('driver missing');
        $tested = $this->post('/data-collection/collectors/2/connection-test', ['collector' => ['dbpass' => 'typed-password'] + self::FIELDS]);
        self::assertSame(200, $tested->getStatusCode());
        self::assertStringContainsString('Connection Failed', (string) $tested->getContent());
        self::assertSame([], $this->writes);
    }

    public function testATimeZoneTermMustBeShortText(): void
    {
        foreach (['/data-collection/collectors/timezones?term[]=Eu', '/data-collection/collectors/timezones?term=' . str_repeat('e', 41)] as $path) {
            $refused = $this->get($path);
            self::assertSame([400, 'Invalid list filters.'], [$refused->getStatusCode(), $refused->getContent()], $path);
        }
        self::assertSame('[{"label":"Europe\/Paris","value":"Europe\/Paris"}]', (string) $this->get('/data-collection/collectors/timezones?term=' . str_repeat('e', 40))->getContent());
    }

    public function testAHeadRequestSendsNoBody(): void
    {
        $head = $this->kernel->handle(Request::create('/data-collection/collectors/2/edit', 'HEAD'));
        self::assertSame([200, ''], [$head->getStatusCode(), $head->getContent()]);
    }

    public function testEachSaveOutcomeHasItsOwnStatusAndMessage(): void
    {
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
            self::assertSame($status, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $response->getContent());
        }
        $extra = $this->post('/data-collection/collectors/2/edit', ['collector' => self::FIELDS + ['disabled' => 'on']]);
        self::assertSame(422, $extra->getStatusCode());
        self::assertStringContainsString('Unexpected fields were submitted.', (string) $extra->getContent());
        self::assertSame([], $this->writes);
    }

    public function testTheMainCollectorShowsTheDefaultZoneAndSavesOnlyItsCommonFields(): void
    {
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
        self::assertSame([303, '/data-collection/collectors/1/edit?saved=1&insecure=1'], [$saved->getStatusCode(), $saved->headers->get('Location')]);
        self::assertSame([['save', 42, 1, null, self::REVISION]], $this->writes);
        self::assertSame(['name' => 'Main', 'hostname' => 'main', 'timezone' => 'UTC', 'notes' => '', 'processes' => 1, 'threads' => 1], $this->saved[1]);
    }

    public function testEachBulkOutcomeHasItsOwnStatusAndMessage(): void
    {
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
            self::assertSame($status, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $response->getContent());
        }
        $extra = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['operation' => 'delete']]);
        self::assertSame(422, $extra->getStatusCode());
        self::assertStringContainsString('Unexpected fields were submitted.', (string) $extra->getContent());
        self::assertSame([], $this->writes);
    }

    public function testFullSyncStopsWhenTheRecheckFindsAnotherAccount(): void
    {
        $this->recheck = new Actor(43, 'other');
        $fields = ['selection' => '[2]', 'revisions' => '{"2":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
        $refused = $this->post('/data-collection/collectors/actions/sync?ids[]=2', ['collection_collector_action' => $fields]);
        self::assertSame([403, 'Access denied.'], [$refused->getStatusCode(), $refused->getContent()]);
        self::assertSame([], $this->writes);
    }

    public function testLegacyListUrlsKeepOnlyPlainFiltersAndRefuseMalformedActions(): void
    {
        $list = $this->get('/data-collection/collectors/legacy?filter=edge&rows=25&page=&sort_column[]=name&sort_direction=DESC&other=1');
        self::assertSame([302, '/data-collection/collectors?filter=edge&rows=25&sort_direction=DESC'], [$list->getStatusCode(), $list->headers->get('Location')]);
        self::assertSame('/data-collection/collectors/timezones?term=Eu', $this->get('/data-collection/collectors/legacy?action=ajax_tz&term=Eu')->headers->get('Location'));
        self::assertSame(400, $this->get('/data-collection/collectors/legacy?action[]=edit')->getStatusCode());
        foreach ([['action' => 'actions', 'drp_action' => '9', 'chk_2' => 'on'], ['action' => 'actions', 'drp_action' => '1']] as $fields) {
            self::assertSame(400, $this->post('/data-collection/collectors/legacy', $fields)->getStatusCode());
        }
        self::assertSame([], $this->writes);
    }

    public function testAMalformedSelectionIsRefusedBeforeAnyWrite(): void
    {
        $over = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, 101)));
        foreach (['ids[a]=2', $over, 'ids[]=0', 'ids=2'] as $query) {
            $refused = $this->get('/data-collection/collectors/actions/disable?' . $query);
            self::assertSame([400, 'Invalid Data Collector selection.'], [$refused->getStatusCode(), $refused->getContent()], $query);
        }
        self::assertSame('Select at least one Data Collector.', $this->get('/data-collection/collectors/actions/disable')->getContent());
        foreach ([
            'not JSON' => ['selection' => '[2', 'revisions' => '{"2":"' . self::REVISION . '"}'],
            'another selection' => ['selection' => '[3]', 'revisions' => '{"2":"' . self::REVISION . '"}'],
            'revision for another collector' => ['selection' => '[2]', 'revisions' => '{"3":"' . self::REVISION . '"}'],
            'revision that is not text' => ['selection' => '[2]', 'revisions' => '{"2":5}'],
        ] as $case => $fields) {
            $refused = $this->post('/data-collection/collectors/actions/disable?ids[]=2', ['collection_collector_action' => $fields + ['_token' => 'csrf-token']]);
            self::assertSame(422, $refused->getStatusCode(), $case);
            self::assertStringContainsString('Invalid Data Collector selection.', (string) $refused->getContent(), $case);
        }
        self::assertSame([], $this->writes);
    }

    /** Throws the failure set for a mocked port, once. */
    private function failIfSet(string $port): void
    {
        $failure = $this->failures[$port] ?? null;
        unset($this->failures[$port]);
        if ($failure !== null) {
            throw $failure;
        }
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
