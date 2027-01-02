<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\GraphGrants;

use Kadupul\IdentityAccess\Application\Port\GraphGrantStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\GraphOperatorAccess;
use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;
use Kadupul\Tests\IdentityAccess\NativeFirewallTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

// The grant table, the effective grants it yields and the operator commands, on MariaDB.

const SCOPE = 'ks_00000000000000000000000001';
const OTHER = 'ks_00000000000000000000000002';

abstract class GraphGrantFixture extends NativeFirewallTestCase
{
    protected const array TABLES = [...parent::TABLES, 'kadupul_graph_grant'];

    /** @var list<AuditEvent> */
    protected array $audit = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => 1]);
        $this->addUser(2, 'reader', [8, 31]);
        $this->database->insert('user_auth_group', ['id' => 4, 'name' => 'net', 'enabled' => 'on']);
        $this->database->insert('user_auth_group_members', ['group_id' => 4, 'user_id' => 2]);
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });
        $this->container->set(AuditTrail::class, $trail);
    }

    protected function store(): GraphGrantStore
    {
        return $this->container->get(GraphGrantStore::class);
    }

    protected function generation(int $userId): int
    {
        return (int) $this->database->fetchOne('SELECT reset_perms FROM user_auth WHERE id = ?', [$userId]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, array<string, mixed>}
     */
    protected function command(string $name, array $input): array
    {
        $tester = new CommandTester((new Application($this->kernel))->find($name));
        $code = $tester->execute($input + ['--json' => true]);

        return [$code, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)];
    }
}

uses(GraphGrantFixture::class);

test('effective grants are the account grants and those of its enabled groups, each once', function (): void {
    $store = $this->store();
    $store->add(new GraphGrant(GraphPrincipalType::User, 2, SCOPE, false, true), 1, 100);
    $store->add(new GraphGrant(GraphPrincipalType::Group, 4, SCOPE, false, true), 1, 100);
    $store->add(new GraphGrant(GraphPrincipalType::Group, 4, OTHER, true, false), 1, 100);
    $store->add(new GraphGrant(GraphPrincipalType::User, 1, OTHER, false, true), 1, 100);

    expect($store->effective(2)['grants'] ?? null)->toBe([
        ['scope' => SCOPE, 'deny' => false, 'inherit' => true],
        ['scope' => OTHER, 'deny' => true, 'inherit' => false],
    ]);

    $this->database->update('user_auth_group', ['enabled' => ''], ['id' => 4]);
    expect($store->effective(2)['grants'] ?? null)->toBe([['scope' => SCOPE, 'deny' => false, 'inherit' => true]]);

    $this->database->update('user_auth', ['enabled' => ''], ['id' => 2]);
    expect($store->effective(2))->toBeNull()->and($store->effective(99))->toBeNull();
});

test('a locked account has no effective grants', function (): void {
    $store = $this->store();
    $store->add(new GraphGrant(GraphPrincipalType::User, 2, SCOPE, false, true), 1, 100);
    expect($store->effective(2))->not->toBeNull();

    $this->database->update('user_auth', ['locked' => 'on'], ['id' => 2]);

    expect($store->effective(2))->toBeNull();
});

test('a change advances the generation of every account it reaches, and no other', function (): void {
    $store = $this->store();
    $group = new GraphGrant(GraphPrincipalType::Group, 4, SCOPE, false, true);
    [$admin, $reader] = [$this->generation(1), $this->generation(2)];

    $store->add($group, 1, 100);
    expect($this->generation(2))->toBe($reader + 1)->and($this->generation(1))->toBe($admin);
    // A new inherit flag is a change of the same grant.
    $store->add(new GraphGrant(GraphPrincipalType::Group, 4, SCOPE, false, false), 1, 101);
    expect($store->list(GraphPrincipalType::Group, 4, null))->toHaveCount(1)->and($this->generation(2))->toBe($reader + 2);

    expect($store->remove(GraphPrincipalType::Group, 4, SCOPE, true, null))->toBe(0)
        ->and($store->remove(GraphPrincipalType::Group, 4, SCOPE, false, true))->toBe(0)
        ->and($this->generation(2))->toBe($reader + 2)
        ->and($store->remove(GraphPrincipalType::Group, 4, SCOPE, false, null))->toBe(1)
        ->and($this->generation(2))->toBe($reader + 3);
});

test('the grant commands store, list and remove grants and are audited', function (): void {
    [$code, $added] = $this->command('kadupul:graph:grant:add', ['--group' => 'net', '--scope' => SCOPE, '--as' => 'admin']);
    [, $denied] = $this->command('kadupul:graph:grant:add', ['--user' => 'reader', '--scope' => OTHER, '--deny' => true, '--no-inherit' => true, '--as' => 'admin']);
    [, $list] = $this->command('kadupul:graph:grant:list', ['--as' => 'admin']);
    [, $removed] = $this->command('kadupul:graph:grant:remove', ['--group' => 'net', '--scope' => SCOPE, '--as' => 'admin']);

    expect($code)->toBe(0)
        ->and($added['grant'])->toBe(['principalType' => 'group', 'principalId' => 4, 'principalName' => 'net', 'scope' => SCOPE, 'effect' => 'allow', 'inherit' => true])
        ->and($denied['grant']['effect'])->toBe('deny')
        ->and(array_column($list['grants'], 'principalName'))->toEqualCanonicalizing(['net', 'reader'])
        ->and($removed)->toBe(['removed' => 1])
        ->and(array_column($this->audit, 'action'))->toBe(['graph.grant.add', 'graph.grant.add', 'graph.grant.remove'])
        ->and($this->audit[0]->targetId)->toBe(SCOPE . ':group:4:allow')
        ->and($this->audit[0]->actorId)->toBe(1);
});

test('the grant commands refuse an operator without user management', function (): void {
    [$code, $document] = $this->command('kadupul:graph:grant:add', ['--user' => 'reader', '--scope' => SCOPE, '--as' => 'reader']);

    expect($code)->toBe(1)
        ->and($document['error']['message'])->toBe('User management access denied.')
        ->and($this->store()->list(null, null, null))->toBe([])
        ->and($this->audit[0]->decision)->toBe(AuditEvent::DENIED);
});

test('the grant commands refuse what does not name one principal and one scope', function (array $input): void {
    [$code] = $this->command('kadupul:graph:grant:add', $input + ['--as' => 'admin']);

    expect($code)->toBe(1)->and($this->store()->list(null, null, null))->toBe([]);
})->with([
    'no principal' => [['--scope' => SCOPE]],
    'both' => [['--user' => 'reader', '--group' => 'net', '--scope' => SCOPE]],
    'unknown account' => [['--user' => 'nobody', '--scope' => SCOPE]],
    'not a scope' => [['--user' => 'reader', '--scope' => 'ks_1']],
]);

test('graph administration needs the installation realm', function (): void {
    $access = $this->container->get(GraphOperatorAccess::class);

    expect($access->administrator('admin')?->id)->toBe(1)
        ->and($access->administrator('reader'))->toBeNull()
        ->and($access->administrator(''))->toBeNull();
});
