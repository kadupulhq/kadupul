<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ReplayRejectedSamples;
use Kadupul\Graphing\Application\Port\RejectedSampleReplayResult;
use Kadupul\Graphing\Infrastructure\Symfony\ReplayRejectedSamplesCommand;
use Kadupul\Graphing\Infrastructure\Symfony\ReplayRejectedSamplesLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryRejectedSampleReplayer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class ReplayRejectedSamplesCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-replay-rejected-command-');
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryRejectedSampleReplayer $replayer): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new ReplayRejectedSamplesCommand(new ReplayRejectedSamples($access, $replayer), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    /** @return iterable<string, array{RejectedSampleReplayResult, string}> */
    public static function refusals(): iterable
    {
        yield 'remote' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::REMOTE_COLLECTOR), "ERROR: This collector queues samples in the main database. Run replay_rejected_samples.php on the main data collector.\n"];
        yield 'queue' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::UNSAFE_QUEUE, 0, 'The poller_output queue must use InnoDB.'), "ERROR: Rejected samples were not replayed. The poller_output queue must use InnoDB.\n"];
        yield 'move' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::FAILED), "ERROR: Unable to replay rejected samples; nothing was moved.\n"];
    }
}

pest()->extend(ReplayRejectedSamplesCommandFixture::class);

dataset('refusals', ReplayRejectedSamplesCommandFixture::refusals(...));

test('success prints the originals lines after what the run printed', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer(printed: [['out', "library text\n"], ['err', "stderr text\n"]]);
    $tester = $this->tester($replayer);

    expect($tester->execute(['--all' => true], ['capture_stderr_separately' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("library text\nReplayed 5 rejected samples for all data sources\n");
    expect($tester->getErrorOutput())->toBe("stderr text\n");

    $quiet = new InMemoryRejectedSampleReplayer();
    $tester = $this->tester($quiet);
    expect($tester->execute(['--local-data-id' => '007', '--dry-run' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Would replay 5 rejected samples for Local Data ID 7\n");
    expect($replayer->calls)->toBe([[null, false]]);
    expect($quiet->calls)->toBe([[7, true]]);
});

test('an id past the integer range is the largest integer as in the original', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();

    expect($this->tester($replayer)->execute(['--local-data-id' => '99999999999999999999']))->toBe(0);
    expect($replayer->calls)->toBe([[PHP_INT_MAX, false]]);
});

test('each refusal goes to stderr as the original wrote it and exits one', function (RejectedSampleReplayResult $answer, string $line): void {
    $tester = $this->tester(new InMemoryRejectedSampleReplayer($answer));

    expect($tester->execute(['--all' => true], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe('');
    expect($tester->getErrorOutput())->toBe($line);
})->with('refusals');

test('an unknown outcome is the failure line', function (): void {
    $tester = $this->tester(new InMemoryRejectedSampleReplayer(fails: true));

    expect($tester->execute(['--all' => true], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getErrorOutput())->toBe("ERROR: Unable to replay rejected samples; nothing was moved.\n");
});

test('the scope error prints the version and help on stdout and exits one before anything runs', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();
    $tester = $this->tester($replayer);

    foreach ([[], ['--all' => true, '--local-data-id' => '5'], ['--dry-run' => true]] as $arguments) {
        expect($tester->execute($arguments))->toBe(1);
        self::assertStringStartsWith("ERROR: Specify exactly one of --local-data-id=N or --all\n\nKadupul Rejected Sample Replay Utility, Version ", $tester->getDisplay());
        expect($tester->getDisplay())->toContain("\n\nusage: replay_rejected_samples.php --local-data-id=N | --all [--dry-run]\n\n");
    }
    expect($replayer->calls)->toBe([]);
});

test('a bad id prints its error and the help and runs nothing', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();
    $tester = $this->tester($replayer);

    foreach (['0', '000', '-1', '1.5', '1e3', 'x', '', ' 5', "5\n"] as $id) {
        expect($tester->execute(['--local-data-id' => $id]))->toBe(1, json_encode($id, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith("ERROR: --local-data-id requires a positive integer\n\nKadupul Rejected Sample Replay Utility", $tester->getDisplay());
    }
    expect($replayer->calls)->toBe([]);
});

test('the operator needs the devices realm even for a dry run', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $replayer = new InMemoryRejectedSampleReplayer();
    $tester = $this->tester($replayer);

    foreach ([['--all' => true], ['--all' => true, '--dry-run' => true]] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1);
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect($replayer->calls)->toBe([]);
});

test('json reports the outcome without what the run printed', function (): void {
    $tester = $this->tester(new InMemoryRejectedSampleReplayer(printed: [['out', "text\n"]]));
    expect($tester->execute(['--local-data-id' => '7', '--dry-run' => true, '--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'dry_run' => true, 'local_data_id' => 7, 'samples' => 5]);

    $tester = $this->tester(new InMemoryRejectedSampleReplayer(new RejectedSampleReplayResult(RejectedSampleReplayResult::UNSAFE_QUEUE, 0, 'x')));
    expect($tester->execute(['--all' => true, '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'unsafe_queue', 'database' => 'local', 'dry_run' => false, 'local_data_id' => null, 'samples' => null]);
});

test('human output and invalid input under bin console', function (): void {
    $this->presentation = new CliPresentation();
    $replayer = new InMemoryRejectedSampleReplayer();
    $tester = $this->tester($replayer);

    expect($tester->execute(['--all' => true]))->toBe(0);
    expect($tester->getDisplay())->toContain('Replayed 5 rejected samples for all data sources.');
    foreach ([[], ['--all' => true, '--local-data-id' => '5'], ['--local-data-id' => '0'], ['--local-data-id' => 'x']] as $arguments) {
        expect($tester->execute($arguments))->toBe(Command::INVALID, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
    expect($this->tester(new InMemoryRejectedSampleReplayer(new RejectedSampleReplayResult(RejectedSampleReplayResult::FAILED)))->execute(['--all' => true]))->toBe(1);
    expect($replayer->calls)->toHaveCount(1);
});

test('an empty operator name is invalid', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();

    expect($this->tester($replayer)->execute(['--all' => true, '--as' => '']))->toBe(Command::INVALID);
    expect($replayer->calls)->toBe([]);
});

test('the old arguments are read in order as the script did', function (): void {
    $arguments = new ReplayRejectedSamplesLegacyArguments();

    expect($arguments->translate(['--local-data-id=5', '--all=no', '--local-data-id=9', '--dry-run=0']))->toBe([['--local-data-id' => '9', '--all' => true, '--dry-run' => true], null]);
    expect($arguments->translate([]))->toBe([[], null]);
    expect($arguments->translate(['--help', '--local-data-id=x'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['--all', '-V=1', '--bogus'])[1])->toBe(LegacyRequest::Version);
    foreach (['--local-data-id=x', '--local-data-id=0', '--local-data-id=-1', '--local-data-id=1.5', '--local-data-id=', '--local-data-id', "--local-data-id=5\n", '--local-data-id= 5', '--bogus', '=1', '', '-d', '--quiet', '1'] as $bad) {
        try {
            $arguments->translate([$bad]);
            self::fail($bad . ' was accepted.');
        } catch (InvalidLegacyArgument) {
            expect(true)->toBeTrue();
        }
    }
    try {
        $arguments->translate(['--bogus', '--local-data-id=x']);
        self::fail('An unknown argument was accepted.');
    } catch (InvalidLegacyArgument $error) {
        expect($error->argument)->toBe('--bogus');
    }
});

test('each argument error has its own first lines', function (): void {
    $arguments = new ReplayRejectedSamplesLegacyArguments();

    expect($arguments->invalid('--local-data-id=x'))->toBe(['ERROR: --local-data-id requires a positive integer', '']);
    expect($arguments->invalid('--local-data-id'))->toBe(['ERROR: --local-data-id requires a positive integer', '']);
    expect($arguments->invalid('--local-data-idx=5'))->toBe(['ERROR: Invalid Parameter --local-data-idx=5', '']);
    expect($arguments->invalid('--bogus'))->toBe(['ERROR: Invalid Parameter --bogus', '']);
    expect($arguments->scopeError())->toBe(['ERROR: Specify exactly one of --local-data-id=N or --all', '']);
});

test('the help is the originals word for word', function (): void {
    expect((new ReplayRejectedSamplesLegacyArguments())->help())->toBe(['', 'usage: replay_rejected_samples.php --local-data-id=N | --all [--dry-run]', '',
        'Returns samples from poller_output_rejected to poller_output for the next',
        'poller drain.  Repair the RRDfile first or the samples will be rejected again.', '',
        '--local-data-id=N  Replay one data source',
        '--all              Replay every data source',
        '--dry-run          Report the count without moving anything', '']);
});
