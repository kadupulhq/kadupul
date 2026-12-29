<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveredDeviceRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\AutomationTemplateStore;
use Kadupul\Automation\Application\Port\DiscoveredDeviceAdder;
use Kadupul\Automation\Application\Port\DiscoveredDeviceStore;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\DiscoveredDevice;
use Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdder;
use Kadupul\Automation\Infrastructure\Symfony\Controller\DiscoveredDeviceResultsController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The Discovered Device list's Add Device, Delete Device, Export and Purge, and the automation_devices.php forwarder.

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
const ACTION = '/automation/discovered-devices/actions/';
const PURGE = '/automation/discovered-devices/purge';
const EXPORT = '/automation/discovered-devices/export';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->readFails = false;
    $this->suggestFails = false;
    $this->suggestDenied = false;
    $this->accessFails = false;
    $this->purgeFails = null;
    $this->reads = 0;
    $this->calls = [];
    $this->added = null;
    $this->rows = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->accessFails => throw new \RuntimeException('database unavailable'),
        $this->denied => throw new AutomationTemplateAccessDenied(false),
        default => $this->actor,
    });
    $container->set(AutomationTemplateAccess::class, $access);
    $this->devices = [7 => new DiscoveredDevice(7, 3, 'edge <b>', '10.0.0.7', REVISION), 8 => new DiscoveredDevice(8, 3, '', '10.0.0.8', REVISION)];

    $store = $this->createMock(DiscoveredDeviceStore::class);
    $store->method('findDevices')->willReturnCallback(function (array $ids): array {
        $this->reads++;
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return array_intersect_key($this->devices, array_flip($ids));
    });
    $store->method('deleteDevices')->willReturnCallback(function (int $actor, array $ids, array $revisions): void {
        match (true) {
            in_array('stale', $revisions, true) => throw new \InvalidArgumentException('A selected Discovered Device changed since you opened this form. Reload before retrying.'),
            in_array('revoked', $revisions, true) => throw new AutomationTemplateAccessDenied(false),
            default => $this->calls[] = ['deleteDevices', [$actor, $ids, $revisions]],
        };
    });
    $store->method('networks')->willReturnCallback(function (): array {
        $this->reads++;
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return [4 => 'Core', 3 => 'Edge <i>'];
    });
    $store->method('purge')->willReturnCallback(function (int $actor, ?int $network): void {
        if ($this->purgeFails === 'denied') {
            throw new AutomationTemplateAccessDenied(false);
        }
        if ($this->purgeFails === 'failed') {
            throw new \RuntimeException('purge not confirmed');
        }
        $this->calls[] = ['purge', [$actor, $network]];
    });
    $store->method('export')->willReturnCallback(function (string $filter, string $os = '-1'): iterable {
        $this->reads++;
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        $this->calls[] = ['export', [$filter, $os]];
        return $this->rows;
    });
    $container->set(DiscoveredDeviceStore::class, $store);
    $adder = $this->createMock(DiscoveredDeviceAdder::class);
    $adder->method('suggest')->willReturnCallback(function (array $ids): array {
        $this->calls[] = ['suggest', [$ids]];
        if ($this->suggestDenied) {
            throw new AutomationTemplateAccessDenied(false);
        }
        if ($this->suggestFails) {
            throw new \RuntimeException('a stored Device Rule pattern does not compile');
        }
        return ['host_template' => 5, 'availability_method' => 3];
    });
    $adder->method('add')->willReturnCallback(function (mixed ...$arguments): array {
        if ($this->added === null) {
            throw new \RuntimeException('Adding the devices was not confirmed.');
        }
        $this->calls[] = ['add', $arguments];
        return $this->added;
    });
    $container->set(DiscoveredDeviceAdder::class, $adder);
    $networks = $this->createMock(DiscoveryNetworkStore::class);
    $networks->method('choices')->willReturn(['pollers' => [2 => 'Edge collector', 1 => 'Main Poller'], 'sites' => [], 'snmp' => []]);
    $container->set(DiscoveryNetworkStore::class, $networks);
    $templates = $this->createMock(AutomationTemplateStore::class);
    $templates->method('deviceTemplates')->willReturn([5 => 'Cisco Router', 9 => 'Linux <Host>']);
    $container->set(AutomationTemplateStore::class, $templates);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['add', 'delete'] as $operation) {
            expect(get(ACTION . $operation . '?ids[]=7')->getStatusCode())->toBe($status, $operation)
                ->and(submit(ACTION . $operation . '?ids[]=7', action([7]))->getStatusCode())->toBe($status, $operation);
        }
        foreach ([EXPORT, PURGE, '/automation/discovered-devices/legacy', '/automation/discovered-devices/legacy?action=purge'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
        }
        expect(submit(PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge')->getStatusCode())->toBe($status)
            ->and(submit('/automation/discovered-devices/legacy', ['action' => 'purge'])->getStatusCode())->toBe($status);
    }
    expect($this->reads)->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('add confirmation offers the legacy choices with the matched template', function (): void {
    $response = get(ACTION . 'add?ids[]=8&ids[]=7');
    expect($response->getStatusCode())->toBe(200);
    $page = (string) $response->getContent();
    foreach (['Click Continue to add the following Discovered Devices.', '<li>edge &lt;b&gt; (10.0.0.7)</li>', '<li>unknown (10.0.0.8)</li>',
        '<option value="1">Main Poller</option>', 'Linux &lt;Host&gt;'] as $text) {
        expect($page)->toContain($text);
    }
    // The template every selected result's Device Rule matched, and its availability method, are preselected.
    expect($page)->toMatch('/<option value="2" selected="selected">Edge collector<\/option>/')
        ->toMatch('/<option value="5" selected="selected">Cisco Router<\/option>/')
        ->toMatch('/<option value="3" selected="selected">Ping<\/option>/')
        ->and($this->calls[0])->toBe(['suggest', [[7, 8]]])
        ->and((string) get(ACTION . 'delete?ids[]=7')->getContent())->toContain('Click Continue to delete the following Discovered Devices.')
        ->and(get(ACTION . 'purge?ids[]=7')->getStatusCode())->toBe(404)
        ->and(get(ACTION . 'add?ids[]=7&ids[]=9')->getStatusCode())->toBe(404);
    foreach (['', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[a]=7'] as $query) {
        expect(get(ACTION . 'add?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->calls)->toHaveCount(2);
});

test('a failed template suggestion still offers the add form', function (): void {
    $this->suggestFails = true;
    $response = get(ACTION . 'add?ids[]=7');
    expect($response->getStatusCode())->toBe(200);
    $page = (string) $response->getContent();
    expect($page)->toContain('Click Continue to add the following Discovered Devices.')
        ->not->toContain('<option value="5" selected="selected">')
        ->and($this->calls)->toBe([['suggest', [[7]]]]);
});

test('a revoked realm during the suggestion stops the add form', function (): void {
    $this->suggestDenied = true;
    // Not 200: the form is not offered with an empty suggestion, as it is for a failed lookup.
    expect(get(ACTION . 'add?ids[]=7')->getStatusCode())->toBe(502);
});

test('a failed access lookup is temporary on every entry point', function (): void {
    $this->accessFails = true;
    foreach ([ACTION . 'add?ids[]=7', ACTION . 'delete?ids[]=7', EXPORT, PURGE, '/automation/discovered-devices/legacy'] as $path) {
        expect(get($path)->getStatusCode())->toBe(502, $path);
    }
    expect($this->calls)->toBe([]);
});

test('an unreadable network list and an unconfirmed purge are temporary', function (): void {
    $this->readFails = true;
    expect(get(PURGE)->getStatusCode())->toBe(502);
    $this->readFails = false;
    $this->purgeFails = 'failed';
    $uncertain = submit(PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Purge outcome is uncertain. Check the Discovered Device list before retrying.');
    $this->purgeFails = 'denied';
    expect(submit(PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge')->getStatusCode())->toBe(403)
        ->and($this->calls)->toBe([]);
});

test('add and delete write only from a post with the token selection and revisions', function (): void {
    $add = ACTION . 'add?ids[]=7&ids[]=8';
    $fields = action([7, 8]) + ['poller_id' => '1', 'host_template' => '9', 'availability_method' => '3'];
    foreach ([
        'untouched form without a token' => array_diff_key($fields, ['_token' => true]),
        'unknown template' => ['host_template' => '7'] + $fields,
        'unknown availability method' => ['availability_method' => '8'] + $fields,
        'missing collector' => array_diff_key($fields, ['poller_id' => true]),
        'extra field' => $fields + ['drp_action' => '1'],
    ] as $case => $body) {
        expect(submit($add, $body)->getStatusCode())->toBe(422, $case);
    }
    expect($this->calls)->toBe([]);
    // An unconfirmed add is uncertain, not a success.
    $uncertain = submit($add, $fields);
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Add outcome is uncertain. Check the Device list before retrying.');

    $this->added = [7 => ['outcome' => DiscoveredDeviceAdder::ADDED, 'description' => 'edge <b>'], 8 => ['outcome' => DiscoveredDeviceAdder::FAILED, 'description' => '10.0.0.8']];
    $done = submit($add, $fields);
    expect($done->getStatusCode())->toBe(200);
    $page = (string) $done->getContent();
    expect($page)->toContain('Device edge &lt;b&gt; Added to Kadupul')
        ->toContain('<strong>Device 10.0.0.8 Not Added to Kadupul</strong>');
    // The submitted IDs, not the positions of the options.
    expect($this->calls[0])->toBe(['add', [42, [7, 8], 1, 9, 3]]);

    $this->devices[8] = new DiscoveredDevice(8, 3, '', '10.0.0.8', 'changed');
    expect(submit($add, $fields)->getStatusCode())->toBe(409)
        ->and($this->calls)->toHaveCount(1);

    $delete = ACTION . 'delete?ids[]=7';
    foreach (['stale' => 409, 'revoked' => 403] as $revision => $status) {
        expect(submit($delete, ['revisions' => json_encode(['7' => $revision])] + action([7]))->getStatusCode())->toBe($status, $revision);
    }
    $deleted = submit($delete, action([7]));
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/automation/discovered-devices')
        ->and($this->calls[1])->toBe(['deleteDevices', [42, [7], [7 => REVISION]]]);
});

test('export writes the legacy columns as safe csv', function (): void {
    $this->rows = [
        ['hostname' => 'edge,gw', 'ip' => '10.0.0.7', 'sysName' => '=HYPERLINK("x")', 'sysLocation' => '', 'sysContact' => '@ops', 'sysDescr' => 'Line "one"',
            'os' => 'Linux', 'sysUptime' => 9000000, 'snmp' => true, 'up' => false],
        ['hostname' => '', 'ip' => '10.0.0.8', 'sysName' => '', 'sysLocation' => '', 'sysContact' => '', 'sysDescr' => '', 'os' => '', 'sysUptime' => 0, 'snmp' => false, 'up' => true],
    ];
    ob_start();
    $response = get(EXPORT . '?filter=edge');
    $response->sendContent();
    $csv = (string) ob_get_clean();
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename=discovery_results.csv')
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($csv)->toBe("Host,IP,\"System Name\",\"System Location\",\"System Contact\",\"System Description\",OS,Uptime,SNMP,Status\n"
        . "\"edge,gw\",10.0.0.7,\"'=HYPERLINK(\"\"x\"\")\",N/A,'@ops,\"Line \"\"one\"\"\",Linux,\"1 days 1 hours\",Up,Down\n"
        . "\"Not Detected\",10.0.0.8,N/A,N/A,N/A,N/A,N/A,N/A,Down,Up\n")
        ->and($this->calls[0])->toBe(['export', ['edge', '-1']]);
    expect(get(EXPORT . '?filter=edge&os=Linux')->getStatusCode())->toBe(200)
        ->and($this->calls[1])->toBe(['export', ['edge', 'Linux']]);
    $head = $this->kernel->handle(Request::create(EXPORT . '?filter=edge', 'HEAD'));
    expect($head->getStatusCode())->toBe(200);
    foreach (['Content-Type', 'Content-Disposition', 'Cache-Control'] as $header) {
        expect($head->headers->get($header))->toBe($response->headers->get($header), $header);
    }
    ob_start();
    $head->sendContent();
    expect(ob_get_clean())->toBe('')
        ->and(array_slice(DiscoveredDeviceResultsController::row(['sysUptime' => 8640000] + $this->rows[1], ['not_detected' => '', 'up' => '', 'down' => '']), 7, 1))->toBe(['1 days 0 hours']);

    foreach (['?filter[]=x', '?os[]=x', '?network=3', '?filter=' . str_repeat('x', 256)] as $query) {
        expect(get(EXPORT . $query)->getStatusCode())->toBe(400, $query);
    }
    $this->readFails = true;
    expect(get(EXPORT)->getStatusCode())->toBe(502);
});

test('purge asks first and deletes only from a post with the token', function (): void {
    $page = (string) get(PURGE . '?network=3')->getContent();
    expect($page)->toContain('Purge Discovered Devices')
        ->toContain('Edge &lt;i&gt;')
        ->toMatch('/<option value="3" selected="selected">Edge &lt;i&gt;<\/option>/')
        ->and((string) get(PURGE)->getContent())->toMatch('/<option value="0" selected="selected">All Networks<\/option>/');
    // A named Network without results has nothing to purge.
    expect(get(PURGE . '?network=5')->headers->get('Location'))->toBe('/automation/discovered-devices');
    foreach (['?network=x', '?network=03', '?network[]=3'] as $query) {
        expect(get(PURGE . $query)->getStatusCode())->toBe(400, $query);
    }
    foreach ([
        'untouched form without a token' => ['network' => '0'],
        'unknown network' => ['network' => '9', '_token' => 'csrf-token'],
        'extra field' => ['network' => '0', '_token' => 'csrf-token', 'drp_action' => '1'],
    ] as $case => $body) {
        expect(submit(PURGE, $body, 'automation_discovered_device_purge')->getStatusCode())->toBe(422, $case);
    }
    expect(submit(PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge', 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->calls)->toBe([]);
    $done = submit(PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
    expect($done->getStatusCode())->toBe(303)
        ->and($this->calls[0])->toBe(['purge', [42, 3]]);
    submit(PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
    expect($this->calls[1])->toBe(['purge', [42, null]]);
});

test('old links navigate and old forms are refused', function (): void {
    $legacy = '/automation/discovered-devices/legacy';
    foreach ([
        '' => '/automation/discovered-devices',
        '?header=false&filter=edge&rows=25&sort_column=sysName&sort_direction=DESC&status=Up&network=3&snmp=-1&os=-1' => '/automation/discovered-devices?filter=edge&rows=25&sort_column=sys_name&sort_direction=DESC',
        '?action=actions' => '/automation/discovered-devices',
        '?os=Linux' => '/automation/discovered-devices?os=Linux',
        '?action=export&os=Linux' => EXPORT . '?os=Linux',
        '?action=export' => EXPORT,
        '?action=export&filter=edge' => EXPORT . '?filter=edge',
        '?header=false&action=purge&network_id=3' => PURGE . '?network=3',
        '?action=purge&network=-1' => PURGE,
        '?action=purge' => PURGE,
    ] as $query => $location) {
        $response = get($legacy . $query);
        expect($response->getStatusCode())->toBe(302, $query)
            ->and($response->headers->get('Location'))->toBe($location, $query);
    }
    foreach (['?action=purge&network_id=x', '?action=edit', '?sort_column=password', '?action[]=purge'] as $query) {
        expect(get($legacy . $query)->getStatusCode())->toBe(400, $query);
    }
    foreach ([['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], ['action' => 'purge']] as $body) {
        $refused = submit($legacy, $body);
        expect($refused->getStatusCode())->toBe(409)
            ->and((string) $refused->getContent())->toContain('This Discovered Device form has expired.');
    }
    expect($this->reads)->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('the adder accepts only a confirmed outcome for every requested device', function (): void {
    $marker = LegacyDiscoveredDeviceAdder::MARKER . '=';
    expect(LegacyDiscoveredDeviceAdder::result("noise\n" . $marker . '{"status":"ok","host_template":5}' . "\n"))->toBe(['status' => 'ok', 'host_template' => 5]);
    foreach (['nothing', $marker . '{"status":"failed"}', $marker . '{"status":"ok"}' . "\n" . $marker . '{"status":"ok"}', $marker . 'not json'] as $output) {
        expect(fn() => LegacyDiscoveredDeviceAdder::result($output))->toThrow(\RuntimeException::class, message: $output . ' was accepted');
    }
    expect(LegacyDiscoveredDeviceAdder::outcomes(['devices' => ['7' => ['outcome' => 'added', 'description' => 'edge']]], [7]))->toBe([7 => ['outcome' => 'added', 'description' => 'edge']]);
    foreach ([
        'missing device' => ['devices' => ['7' => ['outcome' => 'added', 'description' => 'edge']]],
        'unknown outcome' => ['devices' => ['7' => ['outcome' => 'exploded', 'description' => ''], '8' => ['outcome' => 'added', 'description' => '']]],
        'no description' => ['devices' => ['7' => ['outcome' => 'added'], '8' => ['outcome' => 'added', 'description' => '']]],
    ] as $case => $result) {
        expect(fn() => LegacyDiscoveredDeviceAdder::outcomes($result, [7, 8]))->toThrow(\RuntimeException::class, message: $case . ' was accepted');
    }
});

test('the adder rechecks access and audits a denial', function (): void {
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willThrowException(new AutomationTemplateAccessDenied(false));
    $audit = $this->createMock(AuditTrail::class);
    $audit->expects($this->once())->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->decision === AuditEvent::DENIED
        && $event->action === 'automation.discovered_device.add'));
    $adder = new LegacyDiscoveredDeviceAdder($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
    $this->expectException(AutomationTemplateAccessDenied::class);
    $adder->add(42, [7], 1, 5, 3);
});

test('the adder refuses an actor whose session changed and a suggestion without integers', function (): void {
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturn(new Actor(7, 'someone else'));
    $audit = $this->createMock(AuditTrail::class);
    $adder = new LegacyDiscoveredDeviceAdder($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
    expect(fn() => $adder->add(42, [7], 1, 5, 3))->toThrow(AutomationTemplateAccessDenied::class, message: 'A different account was allowed to add.');

    $directory = sys_get_temp_dir() . '/kadupul-device-suggest-' . bin2hex(random_bytes(6));
    expect(mkdir($directory . '/bin', 0700, true))->toBeTrue();
    $settings = new \PDO('sqlite::memory:');
    $settings->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $settings->exec("INSERT INTO settings VALUES ('path_php_binary', " . $settings->quote(PHP_BINARY) . ')');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($settings);
    $worker = $directory . '/bin/legacy-discovered-device-add.php';
    try {
        file_put_contents($worker, '<?php echo ' . var_export(LegacyDiscoveredDeviceAdder::MARKER . "={\"status\":\"ok\",\"host_template\":\"5\",\"availability_method\":3}\n", true) . ';');
        $this->expectException(\RuntimeException::class);
        (new LegacyDiscoveredDeviceAdder($database, $audit, $access, $directory))->suggest([7]);
    } finally {
        @unlink($worker);
        @rmdir($directory . '/bin');
        @rmdir($directory);
    }
});

test('the adder audits every confirmed or failed add', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-device-add-' . bin2hex(random_bytes(6));
    expect(mkdir($directory . '/bin', 0700, true))->toBeTrue();
    $settings = new \PDO('sqlite::memory:');
    $settings->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $settings->exec("INSERT INTO settings VALUES ('path_php_binary', " . $settings->quote(PHP_BINARY) . ')');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($settings);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturn(new Actor(42, 'admin'));
    $events = [];
    $audit = $this->createMock(AuditTrail::class);
    $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$events): void {
        $events[] = [$event->decision, $event->outcome, $event->targetId];
    });
    $adder = new LegacyDiscoveredDeviceAdder($database, $audit, $access, $directory);
    $worker = $directory . '/bin/legacy-discovered-device-add.php';
    $failingAudit = $this->createMock(AuditTrail::class);
    $failingAudit->method('record')->willThrowException(new \RuntimeException('audit table unavailable'));
    $report = static fn(string $result, int $exit): string => '<?php file_put_contents(__DIR__ . "/command", stream_get_contents(STDIN)); echo '
        . var_export(LegacyDiscoveredDeviceAdder::MARKER . '=' . $result . "\n", true) . '; exit(' . $exit . ');';
    try {
        file_put_contents($worker, $report('{"status":"ok","host_template":5,"availability_method":3}', 0));
        expect($adder->suggest([7, 8]))->toBe(['host_template' => 5, 'availability_method' => 3])
            ->and(json_decode((string) file_get_contents($directory . '/bin/command'), true))->toBe(['command' => 'suggest', 'devices' => [7, 8]]);
        $added = '{"status":"ok","devices":{"7":{"outcome":"added","description":"edge"},"8":{"outcome":"failed","description":"10.0.0.8"}}}';
        // A failed audit write does not turn a confirmed add into an error.
        file_put_contents($worker, $report('{"status":"ok","devices":{"7":{"outcome":"added","description":"edge"}}}', 0));
        expect((new LegacyDiscoveredDeviceAdder($database, $failingAudit, $access, $directory))->add(42, [7], 1, 5, 3))->toBe([7 => ['outcome' => 'added', 'description' => 'edge']]);
        foreach ([0, 1] as $exit) {
            file_put_contents($worker, $report($added, $exit));
            try {
                expect($adder->add(42, [7, 8], 1, 5, 3))->toBe([7 => ['outcome' => 'added', 'description' => 'edge'], 8 => ['outcome' => 'failed', 'description' => '10.0.0.8']])
                    ->and($exit)->toBe(0, 'A failed worker was confirmed.');
            } catch (\RuntimeException $error) {
                expect($exit)->toBe(1, $error->getMessage());
            }
            expect(json_decode((string) file_get_contents($directory . '/bin/command'), true))->toBe(['command' => 'add', 'actor' => 42, 'devices' => [7, 8], 'poller_id' => 1, 'host_template' => 5, 'availability_method' => 3]);
        }
    } finally {
        foreach ([$worker, $directory . '/bin/command'] as $file) {
            @unlink($file);
        }
        @rmdir($directory . '/bin');
        @rmdir($directory);
    }
    // A selection of several results is audited too: a list of IDs is not a valid audit target.
    expect($events)->toBe([[AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 'automation_device'], [AuditEvent::ALLOWED, AuditEvent::FAILED, 'automation_device']]);
});

/**
 * @param list<int> $ids
 * @return array<string, string>
 */
function action(array $ids): array
{
    return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys(array_map('strval', $ids), REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), '_token' => 'csrf-token'];
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $body */
function submit(string $uri, array $body, string $form = 'automation_bulk_action', string $origin = 'http://localhost'): Response
{
    $wrapped = str_contains($uri, '/legacy') ? $body : [$form => $body];
    return test()->kernel->handle(Request::create($uri, 'POST', $wrapped, server: ['HTTP_ORIGIN' => $origin]));
}
