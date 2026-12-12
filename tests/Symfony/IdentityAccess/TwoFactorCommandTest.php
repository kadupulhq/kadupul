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
final class TwoFactorCommandTest extends TestCase
{
    use ConsoleOperatorDatabase;

    private const int NOW = 1_800_000_000;

    /** @var list<AuditEvent> */
    private array $audit = [];
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/two-factor-command-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testResetNeedsUserManagementAndIsAudited(): void
    {
        $credentials = $this->createMock(TwoFactorCredentials::class);
        $credentials->expects(self::once())->method('reset')->with(5);

        self::assertSame(Command::FAILURE, $this->reset($credentials, 8)->execute(['user-id' => '5']), 'console access alone is not enough');
        self::assertSame([[AuditEvent::DENIED, 'user.two-factor.reset']], $this->auditLog());

        $this->audit = [];
        $tester = $this->reset($credentials, 8, 1);
        self::assertSame(Command::INVALID, $tester->execute(['user-id' => '0']));
        self::assertSame(Command::SUCCESS, $tester->execute(['user-id' => '5', '--as' => 'admin']));
        self::assertStringContainsString('Account 5 enrols a second factor again', $tester->getDisplay());
        self::assertSame([[AuditEvent::SUCCEEDED, 'user.two-factor.reset']], $this->auditLog());
        self::assertSame('local:5', $this->audit[0]->targetId);
    }

    public function testThePolicyCommandFixesADeadlineAndRefusesAnUnknownGroup(): void
    {
        $policies = $this->createMock(TwoFactorPolicies::class);
        $policies->method('siteDeadline')->willReturn(null);
        $policies->expects(self::once())->method('setSiteDeadline')->with(self::NOW + 14 * 86400);
        $policies->method('groupDeadline')->willReturn(null);
        $policies->method('setGroupDeadline')->willReturnCallback(static fn(int $group): bool => $group === 3);
        $tester = $this->policy($policies);

        foreach ([[], ['--site' => true, '--group' => '3', '--state' => 'on'], ['--site' => true, '--state' => 'maybe'], ['--site' => true, '--state' => 'on', '--grace-days' => '366'], ['--group' => '0', '--state' => 'on']] as $invalid) {
            self::assertSame(Command::INVALID, $tester->execute($invalid), json_encode($invalid, JSON_THROW_ON_ERROR));
        }
        self::assertSame([], $this->audit);

        self::assertSame(Command::SUCCESS, $tester->execute(['--site' => true, '--state' => 'on', '--grace-days' => '14']));
        self::assertSame(Command::FAILURE, $tester->execute(['--group' => '9', '--state' => 'on']));
        self::assertSame(Command::SUCCESS, $tester->execute(['--group' => '3', '--state' => 'on']));
        self::assertSame([[AuditEvent::SUCCEEDED, 'user.two-factor.policy'], [AuditEvent::FAILED, 'user.two-factor.policy'], [AuditEvent::SUCCEEDED, 'user.two-factor.policy']], $this->auditLog());
        self::assertSame(['local:site', 'local:group:9', 'local:group:3'], array_map(static fn(AuditEvent $event): string => $event->targetId, $this->audit));
    }

    public function testAFailedResetIsReportedAndAuditedAsFailed(): void
    {
        $credentials = $this->createStub(TwoFactorCredentials::class);
        $credentials->method('reset')->willThrowException(new \RuntimeException('database unavailable'));
        $tester = $this->reset($credentials, 8, 1);

        self::assertSame(Command::FAILURE, $tester->execute(['user-id' => '5']));
        self::assertStringContainsString('The second factor could not be reset.', $tester->getDisplay());
        self::assertStringNotContainsString('database unavailable', $tester->getDisplay());
        self::assertSame([[AuditEvent::FAILED, 'user.two-factor.reset']], $this->auditLog());
    }

    public function testThePolicyCommandNeedsUserManagementAndCanTurnAPolicyOff(): void
    {
        $policies = $this->createMock(TwoFactorPolicies::class);
        $policies->method('siteDeadline')->willReturn(self::NOW);
        $policies->expects(self::once())->method('setSiteDeadline')->with(null);

        $denied = $this->policy($policies, 8);
        self::assertSame(Command::FAILURE, $denied->execute(['--site' => true, '--state' => 'off']));
        self::assertStringContainsString('User management access denied.', $denied->getDisplay());
        self::assertSame([[AuditEvent::DENIED, 'user.two-factor.policy']], $this->auditLog());

        $this->audit = [];
        $tester = $this->policy($policies);
        self::assertSame(Command::SUCCESS, $tester->execute(['--site' => true, '--state' => 'off']));
        self::assertStringContainsString('Enrolment is no longer required by this policy.', $tester->getDisplay());
        self::assertSame([[AuditEvent::SUCCEEDED, 'user.two-factor.policy']], $this->auditLog());
    }

    public function testTheKeyCommandWarnsOnlyWhenItRunsAsRoot(): void
    {
        foreach ([[0, true], [33, false]] as [$user, $warned]) {
            $file = new TwoFactorKeyFile($this->directory . '/' . $user . '/two-factor.key', dirname(__DIR__, 3));
            $rotate = new RotateSecondFactorKey($file, $this->createStub(TwoFactorCredentials::class), new SodiumSecretCipher($file));
            $tester = new CommandTester(new Command(null, new TwoFactorKeyCommand($file, $rotate, $user)));

            self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'generate']));
            self::assertSame($warned, str_contains($tester->getDisplay(), 'Running as root'), 'effective user ' . $user);
            self::assertStringContainsString('Created the second-factor key', $tester->getDisplay());
        }
    }

    public function testTheKeyCommandCreatesRotatesAndResumes(): void
    {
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

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'status']), 'no key yet');
        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'generate']));
        self::assertStringContainsString('Created the second-factor key', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'generate']));
        self::assertStringContainsString('already exists', $tester->getDisplay());
        $stored = [1 => $cipher->encrypt('secret-one-twenty-by', 1), 2 => $cipher->encrypt('secret-two-twenty-by', 2)];

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'rotate', '--limit' => '1']));
        self::assertStringContainsString('Re-encrypted 1 secrets and stopped', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'status']));
        self::assertStringContainsString('rotation in progress', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'rotate']));
        self::assertStringContainsString('Re-encrypted 1 secrets;', $tester->getDisplay());
        self::assertFileDoesNotExist($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);
        $file->reload();
        self::assertSame('secret-one-twenty-by', $cipher->decrypt($stored[1], 1));
        self::assertSame('secret-two-twenty-by', $cipher->decrypt($stored[2], 2));
        self::assertSame(Command::INVALID, $tester->execute(['action' => 'rotate', '--limit' => '-1']));
        self::assertSame(Command::INVALID, $tester->execute(['action' => 'remove']));
    }

    private function reset(TwoFactorCredentials $credentials, int ...$realms): CommandTester
    {
        return new CommandTester(new Command(null, new TwoFactorResetCommand($this->access(...$realms), new ResetSecondFactor($credentials))));
    }

    private function policy(TwoFactorPolicies $policies, int ...$realms): CommandTester
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));

        return new CommandTester(new Command(null, new TwoFactorPolicyCommand($this->access(...($realms === [] ? [8, 1] : $realms)), new SetSecondFactorPolicy($policies, $clock))));
    }

    private function access(int ...$realms): UserCommandAccess
    {
        $db = $this->operatorDatabase(...$realms);
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });

        return new UserCommandAccess(new CliConsoleAccess($db, $db), $this->createStub(CollectorTopology::class), $trail);
    }

    /** @return list<array{string, string}> */
    private function auditLog(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->decision === AuditEvent::DENIED ? AuditEvent::DENIED : $event->outcome, $event->action], $this->audit);
    }
}
