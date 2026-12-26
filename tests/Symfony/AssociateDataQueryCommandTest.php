<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\AssociateDataQuery;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ListDataQueryChoices;
use Kadupul\Graphing\Infrastructure\Symfony\AssociateDataQueryCommand;
use Kadupul\Graphing\Infrastructure\Symfony\AssociateDataQueryLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataQueryAssociation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class AssociateDataQueryCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-add-data-query-command-');
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryDataQueryAssociation $association): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new AssociateDataQueryCommand(new AssociateDataQuery($access, $association, $association), new ListDataQueryChoices($access, $association), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(AssociateDataQueryCommandFixture::class);

test('success echoes the ids and the method as typed', function (): void {
    $association = new InMemoryDataQueryAssociation();
    $tester = $this->tester($association);

    expect($tester->execute(['--host-id' => ' 7e0 ', '--data-query-id' => '3', '--reindex-method' => 'Uptime']))->toBe(0);
    expect($tester->getDisplay())->toBe("Success - Host (7e0: core1) data query (3: Interfaces) reindex method (1: Uptime)\n");
    expect($tester->execute(['--host-id' => '7', '--data-query-id' => '3', '--reindex-method' => '1.5']))->toBe(0);
    expect($tester->getDisplay())->toBe("Success - Host (7: core1) data query (3: Interfaces) reindex method (1.5: )\n");
    expect($association->associated)->toBe([[7, 3, 1], [7, 3, '1.5']]);
});

test('each refusal prints the original line and exits one', function (): void {
    $association = new InMemoryDataQueryAssociation();
    $tester = $this->tester($association);
    $ok = ['--host-id' => '7', '--data-query-id' => '3', '--reindex-method' => '2'];
    $cases = [
        [['--host-id' => '8'] + $ok, "ERROR: Unknown Host Id (8)\n"],
        [['--data-query-id' => '99'] + $ok, "ERROR: Unknown Data Query Id (99)\n"],
        [['--data-query-id' => '4', '--reindex-method' => '1'] + $ok, "ERROR: Data Query is already associated for host: (7: core1) data query (4: Disks) reindex method (1: Uptime)\n"],
        [['--host-id' => 'x'] + $ok, "ERROR: You must supply a valid host-id to run this script!\n"],
        [['--data-query-id' => ' x'] + $ok, "ERROR: You must supply a numeric data-query-id for all hosts!\n"],
        [['--reindex-method' => '4'] + $ok, "ERROR: You must supply a valid reindex method for all hosts!\n"],
        [['--reindex-method' => ''] + $ok, "ERROR: You must supply a valid reindex method for all hosts!\n"],
        [array_diff_key($ok, ['--host-id' => 1]), "ERROR: You must supply a valid host-id for all hosts!\n"],
        [array_diff_key($ok, ['--data-query-id' => 1]), "ERROR: You must supply a valid data-query-id for all hosts!\n"],
        [array_diff_key($ok, ['--reindex-method' => 1]), "ERROR: You must supply a valid reindex-method for all hosts!\n"],
    ];
    foreach ($cases as [$arguments, $expected]) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect($tester->getDisplay())->toBe($expected);
    }
    expect($association->associated)->toBe([]);
});

test('a failed worker prints the failure line', function (): void {
    $tester = $this->tester(new InMemoryDataQueryAssociation(fails: true));

    expect($tester->execute(['--host-id' => '7', '--data-query-id' => '3', '--reindex-method' => 'none']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Failed to add this data query for host (7: core1) data query (3: Interfaces) reindex method (0: None)\n");
});

test('the list modes print their tables and quiet drops the frame', function (): void {
    $tester = $this->tester(new InMemoryDataQueryAssociation());

    expect($tester->execute(['--list-hosts' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Devices: (id, hostname, template, description)\n7\tcore1\t2\tCore router\n\n");
    expect($tester->execute(['--list-data-queries' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known SNMP Queries: (id, name)\n3\tInterfaces\n4\tDisks\n\n");
    expect($tester->execute(['--list-data-queries' => true, '--no-headers' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("3\tInterfaces\n4\tDisks\n");
    // A bad value stops the run before any list, and devices win over data queries.
    expect($tester->execute(['--list-hosts' => true, '--host-id' => 'x']))->toBe(1);
    expect($tester->execute(['--list-hosts' => true, '--reindex-method' => 'bogus']))->toBe(1);
    expect($tester->execute(['--list-data-queries' => true, '--list-hosts' => true]))->toBe(0);
    self::assertStringStartsWith('Known Devices:', $tester->getDisplay());
});

test('the operator needs the devices realm in every mode', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $association = new InMemoryDataQueryAssociation();
    $tester = $this->tester($association);

    foreach ([['--host-id' => '7', '--data-query-id' => '3', '--reindex-method' => '1'], ['--list-hosts' => true], ['--list-data-queries' => true]] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1);
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect($association->associated)->toBe([]);
});

test('json reports the outcome and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryDataQueryAssociation());
    expect($tester->execute(['--host-id' => '7', '--data-query-id' => '3', '--reindex-method' => 'fields', '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['status'], $json['device']['id'], $json['data_query']['id'], $json['reindex_method']])->toBe(['associated', 7, 3, '3']);

    $this->presentation = new CliPresentation();
    foreach ([['--host-id' => 'x'], ['--data-query-id' => 'x'], ['--reindex-method' => 'x'], ['--host-id' => '7']] as $arguments) {
        expect($this->tester(new InMemoryDataQueryAssociation())->execute($arguments))->toBe(Command::INVALID, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
});

test('the old arguments are read as the script did not as the base map does', function (): void {
    $arguments = new AssociateDataQueryLegacyArguments();

    expect($arguments->translate(['-d', '--host-id=7', '--list-hosts=yes', '--quiet', '--reindex-method=Uptime']))->toBe([['--host-id' => '7', '--list-hosts' => true, '--no-headers' => true, '--reindex-method' => 'Uptime'], null]);
    expect($arguments->translate(['--host-id', '--data-query-id=3']))->toBe([['--host-id' => ''], null], 'a bare id is empty, and the run stops at it');
    expect($arguments->translate(['--reindex-method=bogus', '--host-id=x', '--bogus']))->toBe([['--reindex-method' => 'bogus'], null], 'the first bad value ends the run, even before an unknown flag');
    expect($arguments->translate(['--data-query-id=3', '--reindex-method=1.5']))->toBe([['--data-query-id' => '3', '--reindex-method' => '1.5'], null]);
    expect($arguments->translate([])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['--help', '--host-id=x'])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['-d', '-V'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Argument: (--bogus)', '']);
    $this->expectException(InvalidLegacyArgument::class);
    $arguments->translate(['--bogus']);
});

test('the help is the originals word for word', function (): void {
    $help = (new AssociateDataQueryLegacyArguments())->help();

    expect(array_slice($help, 0, 3))->toBe(['', 'usage: add_data_query.php --host-id=[ID] --data-query-id=[dq_id] --reindex-method=[method] [--quiet]', '']);
    expect(array_slice($help, -2))->toBe(['If the data query was already associated, it will be reindexed.', '']);
    self::assertContains('                      3|Fields = Verify all Fields', $help);
});
