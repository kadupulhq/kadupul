<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\EmptyPollerOutput;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Port\PollerOutputDrainResult;
use Kadupul\Graphing\Infrastructure\Symfony\EmptyPollerOutputCommand;
use Kadupul\Graphing\Infrastructure\Symfony\EmptyPollerOutputLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryPollerOutputDrain;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class EmptyPollerOutputCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-empty-poller-output-command-');
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryPollerOutputDrain $drain): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new EmptyPollerOutputCommand(new EmptyPollerOutput($access, $drain), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'rrdtool' => [PollerOutputDrainResult::RRD_UNAVAILABLE, "ERROR: RRD initialization failed; queued samples retained for retry.\n"];
        yield 'count' => [PollerOutputDrainResult::COUNT_UNAVAILABLE, "ERROR: Poller output count is unavailable; samples retained for retry.\n"];
        yield 'progress' => [PollerOutputDrainResult::NO_PROGRESS, "ERROR: Poller output made no progress; remaining samples retained for retry.\n"];
        yield 'worker' => [PollerOutputDrainResult::FAILED, "ERROR: Poller output could not be processed; unprocessed samples remain queued.\n"];
    }
}

pest()->extend(EmptyPollerOutputCommandFixture::class);

dataset('refusals', EmptyPollerOutputCommandFixture::refusals(...));

test('success prints the update count on stdout after what the pass printed', function (): void {
    $drain = new InMemoryPollerOutputDrain(printed: [['out', "OK u:0.01 s:0.00 r:0.00\n"], ['err', "stderr text\n"]]);
    $tester = $this->tester($drain);

    expect($tester->execute([], ['capture_stderr_separately' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("OK u:0.01 s:0.00 r:0.00\nThere were 3 RRD updates made this pass\n");
    expect($tester->getErrorOutput())->toBe("stderr text\n");
});

test('each refusal goes to stderr as the original wrote it and exits one', function (string $status, string $line): void {
    $tester = $this->tester(new InMemoryPollerOutputDrain(new PollerOutputDrainResult($status)));

    expect($tester->execute([], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe('');
    expect($tester->getErrorOutput())->toBe($line);
})->with('refusals');

test('an unknown outcome is a failure line', function (): void {
    $tester = $this->tester(new InMemoryPollerOutputDrain(fails: true));

    expect($tester->execute([], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getErrorOutput())->toBe("ERROR: Poller output could not be processed; unprocessed samples remain queued.\n");
});

test('the operator needs the devices realm', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $drain = new InMemoryPollerOutputDrain();
    $tester = $this->tester($drain);

    expect($tester->execute(['--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    expect($drain->drained)->toBe(0);
});

test('json reports the outcome without what the pass printed', function (): void {
    $tester = $this->tester(new InMemoryPollerOutputDrain(printed: [['out', "OK u:0.01\n"]]));
    expect($tester->execute(['--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'updates' => 3]);

    $tester = $this->tester(new InMemoryPollerOutputDrain(new PollerOutputDrainResult(PollerOutputDrainResult::NO_PROGRESS)));
    expect($tester->execute(['--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'no_progress', 'database' => 'local', 'updates' => null]);
});

test('human output under bin console', function (): void {
    $this->presentation = new CliPresentation();
    $tester = $this->tester(new InMemoryPollerOutputDrain(printed: [['out', "OK u:0.01\n"]]));
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toContain('There were 3 RRD updates made this pass.');
    self::assertStringNotContainsString('OK u:0.01', $tester->getDisplay());

    $tester = $this->tester(new InMemoryPollerOutputDrain(new PollerOutputDrainResult(PollerOutputDrainResult::RRD_UNAVAILABLE)));
    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toContain('RRD initialization failed');
});

test('an empty operator name is invalid', function (): void {
    $drain = new InMemoryPollerOutputDrain();

    expect($this->tester($drain)->execute(['--as' => '']))->toBe(Command::INVALID);
    expect($drain->drained)->toBe(0);
});

test('only the version and help flags are read as the script did', function (): void {
    $arguments = new EmptyPollerOutputLegacyArguments();

    expect($arguments->translate([]))->toBe([[], null]);
    expect($arguments->translate(['-v', '--bogus'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->translate(['--version=3'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->translate(['-H=1', '--bogus'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Parameter --bogus=1', '']);
    foreach (['-d', '--quiet', '--bogus', '=1', '', '1'] as $unknown) {
        try {
            $arguments->translate([$unknown]);
            self::fail($unknown . ' was accepted.');
        } catch (InvalidLegacyArgument) {
            expect(true)->toBeTrue();
        }
    }
    try {
        $arguments->translate(['--bogus', '--help']);
        self::fail('An unknown argument before help was accepted.');
    } catch (InvalidLegacyArgument $error) {
        expect($error->argument)->toBe('--bogus');
    }
});

test('the help is the originals word for word', function (): void {
    expect((new EmptyPollerOutputLegacyArguments())->help())->toBe(['', 'usage: poller_output_empty.php', '', 'A utility to process the poller output table.  This tool is deprecated but should work.', '']);
});
