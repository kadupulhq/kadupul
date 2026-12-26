<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\PluginManagementRoutes;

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
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSessionMismatch;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerUnavailable;
use Kadupul\Platform\Infrastructure\Legacy\ConsoleUpgradeRequired;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

// Plugin Management routes through the real kernel, controllers, gate, CSRF
// manager, RealmVoter and Twig templates. Only the session actor, its stored
// realm grants and the worker-backed PluginManagement port are replaced.

beforeEach(function (): void {
    $this->actor = null;
    $this->realms = [8, 101];
    $this->failure = null;
    $this->catalog = null;
    $this->listed = [];
    $this->applied = [];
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
            record(1, 'alpha', 'Alpha <b>tools</b>', 1, author: 'Ann <script>', webpage: 'javascript:alert(1)'),
            record(2, 'beta', 'Beta reports', 4, requires: 'alpha'),
            record(3, 'gamma', 'Gamma', 0, installBlocker: 'Delta is required for Gamma, and it is not installed.'),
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the worker', function (): void {
    $gets = ['/plugins', '/plugins/uninstall?plugin=alpha', '/plugins/legacy?mode=install&id=alpha'];
    // Realm 101 without Console Access (8) is refused like the other console features.
    foreach ([[null, [8, 101], 401], [new Actor(42, 'operator'), [8], 403], [new Actor(42, 'operator'), [101], 403], [new Actor(42, 'operator'), [], 403]] as [$actor, $realms, $status]) {
        $this->actor = $actor;
        $this->realms = $realms;
        foreach ($gets as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
        }
        expect(post('install', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode())->toBe($status);
    }
    expect($this->listed)->toBe([])
        ->and($this->applied)->toBe([]);
});

test('list escapes plugin text and offers post forms', function (): void {
    $response = get('/plugins?sort_column=id&filter=a');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    expect($html)->not->toContain('<script>')
        ->toContain('Ann &lt;script&gt;')
        ->not->toInclude('javascript:', 'Only http and https author pages are linked.')
        ->toContain('<span class="filteredValue">A</span>lph<span class="filteredValue">a</span> &lt;b&gt;tools&lt;/b&gt;')
        ->toContain('action="/plugins/disable"')
        ->toContain('action="/plugins/enable"')
        ->toContain('name="_token"')
        ->toContain('href="/plugins/uninstall?plugin=beta"');
    expect($html)->not->toInclude('href="/plugins/uninstall?plugin=alpha"', 'Beta requires alpha.')
        ->toContain('Unable to Uninstall.  This Plugin is required by: Beta')
        ->toContain('Unable to Install Plugin: Delta is required for Gamma, and it is not installed.')
        ->not->toContain('action="/plugins/install"')
        ->toContain('action="/plugins/movedown"')
        ->and($this->listed[0]->values)->toBe(['filter' => 'a', 'sort_column' => 'id'])
        ->and((string) preg_replace('/<script[^>]*src=[^>]*><\/script>/', '', $html))->not->toContain('<script');
});

test('collector list offers local enable as a post form', function (): void {
    $this->catalog = new PluginCatalog([
        new PluginRecord(1, 'thold', 'Thold', 'Thresholds', 1, 4, 'remote_collect:1', 'Author', '', '1.0', '', null, null, true, true),
    ], true, [], 25, ['sort_column' => 'id', 'sort_direction' => 'ASC', 'rows' => '-1', 'page' => '1', 'filter' => '', 'state' => '-99']);
    $html = (string) get('/plugins')->getContent();
    expect(substr_count($html, 'action="/plugins/remote_enable"'))->toBe(1)
        ->and($html)->toContain('Enable Plugin Locally');
});

test('list translates through the locale', function (): void {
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
    expect($request->getLocale())->toBe('fr')
        ->and($html)->toContain('Gestion du plugin')
        ->toContain('Installé');
});

test('invalid filters and worker failures are controlled', function (): void {
    foreach (['rows=0', 'page=0', 'filter[]=x', 'sort_column=pc.id', 'sort_direction=sideways', 'state=9', 'clear=2', 'unknown=1'] as $query) {
        expect(get('/plugins?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->listed)->toBe([]);
    $this->failure = new \RuntimeException('worker exited 1 at /secret/path');
    $response = get('/plugins');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('/secret/path');
});

test('actions need a valid plugin and token', function (): void {
    foreach ([['plugin' => '../alpha'], ['plugin' => 'has space'], ['plugin' => ['alpha']], []] as $fields) {
        expect(post('install', $fields + ['_token' => 'csrf-token'])->getStatusCode())->toBe(400);
    }
    expect(post('install', ['plugin' => 'alpha'])->getStatusCode())->toBe(403)
        ->and(post('install', ['plugin' => 'alpha', '_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode())->toBe(403)
        ->and(post('purge', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode())->toBe(404);
    // The matrix AdminMutationCsrfTest ran against plugins.php, for every action.
    foreach (['install', 'uninstall', 'enable', 'disable', 'moveup', 'movedown', 'remote_enable', 'remote_disable'] as $action) {
        foreach (['GET', 'HEAD', 'PUT'] as $method) {
            // GET and HEAD /plugins/uninstall show the confirmation and change nothing.
            $expected = $action === 'uninstall' && $method !== 'PUT' ? 200 : 405;
            expect($this->kernel->handle(Request::create('/plugins/' . $action . '?plugin=alpha&_token=csrf-token', $method))->getStatusCode())->toBe($expected, $method . ' ' . $action);
        }
        foreach ([[], ['_token' => ['csrf-token']], ['_token' => 'sid:forged,1']] as $token) {
            expect(post($action, ['plugin' => 'alpha'] + $token)->getStatusCode())->toBe(403, $action);
        }
        expect($this->kernel->handle(Request::create('/plugins/' . $action . '?_token=csrf-token', 'POST', ['plugin' => 'alpha'], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode())->toBe(403, 'A query-string token is not accepted.')
            ->and(post($action, ['plugin' => ['alpha'], '_token' => 'csrf-token'])->getStatusCode())->toBe(400);
    }
    expect($this->applied)->toBe([], 'Refusals before the worker are never reported as uncertain.');
});

test('successful action redirects to the list', function (): void {
    $response = post('enable', ['plugin' => 'beta', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/plugins');
    $this->result = new PluginActionResult(PluginActionResult::DONE, 4, true, []);
    expect(post('install', ['plugin' => 'gamma', '_token' => 'csrf-token'])->headers->get('Location'))->toBe('/plugins?state=5')
        ->and($this->applied)->toBe([[PluginAction::Enable, 'beta'], [PluginAction::Install, 'gamma']]);
});

test('outcomes other than clean success are shown in place', function (): void {
    $this->result = new PluginActionResult(PluginActionResult::REFUSED, null, false, [['level' => 3, 'text' => 'Delta is required <b>']]);
    $refused = post('install', ['plugin' => 'gamma', '_token' => 'csrf-token']);
    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Unable to Install Plugin: Delta is required &lt;b&gt;');

    $this->result = new PluginActionResult(PluginActionResult::FAILED, 0, false, [['level' => 3, 'text' => 'No install function.']]);
    $failed = post('install', ['plugin' => 'gamma', '_token' => 'csrf-token']);
    expect($failed->getStatusCode())->toBe(422)
        ->and((string) $failed->getContent())->toContain('No install function.');
    $this->result = new PluginActionResult(PluginActionResult::FAILED, 0, false, []);
    expect((string) post('install', ['plugin' => 'gamma', '_token' => 'csrf-token'])->getContent())->toContain('Plugin Error');

    $this->result = new PluginActionResult(PluginActionResult::DONE, 4, false, [['level' => 1, 'text' => 'Plugin note.']]);
    expect(post('enable', ['plugin' => 'gamma', '_token' => 'csrf-token'])->getStatusCode())->toBe(200);

    $this->result = new PluginActionResult(PluginActionResult::NOT_COLLECTOR, 1, false, []);
    $main = post('remote_enable', ['plugin' => 'alpha', '_token' => 'csrf-token']);
    expect($main->getStatusCode())->toBe(409)
        ->and((string) $main->getContent())->toContain('Collector plugin status can only change on a Remote Data Collector.');

    $this->result = new PluginActionResult(PluginActionResult::UNKNOWN, null, false, []);
    expect(post('enable', ['plugin' => 'zeta', '_token' => 'csrf-token'])->getStatusCode())->toBe(404);
    $this->result = new PluginActionResult(PluginActionResult::INTEGRATED, null, false, []);
    expect(post('moveup', ['plugin' => 'alpha', '_token' => 'csrf-token'])->getStatusCode())->toBe(409);

    $this->failure = new \RuntimeException('worker timed out');
    $unknown = post('enable', ['plugin' => 'beta', '_token' => 'csrf-token']);
    expect($unknown->getStatusCode())->toBe(502)
        ->and((string) $unknown->getContent())->toContain('Operation outcome is unknown');
});

// Only a worker that started and then failed leaves an action's outcome unknown.
test('worker failures are answered by what they prove', function (): void {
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
        $response = post('install', ['plugin' => 'alpha', '_token' => 'csrf-token']);
        expect($response->getStatusCode())->toBe($status, $failure::class);
        if ($text !== null) {
            expect($response->getContent())->toBe($text, $failure::class);
        }
        expect($response->headers->get('Location'))->toBe($location, $failure::class)
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
        $list = get('/plugins');
        $expected = match ($status) {
            503 => [503, 'Unable to load this list. Reload before retrying.'],
            502 => [502, 'Unable to load this list. Reload before retrying.'],
            default => [$status, $text],
        };
        expect($list->getStatusCode())->toBe($expected[0], $failure::class);
        if ($expected[1] !== null) {
            expect($list->getContent())->toBe($expected[1], $failure::class);
        }
    }
});

test('head checks access and filters without starting the worker', function (): void {
    $head = $this->kernel->handle(Request::create('/plugins?state=1', 'HEAD'));
    expect($head->getStatusCode())->toBe(200)
        ->and($head->getContent())->toBe('')
        ->and($this->kernel->handle(Request::create('/plugins?state=9', 'HEAD'))->getStatusCode())->toBe(400);
    $this->realms = [8];
    expect($this->kernel->handle(Request::create('/plugins', 'HEAD'))->getStatusCode())->toBe(403)
        ->and($this->listed)->toBe([]);
});

test('uninstall is confirmed before its post', function (): void {
    $confirmation = get('/plugins/uninstall?plugin=beta');
    expect($confirmation->getStatusCode())->toBe(200);
    $html = (string) $confirmation->getContent();
    expect($html)->toContain('Are you sure you want to Uninstall?')
        ->toContain('action="/plugins/uninstall"')
        ->toContain('value="beta"')
        ->and(get('/plugins/uninstall?plugin=../x')->getStatusCode())->toBe(400)
        ->and($this->applied)->toBe([])
        ->and(post('uninstall', ['plugin' => 'beta', '_token' => 'csrf-token'])->getStatusCode())->toBe(303)
        ->and($this->applied)->toBe([[PluginAction::Uninstall, 'beta']]);
});

test('legacy entry never changes a plugin', function (): void {
    foreach (['install', 'enable', 'disable', 'moveup', 'movedown', 'remote_enable', 'remote_disable', 'installold', 'uninstallold'] as $mode) {
        $response = get('/plugins/legacy?mode=' . $mode . '&id=alpha');
        expect($response->getStatusCode())->toBe(405, $mode)
            ->and($response->headers->get('Allow'))->toBe('POST');
    }
    expect(get('/plugins/legacy?mode=uninstall&id=alpha')->headers->get('Location'))->toBe('/plugins/uninstall?plugin=alpha')
        ->and(get('/plugins/legacy?mode=uninstall&id=a%20b')->getStatusCode())->toBe(400)
        ->and(get('/plugins/legacy?mode[]=install')->getStatusCode())->toBe(400)
        ->and(get('/plugins/legacy?filter=thold&state=1')->headers->get('Location'))->toBe('/plugins?filter=thold&state=1')
        ->and(get('/plugins/legacy?mode=check&clear=true')->headers->get('Location'))->toBe('/plugins?clear=1')
        ->and(get('/plugins/legacy?state=9')->getStatusCode())->toBe(400);
    // plugins.php ignored parameters it did not read; the native list does not.
    expect(get('/plugins/legacy?plugin=thold&state=1')->headers->get('Location'))->toBe('/plugins?state=1')
        ->and(get('/plugins?plugin=thold')->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/plugins/legacy', 'POST', ['mode' => 'install', 'id' => 'alpha']))->getStatusCode())->toBe(409)
        ->and($this->applied)->toBe([])
        ->and($this->listed)->toBe([]);
});

test('links keep the installation subdirectory', function (): void {
    $request = Request::create('/cacti/app.php/plugins', server: ['SCRIPT_FILENAME' => dirname(__DIR__, 3) . '/app.php', 'SCRIPT_NAME' => '/cacti/app.php', 'PHP_SELF' => '/cacti/app.php/plugins']);
    $html = (string) $this->kernel->handle($request)->getContent();
    expect($html)->toContain('action="/cacti/app.php/plugins/disable"')
        ->toContain('href="/cacti/app.php/plugins/uninstall?plugin=beta"');
});

function record(int $id, string $directory, string $description, int $status, string $author = 'Author', string $webpage = 'https://example.invalid/', string $requires = '', ?string $installBlocker = null): PluginRecord
{
    return new PluginRecord($id, $directory, ucfirst($directory), $description, $status, 0, null, $author, $webpage, '1.0', $requires, $installBlocker, null, true, true);
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $action, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create('/plugins/' . $action, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
