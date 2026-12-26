<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveryNetworkActionRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

// The Network list's bulk actions and the automation_networks.php forwarder.

const REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const ACTION = '/automation/networks/actions/';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->authorizationFails = false;
    $this->readFails = false;
    $this->reads = 0;
    $this->configuration = ['collector_id' => 1];
    $this->calls = [];
    $this->outcomes = [];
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
    $this->networks = [3 => new DiscoveryNetwork(3, 'Core <b>', 254, [], REVISION), 7 => new DiscoveryNetwork(7, 'Edge', 16, [], REVISION)];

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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['delete', 'enable', 'disable', 'discover', 'cancel'] as $operation) {
            expect(get(ACTION . $operation . '?ids[]=7')->getStatusCode())->toBe($status, $operation)
                ->and(submit(ACTION . $operation . '?ids[]=7', action([7]))->getStatusCode())->toBe($status, $operation);
        }
        foreach (['/automation/networks/legacy', '/automation/networks/legacy?action=edit&id=7'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(submit($path, ['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('confirmation lists the selection and refuses malformed ones before reading', function (): void {
    $response = get(ACTION . 'delete?ids[]=7&ids[]=3&ids[]=7');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    foreach (['Click Continue to delete the following Networks.', '<li>Core &lt;b&gt;</li>', '<li>Edge</li>', 'name="automation_bulk_action[selection]" value="[3,7]"',
        'action="/automation/networks/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=7"', 'href="/automation/networks"'] as $text) {
        expect($page)->toContain($text);
    }
    expect($page)->not->toContain('debug')
        ->not->toMatch('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i')
        ->and($this->kernel->handle(Request::create(ACTION . 'delete?ids[]=7', 'HEAD'))->getContent())->toBe('');
    foreach (['enable' => 'Click Continue to enable the following Networks.', 'disable' => 'Click Continue to disable the following Networks.',
        'cancel' => 'Click Continue to cancel ongoing Network Discoveries.'] as $operation => $intro) {
        expect((string) get(ACTION . $operation . '?ids[]=7')->getContent())->toInclude($intro, $operation);
    }
    $discover = (string) get(ACTION . 'discover?ids[]=7')->getContent();
    expect($discover)->toContain('Click Continue to discover the following Networks.')
        ->toMatch('/<input type="checkbox"[^>]*name="automation_bulk_action\[debug\]"/')
        ->toContain('Run discover in debug mode');

    $reads = $this->reads;
    expect((string) get(ACTION . 'delete')->getContent())->toContain('Select at least one Network.')
        ->and((string) get(ACTION . 'enable?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getContent())->toContain('Select at most 100 Networks at a time.');
    foreach (['', 'ids=7', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[]=1e2', 'ids[]=-7', 'ids[]=4294967296', 'ids[]=99999999999', 'ids[a]=7', 'ids[][]=7', 'ids[]=7&ids[]='] as $query) {
        foreach (['delete', 'discover'] as $operation) {
            expect(get(ACTION . $operation . '?' . $query)->getStatusCode())->toBe(400, $query)
                ->and(submit(ACTION . $operation . '?' . $query, action([7]))->getStatusCode())->toBe(400, $query);
        }
    }
    expect($this->reads)->toBe($reads)
        ->and(get(ACTION . 'delete?ids[]=7&ids[]=9')->getStatusCode())->toBe(404)
        ->and(get(ACTION . 'purge?ids[]=7')->getStatusCode())->toBe(404)
        ->and(get(ACTION . 'delete?ids[]=4294967295')->getStatusCode())->toBe(404)
        ->and($this->calls)->toBe([]);
});

test('actions write only from a post with the token selection and revisions', function (): void {
    $delete = ACTION . 'delete?ids[]=3&ids[]=7';
    $fields = action([3, 7]);
    foreach ([
        'untouched form without a token' => array_diff_key($fields, ['_token' => true]),
        'extra field' => $fields + ['drp_action' => '1'],
        'debug on a delete' => $fields + ['debug' => '1'],
        'another selection' => ['selection' => '[7]'] + $fields,
        'malformed selection' => ['selection' => '['] + $fields,
        'array selection' => ['selection' => ['3', '7']] + $fields,
        'revisions for other networks' => ['revisions' => json_encode(['3' => REVISION, '5' => REVISION])] + $fields,
        'non-text revision' => ['revisions' => '{"3":1,"7":2}'] + $fields,
    ] as $case => $body) {
        expect(submit($delete, $body)->getStatusCode())->toBe(422, $case);
    }
    expect(submit($delete, $fields, 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->calls)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'remote' => 502, 'revoked' => 403] as $revision => $status) {
        $refused = submit($delete, ['revisions' => json_encode(['3' => REVISION, '7' => $revision])] + $fields);
        expect($refused->getStatusCode())->toBe($status, $revision)
            ->and((string) $refused->getContent())->not->toContain('primary collector');
    }
    expect((string) submit(ACTION . 'cancel?ids[]=3&ids[]=7', ['revisions' => json_encode(['3' => REVISION, '7' => 'remote'])] + $fields)->getContent())->toContain('Cancel outcome is uncertain. Check the Network list before retrying.')
        ->and($this->calls)->toBe([]);

    $revisions = [3 => REVISION, 7 => REVISION];
    foreach (['delete' => ['deleteNetworks', [42, [3, 7], $revisions]], 'enable' => ['setEnabled', [42, [3, 7], $revisions, true]],
        'disable' => ['setEnabled', [42, [3, 7], $revisions, false]], 'cancel' => ['cancelDiscovery', [42, [3, 7], $revisions]]] as $operation => $call) {
        $done = submit(ACTION . $operation . '?ids[]=3&ids[]=7', $fields);
        expect($done->getStatusCode())->toBe(303, $operation)
            ->and($done->headers->get('Location'))->toBe('/automation/networks')
            ->and($this->calls[array_key_last($this->calls)])->toBe($call, $operation);
    }
});

test('discover now reports each networks outcome', function (): void {
    $discover = ACTION . 'discover?ids[]=3&ids[]=7';
    $fields = action([3, 7]);
    // An unconfirmed start is uncertain, not a success.
    $uncertain = submit($discover, $fields);
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Discovery start outcome is uncertain. Check the Network list before retrying.');

    $this->outcomes = [3 => DiscoveryLauncher::RUNNING, 7 => DiscoveryLauncher::STARTED];
    $started = submit($discover, $fields + ['debug' => '1']);
    expect($started->getStatusCode())->toBe(200);
    $page = (string) $started->getContent();
    expect($page)->toContain("Can Not Restart Discovery for Discovery in Progress for Network &#039;Core &lt;b&gt;&#039;")
        ->toContain('Discovery started for Network &#039;Edge&#039;.')
        ->toContain('href="/automation/networks"')
        ->and($this->calls[0])->toBe(['discover', [42, [3, 7], true]]);

    $this->outcomes = [7 => DiscoveryLauncher::DISABLED];
    $disabled = (string) submit(ACTION . 'discover?ids[]=7', action([7]))->getContent();
    expect($disabled)->toContain('Can Not Perform Discovery for Disabled Network &#039;Edge&#039;')
        ->and($this->calls[1])->toBe(['discover', [42, [7], false]]);

    $this->outcomes = [3 => DiscoveryLauncher::UNREACHABLE, 7 => DiscoveryLauncher::MISSING];
    $unreachable = (string) submit($discover, $fields)->getContent();
    expect($unreachable)->toContain('The Data Collector of Network &#039;Core &lt;b&gt;&#039; did not answer. Discovery was not started.')
        ->toContain('Network &#039;Edge&#039; no longer exists.');

    // Access withdrawn after the confirmation was shown is a denial, not an uncertain outcome.
    $this->outcomes = ['revoked'];
    expect(submit($discover, $fields)->getStatusCode())->toBe(403);

    // A network edited after the confirmation was shown is not started.
    $this->networks[7] = new DiscoveryNetwork(7, 'Edge', 16, [], 'changed');
    expect(submit(ACTION . 'discover?ids[]=7', action([7]))->getStatusCode())->toBe(409)
        ->and($this->calls)->toHaveCount(3);
});

test('backend failures become bad gateway without writing', function (): void {
    $this->authorizationFails = true;
    expect((string) get(ACTION . 'enable?ids[]=7')->getContent())->toContain('Unable to load Networks. Reload before retrying.')
        ->and(get('/automation/networks/legacy')->getStatusCode())->toBe(502)
        ->and($this->reads)->toBe(0);
    $this->authorizationFails = false;
    $this->readFails = true;
    expect(get(ACTION . 'enable?ids[]=7')->getStatusCode())->toBe(502)
        ->and($this->calls)->toBe([]);
});

test('old links navigate and old forms are refused', function (): void {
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
        $response = get('/automation/networks/legacy' . $query);
        expect($response->getStatusCode())->toBe(302, $query)
            ->and($response->headers->get('Location'))->toBe($location, $query);
    }
    foreach (['?action=save', '?action=save&id=7'] as $query) {
        expect(get('/automation/networks/legacy' . $query)->getStatusCode())->toBe(409, $query);
    }
    foreach (['?action=edit&id=x', '?action=edit&id=07', '?action[]=edit', '?action=purge', '?clear=2', '?sort_column=password'] as $query) {
        expect(get('/automation/networks/legacy' . $query)->getStatusCode())->toBe(400, $query);
    }
    foreach ([['action' => 'actions', 'drp_action' => '1', 'chk_7' => 'on'], ['action' => 'actions', 'drp_action' => '1', 'selected_items' => 'a:1:{i:0;s:1:"7";}'],
        ['action' => 'save', 'id' => '7', 'name' => 'x']] as $body) {
        $refused = submit('/automation/networks/legacy', $body);
        expect($refused->getStatusCode())->toBe(409)
            ->and((string) $refused->getContent())->toContain('This Network Discovery Range form has expired.');
    }
    expect($this->reads)->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('pages keep every link below a subdirectory', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/automation/networks/actions/enable?ids[]=7', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/automation/networks/actions/enable?ids%5B0%5D=7"')
        ->toContain('href="/cacti/app.php/automation/networks"')
        ->and($this->kernel->handle(Request::create('/cacti/app.php/automation/networks/actions/enable?ids[]=7', 'POST', ['automation_bulk_action' => action([7])], server: $server))->headers->get('Location'))->toBe('/cacti/app.php/automation/networks')
        ->and($this->kernel->handle(Request::create('/cacti/app.php/automation/networks/legacy?action=edit&id=7', server: $server))->headers->get('Location'))->toBe('/cacti/app.php/automation/networks/7/edit');
});

test('pages render in the configured locale', function (): void {
    $this->configuration['forced_locale'] = 'fr-FR';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    $html = (string) $this->kernel->handle(Request::create(ACTION . 'discover?ids[]=7', 'GET', [], ['Cacti' => 'fixture']))->getContent();
    expect($html)->toContain('<html lang="fr">');
    foreach (['Découvrir maintenant', 'Continuer', 'Annuler'] as $text) {
        expect($html)->toContain($text);
    }
});

test('the launcher rechecks access before starting anything', function (): void {
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->expects($this->exactly(2))->method('authorize')->willReturnOnConsecutiveCalls(
        $this->throwException(new AutomationTemplateAccessDenied(false)),
        // Another account's session is not this actor's.
        new Actor(43, 'other'),
    );
    $audit = $this->createMock(AuditTrail::class);
    // The refusal is audited as a denial, and nothing is started.
    $audit->expects($this->exactly(2))->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->decision === AuditEvent::DENIED
        && $event->outcome === AuditEvent::DENIED && $event->action === 'automation.discovery_network.discover'));
    $launcher = new LegacyDiscoveryLauncher($this->createMock(DatabaseConnection::class), $audit, $access, '/nonexistent');
    foreach (['revoked', 'other account'] as $case) {
        expect(fn() => $launcher->discover(42, [3], false))->toThrow(AutomationTemplateAccessDenied::class, message: $case . ' started a discovery');
    }
});

test('the launcher confirms only a worker that succeeded', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-discover-' . bin2hex(random_bytes(6));
    expect(mkdir($directory . '/bin', 0700, true))->toBeTrue();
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
        expect((new LegacyDiscoveryLauncher($database, $failingAudit, $access, $directory))->discover(42, [3], false))->toBe([3 => 'started']);
        foreach ([0, 1] as $exit) {
            // The worker receives the command on STDIN and reports on STDOUT.
            file_put_contents($worker, '<?php file_put_contents(__DIR__ . "/command", stream_get_contents(STDIN)); '
                . 'echo "' . $marker . '={\\"status\\":\\"ok\\",\\"networks\\":{\\"3\\":\\"started\\",\\"7\\":\\"running\\"}}\\n"; exit(' . $exit . ');');
            try {
                $outcomes = $launcher->discover(42, [3, 7], true);
                expect($exit)->toBe(0, 'A failed worker was confirmed.')
                    ->and($outcomes)->toBe([3 => 'started', 7 => 'running']);
            } catch (\RuntimeException $error) {
                expect($exit)->toBe(1, $error->getMessage())
                    ->and($error->getMessage())->toBe('Discovery start was not confirmed.');
            }
            expect(json_decode((string) file_get_contents($directory . '/bin/command'), true))->toBe(['actor' => 42, 'networks' => [3, 7], 'debug' => true]);
        }
    } finally {
        foreach ([$worker, $directory . '/bin/command'] as $file) {
            @unlink($file);
        }
        @rmdir($directory . '/bin');
        @rmdir($directory);
    }
    expect($events)->toBe([[AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 'automation_network'], [AuditEvent::ALLOWED, AuditEvent::FAILED, 'automation_network']]);
});

test('an old link that cannot be built is a bad gateway', function (): void {
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(42, 'admin'));
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturn(new Actor(42, 'admin'));
    $urls = $this->createMock(UrlGeneratorInterface::class);
    $urls->method('generate')->willThrowException(new \RuntimeException('router unavailable'));
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);
    $response = (new LegacyAutomationPageController($console, $access, $urls, $translator))->networks(Request::create('/automation/networks/legacy?action=edit&id=7'));
    expect($response->getStatusCode())->toBe(502)
        ->and($response->getContent())->toBe('Unable to load Networks. Reload before retrying.');
});

test('the launcher accepts only an outcome for every requested network', function (): void {
    $marker = LegacyDiscoveryLauncher::MARKER . '=';
    expect(LegacyDiscoveryLauncher::outcomes($marker . '{"status":"ok","networks":{"3":"unreachable"}}', [3]))->toBe([3 => 'unreachable'])
        ->and(LegacyDiscoveryLauncher::outcomes("legacy noise\n" . $marker . '{"status":"ok","networks":{"3":"started","7":"disabled"}}' . "\n", [3, 7]))->toBe([3 => 'started', 7 => 'disabled']);
    foreach ([
        'no marker' => 'nothing',
        'failed' => $marker . '{"status":"failed"}',
        'missing network' => $marker . '{"status":"ok","networks":{"3":"started"}}',
        'extra network' => $marker . '{"status":"ok","networks":{"3":"started","7":"started","9":"started"}}',
        'unknown outcome' => $marker . '{"status":"ok","networks":{"3":"started","7":"exploded"}}',
        'two markers' => $marker . '{"status":"ok","networks":{"3":"started","7":"started"}}' . "\n" . $marker . '{"status":"ok","networks":{"3":"started","7":"started"}}',
    ] as $case => $output) {
        expect(fn() => LegacyDiscoveryLauncher::outcomes($output, [3, 7]))->toThrow(\RuntimeException::class, message: $case . ' was accepted');
    }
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
function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
{
    $wrapped = str_contains($uri, '/legacy') ? $body : ['automation_bulk_action' => $body];
    return test()->kernel->handle(Request::create($uri, 'POST', $wrapped, server: ['HTTP_ORIGIN' => $origin]));
}
