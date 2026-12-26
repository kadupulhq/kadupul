<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Command\CopyUser;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserCopyOutcome;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Kadupul\IdentityAccess\Application\Port\UserCopier;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

trait CopyUserFixture
{
    /** @var list<AuditEvent> */
    private array $events = [];

    /** @var list<string> */
    private array $copies = [];

    /**
     * @param list<string> $existing usernames present before the copy
     * @param bool $copyResult what the legacy copy returns
     * @param bool $createsUser whether a successful copy really leaves the new account behind
     */
    private function useCase(array $existing, bool $copyResult = true, bool $createsUser = true, bool $manage = true, bool $collector = false): CopyUser
    {
        $operator = $this->createStub(ConsoleOperator::class);
        $operator->method('actor')->willReturn(new Actor(3, 'ops'));
        $operator->method('canManageUsers')->willReturn($manage);
        $topology = $this->createStub(CollectorTopology::class);
        $topology->method('isRemoteCollector')->willReturn($collector);
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $copier = new class ($existing, $copyResult, $createsUser, $this->copies) implements UserCopier {
            /** @param list<string> $users @param list<string> $copies */
            public function __construct(private array $users, private bool $result, private bool $creates, private array &$copies) {}

            public function localUserExists(OperatorDatabase $database, string $username): bool
            {
                return in_array($username, $this->users, true);
            }

            public function copy(OperatorDatabase $database, string $template, string $new): bool
            {
                $this->copies[] = $database->name . ':' . $template . '>' . $new;
                if ($this->creates) {
                    $this->users[] = $new;
                }

                return $this->result;
            }
        };

        return new CopyUser(new UserCommandAccess($operator, $topology, $trail), $copier);
    }
}

pest()->use(CopyUserFixture::class);

test('it copies and audits the new account by hash', function (): void {
    $report = ($this->useCase(['tpl']))('tpl', 'new user', false, null, true);

    expect($report->outcome)->toBe(UserCopyOutcome::Copied);
    expect($report->database)->toBe(OperatorDatabase::Local);
    expect($report->dryRun)->toBeFalse();
    expect($this->copies)->toBe(['Local:tpl>new user']);
    expect($this->events[0]->targetId)->toBe('local:' . hash('sha256', 'new user'));
    expect($this->events[0]->outcome)->toBe(AuditEvent::SUCCEEDED);
});

test('a missing template changes nothing', function (): void {
    expect(($this->useCase([]))('tpl', 'new', false, null, true)->outcome)->toBe(UserCopyOutcome::TemplateMissing);
    expect($this->copies)->toBe([]);
    expect($this->events)->toBe([]);
});

test('an existing new user is not overwritten', function (): void {
    expect(($this->useCase(['tpl', 'new']))('tpl', 'new', false, null, true)->outcome)->toBe(UserCopyOutcome::NewUserExists);
    expect($this->copies)->toBe([]);
});

test('a dry run plans without copying or auditing', function (): void {
    expect(($this->useCase(['tpl']))('tpl', 'new', false, null, false)->outcome)->toBe(UserCopyOutcome::Planned);
    expect($this->copies)->toBe([]);
    expect($this->events)->toBe([]);
});

test('a failed copy is reported and audited as failed', function (): void {
    expect(($this->useCase(['tpl'], false, false))('tpl', 'new', false, null, true)->outcome)->toBe(UserCopyOutcome::NotCopied);
    expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('a success without the new account is not a copy', function (): void {
    // The original re-read the account after user_copy() and failed when it was absent.
    expect(($this->useCase(['tpl'], true, false))('tpl', 'new', false, null, true)->outcome)->toBe(UserCopyOutcome::NotCopied);
});

test('a collector copies on the main database unless local', function (): void {
    ($this->useCase(['tpl'], collector: true))('tpl', 'a', false, null, true);
    ($this->useCase(['tpl'], collector: true))('tpl', 'b', true, null, true);

    expect($this->copies)->toBe(['Main:tpl>a', 'Local:tpl>b']);
});

test('without realm1 nothing is read or copied', function (): void {
    try {
        ($this->useCase(['tpl'], manage: false))('tpl', 'new', false, null, true);
        self::fail('The refusal was not raised.');
    } catch (UserManagementDenied) {
    }

    expect($this->copies)->toBe([]);
    expect($this->events[0]->outcome)->toBe(AuditEvent::DENIED);
});
