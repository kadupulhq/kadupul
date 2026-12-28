<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ReapplyGraphTitles;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\Graphing\Infrastructure\Symfony\ReapplyGraphTitlesCommand;
use Kadupul\Graphing\Infrastructure\Symfony\ReapplyGraphTitlesLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphTitles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class ReapplyGraphTitlesCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected const string WARNING = "WARNING: Do not interrupt this script.  Interrupting during rename can cause issues\n";

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-reapply-titles-command-');
        // User 1, admin, holds Console Access (8) and Graphs (5).
        $this->db = $this->operatorDatabase(8, 5);
        $this->presentation = new CliPresentation();
    }

    protected function tester(InMemoryGraphTitles $graphs): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new ReapplyGraphTitlesCommand(new ReapplyGraphTitles($access, $graphs, $graphs), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Reapply graph Names Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }

    protected function help(): string
    {
        return $this->versionLine() . "\n\n"
            . "usage: poller_graphs_reapply_names.php --host-id=<id|all|N1,N2,...> [--filter=<string>] [--debug]\n\n"
            . "A utility to reapply Kadupul Graph naming rules to existing Graphs in bulk.\n\n"
            . "Required:\n"
            . "    --host-id=id|all|N1,N2,... - The device ID, 'all' or a comma-separated list of IDs\n"
            . "    --id and -id               - Aliases for --host-id\n\n"
            . "Optional:\n"
            . "    --filter=string            - A Graph Template name or Graph Title to search for\n"
            . "    --debug                    - Display verbose output during execution\n\n";
    }

    /** @return InMemoryGraphTitles */
    protected static function two(): InMemoryGraphTitles
    {
        return new InMemoryGraphTitles([new GraphTitle(4, 'Traffic'), new GraphTitle(9, 'Load')]);
    }
}

pest()->extend(ReapplyGraphTitlesCommandFixture::class);

test('legacy prints one dot per graph without a trailing newline', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all']))->toBe(0);
    expect($tester->getDisplay())->toBe(self::WARNING . '..');
});

test('legacy with nothing to rename ends after the warning', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(new InMemoryGraphTitles([]));

    expect($tester->execute(['--host-id' => '3']))->toBe(0);
    expect($tester->getDisplay())->toBe(self::WARNING);
});

test('legacy debug names each graph before and after', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all', '--debug' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe(self::WARNING . "DEBUG: There are '2' Graphs to rename\n"
        . "DEBUG: Graph Name 'Traffic' starting\nDEBUG: Graph Rename Done for Graph 'Traffic'\n"
        . "DEBUG: Graph Name 'Load' starting\nDEBUG: Graph Rename Done for Graph 'Load'\n");
});

test('the filter reaches the catalog as given including zero', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $graphs = self::two();
    $this->tester($graphs)->execute(['--host-id' => '1,2', '--filter' => '0']);

    expect([$graphs->selections[0]->hostIds, $graphs->selections[0]->filter])->toBe([[1, 2], '0']);
});

test('legacy refuses a bad selector without touching anything', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $graphs = self::two();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--host-id' => '0,1']))->toBe(1);
    expect($graphs->selections)->toBe([]);
    expect($tester->execute(['--debug' => true]))->toBe(1);
});

test('legacy with no arguments prints the error and the help', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two());

    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: You must supply input parameters\n\n" . $this->help());
});

test('legacy help and version exit zero', function (): void {
    $tester = $this->tester(self::two());
    $this->presentation->forLegacy(LegacyRequest::Help);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->help());

    $this->presentation->forLegacy(LegacyRequest::Version);
    expect($tester->execute([]))->toBe(0);
    expect($tester->getDisplay())->toBe($this->versionLine() . "\n");
});

test('json lists the graphs and a short run exits one', function (): void {
    $tester = $this->tester(self::two());
    expect($tester->execute(['--host-id' => 'all', '--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'dry_run' => false, 'selected' => 2, 'reapplied' => 2, 'graphs' => [4, 9]]);

    $short = $this->tester(new InMemoryGraphTitles([new GraphTitle(4, 'a'), new GraphTitle(9, 'b')], 1));
    expect($short->execute(['--host-id' => 'all', '--json' => true]))->toBe(1);
    expect(json_decode($short->getDisplay(), true)['status'])->toBe('partial');
});

test('a dry run renames nothing', function (): void {
    $graphs = self::two();
    $tester = $this->tester($graphs);

    expect($tester->execute(['--host-id' => 'all', '--dry-run' => true, '--json' => true]))->toBe(0);
    expect($graphs->batches)->toBe([]);
    expect(json_decode($tester->getDisplay(), true)['dry_run'])->toBeTrue();
});

test('an invalid selector is invalid input under bin console', function (): void {
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'x']))->toBe(Command::INVALID);
    expect($tester->getDisplay())->toContain('positive device IDs');
});

test('an operator without realm5 is denied', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all', '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
});

test('the legacy map keeps every flag and empty value the original accepted', function (): void {
    $map = new ReapplyGraphTitlesLegacyArguments();

    expect($map->translate(['--id=4,9']))->toBe([['--host-id' => '4,9'], null]);
    expect($map->translate(['-id=4', '-s=x=y', '-d']))->toBe([['--host-id' => '4', '--filter' => 'x=y', '--debug' => true], null]);
    expect($map->translate(['--host-id', '--filter=']))->toBe([['--host-id' => '', '--filter' => ''], null]);
    expect($map->translate(['--debug', '-h']))->toBe([[], LegacyRequest::Help]);
    expect($map->translate(['-V']))->toBe([[], LegacyRequest::Version]);
    $this->expectException(InvalidLegacyArgument::class);
    $map->translate(['--host-id=1', '=2']);
});
