<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class UtilitiesRoutesTest extends TestCase
{
    private const array POLICY = ['Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce-legacy'"];

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $workerDenied = false;
    private bool $failed = false;
    private bool $upgrade = false;
    private bool $oversized = false;
    private ?string $document = null;
    private string $pluginMarkup = '';
    private TechnicalSupportExtensions $technical;
    /** @var list<array{string, mixed...}> */
    private array $calls = [];

    protected function setUp(): void
    {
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
            $this->maybeFail();
            return $this->document !== null ? new UtilityPage($this->document, policies: self::POLICY) : self::menu($this->pluginMarkup);
        });
        $extensions->method('technicalSupport')->willReturnCallback(function (int $actorId, string $tab): TechnicalSupportExtensions {
            $this->calls[] = ['tech', $actorId, $tab];
            $this->maybeFail();
            return $this->technical;
        });
        $extensions->method('deviceSuggestions')->willReturnCallback(function (int $actorId, string $term, bool $any): array {
            $this->calls[] = ['hosts', $actorId, $term, $any];
            $this->maybeFail();
            return [['label' => 'Router &lt;b&gt;', 'value' => 'Router &lt;b&gt;', 'id' => 2]];
        });
        // The ports are inlined into their use cases, so the real use cases are rebuilt around them.
        $container->set(ViewUtilities::class, new ViewUtilities($access, $extensions));
        $maintenance = $this->createMock(UtilityMaintenance::class);
        $maintenance->method('run')->willReturnCallback(function (int $actorId, UtilityOperation $operation): void {
            $this->calls[] = ['run', $actorId, $operation];
            $this->maybeFail();
        });
        $container->set(RunUtilityMaintenance::class, new RunUtilityMaintenance($access, $maintenance));
        $reader = $this->createMock(SystemDiagnostics::class);
        $reader->method('read')->willReturn(new DiagnosticPage(['Name', 'Value'], [['Kadupul', '1.0']], false));
        $container->set(SystemDiagnostics::class, $reader);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitoring/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testMenuRendersEscapedEntriesAndOneTokenFormPerMaintenanceAction(): void
    {
        $response = $this->get('/utilities');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        // The menu alone keeps the strict Symfony policy.
        self::assertStringNotContainsString('nonce-legacy', (string) $response->headers->get('Content-Security-Policy'));
        $xpath = self::xpath($response);
        self::assertSame('Kadupul System Utilities', trim($xpath->query('//main[@id="system-utilities"]/h1')->item(0)->textContent));
        self::assertSame(['Technical Information', 'Cache Administration'], array_map(static fn(\DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query('//main//tr[@class="tableHeader"]/th'))));
        $forms = $xpath->query('//main//form[@method="post"]');
        self::assertSame(2, $forms->length);
        self::assertSame('/monitoring/plugins/demo/tool.php', $forms->item(0)->getAttribute('action'));
        self::assertSame('legacy-token', $xpath->query('.//input[@name="_csrf_token"]', $forms->item(0))->item(0)->getAttribute('value'));
        self::assertSame(0, $xpath->query('.//input[@name="utility_maintenance[_token]"]', $forms->item(0))->length);
        self::assertSame('/utilities/maintenance/poller-cache', $forms->item(1)->getAttribute('action'));
        self::assertSame(1, $xpath->query('.//input[@name="utility_maintenance[_token]"]', $forms->item(1))->length);
        self::assertSame(0, $xpath->query('.//input[@name="_csrf_token"]', $forms->item(1))->length);
        // Without plugin markup there are no plugin forms for include/csrf.js to complete.
        self::assertSame(0, $xpath->query('//meta[@name="csrf-token"] | //script[contains(@src, "include/csrf.js")]')->length);
        self::assertSame('/monitoring/app.php/utilities/system/summary', $xpath->query('//main//a[@class="hyperLink"]')->item(0)->getAttribute('href'));
        // An external POST entry never receives a token; it is shown as text.
        self::assertSame(0, $xpath->query('//main//form[contains(@action, "example.test")] | //main//a[contains(@href, "example.test")]')->length);
        $html = (string) $response->getContent();
        self::assertStringContainsString('&lt;img src=x&gt;', $html);
        self::assertStringNotContainsString('<img src=x>', $html);
        self::assertStringContainsString('<output class="textInfo">Data Source Statistics Purged.</output>', $html);
        self::assertStringNotContainsString('<base ', $html);
        // The controller and the use case each check realm 15.
        self::assertSame([['authorize'], ['authorize'], ['page', 42, '']], $this->calls);
        self::assertSame('', $this->get('/utilities', 'HEAD')->getContent());
        self::assertSame(405, $this->get('/utilities', 'POST')->getStatusCode());
    }

    public function testPluginMarkupKeepsTheLegacyPolicyAndBase(): void
    {
        $this->pluginMarkup = '<p id="plugin-before">demo</p>';
        $response = $this->get('/utilities');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('nonce-legacy', (string) $response->headers->get('Content-Security-Policy'));
        $html = (string) $response->getContent();
        self::assertStringContainsString('<p id="plugin-before">demo</p>', $html);
        self::assertStringContainsString('<tr id="plugin-after">', $html);
        self::assertStringContainsString('<base href="/monitoring/">', $html);
        // As the legacy head did, the page token and include/csrf.js reach the plugin's forms, the script under the legacy nonce.
        $xpath = self::xpath($response);
        self::assertSame('legacy-token', $xpath->query('//head/meta[@name="csrf-token"]')->item(0)?->getAttribute('content'));
        // A built checkout serves the compiled copy, include/csrf-<hash>.js.
        $script = $xpath->query('//head/script[contains(@src, "include/csrf") and substring(@src, string-length(@src) - 2) = ".js"]');
        self::assertSame(1, $script->length);
        self::assertSame('legacy', $script->item(0)->getAttribute('nonce'));
    }

    public function testAuthorizationPrecedesEveryReadAndWrite(): void
    {
        $this->actor = null;
        foreach (['/utilities', '/utilities/legacy', '/utilities/legacy?action=ajax_hosts', '/utilities/legacy?action=demo_tool'] as $path) {
            self::assertSame(401, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame(401, $this->post('poller-cache', ['_token' => 'csrf-token'])->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        $this->denied = true;
        foreach (['/utilities', '/utilities/legacy?action=view_tech&tab[]=x', '/utilities/legacy?action=ajax_hosts', '/utilities/legacy?action=demo_tool', '/utilities/legacy?action=clear_poller_cache', '/utilities/system/summary'] as $path) {
            self::assertSame(403, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame(403, $this->post('poller-cache', ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame(403, $this->kernel->handle(Request::create('/utilities/legacy', 'POST', ['action' => 'clear_poller_cache']))->getStatusCode());
        self::assertSame([], array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] !== 'authorize')));
    }

    public function testWorkerRealmDenialAndFailureHaveDistinctOutcomesWithoutDetail(): void
    {
        $this->workerDenied = true;
        self::assertSame(403, $this->get('/utilities')->getStatusCode());
        self::assertSame(403, $this->post('user-log', ['_token' => 'csrf-token'])->getStatusCode());
        $this->workerDenied = false;
        $this->failed = true;
        $page = $this->get('/utilities');
        self::assertSame(502, $page->getStatusCode());
        self::assertStringNotContainsString('Private', (string) $page->getContent());
        $run = $this->post('user-log', ['_token' => 'csrf-token']);
        self::assertSame(502, $run->getStatusCode());
        self::assertStringContainsString('The maintenance outcome is uncertain.', (string) $run->getContent());
        self::assertStringNotContainsString('Private', (string) $run->getContent());
        self::assertSame(502, $this->get('/utilities/legacy?action=ajax_hosts')->getStatusCode());
    }

    public function testAPluginQueryTooLargeForTheWorkerIsAClientError(): void
    {
        $this->oversized = true;
        $response = $this->get('/utilities/legacy?action=parity');
        self::assertSame(400, $response->getStatusCode());
        self::assertStringNotContainsString('too large', (string) $response->getContent());
    }

    public function testAPendingUpgradeOpensTheInstallerFromEveryEntry(): void
    {
        $this->upgrade = true;
        foreach ([$this->get('/utilities'), $this->get('/utilities/legacy?action=parity'), $this->get('/utilities/legacy?action=ajax_hosts'), $this->get('/utilities/system/summary'), $this->post('user-log', ['_token' => 'csrf-token'])] as $response) {
            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/monitoring/install/', $response->headers->get('Location'));
        }
    }

    public static function operations(): iterable
    {
        yield 'poller-cache' => [UtilityOperation::PollerCache, '/utilities/system/poller-cache'];
        yield 'resource-cache' => [UtilityOperation::ResourceCache, '/utilities'];
        yield 'data-source-statistics' => [UtilityOperation::DataSourceStatistics, '/utilities'];
        yield 'snmp-agent-cache' => [UtilityOperation::SnmpAgentCache, '/utilities/snmp-objects'];
        yield 'user-log' => [UtilityOperation::UserLog, '/utilities/login-history'];
        yield 'snmp-notifications' => [UtilityOperation::SnmpNotifications, '/utilities/snmp-notifications'];
    }

    #[DataProvider('operations')]
    public function testMaintenanceRunsOnlyForATokenedPost(UtilityOperation $operation, string $location): void
    {
        self::assertSame(422, $this->post($operation->value, [])->getStatusCode());
        self::assertSame(422, $this->kernel->handle(Request::create('/utilities/maintenance/' . $operation->value, 'POST', server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode());
        self::assertSame(422, $this->post($operation->value, ['_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame(422, $this->post($operation->value, ['_token' => 'csrf-token', 'extra' => '1'])->getStatusCode());
        self::assertSame(405, $this->get('/utilities/maintenance/' . $operation->value)->getStatusCode());
        self::assertSame([], self::runs($this->calls));

        $response = $this->post($operation->value, ['_token' => 'csrf-token']);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($location, $response->headers->get('Location'));
        self::assertSame([['run', 42, $operation]], self::runs($this->calls));
    }

    public function testUnknownOperationsAreNotRouted(): void
    {
        foreach (['purge', 'POLLER-CACHE', 'poller-cache/x', 'poller_cache'] as $operation) {
            self::assertSame(404, $this->post($operation, ['_token' => 'csrf-token'])->getStatusCode(), $operation);
        }
        self::assertSame([], self::runs($this->calls));
    }

    public static function legacyLinks(): iterable
    {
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
    }

    #[DataProvider('legacyLinks')]
    public function testLegacyLinksNavigateAndNeverMutate(string $query, ?string $location): void
    {
        $response = $this->get('/utilities/legacy' . ($query === '' ? '' : '?' . $query));
        if ($location === null) {
            self::assertSame(200, $response->getStatusCode());
            // The entry and the use case each authorize before the worker runs.
            self::assertSame([['authorize'], ['authorize'], ['page', 42, '']], $this->calls);
            return;
        }
        self::assertSame(302, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($location, $response->headers->get('Location'));
        self::assertSame([['authorize']], $this->calls);
    }

    public function testLegacyPostsAreNeverReplayed(): void
    {
        foreach (['clear_poller_cache', 'rebuild_resource_cache', 'purge_data_source_statistics', 'clear_user_log', 'view_snmpagent_events', 'demo_tool', ''] as $action) {
            self::assertSame(409, $this->kernel->handle(Request::create('/utilities/legacy', 'POST', ['action' => $action, 'purge' => '1']))->getStatusCode(), $action);
        }
        self::assertSame([], self::runs($this->calls));
        self::assertNotContains('page', array_column($this->calls, 0));
    }

    public function testDeviceSuggestionsKeepTheirJsonShape(): void
    {
        $response = $this->get('/utilities/legacy?action=ajax_hosts&term=Rou');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['label' => 'Router &lt;b&gt;', 'value' => 'Router &lt;b&gt;', 'id' => 2]], json_decode((string) $response->getContent(), true));
        self::assertSame(200, $this->get('/utilities/legacy?action=ajax_hosts_noany')->getStatusCode());
        self::assertSame([['hosts', 42, 'Rou', true], ['hosts', 42, '', false]], array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'hosts')));
        foreach (['term[]=x', 'term=%00', 'term=' . str_repeat('x', 256)] as $bad) {
            self::assertSame(400, $this->get('/utilities/legacy?action=ajax_hosts&' . $bad)->getStatusCode(), $bad);
        }
        self::assertCount(2, array_filter($this->calls, static fn(array $call): bool => $call[0] === 'hosts'));
    }

    public function testPluginActionsRenderTheirDocumentUnderTheLegacyPolicy(): void
    {
        $this->document = '<html><body><a href="plugins/demo/x.php">demo</a></body></html>';
        $response = $this->get('/utilities/legacy?action=demo_tool');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->document, $response->getContent());
        self::assertSame(self::POLICY['Content-Security-Policy'], $response->headers->get('Content-Security-Policy'));
        self::assertContains(['page', 42, 'demo_tool'], $this->calls);
        $this->document = '';
        self::assertSame('', $this->get('/utilities/legacy?action=demo_tool')->getContent());
        self::assertSame(400, $this->get('/utilities/legacy?action=' . rawurlencode("x\n"))->getStatusCode());
        self::assertSame(400, $this->get('/utilities/legacy?action[]=x')->getStatusCode());
        self::assertSame(400, $this->get('/utilities/legacy?action=view_poller_cache&rows=abc')->getStatusCode());
        self::assertSame(400, $this->get('/utilities/legacy?action=view_poller_cache&host_id=-5')->getStatusCode());
    }

    public function testTechnicalSupportKeepsPluginTabsAndVersionRows(): void
    {
        self::assertSame(200, $this->get('/utilities/system/boost')->getStatusCode());
        self::assertSame([], array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'tech')));
        $plain = $this->get('/utilities/system/summary');
        self::assertStringNotContainsString('nonce-legacy', (string) $plain->headers->get('Content-Security-Policy'));
        $this->technical = new TechnicalSupportExtensions('<li id="plugin-tab"><a href="plugins/demo/tab.php">Demo</a></li>', '<tr id="plugin-version"><td>Demo</td><td>2.0</td></tr>', self::POLICY);
        $response = $this->get('/utilities/system/summary');
        self::assertSame(200, $response->getStatusCode());
        $xpath = self::xpath($response);
        self::assertSame(1, $xpath->query('//main/nav[1]//li[@id="plugin-tab"]')->length);
        // Plugin rows precede the version row, as on the legacy summary.
        self::assertSame(1, $xpath->query('//main//tbody/tr[1][@id="plugin-version"][following-sibling::tr]')->length);
        self::assertSame(1, $xpath->query('//head/base[@href="/monitoring/"]')->length);
        self::assertSame('/utilities', $xpath->query('//main/p/a')->item(0)->getAttribute('href'));
        self::assertSame(self::POLICY['Content-Security-Policy'], $response->headers->get('Content-Security-Policy'));
        self::assertSame(['tech', 42, 'summary'], array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'tech'))[1]);
        $this->failed = true;
        self::assertSame(502, $this->get('/utilities/system/php')->getStatusCode());
    }

    public function testFrenchLocaleIsSelectedThroughTheRealPreferenceSubscriber(): void
    {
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
        self::assertStringContainsString('<html lang="fr">', (string) $this->kernel->handle($request('/utilities'))->getContent());
        $expired = $this->kernel->handle($request('/utilities/maintenance/user-log', 'POST'));
        self::assertSame(422, $expired->getStatusCode());
        self::assertStringNotContainsString('This System Utilities form has expired', (string) $expired->getContent());
        $this->failed = true;
        $uncertain = $this->kernel->handle($request('/utilities/maintenance/user-log', 'POST', ['utility_maintenance' => ['_token' => 'csrf-token']]));
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertStringNotContainsString('The maintenance outcome is uncertain', (string) $uncertain->getContent());
    }

    public function testLinksRetainTheInstallationAndFrontControllerBasePath(): void
    {
        $server = ['SCRIPT_NAME' => '/monitoring/app.php', 'SCRIPT_FILENAME' => '/srv/monitoring/app.php', 'PHP_SELF' => '/monitoring/app.php/utilities'];
        $response = $this->kernel->handle(Request::create('https://localhost/monitoring/app.php/utilities', server: $server));
        self::assertSame('/monitoring/app.php/utilities/maintenance/poller-cache', self::xpath($response)->query('//main//form')->item(1)->getAttribute('action'));
        $redirect = $this->kernel->handle(Request::create('https://localhost/monitoring/app.php/utilities/legacy?action=view_user_log', server: ['PHP_SELF' => '/monitoring/app.php/utilities/legacy'] + $server));
        self::assertSame('/monitoring/app.php/utilities/login-history', $redirect->headers->get('Location'));
    }

    public function testOnlineCollectorsServeTheUtilitiesRoutesButNeverFallBackOffline(): void
    {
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
                try {
                    (new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration($directory, $requests))->values();
                    self::fail('Offline collector must not fall back to its local database.');
                } catch (\RuntimeException $error) {
                    self::assertSame($message, $error->getMessage(), $route);
                }
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    private function maybeFail(): void
    {
        if ($this->workerDenied) {
            throw new RrdCheckAccessDenied(false);
        }
        if ($this->oversized) {
            throw new BadRequestHttpException('Console request is too large.');
        }
        if ($this->upgrade) {
            throw new ConsoleUpgradeRequired('/monitoring/install/');
        }
        if ($this->failed) {
            throw new \RuntimeException('Private worker failure');
        }
    }

    /** @param list<array<int, mixed>> $calls */
    private static function runs(array $calls): array
    {
        return array_values(array_filter($calls, static fn(array $call): bool => $call[0] === 'run'));
    }

    private static function menu(string $plugin): UtilityPage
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
            self::POLICY,
            'legacy',
        );
    }

    private static function xpath(Response $response): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML((string) $response->getContent());

        return new \DOMXPath($document);
    }

    private function get(string $path, string $method = 'GET'): Response
    {
        return $this->kernel->handle(Request::create($path, $method));
    }

    private function post(string $operation, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create('/utilities/maintenance/' . $operation, 'POST', $fields === [] ? [] : ['utility_maintenance' => $fields], server: ['HTTP_ORIGIN' => $origin]));
    }
}
