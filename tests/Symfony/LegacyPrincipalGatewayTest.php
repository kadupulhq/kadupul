<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Domain\SelectionPartlyChanged;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyUserAdminGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyUserGroupGateway;
use Kadupul\Tests\Fixtures\RecordedIdentityWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class LegacyPrincipalGatewayTest extends TestCase
{
    use RecordedIdentityWorker;

    private const array REVISIONS = [7 => 'a', 42 => 'b', 43 => 'c'];
    private const array REJECTIONS = ['user_admin' => UserAdminRejected::class, 'user_group' => UserGroupRejected::class];

    /** Each record of a selection has its own audit event, and a skipped one is denied. */
    public function testABulkActionIsAuditedForEveryRecord(): void
    {
        $skipped = [['id' => 7, 'name' => 'operator', 'message' => 'You are not allowed to disable the current login account.']];
        $this->answer = ['status' => 'ok', 'skipped' => $skipped];
        self::assertSame($skipped, new LegacyUserAdminGateway($this->worker())->apply(7, 'disable', self::REVISIONS));
        self::assertSame([
            ['user_admin.disable', '7', AuditEvent::DENIED],
            ['user_admin.disable', '42', AuditEvent::SUCCEEDED],
            ['user_admin.disable', '43', AuditEvent::SUCCEEDED],
        ], $this->events);

        $this->events = [];
        $this->answer = ['status' => 'ok'];
        new LegacyUserGroupGateway($this->worker())->apply(7, 'delete', [5 => 'a', 6 => 'b']);
        self::assertSame([['user_group.delete', '5', AuditEvent::SUCCEEDED], ['user_group.delete', '6', AuditEvent::SUCCEEDED]], $this->events);
    }

    public function testABulkActionThatDoesNotSucceedIsAuditedForEveryRecord(): void
    {
        foreach (['rejected' => [EditRejected::class, AuditEvent::DENIED], 'failed' => [\RuntimeException::class, AuditEvent::FAILED]] as $status => [$error, $outcome]) {
            $this->events = [];
            $this->answer = ['status' => $status];
            try {
                new LegacyUserAdminGateway($this->worker())->apply(7, 'batch-copy', self::REVISIONS);
                self::fail($status . ' was accepted.');
            } catch (\Throwable $caught) {
                self::assertInstanceOf($error, $caught);
            }
            self::assertSame([['user_admin.batch_copy', '7', $outcome], ['user_admin.batch_copy', '42', $outcome], ['user_admin.batch_copy', '43', $outcome]], $this->events);
        }
    }

    /** The records changed before a bulk action stopped are not audited as failed, and the page can name them. */
    public function testAStoppedBulkActionIsAuditedByWhatItDid(): void
    {
        $skipped = [['id' => 7, 'name' => 'operator', 'message' => 'You are not allowed to delete the current login account.']];
        foreach (['failed' => [\RuntimeException::class, AuditEvent::FAILED], 'rejected' => [EditRejected::class, AuditEvent::DENIED]] as $status => [$reason, $outcome]) {
            $this->events = [];
            $this->answer = ['status' => $status, 'changed' => [42], 'skipped' => $skipped];
            try {
                new LegacyUserAdminGateway($this->worker())->apply(7, 'delete', self::REVISIONS);
                self::fail($status . ' was accepted.');
            } catch (SelectionPartlyChanged $stopped) {
                self::assertSame([[42], $skipped], [$stopped->changed, $stopped->skipped]);
                self::assertInstanceOf($reason, $stopped->reason);
            }
            self::assertSame([['user_admin.delete', '7', AuditEvent::DENIED], ['user_admin.delete', '42', AuditEvent::SUCCEEDED], ['user_admin.delete', '43', $outcome]], $this->events);
        }

        $this->events = [];
        $this->answer = ['status' => 'failed', 'changed' => [5], 'skipped' => []];
        try {
            new LegacyUserGroupGateway($this->worker())->apply(7, 'disable', [5 => 'a', 6 => 'b']);
            self::fail('A stopped action was accepted.');
        } catch (SelectionPartlyChanged) {
        }
        self::assertSame([['user_group.disable', '5', AuditEvent::SUCCEEDED], ['user_group.disable', '6', AuditEvent::FAILED]], $this->events);
    }

    /** @return iterable<string, array{string, \Closure(UserAdminGateway|UserGroupGateway): mixed, string, string, array<string, mixed>}> kind, write, audited action, worker action, payload */
    public static function writes(): iterable
    {
        foreach (array_keys(self::REJECTIONS) as $kind) {
            yield $kind . ' realms' => [$kind, static fn($gateway) => $gateway->saveRealms(1, 7, [8, 20], 'rev'), 'save_realms', 'save_realms', ['id' => 7, 'realm_ids' => [8, 20], 'expected_revision' => 'rev']];
            yield $kind . ' settings' => [$kind, static fn($gateway) => $gateway->saveSettings(1, 7, ['a' => 'b'], 'rev'), 'save_settings', 'save_settings', ['id' => 7, 'settings' => ['a' => 'b'], 'expected_revision' => 'rev']];
            yield $kind . ' policy' => [$kind, static fn($gateway) => $gateway->updatePolicy(1, 7, 'policy_trees', 2, 'rev'), 'update_policy', 'update_policy',
                ['id' => 7, 'policy_column' => 'policy_trees', 'policy_value' => 2, 'expected_revision' => 'rev']];
            $membership = $kind === 'user_admin' ? 'groups' : 'members';
            yield $kind . ' membership' => [$kind, static fn($gateway) => $gateway->changePermissions(1, 7, $membership, 'remove', [3, 4], 'rev'), 'change_permissions', 'change_permissions',
                ['id' => 7, 'perm_kind' => $membership, 'operation' => 'remove', 'item_ids' => [3, 4], 'expected_revision' => 'rev']];
            yield $kind . ' plugin form' => [$kind, static fn($gateway) => $gateway->submitPluginForm(1, 7, ['tab' => 'probe'], ['a' => '1']), 'plugin_save', 'plugin_save', ['id' => 7, 'query' => ['tab' => 'probe'], 'post' => ['a' => '1']]];
        }
        $user = ['username' => 'operator', 'full_name' => str_repeat('é', 100), 'email_address' => ''];
        yield 'user general' => ['user_admin', static fn($gateway) => $gateway->saveGeneral(1, 7, $user + ['realm' => 0], 'rev'), 'save_general', 'save_general', ['id' => 7, 'data' => $user + ['realm' => 0], 'expected_revision' => 'rev']];
        $group = ['name' => 'Operators', 'description' => str_repeat('é', 255)];
        yield 'user group general' => ['user_group', static fn($gateway) => $gateway->saveGeneral(1, 7, $group, 'rev'), 'save_general', 'save_general', ['id' => 7, 'data' => $group, 'expected_revision' => 'rev']];
    }

    /**
     * @param \Closure(UserAdminGateway|UserGroupGateway): mixed $write
     * @param array<string, mixed> $payload
     */
    #[DataProvider('writes')]
    public function testAWriteIsOneAuditedCommandOnTheMainDatabase(string $kind, \Closure $write, string $audited, string $action, array $payload): void
    {
        $this->answer['saved_id'] = 7;
        $write($this->gateway($kind));

        self::assertSame([['actor' => 1, 'action' => $action, 'database' => 'main', 'payload' => $payload]], $this->given());
        self::assertSame([[$kind . '.' . $audited, '7', AuditEvent::SUCCEEDED]], $this->events);
        self::assertSame([[1, AuditEvent::ALLOWED]], $this->decisions);
    }

    /** A new record is audited under the id it was saved with, and before that it has none. */
    public function testANewRecordIsAuditedUnderItsOwnId(): void
    {
        $this->answer['saved_id'] = 15;
        self::assertSame(15, $this->gateway('user_admin')->saveGeneral(1, 0, ['username' => 'operator'], null));
        self::assertSame(15, $this->gateway('user_group')->saveGeneral(1, 0, ['name' => 'Operators'], null));
        $this->gateway('user_admin')->submitPluginForm(1, 0, [], []);
        $this->answer = ['status' => 'rejected'];
        foreach ([['user_admin', ['username' => 'operator']], ['user_group', ['name' => 'Operators']]] as [$kind, $data]) {
            self::assertInstanceOf(self::REJECTIONS[$kind], $this->failure(fn() => $this->gateway($kind)->saveGeneral(1, 0, $data, null)));
        }

        self::assertSame([
            ['user_admin.create', '15', AuditEvent::SUCCEEDED],
            ['user_group.create', '15', AuditEvent::SUCCEEDED],
            ['user_admin.plugin_save', '15', AuditEvent::SUCCEEDED],
            ['user_admin.create', 'new', AuditEvent::DENIED],
            ['user_group.create', 'new', AuditEvent::DENIED],
        ], $this->events);
        // The fields that the form left out reach the worker as empty values.
        self::assertSame(['username' => 'operator', 'full_name' => '', 'email_address' => ''], $this->commands[0]['payload']['data']);
        self::assertSame(['name' => 'Operators', 'description' => ''], $this->commands[1]['payload']['data']);
    }

    /** @return iterable<string, array{string, mixed}> kind, saved id */
    public static function unidentifiedSaves(): iterable
    {
        foreach (array_keys(self::REJECTIONS) as $kind) {
            foreach (['missing' => null, 'zero' => 0, 'text' => '7'] as $case => $savedId) {
                yield $kind . ' ' . $case => [$kind, $savedId];
            }
        }
    }

    #[DataProvider('unidentifiedSaves')]
    public function testASaveThatNamesNoRecordIsNotASuccess(string $kind, mixed $savedId): void
    {
        $this->answer['saved_id'] = $savedId;
        $error = $this->failure(fn() => $this->gateway($kind)->saveGeneral(1, 7, ['username' => 'operator', 'name' => 'Operators'], 'rev'));
        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertStringEndsWith('save did not return a valid identifier.', $error->getMessage());
    }

    /** @return iterable<string, array{string, \Closure(UserAdminGateway|UserGroupGateway): mixed, string, ?string, array<string, int|string>}> kind, call, message, field, parameters */
    public static function invalidRequests(): iterable
    {
        foreach (['empty' => '', 'blank' => ' ', 'too long' => str_repeat('a', 51), 'markup' => 'a<b', 'array' => ['a']] as $case => $name) {
            yield 'user name ' . $case => ['user_admin', static fn($gateway) => $gateway->saveGeneral(1, 7, ['username' => $name], 'rev'), 'Enter a valid User Name (1-%max% allowed characters).', 'username', ['%max%' => 50]];
        }
        foreach (['empty' => '', 'blank' => ' ', 'too long' => str_repeat('a', 21), 'markup' => 'a<b', 'array' => ['a']] as $case => $name) {
            yield 'group name ' . $case => ['user_group', static fn($gateway) => $gateway->saveGeneral(1, 7, ['name' => $name], 'rev'), 'Enter a valid Group Name (1-%max% allowed characters).', 'name', ['%max%' => 20]];
        }
        foreach ([
            'long full name' => [['full_name' => str_repeat('é', 101)], 'Full Name must not exceed %max% characters.', 'full_name', ['%max%' => 100]],
            'long address' => [['email_address' => str_repeat('a', 129)], 'Email Address must not exceed %max% characters.', 'email_address', ['%max%' => 128]],
            'malformed address' => [['email_address' => 'operator'], 'Enter a valid Email Address.', 'email_address', []],
        ] as $case => [$data, $message, $field, $parameters]) {
            yield $case => ['user_admin', static fn($gateway) => $gateway->saveGeneral(1, 7, ['username' => 'operator'] + $data, 'rev'), $message, $field, $parameters];
        }
        yield 'long description' => ['user_group', static fn($gateway) => $gateway->saveGeneral(1, 7, ['name' => 'Operators', 'description' => str_repeat('é', 256)], 'rev'),
            'Group Description must not exceed %max% characters.', 'description', ['%max%' => 255]];
        foreach (['blank' => ' ', 'no room for the number' => str_repeat('a', 19), 'markup' => 'a<b'] as $case => $prefix) {
            yield 'copied group name ' . $case => ['user_group', static fn($gateway) => $gateway->apply(1, 'copy', [5 => 'a'], $prefix),
                'The copied Group Name must not exceed 20 characters, including the numeric suffix.', 'group_prefix', []];
        }

        $many = range(1, 101);
        foreach (['user_admin' => ['members', 'Invalid User selection.'], 'user_group' => ['groups', 'Invalid User Group selection.']] as $kind => [$foreignMembership, $selection]) {
            foreach (['column' => ['password', 1], 'value' => ['policy_graphs', 3]] as $case => [$column, $value]) {
                yield $kind . ' policy ' . $case => [$kind, static fn($gateway) => $gateway->updatePolicy(1, 7, $column, $value, 'rev'), 'Select a valid default policy.', null, []];
            }
            foreach (['kind' => [$foreignMembership, 'add', [3]], 'operation' => ['graphs', 'toggle', [3]], 'no items' => ['graphs', 'add', []], 'too many items' => ['graphs', 'add', $many]] as $case => [$permission, $operation, $items]) {
                yield $kind . ' permission ' . $case => [$kind, static fn($gateway) => $gateway->changePermissions(1, 7, $permission, $operation, $items, 'rev'), 'Select between 1 and %max% items.', null, ['%max%' => 100]];
            }
            foreach (['operation' => ['promote', [7]], 'empty' => ['delete', []], 'too large' => ['delete', $many]] as $case => [$operation, $ids]) {
                yield $kind . ' selection ' . $case => [$kind, static fn($gateway) => $gateway->select(1, $operation, $ids), $selection, null, []];
                yield $kind . ' action ' . $case => [$kind, static fn($gateway) => $gateway->apply(1, $operation, array_fill_keys($ids, 'a')), $selection, null, []];
            }
        }
        yield 'copy selection of two users' => ['user_admin', static fn($gateway) => $gateway->select(1, 'copy', [7, 8]), 'Select a single User to copy.', null, []];
        yield 'copy of two users' => ['user_admin', static fn($gateway) => $gateway->apply(1, 'copy', [7 => 'a', 8 => 'b']), 'Select a single User to copy.', null, []];
    }

    /**
     * @param \Closure(UserAdminGateway|UserGroupGateway): mixed $call
     * @param array<string, int|string> $parameters
     */
    #[DataProvider('invalidRequests')]
    public function testAnInvalidRequestNeverReachesTheWorker(string $kind, \Closure $call, string $message, ?string $field, array $parameters): void
    {
        $error = $this->failure(fn() => $call($this->gateway($kind)));
        self::assertInstanceOf(self::REJECTIONS[$kind], $error);
        self::assertSame([$message, $field, $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        self::assertSame([], $this->commands);
        self::assertSame([], $this->events);
    }

    /** @return iterable<string, array{string, array<string, mixed>, class-string<\Throwable>, string, string}> kind, answer, error, message, outcome */
    public static function unsuccessfulAnswers(): iterable
    {
        foreach ([
            'user_admin' => ['User', UserAdminNotFound::class, UserAdminConflict::class, UserAdminRejected::class, 'User administration worker failed.'],
            'user_group' => ['User Group', UserGroupNotFound::class, UserGroupConflict::class, UserGroupRejected::class, 'User Group administration worker failed.'],
        ] as $kind => [$name, $notFound, $conflict, $rejected, $failed]) {
            yield $kind . ' not found' => [$kind, ['status' => 'not_found'], $notFound, $name . ' not found.', AuditEvent::DENIED];
            yield $kind . ' conflict' => [$kind, ['status' => 'conflict', 'message' => ''], $conflict, 'The ' . $name . ' changed since you opened this page. Reload before retrying.', AuditEvent::DENIED];
            yield $kind . ' rejected' => [$kind, ['status' => 'rejected', 'message' => ['x']], $rejected, 'Invalid ' . $name . ' request.', AuditEvent::DENIED];
            yield $kind . ' rejected with a reason' => [$kind, ['status' => 'rejected', 'message' => 'Own account.'], $rejected, 'Own account.', AuditEvent::DENIED];
            yield $kind . ' failed' => [$kind, ['status' => 'failed', 'message' => 'private detail'], \RuntimeException::class, $failed, AuditEvent::FAILED];
            yield $kind . ' without a status' => [$kind, [], \RuntimeException::class, $failed, AuditEvent::FAILED];
            yield $kind . ' with a malformed status' => [$kind, ['status' => ['ok']], \RuntimeException::class, $failed, AuditEvent::FAILED];
        }
    }

    /**
     * @param array<string, mixed> $answer
     * @param class-string<\Throwable> $error
     */
    #[DataProvider('unsuccessfulAnswers')]
    public function testAnAnswerOtherThanSuccessIsAnErrorAndAuditedAsOne(string $kind, array $answer, string $error, string $message, string $outcome): void
    {
        $this->answer = $answer;
        $caught = $this->failure(fn() => $this->gateway($kind)->saveRealms(1, 7, [8], 'rev'));
        self::assertInstanceOf($error, $caught);
        self::assertSame($message, $caught->getMessage());
        self::assertSame([[$kind . '.save_realms', '7', $outcome]], $this->events);

        // The same answer to a read is the same error, and a read is not audited.
        self::assertInstanceOf($error, $this->failure(fn() => $this->gateway($kind)->find(1, 7)));
        self::assertCount(1, $this->events);
    }

    /** A process that ends badly after it reported success may not have finished its write. */
    public function testASuccessfulStatusOfAFailedProcessIsAnError(): void
    {
        $this->processOk = false;
        self::assertInstanceOf(\RuntimeException::class, $this->failure(fn() => $this->gateway('user_admin')->saveRealms(1, 7, [8], 'rev')));
        self::assertSame([['user_admin.save_realms', '7', AuditEvent::FAILED]], $this->events);
    }

    public function testARejectionNamesItsFieldAndItsWellFormedParameters(): void
    {
        $this->answer = ['status' => 'rejected', 'message' => 'Use %max% of %name%.', 'field' => 'username', 'parameters' => ['%max%' => 50, '%name%' => 'x', '%list%' => ['x'], 3 => 'y']];
        foreach (self::REJECTIONS as $kind => $rejection) {
            $error = $this->failure(fn() => $this->gateway($kind)->saveRealms(1, 7, [8], 'rev'));
            self::assertInstanceOf($rejection, $error);
            self::assertSame(['username', ['%max%' => 50, '%name%' => 'x']], [$error->field, $error->parameters]);
        }
    }

    /** An audit trail that cannot be written does not turn a finished write into a failed one. */
    public function testAWriteStandsWhenTheAuditTrailIsUnavailable(): void
    {
        $this->auditAvailable = false;
        $this->gateway('user_group')->saveRealms(1, 7, [8], 'rev');
        self::assertCount(1, $this->commands);
        self::assertSame([], $this->events);
    }

    /** A read uses the web connection, is given no session and is not audited. */
    public function testReadsStayOnTheWebConnection(): void
    {
        $this->browserRequest();
        $this->answer += ['id' => 7];
        foreach (array_keys(self::REJECTIONS) as $kind) {
            $this->commands = [];
            self::assertSame(['status' => 'ok', 'id' => 7], $this->gateway($kind)->find(1, 7, 'permsg', ['page' => 2]));
            $this->gateway($kind)->select(1, 'delete', [7, 8]);
            self::assertSame([
                ['actor' => 1, 'action' => 'find', 'database' => 'web', 'payload' => ['id' => 7, 'tab' => 'permsg', 'filters' => ['page' => 2]]],
                ['actor' => 1, 'action' => 'select', 'database' => 'web', 'payload' => ['operation' => 'delete', 'ids' => [7, 8]]],
            ], $this->given());
            self::assertSame([], array_filter(array_column($this->commands, 'session_id')));
        }
        self::assertSame([], $this->events);
    }

    /** Only complete records can be confirmed: without its id or its revision, one could not be checked again. */
    public function testMalformedPartsOfASelectionAreLeftOut(): void
    {
        $this->answer += [
            'items' => [['id' => 7, 'name' => 'operator', 'revision' => 'a'], ['id' => 8, 'name' => ['x'], 'revision' => 'b'], ['id' => '9', 'name' => 'text id', 'revision' => 'c'], ['id' => 10, 'name' => 'no revision'], 'x'],
            'realms' => [0 => 'Local', '3' => 'LDAP', 'x' => 'Text', 4 => ['x']],
            'template_users' => [4 => 'guest', 'x' => 'Text', 5 => null],
        ];
        $items = [['id' => 7, 'name' => 'operator', 'revision' => 'a'], ['id' => 8, 'name' => '', 'revision' => 'b']];
        self::assertSame(['items' => $items, 'realms' => [0 => 'Local', 3 => 'LDAP'], 'template_users' => [4 => 'guest']], $this->gateway('user_admin')->select(1, 'copy', [7]));
        self::assertSame($items, $this->gateway('user_group')->select(1, 'copy', [7, 8]));

        $this->answer = ['status' => 'ok', 'items' => 'x', 'realms' => 'x', 'template_users' => 'x'];
        self::assertSame(['items' => [], 'realms' => [], 'template_users' => []], $this->gateway('user_admin')->select(1, 'delete', [7]));
        self::assertSame([], $this->gateway('user_group')->select(1, 'delete', [7]));
    }

    /** A signed-out administrator cannot save what would change the session: the worker is not started. */
    public function testASessionWriteOfABrowserWithoutASessionIsRefused(): void
    {
        $this->browserRequest();
        foreach (['save_settings' => static fn($gateway) => $gateway->saveSettings(1, 7, ['a' => 'b'], 'rev'), 'save_general' => static fn($gateway) => $gateway->saveGeneral(1, 7, ['username' => 'operator'], 'rev')] as $action => $write) {
            $this->events = [];
            $error = $this->failure(fn() => $write($this->gateway('user_admin')));
            self::assertInstanceOf(\RuntimeException::class, $error);
            self::assertSame('Administrator session is unavailable.', $error->getMessage());
            self::assertSame([['user_admin.' . $action, '7', AuditEvent::FAILED]], $this->events);
        }
        self::assertSame([], $this->commands);

        // The other writes change no session, so they are not given one.
        $this->gateway('user_admin')->saveRealms(1, 7, [8], 'rev');
        self::assertSame(['', ''], [$this->commands[0]['session_id'], $this->commands[0]['session_path']]);
        $this->gateway('user_group')->saveSettings(1, 7, ['a' => 'b'], 'rev');
        self::assertSame(['script', 'actor', 'action', 'database', 'payload'], array_keys($this->commands[1]));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASessionWriteIsGivenTheAdministratorsOwnSession(): void
    {
        $session = $this->browserSession(static function (): void {
            $_SESSION['sess_user_id'] = 1;
        });
        $this->gateway('user_admin')->saveSettings(1, 7, ['a' => 'b'], 'rev');
        self::assertSame([$session, session_save_path()], [$this->commands[0]['session_id'], $this->commands[0]['session_path']]);
        self::assertSame(['REMOTE_ADDR' => '192.0.2.7', 'HTTP_USER_AGENT' => 'Probe', 'HTTPS' => 'on'], $this->commands[0]['server']);

        // The session of another account is refused, not used.
        self::assertInstanceOf(\RuntimeException::class, $this->failure(fn() => $this->gateway('user_admin')->saveSettings(2, 7, ['a' => 'b'], 'rev')));
        self::assertCount(1, $this->commands);
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    private function gateway(string $kind): UserAdminGateway|UserGroupGateway
    {
        return $kind === 'user_admin' ? new LegacyUserAdminGateway($this->worker()) : new LegacyUserGroupGateway($this->worker());
    }

    /** @return list<array<string, mixed>> what every command has, whichever worker it was for */
    private function given(): array
    {
        return array_map(static fn(array $command): array => array_intersect_key($command, ['actor' => 1, 'action' => 1, 'database' => 1, 'payload' => 1]), $this->commands);
    }
}
