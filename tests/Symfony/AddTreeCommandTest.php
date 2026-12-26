<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\AddTree;
use Kadupul\Graphing\Application\Command\AddTreeNode;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ListTreeChoices;
use Kadupul\Graphing\Infrastructure\Symfony\AddTreeCommand;
use Kadupul\Graphing\Infrastructure\Symfony\AddTreeLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryTrees;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class AddTreeCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-add-tree-command-');
        $this->db = $this->operatorDatabase(8, 4);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryTrees $trees): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new AddTreeCommand(new AddTree($access, $trees, $trees), new AddTreeNode($access, $trees, $trees), new ListTreeChoices($access, $trees), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(AddTreeCommandFixture::class);

test('a success prints the original line and the new ids', function (): void {
    $trees = new InMemoryTrees();
    $tester = $this->tester($trees);

    expect($tester->execute(['--type' => 'tree', '--name' => ' New ', '--sort-method' => 'numeric']))->toBe(0);
    expect($tester->getDisplay())->toBe("Tree Created - tree-id: (6)\n");
    expect($trees->trees)->toBe(['New:3'], 'the name is trimmed');
    expect($tester->execute(['--type' => 'node', '--node-type' => 'header', '--tree-id' => '5', '--name' => 'Edge']))->toBe(0);
    expect($tester->getDisplay())->toBe("Added Node node-id: (20)\n");
});

test('each node refusal prints the original line and exits one', function (): void {
    $tester = $this->tester(new InMemoryTrees());
    $header = ['--type' => 'node', '--node-type' => 'header', '--name' => 'Edge'];
    $cases = [
        [$header + ['--tree-id' => '0'], "ERROR: You must supply an existing --tree-id before creating a node.\n"],
        [$header + ['--tree-id' => '6'], "ERROR: Tree 6 does not exist. Try --list-trees\n"],
        [$header + ['--tree-id' => '5', '--parent-node' => 'x'], "ERROR: parent-node x must be a non-negative integer\n"],
        [$header + ['--tree-id' => '5', '--parent-node' => '99'], "ERROR: parent-node 99 does not exist in tree 5.\n"],
        [$header + ['--tree-id' => '5', '--parent-node' => '11'], "ERROR: parent-node 11 is not a header in tree 5.\n"],
        [['--type' => 'node', '--node-type' => 'graph', '--tree-id' => '5', '--graph-id' => '9'], "ERROR: No such graph-id (9) exists. Try --list-graphs\n"],
        [['--type' => 'node', '--node-type' => 'site', '--tree-id' => '5', '--site-id' => '9'], "ERROR: No such site-id (9) exists. Try --list-sites\n"],
        [['--type' => 'node', '--node-type' => 'host', '--tree-id' => '5', '--host-id' => '9'], "ERROR: No such host-id (9) exists. Try --list-hosts\n"],
        [['--type' => 'tree', '--name' => 'Main'], "ERROR: Not adding tree - it already exists - tree-id: (5)\n"],
    ];
    foreach ($cases as [$arguments, $expected]) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect($tester->getDisplay())->toBe($expected);
    }
});

test('an argument error prints the message and then the help', function (): void {
    $tester = $this->tester(new InMemoryTrees());

    foreach ([['--type' => 'forest'], ['--type' => 'tree'], ['--type' => 'tree', '--name' => '0'], ['--type' => 'tree', '--name' => 'x', '--sort-method' => 'random'], ['--type' => 'node', '--node-type' => 'leaf'], ['--type' => 'node', '--node-type' => 'header', '--tree-id' => '5']] as $arguments) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('ERROR: ', $tester->getDisplay());
        expect($tester->getDisplay())->toContain("usage: add_tree.php  --type=[tree|node]");
    }
    $tester->execute(['--type' => 'forest']);
    self::assertStringStartsWith("ERROR: Unknown type: (forest)\nKadupul Add Tree Utility, Version ", $tester->getDisplay());
});

test('a failed worker prints the failure line', function (): void {
    $tester = $this->tester(new InMemoryTrees(fails: true));

    expect($tester->execute(['--type' => 'node', '--node-type' => 'header', '--tree-id' => '5', '--name' => 'Edge'], ['capture_stderr_separately' => true]))->toBe(1);
    expect($tester->getErrorOutput())->toBe("ERROR: Failed to create the node.\n");
    expect($tester->getDisplay())->toBe('');
});

test('the list modes print their tables and quiet drops the frame', function (): void {
    $tester = $this->tester(new InMemoryTrees());

    expect($tester->execute(['--list-sites' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Sites: (id, name)\n2\tBerlin\n\n");
    expect($tester->execute(['--list-trees' => true, '--no-headers' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("5\tAlphabetic Ordering\tMain\n");
    expect($tester->execute(['--list-nodes' => true, '--tree-id' => '5']))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Tree Nodes: (type, id, parentid, title, attribs)\nHeader\t10\tN/A\tCore\tAlphabetic Ordering\t\nGraph\t11\t10\tTraffic\t\nDevice\t12\t10\tcore1\tGraph Template\t\n\n");
    expect($tester->execute(['--list-nodes' => true, '--tree-id' => '5', '--parent-node' => '10']))->toBe(0);
    self::assertStringStartsWith("Header\t10\t", $tester->getDisplay(), 'below the root there is no heading');
    expect($tester->execute(['--list-graphs' => true, '--host-id' => '7']))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Device Graphs: (id, name, template)\n3\tcore1 - Traffic\tTraffic\t\n\n");
    expect($tester->execute(['--list-trees' => true, '--list-hosts' => true]))->toBe(0);
    self::assertStringStartsWith('Known Devices:', $tester->getDisplay(), 'the script tried devices before trees');
});

test('listing graphs needs a device that is not zero', function (): void {
    $tester = $this->tester(new InMemoryTrees());

    foreach ([[], ['--host-id' => '0'], ['--host-id' => '0.0']] as $extra) {
        expect($tester->execute(['--list-graphs' => true] + $extra))->toBe(1);
        expect($tester->getDisplay())->toBe("ERROR: You must supply a host_id before you can list its graphs\nTry --list-hosts\n");
    }
    expect($tester->execute(['--list-graphs' => true, '--host-id' => '']))->toBe(0, 'an empty id is not zero to PHP 8');
});

test('the operator needs the trees realm in every mode', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 4');
    $trees = new InMemoryTrees();
    $tester = $this->tester($trees);

    foreach ([['--type' => 'tree', '--name' => 'New'], ['--type' => 'node', '--node-type' => 'header', '--tree-id' => '5', '--name' => 'a'], ['--list-sites' => true], ['--list-hosts' => true], ['--list-trees' => true], ['--list-nodes' => true], ['--list-graphs' => true, '--host-id' => '7']] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect([$trees->trees, $trees->nodes])->toBe([[], []]);
});

test('json reports the outcome and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryTrees());
    expect($tester->execute(['--type' => 'tree', '--name' => 'New', '--json' => true]))->toBe(0);
    expect([json_decode($tester->getDisplay(), true)['status'], json_decode($tester->getDisplay(), true)['tree_id']])->toBe(['created', 6]);

    $this->presentation = new CliPresentation();
    expect($this->tester(new InMemoryTrees())->execute(['--type' => 'forest']))->toBe(Command::INVALID);
    expect($this->tester(new InMemoryTrees())->execute(['--type' => 'tree', '--name' => 'Main']))->toBe(Command::FAILURE, 'a name that is taken is a refusal, not bad input');
});

test('the old arguments are read as the script did', function (): void {
    $arguments = new AddTreeLegacyArguments();

    expect($arguments->translate(['--type=tree', '--name', '--list-trees=yes', '--quiet']))->toBe([['--type' => 'tree', '--name' => '', '--list-trees' => true, '--no-headers' => true], null]);
    expect($arguments->translate(['--name=b=c']))->toBe([['--name' => 'b=c'], null]);
    expect($arguments->translate([])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['--type=tree', '-V', '--bogus'])[1])->toBe(LegacyRequest::Version, 'the run ended at the version flag');
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Argument: (--bogus)', '']);
    $this->expectException(InvalidLegacyArgument::class);
    $arguments->translate(['-d']);
});
