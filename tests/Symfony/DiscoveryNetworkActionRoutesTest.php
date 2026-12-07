<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveryLauncher;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\DiscoveryNetwork;
use Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveryLauncher;
use Kadupul\Automation\Infrastructure\Symfony\Controller\LegacyAutomationPageController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The Network list's bulk actions and the automation_networks.php forwarder. */
final class DiscoveryNetworkActionRoutesTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string ACTION = '/automation/networks/actions/';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $authorizationFails = false;
    private bool $readFails = false;
    private int $reads = 0;
    /** @var array<int, DiscoveryNetwork> */
    private array $networks;
    /** @var array<string, mixed> */
    private array $configuration = ['collector_id' => 1];
    /** @var list<array{string, list<mixed>}> */
    private array $calls = [];
    /** @var array<int, string> */
    private array $outcomes = [];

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
            $this->denied => throw new AutomationTemplateAccessDenied(false),
            $this->authorizationFails => throw new \RuntimeException('authorization backend down'),
            default => $this->actor,
        });
        $container->set(AutomationTemplateAccess::class, $access);
        $this->networks = [3 => new DiscoveryNetwork(3, 'Core <b>', 254, [], self::REVISION), 7 => new DiscoveryNetwork(7, 'Edge', 16, [], self::REVISION)];

        $store = $this->createMock(DiscoveryNetworkStore::class);
        $store->method('findNetworks')->willReturnCallback(function (array $ids): array {
            $this->reads++;
            if ($this->readFails) {
                throw new \RuntimeException('database unavailable');
            }
            return array_intersect_key($this->networks, array_flip($ids));
        });
        foreach (['deleteNetworks', 'setEnabled', 'cancelDiscovery'] as $method) {
            $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): void {
                $revisions = is_array($arguments[2]) ? $arguments[2] : [];
                match (true) {
                    in_array('stale', $revisions, true) => throw new \InvalidArgumentException('The discovery network changed since you opened this form. Reload before saving.'),
                    in_array('gone', $revisions, true) => throw new \InvalidArgumentException('One or more selected Networks no longer exist.'),
                    in_array('revoked', $revisions, true) => throw new AutomationTemplateAccessDenied(false),
                    in_array('remote', $revisions, true) => throw new \RuntimeException('Discovery Networks must be changed on the primary collector.'),
                    default => $this->calls[] = [$method, $arguments],
                };
            });
        }
        $container->set(DiscoveryNetworkStore::class, $store);
        $launcher = $this->createMock(DiscoveryLauncher::class);
        $launcher->method('discover')->willReturnCallback(function (int $actor, array $ids, bool $debug): array {
            if ($this->outcomes === []) {
                throw new \RuntimeException('Discovery start was not confirmed.');
            }
            if ($this->outcomes === ['revoked']) {
                throw new AutomationTemplateAccessDenied(false);
            }
            $this->calls[] = ['discover', [$actor, $ids, $debug]];
            return array_intersect_key($this->outcomes, array_flip($ids));
        });
        $container->set(DiscoveryLauncher::class, $launcher);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => $this->configuration);
        $container->set(LegacyConfiguration::class, $configuration);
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
            foreach (['delete', 'enable', 'disable', 'discover', 'cancel'] as $operation) {
                self::assertSame($status, $this->get(self::ACTION . $operation . '?ids[]=7')->getStatusCode(), $operation);
                self::assertSame($status, $this->submit(self::ACTION . $operation . '?ids[]=7', self::action([7]))->getStatusCode(), $operation);
            }
            foreach (['/automation/networks/legacy', '/automation/networks/legacy?action=edit&id=7'] as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                self::assertSame($status, $this->submit($path, ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'])->getStatusCode(), $path);
            }
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->calls);
    }

    public function testConfirmationListsTheSelectionAndRefusesMalformedOnesBeforeReading(): void
    {
        $response = $this->get(self::ACTION . 'delete?ids[]=7&ids[]=3&ids[]=7');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $page = (string) $response->getContent();
        foreach (['Click Continue to delete the following Networks.', '<li>Core &lt;b&gt;</li>', '<li>Edge</li>', 'name="automation_bulk_action[selection]" value="[3,7]"',
            'action="/automation/networks/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=7"', 'href="/automation/networks"'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('debug', $page);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i', $page);
        self::assertSame('', $this->kernel->handle(Request::create(self::ACTION . 'delete?ids[]=7', 'HEAD'))->getContent());
        foreach (['enable' => 'Click Continue to enable the following Networks.', 'disable' => 'Click Continue to disable the following Networks.',
            'cancel' => 'Click Continue to cancel ongoing Network Discoveries.'] as $operation => $intro) {
            self::assertStringContainsString($intro, (string) $this->get(self::ACTION . $operation . '?ids[]=7')->getContent(), $operation);
        }
        $discover = (string) $this->get(self::ACTION . 'discover?ids[]=7')->getContent();
        self::assertStringContainsString('Click Continue to discover the following Networks.', $discover);
        self::assertMatchesRegularExpression('/<input type="checkbox"[^>]*name="automation_bulk_action\[debug\]"/', $discover);
        self::assertStringContainsString('Run discover in debug mode', $discover);

        $reads = $this->reads;
        self::assertStringContainsString('Select at least one Network.', (string) $this->get(self::ACTION . 'delete')->getContent());
        self::assertStringContainsString('Select at most 100 Networks at a time.', (string) $this->get(self::ACTION . 'enable?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getContent());
        foreach (['', 'ids=7', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[]=1e2', 'ids[]=-7', 'ids[]=4294967296', 'ids[]=99999999999', 'ids[a]=7', 'ids[][]=7', 'ids[]=7&ids[]='] as $query) {
            foreach (['delete', 'discover'] as $operation) {
                self::assertSame(400, $this->get(self::ACTION . $operation . '?' . $query)->getStatusCode(), $query);
                self::assertSame(400, $this->submit(self::ACTION . $operation . '?' . $query, self::action([7]))->getStatusCode(), $query);
            }
        }
        self::assertSame($reads, $this->reads);
        self::assertSame(404, $this->get(self::ACTION . 'delete?ids[]=7&ids[]=9')->getStatusCode());
        self::assertSame(404, $this->get(self::ACTION . 'purge?ids[]=7')->getStatusCode());
        self::assertSame(404, $this->get(self::ACTION . 'delete?ids[]=4294967295')->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testActionsWriteOnlyFromAPostWithTheTokenSelectionAndRevisions(): void
    {
        $delete = self::ACTION . 'delete?ids[]=3&ids[]=7';
        $fields = self::action([3, 7]);
        foreach ([
            'untouched form without a token' => array_diff_key($fields, ['_token' => true]),
            'extra field' => $fields + ['drp_action' => '1'],
            'debug on a delete' => $fields + ['debug' => '1'],
            'another selection' => ['selection' => '[7]'] + $fields,
            'malformed selection' => ['selection' => '['] + $fields,
            'array selection' => ['selection' => ['3', '7']] + $fields,
            'revisions for other networks' => ['revisions' => json_encode(['3' => self::REVISION, '5' => self::REVISION])] + $fields,
            'non-text revision' => ['revisions' => '{"3":1,"7":2}'] + $fields,
        ] as $case => $body) {
            self::assertSame(422, $this->submit($delete, $body)->getStatusCode(), $case);
        }
        self::assertSame(422, $this->submit($delete, $fields, 'https://attacker.invalid')->getStatusCode());
        self::assertSame([], $this->calls);

        foreach (['stale' => 409, 'gone' => 404, 'remote' => 502, 'revoked' => 403] as $revision => $status) {
            $refused = $this->submit($delete, ['revisions' => json_encode(['3' => self::REVISION, '7' => $revision])] + $fields);
            self::assertSame($status, $refused->getStatusCode(), $revision);
            self::assertStringNotContainsString('primary collector', (string) $refused->getContent());
        }
        self::assertStringContainsString(
            'Cancel outcome is uncertain. Check the Network list before retrying.',
            (string) $this->submit(self::ACTION . 'cancel?ids[]=3&ids[]=7', ['revisions' => json_encode(['3' => self::REVISION, '7' => 'remote'])] + $fields)->getContent()
        );
        self::assertSame([], $this->calls);

        $revisions = [3 => self::REVISION, 7 => self::REVISION];
        foreach (['delete' => ['deleteNetworks', [42, [3, 7], $revisions]], 'enable' => ['setEnabled', [42, [3, 7], $revisions, true]],
            'disable' => ['setEnabled', [42, [3, 7], $revisions, false]], 'cancel' => ['cancelDiscovery', [42, [3, 7], $revisions]]] as $operation => $call) {
            $done = $this->submit(self::ACTION . $operation . '?ids[]=3&ids[]=7', $fields);
            self::assertSame(303, $done->getStatusCode(), $operation);
            self::assertSame('/automation/networks', $done->headers->get('Location'));
            self::assertSame($call, $this->calls[array_key_last($this->calls)], $operation);
        }
    }

    public function testDiscoverNowReportsEachNetworksOutcome(): void
    {
        $discover = self::ACTION . 'discover?ids[]=3&ids[]=7';
        $fields = self::action([3, 7]);
        // An unconfirmed start is uncertain, not a success.
        $uncertain = $this->submit($discover, $fields);
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertStringContainsString('Discovery start outcome is uncertain. Check the Network list before retrying.', (string) $uncertain->getContent());

        $this->outcomes = [3 => DiscoveryLauncher::RUNNING, 7 => DiscoveryLauncher::STARTED];
        $started = $this->submit($discover, $fields + ['debug' => '1']);
        self::assertSame(200, $started->getStatusCode());
        $page = (string) $started->getContent();
        self::assertStringContainsString("Can Not Restart Discovery for Discovery in Progress for Network &#039;Core &lt;b&gt;&#039;", $page);
        self::assertStringContainsString('Discovery started for Network &#039;Edge&#039;.', $page);
        self::assertStringContainsString('href="/automation/networks"', $page);
        self::assertSame(['discover', [42, [3, 7], true]], $this->calls[0]);

        $this->outcomes = [7 => DiscoveryLauncher::DISABLED];
        $disabled = (string) $this->submit(self::ACTION . 'discover?ids[]=7', self::action([7]))->getContent();
        self::assertStringContainsString('Can Not Perform Discovery for Disabled Network &#039;Edge&#039;', $disabled);
        self::assertSame(['discover', [42, [7], false]], $this->calls[1]);

        $this->outcomes = [3 => DiscoveryLauncher::UNREACHABLE, 7 => DiscoveryLauncher::MISSING];
        $unreachable = (string) $this->submit($discover, $fields)->getContent();
        self::assertStringContainsString('The Data Collector of Network &#039;Core &lt;b&gt;&#039; did not answer. Discovery was not started.', $unreachable);
        self::assertStringContainsString('Network &#039;Edge&#039; no longer exists.', $unreachable);

        // Access withdrawn after the confirmation was shown is a denial, not an uncertain outcome.
        $this->outcomes = ['revoked'];
        self::assertSame(403, $this->submit($discover, $fields)->getStatusCode());

        // A network edited after the confirmation was shown is not started.
        $this->networks[7] = new DiscoveryNetwork(7, 'Edge', 16, [], 'changed');
        self::assertSame(409, $this->submit(self::ACTION . 'discover?ids[]=7', self::action([7]))->getStatusCode());
        self::assertCount(3, $this->calls);
    }

    public function testBackendFailuresBecomeBadGatewayWithoutWriting(): void
    {
        $this->authorizationFails = true;
        self::assertStringContainsString('Unable to load Networks. Reload before retrying.', (string) $this->get(self::ACTION . 'enable?ids[]=7')->getContent());
        self::assertSame(502, $this->get('/automation/networks/legacy')->getStatusCode());
        self::assertSame(0, $this->reads);
        $this->authorizationFails = false;
        $this->readFails = true;
        self::assertSame(502, $this->get(self::ACTION . 'enable?ids[]=7')->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testOldLinksNavigateAndOldFormsAreRefused(): void
    {
        foreach ([
            '' => '/automation/networks',
            '?header=false' => '/automation/networks',
            '?filter=Core&rows=25&page=2&sort_column=name&sort_direction=DESC&refresh=20' => '/automation/networks?filter=Core&rows=25&page=2&sort_column=name&sort_direction=DESC',
            '?clear=1&filter=Core' => '/automation/networks',
            '?action=edit' => '/automation/networks/new',
            '?action=edit&id=' => '/automation/networks/new',
            '?action=edit&id=7' => '/automation/networks/7/edit',
            '?action=actions' => '/automation/networks',
        ] as $query => $location) {
            $response = $this->get('/automation/networks/legacy' . $query);
            self::assertSame(302, $response->getStatusCode(), $query);
            self::assertSame($location, $response->headers->get('Location'), $query);
        }
        foreach (['?action=save', '?action=save&id=7'] as $query) {
            self::assertSame(409, $this->get('/automation/networks/legacy' . $query)->getStatusCode(), $query);
        }
        foreach (['?action=edit&id=x', '?action=edit&id=07', '?action[]=edit', '?action=purge', '?clear=2', '?sort_column=password'] as $query) {
            self::assertSame(400, $this->get('/automation/networks/legacy' . $query)->getStatusCode(), $query);
        }
        foreach ([['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], ['action' => 'actions', 'drp_action' => '1', 'selected_items' => 'a:1:{i:0;s:1:"7";}'],
            ['action' => 'save', 'id' => '7', 'name' => 'x']] as $body) {
            $refused = $this->submit('/automation/networks/legacy', $body);
            self::assertSame(409, $refused->getStatusCode());
            self::assertStringContainsString('This Network Discovery Range form has expired.', (string) $refused->getContent());
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->calls);
    }

    public function testPagesKeepEveryLinkBelowASubdirectory(): void
    {
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/automation/networks/actions/enable?ids[]=7', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/automation/networks/actions/enable?ids%5B0%5D=7"', $page);
        self::assertStringContainsString('href="/cacti/app.php/automation/networks"', $page);
        self::assertSame('/cacti/app.php/automation/networks', $this->kernel->handle(Request::create('/cacti/app.php/automation/networks/actions/enable?ids[]=7', 'POST', ['automation_bulk_action' => self::action([7])], server: $server))->headers->get('Location'));
        self::assertSame('/cacti/app.php/automation/networks/7/edit', $this->kernel->handle(Request::create('/cacti/app.php/automation/networks/legacy?action=edit&id=7', server: $server))->headers->get('Location'));
    }

    public function testPagesRenderInTheConfiguredLocale(): void
    {
        $this->configuration['forced_locale'] = 'fr-FR';
        $container = $this->kernel->getContainer()->get('test.service_container');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
        $html = (string) $this->kernel->handle(Request::create(self::ACTION . 'discover?ids[]=7', 'GET', [], ['Cacti' => 'fixture']))->getContent();
        self::assertStringContainsString('<html lang="fr">', $html);
        foreach (['Découvrir maintenant', 'Continuer', 'Annuler'] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function testTheLauncherRechecksAccessBeforeStartingAnything(): void
    {
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->expects(self::exactly(2))->method('authorize')->willReturnOnConsecutiveCalls(
            self::throwException(new AutomationTemplateAccessDenied(false)),
            // Another account's session is not this actor's.
            new Actor(43, 'other'),
        );
        $audit = $this->createMock(AuditTrail::class);
        // The refusal is audited as a denial, and nothing is started.
        $audit->expects(self::exactly(2))->method('record')->with(self::callback(static fn(AuditEvent $event): bool => $event->decision === AuditEvent::DENIED
            && $event->outcome === AuditEvent::DENIED && $event->action === 'automation.discovery_network.discover'));
        $launcher = new LegacyDiscoveryLauncher($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
        foreach (['revoked', 'other account'] as $case) {
            try {
                $launcher->discover(42, [3], false);
                self::fail($case . ' started a discovery');
            } catch (AutomationTemplateAccessDenied) {
            }
        }
    }

    public function testTheLauncherConfirmsOnlyAWorkerThatSucceeded(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-discover-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory . '/bin', 0700, true));
        $settings = new \PDO('sqlite::memory:');
        $settings->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $settings->exec("INSERT INTO settings VALUES ('path_php_binary', " . $settings->quote(' ' . PHP_BINARY . ' ') . ')');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($settings);
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->method('authorize')->willReturn(new Actor(42, 'admin'));
        $events = [];
        $audit = $this->createMock(AuditTrail::class);
        $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$events): void {
            $events[] = [$event->decision, $event->outcome, $event->targetId];
        });
        $launcher = new LegacyDiscoveryLauncher($database, $audit, $access, $directory);
        $worker = $directory . '/bin/legacy-network-discover.php';
        $marker = LegacyDiscoveryLauncher::MARKER;
        $failingAudit = $this->createMock(AuditTrail::class);
        $failingAudit->method('record')->willThrowException(new \RuntimeException('audit table unavailable'));
        try {
            // A failed audit write does not turn a confirmed start into an error.
            file_put_contents($worker, '<?php echo "' . $marker . '={\\"status\\":\\"ok\\",\\"networks\\":{\\"3\\":\\"started\\"}}\\n";');
            self::assertSame([3 => 'started'], (new LegacyDiscoveryLauncher($database, $failingAudit, $access, $directory))->discover(42, [3], false));
            foreach ([0, 1] as $exit) {
                // The worker receives the command on STDIN and reports on STDOUT.
                file_put_contents($worker, '<?php file_put_contents(__DIR__ . "/command", stream_get_contents(STDIN)); '
                    . 'echo "' . $marker . '={\\"status\\":\\"ok\\",\\"networks\\":{\\"3\\":\\"started\\",\\"7\\":\\"running\\"}}\\n"; exit(' . $exit . ');');
                try {
                    $outcomes = $launcher->discover(42, [3, 7], true);
                    self::assertSame(0, $exit, 'A failed worker was confirmed.');
                    self::assertSame([3 => 'started', 7 => 'running'], $outcomes);
                } catch (\RuntimeException $error) {
                    self::assertSame(1, $exit, $error->getMessage());
                    self::assertSame('Discovery start was not confirmed.', $error->getMessage());
                }
                self::assertSame(['actor' => 42, 'networks' => [3, 7], 'debug' => true], json_decode((string) file_get_contents($directory . '/bin/command'), true));
            }
        } finally {
            foreach ([$worker, $directory . '/bin/command'] as $file) {
                @unlink($file);
            }
            @rmdir($directory . '/bin');
            @rmdir($directory);
        }
        self::assertSame([[AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 'automation_network'], [AuditEvent::ALLOWED, AuditEvent::FAILED, 'automation_network']], $events);
    }

    public function testAnOldLinkThatCannotBeBuiltIsABadGateway(): void
    {
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new Actor(42, 'admin'));
        $access = $this->createMock(AutomationTemplateAccess::class);
        $access->method('authorize')->willReturn(new Actor(42, 'admin'));
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willThrowException(new \RuntimeException('router unavailable'));
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $response = (new LegacyAutomationPageController($console, $access, $urls, $translator))->networks(Request::create('/automation/networks/legacy?action=edit&id=7'));
        self::assertSame(502, $response->getStatusCode());
        self::assertSame('Unable to load Networks. Reload before retrying.', $response->getContent());
    }

    public function testTheLauncherAcceptsOnlyAnOutcomeForEveryRequestedNetwork(): void
    {
        $marker = LegacyDiscoveryLauncher::MARKER . '=';
        self::assertSame([3 => 'unreachable'], LegacyDiscoveryLauncher::outcomes($marker . '{"status":"ok","networks":{"3":"unreachable"}}', [3]));
        self::assertSame([3 => 'started', 7 => 'disabled'], LegacyDiscoveryLauncher::outcomes("legacy noise\n" . $marker . '{"status":"ok","networks":{"3":"started","7":"disabled"}}' . "\n", [3, 7]));
        foreach ([
            'no marker' => 'nothing',
            'failed' => $marker . '{"status":"failed"}',
            'missing network' => $marker . '{"status":"ok","networks":{"3":"started"}}',
            'extra network' => $marker . '{"status":"ok","networks":{"3":"started","7":"started","9":"started"}}',
            'unknown outcome' => $marker . '{"status":"ok","networks":{"3":"started","7":"exploded"}}',
            'two markers' => $marker . '{"status":"ok","networks":{"3":"started","7":"started"}}' . "\n" . $marker . '{"status":"ok","networks":{"3":"started","7":"started"}}',
        ] as $case => $output) {
            try {
                LegacyDiscoveryLauncher::outcomes($output, [3, 7]);
                self::fail($case . ' was accepted');
            } catch (\RuntimeException) {
            }
        }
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
    private function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
    {
        $wrapped = str_contains($uri, '/legacy') ? $body : ['automation_bulk_action' => $body];
        return $this->kernel->handle(Request::create($uri, 'POST', $wrapped, server: ['HTTP_ORIGIN' => $origin]));
    }
}
