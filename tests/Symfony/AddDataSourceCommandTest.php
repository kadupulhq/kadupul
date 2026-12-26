<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\AddDataSource;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Infrastructure\Symfony\AddDataSourceCommand;
use Kadupul\Graphing\Infrastructure\Symfony\AddDataSourceLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataSourceCreation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class AddDataSourceCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-add-data-source-command-');
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryDataSourceCreation $creation): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new AddDataSourceCommand(new AddDataSource($access, $creation, $creation), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(AddDataSourceCommandFixture::class);

test('success prints the new id and pushes out unless the device is the text zero', function (): void {
    $creation = new InMemoryDataSourceCreation();
    $tester = $this->tester($creation);

    expect($tester->execute(['--host-id' => ' 7e0 ', '--data-template-id' => '3']))->toBe(0);
    expect($tester->getDisplay())->toBe("DS Added - DS[41]\n");
    expect($tester->execute(['--host-id' => '0', '--data-template-id' => ' 3']))->toBe(0);
    expect($tester->execute(['--host-id' => '0.0', '--data-template-id' => '0']))->toBe(0);
    expect($creation->created)->toBe([[7, 3, true], [0, 3, false], [0, 0, true]]);
});

test('each refusal prints the original line and exits one', function (): void {
    $creation = new InMemoryDataSourceCreation();
    $tester = $this->tester($creation);
    $ok = ['--host-id' => '7', '--data-template-id' => '3'];
    $cases = [
        [['--host-id' => '8'] + $ok, "ERROR: Unknown Host Id (8)\n"],
        [['--data-template-id' => '99'] + $ok, "ERROR: Unknown Data Template Id (99)\n"],
        [['--host-id' => 'x'] + $ok, "ERROR: You must supply a valid host-id to run this script!\n"],
        [['--host-id' => ''] + $ok, "ERROR: You must supply a valid host-id to run this script!\n"],
        [['--data-template-id' => ' x'] + $ok, "ERROR: You must supply a numeric data-template-id!\n"],
        [['--data-template-id' => ''] + $ok, "ERROR: You must supply a numeric data-template-id!\n"],
        [array_diff_key($ok, ['--host-id' => 1]), "ERROR: You must supply a valid host-id!\n"],
        [array_diff_key($ok, ['--data-template-id' => 1]), "ERROR: You must supply a valid data-template-id!\n"],
        [[], "ERROR: You must supply a valid host-id!\n"],
    ];
    foreach ($cases as [$arguments, $expected]) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect($tester->getDisplay())->toBe($expected);
    }
    expect($creation->created)->toBe([]);
});

test('a failed worker prints the failure line', function (): void {
    $tester = $this->tester(new InMemoryDataSourceCreation(fails: true));

    expect($tester->execute(['--host-id' => '7', '--data-template-id' => '3']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Failed to add the data source for host (7) data template (3)\n");
});

test('the operator needs the devices realm', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $creation = new InMemoryDataSourceCreation();
    $tester = $this->tester($creation);

    expect($tester->execute(['--host-id' => '7', '--data-template-id' => '3', '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    expect($creation->created)->toBe([]);
});

test('json reports the outcome and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryDataSourceCreation());
    expect($tester->execute(['--host-id' => '7', '--data-template-id' => '3', '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['status'], $json['data_source_id'], $json['device']['id'], $json['data_template']['id']])->toBe(['added', 41, 7, 3]);
    expect($tester->execute(['--host-id' => '8', '--data-template-id' => '3', '--json' => true]))->toBe(1);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['status'], $json['data_source_id'], $json['device']])->toBe(['unknown_device', null, null]);

    $this->presentation = new CliPresentation();
    foreach ([['--host-id' => 'x'], ['--data-template-id' => 'x'], ['--host-id' => '7'], ['--data-template-id' => '3']] as $arguments) {
        expect($this->tester(new InMemoryDataSourceCreation())->execute($arguments))->toBe(Command::INVALID, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
});

test('the old arguments are read as the script did not as the base map does', function (): void {
    $arguments = new AddDataSourceLegacyArguments();

    expect($arguments->translate(['--host-id=7', '--data-template-id=3']))->toBe([['--host-id' => '7', '--data-template-id' => '3'], null]);
    expect($arguments->translate(['--host-id', '--data-template-id=3']))->toBe([['--host-id' => ''], null], 'a bare id is empty, and the run stops at it');
    expect($arguments->translate(['--data-template-id=x', '--host-id=y', '--bogus']))->toBe([['--data-template-id' => 'x'], null], 'the first bad value ends the run, even before an unknown flag');
    expect($arguments->translate(['--host-id= 7 ', '--data-template-id= 3']))->toBe([['--host-id' => ' 7 ', '--data-template-id' => ' 3'], null], 'the device id is trimmed to test it, and sent as typed');
    expect($arguments->translate(['--data-template-id= 3 ']))->toBe([['--data-template-id' => ' 3 '], null]);
    expect($arguments->translate([]))->toBe([[], null], 'no arguments is not a help request');
    expect($arguments->translate(['--help', '--host-id=x'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['-V', '--bogus'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->translate(['-h=1'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Parameter --bogus=1', '']);
    foreach (['-d', '--quiet', '--list-hosts', '=1'] as $unknown) {
        try {
            $arguments->translate([$unknown]);
            self::fail($unknown . ' was accepted.');
        } catch (InvalidLegacyArgument) {
            expect(true)->toBeTrue();
        }
    }
});

test('the help is the originals word for word', function (): void {
    expect((new AddDataSourceLegacyArguments())->help())->toBe([
        'usage: add_datasource.php --host-id=[ID] --data-template-id=[ID]', '',
        'Kadupul utility for adding datasources via a command line interface.', '',
        '--host-id=id - The host id',
        '--data-template-id=id - The numerical ID of the data template to be added',
    ]);
});
