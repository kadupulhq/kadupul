<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\ModelDefinition;

use Kadupul\ModelRegistry\Domain\Checksum;
use Kadupul\ModelRegistry\Domain\InvalidModelDefinition;
use Kadupul\ModelRegistry\Domain\Model;
use Kadupul\ModelRegistry\Domain\ModelFamily;
use Kadupul\ModelRegistry\Domain\ModelIdentity;
use Kadupul\ModelRegistry\Domain\ModelRevision;
use Kadupul\ModelRegistry\Domain\Provenance;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

test('unknown family is rejected with the accepted values', function (): void {
    $this->expectException(InvalidModelDefinition::class);
    $this->expectExceptionMessage('yang, openconfig, redfish, snmp-mib');
    ModelIdentity::parse('netconf', 'urn:example:x', 'x');
});

test('malformed namespace or name is rejected', function (string $namespace, string $name): void {
    $this->expectException(InvalidModelDefinition::class);
    ModelIdentity::parse('yang', $namespace, $name);
})->with('bad identity parts');

dataset('bad identity parts', function (): iterable {
    yield 'empty namespace' => ['', 'ietf-interfaces'];
    yield 'empty name' => ['urn:ietf', ''];
    yield 'name with space' => ['urn:ietf', 'ietf interfaces'];
    yield 'name starting with digit' => ['urn:ietf', '1interfaces'];
    yield 'namespace with separator' => ['urn|ietf', 'x'];
    yield 'name with newline' => ['urn:ietf', "x\n"];
});

test('revision is validated per family', function (string $family, string $revision): void {
    $this->expectException(InvalidModelDefinition::class);
    ModelRevision::parse(ModelFamily::fromString($family), $revision);
})->with('bad revisions');

dataset('bad revisions', function (): iterable {
    yield 'yang not a date' => ['yang', '1.0.0'];
    yield 'yang impossible date' => ['yang', '2024-02-30'];
    yield 'yang trailing newline' => ['yang', "2024-02-01\n"];
    yield 'openconfig short date' => ['openconfig', '2024-2-1'];
    yield 'redfish empty' => ['redfish', ''];
    yield 'redfish whitespace' => ['redfish', 'v1 2'];
    yield 'snmp-mib leading dot' => ['snmp-mib', '.1'];
});

test('free form revisions are accepted for redfish and snmp mib', function (): void {
    expect(ModelRevision::parse(ModelFamily::Redfish, 'v1_2_0')->value())->toBe('v1_2_0')
        ->and(ModelRevision::parse(ModelFamily::SnmpMib, '202301010000Z')->value())->toBe('202301010000Z')
        ->and(ModelRevision::parse(ModelFamily::OpenConfig, '2024-01-15')->value())->toBe('2024-01-15');
});

test('revisions compare chronologically', function (): void {
    $older = ModelFixtures::revision('2023-12-31');
    $newer = ModelFixtures::revision('2024-01-01');
    expect($older->compareTo($newer))->toBeLessThan(0)
        ->and($newer->compareTo($older))->toBeGreaterThan(0)
        ->and($newer->compareTo(ModelFixtures::revision('2024-01-01')))->toBe(0);
});

test('numeric revisions compare by version not by string', function (): void {
    $nine = ModelFixtures::revision('1.9.0', 'redfish');
    $ten = ModelFixtures::revision('1.10.0', 'redfish');
    expect($nine->compareTo($ten))->toBeLessThan(0);
});

test('revisions of different families are not comparable', function (): void {
    $this->expectException(InvalidModelDefinition::class);
    ModelFixtures::revision('2024-01-01')->compareTo(ModelFixtures::revision('2024-01-01', 'openconfig'));
});

test('checksum must be lowercase sha 256 hex', function (string $value): void {
    $this->expectException(InvalidModelDefinition::class);
    Checksum::fromHex($value);
})->with('bad checksums');

dataset('bad checksums', function (): iterable {
    yield 'empty' => [''];
    yield 'too short' => [str_repeat('a', 63)];
    yield 'too long' => [str_repeat('a', 65)];
    yield 'not hex' => [str_repeat('g', 64)];
    yield 'uppercase' => [str_repeat('A', 64)];
    yield 'trailing newline' => [str_repeat('a', 64) . "\n"];
});

test('provenance requires a source and an absolute origin uri', function (): void {
    $at = new \DateTimeImmutable('2026-05-01T10:00:00+00:00');
    expect((new Provenance('vendor-repo', $at, null))->originUri())->toBeNull();
    foreach ([['', null], ['vendor-repo', 'not a uri'], ['vendor-repo', '/relative/path']] as [$source, $uri]) {
        expect(fn() => new Provenance($source, $at, $uri))->toThrow(InvalidModelDefinition::class, message: 'Expected provenance to be rejected');
    }
});

test('model rejects blank capabilities duplicate dependencies and self dependency', function (): void {
    $cases = [
        'blank capability' => static fn(): Model => ModelFixtures::model('a', capabilities: ['']),
        'duplicate dependency' => static fn(): Model => ModelFixtures::model('a', dependencies: [ModelFixtures::dependsOn('b'), ModelFixtures::dependsOn('b', '2020-01-01')]),
        'self dependency' => static fn(): Model => ModelFixtures::model('a', dependencies: [ModelFixtures::dependsOn('a')]),
    ];
    foreach ($cases as $label => $build) {
        expect(fn() => $build())->toThrow(InvalidModelDefinition::class, message: $label . ' was accepted');
    }
});

test('dependency on another family revision kind is rejected', function (): void {
    $this->expectException(InvalidModelDefinition::class);
    new \Kadupul\ModelRegistry\Domain\ModelDependency(ModelFixtures::identity('b'), ModelFixtures::revision('1.0.0', 'redfish'));
});
