<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\AttachGraphTemplate;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\GraphTemplateAttachment;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphTemplateAssignment;
use PHPUnit\Framework\TestCase;

abstract class AttachGraphTemplateFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 3);
    }

    protected function useCase(InMemoryGraphTemplateAssignment $assignment): AttachGraphTemplate
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));

        return new AttachGraphTemplate($access, $assignment, $assignment);
    }
}

pest()->extend(AttachGraphTemplateFixture::class);

test('it associates a known template with a known device', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment();
    $result = ($this->useCase($assignment))(false, null, '7', '3');

    expect($result->succeeded())->toBeTrue();
    expect($assignment->attached)->toBe([[7, 3]]);
    expect([$result->device?->hostname, $result->template?->name])->toBe(['core1', 'Traffic']);
});

test('a device id that is numeric but written as a float still finds the device', function (): void {
    expect((($this->useCase(new InMemoryGraphTemplateAssignment()))(false, null, '7e0', '3'))->succeeded())->toBeTrue();
});

test('an unknown device or template is refused before anything is written', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment();

    expect(($this->useCase($assignment))(false, null, '8', '3')->status)->toBe(GraphTemplateAttachment::UNKNOWN_DEVICE);
    expect(($this->useCase($assignment))(false, null, '7', '99')->status)->toBe(GraphTemplateAttachment::UNKNOWN_TEMPLATE);
    expect($assignment->attached)->toBe([]);
});

test('an existing association is refused and not rewritten', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment();
    $result = ($this->useCase($assignment))(false, null, '7', '4');

    expect($result->status)->toBe(GraphTemplateAttachment::ALREADY);
    expect($result->succeeded())->toBeFalse();
    expect($assignment->attached)->toBe([]);
});

test('a failed worker is reported not thrown', function (): void {
    $assignment = new InMemoryGraphTemplateAssignment(fails: true);
    $result = ($this->useCase($assignment))(false, null, '7', '3');

    expect($result->status)->toBe(GraphTemplateAttachment::FAILED);
    expect($assignment->attached)->toBe([[7, 3]]);
});

test('graphs alone are not enough because the web page is host php', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 5)');
    $assignment = new InMemoryGraphTemplateAssignment();

    $this->expectException(GraphManagementDenied::class);
    try {
        ($this->useCase($assignment))(false, null, '7', '3');
    } finally {
        expect($assignment->attached)->toBe([]);
    }
});
