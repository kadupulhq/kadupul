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
    /** @var array<string, \Throwable> what each mocked port throws instead of answering */
    private array $failures = [];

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
        $access->method('authorize')->willReturnCallback(function (): Actor {
            $this->failIfSet('authorize');
            return $this->denied ? throw new NotificationReceiverAccessDenied(false) : $this->actor;
        });
        $container->set(NotificationReceiverAccess::class, $access);
        $receiver = new NotificationReceiver(7, 'Core <b>', 'trap.example.net', false, 31, 2, '[None]', '[None]', '', 162, 1, '', self::REVISION);
        $store = $this->createMock(NotificationReceiverStore::class);
        $store->method('find')->willReturnCallback(function (int $id) use ($receiver): ?NotificationReceiver {
            $this->failIfSet('find');
            $this->reads++;
            return $id === 7 ? $receiver : null;
        });
        $store->method('findSelection')->willReturnCallback(function (array $ids) use ($receiver): array {
            $this->failIfSet('findSelection');
            $this->reads++;
            return array_intersect_key([7 => $receiver], array_flip($ids));
        });
        $store->method('apply')->willReturnCallback(function (int $actor, string $operation, array $ids, array $revisions): void {
            $this->failIfSet('apply');
            $this->writes[] = ['apply', $actor, $operation, $ids, $revisions];
        });
        $container->set(NotificationReceiverStore::class, $store);
        $activity = $this->createMock(NotificationReceiverActivity::class);
        $activity->method('mibs')->willReturnCallback(function (): array {
            $this->failIfSet('mibs');
            return ['IF-MIB'];
        });
        $activity->method('defaultRows')->willReturn(30);
        $activity->method('notifications')->willReturnCallback(function (int $id, array $filters): array {
            $this->failIfSet('notifications');
            $this->filters[] = $filters;
            return ['records' => [['oid' => '1.3.6.1.6.3.1.1.5.3', 'name' => 'link<Down>', 'mib' => 'IF-MIB', 'kind' => 'Notification', 'max_access' => 'accessible-for-notify', 'description' => '', 'monitored' => true]], 'total' => 1];
        });
        $activity->method('log')->willReturnCallback(function (int $id, array $filters): array {
            $this->failIfSet('log');
            $this->filters[] = $filters;
            return ['records' => [['id' => 1, 'time' => 0, 'severity' => 4, 'notification' => 'linkDown', 'description' => '', 'varbinds' => '<script>x</script>']], 'total' => 1];
        });
        $activity->method('findNotifications')->willReturnCallback(fn(array $oids): array => $this->failIfSet('findNotifications') ?? array_intersect_key(['1.3.6.1.6.3.1.1.5.3' => ['name' => 'linkDown', 'mib' => 'IF-MIB'], self::STORED_OID => ['name' => 'cactiNotifyDeviceDown', 'mib' => 'CACTI-MIB']], array_flip($oids)));
        $activity->method('setForwarding')->willReturnCallback(function (int $actor, int $id, array $oids, bool $forward): void {
            $this->failIfSet('setForwarding');
            $this->writes[] = ['forward', $actor, $id, $oids, $forward];
        });
        $activity->method('purgeLog')->willReturnCallback(function (int $actor, int $id): void {
            $this->failIfSet('purgeLog');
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

    public function testAnUnfinishedRealmCheckIsA502AndAnExpiredSignInA401OnEveryRoute(): void
    {
        $routes = [
            fn(): Response => $this->get('/utilities/notification-receivers/7/notifications'),
            fn(): Response => $this->get('/utilities/notification-receivers/7/logs'),
            fn(): Response => $this->get('/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3'),
            fn(): Response => $this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']]),
            fn(): Response => $this->get('/utilities/notification-receivers/actions/delete?ids[]=7'),
            fn(): Response => $this->get('/utilities/notification-receivers/legacy?action=edit&id=7'),
        ];
        foreach ([[new \RuntimeException('realm tables unavailable'), 502, 'Unable to load the notification receiver. Reload before retrying.'], [new NotificationReceiverAccessDenied(true), 401, 'Access denied.']] as [$failure, $status, $message]) {
            foreach ($routes as $index => $route) {
                $this->failures['authorize'] = $failure;
                $response = $route();
                self::assertSame([$status, $message], [$response->getStatusCode(), $response->getContent()], (string) $index);
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testFailedReadsAreReportedWithoutWriting(): void
    {
        foreach ([
            ['find', '/utilities/notification-receivers/7/logs'],
            ['mibs', '/utilities/notification-receivers/7/notifications'],
            ['notifications', '/utilities/notification-receivers/7/notifications'],
            ['log', '/utilities/notification-receivers/7/logs'],
            ['findNotifications', '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3'],
            ['findSelection', '/utilities/notification-receivers/actions/enable?ids[]=7'],
        ] as [$port, $path]) {
            $this->failures[$port] = new \RuntimeException('tables unavailable');
            $failed = $this->get($path);
            self::assertSame([502, 'Unable to load the notification receiver. Reload before retrying.'], [$failed->getStatusCode(), $failed->getContent()], $port);
        }
        self::assertSame([], $this->writes);
    }

    public function testEachForwardingAndPurgeOutcomeHasItsOwnStatusAndMessage(): void
    {
        $url = '/utilities/notification-receivers/7/notifications/stop?oids[]=1.3.6.1.6.3.1.1.5.3';
        $fields = ['selection' => '["1.3.6.1.6.3.1.1.5.3"]', '_token' => 'csrf-token'];
        self::assertSame(404, $this->get('/utilities/notification-receivers/7/notifications/stop?oids[]=1.3.6.1.6.3.1.1.5.9')->getStatusCode());
        foreach ([
            [new NotificationReceiverAccessDenied(false), 403, 'Access denied.'],
            [new \InvalidArgumentException('Notification receiver not found.'), 404, 'Notification receiver not found.'],
            [new \InvalidArgumentException('One or more selected notifications no longer exist.'), 404, 'One or more selected notifications no longer exist.'],
            [new \InvalidArgumentException('Invalid notification selection.'), 422, 'Invalid notification selection.'],
            [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the notification receiver before retrying.'],
        ] as [$failure, $status, $message]) {
            $this->failures['setForwarding'] = $failure;
            $response = $this->post($url, ['notification_receiver_selection' => $fields]);
            self::assertSame($status, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $response->getContent());
        }
        foreach ([['selection' => '["1.3.6.1.4.1.1"]'] + $fields, $fields + ['revisions' => '{}']] as $forged) {
            $refused = $this->post($url, ['notification_receiver_selection' => $forged]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertStringContainsString('Invalid notification selection.', (string) $refused->getContent());
        }
        foreach ([
            [new NotificationReceiverAccessDenied(true), 401, 'Access denied.'],
            [new \InvalidArgumentException('Notification receiver not found.'), 404, 'Notification receiver not found.'],
            [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the notification receiver before retrying.'],
        ] as [$failure, $status, $message]) {
            $this->failures['purgeLog'] = $failure;
            $response = $this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']]);
            self::assertSame([$status, $message], [$response->getStatusCode(), $response->getContent()]);
        }
        self::assertSame([], $this->writes);
    }

    public function testEachBulkOutcomeHasItsOwnStatusAndMessage(): void
    {
        $url = '/utilities/notification-receivers/actions/disable?ids[]=7';
        $fields = ['selection' => '[7]', 'revisions' => '{"7":"' . self::REVISION . '"}', '_token' => 'csrf-token'];
        foreach ([
            [new NotificationReceiverAccessDenied(false), 403, 'Access denied.'],
            [new \InvalidArgumentException('One or more selected notification receivers changed since you opened this page. Reload before retrying.'), 409, 'changed since you opened this page'],
            [new \InvalidArgumentException('One or more selected notification receivers no longer exist.'), 404, 'One or more selected notification receivers no longer exist.'],
            [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the notification receiver before retrying.'],
        ] as [$failure, $status, $message]) {
            $this->failures['apply'] = $failure;
            $response = $this->post($url, ['notification_receiver_selection' => $fields]);
            self::assertSame($status, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $response->getContent());
        }
        foreach ([
            'unexpected field' => [$fields + ['operation' => 'delete'], 'Unexpected fields were submitted.'],
            'not JSON' => [['revisions' => '{"7":'] + $fields, 'Invalid notification receiver selection.'],
            'revision that is not text' => [['revisions' => '{"7":5}'] + $fields, 'Invalid notification receiver selection.'],
        ] as $case => [$forged, $message]) {
            $refused = $this->post($url, ['notification_receiver_selection' => $forged]);
            self::assertSame(422, $refused->getStatusCode(), $case);
            self::assertStringContainsString($message, (string) $refused->getContent(), $case);
        }
        $over = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, 101)));
        foreach (['ids[a]=7', $over, 'ids[]=0', 'ids=7'] as $query) {
            self::assertSame(400, $this->get('/utilities/notification-receivers/actions/disable?' . $query)->getStatusCode(), $query);
        }
        foreach (['oids=1.3.6', 'oids[a]=1.3.6', ''] as $query) {
            self::assertSame(400, $this->get('/utilities/notification-receivers/7/notifications/forward?' . $query)->getStatusCode(), $query);
        }
        self::assertSame('You must select at least one notification object.', $this->get('/utilities/notification-receivers/7/notifications/forward')->getContent());
        self::assertSame([], $this->writes);
    }

    public function testLegacyUrlsKeepOnlyListedFiltersAndRefuseMalformedActions(): void
    {
        self::assertSame('/utilities/notification-receivers?filter=core&rows=25', $this->get('/utilities/notification-receivers/legacy?filter=core&rows=25&page[]=2&mib=IF-MIB')->headers->get('Location'));
        self::assertSame('/utilities/notification-receivers/7/notifications?mib=IF-MIB&page=2', $this->get('/utilities/notification-receivers/legacy?action=edit&id=7&tab=notifications&mib=IF-MIB&page=2&severity=4')->headers->get('Location'));
        self::assertSame(400, $this->get('/utilities/notification-receivers/legacy?action=purge')->getStatusCode());
        self::assertSame(400, $this->get('/utilities/notification-receivers/legacy?tab[]=logs')->getStatusCode());
        // The Notifications tab posted its own actions with the receiver id; they open the current tab.
        $tab = $this->post('/utilities/notification-receivers/legacy', ['action' => 'actions', 'id' => '7', 'drp_action' => '2', 'chk_IF-MIB__linkDown' => 'on']);
        self::assertSame([303, '/utilities/notification-receivers/7/notifications'], [$tab->getStatusCode(), $tab->headers->get('Location')]);
        foreach ([['action' => 'actions', 'id' => '7', 'drp_action' => '3'], ['action' => 'actions', 'drp_action' => '9', 'chk_7' => 'on']] as $fields) {
            self::assertSame(400, $this->post('/utilities/notification-receivers/legacy', $fields)->getStatusCode());
        }
        self::assertSame([], $this->writes);
    }

    /** Throws the failure set for a mocked port, once; returns null otherwise. */
    private function failIfSet(string $port): null
    {
        $failure = $this->failures[$port] ?? null;
        unset($this->failures[$port]);
        if ($failure !== null) {
            throw $failure;
        }
        return null;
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
