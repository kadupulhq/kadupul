<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ReorderDataQueries;
use Kadupul\Graphing\Application\Port\DataQueryIndexItem;
use Kadupul\Graphing\Infrastructure\Symfony\ReorderDataQueriesCommand;
use Kadupul\Graphing\Infrastructure\Symfony\ReorderDataQueriesLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataQueryIndexes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class ReorderDataQueriesCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected const string WARNING = "WARNING: Do not interrupt this script.  Reordering can take quite some time\n";

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-reorder-data-query-command-');
        // User 1, admin, holds Console Access (8) and Devices (3).
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
    }

    protected function tester(InMemoryDataQueryIndexes $indexes, bool $collector = false): CommandTester
    {
        $topology = $this->createStub(CollectorTopology::class);
        $topology->method('isRemoteCollector')->willReturn($collector);
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $topology, $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new ReorderDataQueriesCommand(new ReorderDataQueries($access, $indexes, $indexes), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }

    protected function versionLine(): string
    {
        return 'Kadupul Reorder Data Query Utility, Version 1.3.0 (DB: 1.3.0), Copyright (C) 2004-2031 The Cacti Group';
    }

    protected function help(): string
    {
        return $this->versionLine() . "\n\n"
            . "usage: reorder_data_query.php --host-id=[id|all] --qid=[query_id|all] [--debug|-d]\n\n"
            . "A utility to Re-order Kadupul Data Queries for a Device or system in batch mode.\n\n"
            . "Required:\n"
            . "    --host-id=N|all - The Device id to be reindexed, or 'all' for every Device.\n"
            . "    --qid=query_id|all - The query id to reindex, or 'all' for every query.\n\n"
            . "Optional:\n"
            . "    --debug | -d   - Display verbose output during execution\n\n";
    }

    protected static function two(?int $stopsAt = null): InMemoryDataQueryIndexes
    {
        return new InMemoryDataQueryIndexes([new DataQueryIndexItem(7, 11, '3', 40, '4'), new DataQueryIndexItem(8, 12, 'eth0 ', 41, null)], $stopsAt);
    }
}

pest()->extend(ReorderDataQueriesCommandFixture::class);

test('legacy prints one dot per item without a trailing newline', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all']))->toBe(0);
    expect($tester->getDisplay())->toBe(self::WARNING . '..');
});

test('legacy with nothing selected prints only the warning', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(new InMemoryDataQueryIndexes([]));

    expect($tester->execute(['--qid' => '5']))->toBe(0);
    expect($tester->getDisplay())->toBe(self::WARNING);
});

test('legacy debug counts then describes each item as the script did', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all', '--debug' => true]))->toBe(0);
    // Note the missing quote before the first index: the script printed it that way.
    expect($tester->getDisplay())->toBe(self::WARNING . "DEBUG: There are '2' data query index items to run\n"
        . "DEBUG: Data Query #'1' host: '7' SNMP Query Id: '11' Index: 3' Index On: ifName11\n"
        . "DEBUG: Data Query #'2' host: '8' SNMP Query Id: '12' Index: eth0 ' Index On: ifName12\n");
});

test('a sort field that cannot be determined prints its dot then the error and exits one', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $tester = $this->tester(self::two(1));

    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all']))->toBe(1);
    expect($tester->getDisplay())->toBe(self::WARNING . '..' . "ERROR: Unable to determine sort field for Device[8] and DQ[12].\n");
});

test('the host defaults to all when only the query is given', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $indexes = self::two();
    $this->tester($indexes)->execute(['--qid' => '11']);

    expect([$indexes->selections[0]->hostId, $indexes->selections[0]->queryId])->toBe([null, 11]);
});

test('legacy refuses a bad selector on stderr without touching anything', function (): void {
    $this->presentation->forLegacy(LegacyRequest::Run);
    $indexes = self::two();
    $tester = $this->tester($indexes);

    expect($tester->execute(['--host-id' => '0', '--qid' => 'all']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: --host-id must be a positive integer or 'all'.\n");
    expect($tester->execute(['--host-id' => 'all']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: --qid must be a positive query ID or 'all'.\n");
    expect($tester->execute(['--debug' => true]))->toBe(1);
    expect($indexes->selections)->toBe([]);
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

test('a remote collector is refused before anything else help included', function (): void {
    foreach ([LegacyRequest::Run, LegacyRequest::Help] as $request) {
        $this->presentation->forLegacy($request);
        $indexes = self::two();
        $tester = $this->tester($indexes, collector: true);

        expect($tester->execute(['--host-id' => 'all', '--qid' => 'all']))->toBe(1);
        expect($tester->getDisplay())->toBe("FATAL: This utility is designed for the main Data Collector only\n");
        expect([$indexes->selections, $indexes->runs])->toBe([[], []]);
    }
});

test('json lists the counts and names where a run stopped', function (): void {
    $tester = $this->tester(self::two());
    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all', '--json' => true]))->toBe(0);
    expect(json_decode($tester->getDisplay(), true))->toBe(['status' => 'ok', 'database' => 'local', 'dry_run' => false, 'selected' => 2, 'reordered' => 2]);

    $short = $this->tester(self::two(1));
    expect($short->execute(['--host-id' => 'all', '--qid' => 'all', '--json' => true]))->toBe(1);
    $json = json_decode($short->getDisplay(), true);
    expect([$json['status'], $json['reordered'], $json['stopped_at']])->toBe(['partial', 1, ['host_id' => 8, 'snmp_query_id' => 12]]);
});

test('a dry run reorders nothing', function (): void {
    $indexes = self::two();
    $tester = $this->tester($indexes);

    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all', '--dry-run' => true, '--json' => true]))->toBe(0);
    expect($indexes->runs)->toBe([]);
    expect(json_decode($tester->getDisplay(), true)['dry_run'])->toBeTrue();
});

test('an invalid selector is invalid input under bin console', function (): void {
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'x', '--qid' => 'all']))->toBe(Command::INVALID);
    expect($tester->getDisplay())->toContain("--host-id must be a positive integer or 'all'.");
});

test('an operator without realm3 is denied', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $tester = $this->tester(self::two());

    expect($tester->execute(['--host-id' => 'all', '--qid' => 'all', '--json' => true]))->toBe(1);
    expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
});

test('the legacy map keeps every flag and empty value the original accepted', function (): void {
    $map = new ReorderDataQueriesLegacyArguments();

    expect($map->translate(['--id=4', '-qid=x=y', '-d']))->toBe([['--host-id' => '4', '--qid' => 'x=y', '--debug' => true], null]);
    expect($map->translate(['--host-id', '--qid=']))->toBe([['--host-id' => '', '--qid' => ''], null]);
    expect($map->translate(['--debug', '-h']))->toBe([[], LegacyRequest::Help]);
    expect($map->translate(['-V']))->toBe([[], LegacyRequest::Version]);
    $this->expectException(InvalidLegacyArgument::class);
    $map->translate(['--host-id=1', '=2']);
});
