<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverActivity;
use Kadupul\Platform\Application\Port\NotificationReceiverStore;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\NotificationReceiver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The managers.php list actions and Notifications and Logs tabs through their Symfony routes. */
final class NotificationReceiverTabRoutesTest extends TestCase
{
    // cactiNotifyDeviceDown exactly as the MIB parser stores CACTI-MIB in snmpagent_cache.
    private const string STORED_OID = '.1.3.6.1.4.1.23925.3.2.2';
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    private int $collector = 1;
    /** @var list<list<mixed>> */
    private array $writes = [];
    /** @var list<array<string, mixed>> */
    private array $filters = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(NotificationReceiverAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new NotificationReceiverAccessDenied(false) : $this->actor);
        $container->set(NotificationReceiverAccess::class, $access);
        $receiver = new NotificationReceiver(7, 'Core <b>', 'trap.example.net', false, 31, 2, '[None]', '[None]', '', 162, 1, '', self::REVISION);
        $store = $this->createMock(NotificationReceiverStore::class);
        $store->method('find')->willReturnCallback(function (int $id) use ($receiver): ?NotificationReceiver {
            $this->reads++;
            return $id === 7 ? $receiver : null;
        });
        $store->method('findSelection')->willReturnCallback(function (array $ids) use ($receiver): array {
            $this->reads++;
            return array_intersect_key([7 => $receiver], array_flip($ids));
        });
        $store->method('apply')->willReturnCallback(function (int $actor, string $operation, array $ids, array $revisions): void {
            $this->writes[] = ['apply', $actor, $operation, $ids, $revisions];
        });
        $container->set(NotificationReceiverStore::class, $store);
        $activity = $this->createMock(NotificationReceiverActivity::class);
        $activity->method('mibs')->willReturn(['IF-MIB']);
        $activity->method('defaultRows')->willReturn(30);
        $activity->method('notifications')->willReturnCallback(function (int $id, array $filters): array {
            $this->filters[] = $filters;
            return ['records' => [['oid' => '1.3.6.1.6.3.1.1.5.3', 'name' => 'link<Down>', 'mib' => 'IF-MIB', 'kind' => 'Notification', 'max_access' => 'accessible-for-notify', 'description' => '', 'monitored' => true]], 'total' => 1];
        });
        $activity->method('log')->willReturnCallback(function (int $id, array $filters): array {
            $this->filters[] = $filters;
            return ['records' => [['id' => 1, 'time' => 0, 'severity' => 4, 'notification' => 'linkDown', 'description' => '', 'varbinds' => '<script>x</script>']], 'total' => 1];
        });
        $activity->method('findNotifications')->willReturnCallback(fn(array $oids): array => array_intersect_key(['1.3.6.1.6.3.1.1.5.3' => ['name' => 'linkDown', 'mib' => 'IF-MIB'], self::STORED_OID => ['name' => 'cactiNotifyDeviceDown', 'mib' => 'CACTI-MIB']], array_flip($oids)));
        $activity->method('setForwarding')->willReturnCallback(function (int $actor, int $id, array $oids, bool $forward): void {
            $this->writes[] = ['forward', $actor, $id, $oids, $forward];
        });
        $activity->method('purgeLog')->willReturnCallback(function (int $actor, int $id): void {
            $this->writes[] = ['purge', $actor, $id];
        });
        $container->set(NotificationReceiverActivity::class, $activity);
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
            foreach (['/utilities/notification-receivers/7/notifications', '/utilities/notification-receivers/7/logs', '/utilities/notification-receivers/actions/delete?ids[]=7',
                '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3', '/utilities/notification-receivers/legacy?action=edit&id=7'] as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
            }
            self::assertSame($status, $this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']])->getStatusCode());
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testTabsEscapeDataAndPassOnlyListedFilters(): void
    {
        $page = $this->get('/utilities/notification-receivers/7/notifications?mib=IF-MIB&filter=link');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('link&lt;Down&gt;', (string) $page->getContent());
        self::assertSame(['filter' => 'link', 'rows' => -1, 'page' => 1, 'mib' => 'IF-MIB'], $this->filters[0]);
        // A MIB the cache does not list, and arrays, are refused before the query.
        foreach (["mib=X'%20OR%20'1'='1", 'mib[]=IF-MIB', 'rows=7', 'page=0', 'filter[]=x'] as $query) {
            self::assertSame(400, $this->get('/utilities/notification-receivers/7/notifications?' . $query)->getStatusCode(), $query);
        }
        $logs = $this->get('/utilities/notification-receivers/7/logs?severity=4');
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', (string) $logs->getContent());
        self::assertSame(4, $this->filters[1]['severity']);
        self::assertSame(400, $this->get('/utilities/notification-receivers/7/logs?severity=1)%20OR%20(1')->getStatusCode());
        self::assertSame(404, $this->get('/utilities/notification-receivers/9/logs')->getStatusCode());
        self::assertSame(1, count($this->filters) - 1);
    }

    public function testBulkActionsConfirmThenApplyWithCsrf(): void
    {
        $confirm = $this->get('/utilities/notification-receivers/actions/delete?ids[]=7');
        self::assertSame(200, $confirm->getStatusCode());
        self::assertStringContainsString('Core &lt;b&gt;', (string) $confirm->getContent());
        self::assertSame([], $this->writes);
        $fields = ['selection' => '[7]', 'revisions' => '{"7":"' . self::REVISION . '"}'];
        self::assertSame(422, $this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => $fields])->getStatusCode());
        self::assertSame(422, $this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => ['selection' => '[8]'] + $fields + ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([], $this->writes);
        $done = $this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => $fields + ['_token' => 'csrf-token']]);
        self::assertSame(303, $done->getStatusCode());
        self::assertSame([['apply', 42, 'delete', [7], [7 => self::REVISION]]], $this->writes);
        self::assertSame(400, $this->get('/utilities/notification-receivers/actions/delete')->getStatusCode());
        self::assertSame(404, $this->get('/utilities/notification-receivers/actions/enable?ids[]=9')->getStatusCode());
    }

    public function testForwardingAndPurgeArePostsWithCsrf(): void
    {
        $url = '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3';
        self::assertSame(200, $this->get($url)->getStatusCode());
        self::assertSame(422, $this->post($url, ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]']])->getStatusCode());
        self::assertSame(303, $this->post($url, ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]', '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(400, $this->get('/utilities/notification-receivers/7/notifications/stop?oids[]=1.3%27')->getStatusCode());
        self::assertSame(405, $this->get('/utilities/notification-receivers/7/logs/purge')->getStatusCode());
        self::assertSame(422, $this->post('/utilities/notification-receivers/7/logs/purge', [])->getStatusCode());
        self::assertSame(303, $this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([['forward', 42, 7, ['1.3.6.1.6.3.1.1.5.3'], true], ['purge', 42, 7]], $this->writes);
    }

    public function testStoredMibOidsCanBeForwardedAndMalformedOnesAreRefused(): void
    {
        $url = '/utilities/notification-receivers/7/notifications/forward?oids[]=' . self::STORED_OID;
        self::assertSame(200, $this->get($url)->getStatusCode());
        $selection = json_encode([self::STORED_OID], JSON_THROW_ON_ERROR);
        self::assertSame(303, $this->post($url, ['notification_receiver_selection' => ['selection' => $selection, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([['forward', 42, 7, [self::STORED_OID], true]], $this->writes);
        foreach (['.', '..1.3', '.1.3.', '1..3', ' .1.3', '.1.3 ', '.' . str_repeat('1.', 24) . '11'] as $oid) {
            self::assertSame(400, $this->get('/utilities/notification-receivers/7/notifications/forward?oids[]=' . rawurlencode($oid))->getStatusCode(), $oid);
        }
        self::assertSame([['forward', 42, 7, [self::STORED_OID], true]], $this->writes);
    }

    public function testChangesOnARemoteCollectorAreRefusedBeforeTheFormIsProcessed(): void
    {
        $this->collector = 2;
        self::assertSame(200, $this->get('/utilities/notification-receivers/7/logs')->getStatusCode());
        $token = ['_token' => 'csrf-token'];
        foreach ([
            '/utilities/notification-receivers/actions/delete?ids[]=7' => ['notification_receiver_selection' => ['selection' => '[7]', 'revisions' => '{"7":"' . self::REVISION . '"}'] + $token],
            '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3' => ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]'] + $token],
            '/utilities/notification-receivers/7/logs/purge' => ['notification_receiver_selection' => $token],
            '/utilities/notification-receivers/7/edit' => ['notification_receiver' => $token],
            '/utilities/notification-receivers/new' => ['notification_receiver' => $token],
        ] as $path => $body) {
            $refused = $this->post($path, $body);
            self::assertSame(409, $refused->getStatusCode(), $path);
            self::assertSame('Notification receivers can only be changed on the Main Data Collector.', $refused->getContent(), $path);
        }
        self::assertSame([], $this->writes);
    }

    public function testLegacyUrlsReachTheMatchingPagesAndOldPostsDoNotWrite(): void
    {
        self::assertSame('/utilities/notification-receivers/7/logs?severity=4', $this->get('/utilities/notification-receivers/legacy?action=edit&id=7&tab=logs&severity=4')->headers->get('Location'));
        self::assertSame('/utilities/notification-receivers/7/edit', $this->get('/utilities/notification-receivers/legacy?action=edit&id=7')->headers->get('Location'));
        self::assertSame('/utilities/notification-receivers/new', $this->get('/utilities/notification-receivers/legacy?action=edit')->headers->get('Location'));
        $bulk = $this->post('/utilities/notification-receivers/legacy', ['action' => 'actions', 'drp_action' => '3', 'chk_7' => 'on']);
        self::assertSame([303, '/utilities/notification-receivers/actions/disable?ids%5B0%5D=7'], [$bulk->getStatusCode(), $bulk->headers->get('Location')]);
        self::assertSame(409, $this->post('/utilities/notification-receivers/legacy', ['action' => 'edit', 'id' => '7', 'tab' => 'logs', 'purge' => '1'])->getStatusCode());
        // A replayed legacy General save, including control characters in a credential.
        self::assertSame(409, $this->post('/utilities/notification-receivers/legacy', ['action' => 'save', 'id' => '7', 'hostname' => 'trap.example', 'snmp_version' => '3', 'snmp_password' => "pass\rword1"])->getStatusCode());
        self::assertSame(400, $this->get('/utilities/notification-receivers/legacy?action=edit&id=7%27')->getStatusCode());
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
