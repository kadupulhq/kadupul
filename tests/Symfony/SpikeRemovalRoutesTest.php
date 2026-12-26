<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SpikeRemovalRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The graph page's Remove Spikes request and the spikekill.php forwarder, through the real firewall and voters.

beforeEach(function (): void {
    $this->actor = null;
    $this->realms = [1043];
    $this->graphs = [5];
    $this->failure = null;
    $this->admitted = 42;
    $this->removed = [];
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('removal returns the graph page json', function (): void {
    $response = post('/graphing/spike-removal/legacy?method=fill&dryrun=true&local_graph_id=5&outlier-start=1700000000&outlier-end=1700003600&avgnan=last');
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and(json_decode((string) $response->getContent(), true))->toBe(['local_graph_id' => 5, 'results' => '<p>NOTE: 2 spikes found</p>']);
    [$actor, $request] = $this->removed[0];
    expect([$actor, $request->localGraphId, $request->method, $request->dryrun, $request->avgnan, $request->outlierStart, $request->outlierEnd])->toBe([42, 5, 'fill', true, 'last', '1700000000', '1700003600'])
        ->and(post('/graphing/spike-removal?local_graph_id=5')->getStatusCode())->toBe(200)
        ->and([$this->removed[1][1]->method, $this->removed[1][1]->dryrun])->toBe(['', false]);
});

test('refusals stop before the remover', function (): void {
    $this->actor = null;
    expect(post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    expect(post('/graphing/spike-removal/legacy?local_graph_id=5', 'https://attacker.invalid')->getStatusCode())->toBe(403)
        ->and(post('/graphing/spike-removal/legacy?local_graph_id=5', null)->getStatusCode())->toBe(403)
        ->and($this->kernel->handle(Request::create('/graphing/spike-removal/legacy?local_graph_id=5'))->getStatusCode())->toBe(405)
        ->and(post('/graphing/spike-removal/legacy?local_graph_id=5&method[]=fill')->getStatusCode())->toBe(400);
    $invalid = post('/graphing/spike-removal/legacy?local_graph_id=5&method=<x>');
    expect([$invalid->getStatusCode(), $invalid->getContent()])->toBe([200, "FATAL: Spike Kill method '&lt;x&gt;' is Invalid\n"]);
    // A present but empty method is invalid, as in spikekill.php; an absent one uses the account's default.
    $empty = post('/graphing/spike-removal/legacy?local_graph_id=5&method=');
    expect([$empty->getStatusCode(), $empty->getContent()])->toBe([200, "FATAL: Spike Kill method '' is Invalid\n"]);
    foreach (['local_graph_id=5x', 'local_graph_id[]=5', 'local_graph_id=5&avgnan[]=x', 'local_graph_id=5&outlier-start=' . str_repeat('9', 65)] as $query) {
        expect(post('/graphing/spike-removal/legacy?' . $query)->getStatusCode())->toBe(400, $query);
    }
    foreach (['local_graph_id=6', 'local_graph_id=0', 'local_graph_id=-5', 'local_graph_id=4294967296', ''] as $query) {
        $response = post('/graphing/spike-removal/legacy?' . $query);
        expect($response->getStatusCode())->toBe(403, $query)
            ->and(json_decode((string) $response->getContent(), true)['results'] ?? null)->toBe('Graph access denied', $query);
    }
    $this->realms = [];
    expect(post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode())->toBe(403);
    // The realm is decided first, as include/auth.php did: even a request without a valid origin hears the realm refusal.
    $refused = post('/graphing/spike-removal/legacy?local_graph_id=5&method=<x>', 'https://attacker.invalid');
    expect([$refused->getStatusCode(), $refused->getContent()])->toBe([403, 'Access denied.'])
        ->and($this->removed)->toBe([]);
});

test('worker outcomes are reported', function (): void {
    $this->failure = new SpikeRemovalDenied();
    expect(post('/graphing/spike-removal/legacy?local_graph_id=5')->getStatusCode())->toBe(403);
    $this->failure = new \RuntimeException('rrdtool: /var/secret/path.rrd');
    $response = post('/graphing/spike-removal/legacy?local_graph_id=5');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('/var/secret')
        ->and($response->getContent())->toBe('Spike removal outcome is unknown. Check the graph before retrying.');
    $this->failure = new SpikeRemovalNotStarted();
    $response = post('/graphing/spike-removal/legacy?local_graph_id=5');
    expect([$response->getStatusCode(), $response->getContent()])->toBe([503, 'Spike removal did not run. Check the PHP binary path setting.']);
});

test('an identity that is no account never reaches the worker', function (): void {
    // Even if every check admitted it, a session identity that is not a
    // positive account ID is not handed to the worker as the actor.
    $this->actor = new Actor(0, 'ghost');
    $this->admitted = 0;
    $response = post('/graphing/spike-removal/legacy?local_graph_id=5&method=fill&dryrun=true');
    expect([$response->getStatusCode(), $response->getContent()])->toBe([502, 'Spike removal outcome is unknown. Check the graph before retrying.'])
        ->and($this->removed)->toBe([]);
});

test('the session language translates refusals', function (): void {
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
    expect($request->getLocale())->toBe('fr')
        ->and(json_decode((string) $response->getContent(), true)['results'] ?? null)->toBe('Accès au graphique refusé');
});

function post(string $uri, ?string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', ['__csrf_magic' => 'sid:legacy'], server: $origin === null ? [] : ['HTTP_ORIGIN' => $origin]));
}
