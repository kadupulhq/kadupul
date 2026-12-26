<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ListRemovalChoices;
use Kadupul\Graphing\Application\Command\RemoveGraphs;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\Graphing\Application\Port\CatalogChoice;
use Kadupul\Graphing\Application\Port\CatalogDevice;
use Kadupul\Graphing\Infrastructure\Symfony\RemoveGraphsCommand;
use Kadupul\Graphing\Infrastructure\Symfony\RemoveGraphsLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphRemoval;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class RemoveGraphsCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-remove-graphs-command-');
        $this->db = $this->operatorDatabase(8, 5);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function graphs(): InMemoryGraphRemoval
    {
        return new InMemoryGraphRemoval(
            [new GraphTitle(10, 'Core traffic'), new GraphTitle(11, 'Edge traffic')],
            [new CatalogDevice(3, 'core1', 2, 'Core router')],
            [new CatalogChoice(2, 'Router')],
            [new CatalogChoice(5, 'Traffic'), new CatalogChoice(6, 'Errors')],
        );
    }

    protected function tester(InMemoryGraphRemoval $graphs): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new RemoveGraphsCommand(new RemoveGraphs($access, $graphs, $graphs), new ListRemovalChoices($access, $graphs), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(RemoveGraphsCommandFixture::class);

test('a count prints one line and points at list and force', function (): void {
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--host-id' => ['3']]))->toBe(0);
    expect($tester->getDisplay())->toBe("There are 2 Graphs to Remove.  Use the --force option to remove these Graphs.\n  Use the --list option to view the list of Graphs\n");
    expect($graphs->batches)->toBe([]);
    expect($graphs->filters[0]->hostIds)->toBe([3]);
});

test('a listing needs no selector', function (): void {
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--list' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("There are 2 Graphs to Remove.  Use the --force option to remove these Graphs.\nID\tGraphName\n10\tCore traffic\n11\tEdge traffic\n");
});

test('force removes data sources unless preserved', function (): void {
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);
    expect($tester->execute(['--all' => true, '--force' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("There are 2 Graphs to Remove.  Data Sources will be removed if possible.\nDelete Operation Completed\n");

    expect($tester->execute(['--all' => true, '--force' => true, '--preserve' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("There are 2 Graphs to Remove.  Data Sources will be preserved.\nDelete Operation Completed\n");
    expect($graphs->batches)->toBe([[10, 11], [10, 11]]);
    expect($graphs->kept)->toBe([false, true]);
});

test('no selector is refused and nothing is read', function (): void {
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--force' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: The options specified will remove all graphs.  To do this you must use the --all option.  Exiting\n");
    expect($graphs->filters)->toBe([]);
});

test('nothing matching says so and exits one', function (): void {
    $tester = $this->tester(new InMemoryGraphRemoval());

    expect($tester->execute(['--all' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("No matching Graphs found.\n");
});

test('checks run in the original order', function (): void {
    $tester = $this->tester($this->graphs());

    // Expressions come first, then --list with --force, then template, graph template and device ids.
    expect($tester->execute(['--graph-regex' => ['||'], '--list' => true, '--force' => true, '--host-id' => ['x']]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Regex specified '||', is not a valid Regex!\n");

    expect($tester->execute(['--list' => true, '--force' => true, '--host-id' => ['x']]))->toBe(1);
    expect($tester->getDisplay())->toBe("The --list and --force options are mutually exclusive.  Pick on or the other.\n");

    expect($tester->execute(['--host-id' => ['x'], '--graph-template-id' => ['y'], '--host-template-id' => ['0']]))->toBe(1);
    expect($tester->getDisplay())->toBe("FATAL: Host Template ID 0 is invalid\n");

    expect($tester->execute(['--host-id' => ['x'], '--graph-template-id' => ['-1']]))->toBe(1);
    expect($tester->getDisplay())->toBe("FATAL: Graph Template ID -1 is invalid\n");

    expect($tester->execute(['--host-id' => ['']]))->toBe(1);
    expect($tester->getDisplay())->toBe("FATAL: Host ID  is invalid\n");
});

test('the list modes print their tables', function (): void {
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--list-hosts' => true, '--host-template-id' => ['2']]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Devices: (id, hostname, template, description)\n3\tcore1\t2\tCore router\n\n");
    expect($graphs->templateFilters)->toBe([[2]]);

    expect($tester->execute(['--list-host-templates' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Valid Device Templates: (id, name)\n0\tNone\n2\tRouter\n\n");

    expect($tester->execute(['--list-graph-templates' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Graph Templates: (id, name)\n5\tTraffic\n6\tErrors\n\n");
});

test('list hosts wins over the other list modes', function (): void {
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--list-graph-templates' => true, '--list-hosts' => true, '--list-host-templates' => true]))->toBe(0);
    self::assertStringStartsWith('Known Devices:', $tester->getDisplay());
});

test('an operator without graph access is denied in every mode', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    foreach ([['--all' => true, '--force' => true], ['--list' => true], ['--list-hosts' => true], ['--list-host-templates' => true]] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1);
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect($graphs->batches)->toBe([]);
});

test('json reports the match and the data source choice', function (): void {
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--all' => true, '--force' => true, '--preserve' => true, '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['status'], $json['mode'], $json['matched'], $json['removed'], $json['data_sources']])->toBe(['ok', 'remove', 2, 2, 'kept']);
});

test('quiet and graph type are named as invalid and the run goes on', function (): void {
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--host-id' => ['3'], '--ignored' => ['graph-type', 'quiet']]))->toBe(0);
    expect($tester->getDisplay())->toBe("ERROR: Invalid Argument: (graph-type)\n\nERROR: Invalid Argument: (quiet)\n\nThere are 2 Graphs to Remove.  Use the --force option to remove these Graphs.\n  Use the --list option to view the list of Graphs\n");
});

test('bin console rejects invalid input as invalid', function (): void {
    $this->presentation = new CliPresentation();
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--list' => true, '--force' => true]))->toBe(Command::INVALID);
});

test('each legacy selector reaches the active command', function (): void {
    foreach ([
        ['--host-id=5', 'hostIds', [5]],
        ['--host-template-id=4', 'hostTemplateIds', [4]],
        ['--graph-template-id=3', 'graphTemplateIds', [3]],
        ['--graph-regex=^edge', 'patterns', ['^edge']],
    ] as [$argument, $field, $expected]) {
        $graphs = $this->graphs();
        [$input, $request] = (new RemoveGraphsLegacyArguments())->translate([$argument]);

        expect($request)->toBeNull();
        expect($this->tester($graphs)->execute($input))->toBe(0);
        expect($graphs->filters)->toHaveCount(1);
        expect($graphs->filters[0]->{$field})->toBe($expected);
        expect($graphs->filters[0]->all)->toBeFalse();
        expect($graphs->batches)->toBe([]);
    }
});

test('combined and repeated legacy selectors reach the active command', function (): void {
    $graphs = $this->graphs();
    [$input] = (new RemoveGraphsLegacyArguments())->translate(['--host-id=5', '--host-id=7', '--host-id=9', '--graph-template-id=3']);

    expect($this->tester($graphs)->execute($input))->toBe(0);
    expect($graphs->filters)->toHaveCount(1);
    expect($graphs->filters[0]->hostIds)->toBe([5, 7, 9]);
    expect($graphs->filters[0]->graphTemplateIds)->toBe([3]);
});

test('legacy help describes the active selector safety contract', function (): void {
    $help = implode("\n", (new RemoveGraphsLegacyArguments())->help());
    self::assertStringNotContainsString('Mandatory', $help);
    self::assertStringNotContainsString('you must provide from one to many graph-template-id', $help);
    self::assertStringNotContainsString('the one mode that accepts no', $help);
    self::assertStringNotContainsString('\\', $help);
    expect($help)->toContain('refused');
    expect($help)->toContain('lists every Graph');
    $start = strpos($help, 'usage: remove_graphs.php');
    $end = strpos($help, 'Kadupul utility');
    self::assertNotFalse($start);
    self::assertNotFalse($end);
    $usage = substr($help, $start, $end - $start);
    expect(substr_count($usage, ']'))->toBe(substr_count($usage, '['));
    foreach (['--graph-template-id', '--host-template-id', '--host-id', '--graph-regex', '--all', '--list', '--force', '--preserve'] as $option) {
        expect($usage)->toContain($option);
    }
});

test('the old flags become lists and an empty value is kept', function (): void {
    [$input, $request] = (new RemoveGraphsLegacyArguments())->translate(['--host-id=1', '--host-id=2', '--graph-regex', '--all', '--list-hosts']);

    expect($request)->toBeNull();
    expect($input)->toBe(['--all' => true, '--list-hosts' => true, '--host-id' => ['1', '2'], '--graph-regex' => ['']]);
    // "--host-id=" with nothing after the "=" was not seen by getopt(), so it is dropped.
    expect((new RemoveGraphsLegacyArguments())->translate(['--host-id=', '--graph-regex='])[0])->toBe([]);
    expect((new RemoveGraphsLegacyArguments())->translate([])[1])->toBe(LegacyRequest::Help);
    expect((new RemoveGraphsLegacyArguments())->translate(['--quiet', '--graph-type=x'])[0])->toBe(['--ignored' => ['quiet', 'graph-type']]);
});

test('an unknown flag is refused and help is a special request', function (): void {
    $arguments = new RemoveGraphsLegacyArguments();
    expect($arguments->translate(['--all', '--help'])[1])->toBe(LegacyRequest::Help);
    $this->expectException(InvalidLegacyArgument::class);
    $arguments->translate(['--bogus']);
});
