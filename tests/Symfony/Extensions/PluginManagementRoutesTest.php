<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Application\Port\PluginManagement;
use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSessionMismatch;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerUnavailable;
use Kadupul\Platform\Infrastructure\Legacy\ConsoleUpgradeRequired;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Plugin Management routes through the real kernel, controllers, gate, CSRF
 * manager, RealmVoter and Twig templates. Only the session actor, its stored
 * realm grants and the worker-backed PluginManagement port are replaced.
 */
final class PluginManagementRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [8, 101];
    private ?\Throwable $failure = null;
    /** Overrides the worker catalog, such as one read on a remote collector. */
    private ?PluginCatalog $catalog = null;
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
        // One session double stands for the native session adapter, which the
        // firewall, CurrentActor and the controllers all read.
        $session = new class (fn(): ?Actor => $this->actor) implements ConsoleAccess, AuthenticatedSession, AuthenticatedAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function authenticatedActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        // ConsoleAccess and AuthenticatedSession alias one shared adapter, so one
        // replacement covers both; the firewall reads AuthenticatedAccess.
        $container->set(ConsoleAccess::class, $session);
        $container->set(AuthenticatedAccess::class, $session);
        // The real SecurityPluginManagementAccess and RealmVoter decide; only
        // the stored realm grants are replaced.
        $realms = $this->createStub(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $this->actor !== null && $actor === $this->actor->id && in_array($realm, $this->realms, true));
        $container->set(RealmAccessChecker::class, $realms);
        $plugins = $this->createStub(PluginManagement::class);
        $plugins->method('catalog')->willReturnCallback(function (Actor $actor, PluginListFilters $filters): PluginCatalog {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->listed[] = $filters;
            if ($this->catalog !== null) {
                return $this->catalog;
            }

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
        // Realm 101 without Console Access (8) is refused like the other console features.
        foreach ([[null, [8, 101], 401], [new Actor(42, 'operator'), [8], 403], [new Actor(42, 'operator'), [101], 403], [new Actor(42, 'operator'), [], 403]] as [$actor, $realms, $status]) {
            $this->actor = $actor;
            $this->realms = $realms;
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

    public function testCollectorListOffersLocalEnableAsAPostForm(): void
    {
        $this->catalog = new PluginCatalog([
            new PluginRecord(1, 'thold', 'Thold', 'Thresholds', 1, 4, 'remote_collect:1', 'Author', '', '1.0', '', null, null, true, true),
        ], true, [], 25, ['sort_column' => 'id', 'sort_direction' => 'ASC', 'rows' => '-1', 'page' => '1', 'filter' => '', 'state' => '-99']);
        $html = (string) $this->get('/plugins')->getContent();
        self::assertSame(1, substr_count($html, 'action="/plugins/remote_enable"'));
        self::assertStringContainsString('Enable Plugin Locally', $html);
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

        $this->result = new PluginActionResult(PluginActionResult::FAILED, 0, false, [['level' => 3, 'text' => 'No install function.']]);
        $failed = $this->post('install', ['plugin' => 'gamma', '_token' => 'csrf-token']);
        self::assertSame(422, $failed->getStatusCode());
        self::assertStringContainsString('No install function.', (string) $failed->getContent());
        $this->result = new PluginActionResult(PluginActionResult::FAILED, 0, false, []);
        self::assertStringContainsString('Plugin Error', (string) $this->post('install', ['plugin' => 'gamma', '_token' => 'csrf-token'])->getContent());

        $this->result = new PluginActionResult(PluginActionResult::DONE, 4, false, [['level' => 1, 'text' => 'Plugin note.']]);
        self::assertSame(200, $this->post('enable', ['plugin' => 'gamma', '_token' => 'csrf-token'])->getStatusCode());

        $this->result = new PluginActionResult(PluginActionResult::NOT_COLLECTOR, 1, false, []);
        $main = $this->post('remote_enable', ['plugin' => 'alpha', '_token' => 'csrf-token']);
        self::assertSame(409, $main->getStatusCode());
        self::assertStringContainsString('Collector plugin status can only change on a Remote Data Collector.', (string) $main->getContent());

        $this->result = new PluginActionResult(PluginActionResult::UNKNOWN, null, false, []);
        self::assertSame(404, $this->post('enable', ['plugin' => 'zeta', '_token' => 'csrf-token'])->getStatusCode());
        $this->result = new PluginActionResult(PluginActionResult::INTEGRATED, null, false, []);
        self::assertSame(409, $this->post('moveup', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode());

        $this->failure = new \RuntimeException('worker timed out');
        $unknown = $this->post('enable', ['plugin' => 'beta', '_token' => 'csrf-token']);
        self::assertSame(502, $unknown->getStatusCode());
        self::assertStringContainsString('Operation outcome is unknown', (string) $unknown->getContent());
    }

    /** Only a worker that started and then failed leaves an action's outcome unknown. */
    public function testWorkerFailuresAreAnsweredByWhatTheyProve(): void
    {
        $cases = [
            [new ConsoleUpgradeRequired('/cacti/install/'), 302, null, '/cacti/install/'],
            [new BrowserWorkerSessionMismatch(), 401, 'Access denied.', null],
            [new BrowserWorkerDenied(), 403, 'Access denied.', null],
            [new BadRequestHttpException('Console request is too large.'), 400, 'Invalid selection.', null],
            [new BrowserWorkerUnavailable('The configured PHP interpreter is unavailable.'), 503, 'The form was not submitted. Reload before retrying.', null],
            [new \RuntimeException('Console compatibility could not be confirmed.'), 502, 'Operation outcome is unknown. Reload before retrying.', null],
        ];
        foreach ($cases as [$failure, $status, $text, $location]) {
            $this->failure = $failure;
            $response = $this->post('install', ['plugin' => 'alpha', '_token' => 'csrf-token']);
            self::assertSame($status, $response->getStatusCode(), $failure::class);
            if ($text !== null) {
                self::assertSame($text, $response->getContent(), $failure::class);
            }
            self::assertSame($location, $response->headers->get('Location'), $failure::class);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $list = $this->get('/plugins');
            $expected = match ($status) {
                503 => [503, 'Unable to load this list. Reload before retrying.'],
                502 => [502, 'Unable to load this list. Reload before retrying.'],
                default => [$status, $text],
            };
            self::assertSame($expected[0], $list->getStatusCode(), $failure::class);
            if ($expected[1] !== null) {
                self::assertSame($expected[1], $list->getContent(), $failure::class);
            }
        }
    }

    public function testHeadChecksAccessAndFiltersWithoutStartingTheWorker(): void
    {
        $head = $this->kernel->handle(Request::create('/plugins?state=1', 'HEAD'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', $head->getContent());
        self::assertSame(400, $this->kernel->handle(Request::create('/plugins?state=9', 'HEAD'))->getStatusCode());
        $this->realms = [8];
        self::assertSame(403, $this->kernel->handle(Request::create('/plugins', 'HEAD'))->getStatusCode());
        self::assertSame([], $this->listed);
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
