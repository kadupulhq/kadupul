<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LogRoutes;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\LogFiles;
use Kadupul\Platform\Application\ReadModel\LogLine;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Log\LogFilters;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The log viewer through the real firewall, realm voter, routes and templates; only the log files are doubles.

beforeEach(function (): void {
    $this->viewer = null;
    $this->realms = [18];
    $this->collector = 1;
    $this->fails = false;
    $this->purgeOutcome = 'clog_purged';
    $this->viewed = [];
    $this->purged = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->viewer = new Actor(42, 'operator');
    $viewer = $this->createMock(ViewerAccess::class);
    $viewer->method('viewer')->willReturnCallback(fn(): ?Actor => $this->viewer);
    $container->set(ViewerAccess::class, $viewer);
    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === 42 && in_array($realm, $this->realms, true));
    $container->set(RealmAccessChecker::class, $realms);
    $files = $this->createMock(LogFiles::class);
    $files->method('view')->willReturnCallback(function (Actor $actor, bool $administrator, LogFilters $filters): LogView {
        if ($this->fails) {
            throw new \RuntimeException('worker said /var/secret');
        }
        $this->viewed[] = [$actor->id, $administrator, $filters];
        return new LogView(
            ['cacti.log', 'cacti.log-20261201', '<x>.log'],
            [
                new LogLine('clogError', [['text' => 'ERROR: <script>alert(1)</script> on ', 'href' => null], ['text' => 'Device[7]', 'href' => 'host.php?action=edit&id=7']]),
                new LogLine('even', [['text' => 'plain " line', 'href' => null]]),
            ],
            120,
            50,
            ['page' => 2, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 60, 'reverse' => 1, 'matches' => 1, 'rfilter' => ''],
            false,
            $administrator ? LogView::SCOPE_ADMIN : LogView::SCOPE_FILTERED,
            null,
            false
        );
    });
    $files->method('purge')->willReturnCallback(function (Actor $actor, string $filename): string {
        if ($this->fails) {
            throw new \RuntimeException('worker said /var/secret');
        }
        $this->purged[] = [$actor->id, $filename];
        return $this->purgeOutcome;
    });
    $container->set(LogFiles::class, $files);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => $this->collector > 0
        ? ['collector_id' => $this->collector, 'url_path' => '/cacti/']
        : throw new \RuntimeException('Online primary configuration is required for collector administration.'));
    $container->set(LegacyConfiguration::class, $configuration);
    // The layout reads the viewer's theme; no theme is stored.
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT); CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createMock(\Kadupul\Platform\Contract\DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(\Kadupul\Platform\Contract\DatabaseConnection::class, $database);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized viewers stop before the logs', function (): void {
    $paths = ['/logs', '/logs/user', '/logs/purge?filename=cacti.log', '/logs/legacy', '/logs/user/legacy'];
    $this->viewer = null;
    foreach ($paths as $path) {
        expect(get($path)->getStatusCode())->toBe(401, $path);
    }
    $this->viewer = new Actor(42, 'operator');
    $this->realms = [];
    foreach (['/logs', '/logs/user', '/logs/purge?filename=cacti.log'] as $path) {
        expect(get($path)->getStatusCode())->toBe(403, $path);
    }
    expect(post(['_token' => 'csrf-token', 'filename' => 'cacti.log'])->getStatusCode())->toBe(403)
        ->and($this->viewed)->toBe([])
        ->and($this->purged)->toBe([]);
});

test('log viewing sees only the filtered user page', function (): void {
    $this->realms = [19];
    expect(get('/logs')->getStatusCode())->toBe(403)
        ->and(get('/logs/purge?filename=cacti.log')->getStatusCode())->toBe(403);
    $response = get('/logs/user');
    expect($response->getStatusCode())->toBe(200)
        ->and($this->viewed[0][1])->toBeFalse();
    $html = (string) $response->getContent();
    expect($html)->toContain(' - Admin Filter active')
        ->not->toContain('/logs/purge');
});

test('administrators see escaped lines and their filters', function (): void {
    $response = get('/logs/user?filename=cacti.log&tail_lines=50&message_type=4&reverse=2&matches=0&refresh=60&page=2&rfilter=' . rawurlencode('a<b'));
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    [$actor, $administrator, $filters] = $this->viewed[0];
    expect([$actor, $administrator])->toBe([42, true])
        ->and($filters->values)->toBe(['filename' => 'cacti.log', 'tail_lines' => '50', 'message_type' => '4', 'reverse' => '2', 'matches' => '0', 'refresh' => '60', 'page' => '2', 'rfilter' => 'a<b']);
    $html = (string) $response->getContent();
    expect($html)->toContain('ERROR: &lt;script&gt;alert(1)&lt;/script&gt; on <a class="linkEditMain" href="host.php?action=edit&amp;id=7">Device[7]</a>')
        ->not->toContain('<script>alert')
        ->toContain('plain &quot; line')
        ->toContain('<option value="&lt;x&gt;.log">&lt;x&gt;.log</option>')
        ->toContain('<thead><tr class="tableHeader"><th scope="col">Entries</th></tr></thead>')
        ->toContain('<tr class="clogError">')
        ->toContain('Log [Total Lines: 120  - Admin view - Unfiltered]')
        ->toContain('href="/logs/user?page=1"');
    expect($html)->toContain('href="/logs/user?page=3"')
        ->toContain('content="60; url=/logs/user?filename=cacti.log&amp;page=2"')
        ->toContain('href="/logs/purge?filename=cacti.log"');
});

test('invalid filters are rejected before the log is read', function (): void {
    foreach (['tail_lines=7', 'message_type=13', 'refresh=1', 'reverse=3', 'matches=2', 'page=0', 'filename=../etc/passwd', 'filename[]=x', 'rfilter=' . str_repeat('a', 1025), 'rfilter=%00', 'unknown=1', 'purged=deleted', 'page=1e3'] as $query) {
        expect(get('/logs?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->viewed)->toBe([])
        ->and(get('/logs?clear=1&purged=clog_remove')->getStatusCode())->toBe(200)
        ->and($this->viewed[0][2]->clear)->toBeTrue();
});

test('read failure does not leak the worker error', function (): void {
    $this->fails = true;
    $response = get('/logs');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('/var/secret');
});

test('an unavailable installation is a controlled refusal', function (): void {
    // An offline collector's configuration refuses before any page is built.
    $this->realms = [];
    $this->collector = 0;
    $response = get('/logs/legacy');
    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('This page is temporarily unavailable.');
});

test('purge needs a post with a valid token', function (): void {
    $confirmation = get('/logs/purge?filename=cacti.log-20261201');
    expect($confirmation->getStatusCode())->toBe(200)
        ->and((string) $confirmation->getContent())->toContain('name="_token"')
        ->and((string) $confirmation->getContent())->toContain('value="cacti.log-20261201"')
        ->and(get('/logs/purge')->getStatusCode())->toBe(400)
        ->and(get('/logs/purge?filename=../cacti.log')->getStatusCode())->toBe(400)
        ->and(post(['filename' => 'cacti.log'])->getStatusCode())->toBe(403)
        ->and(post(['_token' => 'csrf-token', 'filename' => 'cacti.log'], 'https://attacker.invalid')->getStatusCode())->toBe(403)
        ->and($this->purged)->toBe([]);

    $response = post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/logs?purged=clog_purged')
        ->and($this->purged)->toBe([[42, 'cacti.log']]);
    // The outcome is announced as a status message (an output element), as role="status" did.
    expect((string) get('/logs?purged=clog_purged')->getContent())->toContain('<p class="logPurgeNotice"><output>Kadupul log purged successfully</output></p>');

    $this->fails = true;
    $failed = post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
    expect($failed->getStatusCode())->toBe(502)
        ->and((string) $failed->getContent())->not->toContain('/var/secret');

    // An outcome the page has no message for is not passed on as one.
    $this->fails = false;
    $this->purgeOutcome = 'deleted';
    $unknown = post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
    expect($unknown->getStatusCode())->toBe(502)
        ->and($unknown->headers->get('Location'))->toBeNull()
        ->and((string) $unknown->getContent())->not->toContain('deleted');
});

test('legacy entries navigate and never purge', function (): void {
    expect(get('/logs/legacy?header=false&filename=cacti.log&rfilter=' . base64_encode('error') . '&action=x')->headers->get('Location'))->toBe('/logs?filename=cacti.log&rfilter=error');
    // A search layout.js did not encode passes through as typed.
    expect(get('/logs/legacy?rfilter=' . rawurlencode('a<b'))->headers->get('Location'))->toBe('/logs?rfilter=a%3Cb')
        ->and(get('/logs/user/legacy?page=2')->headers->get('Location'))->toBe('/logs/user?page=2')
        ->and(get('/logs/legacy?purge=1&filename=cacti.log')->headers->get('Location'))->toBe('/logs/purge?filename=cacti.log')
        ->and($this->kernel->handle(Request::create('/logs/legacy', 'POST', ['purge_continue' => '1', 'filename' => 'cacti.log']))->getStatusCode())->toBe(409)
        ->and($this->kernel->handle(Request::create('/logs/legacy', 'POST'))->getStatusCode())->toBe(405)
        ->and(get('/logs/legacy?purge_continue=1&filename=cacti.log')->getStatusCode())->toBe(405)
        ->and($this->purged)->toBe([]);
});

test('refused legacy requests keep the legacy answers', function (): void {
    $this->realms = [19];
    expect(get('/logs/user/legacy')->headers->get('Location'))->toBe('/logs/user')
        ->and(get('/logs/legacy')->headers->get('Location'))->toBe('/cacti/permission_denied.php');
    $marker = get('/logs/legacy?header=false');
    expect($marker->getStatusCode())->toBe(200)
        ->and($marker->getContent())->toBe('<div style="display:none">cactiPermissionDenied</div>');
    $this->collector = 3;
    expect(get('/logs/legacy?header=false')->getContent())->toBe('<div style="display:none">cactiRemoteState</div>');
    // Ending the session is a state change, so a GET reaches only the logout prompt.
    expect(get('/logs/legacy')->headers->get('Location'))->toBe('/cacti/logout.php?action=remote')
        ->and($this->viewed)->toBe([]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, string> $fields */
function post(array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create('/logs/purge', 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
