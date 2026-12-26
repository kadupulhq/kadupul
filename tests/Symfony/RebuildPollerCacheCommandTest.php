<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\RebuildPollerCache;
use Kadupul\Graphing\Application\Port\PollerCacheOutcome;
use Kadupul\Graphing\Application\Port\PollerCacheRequest;
use Kadupul\Graphing\Infrastructure\Symfony\RebuildPollerCacheCommand;
use Kadupul\Graphing\Infrastructure\Symfony\RebuildPollerCacheLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryPollerCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** kadupul:poller-cache:rebuild in shim, JSON and bin/console modes, and its legacy argument map. */
abstract class RebuildPollerCacheCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-rebuild-poller-cache-command-');
        $this->db = $this->operatorDatabase(8, 15);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function command(InMemoryPollerCache $cache): RebuildPollerCacheCommand
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $clock = new MockClock('2031-06-01 00:00:00');
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), $clock);

        return new RebuildPollerCacheCommand(new RebuildPollerCache($access, $cache, $cache), $version, $clock, $this->presentation, new ResultRenderer());
    }

    protected function tester(InMemoryPollerCache $cache): CommandTester
    {
        return new CommandTester(new Command(null, $this->command($cache)));
    }
}

pest()->extend(RebuildPollerCacheCommandFixture::class);

test('a run streams what the script printed and passes the values on as typed', function (): void {
    $cache = new InMemoryPollerCache(printed: [['out', "WARNING: Do not interrupt\n"], ['out', '..']]);
    $tester = $this->tester($cache);

    expect($tester->execute(['--host-id' => ' 007 ', '--host-template-id' => ' 1e0', '--data-template-id' => '2.0', '--threads' => ' 3', '--type' => 'child', '--child' => 'x', '--force' => true, '--debug' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("WARNING: Do not interrupt\n..");
    expect($cache->requests)->toEqual([new PollerCacheRequest('007', '1e0', '2.0', 3, 'child', 'x', true, true)]);
    expect($tester->execute([]))->toBe(0);
    expect($cache->requests[1])->toEqual(new PollerCacheRequest(), 'no arguments rebuilds everything as the master');
    expect($tester->execute(['--type' => '']))->toBe(0);
    expect($cache->requests[2]->type)->toBe('', 'an empty --type is a type of its own');
});

test('each refusal prints the original line where the script printed it and exits one', function (): void {
    $cache = new InMemoryPollerCache();
    $tester = $this->tester($cache);
    foreach (['0', '-1', '1.5', 'abc', '', ' '] as $host) {
        expect($tester->execute(['--host-id' => $host], ['capture_stderr_separately' => true]))->toBe(1, $host);
        expect($tester->getDisplay())->toBe('');
        expect($tester->getErrorOutput())->toBe("ERROR: --host-id must be a positive integer.\n");
    }
    foreach ([['--host-template-id' => 'abc'], ['--host-template-id' => '']] as $arguments) {
        expect($tester->execute($arguments))->toBe(1);
        expect($tester->getDisplay())->toBe("ERROR: You must supply a valid Device Template Id to run this script!\n");
    }
    expect($tester->execute(['--data-template-id' => '0x1']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: You must supply a valid Data Template Id to run this script!\n");
    foreach (['0', '-1', '1.5', 'x', '', '05'] as $threads) {
        expect($tester->execute(['--threads' => $threads]))->toBe(1, $threads);
        expect($tester->getDisplay())->toBe("ERROR: You must supply a valid Number of Treads or skip this parameter for default value (4)\n");
    }
    expect($cache->requests)->toBe([]);
});

test('a failed run names the failure and an interrupted one ends quietly', function (): void {
    $tester = $this->tester(new InMemoryPollerCache(outcome: null, printed: [['out', "WARNING\n"]]));
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe("WARNING\nERROR: Rebuilding the poller cache failed\n");

    $tester = $this->tester(new InMemoryPollerCache(new PollerCacheOutcome(PollerCacheOutcome::INTERRUPTED), [['out', "WARNING\n"]]));
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe("WARNING\n");

    foreach ([PollerCacheOutcome::NO_HOSTS, PollerCacheOutcome::ALREADY_RUNNING, PollerCacheOutcome::SKIPPED] as $status) {
        expect($this->tester(new InMemoryPollerCache(new PollerCacheOutcome($status)))->execute([]))->toBe(0, $status);
    }
});

test('the operator needs the utilities realm before the setting is quoted', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 15');
    $cache = new InMemoryPollerCache();
    $tester = $this->tester($cache);

    foreach ([[], ['--threads' => 'x']] as $arguments) {
        expect($tester->execute($arguments))->toBe(1);
        expect($tester->getDisplay())->toBe("ERROR: Unknown or unauthorized operator\n");
    }
    expect([$cache->requests, $cache->settingReads])->toBe([[], 0]);
});

test('version and help are the originals word for word', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Version);
    $tester = $this->tester(new InMemoryPollerCache());
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe("Kadupul Rebuild poller cache Tool, Version 1.3.0 Copyright (C) 2004-2031 The Cacti Group\n");

    $this->presentation->forLegacy(LegacyRequest::Help);
    $tester = $this->tester(new InMemoryPollerCache());
    expect($tester->execute([]))->toBe(0);
    self::assertStringStartsWith("Kadupul Rebuild poller cache Tool, Version 1.3.0 Copyright (C) 2004-2031 The Cacti Group\n\nusage: rebuild_poller_cache.php [--host-id=N]", $tester->getDisplay());
    self::assertStringEndsWith(" --child     - The thread id of the child process\n\n", $tester->getDisplay());
});

test('json reports the outcome without the progress and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryPollerCache(printed: [['out', "WARNING\n"]]));
    expect($tester->execute(['--json' => true, '--type' => 'child']))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'rebuilt', 'database' => 'local', 'type' => 'child', 'hosts' => 2]);

    $this->presentation = new CliPresentation();
    $cache = new InMemoryPollerCache();
    foreach ([['--host-id' => '0'], ['--host-template-id' => 'x'], ['--data-template-id' => 'x'], ['--threads' => 'x']] as $arguments) {
        expect($this->tester($cache)->execute($arguments))->toBe(Command::INVALID, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
    expect($cache->settingReads)->toBe(0, 'bin/console does not quote the setting');
    $tester = $this->tester(new InMemoryPollerCache(printed: [['out', "WARNING\n"]]));
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toContain('The poller cache was rebuilt for 2 device(s).');
});

test('a signal goes to the running worker or ends the command', function (): void {
    $running = new InMemoryPollerCache(running: true);
    $idle = new InMemoryPollerCache();

    expect($this->command($running)->getSubscribedSignals())->toBe(\defined('SIGINT') ? [\SIGINT, \SIGTERM] : []);
    expect($this->command($running)->handleSignal(15))->toBeFalse();
    expect($this->command($idle)->handleSignal(15))->toBe(1);
    expect($running->signals)->toBe([15]);
});

test('the old arguments are read as the script did not as the base map does', function (): void {
    $arguments = new RebuildPollerCacheLegacyArguments();

    expect($arguments->translate(['--host-id=7', '--threads=2', '-d=1', '--force=no']))->toBe([['--host-id' => '7', '--threads' => '2', '--debug' => true, '--force' => true], null]);
    expect($arguments->translate(['--type', '--child']))->toBe([['--type' => '', '--child' => ''], null], 'a bare flag has an empty value');
    expect($arguments->translate(['--host-id', '--bogus']))->toBe([['--host-id' => ''], null], 'a bare id is refused, and the run stops at it');
    expect($arguments->translate(['--host-id=abc', '--threads=x', '--bogus']))->toBe([['--host-id' => 'abc'], null], 'the first bad value ends the run');
    expect($arguments->translate(['--threads=x', '--threads=3']))->toBe([['--threads' => 'x'], null]);
    expect($arguments->translate(['--host-id=3', '--host-id=9']))->toBe([['--host-id' => '9'], null], 'the last value wins');
    expect($arguments->translate(['--host-template-id= 1e0 ']))->toBe([['--host-template-id' => ' 1e0 '], null], 'trimmed to test it, and sent as typed');
    expect($arguments->translate([]))->toBe([[], null], 'no arguments is not a help request');
    expect($arguments->translate(['--help', '--host-id=x'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['-V', '--bogus'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->translate(['-H=1'])[1])->toBe(LegacyRequest::Help);
    foreach (['--quiet', '--list-hosts', '=1', '-D', '--as=admin', '--local'] as $unknown) {
        try {
            $arguments->translate([$unknown]);
            self::fail($unknown . ' was accepted.');
        } catch (InvalidLegacyArgument $error) {
            expect(array_slice($arguments->invalidOutput($error->argument), 0, 3))->toBe(['ERROR: Invalid Parameter ' . $unknown, '', '']);
        }
    }
});

test('a bad thread count after a good one quotes the good one before anything runs', function (): void {
    $arguments = new RebuildPollerCacheLegacyArguments();
    try {
        $arguments->translate(['--threads=3', '--host-id=5', '--threads=0']);
        self::fail('The bad thread count was accepted.');
    } catch (InvalidLegacyArgument $error) {
        expect($error->argument)->toBe('--threads=0');
        expect($arguments->invalidOutput($error->argument))->toBe(['ERROR: You must supply a valid Number of Treads or skip this parameter for default value (3)']);
    }
});
