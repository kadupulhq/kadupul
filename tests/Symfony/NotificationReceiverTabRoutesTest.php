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
abstract class NotificationReceiverTabRoutesFixture extends TestCase
{
    // cactiNotifyDeviceDown exactly as the MIB parser stores CACTI-MIB in snmpagent_cache.
    protected const string STORED_OID = '.1.3.6.1.4.1.23925.3.2.2';

    protected const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected Kernel $kernel;

    protected ?Actor $actor;

    protected bool $denied = false;

    protected int $reads = 0;

    protected int $collector = 1;

    /** @var list<list<mixed>> */
    protected array $writes = [];

    /** @var list<array<string, mixed>> */
    protected array $filters = [];

    /** @var array<string, \Throwable> what each mocked port throws instead of answering */
    protected array $failures = [];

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

    /** Throws the failure set for a mocked port, once; returns null otherwise. */
    protected function failIfSet(string $port): null
    {
        $failure = $this->failures[$port] ?? null;
        unset($this->failures[$port]);
        if ($failure !== null) {
            throw $failure;
        }
        return null;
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

pest()->extend(NotificationReceiverTabRoutesFixture::class);

test('anonymous and unauthorized requests stop before any read', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/utilities/notification-receivers/7/notifications', '/utilities/notification-receivers/7/logs', '/utilities/notification-receivers/actions/delete?ids[]=7',
            '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3', '/utilities/notification-receivers/legacy?action=edit&id=7'] as $path) {
            expect($this->get($path)->getStatusCode())->toBe($status, $path);
        }
        expect($this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']])->getStatusCode())->toBe($status);
    }
    expect($this->reads)->toBe(0);
    expect($this->writes)->toBe([]);
});

test('tabs escape data and pass only listed filters', function (): void {
    $page = $this->get('/utilities/notification-receivers/7/notifications?mib=IF-MIB&filter=link');
    expect($page->getStatusCode())->toBe(200);
    expect((string) $page->getContent())->toContain('link&lt;Down&gt;');
    expect($this->filters[0])->toBe(['filter' => 'link', 'rows' => -1, 'page' => 1, 'mib' => 'IF-MIB']);
    // A MIB the cache does not list, and arrays, are refused before the query.
    foreach (["mib=X'%20OR%20'1'='1", 'mib[]=IF-MIB', 'rows=7', 'page=0', 'filter[]=x'] as $query) {
        expect($this->get('/utilities/notification-receivers/7/notifications?' . $query)->getStatusCode())->toBe(400, $query);
    }
    $logs = $this->get('/utilities/notification-receivers/7/logs?severity=4');
    expect((string) $logs->getContent())->toContain('&lt;script&gt;x&lt;/script&gt;');
    expect($this->filters[1]['severity'])->toBe(4);
    expect($this->get('/utilities/notification-receivers/7/logs?severity=1)%20OR%20(1')->getStatusCode())->toBe(400);
    expect($this->get('/utilities/notification-receivers/9/logs')->getStatusCode())->toBe(404);
    expect(count($this->filters) - 1)->toBe(1);
});

test('bulk actions confirm then apply with csrf', function (): void {
    $confirm = $this->get('/utilities/notification-receivers/actions/delete?ids[]=7');
    expect($confirm->getStatusCode())->toBe(200);
    expect((string) $confirm->getContent())->toContain('Core &lt;b&gt;');
    expect($this->writes)->toBe([]);
    $fields = ['selection' => '[7]', 'revisions' => '{"7":"' . self::REVISION . '"}'];
    expect($this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => $fields])->getStatusCode())->toBe(422);
    expect($this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => ['selection' => '[8]'] + $fields + ['_token' => 'csrf-token']])->getStatusCode())->toBe(422);
    expect($this->writes)->toBe([]);
    $done = $this->post('/utilities/notification-receivers/actions/delete?ids[]=7', ['notification_receiver_selection' => $fields + ['_token' => 'csrf-token']]);
    expect($done->getStatusCode())->toBe(303);
    expect($this->writes)->toBe([['apply', 42, 'delete', [7], [7 => self::REVISION]]]);
    expect($this->get('/utilities/notification-receivers/actions/delete')->getStatusCode())->toBe(400);
    expect($this->get('/utilities/notification-receivers/actions/enable?ids[]=9')->getStatusCode())->toBe(404);
});

test('forwarding and purge are posts with csrf', function (): void {
    $url = '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3';
    expect($this->get($url)->getStatusCode())->toBe(200);
    expect($this->post($url, ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]']])->getStatusCode())->toBe(422);
    expect($this->post($url, ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]', '_token' => 'csrf-token']])->getStatusCode())->toBe(303);
    expect($this->get('/utilities/notification-receivers/7/notifications/stop?oids[]=1.3%27')->getStatusCode())->toBe(400);
    expect($this->get('/utilities/notification-receivers/7/logs/purge')->getStatusCode())->toBe(405);
    expect($this->post('/utilities/notification-receivers/7/logs/purge', [])->getStatusCode())->toBe(422);
    expect($this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']])->getStatusCode())->toBe(303);
    expect($this->writes)->toBe([['forward', 42, 7, ['1.3.6.1.6.3.1.1.5.3'], true], ['purge', 42, 7]]);
});

test('stored mib oids can be forwarded and malformed ones are refused', function (): void {
    $url = '/utilities/notification-receivers/7/notifications/forward?oids[]=' . self::STORED_OID;
    expect($this->get($url)->getStatusCode())->toBe(200);
    $selection = json_encode([self::STORED_OID], JSON_THROW_ON_ERROR);
    expect($this->post($url, ['notification_receiver_selection' => ['selection' => $selection, '_token' => 'csrf-token']])->getStatusCode())->toBe(303);
    expect($this->writes)->toBe([['forward', 42, 7, [self::STORED_OID], true]]);
    foreach (['.', '..1.3', '.1.3.', '1..3', ' .1.3', '.1.3 ', '.' . str_repeat('1.', 24) . '11'] as $oid) {
        expect($this->get('/utilities/notification-receivers/7/notifications/forward?oids[]=' . rawurlencode($oid))->getStatusCode())->toBe(400, $oid);
    }
    expect($this->writes)->toBe([['forward', 42, 7, [self::STORED_OID], true]]);
});

test('changes on a remote collector are refused before the form is processed', function (): void {
    $this->collector = 2;
    expect($this->get('/utilities/notification-receivers/7/logs')->getStatusCode())->toBe(200);
    $token = ['_token' => 'csrf-token'];
    foreach ([
        '/utilities/notification-receivers/actions/delete?ids[]=7' => ['notification_receiver_selection' => ['selection' => '[7]', 'revisions' => '{"7":"' . self::REVISION . '"}'] + $token],
        '/utilities/notification-receivers/7/notifications/forward?oids[]=1.3.6.1.6.3.1.1.5.3' => ['notification_receiver_selection' => ['selection' => '["1.3.6.1.6.3.1.1.5.3"]'] + $token],
        '/utilities/notification-receivers/7/logs/purge' => ['notification_receiver_selection' => $token],
        '/utilities/notification-receivers/7/edit' => ['notification_receiver' => $token],
        '/utilities/notification-receivers/new' => ['notification_receiver' => $token],
    ] as $path => $body) {
        $refused = $this->post($path, $body);
        expect($refused->getStatusCode())->toBe(409, $path);
        expect($refused->getContent())->toBe('Notification receivers can only be changed on the Main Data Collector.', $path);
    }
    expect($this->writes)->toBe([]);
});

test('legacy urls reach the matching pages and old posts do not write', function (): void {
    expect($this->get('/utilities/notification-receivers/legacy?action=edit&id=7&tab=logs&severity=4')->headers->get('Location'))->toBe('/utilities/notification-receivers/7/logs?severity=4');
    expect($this->get('/utilities/notification-receivers/legacy?action=edit&id=7')->headers->get('Location'))->toBe('/utilities/notification-receivers/7/edit');
    expect($this->get('/utilities/notification-receivers/legacy?action=edit')->headers->get('Location'))->toBe('/utilities/notification-receivers/new');
    $bulk = $this->post('/utilities/notification-receivers/legacy', ['action' => 'actions', 'drp_action' => '3', 'chk_7' => 'on']);
    expect([$bulk->getStatusCode(), $bulk->headers->get('Location')])->toBe([303, '/utilities/notification-receivers/actions/disable?ids%5B0%5D=7']);
    expect($this->post('/utilities/notification-receivers/legacy', ['action' => 'edit', 'id' => '7', 'tab' => 'logs', 'purge' => '1'])->getStatusCode())->toBe(409);
    // A replayed legacy General save, including control characters in a credential.
    expect($this->post('/utilities/notification-receivers/legacy', ['action' => 'save', 'id' => '7', 'hostname' => 'trap.example', 'snmp_version' => '3', 'snmp_password' => "pass\rword1"])->getStatusCode())->toBe(409);
    expect($this->get('/utilities/notification-receivers/legacy?action=edit&id=7%27')->getStatusCode())->toBe(400);
    expect($this->writes)->toBe([]);
});

test('an unfinished realm check is a 502 and an expired sign in a 401 on every route', function (): void {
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
            expect([$response->getStatusCode(), $response->getContent()])->toBe([$status, $message], (string) $index);
        }
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
});

test('failed reads are reported without writing', function (): void {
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
        expect([$failed->getStatusCode(), $failed->getContent()])->toBe([502, 'Unable to load the notification receiver. Reload before retrying.'], $port);
    }
    expect($this->writes)->toBe([]);
});

test('each forwarding and purge outcome has its own status and message', function (): void {
    $url = '/utilities/notification-receivers/7/notifications/stop?oids[]=1.3.6.1.6.3.1.1.5.3';
    $fields = ['selection' => '["1.3.6.1.6.3.1.1.5.3"]', '_token' => 'csrf-token'];
    expect($this->get('/utilities/notification-receivers/7/notifications/stop?oids[]=1.3.6.1.6.3.1.1.5.9')->getStatusCode())->toBe(404);
    foreach ([
        [new NotificationReceiverAccessDenied(false), 403, 'Access denied.'],
        [new \InvalidArgumentException('Notification receiver not found.'), 404, 'Notification receiver not found.'],
        [new \InvalidArgumentException('One or more selected notifications no longer exist.'), 404, 'One or more selected notifications no longer exist.'],
        [new \InvalidArgumentException('Invalid notification selection.'), 422, 'Invalid notification selection.'],
        [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the notification receiver before retrying.'],
    ] as [$failure, $status, $message]) {
        $this->failures['setForwarding'] = $failure;
        $response = $this->post($url, ['notification_receiver_selection' => $fields]);
        expect($response->getStatusCode())->toBe($status, $message);
        expect((string) $response->getContent())->toContain($message);
    }
    foreach ([['selection' => '["1.3.6.1.4.1.1"]'] + $fields, $fields + ['revisions' => '{}']] as $forged) {
        $refused = $this->post($url, ['notification_receiver_selection' => $forged]);
        expect($refused->getStatusCode())->toBe(422);
        expect((string) $refused->getContent())->toContain('Invalid notification selection.');
    }
    foreach ([
        [new NotificationReceiverAccessDenied(true), 401, 'Access denied.'],
        [new \InvalidArgumentException('Notification receiver not found.'), 404, 'Notification receiver not found.'],
        [new \RuntimeException('connection lost'), 502, 'The outcome is uncertain. Check the notification receiver before retrying.'],
    ] as [$failure, $status, $message]) {
        $this->failures['purgeLog'] = $failure;
        $response = $this->post('/utilities/notification-receivers/7/logs/purge', ['notification_receiver_selection' => ['_token' => 'csrf-token']]);
        expect([$response->getStatusCode(), $response->getContent()])->toBe([$status, $message]);
    }
    expect($this->writes)->toBe([]);
});

test('each bulk outcome has its own status and message', function (): void {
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
        expect($response->getStatusCode())->toBe($status, $message);
        expect((string) $response->getContent())->toContain($message);
    }
    foreach ([
        'unexpected field' => [$fields + ['operation' => 'delete'], 'Unexpected fields were submitted.'],
        'not JSON' => [['revisions' => '{"7":'] + $fields, 'Invalid notification receiver selection.'],
        'revision that is not text' => [['revisions' => '{"7":5}'] + $fields, 'Invalid notification receiver selection.'],
    ] as $case => [$forged, $message]) {
        $refused = $this->post($url, ['notification_receiver_selection' => $forged]);
        expect($refused->getStatusCode())->toBe(422, $case);
        self::assertStringContainsString($message, (string) $refused->getContent(), $case);
    }
    $over = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, 101)));
    foreach (['ids[a]=7', $over, 'ids[]=0', 'ids=7'] as $query) {
        expect($this->get('/utilities/notification-receivers/actions/disable?' . $query)->getStatusCode())->toBe(400, $query);
    }
    foreach (['oids=1.3.6', 'oids[a]=1.3.6', ''] as $query) {
        expect($this->get('/utilities/notification-receivers/7/notifications/forward?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->get('/utilities/notification-receivers/7/notifications/forward')->getContent())->toBe('You must select at least one notification object.');
    expect($this->writes)->toBe([]);
});

test('legacy urls keep only listed filters and refuse malformed actions', function (): void {
    expect($this->get('/utilities/notification-receivers/legacy?filter=core&rows=25&page[]=2&mib=IF-MIB')->headers->get('Location'))->toBe('/utilities/notification-receivers?filter=core&rows=25');
    expect($this->get('/utilities/notification-receivers/legacy?action=edit&id=7&tab=notifications&mib=IF-MIB&page=2&severity=4')->headers->get('Location'))->toBe('/utilities/notification-receivers/7/notifications?mib=IF-MIB&page=2');
    expect($this->get('/utilities/notification-receivers/legacy?action=purge')->getStatusCode())->toBe(400);
    expect($this->get('/utilities/notification-receivers/legacy?tab[]=logs')->getStatusCode())->toBe(400);
    // The Notifications tab posted its own actions with the receiver id; they open the current tab.
    $tab = $this->post('/utilities/notification-receivers/legacy', ['action' => 'actions', 'id' => '7', 'drp_action' => '2', 'chk_IF-MIB__linkDown' => 'on']);
    expect([$tab->getStatusCode(), $tab->headers->get('Location')])->toBe([303, '/utilities/notification-receivers/7/notifications']);
    foreach ([['action' => 'actions', 'id' => '7', 'drp_action' => '3'], ['action' => 'actions', 'drp_action' => '9', 'chk_7' => 'on']] as $fields) {
        expect($this->post('/utilities/notification-receivers/legacy', $fields)->getStatusCode())->toBe(400);
    }
    expect($this->writes)->toBe([]);
});
