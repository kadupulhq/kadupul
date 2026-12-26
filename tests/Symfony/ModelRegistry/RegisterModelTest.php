<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\RegisterModel;

use Kadupul\ModelRegistry\Application\Command\RegisterModel;
use Kadupul\ModelRegistry\Application\Command\Registration;
use Kadupul\ModelRegistry\Domain\CircularDependency;
use Kadupul\ModelRegistry\Domain\MissingDependency;
use Kadupul\ModelRegistry\Domain\ModelChecksumConflict;
use Kadupul\ModelRegistry\Domain\UnsupportedModelRevision;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryModelRepository;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

beforeEach(function (): void {
    $this->models = new InMemoryModelRepository();
    $this->register = new RegisterModel($this->models);
});

test('registers a model without dependencies', function (): void {
    $model = ModelFixtures::model('ietf-interfaces');
    expect(($this->register)($model))->toBe(Registration::Created)
        ->and($this->models->find($model->identity(), $model->revision()))->toEqual($model);
});

test('registering the same checksum again is idempotent and keeps the original provenance', function (): void {
    $first = ModelFixtures::model('ietf-interfaces');
    ($this->register)($first);
    $again = new \Kadupul\ModelRegistry\Domain\Model(
        $first->identity(),
        $first->revision(),
        [],
        ['interfaces'],
        ModelFixtures::provenance('mirror'),
        $first->checksum(),
    );
    expect(($this->register)($again))->toBe(Registration::AlreadyRegistered)
        ->and($this->models->find($first->identity(), $first->revision())?->provenance()->source())->toBe('vendor-repo');
});

test('same identity and revision with a different checksum is rejected and not stored', function (): void {
    $original = ModelFixtures::model('ietf-interfaces');
    ($this->register)($original);
    $tampered = ModelFixtures::model('ietf-interfaces', seed: 'tampered');
    expect(fn() => ($this->register)($tampered))->toThrow(function (ModelChecksumConflict $e): void {
        expect($e->getMessage())->toContain('yang|urn:example:ietf-interfaces|ietf-interfaces@2024-01-15');
    }, message: 'Expected a checksum conflict');
    expect($this->models->find($original->identity(), $original->revision()))->toEqual($original);
});

test('missing dependency is reported by exact identity and nothing is stored', function (): void {
    $model = ModelFixtures::model('ietf-ip', dependencies: [ModelFixtures::dependsOn('ietf-interfaces')]);
    expect(fn() => ($this->register)($model))->toThrow(function (MissingDependency $e): void {
        expect($e->identity())->toEqual(ModelFixtures::identity('ietf-interfaces'))
            ->and($e->getMessage())->toContain('yang|urn:example:ietf-interfaces|ietf-interfaces');
    }, message: 'Expected a missing dependency');
    expect($this->models->find($model->identity(), $model->revision()))->toBeNull();
});

test('dependency older than the minimum revision is unsupported', function (): void {
    ($this->register)(ModelFixtures::model('ietf-interfaces', '2014-05-08'));
    $model = ModelFixtures::model('ietf-ip', dependencies: [ModelFixtures::dependsOn('ietf-interfaces', '2018-02-20')]);
    expect(fn() => ($this->register)($model))->toThrow(function (UnsupportedModelRevision $e): void {
        expect($e->getMessage())->toContain('2018-02-20')
            ->and($e->getMessage())->toContain('2014-05-08');
    }, message: 'Expected an unsupported revision');
});

test('dependency satisfied by a newer registered revision is accepted', function (): void {
    ($this->register)(ModelFixtures::model('ietf-interfaces', '2014-05-08'));
    ($this->register)(ModelFixtures::model('ietf-interfaces', '2018-02-20'));
    $model = ModelFixtures::model('ietf-ip', dependencies: [ModelFixtures::dependsOn('ietf-interfaces', '2018-02-20')]);
    expect(($this->register)($model))->toBe(Registration::Created);
});

test('a new revision that closes a cycle is rejected', function (): void {
    ($this->register)(ModelFixtures::model('a'));
    ($this->register)(ModelFixtures::model('b', dependencies: [ModelFixtures::dependsOn('a')]));
    expect(fn() => ($this->register)(ModelFixtures::model('a', '2025-01-01', dependencies: [ModelFixtures::dependsOn('b')])))->toThrow(function (CircularDependency $e): void {
        expect($e->getMessage())->toContain('a -> b -> a');
    }, message: 'Expected a cycle');
    expect($this->models->revisionsOf(ModelFixtures::identity('a')))->toHaveCount(1);
});
