<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Application\Port\PluginManagement;
use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plugin Management routes through the real kernel, controllers, gate, CSRF
 * manager and Twig templates. Only the console actor, the realm 101 decision
 * and the worker-backed PluginManagement port are replaced.
 */
final class PluginManagementRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $granted = true;
    private ?\Throwable $failure = null;
    private PluginActionResult $result;
    /** @var list<PluginListFilters> */
    private array $listed = [];
    /** @var list<array{PluginAction, string}> */
    private array $applied = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $this->result = new PluginActionResult(PluginActionResult::DONE, 4, false, []);
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createStub(PluginManagementAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
            $this->actor === null => throw new PluginManagementAccessDenied(true),
            !$this->granted => throw new PluginManagementAccessDenied(),
            default => $this->actor,
        });
        $container->set(PluginManagementAccess::class, $access);
        $plugins = $this->createStub(PluginManagement::class);
        $plugins->method('catalog')->willReturnCallback(function (Actor $actor, PluginListFilters $filters): PluginCatalog {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->listed[] = $filters;

            return new PluginCatalog([
                self::record(1, 'alpha', 'Alpha <b>tools</b>', 1, author: 'Ann <script>', webpage: 'javascript:alert(1)'),
                self::record(2, 'beta', 'Beta reports', 4, requires: 'alpha'),
                self::record(3, 'gamma', 'Gamma', 0, installBlocker: 'Delta is required for Gamma, and it is not installed.'),
            ], false, [], 25, ['sort_column' => 'id', 'sort_direction' => 'ASC'] + $filters->values + ['rows' => '-1', 'page' => '1', 'filter' => '', 'state' => '-99']);
        });
        $plugins->method('apply')->willReturnCallback(function (Actor $actor, PluginAction $action, PluginDirectory $directory): PluginActionResult {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->applied[] = [$action, $directory->value];

            return $this->result;
        });
        $container->set(PluginManagement::class, $plugins);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        $gets = ['/plugins', '/plugins/uninstall?plugin=alpha', '/plugins/legacy?mode=install&id=alpha'];
        foreach ([[null, true, 401], [new Actor(42, 'operator'), false, 403]] as [$actor, $granted, $status]) {
            $this->actor = $actor;
            $this->granted = $granted;
            foreach ($gets as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
            }
            self::assertSame($status, $this->post('install', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode());
        }
        self::assertSame([], $this->listed);
        self::assertSame([], $this->applied);
    }

    public function testListEscapesPluginTextAndOffersPostForms(): void
    {
        $response = $this->get('/plugins?sort_column=id&filter=a');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $html = (string) $response->getContent();
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('Ann &lt;script&gt;', $html);
        self::assertStringNotContainsString('javascript:', $html, 'Only http and https author pages are linked.');
        self::assertStringContainsString('<span class="filteredValue">A</span>lph<span class="filteredValue">a</span> &lt;b&gt;tools&lt;/b&gt;', $html);
        self::assertStringContainsString('action="/plugins/disable"', $html);
        self::assertStringContainsString('action="/plugins/enable"', $html);
        self::assertStringContainsString('name="_token"', $html);
        self::assertStringContainsString('href="/plugins/uninstall?plugin=beta"', $html);
        self::assertStringNotContainsString('href="/plugins/uninstall?plugin=alpha"', $html, 'Beta requires alpha.');
        self::assertStringContainsString('Unable to Uninstall.  This Plugin is required by: Beta', $html);
        self::assertStringContainsString('Unable to Install Plugin: Delta is required for Gamma, and it is not installed.', $html);
        self::assertStringNotContainsString('action="/plugins/install"', $html);
        self::assertStringContainsString('action="/plugins/movedown"', $html);
        self::assertSame(['filter' => 'a', 'sort_column' => 'id'], $this->listed[0]->values);
        self::assertStringNotContainsString('<script', (string) preg_replace('/<script[^>]*src=[^>]*><\/script>/', '', $html));
    }

    public function testListTranslatesThroughTheLocale(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
        $request = Request::create('/plugins', cookies: ['Cacti' => 'fixture']);
        $html = (string) $this->kernel->handle($request)->getContent();
        self::assertSame('fr', $request->getLocale());
        self::assertStringContainsString('Gestion du plugin', $html);
        self::assertStringContainsString('Installé', $html);
    }

    public function testInvalidFiltersAndWorkerFailuresAreControlled(): void
    {
        foreach (['rows=0', 'page=0', 'filter[]=x', 'sort_column=pc.id', 'sort_direction=sideways', 'state=9', 'clear=2', 'unknown=1'] as $query) {
            self::assertSame(400, $this->get('/plugins?' . $query)->getStatusCode(), $query);
        }
        self::assertSame([], $this->listed);
        $this->failure = new \RuntimeException('worker exited 1 at /secret/path');
        $response = $this->get('/plugins');
        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('/secret/path', (string) $response->getContent());
    }

    public function testActionsNeedAValidPluginAndToken(): void
    {
        foreach ([['plugin' => '../alpha'], ['plugin' => 'has space'], ['plugin' => ['alpha']], []] as $fields) {
            self::assertSame(400, $this->post('install', $fields + ['_token' => 'csrf-token'])->getStatusCode());
        }
        self::assertSame(403, $this->post('install', ['plugin' => 'alpha'])->getStatusCode());
        self::assertSame(403, $this->post('install', ['plugin' => 'alpha', '_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame(404, $this->post('purge', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode());
        // The matrix AdminMutationCsrfTest ran against plugins.php, for every action.
        foreach (['install', 'uninstall', 'enable', 'disable', 'moveup', 'movedown', 'remote_enable', 'remote_disable'] as $action) {
            foreach (['GET', 'HEAD', 'PUT'] as $method) {
                // GET and HEAD /plugins/uninstall show the confirmation and change nothing.
                $expected = $action === 'uninstall' && $method !== 'PUT' ? 200 : 405;
                self::assertSame($expected, $this->kernel->handle(Request::create('/plugins/' . $action . '?plugin=alpha&_token=csrf-token', $method))->getStatusCode(), $method . ' ' . $action);
            }
            foreach ([[], ['_token' => ['csrf-token']], ['_token' => 'sid:forged,1']] as $token) {
                self::assertSame(403, $this->post($action, ['plugin' => 'alpha'] + $token)->getStatusCode(), $action);
            }
            self::assertSame(403, $this->kernel->handle(Request::create('/plugins/' . $action . '?_token=csrf-token', 'POST', ['plugin' => 'alpha'], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode(), 'A query-string token is not accepted.');
            self::assertSame(400, $this->post($action, ['plugin' => ['alpha'], '_token' => 'csrf-token'])->getStatusCode());
        }
        self::assertSame([], $this->applied, 'Refusals before the worker are never reported as uncertain.');
    }

    public function testSuccessfulActionRedirectsToTheList(): void
    {
        $response = $this->post('enable', ['plugin' => 'beta', '_token' => 'csrf-token']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/plugins', $response->headers->get('Location'));
        $this->result = new PluginActionResult(PluginActionResult::DONE, 4, true, []);
        self::assertSame('/plugins?state=5', $this->post('install', ['plugin' => 'gamma', '_token' => 'csrf-token'])->headers->get('Location'));
        self::assertSame([[PluginAction::Enable, 'beta'], [PluginAction::Install, 'gamma']], $this->applied);
    }

    public function testOutcomesOtherThanCleanSuccessAreShownInPlace(): void
    {
        $this->result = new PluginActionResult(PluginActionResult::REFUSED, null, false, [['level' => 3, 'text' => 'Delta is required <b>']]);
        $refused = $this->post('install', ['plugin' => 'gamma', '_token' => 'csrf-token']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Unable to Install Plugin: Delta is required &lt;b&gt;', (string) $refused->getContent());

        $this->result = new PluginActionResult(PluginActionResult::DONE, 0, false, [['level' => 3, 'text' => 'No install function.']]);
        $failed = $this->post('install', ['plugin' => 'gamma', '_token' => 'csrf-token']);
        self::assertSame(200, $failed->getStatusCode());
        self::assertStringContainsString('No install function.', (string) $failed->getContent());

        $this->result = new PluginActionResult(PluginActionResult::UNKNOWN, null, false, []);
        self::assertSame(404, $this->post('enable', ['plugin' => 'zeta', '_token' => 'csrf-token'])->getStatusCode());
        $this->result = new PluginActionResult(PluginActionResult::INTEGRATED, null, false, []);
        self::assertSame(409, $this->post('moveup', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode());

        $this->failure = new \RuntimeException('worker timed out');
        $unknown = $this->post('enable', ['plugin' => 'beta', '_token' => 'csrf-token']);
        self::assertSame(502, $unknown->getStatusCode());
        self::assertStringContainsString('Operation outcome is unknown', (string) $unknown->getContent());
    }

    public function testUninstallIsConfirmedBeforeItsPost(): void
    {
        $confirmation = $this->get('/plugins/uninstall?plugin=beta');
        self::assertSame(200, $confirmation->getStatusCode());
        $html = (string) $confirmation->getContent();
        self::assertStringContainsString('Are you sure you want to Uninstall?', $html);
        self::assertStringContainsString('action="/plugins/uninstall"', $html);
        self::assertStringContainsString('value="beta"', $html);
        self::assertSame(400, $this->get('/plugins/uninstall?plugin=../x')->getStatusCode());
        self::assertSame([], $this->applied);
        self::assertSame(303, $this->post('uninstall', ['plugin' => 'beta', '_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([[PluginAction::Uninstall, 'beta']], $this->applied);
    }

    public function testLegacyEntryNeverChangesAPlugin(): void
    {
        foreach (['install', 'enable', 'disable', 'moveup', 'movedown', 'remote_enable', 'remote_disable', 'installold', 'uninstallold'] as $mode) {
            $response = $this->get('/plugins/legacy?mode=' . $mode . '&id=alpha');
            self::assertSame(405, $response->getStatusCode(), $mode);
            self::assertSame('POST', $response->headers->get('Allow'));
        }
        self::assertSame('/plugins/uninstall?plugin=alpha', $this->get('/plugins/legacy?mode=uninstall&id=alpha')->headers->get('Location'));
        self::assertSame(400, $this->get('/plugins/legacy?mode=uninstall&id=a%20b')->getStatusCode());
        self::assertSame(400, $this->get('/plugins/legacy?mode[]=install')->getStatusCode());
        self::assertSame('/plugins?filter=thold&state=1', $this->get('/plugins/legacy?filter=thold&state=1')->headers->get('Location'));
        self::assertSame('/plugins?clear=1', $this->get('/plugins/legacy?mode=check&clear=true')->headers->get('Location'));
        self::assertSame(400, $this->get('/plugins/legacy?state=9')->getStatusCode());
        // plugins.php ignored parameters it did not read; the native list does not.
        self::assertSame('/plugins?state=1', $this->get('/plugins/legacy?plugin=thold&state=1')->headers->get('Location'));
        self::assertSame(400, $this->get('/plugins?plugin=thold')->getStatusCode());
        self::assertSame(409, $this->kernel->handle(Request::create('/plugins/legacy', 'POST', ['mode' => 'install', 'id' => 'alpha']))->getStatusCode());
        self::assertSame([], $this->applied);
        self::assertSame([], $this->listed);
    }

    public function testLinksKeepTheInstallationSubdirectory(): void
    {
        $request = Request::create('/cacti/app.php/plugins', server: ['SCRIPT_FILENAME' => dirname(__DIR__, 3) . '/app.php', 'SCRIPT_NAME' => '/cacti/app.php', 'PHP_SELF' => '/cacti/app.php/plugins']);
        $html = (string) $this->kernel->handle($request)->getContent();
        self::assertStringContainsString('action="/cacti/app.php/plugins/disable"', $html);
        self::assertStringContainsString('href="/cacti/app.php/plugins/uninstall?plugin=beta"', $html);
    }

    private static function record(int $id, string $directory, string $description, int $status, string $author = 'Author', string $webpage = 'https://example.invalid/', string $requires = '', ?string $installBlocker = null): PluginRecord
    {
        return new PluginRecord($id, $directory, ucfirst($directory), $description, $status, 0, null, $author, $webpage, '1.0', $requires, $installBlocker, null, true, true);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $action, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create('/plugins/' . $action, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
    }
}
