<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Application\Command\ResetSecondFactor;
use Kadupul\IdentityAccess\Application\Command\RotateSecondFactorKey;
use Kadupul\IdentityAccess\Application\Command\SetSecondFactorPolicy;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Crypto\SodiumSecretCipher;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\TwoFactorKeyCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\TwoFactorPolicyCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\TwoFactorResetCommand;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** The operator commands: key creation and rotation, administrator reset and enrolment policy. */
abstract class TwoFactorCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected const int NOW = 1_800_000_000;

    /** @var list<AuditEvent> */
    protected array $audit = [];

    protected string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/two-factor-command-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    protected function reset(TwoFactorCredentials $credentials, int ...$realms): CommandTester
    {
        return new CommandTester(new Command(null, new TwoFactorResetCommand($this->access(...$realms), new ResetSecondFactor($credentials))));
    }

    protected function policy(TwoFactorPolicies $policies, int ...$realms): CommandTester
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));

        return new CommandTester(new Command(null, new TwoFactorPolicyCommand($this->access(...($realms === [] ? [8, 1] : $realms)), new SetSecondFactorPolicy($policies, $clock))));
    }

    protected function access(int ...$realms): UserCommandAccess
    {
        $db = $this->operatorDatabase(...$realms);
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });

        return new UserCommandAccess(new CliConsoleAccess($db, $db), $this->createStub(CollectorTopology::class), $trail);
    }

    /** @return list<array{string, string}> */
    protected function auditLog(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->decision === AuditEvent::DENIED ? AuditEvent::DENIED : $event->outcome, $event->action], $this->audit);
    }
}

pest()->extend(TwoFactorCommandFixture::class);

test('reset needs user management and is audited', function (): void {
    $credentials = $this->createMock(TwoFactorCredentials::class);
    $credentials->expects(self::once())->method('reset')->with(5);

    expect($this->reset($credentials, 8)->execute(['user-id' => '5']))->toBe(Command::FAILURE, 'console access alone is not enough');
    expect($this->auditLog())->toBe([[AuditEvent::DENIED, 'user.two-factor.reset']]);

    $this->audit = [];
    $tester = $this->reset($credentials, 8, 1);
    expect($tester->execute(['user-id' => '0']))->toBe(Command::INVALID);
    expect($tester->execute(['user-id' => '5', '--as' => 'admin']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('Account 5 enrols a second factor again');
    expect($this->auditLog())->toBe([[AuditEvent::SUCCEEDED, 'user.two-factor.reset']]);
    expect($this->audit[0]->targetId)->toBe('local:5');
});

test('the policy command fixes a deadline and refuses an unknown group', function (): void {
    $policies = $this->createMock(TwoFactorPolicies::class);
    $policies->method('siteDeadline')->willReturn(null);
    $policies->expects(self::once())->method('setSiteDeadline')->with(self::NOW + 14 * 86400);
    $policies->method('groupDeadline')->willReturn(null);
    $policies->method('setGroupDeadline')->willReturnCallback(static fn(int $group): bool => $group === 3);
    $tester = $this->policy($policies);

    foreach ([[], ['--site' => true, '--group' => '3', '--state' => 'on'], ['--site' => true, '--state' => 'maybe'], ['--site' => true, '--state' => 'on', '--grace-days' => '366'], ['--group' => '0', '--state' => 'on']] as $invalid) {
        expect($tester->execute($invalid))->toBe(Command::INVALID, json_encode($invalid, JSON_THROW_ON_ERROR));
    }
    expect($this->audit)->toBe([]);

    expect($tester->execute(['--site' => true, '--state' => 'on', '--grace-days' => '14']))->toBe(Command::SUCCESS);
    expect($tester->execute(['--group' => '9', '--state' => 'on']))->toBe(Command::FAILURE);
    expect($tester->execute(['--group' => '3', '--state' => 'on']))->toBe(Command::SUCCESS);
    expect($this->auditLog())->toBe([[AuditEvent::SUCCEEDED, 'user.two-factor.policy'], [AuditEvent::FAILED, 'user.two-factor.policy'], [AuditEvent::SUCCEEDED, 'user.two-factor.policy']]);
    expect(array_map(static fn(AuditEvent $event): string => $event->targetId, $this->audit))->toBe(['local:site', 'local:group:9', 'local:group:3']);
});

test('a failed reset is reported and audited as failed', function (): void {
    $credentials = $this->createStub(TwoFactorCredentials::class);
    $credentials->method('reset')->willThrowException(new \RuntimeException('database unavailable'));
    $tester = $this->reset($credentials, 8, 1);

    expect($tester->execute(['user-id' => '5']))->toBe(Command::FAILURE);
    expect($tester->getDisplay())->toContain('The second factor could not be reset.');
    self::assertStringNotContainsString('database unavailable', $tester->getDisplay());
    expect($this->auditLog())->toBe([[AuditEvent::FAILED, 'user.two-factor.reset']]);
});

test('the policy command needs user management and can turn a policy off', function (): void {
    $policies = $this->createMock(TwoFactorPolicies::class);
    $policies->method('siteDeadline')->willReturn(self::NOW);
    $policies->expects(self::once())->method('setSiteDeadline')->with(null);

    $denied = $this->policy($policies, 8);
    expect($denied->execute(['--site' => true, '--state' => 'off']))->toBe(Command::FAILURE);
    expect($denied->getDisplay())->toContain('User management access denied.');
    expect($this->auditLog())->toBe([[AuditEvent::DENIED, 'user.two-factor.policy']]);

    $this->audit = [];
    $tester = $this->policy($policies);
    expect($tester->execute(['--site' => true, '--state' => 'off']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('Enrolment is no longer required by this policy.');
    expect($this->auditLog())->toBe([[AuditEvent::SUCCEEDED, 'user.two-factor.policy']]);
});

test('the key command warns only when it runs as root', function (): void {
    foreach ([[0, true], [33, false]] as [$user, $warned]) {
        $file = new TwoFactorKeyFile($this->directory . '/' . $user . '/two-factor.key', dirname(__DIR__, 3));
        $rotate = new RotateSecondFactorKey($file, $this->createStub(TwoFactorCredentials::class), new SodiumSecretCipher($file));
        $tester = new CommandTester(new Command(null, new TwoFactorKeyCommand($file, $rotate, $user)));

        expect($tester->execute(['action' => 'generate']))->toBe(Command::SUCCESS);
        expect(str_contains($tester->getDisplay(), 'Running as root'))->toBe($warned, 'effective user ' . $user);
        expect($tester->getDisplay())->toContain('Created the second-factor key');
    }
});

test('the key command creates rotates and resumes', function (): void {
    $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', dirname(__DIR__, 3));
    $cipher = new SodiumSecretCipher($file);
    $stored = [];
    $credentials = $this->createStub(TwoFactorCredentials::class);
    $credentials->method('secretsAfter')->willReturnCallback(static function (int $after, int $limit) use (&$stored): array {
        $rows = [];
        foreach ($stored as $userId => $ciphertext) {
            if ($userId > $after && count($rows) < $limit) {
                $rows[] = ['userId' => $userId, 'ciphertext' => $ciphertext];
            }
        }

        return $rows;
    });
    $credentials->method('replaceCiphertext')->willReturnCallback(static function (int $userId, string $old, string $new) use (&$stored): bool {
        if (($stored[$userId] ?? null) !== $old) {
            return false;
        }
        $stored[$userId] = $new;

        return true;
    });
    $tester = new CommandTester(new Command(null, new TwoFactorKeyCommand($file, new RotateSecondFactorKey($file, $credentials, $cipher))));

    expect($tester->execute(['action' => 'status']))->toBe(Command::FAILURE, 'no key yet');
    expect($tester->execute(['action' => 'generate']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('Created the second-factor key');
    expect($tester->execute(['action' => 'generate']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('already exists');
    $stored = [1 => $cipher->encrypt('secret-one-twenty-by', 1), 2 => $cipher->encrypt('secret-two-twenty-by', 2)];

    expect($tester->execute(['action' => 'rotate', '--limit' => '1']))->toBe(Command::FAILURE);
    expect($tester->getDisplay())->toContain('Re-encrypted 1 secrets and stopped');
    expect($tester->execute(['action' => 'status']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('rotation in progress');
    expect($tester->execute(['action' => 'rotate']))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toContain('Re-encrypted 1 secrets;');
    self::assertFileDoesNotExist($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);
    $file->reload();
    expect($cipher->decrypt($stored[1], 1))->toBe('secret-one-twenty-by');
    expect($cipher->decrypt($stored[2], 2))->toBe('secret-two-twenty-by');
    expect($tester->execute(['action' => 'rotate', '--limit' => '-1']))->toBe(Command::INVALID);
    expect($tester->execute(['action' => 'remove']))->toBe(Command::INVALID);
});
