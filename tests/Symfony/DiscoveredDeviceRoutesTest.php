<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The Discovered Device list's Add Device, Delete Device, Export and Purge, and the automation_devices.php forwarder. */
final class DiscoveredDeviceRoutesTest extends TestCase
{
    private const string REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const string ACTION = '/automation/discovered-devices/actions/';
    private const string PURGE = '/automation/discovered-devices/purge';
    private const string EXPORT = '/automation/discovered-devices/export';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $readFails = false;
    private bool $suggestFails = false;
    private bool $suggestDenied = false;
    private bool $accessFails = false;
    private ?string $purgeFails = null;
    private int $reads = 0;
    /** @var array<int, DiscoveredDevice> */
    private array $devices;
    /** @var list<array{string, list<mixed>}> */
    private array $calls = [];
    /** @var array<int, array{outcome: string, description: string}>|null */
    private ?array $added = null;
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    protected function setUp(): void
    {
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
        $this->devices = [7 => new DiscoveredDevice(7, 3, 'edge <b>', '10.0.0.7', self::REVISION), 8 => new DiscoveredDevice(8, 3, '', '10.0.0.8', self::REVISION)];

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
        $store->method('export')->willReturnCallback(function (string $filter): iterable {
            $this->reads++;
            if ($this->readFails) {
                throw new \RuntimeException('database unavailable');
            }
            $this->calls[] = ['export', [$filter]];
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheStore(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach (['add', 'delete'] as $operation) {
                self::assertSame($status, $this->get(self::ACTION . $operation . '?ids[]=7')->getStatusCode(), $operation);
                self::assertSame($status, $this->submit(self::ACTION . $operation . '?ids[]=7', self::action([7]))->getStatusCode(), $operation);
            }
            foreach ([self::EXPORT, self::PURGE, '/automation/discovered-devices/legacy', '/automation/discovered-devices/legacy?action=purge'] as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
            }
            self::assertSame($status, $this->submit(self::PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge')->getStatusCode());
            self::assertSame($status, $this->submit('/automation/discovered-devices/legacy', ['action' => 'purge'])->getStatusCode());
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->calls);
    }

    public function testAddConfirmationOffersTheLegacyChoicesWithTheMatchedTemplate(): void
    {
        $response = $this->get(self::ACTION . 'add?ids[]=8&ids[]=7');
        self::assertSame(200, $response->getStatusCode());
        $page = (string) $response->getContent();
        foreach (['Click Continue to add the following Discovered Devices.', '<li>edge &lt;b&gt; (10.0.0.7)</li>', '<li>unknown (10.0.0.8)</li>',
            '<option value="1">Main Poller</option>', 'Linux &lt;Host&gt;'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        // The template every selected result's Device Rule matched, and its availability method, are preselected.
        self::assertMatchesRegularExpression('/<option value="2" selected="selected">Edge collector<\/option>/', $page);
        self::assertMatchesRegularExpression('/<option value="5" selected="selected">Cisco Router<\/option>/', $page);
        self::assertMatchesRegularExpression('/<option value="3" selected="selected">Ping<\/option>/', $page);
        self::assertSame(['suggest', [[7, 8]]], $this->calls[0]);
        self::assertStringContainsString('Click Continue to delete the following Discovered Devices.', (string) $this->get(self::ACTION . 'delete?ids[]=7')->getContent());
        self::assertSame(404, $this->get(self::ACTION . 'purge?ids[]=7')->getStatusCode());
        self::assertSame(404, $this->get(self::ACTION . 'add?ids[]=7&ids[]=9')->getStatusCode());
        foreach (['', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[a]=7'] as $query) {
            self::assertSame(400, $this->get(self::ACTION . 'add?' . $query)->getStatusCode(), $query);
        }
        self::assertCount(2, $this->calls);
    }

    public function testAFailedTemplateSuggestionStillOffersTheAddForm(): void
    {
        $this->suggestFails = true;
        $response = $this->get(self::ACTION . 'add?ids[]=7');
        self::assertSame(200, $response->getStatusCode());
        $page = (string) $response->getContent();
        self::assertStringContainsString('Click Continue to add the following Discovered Devices.', $page);
        self::assertStringNotContainsString('<option value="5" selected="selected">', $page);
        self::assertSame([['suggest', [[7]]]], $this->calls);
    }

    public function testARevokedRealmDuringTheSuggestionStopsTheAddForm(): void
    {
        $this->suggestDenied = true;
        // Not 200: the form is not offered with an empty suggestion, as it is for a failed lookup.
        self::assertSame(502, $this->get(self::ACTION . 'add?ids[]=7')->getStatusCode());
    }

    public function testAFailedAccessLookupIsTemporaryOnEveryEntryPoint(): void
    {
        $this->accessFails = true;
        foreach ([self::ACTION . 'add?ids[]=7', self::ACTION . 'delete?ids[]=7', self::EXPORT, self::PURGE, '/automation/discovered-devices/legacy'] as $path) {
            self::assertSame(502, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame([], $this->calls);
    }

    public function testAnUnreadableNetworkListAndAnUnconfirmedPurgeAreTemporary(): void
    {
        $this->readFails = true;
        self::assertSame(502, $this->get(self::PURGE)->getStatusCode());
        $this->readFails = false;
        $this->purgeFails = 'failed';
        $uncertain = $this->submit(self::PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertStringContainsString('Purge outcome is uncertain. Check the Discovered Device list before retrying.', (string) $uncertain->getContent());
        $this->purgeFails = 'denied';
        self::assertSame(403, $this->submit(self::PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge')->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testAddAndDeleteWriteOnlyFromAPostWithTheTokenSelectionAndRevisions(): void
    {
        $add = self::ACTION . 'add?ids[]=7&ids[]=8';
        $fields = self::action([7, 8]) + ['poller_id' => '1', 'host_template' => '9', 'availability_method' => '3'];
        foreach ([
            'untouched form without a token' => array_diff_key($fields, ['_token' => true]),
            'unknown template' => ['host_template' => '7'] + $fields,
            'unknown availability method' => ['availability_method' => '8'] + $fields,
            'missing collector' => array_diff_key($fields, ['poller_id' => true]),
            'extra field' => $fields + ['drp_action' => '1'],
        ] as $case => $body) {
            self::assertSame(422, $this->submit($add, $body)->getStatusCode(), $case);
        }
        self::assertSame([], $this->calls);
        // An unconfirmed add is uncertain, not a success.
        $uncertain = $this->submit($add, $fields);
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertStringContainsString('Add outcome is uncertain. Check the Device list before retrying.', (string) $uncertain->getContent());

        $this->added = [7 => ['outcome' => DiscoveredDeviceAdder::ADDED, 'description' => 'edge <b>'], 8 => ['outcome' => DiscoveredDeviceAdder::FAILED, 'description' => '10.0.0.8']];
        $done = $this->submit($add, $fields);
        self::assertSame(200, $done->getStatusCode());
        $page = (string) $done->getContent();
        self::assertStringContainsString('Device edge &lt;b&gt; Added to Kadupul', $page);
        self::assertStringContainsString('<strong>Device 10.0.0.8 Not Added to Kadupul</strong>', $page);
        // The submitted IDs, not the positions of the options.
        self::assertSame(['add', [42, [7, 8], 1, 9, 3]], $this->calls[0]);

        $this->devices[8] = new DiscoveredDevice(8, 3, '', '10.0.0.8', 'changed');
        self::assertSame(409, $this->submit($add, $fields)->getStatusCode());
        self::assertCount(1, $this->calls);

        $delete = self::ACTION . 'delete?ids[]=7';
        foreach (['stale' => 409, 'revoked' => 403] as $revision => $status) {
            self::assertSame($status, $this->submit($delete, ['revisions' => json_encode(['7' => $revision])] + self::action([7]))->getStatusCode(), $revision);
        }
        $deleted = $this->submit($delete, self::action([7]));
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame('/automation/discovered-devices', $deleted->headers->get('Location'));
        self::assertSame(['deleteDevices', [42, [7], [7 => self::REVISION]]], $this->calls[1]);
    }

    public function testExportWritesTheLegacyColumnsAsSafeCsv(): void
    {
        $this->rows = [
            ['hostname' => 'edge,gw', 'ip' => '10.0.0.7', 'sysName' => '=HYPERLINK("x")', 'sysLocation' => '', 'sysContact' => '@ops', 'sysDescr' => 'Line "one"',
                'os' => 'Linux', 'sysUptime' => 9000000, 'snmp' => true, 'up' => false],
            ['hostname' => '', 'ip' => '10.0.0.8', 'sysName' => '', 'sysLocation' => '', 'sysContact' => '', 'sysDescr' => '', 'os' => '', 'sysUptime' => 0, 'snmp' => false, 'up' => true],
        ];
        ob_start();
        $response = $this->get(self::EXPORT . '?filter=edge');
        $response->sendContent();
        $csv = (string) ob_get_clean();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('attachment; filename=discovery_results.csv', $response->headers->get('Content-Disposition'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame("Host,IP,\"System Name\",\"System Location\",\"System Contact\",\"System Description\",OS,Uptime,SNMP,Status\n"
            . "\"edge,gw\",10.0.0.7,\"'=HYPERLINK(\"\"x\"\")\",N/A,'@ops,\"Line \"\"one\"\"\",Linux,\"1 days 1 hours\",Up,Down\n"
            . "\"Not Detected\",10.0.0.8,N/A,N/A,N/A,N/A,N/A,N/A,Down,Up\n", $csv);
        self::assertSame(['export', ['edge']], $this->calls[0]);
        $head = $this->kernel->handle(Request::create(self::EXPORT . '?filter=edge', 'HEAD'));
        self::assertSame(200, $head->getStatusCode());
        foreach (['Content-Type', 'Content-Disposition', 'Cache-Control'] as $header) {
            self::assertSame($response->headers->get($header), $head->headers->get($header), $header);
        }
        ob_start();
        $head->sendContent();
        self::assertSame('', ob_get_clean());
        self::assertSame(['1 days 0 hours'], array_slice(DiscoveredDeviceResultsController::row(['sysUptime' => 8640000] + $this->rows[1], ['not_detected' => '', 'up' => '', 'down' => '']), 7, 1));

        foreach (['?filter[]=x', '?network=3', '?filter=' . str_repeat('x', 256)] as $query) {
            self::assertSame(400, $this->get(self::EXPORT . $query)->getStatusCode(), $query);
        }
        $this->readFails = true;
        self::assertSame(502, $this->get(self::EXPORT)->getStatusCode());
    }

    public function testPurgeAsksFirstAndDeletesOnlyFromAPostWithTheToken(): void
    {
        $page = (string) $this->get(self::PURGE . '?network=3')->getContent();
        self::assertStringContainsString('Purge Discovered Devices', $page);
        self::assertStringContainsString('Edge &lt;i&gt;', $page);
        self::assertMatchesRegularExpression('/<option value="3" selected="selected">Edge &lt;i&gt;<\/option>/', $page);
        self::assertMatchesRegularExpression('/<option value="0" selected="selected">All Networks<\/option>/', (string) $this->get(self::PURGE)->getContent());
        // A named Network without results has nothing to purge.
        self::assertSame('/automation/discovered-devices', $this->get(self::PURGE . '?network=5')->headers->get('Location'));
        foreach (['?network=x', '?network=03', '?network[]=3'] as $query) {
            self::assertSame(400, $this->get(self::PURGE . $query)->getStatusCode(), $query);
        }
        foreach ([
            'untouched form without a token' => ['network' => '0'],
            'unknown network' => ['network' => '9', '_token' => 'csrf-token'],
            'extra field' => ['network' => '0', '_token' => 'csrf-token', 'drp_action' => '1'],
        ] as $case => $body) {
            self::assertSame(422, $this->submit(self::PURGE, $body, 'automation_discovered_device_purge')->getStatusCode(), $case);
        }
        self::assertSame(422, $this->submit(self::PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge', 'https://attacker.invalid')->getStatusCode());
        self::assertSame([], $this->calls);
        $done = $this->submit(self::PURGE, ['network' => '3', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
        self::assertSame(303, $done->getStatusCode());
        self::assertSame(['purge', [42, 3]], $this->calls[0]);
        $this->submit(self::PURGE, ['network' => '0', '_token' => 'csrf-token'], 'automation_discovered_device_purge');
        self::assertSame(['purge', [42, null]], $this->calls[1]);
    }

    public function testOldLinksNavigateAndOldFormsAreRefused(): void
    {
        $legacy = '/automation/discovered-devices/legacy';
        foreach ([
            '' => '/automation/discovered-devices',
            '?header=false&filter=edge&rows=25&sort_column=sysName&sort_direction=DESC&status=Up&network=3&snmp=-1&os=-1' => '/automation/discovered-devices?filter=edge&rows=25&sort_column=sys_name&sort_direction=DESC',
            '?action=actions' => '/automation/discovered-devices',
            '?action=export' => self::EXPORT,
            '?action=export&filter=edge' => self::EXPORT . '?filter=edge',
            '?header=false&action=purge&network_id=3' => self::PURGE . '?network=3',
            '?action=purge&network=-1' => self::PURGE,
            '?action=purge' => self::PURGE,
        ] as $query => $location) {
            $response = $this->get($legacy . $query);
            self::assertSame(302, $response->getStatusCode(), $query);
            self::assertSame($location, $response->headers->get('Location'), $query);
        }
        foreach (['?action=purge&network_id=x', '?action=edit', '?sort_column=password', '?action[]=purge'] as $query) {
            self::assertSame(400, $this->get($legacy . $query)->getStatusCode(), $query);
        }
        foreach ([['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], ['action' => 'purge']] as $body) {
            $refused = $this->submit($legacy, $body);
            self::assertSame(409, $refused->getStatusCode());
            self::assertStringContainsString('This Discovered Device form has expired.', (string) $refused->getContent());
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->calls);
    }

    public function testTheAdderAcceptsOnlyAConfirmedOutcomeForEveryRequestedDevice(): void
    {
        $marker = LegacyDiscoveredDeviceAdder::MARKER . '=';
        self::assertSame(['status' => 'ok', 'host_template' => 5], LegacyDiscoveredDeviceAdder::result("noise\n" . $marker . '{"status":"ok","host_template":5}' . "\n"));
        foreach (['nothing', $marker . '{"status":"failed"}', $marker . '{"status":"ok"}' . "\n" . $marker . '{"status":"ok"}', $marker . 'not json'] as $output) {
            try {
                LegacyDiscoveredDeviceAdder::result($output);
                self::fail($output . ' was accepted');
            } catch (\RuntimeException) {
            }
        }
        self::assertSame([7 => ['outcome' => 'added', 'description' => 'edge']], LegacyDiscoveredDeviceAdder::outcomes(['devices' => ['7' => ['outcome' => 'added', 'description' => 'edge']]], [7]));
        foreach ([
            'missing device' => ['devices' => ['7' => ['outcome' => 'added', 'description' => 'edge']]],
            'unknown outcome' => ['devices' => ['7' => ['outcome' => 'exploded', 'description' => ''], '8' => ['outcome' => 'added', 'description' => '']]],
            'no description' => ['devices' => ['7' => ['outcome' => 'added'], '8' => ['outcome' => 'added', 'description' => '']]],
        ] as $case => $result) {
            try {
                LegacyDiscoveredDeviceAdder::outcomes($result, [7, 8]);
                self::fail($case . ' was accepted');
            } catch (\RuntimeException) {
            }
        }
    }

    public function testTheAdderRechecksAccessAndAuditsADenial(): void
    {
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->method('authorize')->willThrowException(new AutomationTemplateAccessDenied(false));
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects(self::once())->method('record')->with(self::callback(static fn(AuditEvent $event): bool => $event->decision === AuditEvent::DENIED
            && $event->action === 'automation.discovered_device.add'));
        $adder = new LegacyDiscoveredDeviceAdder($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
        $this->expectException(AutomationTemplateAccessDenied::class);
        $adder->add(42, [7], 1, 5, 3);
    }

    public function testTheAdderRefusesAnActorWhoseSessionChangedAndASuggestionWithoutIntegers(): void
    {
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->method('authorize')->willReturn(new Actor(7, 'someone else'));
        $audit = $this->createMock(AuditTrail::class);
        $adder = new LegacyDiscoveredDeviceAdder($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
        try {
            $adder->add(42, [7], 1, 5, 3);
            self::fail('A different account was allowed to add.');
        } catch (AutomationTemplateAccessDenied) {
        }

        $directory = sys_get_temp_dir() . '/kadupul-device-suggest-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory . '/bin', 0700, true));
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
    }

    public function testTheAdderAuditsEveryConfirmedOrFailedAdd(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-device-add-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory . '/bin', 0700, true));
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
            self::assertSame(['host_template' => 5, 'availability_method' => 3], $adder->suggest([7, 8]));
            self::assertSame(['command' => 'suggest', 'devices' => [7, 8]], json_decode((string) file_get_contents($directory . '/bin/command'), true));
            $added = '{"status":"ok","devices":{"7":{"outcome":"added","description":"edge"},"8":{"outcome":"failed","description":"10.0.0.8"}}}';
            // A failed audit write does not turn a confirmed add into an error.
            file_put_contents($worker, $report('{"status":"ok","devices":{"7":{"outcome":"added","description":"edge"}}}', 0));
            self::assertSame([7 => ['outcome' => 'added', 'description' => 'edge']], (new LegacyDiscoveredDeviceAdder($database, $failingAudit, $access, $directory))->add(42, [7], 1, 5, 3));
            foreach ([0, 1] as $exit) {
                file_put_contents($worker, $report($added, $exit));
                try {
                    self::assertSame([7 => ['outcome' => 'added', 'description' => 'edge'], 8 => ['outcome' => 'failed', 'description' => '10.0.0.8']], $adder->add(42, [7, 8], 1, 5, 3));
                    self::assertSame(0, $exit, 'A failed worker was confirmed.');
                } catch (\RuntimeException $error) {
                    self::assertSame(1, $exit, $error->getMessage());
                }
                self::assertSame(
                    ['command' => 'add', 'actor' => 42, 'devices' => [7, 8], 'poller_id' => 1, 'host_template' => 5, 'availability_method' => 3],
                    json_decode((string) file_get_contents($directory . '/bin/command'), true)
                );
            }
        } finally {
            foreach ([$worker, $directory . '/bin/command'] as $file) {
                @unlink($file);
            }
            @rmdir($directory . '/bin');
            @rmdir($directory);
        }
        // A selection of several results is audited too: a list of IDs is not a valid audit target.
        self::assertSame([[AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 'automation_device'], [AuditEvent::ALLOWED, AuditEvent::FAILED, 'automation_device']], $events);
    }

    /**
     * @param list<int> $ids
     * @return array<string, string>
     */
    private static function action(array $ids): array
    {
        return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys(array_map('strval', $ids), self::REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), '_token' => 'csrf-token'];
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $body */
    private function submit(string $uri, array $body, string $form = 'automation_bulk_action', string $origin = 'http://localhost'): Response
    {
        $wrapped = str_contains($uri, '/legacy') ? $body : [$form => $body];
        return $this->kernel->handle(Request::create($uri, 'POST', $wrapped, server: ['HTTP_ORIGIN' => $origin]));
    }
}
