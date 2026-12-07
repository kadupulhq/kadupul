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
use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorRecord;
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
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new CollectorAccessDenied(false) : $this->actor);
        $container->set(CollectorAccess::class, $access);
        $records = [
            1 => new CollectorRecord(1, false, ['name' => 'Main', 'hostname' => 'localhost', 'timezone' => '', 'notes' => '', 'processes' => 1, 'threads' => 1], false, self::REVISION),
            2 => new CollectorRecord(2, false, array_merge(array_diff_key(self::FIELDS, ['revision' => 1, '_token' => 1, 'dbpass' => 1]), ['name' => 'Edge <b>', 'dbport' => 3306, 'processes' => 1, 'threads' => 1, 'sync_interval' => 7200, 'dbretries' => 2, 'dbssl' => '']), true, self::REVISION),
        ];
        $editor = $this->createMock(CollectorEditor::class);
        $editor->method('find')->willReturnCallback(function (int $id) use ($records): ?CollectorRecord {
            $this->reads++;
            return $records[$id] ?? null;
        });
        $editor->method('findSelection')->willReturnCallback(function (array $ids) use ($records): array {
            $this->reads++;
            return array_intersect_key($records, array_flip($ids));
        });
        $editor->method('timezones')->willReturn(['Europe/Paris']);
        $editor->method('storedPassword')->willReturn(self::SECRET);
        $editor->method('save')->willReturnCallback(function (int $actor, int $id, CollectorChange $change, string $revision): void {
            $this->writes[] = ['save', $actor, $id, $change->password, $revision];
        });
        $editor->method('apply')->willReturnCallback(function (int $actor, string $operation, array $ids): bool {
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
