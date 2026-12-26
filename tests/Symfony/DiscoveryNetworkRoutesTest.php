<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveryNetworkRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\DiscoveryNetwork;
use Kadupul\Automation\Domain\DiscoveryNetworkChange;
use Kadupul\Automation\Domain\DiscoveryNetworkRejected;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const SETTINGS = ['name' => 'Core <b>', 'poller_id' => 1, 'site_id' => 0, 'subnet_range' => '192.168.1.0/24', 'dns_servers' => '',
    'enabled' => true, 'enable_netbios' => false, 'add_to_cacti' => false, 'same_sysname' => false, 'rerun_data_queries' => false,
    'notification_enabled' => false, 'notification_email' => '', 'notification_fromname' => '', 'notification_fromemail' => '',
    'snmp_id' => 1, 'ping_method' => 2, 'ping_port' => 23, 'ping_timeout' => 400, 'ping_retries' => 1,
    'sched_type' => 3, 'threads' => 1, 'run_limit' => 1200, 'start_at' => '2026-11-09 10:00', 'recur_every' => 1,
    'day_of_week' => [2], 'month' => [], 'day_of_month' => [], 'monthly_week' => [], 'monthly_day' => []];
/** The browser submission of SETTINGS: unchecked boxes and empty selections are absent. */
const FIELDS = ['name' => 'Core', 'poller_id' => '1', 'site_id' => '0', 'subnet_range' => '192.168.1.0/24', 'dns_servers' => '',
    'enabled' => '1', 'notification_email' => '', 'notification_fromname' => '', 'notification_fromemail' => '', 'snmp_id' => '1', 'ping_method' => '2',
    'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1', 'sched_type' => '3', 'threads' => '1', 'run_limit' => '1200',
    'start_at' => '2026-11-09 10:00', 'recur_every' => '1', 'day_of_week' => ['2'], 'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->reject = null;
    $this->configuration = ['collector_id' => 1];
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new AutomationTemplateAccessDenied(false) : $this->actor);
    $container->set(AutomationTemplateAccess::class, $access);

    $store = $this->createMock(DiscoveryNetworkStore::class);
    $store->method('defaults')->willReturnCallback(function (): array {
        $this->reads++;
        return ['name' => '', 'subnet_range' => '', 'sched_type' => 1, 'day_of_week' => [], 'enabled' => false] + SETTINGS;
    });
    $store->method('choices')->willReturnCallback(function (): array {
        $this->reads++;
        return ['pollers' => [1 => 'Main <i>'], 'sites' => [3 => 'Core'], 'snmp' => [1 => 'Default']];
    });
    $store->method('find')->willReturnCallback(function (int $id): ?DiscoveryNetwork {
        $this->reads++;
        return $id === 7 ? new DiscoveryNetwork(7, 'Core <b>', 1234567, SETTINGS, REVISION) : null;
    });
    $store->method('save')->willReturnCallback(function (int $actor, ?int $id, DiscoveryNetworkChange $change, ?string $revision): int {
        if ($this->reject !== null) {
            throw $this->reject;
        }
        if ($revision === 'stale') {
            throw new \InvalidArgumentException('The discovery network changed since you opened this form. Reload before saving.');
        }
        $this->writes[] = [$actor, $id, $change, $revision];
        return $id ?? 8;
    });
    $container->set(DiscoveryNetworkStore::class, $store);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => $this->configuration);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/automation/networks/new', '/automation/networks/7/edit'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, FIELDS)->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('editor escapes stored text and shows the stored selections', function (): void {
    $response = get('/automation/networks/7/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    foreach (['Core &lt;b&gt;', 'Main &lt;i&gt;', '1,234,567'] as $text) {
        expect($page)->toContain($text);
    }
    expect($page)->not->toContain('Core <b>')
        ->not->toContain('Main <i>')
        ->toMatch('/<input type="checkbox"[^>]*name="discovery_network\[day_of_week\]\[\]"[^>]*value="2" checked="checked"/')
        ->toMatch('/<option value="3" selected="selected">/');
    foreach (['/automation/networks/9/edit', '/automation/networks/0/edit', '/automation/networks/99999999999/edit'] as $missing) {
        expect(get($missing)->getStatusCode())->toBe(404, $missing);
    }
    $new = (string) get('/automation/networks/new')->getContent();
    expect($new)->toContain('Network Discovery Range [new]')
        ->not->toContain('Total IP Addresses')
        ->and(get('/automation/networks/7/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and((string) get('/automation/networks/7/edit?saved=1')->getContent())->toContain('<output>Discovery network saved.</output>');
});

test('invalid submissions are refused before the store', function (): void {
    $cases = [
        'missing token' => array_diff_key(FIELDS, ['_token' => true]),
        'extra field' => ['extra' => '1'] + FIELDS,
        'deleted collector' => ['poller_id' => '2'] + FIELDS,
        'unlisted thread count' => ['threads' => '11'] + FIELDS,
        'port is not a number' => ['ping_port' => 'abc'] + FIELDS,
        'empty port' => ['ping_port' => ''] + FIELDS,
        'invalid range' => ['subnet_range' => '10.0.0.0/33<script>'] + FIELDS,
        'weekly without days' => array_diff_key(FIELDS, ['day_of_week' => true]),
        'scalar where a list is expected' => ['day_of_week' => '2'] + FIELDS,
    ];
    foreach ($cases as $name => $fields) {
        $response = post('/automation/networks/7/edit', $fields);
        expect($response->getStatusCode())->toBe(422, $name)
            ->and((string) $response->getContent())->not->toInclude('<script>', $name);
    }
    expect((string) post('/automation/networks/7/edit', ['subnet_range' => '10.0.0.0/33<script>'] + FIELDS)->getContent())->toContain('Network &#039;10.0.0.0/33&lt;script&gt;&#039; is invalid.')
        ->and($this->writes)->toBe([])
        ->and(post('/automation/networks/7/edit', ['revision' => 'stale'] + FIELDS)->getStatusCode())->toBe(409);
    // A reference the store cannot find is reported on its field.
    $this->reject = new DiscoveryNetworkRejected('Choose an existing SNMP Option Set.', [], 'snmp_id');
    $rejected = post('/automation/networks/7/edit', FIELDS);
    expect($rejected->getStatusCode())->toBe(422)
        ->and((string) $rejected->getContent())->toContain('Choose an existing SNMP Option Set.');
});

test('valid submissions save through the store', function (): void {
    $saved = post('/automation/networks/7/edit', ['subnet_range' => "10.0.0.0/24,\r\n10.1.*.*", 'month' => ['12', '1']] + FIELDS);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/automation/networks/7/edit?saved=1');
    [$actor, $id, $change, $revision] = $this->writes[0];
    expect([$actor, $id, $revision])->toBe([42, 7, REVISION])
        ->and([$change->settings['subnet_range'], $change->settings['enabled'],
            $change->settings['add_to_cacti'], $change->settings['day_of_week'], $change->settings['month'], $change->settings['sched_type'], $change->settings['site_id']])->toBe(['10.0.0.0/24,10.1.*.*', true, false, [2], [1, 12], 3, 0])
        ->and($change->totalIps)->toBe(254 + 65534);

    $created = post('/automation/networks/new', ['site_id' => '3'] + FIELDS);
    expect($created->headers->get('Location'))->toBe('/automation/networks/8/edit?saved=1')
        ->and([$this->writes[1][1], $this->writes[1][3], $this->writes[1][2]->settings['site_id']])->toBe([null, null, 3]);
});

test('the editor renders in the configured locale', function (): void {
    // The locale subscriber selects the forced installation locale for a signed-in browser, as production does.
    $this->configuration['forced_locale'] = 'fr-FR';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    $page = (string) $this->kernel->handle(Request::create('/automation/networks/7/edit', 'GET', [], ['Cacti' => 'fixture']))->getContent();
    expect($page)->toContain('<html lang="fr">');
    foreach (['Plage de découverte réseau [modifier : Core &lt;b&gt;]', 'Planification de la découverte', 'Hebdomadaire', '%count%'] as $text) {
        $text === '%count%' ? expect($page)->not->toContain($text) : expect($page)->toContain($text);
    }
    expect($page)->toContain('20 threads');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', ['discovery_network' => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
