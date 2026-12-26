<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\BrokenGraphReport;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\RemoveBrokenGraphs;
use Kadupul\Graphing\Application\Port\BrokenGraphGroup;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\Graphing\Infrastructure\Symfony\RemoveBrokenGraphsCommand;
use Kadupul\Graphing\Infrastructure\Symfony\RemoveBrokenGraphsLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryBrokenGraphs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class RemoveBrokenGraphsCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected const string RULE = '-------------------------------------------------------------------------------------';

    protected const string QUERY = "Running Query to find Broken Graphs.  This Query may run for some time depending the number of Graph in your System\n";

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-remove-broken-command-');
        $this->db = $this->operatorDatabase(8, 5);
        $this->presentation = new CliPresentation();
    }

    protected function graphs(): InMemoryBrokenGraphs
    {
        return new InMemoryBrokenGraphs([new BrokenGraphGroup(1, 'Traffic', [new GraphTitle(10, 'Core traffic'), new GraphTitle(11, 'Edge traffic')])]);
    }

    protected function tester(InMemoryBrokenGraphs $graphs): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new RemoveBrokenGraphsCommand(new RemoveBrokenGraphs($access, $graphs, $graphs), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Remove Broken Graphs Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }

    protected function help(): string
    {
        return $this->versionLine() . "\n\nusage: remove_broken_graphs.php [--report | --remove] [-d|--debug]\n\n"
            . "A utility to remove broken graphs from Kadupul.  A broken Graph is one that.\n"
            . "lacks Data Sources.  This can happen from time to time when working with and modifying templates.\n"
            . "It's important to periodically run this utility especially on larger systems.\n\n"
            . "Optional:\n--report  - Display the Graph Templates and Count of Broken Graphs\n"
            . "--remove  - Remove the Broken Graphs as Reported using the --report Option\n"
            . "--debug   - Display verbose output during execution\n\n";
    }
}

pest()->extend(RemoveBrokenGraphsCommandFixture::class);

test('legacy report is the default and lists the graph ids', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::QUERY . "There are 1 Graph Templates with Broken Graphs.\n" . self::RULE . "\nBroken Graph Report\n" . self::RULE . "\n"
        . "Graph Template: Traffic, Contains '2' broken Graphs\nGraphs:\n" . self::RULE . "\n10, 11\n" . self::RULE . "\n");
    expect($graphs->batches)->toBe([]);
});

test('legacy remove names each graph by title and id and removes them', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--remove' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::QUERY . "There are 1 Graph Templates with Broken Graphs.\n" . self::RULE . "\nBroken Graph Report Removal\n" . self::RULE . "\n"
        . self::RULE . "\nStarted removing '2' broken Graphs for Graph Template Traffic\n" . self::RULE . "\n"
        . "Removing Graph Core traffic, \"10\"\nRemoving Graph Edge traffic, \"11\"\n" . self::RULE . "\nCompleted removing Graphs for Graph Template Traffic\n");
    expect($graphs->batches)->toBe([[10, 11]]);
});

test('legacy with nothing broken says so', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(new InMemoryBrokenGraphs([]));

    expect($tester->execute(['--remove' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::QUERY . "There are no Graph Templates with Broken Graphs.\n");
});

test('legacy refuses both modes with the help', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $graphs = $this->graphs();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--report' => true, '--remove' => true]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: The options --report and --remove are mutually exclusive\n" . $this->help());
    expect($graphs->reads)->toBe(0);
});

test('legacy help and version exit zero', function (): void {
    $tester = $this->tester($this->graphs());
    $this->presentation->forLegacy(LegacyRequest::Help);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->help());

    $this->presentation->forLegacy(LegacyRequest::Version);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n");
});

test('the graph ids wrap to the terminal width', function (): void {
    $ids = array_map(static fn(int $id): GraphTitle => new GraphTitle(1000 + $id, 't'), range(1, 40));
    $lines = (new RemoveBrokenGraphsLegacyArguments())->run(new BrokenGraphReport(OperatorDatabase::Local, [new BrokenGraphGroup(1, 'T', $ids)], false, 0), 40);

    // The wrapped list is the element after the second rule below 'Graphs:'.
    $wrapped = explode("\n", $lines[8]);
    expect(count($wrapped))->toBeGreaterThan(1);
    foreach ($wrapped as $line) {
        self::assertLessThanOrEqual(35, strlen($line));
    }
});

test('json lists the templates and a short removal exits one', function (): void {
    $tester = $this->tester($this->graphs());
    expect($tester->execute(['--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'removing' => false, 'broken' => 2, 'removed' => 0, 'templates' => [['graph_template_id' => 1, 'name' => 'Traffic', 'graphs' => [10, 11]]]]);

    $short = $this->tester(new InMemoryBrokenGraphs([new BrokenGraphGroup(1, 'T', [new GraphTitle(10, 'a'), new GraphTitle(11, 'b')])], 1));
    expect($short->execute(['--json' => true, '--remove' => true]))->toBe(1);
    expect(json_decode($short->getDisplay(), true)['status'])->toBe('partial');
});

test('bin console rejects both modes as invalid input', function (): void {
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--report' => true, '--remove' => true]))->toBe(Command::INVALID);
    expect($tester->getDisplay())->toContain('mutually exclusive');
});

test('an operator without realm5 is denied', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $tester = $this->tester($this->graphs());

    expect($tester->execute(['--json' => true, '--remove' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
});
