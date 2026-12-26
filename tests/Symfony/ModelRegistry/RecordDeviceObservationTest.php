<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\RecordDeviceObservation;

use Kadupul\ModelRegistry\Application\Command\RecordDeviceObservation;
use Kadupul\ModelRegistry\Domain\AssociationState;
use Kadupul\ModelRegistry\Domain\UnsupportedModelRevision;
use Kadupul\ModelRegistry\Domain\VerificationRecord;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryDeviceAssociationRepository;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryModelRepository;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

beforeEach(function (): void {
    $this->models = new InMemoryModelRepository();
    $this->associations = new InMemoryDeviceAssociationRepository();
    $this->record = new RecordDeviceObservation($this->models, $this->associations);
});

function stored(): ?AssociationState
{
    return test()->associations->find(7, ModelFixtures::identity('ietf-interfaces'), ModelFixtures::revision('2018-02-20'))?->state();
}

test('advertisement does not require the model to be registered', function (): void {
    $this->record->advertised(7, ModelFixtures::identity('ietf-interfaces'), ModelFixtures::revision('2018-02-20'));
    expect(stored())->toBe(AssociationState::Advertised);
});

test('verification requires the registered revision', function (): void {
    $this->expectException(UnsupportedModelRevision::class);
    $this->record->verified(7, ModelFixtures::identity('ietf-interfaces'), ModelFixtures::revision('2018-02-20'), new VerificationRecord(new \DateTimeImmutable('2026-06-01'), ['/interfaces'], []));
});

test('rediscovery after verification keeps the verified state', function (): void {
    $this->models->save(ModelFixtures::model('ietf-interfaces', '2018-02-20'));
    $identity = ModelFixtures::identity('ietf-interfaces');
    $revision = ModelFixtures::revision('2018-02-20');
    $this->record->advertised(7, $identity, $revision);
    $this->record->verified(7, $identity, $revision, new VerificationRecord(new \DateTimeImmutable('2026-06-01'), ['/interfaces'], []));
    $this->record->advertised(7, $identity, $revision);
    expect(stored())->toBe(AssociationState::Verified);
});

test('explicit unsupported finding overrides verified', function (): void {
    $this->models->save(ModelFixtures::model('ietf-interfaces', '2018-02-20'));
    $identity = ModelFixtures::identity('ietf-interfaces');
    $revision = ModelFixtures::revision('2018-02-20');
    $this->record->verified(7, $identity, $revision, new VerificationRecord(new \DateTimeImmutable('2026-06-01'), ['/interfaces'], []));
    $this->record->unsupported(7, $identity, $revision);
    expect(stored())->toBe(AssociationState::Unsupported);
});
