<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\GraphConsole;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphOperatorAccess;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Kadupul\ResourceGraph\Application\Error\GraphAborted;
use Kadupul\ResourceGraph\Infrastructure\Symfony\Console as Commands;
use Kadupul\Tests\ResourceGraph\FakeGraphAdministration;
use Kadupul\Tests\ResourceGraph\GraphFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// The kadupul:graph:* scope and source commands against a fake administrative port.

abstract class GraphConsoleFixture extends TestCase
{
    protected FakeGraphAdministration $graph;
    /** @var list<AuditEvent> */
    protected array $audit = [];
    protected ?Actor $operator;

    protected function setUp(): void
    {
        $this->graph = new FakeGraphAdministration();
        $this->operator = new Actor(1, 'admin');
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $input
     * @return array{int, array<string, mixed>} the exit code and the one JSON document
     */
    protected function invoke(string $class, array $input = []): array
    {
        $access = $this->createStub(GraphOperatorAccess::class);
        $access->method('administrator')->willReturnCallback(fn(): ?Actor => $this->operator);
        $access->method('grantsFor')->willReturnCallback(static fn(Actor $actor, string $root): GraphAccessGrants => new GraphAccessGrants('user:' . $actor->id, [new GraphScopeGrant($root, false, true)], 1));
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });
        $tester = new CommandTester(new Command(null, new $class(new AdministerGraph($access, $this->graph, $trail))));
        $code = $tester->execute($input + ['--json' => true]);

        return [$code, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)];
    }
}

uses(GraphConsoleFixture::class);

test('status prints one document', function (): void {
    [$code, $document] = $this->invoke(Commands\GraphStatusCommand::class);

    expect($code)->toBe(0)
        ->and($document)->toBe(['ready' => true, 'position' => '42', 'daemonVersion' => '0.1.0', 'contractVersions' => ['v1'], 'resourceCount' => '3', 'relationshipCount' => '2', 'installationId' => 'install-1', 'rootScopeId' => GraphFixtures::ROOT, 'storeWritable' => false, 'storeError' => 'full']);
});

test('a created scope reports its idempotency key, generated when none is given', function (): void {
    [$code, $document] = $this->invoke(Commands\GraphScopeCreateCommand::class, ['--name' => 'lab', '--kind' => 'site']);
    [, $again] = $this->invoke(Commands\GraphScopeCreateCommand::class, ['--name' => 'lab', '--kind' => 'site', '--idempotency-key' => 'k1']);

    expect($code)->toBe(0)
        ->and($document['scope']['id'])->toBe(GraphFixtures::SCOPE)
        ->and($document['idempotencyKey'])->toMatch('/\A[0-9a-f-]{36}\z/')
        ->and($again['idempotencyKey'])->toBe('k1')
        ->and($this->graph->calls[1][1])->toBe(['user:1', 'k1', '', 'lab', 'site'])
        ->and($this->audit[0]->action)->toBe('graph.scope.create')
        ->and($this->audit[0]->targetId)->toBe(GraphFixtures::SCOPE)
        ->and($this->audit[0]->outcome)->toBe(AuditEvent::SUCCEEDED);
});

test('move and rename read the revision unless one is given', function (): void {
    $this->invoke(Commands\GraphScopeMoveCommand::class, ['scope' => GraphFixtures::SCOPE, '--parent' => GraphFixtures::OTHER_SCOPE, '--idempotency-key' => 'm']);
    $this->invoke(Commands\GraphScopeRenameCommand::class, ['scope' => GraphFixtures::SCOPE, '--name' => 'new', '--expected-revision' => '9', '--idempotency-key' => 'r']);

    expect(array_column($this->graph->calls, 0))->toBe(['status', 'getScope', 'moveScope', 'renameScope'])
        ->and($this->graph->calls[2][1])->toBe(['user:1', 'm', GraphFixtures::SCOPE, GraphFixtures::OTHER_SCOPE, '3'])
        ->and($this->graph->calls[3][1])->toBe(['user:1', 'r', GraphFixtures::SCOPE, 'new', '9']);
});

test('the scope list walks the tree and every page', function (): void {
    [$code, $document] = $this->invoke(Commands\GraphScopeListCommand::class);

    expect($code)->toBe(0)
        ->and(array_column($document['scopes'], 'id'))->toBe([GraphFixtures::ROOT, GraphFixtures::SCOPE, GraphFixtures::OTHER_SCOPE]);
});

test('sources are upserted, listed and inspected', function (): void {
    [$code, $document] = $this->invoke(Commands\GraphSourceUpsertCommand::class, [
        '--name' => 'sw', '--connector' => 'gnmi', '--scope' => GraphFixtures::SCOPE, '--endpoint' => 'sw:57400',
        '--credential-ref' => 'file:sw.toml', '--setting' => ['target=sw', 'node_name=a=b'], '--disabled' => true,
    ]);
    [, $list] = $this->invoke(Commands\GraphSourceListCommand::class);
    [, $status] = $this->invoke(Commands\GraphSourceStatusCommand::class, ['name' => 'sw']);

    expect($code)->toBe(0)
        ->and($document['source']['settings'])->toBe(['target' => 'sw', 'node_name' => 'a=b'])
        ->and($document['source']['enabled'])->toBeFalse()
        ->and($list['sources'][0]['credentialRef'])->toBe('file:sw.toml')
        ->and($status['phase'])->toBe('DEGRADED')
        ->and($status['lastAppliedPosition'])->toBe('18446744073709551615')
        ->and($status['unmodeledProperties'])->toBe('9007199254740993')
        ->and($status['lastRefusal'])->toBe('enum openconfig.interfaces/Interface admin-status')
        ->and($status['advertisedModels'])->toBe([['name' => "openconfig-interfaces\e[31m<error>", 'organization' => 'OpenConfig working group', 'version' => '3.0.0']])
        ->and($status['advertisedTime'])->toBe('2027-01-01T00:00:00Z')
        // The audit names the source, never its connection details.
        ->and(json_encode($this->audit))->not->toContain('sw.toml')->not->toContain('57400');
});

test('a model name from a device cannot drive the terminal', function (): void {
    $access = $this->createStub(GraphOperatorAccess::class);
    $access->method('administrator')->willReturn($this->operator);
    $command = new Commands\GraphSourceStatusCommand(new AdministerGraph($access, $this->graph, $this->createStub(AuditTrail::class)));
    $tester = new CommandTester(new Command(null, $command));
    $tester->execute(['name' => 'sw'], ['decorated' => true]);

    expect($tester->getDisplay())->toContain('openconfig-interfaces\u001b[31m<error>')->not->toContain("\e");
});

test('invalid input exits 2 without asking the daemon', function (string $class, array $input): void {
    [$code, $document] = $this->invoke($class, $input);

    expect($code)->toBe(2)
        ->and($document['error']['status'])->toBe('INVALID_ARGUMENT')
        ->and($this->graph->calls)->toBe([]);
})->with([
    [Commands\GraphScopeCreateCommand::class, ['--name' => 'x']],
    [Commands\GraphScopeCreateCommand::class, ['--name' => 'x', '--kind' => 'site', '--parent' => 'nope']],
    [Commands\GraphScopeMoveCommand::class, ['scope' => GraphFixtures::SCOPE]],
    [Commands\GraphSourceUpsertCommand::class, ['--name' => 'sw', '--connector' => 'gnmi', '--scope' => GraphFixtures::SCOPE, '--endpoint' => 'e', '--credential-ref' => 'file:c', '--setting' => ['novalue']]],
    [Commands\GraphScopeCreateCommand::class, ['--name' => 'x', '--kind' => 'site', '--idempotency-key' => '']],
]);

test('a refused operator reaches nothing and is audited', function (): void {
    $this->operator = null;
    [$code, $document] = $this->invoke(Commands\GraphStatusCommand::class);

    expect($code)->toBe(1)
        ->and($document['error']['status'])->toBe('PERMISSION_DENIED')
        ->and($this->graph->calls)->toBe([])
        ->and($this->audit[0]->decision)->toBe(AuditEvent::DENIED);
});

test('a daemon failure is a non-zero exit with its status, and is audited', function (): void {
    $this->graph->failure = new GraphAborted('the revision changed');
    [$code, $document] = $this->invoke(Commands\GraphScopeCreateCommand::class, ['--name' => 'lab', '--kind' => 'site']);

    expect($code)->toBe(1)
        ->and($document)->toBe(['error' => ['status' => 'ABORTED', 'message' => 'the revision changed']])
        ->and($this->audit[0]->outcome)->toBe(AuditEvent::FAILED);
});
