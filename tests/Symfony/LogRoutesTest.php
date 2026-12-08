<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\LogFiles;
use Kadupul\Platform\Application\ReadModel\LogLine;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Log\LogFilters;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The log viewer through the real firewall, realm voter, routes and templates; only the log files are doubles. */
final class LogRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $viewer;
    /** @var list<int> */
    private array $realms = [18];
    private int $collector = 1;
    private bool $fails = false;
    private string $purgeOutcome = 'clog_purged';
    /** @var list<array{int, bool, LogFilters}> */
    private array $viewed = [];
    /** @var list<array{int, string}> */
    private array $purged = [];

    protected function setUp(): void
    {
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedViewersStopBeforeTheLogs(): void
    {
        $paths = ['/logs', '/logs/user', '/logs/purge?filename=cacti.log', '/logs/legacy', '/logs/user/legacy'];
        $this->viewer = null;
        foreach ($paths as $path) {
            self::assertSame(401, $this->get($path)->getStatusCode(), $path);
        }
        $this->viewer = new Actor(42, 'operator');
        $this->realms = [];
        foreach (['/logs', '/logs/user', '/logs/purge?filename=cacti.log'] as $path) {
            self::assertSame(403, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame(403, $this->post(['_token' => 'csrf-token', 'filename' => 'cacti.log'])->getStatusCode());
        self::assertSame([], $this->viewed);
        self::assertSame([], $this->purged);
    }

    public function testLogViewingSeesOnlyTheFilteredUserPage(): void
    {
        $this->realms = [19];
        self::assertSame(403, $this->get('/logs')->getStatusCode());
        self::assertSame(403, $this->get('/logs/purge?filename=cacti.log')->getStatusCode());
        $response = $this->get('/logs/user');
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->viewed[0][1]);
        $html = (string) $response->getContent();
        self::assertStringContainsString(' - Admin Filter active', $html);
        self::assertStringNotContainsString('/logs/purge', $html);
    }

    public function testAdministratorsSeeEscapedLinesAndTheirFilters(): void
    {
        $response = $this->get('/logs/user?filename=cacti.log&tail_lines=50&message_type=4&reverse=2&matches=0&refresh=60&page=2&rfilter=' . rawurlencode('a<b'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        [$actor, $administrator, $filters] = $this->viewed[0];
        self::assertSame([42, true], [$actor, $administrator]);
        self::assertSame(['filename' => 'cacti.log', 'tail_lines' => '50', 'message_type' => '4', 'reverse' => '2', 'matches' => '0', 'refresh' => '60', 'page' => '2', 'rfilter' => 'a<b'], $filters->values);
        $html = (string) $response->getContent();
        self::assertStringContainsString('ERROR: &lt;script&gt;alert(1)&lt;/script&gt; on <a class="linkEditMain" href="host.php?action=edit&amp;id=7">Device[7]</a>', $html);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('plain &quot; line', $html);
        self::assertStringContainsString('<option value="&lt;x&gt;.log">&lt;x&gt;.log</option>', $html);
        self::assertStringContainsString('<thead><tr class="tableHeader"><th scope="col">Entries</th></tr></thead>', $html);
        self::assertStringContainsString('<tr class="clogError">', $html);
        self::assertStringContainsString('Log [Total Lines: 120  - Admin view - Unfiltered]', $html);
        self::assertStringContainsString('href="/logs/user?page=1"', $html);
        self::assertStringContainsString('href="/logs/user?page=3"', $html);
        self::assertStringContainsString('content="60; url=/logs/user?filename=cacti.log&amp;page=2"', $html);
        self::assertStringContainsString('href="/logs/purge?filename=cacti.log"', $html);
    }

    public function testInvalidFiltersAreRejectedBeforeTheLogIsRead(): void
    {
        foreach (['tail_lines=7', 'message_type=13', 'refresh=1', 'reverse=3', 'matches=2', 'page=0', 'filename=../etc/passwd', 'filename[]=x', 'rfilter=' . str_repeat('a', 1025), 'rfilter=%00', 'unknown=1', 'purged=deleted', 'page=1e3'] as $query) {
            self::assertSame(400, $this->get('/logs?' . $query)->getStatusCode(), $query);
        }
        self::assertSame([], $this->viewed);
        self::assertSame(200, $this->get('/logs?clear=1&purged=clog_remove')->getStatusCode());
        self::assertTrue($this->viewed[0][2]->clear);
    }

    public function testReadFailureDoesNotLeakTheWorkerError(): void
    {
        $this->fails = true;
        $response = $this->get('/logs');
        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('/var/secret', (string) $response->getContent());
    }

    public function testAnUnavailableInstallationIsAControlledRefusal(): void
    {
        // An offline collector's configuration refuses before any page is built.
        $this->realms = [];
        $this->collector = 0;
        $response = $this->get('/logs/legacy');
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('This page is temporarily unavailable.', $response->getContent());
    }

    public function testPurgeNeedsAPostWithAValidToken(): void
    {
        $confirmation = $this->get('/logs/purge?filename=cacti.log-20261201');
        self::assertSame(200, $confirmation->getStatusCode());
        self::assertStringContainsString('name="_token"', (string) $confirmation->getContent());
        self::assertStringContainsString('value="cacti.log-20261201"', (string) $confirmation->getContent());
        self::assertSame(400, $this->get('/logs/purge')->getStatusCode());
        self::assertSame(400, $this->get('/logs/purge?filename=../cacti.log')->getStatusCode());
        self::assertSame(403, $this->post(['filename' => 'cacti.log'])->getStatusCode());
        self::assertSame(403, $this->post(['_token' => 'csrf-token', 'filename' => 'cacti.log'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame([], $this->purged);

        $response = $this->post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/logs?purged=clog_purged', $response->headers->get('Location'));
        self::assertSame([[42, 'cacti.log']], $this->purged);
        // The outcome is announced as a status message (an output element), as role="status" did.
        self::assertStringContainsString('<p class="logPurgeNotice"><output>Kadupul log purged successfully</output></p>', (string) $this->get('/logs?purged=clog_purged')->getContent());

        $this->fails = true;
        $failed = $this->post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringNotContainsString('/var/secret', (string) $failed->getContent());

        // An outcome the page has no message for is not passed on as one.
        $this->fails = false;
        $this->purgeOutcome = 'deleted';
        $unknown = $this->post(['_token' => 'csrf-token', 'filename' => 'cacti.log']);
        self::assertSame(502, $unknown->getStatusCode());
        self::assertNull($unknown->headers->get('Location'));
        self::assertStringNotContainsString('deleted', (string) $unknown->getContent());
    }

    public function testLegacyEntriesNavigateAndNeverPurge(): void
    {
        self::assertSame('/logs?filename=cacti.log&rfilter=error', $this->get('/logs/legacy?header=false&filename=cacti.log&rfilter=' . base64_encode('error') . '&action=x')->headers->get('Location'));
        // A search layout.js did not encode passes through as typed.
        self::assertSame('/logs?rfilter=a%3Cb', $this->get('/logs/legacy?rfilter=' . rawurlencode('a<b'))->headers->get('Location'));
        self::assertSame('/logs/user?page=2', $this->get('/logs/user/legacy?page=2')->headers->get('Location'));
        self::assertSame('/logs/purge?filename=cacti.log', $this->get('/logs/legacy?purge=1&filename=cacti.log')->headers->get('Location'));
        self::assertSame(409, $this->kernel->handle(Request::create('/logs/legacy', 'POST', ['purge_continue' => '1', 'filename' => 'cacti.log']))->getStatusCode());
        self::assertSame(405, $this->kernel->handle(Request::create('/logs/legacy', 'POST'))->getStatusCode());
        self::assertSame(405, $this->get('/logs/legacy?purge_continue=1&filename=cacti.log')->getStatusCode());
        self::assertSame([], $this->purged);
    }

    public function testRefusedLegacyRequestsKeepTheLegacyAnswers(): void
    {
        $this->realms = [19];
        self::assertSame('/logs/user', $this->get('/logs/user/legacy')->headers->get('Location'));
        self::assertSame('/cacti/permission_denied.php', $this->get('/logs/legacy')->headers->get('Location'));
        $marker = $this->get('/logs/legacy?header=false');
        self::assertSame(200, $marker->getStatusCode());
        self::assertSame('<div style="display:none">cactiPermissionDenied</div>', $marker->getContent());
        $this->collector = 3;
        self::assertSame('<div style="display:none">cactiRemoteState</div>', $this->get('/logs/legacy?header=false')->getContent());
        // Ending the session is a state change, so a GET reaches only the logout prompt.
        self::assertSame('/cacti/logout.php?action=remote', $this->get('/logs/legacy')->headers->get('Location'));
        self::assertSame([], $this->viewed);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, string> $fields */
    private function post(array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create('/logs/purge', 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
    }
}
