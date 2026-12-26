<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\AttachGraphTemplate;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\ListAttachmentChoices;
use Kadupul\Graphing\Infrastructure\Symfony\AttachGraphTemplateCommand;
use Kadupul\Graphing\Infrastructure\Symfony\AttachGraphTemplateLegacyArguments;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphTemplateAssignment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

abstract class AttachGraphTemplateCommandFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected string $root;

    protected Connection $db;

    protected CliPresentation $presentation;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-add-graph-template-command-');
        $this->db = $this->operatorDatabase(8, 3);
        $this->presentation = new CliPresentation();
        $this->presentation->forLegacy(LegacyRequest::Run);
    }

    protected function tester(InMemoryGraphTemplateAssignment $assignment): CommandTester
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));
        $version = new InstallationVersion($this->root, $this->db, new Filesystem(), new MockClock('2031-06-01 00:00:00'));
        $command = new AttachGraphTemplateCommand(new AttachGraphTemplate($access, $assignment, $assignment), new ListAttachmentChoices($access, $assignment), $version, $this->presentation, new ResultRenderer());

        return new CommandTester(new Command(null, $command));
    }
}

pest()->extend(AttachGraphTemplateCommandFixture::class);

test('success echoes the ids as typed', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment();
    $tester = $this->tester($assignment);

    expect($tester->execute(['--host-id' => ' 7e0 ', '--graph-template-id' => '3']))->toBe(0);
    expect($tester->getDisplay())->toBe("Success: Graph Template associated for host: (7e0: core1) - graph-template: (3: Traffic)\n");
    expect($assignment->attached)->toBe([[7, 3]]);
});

test('each refusal prints the original line and exits one', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment();
    $tester = $this->tester($assignment);
    $cases = [
        [['--host-id' => '8', '--graph-template-id' => '3'], "ERROR: Unknown Host Id (8)\n"],
        [['--host-id' => '7', '--graph-template-id' => '99'], "ERROR: Unknown Graph Template Id (99)\n"],
        [['--host-id' => '7', '--graph-template-id' => '4'], "ERROR: Graph Template is already associated for host: (7: core1) - graph-template: (4: Errors)\n"],
        [['--host-id' => 'x', '--graph-template-id' => '3'], "ERROR: You must supply a valid host-id to run this script!\n"],
        [['--host-id' => '7', '--graph-template-id' => ' x'], "ERROR: You must supply a numeric graph-template-id for all hosts!\n"],
        [['--graph-template-id' => '3'], "ERROR: You must supply a valid host-id for all hosts!\n"],
        [['--host-id' => '7'], "ERROR: You must supply a valid data-query-id for all hosts!\n"],
    ];
    foreach ($cases as [$arguments, $expected]) {
        expect($tester->execute($arguments))->toBe(1, json_encode($arguments, JSON_THROW_ON_ERROR));
        expect($tester->getDisplay())->toBe($expected);
    }
    expect($assignment->attached)->toBe([]);
});

test('a failed worker prints the failure line', function (): void {
    $tester = $this->tester(new InMemoryGraphTemplateAssignment(fails: true));

    expect($tester->execute(['--host-id' => '7', '--graph-template-id' => '3']))->toBe(1);
    expect($tester->getDisplay())->toBe("ERROR: Failed to add this graph template for host: (7: core1) - graph-template: (3: Traffic)\n");
});

test('the list modes print their tables and quiet drops the frame', function (): void {
    $tester = $this->tester(new InMemoryGraphTemplateAssignment());

    expect($tester->execute(['--list-hosts' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("Known Devices: (id, hostname, template, description)\n7\tcore1\t2\tCore router\n\n");
    expect($tester->execute(['--list-graph-templates' => true, '--no-headers' => true]))->toBe(0);
    expect($tester->getDisplay())->toBe("3\tTraffic\n4\tErrors\n");
    // A bad id stops the run before any list, and devices win over graph templates.
    expect($tester->execute(['--list-hosts' => true, '--host-id' => 'x']))->toBe(1);
    expect($tester->execute(['--list-graph-templates' => true, '--list-hosts' => true]))->toBe(0);
    self::assertStringStartsWith('Known Devices:', $tester->getDisplay());
});

test('the operator needs the devices realm in every mode', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $assignment = new InMemoryGraphTemplateAssignment();
    $tester = $this->tester($assignment);

    foreach ([['--host-id' => '7', '--graph-template-id' => '3'], ['--list-hosts' => true], ['--list-graph-templates' => true]] as $arguments) {
        expect($tester->execute($arguments + ['--json' => true]))->toBe(1);
        expect(json_decode($tester->getDisplay(), true)['status'])->toBe('denied');
    }
    expect($assignment->attached)->toBe([]);
});

test('json reports the outcome and bin console rejects bad input as invalid', function (): void {
    $tester = $this->tester(new InMemoryGraphTemplateAssignment());
    expect($tester->execute(['--host-id' => '7', '--graph-template-id' => '3', '--json' => true]))->toBe(0);
    $json = json_decode($tester->getDisplay(), true);
    expect([$json['status'], $json['device']['id'], $json['graph_template']['id']])->toBe(['attached', 7, 3]);

    $this->presentation = new CliPresentation();
    expect($this->tester(new InMemoryGraphTemplateAssignment())->execute(['--host-id' => 'x']))->toBe(Command::INVALID);
});

test('the old arguments are read as getopt did not as the base map does', function (): void {
    $arguments = new AttachGraphTemplateLegacyArguments();

    expect($arguments->translate(['-d', '--host-id=7', '--list-hosts=yes', '--quiet']))->toBe([['--host-id' => '7', '--list-hosts' => true, '--no-headers' => true], null]);
    expect($arguments->translate(['--host-id', '--graph-template-id=3']))->toBe([['--host-id' => ''], null], 'a bare id is empty, and the run stops at it');
    expect($arguments->translate([])[1])->toBe(LegacyRequest::Help);
    expect($arguments->translate(['-d', '-V'])[1])->toBe(LegacyRequest::Version);
    expect($arguments->invalid('--bogus=1'))->toBe(['ERROR: Invalid Argument: (--bogus)', '']);
    $this->expectException(InvalidLegacyArgument::class);
    $arguments->translate(['--bogus']);
});
