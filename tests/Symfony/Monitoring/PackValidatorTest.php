<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring;

use Kadupul\Monitoring\Domain\InvalidPack;
use Kadupul\Monitoring\Domain\PackValidator;
use Kadupul\Monitoring\Domain\PackViolation;
use Kadupul\Telemetry\Contract\MetricType;

require_once __DIR__ . '/PackValidatorFixture.php';

pest()->extend(PackValidatorFixture::class);

dataset('invalid documents', PackValidatorFixture::invalidDocuments(...));

test('the shipped example is valid and parses', function (): void {
    $running = trim((string) file_get_contents(__DIR__ . '/../../../include/cacti_version'));
    $pack = (new PackValidator($running))->parse(PackDocuments::example(), 'openconfig-interfaces.pack.json');

    expect($pack->name)->toBe('openconfig-interfaces');
    expect($pack->version->toString())->toBe('1.0.0');
    expect($pack->requirement->all)->toBe([]);
    expect($pack->requirement->any)->toBe(['openconfig-interfaces', 'snmp:if-mib']);
    expect($pack->metricIds())->toBe(['interface.in_octets', 'interface.out_octets', 'interface.in_errors', 'interface.oper_status']);
    expect($pack->protocolPreference)->toBe(['gnmi', 'snmp']);
    expect($pack->minimumInterval)->toBe(10);
    expect($pack->defaultInterval)->toBe(60);
    expect($pack->discovery->resource)->toBe('interface');
    expect($pack->discovery->identityKey)->toBe('name');
    $errors = $pack->metric('interface.in_errors');
    self::assertNotNull($errors);
    expect($errors->type)->toBe(MetricType::Counter);
    expect($errors->counterBits)->toBe(32);
    expect($errors->mapping('snmp')?->path)->toBe('1.3.6.1.2.1.2.2.1.14');
    $status = $pack->metric('interface.oper_status');
    expect($status?->counterBits)->toBeNull();
    expect($status?->mapping('gnmi')?->valueMap['UP'])->toBe(1);
    expect(array_map(static fn($g): string => $g->name, $pack->graphs))->toBe(['Interface traffic', 'Interface errors']);
});

test('a netconf mapping is addressed by its xpath', function (): void {
    $document = PackDocuments::example();
    $document->metrics[0]->mappings->netconf = (object) ['xpath' => '/interfaces/interface/state/counters/in-octets'];

    $pack = (new PackValidator(self::RUNNING))->parse($document, 'netconf.pack.json');

    expect($pack->metric('interface.in_octets')?->mapping('netconf')?->path)->toBe('/interfaces/interface/state/counters/in-octets');
});

test('a whole float schema version is the same version', function (): void {
    $document = PackDocuments::example();
    $document->schema_version = 1.0;
    expect((new PackValidator(self::RUNNING))->validate($document))->toBe([]);

    $document->schema_version = 2.0;
    expect(array_map(static fn(PackViolation $v): string => $v->pointer, (new PackValidator(self::RUNNING))->validate($document)))->toBe(['/schema_version']);
});

test('extension fields are accepted where the schema allows them', function (): void {
    $document = PackDocuments::example();
    $document->{'x-vendor'} = ['team' => 'netops'];
    $document->metrics[0]->{'x-note'} = 'from vendor docs';
    $document->metrics[0]->mappings->gnmi->{'x-encoding'} = 'proto';

    expect((new PackValidator(self::RUNNING))->validate($document))->toBe([]);
});

test('each violation names its pointer and rule', function (\Closure $edit, string $pointer, string $rule): void {
    $document = PackDocuments::example();
    $edit($document);

    $violations = (new PackValidator(self::RUNNING))->validate($document);

    $matching = array_filter($violations, static fn(PackViolation $v): bool => $v->pointer === $pointer && str_contains($v->message, $rule));
    self::assertNotEmpty($matching, 'Expected "' . $pointer . ': ...' . $rule . '...", got: ' . implode(' | ', array_map(static fn(PackViolation $v): string => $v->toString(), $violations)));
})->with('invalid documents');

test('a document that is not an object is rejected at the root', function (): void {
    $violations = (new PackValidator(self::RUNNING))->validate([]);

    expect($violations)->toEqual([new PackViolation('(document)', 'must be an object')]);
});

test('every violation is reported at once and nothing is built', function (): void {
    $document = PackDocuments::example();
    $document->owner = 'netops';
    $document->metrics[3]->counter_bits = 32;
    $document->collection->interval_seconds->default = 5;

    try {
        (new PackValidator(self::RUNNING))->parse($document, 'packs/interfaces.pack.json');
        self::fail('An invalid pack was accepted.');
    } catch (InvalidPack $e) {
        expect($e->source)->toBe('packs/interfaces.pack.json');
        expect(array_map(static fn(PackViolation $v): string => $v->pointer, $e->violations))->toBe(['/owner', '/metrics/3/counter_bits', '/collection/interval_seconds/default']);
        expect($e->getMessage())->toContain('packs/interfaces.pack.json: /metrics/3/counter_bits: not allowed when type is gauge');
    }
});

test('a running version that is not a version is refused', function (): void {
    $this->expectException(\InvalidArgumentException::class);

    new PackValidator('unknown');
});
