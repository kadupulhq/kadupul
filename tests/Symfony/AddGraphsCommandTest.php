<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\AddGraphs;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Infrastructure\Symfony\AddGraphsCommand;
use Kadupul\Graphing\Infrastructure\Symfony\AddGraphsLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class AddGraphsCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-add-graphs-command-');
        $this->db = $this->operatorDatabase(8, 5);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryGraphs $graphs): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new AddGraphsCommand(new AddGraphs($access, $graphs, $graphs), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(AddGraphsCommandFixture::class);

test('a success prints the original line for each graph', function (): void {
    $graphs = new InMemoryGraphs(indexes: ['1', '2'], existing: ['3:7:2' => 41]);
    $tester = $this->tester($graphs);

    expect($tester->execute(['--host-id' => '7', '--graph-type' => 'cg', '--graph-template-id' => '3', '--force' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Graph Added - Graph[101] - DS[201]\n");
    expect($tester->execute(['--host-id' => '7', '--graph-type' => 'ds', '--graph-template-id' => '3', '--snmp-query-id' => '1', '--snmp-query-type-id' => '2', '--snmp-field' => ['ifName'], '--snmp-value' => ['eth0']]))->toBe(0);
    expect($tester->getDisplay())->toBe("Graph Added - Graph[102] - DS[502, 202]\nNOTE: Not Adding Graph - this graph already exists - graph-id: (41) - data-source-id: (1041)\n");
});

test('an existing template graph is a note and exit one', function (): void {
    $tester = $this->tester(new InMemoryGraphs(existing: ['3:7' => 41]));

    expect($tester->execute(['--host-id' => '7', '--graph-type' => 'cg', '--graph-template-id' => '3']))->toBe(1);
    expect($tester->getDisplay())->toBe("NOTE: Not Adding Graph - this graph already exists - graph-id: (41) - data-source-id: (1041)\n");
});

test('a graph the whitelist refuses prints its line and exits zero', function (): void {
    $tester = $this->tester(new InMemoryGraphs(refuseFrom: 1));

    expect($tester->execute(['--host-id' => '7', '--graph-type' => 'cg', '--graph-template-id' => '3']))->toBe(0);
    expect($tester->getDisplay())->toBe("Graph Not Added due to whitelist check failure.\n");
});

test('each refusal prints the original lines', function (): void {
    $tester = $this->tester(new InMemoryGraphs());
    $cg = ['--graph-type' => 'cg'];
    $cases = [
        [['--host-id' => '9'] + $cg, "ERROR: Unknown Host ID (9)\nTry --list-hosts\n"],
        [$cg, "ERROR: Unknown Host ID (0)\nTry --list-hosts\n"],
        [['--host-id' => '7'] + $cg, "ERROR: Unknown graph-template-id (0)\nTry --list-graph-templates\n"],
        [['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'xx'], "ERROR: Graph Types must be either 'cg' or 'ds'\n"],
        [['--snmp-query-id' => '9'], "ERROR: Unknown snmp-query-id (9)\nTry --list-snmp-queries\n"],
        [['--snmp-query-id' => '1', '--snmp-query-type-id' => '9'], "ERROR: Unknown snmp-query-type-id (9)\nTry --snmp-query-id=1 --list-query-types\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName'], '--snmp-value' => ['eth0'], '--snmp-value-regex' => ['^e']], "ERROR: You can't supply --snmp-value and --snmp-value-regex at the same time\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName', 'ifStatus'], '--snmp-value' => ['eth0']], "ERROR: number of --snmp-field and --snmp-value does not match\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName'], '--snmp-value-regex' => ['^e', '^l']], "ERROR: number of --snmp-field (1) and --snmp-value-regex (2) does not match\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName']], "ERROR: You must supply a --snmp-value or --snmp-value-regex option with --snmp-field\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['x'], '--snmp-value' => ['y']], "ERROR: Unknown snmp-field Array for host 7\nTry --list-snmp-fields\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName'], '--snmp-value' => ['y']], "ERROR: Unknown snmp-value for field ifName - y\nTry --snmp-field=ifName --list-snmp-values\n"],
        [['--host-id' => '7', '--graph-type' => 'dq', '--snmp-field' => ['ifName'], '--snmp-value-regex' => ['^z']], "ERROR: Unknown snmp-value for field ifName - \nTry --snmp-field=ifName --list-snmp-values\n"],
        [['--host-id' => '7', '--list-snmp-values' => true], "ERROR: You must supply an snmp-field before you can list its values\nTry --list-snmp-fields\n"],
        [['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'cg', '--input-fields' => 'zz=1'], "ERROR: Unknown input-field (zz)\nTry --list-input-fields\n"],
        [['--list-input-fields' => true], "ERROR: You must supply an graph-template-id before you can list its input fields\nTry --graph-template-id=[ID] --list-input-fields\n"],
        [['--list-graph-templates' => true, '--host-template-id' => '9'], "ERROR: You must supply a valid --host-template-id before you can list its graph templates\nTry --list-graph-template-id --host-template-id=[ID]\n"],
    ];
    foreach ($cases as [$arguments, $expected]) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect($tester->getDisplay())->toBe($expected, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
});

test('a missing data query option prints the message and then the help', function (): void {
    $tester = $this->tester(new InMemoryGraphs());

    expect($tester->execute(['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'ds']))->toBe(1);
    self::assertStringStartsWith("ERROR: For graph-type of 'ds' you must supply more options\nKadupul Add Graphs Utility, Version ", $tester->getDisplay());
    expect($tester->getDisplay())->toContain("\nusage: add_graphs.php --graph-type=[cg|ds] --graph-template-id=[ID]\n");
});

test('no index names the fields the values and the device', function (): void {
    $tester = $this->tester(new InMemoryGraphs(indexes: []));

    expect($tester->execute(['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'ds', '--snmp-query-id' => '1', '--snmp-query-type-id' => '2', '--snmp-field' => ['ifName', 'ifStatus'], '--snmp-value' => ['a', 'b']]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Could not find one of more snmp-fields ifName,ifStatus with values (a,b) for host-id 7 (core1)\nTry --host-id=7 --list-snmp-fields\n");
});

test('a repeated option and a bad reindex method are refused before anything is read', function (): void {
    $graphs = new InMemoryGraphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--host-id' => '7', '--repeated' => ['host-id']]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Multiple values specified for non-multi argument: (host-id)\n\n");
    expect($tester->execute(['--reindex-method' => 'sideways']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: You must supply a valid reindex method for this graph!\n");
    foreach ([['none', 0], ['UPTIME', 1], ['Index', 2], ['fields', 3], ['0', 0], ['2', 2], ['1.5', 2]] as [$method, $expected]) {
        $tester->execute(['--host-id' => '8', '--graph-template-id' => '3', '--graph-type' => 'ds', '--snmp-query-id' => '1', '--snmp-query-type-id' => '2', '--snmp-field' => ['ifName'], '--snmp-value' => ['a'], '--reindex-method' => $method]);
        expect((int) explode(':', (string) end($graphs->associations))[2])->toBe($expected, "method {$method}");
    }
});

test('the list modes print their tables and quiet drops the frame', function (): void {
    $tester = $this->tester(new InMemoryGraphs());

    expect($tester->execute(['--list-hosts' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Devices: (id, hostname, template, description)\n7\tcore1\t2\tCore router\n8\tsw1\t0\tSwitch\n\n");
    expect($tester->execute(['--list-graph-templates' => true, '--no-headers' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("3\tTraffic\n4\tLoad\n");
    expect($tester->execute(['--list-input-fields' => true, '--graph-template-id' => '4']))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Input Fields: (name, default, description)\n9:index_type\t\tIndex Type\n9:index_value\tx\tIndex Value\n\n");
    expect($tester->execute(['--list-snmp-queries' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known SNMP Queries: (id, name)\n1\tInterfaces\n\n");
    expect($tester->execute(['--list-query-types' => true, '--snmp-query-id' => '1']))->toBe(0);
    expect($tester->getDisplay())->toBe("Known SNMP Query Types: (id, name)\n2\tTraffic\n\n");
    expect($tester->execute(['--list-snmp-fields' => true, '--host-id' => '7']))->toBe(0);
    expect($tester->getDisplay())->toBe("Known SNMP Fields for host-id 7: (name)\nifName\nifStatus\n\n");
    expect($tester->execute(['--list-snmp-values' => true, '--host-id' => '7', '--snmp-field' => ['ifStatus', 'ifStatus']]))->toBe(0);
    expect($tester->getDisplay())->toBe(str_repeat("Known SNMP Values for Field  and host-id 7: (name)\nUp\nDown\n\n", 2));
});

test('the operator needs the graphs realm in every mode', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $graphs = new InMemoryGraphs();
    $tester = $this->tester($graphs);

    foreach ([['--host-id' => '7', '--graph-type' => 'cg', '--graph-template-id' => '3'], ['--list-hosts' => true], ['--list-graph-templates' => true], ['--list-snmp-queries' => true]] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect($graphs->drafts)->toBe([]);
});

test('a failed write keeps what was printed and writes the failure to standard error', function (): void {
    $tester = $this->tester(new InMemoryGraphs(indexes: ['1', '2'], failFrom: 2));

    expect($tester->execute(['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'ds', '--snmp-query-id' => '1', '--snmp-query-type-id' => '2', '--snmp-field' => ['ifName'], '--snmp-value' => ['a']], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("Graph Added - Graph[101] - DS[501, 201]\n");
    expect($tester->getErrorOutput())->toBe("ERROR: Failed to create the graph.\n");
});

test('json reports the outcome and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryGraphs());
    expect($tester->execute(['--host-id' => '7', '--graph-type' => 'cg', '--graph-template-id' => '3', '--json' => true]))->toBe(0);
    $report = json_decode($tester->getDisplay(), true);
    expect([$report['status'], $report['graphs'][0]['result'], $report['graphs'][0]['graph_id']])->toBe(['ok', 'created', 101]);
    expect($tester->execute(['--list-snmp-queries' => true, '--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true)['snmp_queries'])->toBe([['id' => 1, 'name' => 'Interfaces']]);

    $this->presentation = new CliPresentation();
    expect($this->tester(new InMemoryGraphs())->execute(['--host-id' => '7', '--graph-template-id' => '3', '--graph-type' => 'xx']))->toBe(Command::INVALID);
    expect($this->tester(new InMemoryGraphs())->execute(['--host-id' => '9', '--graph-type' => 'cg']))->toBe(Command::FAILURE, 'an unknown device is a refusal, not bad input');
});

test('the old arguments are read as the script did', function (): void {
    $arguments = new AddGraphsLegacyArguments();

    expect($arguments->translate(['--host-id', '--force', '--quiet', '--snmp-field=a', '--snmp-field=b']))->toBe([['--host-id' => '', '--force' => true, '--no-headers' => true, '--snmp-field' => ['a', 'b']], null]);
    expect($arguments->translate(['--graph-title=b=c']))->toBe([['--graph-title' => 'b=c'], null]);
    expect($arguments->translate(['--host-id=1', '--force', '--host-id=2', '--force']))->toBe([['--host-id' => '1', '--force' => true, '--repeated' => ['host-id', 'force']], null], 'repeated options, in the order they first appeared');
    expect($arguments->translate(['--snmp-value-regex=']))->toBe([['--snmp-value-regex' => ['']], null]);
    expect($arguments->translate(['--host-id=']))->toBe([[], null], 'an option written with nothing after the equals sign was not seen');
    expect($arguments->translate([])[1])->toBe(LegacyRequest::Usage);
    expect($arguments->translate(['--host-id=1', '-V', '--bogus'])[1])->toBe(LegacyRequest::Version, 'the run ended at the version flag');
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Argument: (bogus)', '']);
    $this->expectException(InvalidLegacyArgument::class);
    $arguments->translate(['--bogus']);
});

test('invalid SNMP value expressions stop graph creation before any writes', function (): void {
    $graphs = new InMemoryGraphs();
    $tester = $this->tester($graphs);
    foreach (['', '[', 'a;b', str_repeat('a', 51)] as $invalid) {
        expect($tester->execute(['--snmp-value-regex' => ['eth0|eth1', $invalid]]))->toBe(Command::FAILURE);
        expect($tester->getDisplay())->toContain('ERROR: --snmp-value-regex');
    }
    expect($graphs->associations)->toBe([]);
    expect($tester->execute([
        '--list-snmp-values' => true, '--host-id' => '7',
        '--snmp-field' => ['ifName'], '--snmp-value-regex' => ['^(Gi0/1|eth[0-9]{1,2})$'],
    ]))->toBe(Command::SUCCESS);
    $this->presentation = new CliPresentation();
    expect($this->tester($graphs)->execute(['--snmp-value-regex' => ['[']]))->toBe(Command::INVALID);
});
