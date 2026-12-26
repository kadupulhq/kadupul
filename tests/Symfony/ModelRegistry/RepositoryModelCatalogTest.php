<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\RepositoryModelCatalog;

use Kadupul\ModelRegistry\Application\Command\RecordDeviceObservation;
use Kadupul\ModelRegistry\Application\Query\LookupModel;
use Kadupul\ModelRegistry\Domain\VerificationRecord;
use Kadupul\ModelRegistry\Infrastructure\Catalog\RepositoryModelCatalog;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryDeviceAssociationRepository;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryModelRepository;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

beforeEach(function (): void {
    $this->models = new InMemoryModelRepository();
    $this->associations = new InMemoryDeviceAssociationRepository();
    $this->catalog = new RepositoryModelCatalog(new LookupModel($this->models), $this->associations);
});

test('find returns plain values for other modules', function (): void {
    $this->models->save(ModelFixtures::model('ietf-ip', dependencies: [ModelFixtures::dependsOn('ietf-interfaces', '2018-02-20')], capabilities: ['ip', 'ipv6']));
    $summary = $this->catalog->find('yang', 'urn:example:ietf-ip', 'ietf-ip', '2024-01-15');
    expect($summary)->not->toBeNull()
        ->and($summary->revision)->toBe('2024-01-15')
        ->and($summary->capabilities)->toBe(['ip', 'ipv6'])
        ->and($summary->dependencies)->toBe(['yang|urn:example:ietf-interfaces|ietf-interfaces@2018-02-20'])
        ->and(strlen($summary->checksum))->toBe(64);
});

test('find returns null for an unregistered revision and malformed input', function (): void {
    expect($this->catalog->find('yang', 'urn:example:x', 'x', '2024-01-15'))->toBeNull()
        ->and($this->catalog->find('bogus', 'urn:example:x', 'x', '2024-01-15'))->toBeNull();
});

test('capabilities are empty when the model is unknown', function (): void {
    expect($this->catalog->capabilities('yang', 'urn:example:x', 'x', '2024-01-15'))->toBe([]);
    $this->models->save(ModelFixtures::model('x', capabilities: ['a', 'b']));
    expect($this->catalog->capabilities('yang', 'urn:example:x', 'x', '2024-01-15'))->toBe(['a', 'b']);
});

test('devices for a model expose state and supported paths', function (): void {
    $this->models->save(ModelFixtures::model('x', '2018-02-20'));
    $record = new RecordDeviceObservation($this->models, $this->associations);
    $x = ModelFixtures::identity('x');
    $rev = ModelFixtures::revision('2018-02-20');
    $record->advertised(3, $x, $rev);
    $record->verified(9, $x, $rev, new VerificationRecord(new \DateTimeImmutable('2026-06-01'), ['/a'], ['/b']));

    $links = $this->catalog->devicesFor('yang', 'urn:example:x', 'x', '2018-02-20');
    expect($links)->toHaveCount(2)
        ->and(array_map(static fn($l): int => $l->deviceId, $links))->toBe([3, 9])
        ->and(array_map(static fn($l): string => $l->state, $links))->toBe(['advertised', 'partial'])
        ->and($links[1]->supportedPaths)->toBe(['/a'])
        ->and($this->catalog->devicesFor('yang', 'urn:example:y', 'y', '2018-02-20'))->toBe([]);
});

test('models for a device list every association', function (): void {
    $record = new RecordDeviceObservation($this->models, $this->associations);
    $record->advertised(3, ModelFixtures::identity('x'), ModelFixtures::revision('2018-02-20'));
    $record->advertised(3, ModelFixtures::identity('y'), ModelFixtures::revision('2018-02-20'));
    $record->advertised(4, ModelFixtures::identity('z'), ModelFixtures::revision('2018-02-20'));
    $names = array_map(static fn($l): string => $l->name, $this->catalog->modelsForDevice(3));
    expect($names)->toBe(['x', 'y']);
});
