<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\SpikeRemovalDenied;
use Kadupul\Graphing\Application\Port\SpikeRemovalNotStarted;
use Kadupul\Graphing\Application\Port\SpikeRemover;
use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The graph page's Remove Spikes request and the spikekill.php forwarder, through the real firewall and voters. */
final class SpikeRemovalRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [1043];
    /** @var list<int> */
    private array $graphs = [5];
    private ?\Throwable $failure = null;
    /** The account the realm and graph checks admit. */
    private int $admitted = 42;
    /** @var list<array{int, SpikeRemovalRequest}> */
    private array $removed = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        // Spike removal admits any signed-in account, as include/auth.php did; console admission must not be consulted.
        $session = new class () implements AuthenticatedSession, ConsoleAccess {
            public function consoleActor(): ?Actor
            {
                throw new \LogicException('Spike removal must not require console access.');
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        $container->set(LegacyAuthenticatedSession::class, $session);
        $account = $this->createMock(AuthenticatedAccess::class);
        $account->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(AuthenticatedAccess::class, $account);
        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === $this->admitted && in_array($realm, $this->realms, true));
        $container->set(RealmAccessChecker::class, $realms);
        $resources = $this->createMock(ResourceAccess::class);
        $resources->method('canViewGraph')->willReturnCallback(fn(int $actor, int $graph): bool => $actor === $this->admitted && in_array($graph, $this->graphs, true));
        $container->set(ResourceAccess::class, $resources);
        $remover = $this->createMock(SpikeRemover::class);
        $remover->method('remove')->willReturnCallback(function (int $actor, SpikeRemovalRequest $request): string {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->removed[] = [$actor, $request];
            return '<p>NOTE: 2 spikes found</p>';
        });
        $container->set(SpikeRemover::class, $remover);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testRemovalReturnsTheGraphPageJson(): void
    {
        $response = $this->post('/graphing/spike-removal/legacy?method=fill&dryrun=true&local_graph_id=5&outlier-start=1700000000&outlier-end=1700003600&avgnan=last');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['local_graph_id' => 5, 'results' => '<p>NOTE: 2 spikes found</p>'], json_decode((string) $response->getContent(), true));
        [$actor, $request] = $this->removed[0];
        self::assertSame([42, 5, 'fill', true, 'last', '1700000000', '1700003600'], [$actor, $request->localGraphId, $request->method, $request->dryrun, $request->avgnan, $request->outlierStart, $request->outlierEnd]);
        self::assertSame(200, $this->post('/graphing/spike-removal?local_graph_id=5')->getStatusCode());
        self::assertSame(['', false], [$this->removed[1][1]->method, $this->removed[1][1]->dryrun]);
    }

    public function testRefusalsStopBeforeTheRemover(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        self::assertSame(403, $this->post('/graphing/spike-removal/legacy?local_graph_id=5', 'https://attacker.invalid')->getStatusCode());
        self::assertSame(403, $this->post('/graphing/spike-removal/legacy?local_graph_id=5', null)->getStatusCode());
        self::assertSame(405, $this->kernel->handle(Request::create('/graphing/spike-removal/legacy?local_graph_id=5'))->getStatusCode());
        self::assertSame(400, $this->post('/graphing/spike-removal/legacy?local_graph_id=5&method[]=fill')->getStatusCode());
        $invalid = $this->post('/graphing/spike-removal/legacy?local_graph_id=5&method=<x>');
        self::assertSame([200, "FATAL: Spike Kill method '&lt;x&gt;' is Invalid\n"], [$invalid->getStatusCode(), $invalid->getContent()]);
        // A present but empty method is invalid, as in spikekill.php; an absent one uses the account's default.
        $empty = $this->post('/graphing/spike-removal/legacy?local_graph_id=5&method=');
        self::assertSame([200, "FATAL: Spike Kill method '' is Invalid\n"], [$empty->getStatusCode(), $empty->getContent()]);
        foreach (['local_graph_id=5x', 'local_graph_id[]=5', 'local_graph_id=5&avgnan[]=x', 'local_graph_id=5&outlier-start=' . str_repeat('9', 65)] as $query) {
            self::assertSame(400, $this->post('/graphing/spike-removal/legacy?' . $query)->getStatusCode(), $query);
        }
        foreach (['local_graph_id=6', 'local_graph_id=0', 'local_graph_id=-5', 'local_graph_id=4294967296', ''] as $query) {
            $response = $this->post('/graphing/spike-removal/legacy?' . $query);
            self::assertSame(403, $response->getStatusCode(), $query);
            self::assertSame('Graph access denied', json_decode((string) $response->getContent(), true)['results'] ?? null, $query);
        }
        $this->realms = [];
        self::assertSame(403, $this->post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode());
        // The realm is decided first, as include/auth.php did: even a request without a valid origin hears the realm refusal.
        $refused = $this->post('/graphing/spike-removal/legacy?local_graph_id=5&method=<x>', 'https://attacker.invalid');
        self::assertSame([403, 'Access denied.'], [$refused->getStatusCode(), $refused->getContent()]);
        self::assertSame([], $this->removed);
    }

    public function testWorkerOutcomesAreReported(): void
    {
        $this->failure = new SpikeRemovalDenied();
        self::assertSame(403, $this->post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode());
        $this->failure = new \RuntimeException('rrdtool: /var/secret/path.rrd');
        $response = $this->post('/graphing/spike-removal/legacy?local_graph_id=5');
        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('/var/secret', (string) $response->getContent());
        self::assertSame('Spike removal outcome is unknown. Check the graph before retrying.', $response->getContent());
        $this->failure = new SpikeRemovalNotStarted();
        $response = $this->post('/graphing/spike-removal/legacy?local_graph_id=5');
        self::assertSame([503, 'Spike removal did not run. Check the PHP binary path setting.'], [$response->getStatusCode(), $response->getContent()]);
    }

    public function testAnIdentityThatIsNoAccountNeverReachesTheWorker(): void
    {
        // Even if every check admitted it, a session identity that is not a
        // positive account ID is not handed to the worker as the actor.
        $this->actor = new Actor(0, 'ghost');
        $this->admitted = 0;
        $response = $this->post('/graphing/spike-removal/legacy?local_graph_id=5&method=fill&dryrun=true');
        self::assertSame([502, 'Spike removal outcome is unknown. Check the graph before retrying.'], [$response->getStatusCode(), $response->getContent()]);
        self::assertSame([], $this->removed);
    }

    public function testTheSessionLanguageTranslatesRefusals(): void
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
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
        $request = Request::create('/graphing/spike-removal/legacy?local_graph_id=6', 'POST', cookies: ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $response = $this->kernel->handle($request);
        self::assertSame('fr', $request->getLocale());
        self::assertSame('Accès au graphique refusé', json_decode((string) $response->getContent(), true)['results'] ?? null);
    }

    private function post(string $uri, ?string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', ['__csrf_magic' => 'sid:legacy'], server: $origin === null ? [] : ['HTTP_ORIGIN' => $origin]));
    }
}
