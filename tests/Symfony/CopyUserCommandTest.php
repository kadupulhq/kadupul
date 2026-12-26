<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Command\CopyUser;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Symfony\CopyUserCommand;
use Kadupul\IdentityAccess\Infrastructure\Symfony\CopyUserLegacyArguments;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryUserCopier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class CopyUserCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-copy-user-command-');
        // User 1, admin, holds Console Access (8) and User Management (1).
        $this->db = $this->operatorDatabase(8, 1);
        $this->presentation = new CliPresentation();
    }

    protected function tester(InMemoryUserCopier $copier): CommandTester
    {
        $topology = $this->createStub(CollectorTopology::class);
        $access = new UserCommandAccess(new CliConsoleAccess($this->db, $this->db), $topology, $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new CopyUserCommand(new CopyUser($access, $copier), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Copy User Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }

    protected function help(): string
    {
        return $this->versionLine() . "\n"
            . "usage: copy_user.php <template user> <new user>\n\n"
            . "A utility to copy on local Kadupul user and their settings to a new one.\n\n"
            . "NOTE: It is highly recommended that you use the web interface to copy users as\n"
            . "this script will only copy Local Kadupul users.\n\n";
    }

    /** @return iterable<string, array{InMemoryUserCopier}> */
    public static function refusals(): iterable
    {
        yield 'template missing' => [new InMemoryUserCopier([])];
        yield 'new user exists' => [new InMemoryUserCopier(['tpl', 'bob'])];
        yield 'copy fails' => [new InMemoryUserCopier(['tpl'], false, false)];
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, ?LegacyRequest}> */
    public static function translations(): iterable
    {
        yield 'two usernames' => [['tpl', 'bob'], ['template' => 'tpl', 'new' => 'bob'], null];
        yield 'extra arguments are ignored' => [['tpl', 'bob', 'junk'], ['template' => 'tpl', 'new' => 'bob'], null];
        yield 'shim operator' => [['tpl', 'bob', '--as=ops'], ['template' => 'tpl', 'new' => 'bob', '--as' => 'ops'], null];
        yield 'no arguments' => [[], [], LegacyRequest::Usage];
        yield 'a zero first argument counts as none' => [['0', 'bob'], [], LegacyRequest::Usage];
        yield 'missing new user' => [['tpl'], [], LegacyRequest::Usage];
        yield 'empty new user' => [['tpl', ''], [], LegacyRequest::Usage];
        yield 'help' => [['-h'], [], LegacyRequest::Help];
        yield 'long help' => [['--help', 'x'], [], LegacyRequest::Help];
        yield 'version' => [['-V'], [], LegacyRequest::Version];
        yield 'flags only count in the first slot' => [['tpl', '--help'], ['template' => 'tpl', 'new' => '--help'], null];
    }
}

pest()->extend(CopyUserCommandFixture::class);

dataset('refusals', CopyUserCommandFixture::refusals(...));

dataset('translations', CopyUserCommandFixture::translations(...));

test('legacy copy prints the original lines', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $copier = new InMemoryUserCopier(['tpl']);
    $tester = $this->tester($copier);

    expect($tester->execute(['template' => 'tpl', 'new' => 'bob']))->toBe(0);
    expect($tester->getDisplay())->toBe("Template User: tpl\nNew User:      bob\n\nCopying User...\nUser copied...\n");
    expect($copier->copies)->toBe(['Local:tpl>bob']);
});

test('legacy failures print the same line and exit zero', function (InMemoryUserCopier $copier): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester($copier);

    expect($tester->execute(['template' => 'tpl', 'new' => 'bob']))->toBe(0);
    expect($tester->getDisplay())->toBe("Template User: tpl\nNew User:      bob\n\nCopying User...\nError: User not copied!\n\n");
})->with('refusals');

test('legacy usage exits one and help and version exit zero', function (): void {
    $tester = $this->tester(new InMemoryUserCopier([]));
    $this->presentation->forLegacy(LegacyRequest::Usage);
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe($this->help());

    $this->presentation->forLegacy(LegacyRequest::Help);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->help());

    $this->presentation->forLegacy(LegacyRequest::Version);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n");
});

test('json reports the outcome and exits one on failure', function (): void {
    $tester = $this->tester(new InMemoryUserCopier(['tpl']));
    expect($tester->execute(['template' => 'tpl', 'new' => 'bob', '--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'dry_run' => false, 'result' => 'copied', 'template' => 'tpl', 'new' => 'bob']);

    expect($tester->execute(['template' => 'tpl', 'new' => 'tpl', '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['result'])->toBe('new-user-exists');
});

test('a dry run copies nothing', function (): void {
    $copier = new InMemoryUserCopier(['tpl']);
    $tester = $this->tester($copier);

    expect($tester->execute(['template' => 'tpl', 'new' => 'bob', '--dry-run' => true, '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['result'], $json['dry_run']])->toBe(['planned', true]);
    expect($copier->copies)->toBe([]);
});

test('human output uses the console style', function (): void {
    $tester = $this->tester(new InMemoryUserCopier(['tpl']));
    expect($tester->execute(['template' => 'tpl', 'new' => 'bob']))->toBe(0);
    expect($tester->getDisplay())->toContain("Copied user 'tpl' to 'bob'.");

    expect($tester->execute(['template' => 'nope', 'new' => 'bob']))->toBe(1);
    expect($tester->getDisplay())->toContain('The template user does not exist.');
});

test('empty usernames are invalid before any use case runs', function (): void {
    $copier = new InMemoryUserCopier(['tpl']);
    $tester = $this->tester($copier);

    expect($tester->execute(['template' => 'tpl', 'new' => '', '--json' => true]))->toBe(Command::INVALID);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('invalid');
    expect($copier->copies)->toBe([]);
});

test('an operator without user management is denied', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 1');
    $copier = new InMemoryUserCopier(['tpl']);
    $tester = $this->tester($copier);

    expect($tester->execute(['template' => 'tpl', 'new' => 'bob', '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    expect($copier->copies)->toBe([]);
});

test('a missing username is invalid input', function (): void {
    $tester = $this->tester(new InMemoryUserCopier(['tpl']));

    expect($tester->execute(['template' => 'tpl', '--json' => true]))->toBe(Command::INVALID);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('invalid');
});

test('an empty operator name is a usage error', function (): void {
    $tester = $this->tester(new InMemoryUserCopier(['tpl']));
    expect($tester->execute(['template' => 'tpl', 'new' => 'bob', '--as' => '', '--json' => true]))->toBe(Command::INVALID);
});

/**
 * @param list<string> $argv
 * @param array<string, mixed> $input
 */
test('the argument map reads the original grammar', function (array $argv, array $input, ?LegacyRequest $special): void {
    expect((new CopyUserLegacyArguments())->translate($argv))->toBe([$input, $special]);
})->with('translations');

test('an empty shim operator is rejected', function (): void {
    $this->expectException(InvalidLegacyArgument::class);
    (new CopyUserLegacyArguments())->translate(['tpl', 'bob', '--as=']);
});
