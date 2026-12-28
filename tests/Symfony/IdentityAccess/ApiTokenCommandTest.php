<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Command\RevokeApiToken;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Query\ListApiTokens;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\User;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\ApiTokenCreateCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\ApiTokenListCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Console\ApiTokenRevokeCommand;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** The operator commands for API tokens (ADR 0016, decision 2). */
abstract class ApiTokenCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected const int NOW = 1_800_000_000;

    /** @var list<AuditEvent> */
    protected array $audit = [];
    /** @var list<array{int, string, string, int}> */
    protected array $added = [];
    protected int|ApiTokenRefusal|\Throwable $result = 41;

    protected function command(string $class, int ...$realms): CommandTester
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->audit[] = $event;
        });
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));
        $generation = CredentialGeneration::fromHex(str_repeat('c', 64));
        $accounts = $this->createStub(PasswordCredentialStore::class);
        // Account 5 signs in through a directory.
        $accounts->method('findAccountById')->willReturnCallback(static fn(int $id): ?LocalPasswordAccount => $id === 5
            ? new LocalPasswordAccount(new User(id: 5, username: 'exporter', accountRealm: 3, credentialGeneration: $generation), '', false, $generation) : null);
        $outcome = fn(mixed $value): mixed => $this->result instanceof \Throwable ? throw $this->result : $value;
        $tokens = $this->createStub(ApiTokenStore::class);
        $tokens->method('add')->willReturnCallback(function (int $user, string $name, string $hash, CredentialGeneration $generation, int $now, int $expires) use ($outcome): int|ApiTokenRefusal {
            $this->added[] = [$user, $name, $hash, $expires - $now];

            return $outcome($this->result);
        });
        $tokens->method('forUser')->willReturnCallback(static fn(int $user): array => $outcome($user !== 5 ? [] : [
            new ApiToken(41, 5, '<error>nightly</error>', $generation, self::NOW, self::NOW + 86400, null, null),
            new ApiToken(40, 5, 'backup', $generation, self::NOW - 60, self::NOW, self::NOW - 5, null),
        ]));
        $tokens->method('revoke')->willReturnCallback(static fn(int $user, int $token): bool => $outcome($user === 5 && $token === 41));
        $db = $this->operatorDatabase(...$realms);
        $access = new UserCommandAccess(new CliConsoleAccess($db, $db), $this->createStub(CollectorTopology::class), $trail);

        return new CommandTester(new Command(null, match ($class) {
            ApiTokenCreateCommand::class => new ApiTokenCreateCommand($access, new IssueApiToken($accounts, $tokens, $clock, $trail)),
            ApiTokenListCommand::class => new ApiTokenListCommand($access, new ListApiTokens($tokens, $accounts)),
            ApiTokenRevokeCommand::class => new ApiTokenRevokeCommand($access, new RevokeApiToken($tokens, $clock, $trail)),
        }));
    }

    /** @return list<array{?int, string, string, string}> */
    protected function auditLog(): array
    {
        return array_map(static fn(AuditEvent $event): array => [$event->actorId, $event->action, $event->targetId, $event->outcome], $this->audit);
    }
}

pest()->extend(ApiTokenCommandFixture::class);

test('create prints only the token on standard output, even when quiet', function (array $options): void {
    $tester = $this->command(ApiTokenCreateCommand::class, 8, 1);

    expect($tester->execute(['user-id' => '5', 'name' => 'nightly export', '--days' => '30', '--as' => 'admin'], ['capture_stderr_separately' => true] + $options))->toBe(Command::SUCCESS);
    $token = $tester->getDisplay();
    expect($token)->toEndWith("\n")
        ->and($this->added)->toBe([[5, 'nightly export', ApiTokenSecret::tryParse(rtrim($token, "\n"))?->hash(), 30 * 86400]])
        ->and($tester->getErrorOutput())->not->toContain(rtrim($token, "\n"))
        ->and($this->auditLog())->toBe([[1, 'authentication.create_api_token', '41', AuditEvent::SUCCEEDED]]);
})->with(['normal' => [[]], 'quiet' => [['verbosity' => OutputInterface::VERBOSITY_QUIET]]]);

test('a silent creation stores nothing, because the token would be lost', function (): void {
    $tester = $this->command(ApiTokenCreateCommand::class, 8, 1);

    expect($tester->execute(['user-id' => '5', 'name' => 'backup'], ['verbosity' => OutputInterface::VERBOSITY_SILENT]))->toBe(Command::INVALID)
        ->and([$this->added, $this->audit])->toBe([[], []]);
});

dataset('refused creations', function (): iterable {
    yield 'account' => [['user-id' => '0'], 41, Command::INVALID, 'The account ID must be a positive integer.'];
    yield 'unknown account' => [['user-id' => '6'], 41, Command::FAILURE, 'The account does not exist or may not sign in.'];
    yield 'name' => [['name' => ' '], 41, Command::INVALID, 'The name must have 1 to 100 printable characters.'];
    foreach (['0', '366', '-1'] as $days) {
        yield 'days ' . $days => [['--days' => $days], 41, Command::INVALID, '--days must be from 1 to 365.'];
    }
    yield 'name in use' => [[], ApiTokenRefusal::NameTaken, Command::FAILURE, 'The account already has an active token with this name.'];
    yield 'limit' => [[], ApiTokenRefusal::Limit, Command::FAILURE, 'The account already has 20 active tokens.'];
    yield 'failure' => [[], new \RuntimeException('private detail'), Command::FAILURE, 'The token could not be created.'];
});

test('a refused creation prints no token and says why', function (array $input, int|ApiTokenRefusal|\Throwable $result, int $status, string $message): void {
    $this->result = $result;
    $tester = $this->command(ApiTokenCreateCommand::class, 8, 1);

    expect($tester->execute($input + ['user-id' => '5', 'name' => 'backup'], ['capture_stderr_separately' => true]))->toBe($status)
        ->and($tester->getDisplay())->toBe('')
        ->and($tester->getErrorOutput())->toContain($message)->not->toContain('private detail')
        ->and($this->audit)->toBe([]);
})->with('refused creations');

test('list shows the tokens with their markup as text', function (): void {
    $tester = $this->command(ApiTokenListCommand::class, 8, 1);

    expect($tester->execute(['user-id' => '5']))->toBe(Command::SUCCESS)
        ->and(preg_replace('/ +/', ' ', $tester->getDisplay()))->toContain('41 <error>nightly</error> 2027-01-15T08:00:00+00:00 2027-01-16T08:00:00+00:00 never')
        ->toContain('40 backup 2027-01-15T07:59:00+00:00 2027-01-15T08:00:00+00:00 2027-01-15T07:59:55+00:00');
});

test('revoke needs the token of that account', function (): void {
    $tester = $this->command(ApiTokenRevokeCommand::class, 8, 1);

    expect($tester->execute(['user-id' => '5', 'token-id' => '0']))->toBe(Command::INVALID)
        ->and($tester->execute(['user-id' => '6', 'token-id' => '41']))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('The account has no such token')
        ->and($this->audit)->toBe([])
        ->and($tester->execute(['user-id' => '5', 'token-id' => '41']))->toBe(Command::SUCCESS)
        ->and($tester->getDisplay())->toContain('Token 41 is revoked.')
        ->and($this->auditLog())->toBe([[1, 'authentication.revoke_api_token', '41', AuditEvent::SUCCEEDED]]);
});

test('list and revoke report a failure without its detail', function (string $class, string $message): void {
    $this->result = new \RuntimeException('private detail');
    $tester = $this->command($class, 8, 1);

    expect($tester->execute(['user-id' => '5'] + ($class === ApiTokenRevokeCommand::class ? ['token-id' => '41'] : [])))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain($message)->not->toContain('private detail');
})->with([[ApiTokenListCommand::class, 'The tokens could not be read.'], [ApiTokenRevokeCommand::class, 'The outcome is uncertain.']]);

test('every command needs user management', function (string $class, string $action, array $input): void {
    $tester = $this->command($class, 8);

    expect($tester->execute($input + ['user-id' => '5']))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('User management access denied.')
        ->and($this->added)->toBe([])
        ->and($this->auditLog())->toBe([[1, $action, 'local', AuditEvent::DENIED]]);
    $list = $this->command(ApiTokenListCommand::class, 8, 1);
    expect($list->execute(['user-id' => '0']))->toBe(Command::INVALID);
})->with([
    [ApiTokenCreateCommand::class, 'user.api-token.create', ['name' => 'backup']],
    [ApiTokenListCommand::class, 'user.api-token.list', []],
    [ApiTokenRevokeCommand::class, 'user.api-token.revoke', ['token-id' => '41']],
]);
