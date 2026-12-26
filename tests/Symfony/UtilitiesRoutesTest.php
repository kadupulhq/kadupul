<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UtilitiesRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Command\RunUtilityMaintenance;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\SystemDiagnostics;
use Kadupul\Platform\Application\Port\UtilityExtensions;
use Kadupul\Platform\Application\Port\UtilityMaintenance;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\ViewUtilities;
use Kadupul\Platform\Application\ReadModel\DiagnosticPage;
use Kadupul\Platform\Application\ReadModel\TechnicalSupportExtensions;
use Kadupul\Platform\Application\ReadModel\UtilityMenuEntry;
use Kadupul\Platform\Application\ReadModel\UtilityMenuSection;
use Kadupul\Platform\Application\ReadModel\UtilityPage;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Legacy\ConsoleUpgradeRequired;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

const POLICY = ['Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce-legacy'"];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->workerDenied = false;
    $this->failed = false;
    $this->upgrade = false;
    $this->oversized = false;
    $this->document = null;
    $this->pluginMarkup = '';
    $this->calls = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $this->technical = new TechnicalSupportExtensions();
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(RrdCheckAccess::class);
    $access->method('authorize')->willReturnCallback(function (): Actor {
        $this->calls[] = ['authorize'];
        return $this->denied ? throw new RrdCheckAccessDenied(false) : $this->actor;
    });
    $container->set(RrdCheckAccess::class, $access);
    $extensions = $this->createMock(UtilityExtensions::class);
    $extensions->method('page')->willReturnCallback(function (int $actorId, string $action): UtilityPage {
        $this->calls[] = ['page', $actorId, $action];
        maybeFail();
        return $this->document !== null ? new UtilityPage($this->document, policies: POLICY) : menu($this->pluginMarkup);
    });
    $extensions->method('technicalSupport')->willReturnCallback(function (int $actorId, string $tab): TechnicalSupportExtensions {
        $this->calls[] = ['tech', $actorId, $tab];
        maybeFail();
        return $this->technical;
    });
    $extensions->method('deviceSuggestions')->willReturnCallback(function (int $actorId, string $term, bool $any): array {
        $this->calls[] = ['hosts', $actorId, $term, $any];
        maybeFail();
        return [['label' => 'Router &lt;b&gt;', 'value' => 'Router &lt;b&gt;', 'id' => 2]];
    });
    // The ports are inlined into their use cases, so the real use cases are rebuilt around them.
    $container->set(ViewUtilities::class, new ViewUtilities($access, $extensions));
    $maintenance = $this->createMock(UtilityMaintenance::class);
    $maintenance->method('run')->willReturnCallback(function (int $actorId, UtilityOperation $operation): void {
        $this->calls[] = ['run', $actorId, $operation];
        maybeFail();
    });
    $container->set(RunUtilityMaintenance::class, new RunUtilityMaintenance($access, $maintenance));
    $reader = $this->createMock(SystemDiagnostics::class);
    $reader->method('read')->willReturn(new DiagnosticPage(['Name', 'Value'], [['Kadupul', '1.0']], false));
    $container->set(SystemDiagnostics::class, $reader);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitoring/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('menu renders escaped entries and one token form per maintenance action', function (): void {
    $response = get('/utilities');
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    // The menu alone keeps the strict Symfony policy.
    expect((string) $response->headers->get('Content-Security-Policy'))->not->toContain('nonce-legacy');
    $xpath = xpath($response);
    expect(trim($xpath->query('//main[@id="system-utilities"]/h1')->item(0)->textContent))->toBe('Kadupul System Utilities')
        ->and(array_map(static fn(\DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query('//main//tr[@class="tableHeader"]/th'))))->toBe(['Technical Information', 'Cache Administration']);
    $forms = $xpath->query('//main//form[@method="post"]');
    expect($forms->length)->toBe(2)
        ->and($forms->item(0)->getAttribute('action'))->toBe('/monitoring/plugins/demo/tool.php')
        ->and($xpath->query('.//input[@name="_csrf_token"]', $forms->item(0))->item(0)->getAttribute('value'))->toBe('legacy-token')
        ->and($xpath->query('.//input[@name="utility_maintenance[_token]"]', $forms->item(0))->length)->toBe(0)
        ->and($forms->item(1)->getAttribute('action'))->toBe('/utilities/maintenance/poller-cache')
        ->and($xpath->query('.//input[@name="utility_maintenance[_token]"]', $forms->item(1))->length)->toBe(1)
        ->and($xpath->query('.//input[@name="_csrf_token"]', $forms->item(1))->length)->toBe(0);
    // Without plugin markup there are no plugin forms for include/csrf.js to complete.
    expect($xpath->query('//meta[@name="csrf-token"] | //script[contains(@src, "include/csrf.js")]')->length)->toBe(0)
        ->and($xpath->query('//main//a[@class="hyperLink"]')->item(0)->getAttribute('href'))->toBe('/monitoring/app.php/utilities/system/summary');
    // An external POST entry never receives a token; it is shown as text.
    expect($xpath->query('//main//form[contains(@action, "example.test")] | //main//a[contains(@href, "example.test")]')->length)->toBe(0);
    $html = (string) $response->getContent();
    expect($html)->toContain('&lt;img src=x&gt;')
        ->not->toContain('<img src=x>')
        ->toContain('<output class="textInfo">Data Source Statistics Purged.</output>')
        ->not->toContain('<base ');
    // The controller and the use case each check realm 15.
    expect($this->calls)->toBe([['authorize'], ['authorize'], ['page', 42, '']])
        ->and(get('/utilities', 'HEAD')->getContent())->toBe('')
        ->and(get('/utilities', 'POST')->getStatusCode())->toBe(405);
});

test('plugin markup keeps the legacy policy and base', function (): void {
    $this->pluginMarkup = '<p id="plugin-before">demo</p>';
    $response = get('/utilities');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Content-Security-Policy'))->toContain('nonce-legacy');
    $html = (string) $response->getContent();
    expect($html)->toContain('<p id="plugin-before">demo</p>')
        ->toContain('<tr id="plugin-after">')
        ->toContain('<base href="/monitoring/">');
    // As the legacy head did, the page token and include/csrf.js reach the plugin's forms, the script under the legacy nonce.
    $xpath = xpath($response);
    expect($xpath->query('//head/meta[@name="csrf-token"]')->item(0)?->getAttribute('content'))->toBe('legacy-token');
    // A built checkout serves the compiled copy, include/csrf-<hash>.js.
    $script = $xpath->query('//head/script[contains(@src, "include/csrf")]');
    expect($script->length)->toBe(1)
        ->and($script->item(0)->getAttribute('nonce'))->toBe('legacy');
});

test('authorization precedes every read and write', function (): void {
    $this->actor = null;
    foreach (['/utilities', '/utilities/legacy', '/utilities/legacy?action=ajax_hosts', '/utilities/legacy?action=demo_tool'] as $path) {
        expect(get($path)->getStatusCode())->toBe(401, $path);
    }
    expect(post('poller-cache', ['_token' => 'csrf-token'])->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    foreach (['/utilities', '/utilities/legacy?action=view_tech&tab[]=x', '/utilities/legacy?action=ajax_hosts', '/utilities/legacy?action=demo_tool', '/utilities/legacy?action=clear_poller_cache', '/utilities/system/summary'] as $path) {
        expect(get($path)->getStatusCode())->toBe(403, $path);
    }
    expect(post('poller-cache', ['_token' => 'csrf-token'])->getStatusCode())->toBe(403)
        ->and($this->kernel->handle(Request::create('/utilities/legacy', 'POST', ['action' => 'clear_poller_cache']))->getStatusCode())->toBe(403)
        ->and(array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] !== 'authorize')))->toBe([]);
});

test('worker realm denial and failure have distinct outcomes without detail', function (): void {
    $this->workerDenied = true;
    expect(get('/utilities')->getStatusCode())->toBe(403)
        ->and(post('user-log', ['_token' => 'csrf-token'])->getStatusCode())->toBe(403);
    $this->workerDenied = false;
    $this->failed = true;
    $page = get('/utilities');
    expect($page->getStatusCode())->toBe(502)
        ->and((string) $page->getContent())->not->toContain('Private');
    $run = post('user-log', ['_token' => 'csrf-token']);
    expect($run->getStatusCode())->toBe(502)
        ->and((string) $run->getContent())->toContain('The maintenance outcome is uncertain.')
        ->and((string) $run->getContent())->not->toContain('Private')
        ->and(get('/utilities/legacy?action=ajax_hosts')->getStatusCode())->toBe(502);
});

test('a plugin query too large for the worker is a client error', function (): void {
    $this->oversized = true;
    $response = get('/utilities/legacy?action=parity');
    expect($response->getStatusCode())->toBe(400)
        ->and((string) $response->getContent())->not->toContain('too large');
});

test('a pending upgrade opens the installer from every entry', function (): void {
    $this->upgrade = true;
    foreach ([get('/utilities'), get('/utilities/legacy?action=parity'), get('/utilities/legacy?action=ajax_hosts'), get('/utilities/system/summary'), post('user-log', ['_token' => 'csrf-token'])] as $response) {
        expect($response->getStatusCode())->toBe(302)
            ->and($response->headers->get('Location'))->toBe('/monitoring/install/');
    }
});

dataset('operations', function (): iterable {
    yield 'poller-cache' => [UtilityOperation::PollerCache, '/utilities/system/poller-cache'];
    yield 'resource-cache' => [UtilityOperation::ResourceCache, '/utilities'];
    yield 'data-source-statistics' => [UtilityOperation::DataSourceStatistics, '/utilities'];
    yield 'snmp-agent-cache' => [UtilityOperation::SnmpAgentCache, '/utilities/snmp-objects'];
    yield 'user-log' => [UtilityOperation::UserLog, '/utilities/login-history'];
    yield 'snmp-notifications' => [UtilityOperation::SnmpNotifications, '/utilities/snmp-notifications'];
});

test('maintenance runs only for a tokened post', function (UtilityOperation $operation, string $location): void {
    expect(post($operation->value, [])->getStatusCode())->toBe(422)
        ->and($this->kernel->handle(Request::create('/utilities/maintenance/' . $operation->value, 'POST', server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode())->toBe(422)
        ->and(post($operation->value, ['_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and(post($operation->value, ['_token' => 'csrf-token', 'extra' => '1'])->getStatusCode())->toBe(422)
        ->and(get('/utilities/maintenance/' . $operation->value)->getStatusCode())->toBe(405)
        ->and(runs($this->calls))->toBe([]);

    $response = post($operation->value, ['_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe($location)
        ->and(runs($this->calls))->toBe([['run', 42, $operation]]);
})->with('operations');

test('unknown operations are not routed', function (): void {
    foreach (['purge', 'POLLER-CACHE', 'poller-cache/x', 'poller_cache'] as $operation) {
        expect(post($operation, ['_token' => 'csrf-token'])->getStatusCode())->toBe(404, $operation);
    }
    expect(runs($this->calls))->toBe([]);
});

dataset('legacy links', function (): iterable {
    yield 'menu' => ['', null];
    yield 'tech default' => ['action=view_tech', '/utilities/system/summary'];
    yield 'tech php' => ['action=view_tech&tab=phpinfo', '/utilities/system/php'];
    yield 'tech settings' => ['action=view_tech&tab=dbsettings', '/utilities/system/database-settings'];
    yield 'tech status' => ['action=view_tech&tab=dbstatus', '/utilities/system/database-status'];
    yield 'tech unknown' => ['action=view_tech&tab=plugin_tab', '/utilities/system/summary'];
    yield 'boost' => ['action=view_boost_status', '/utilities/system/boost'];
    yield 'poller cache' => ['action=view_poller_cache&host_id=0&template_id=-1&poller_action=0&status=-1&filter=router&rows=20&page=2&sort_column=time', '/utilities/system/poller-cache?filter=router&page=2&rows=25&host_id=0&template_id=-1&poller_action=0&status=-1'];
    yield 'poller cache cleared' => ['action=view_poller_cache&clear=1&filter=x', '/utilities/system/poller-cache'];
    yield 'poller cache default rows' => ['action=view_poller_cache&rows=-1', '/utilities/system/poller-cache'];
    yield 'poller cache large rows' => ['action=view_poller_cache&rows=5000', '/utilities/system/poller-cache?filter=&page=1&rows=100&host_id=-1&template_id=-1&poller_action=-1&status=-1'];
    yield 'query cache' => ['action=view_snmp_cache&snmp_query_id=3&with_index=1', '/utilities/system/data-query-cache?filter=&page=1&rows=25&host_id=-1&snmp_query_id=3&with_index=1'];
    yield 'user log' => ['action=view_user_log&username=admin', '/utilities/login-history'];
    yield 'agent cache' => ['action=view_snmpagent_cache', '/utilities/snmp-objects'];
    yield 'notifications' => ['action=view_snmpagent_events', '/utilities/snmp-notifications'];
    yield 'notifications purge' => ['action=view_snmpagent_events&purge=1', '/utilities'];
    yield 'log view' => ['action=view_logfile&filename=../../etc/cacti_2024.log&tail_lines=100&other=1', '/monitoring/clog.php?filename=cacti_2024.log&tail_lines=100'];
    yield 'log clear' => ['action=clear_logfile&filename=cacti_2024.log', '/monitoring/clog.php?purge=true'];
    yield 'log purge' => ['action=purge_logfile&filename=cacti_2024.log&page=3', '/monitoring/clog.php?purge=true&filename=cacti_2024.log'];
    foreach (UtilityOperation::cases() as $operation) {
        if ($operation !== UtilityOperation::SnmpNotifications) {
            yield $operation->legacyAction() => ['action=' . $operation->legacyAction(), '/utilities'];
        }
    }
});

test('legacy links navigate and never mutate', function (string $query, ?string $location): void {
    $response = get('/utilities/legacy' . ($query === '' ? '' : '?' . $query));
    if ($location === null) {
        expect($response->getStatusCode())->toBe(200);
        // The entry and the use case each authorize before the worker runs.
        expect($this->calls)->toBe([['authorize'], ['authorize'], ['page', 42, '']]);
        return;
    }
    expect($response->getStatusCode())->toBe(302, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe($location)
        ->and($this->calls)->toBe([['authorize']]);
})->with('legacy links');

test('legacy posts are never replayed', function (): void {
    foreach (['clear_poller_cache', 'rebuild_resource_cache', 'purge_data_source_statistics', 'clear_user_log', 'view_snmpagent_events', 'demo_tool', ''] as $action) {
        expect($this->kernel->handle(Request::create('/utilities/legacy', 'POST', ['action' => $action, 'purge' => '1']))->getStatusCode())->toBe(409, $action);
    }
    expect(runs($this->calls))->toBe([])
        ->and(array_column($this->calls, 0))->not->toContain('page');
});

test('device suggestions keep their json shape', function (): void {
    $response = get('/utilities/legacy?action=ajax_hosts&term=Rou');
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string) $response->getContent(), true))->toBe([['label' => 'Router &lt;b&gt;', 'value' => 'Router &lt;b&gt;', 'id' => 2]])
        ->and(get('/utilities/legacy?action=ajax_hosts_noany')->getStatusCode())->toBe(200)
        ->and(array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'hosts')))->toBe([['hosts', 42, 'Rou', true], ['hosts', 42, '', false]]);
    foreach (['term[]=x', 'term=%00', 'term=' . str_repeat('x', 256)] as $bad) {
        expect(get('/utilities/legacy?action=ajax_hosts&' . $bad)->getStatusCode())->toBe(400, $bad);
    }
    expect(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'hosts'))->toHaveCount(2);
});

test('plugin actions render their document under the legacy policy', function (): void {
    $this->document = '<html><body><a href="plugins/demo/x.php">demo</a></body></html>';
    $response = get('/utilities/legacy?action=demo_tool');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe($this->document)
        ->and($response->headers->get('Content-Security-Policy'))->toBe(POLICY['Content-Security-Policy'])
        ->and($this->calls)->toContain(['page', 42, 'demo_tool']);
    $this->document = '';
    expect(get('/utilities/legacy?action=demo_tool')->getContent())->toBe('')
        ->and(get('/utilities/legacy?action=' . rawurlencode("x\n"))->getStatusCode())->toBe(400)
        ->and(get('/utilities/legacy?action[]=x')->getStatusCode())->toBe(400)
        ->and(get('/utilities/legacy?action=view_poller_cache&rows=abc')->getStatusCode())->toBe(400)
        ->and(get('/utilities/legacy?action=view_poller_cache&host_id=-5')->getStatusCode())->toBe(400);
});

test('technical support keeps plugin tabs and version rows', function (): void {
    expect(get('/utilities/system/boost')->getStatusCode())->toBe(200)
        ->and(array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'tech')))->toBe([]);
    $plain = get('/utilities/system/summary');
    expect((string) $plain->headers->get('Content-Security-Policy'))->not->toContain('nonce-legacy');
    $this->technical = new TechnicalSupportExtensions('<li id="plugin-tab"><a href="plugins/demo/tab.php">Demo</a></li>', '<tr id="plugin-version"><td>Demo</td><td>2.0</td></tr>', POLICY);
    $response = get('/utilities/system/summary');
    expect($response->getStatusCode())->toBe(200);
    $xpath = xpath($response);
    expect($xpath->query('//main/nav[1]//li[@id="plugin-tab"]')->length)->toBe(1);
    // Plugin rows precede the version row, as on the legacy summary.
    expect($xpath->query('//main//tbody/tr[1][@id="plugin-version"][following-sibling::tr]')->length)->toBe(1)
        ->and($xpath->query('//head/base[@href="/monitoring/"]')->length)->toBe(1)
        ->and($xpath->query('//main/p/a')->item(0)->getAttribute('href'))->toBe('/utilities')
        ->and($response->headers->get('Content-Security-Policy'))->toBe(POLICY['Content-Security-Policy'])
        ->and(array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'tech'))[1])->toBe(['tech', 42, 'summary']);
    $this->failed = true;
    expect(get('/utilities/system/php')->getStatusCode())->toBe(502);
});

test('french locale is selected through the real preference subscriber', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->exec("INSERT INTO settings VALUES ('i18n_language_support','1'), ('i18n_auto_detection','0'), ('i18n_default_language','en')");
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-BE');
    $container->set(LocalePreference::class, $preference);
    $request = static fn(string $path, string $method = 'GET', array $fields = []): Request => Request::create($path, $method, $fields, cookies: ['Cacti' => 'test'], server: ['HTTP_ORIGIN' => 'http://localhost']);
    expect((string) $this->kernel->handle($request('/utilities'))->getContent())->toContain('<html lang="fr">');
    $expired = $this->kernel->handle($request('/utilities/maintenance/user-log', 'POST'));
    expect($expired->getStatusCode())->toBe(422)
        ->and((string) $expired->getContent())->not->toContain('This System Utilities form has expired');
    $this->failed = true;
    $uncertain = $this->kernel->handle($request('/utilities/maintenance/user-log', 'POST', ['utility_maintenance' => ['_token' => 'csrf-token']]));
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->not->toContain('The maintenance outcome is uncertain');
});

test('links retain the installation and front controller base path', function (): void {
    $server = ['SCRIPT_NAME' => '/monitoring/app.php', 'SCRIPT_FILENAME' => '/srv/monitoring/app.php', 'PHP_SELF' => '/monitoring/app.php/utilities'];
    $response = $this->kernel->handle(Request::create('https://localhost/monitoring/app.php/utilities', server: $server));
    expect(xpath($response)->query('//main//form')->item(1)->getAttribute('action'))->toBe('/monitoring/app.php/utilities/maintenance/poller-cache');
    $redirect = $this->kernel->handle(Request::create('https://localhost/monitoring/app.php/utilities/legacy?action=view_user_log', server: ['PHP_SELF' => '/monitoring/app.php/utilities/legacy'] + $server));
    expect($redirect->headers->get('Location'))->toBe('/monitoring/app.php/utilities/login-history');
});

test('online collectors serve the utilities routes but never fall back offline', function (): void {
    $directory = sys_get_temp_dir() . '/utilities-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    $source = "<?php\n\$poller_id = 2;\n\$database_hostname = 'collector-db';\n\$database_username = 'local';\n\$database_default = 'local';\n\$rdatabase_hostname = 'primary-db';\n\$rdatabase_username = 'primary';\n\$rdatabase_default = 'primary';\n\$rdatabase_password = '';\n\$conn_mode = 'offline';\n";
    file_put_contents($directory . '/include/config.php', $source);
    try {
        // A listed route reaches the online-primary requirement; an unlisted one is refused before it.
        foreach (['platform_utilities' => 'Online primary configuration is required for collector administration.', 'platform_utilities_legacy' => 'Online primary configuration is required for collector administration.', 'platform_utility_maintenance' => 'Online primary configuration is required for collector administration.', 'platform_rrd_checks' => 'The Symfony application requires the primary MySQL installation outside supported online collector administration routes.'] as $route => $message) {
            $request = Request::create('/utilities');
            $request->attributes->set('_route', $route);
            $requests = new \Symfony\Component\HttpFoundation\RequestStack();
            $requests->push($request);
            expect(fn() => (new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error) use (&$message, &$route): void {
                expect($error->getMessage())->toBe($message, $route);
            }, message: 'Offline collector must not fall back to its local database.');
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

function maybeFail(): void
{
    if (test()->workerDenied) {
        throw new RrdCheckAccessDenied(false);
    }
    if (test()->oversized) {
        throw new BadRequestHttpException('Console request is too large.');
    }
    if (test()->upgrade) {
        throw new ConsoleUpgradeRequired('/monitoring/install/');
    }
    if (test()->failed) {
        throw new \RuntimeException('Private worker failure');
    }
}

/** @param list<array<int, mixed>> $calls */
function runs(array $calls): array
{
    return array_values(array_filter($calls, static fn(array $call): bool => $call[0] === 'run'));
}

function menu(string $plugin): UtilityPage
{
    return new UtilityPage(
        null,
        'Kadupul System Utilities',
        [
            new UtilityMenuSection('Technical Information', [
                new UtilityMenuEntry('Technical Support', 'Kadupul technical support page.', '/monitoring/app.php/utilities/system/summary', false),
                new UtilityMenuEntry('<img src=x>', 'Plugin <b>description</b>', '/monitoring/plugins/demo/tool.php', true),
            ]),
            new UtilityMenuSection('Cache Administration', [
                new UtilityMenuEntry('Rebuild Poller Cache', 'Rebuild.', '/monitoring/app.php/utilities/maintenance/poller-cache', true, UtilityOperation::PollerCache, 'Can take a while.', 'textWarning'),
                new UtilityMenuEntry('Remote', 'External.', 'https://example.test/run', true, local: false),
            ]),
        ],
        [['text' => 'Data Source Statistics Purged.', 'error' => false]],
        $plugin,
        $plugin === '' ? '' : '<tr id="plugin-after"><td>demo</td></tr>',
        '_csrf_token',
        'legacy-token',
        POLICY,
        'legacy',
    );
}

function xpath(Response $response): \DOMXPath
{
    $document = new \DOMDocument();
    @$document->loadHTML((string) $response->getContent());

    return new \DOMXPath($document);
}

function get(string $path, string $method = 'GET'): Response
{
    return test()->kernel->handle(Request::create($path, $method));
}

function post(string $operation, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create('/utilities/maintenance/' . $operation, 'POST', $fields === [] ? [] : ['utility_maintenance' => $fields], server: ['HTTP_ORIGIN' => $origin]));
}
