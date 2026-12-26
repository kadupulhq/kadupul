<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\ResolveDependencies;

use Kadupul\ModelRegistry\Application\Query\LookupModel;
use Kadupul\ModelRegistry\Application\Query\ResolveDependencies;
use Kadupul\ModelRegistry\Domain\CircularDependency;
use Kadupul\ModelRegistry\Domain\MissingDependency;
use Kadupul\ModelRegistry\Domain\UnsupportedModelRevision;
use Kadupul\ModelRegistry\Infrastructure\Persistence\InMemoryModelRepository;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

beforeEach(function (): void {
    $this->models = new InMemoryModelRepository();
});

test('lookup returns the registered model', function (): void {
    $model = ModelFixtures::model('ietf-interfaces');
    $this->models->save($model);
    expect((new LookupModel($this->models))($model->identity(), $model->revision()))->toEqual($model);
});

test('lookup of an unregistered revision lists what is registered', function (): void {
    $this->models->save(ModelFixtures::model('ietf-interfaces', '2014-05-08'));
    expect(fn() => (new LookupModel($this->models))(ModelFixtures::identity('ietf-interfaces'), ModelFixtures::revision('2018-02-20')))->toThrow(function (UnsupportedModelRevision $e): void {
        expect($e->getMessage())->toContain('2018-02-20')
            ->and($e->getMessage())->toContain('2014-05-08');
    }, message: 'Expected an unsupported revision');
});

test('lookup of an unknown identity reports that no revision exists', function (): void {
    $this->expectException(UnsupportedModelRevision::class);
    $this->expectExceptionMessage('no revision is registered');
    (new LookupModel($this->models))(ModelFixtures::identity('nothing'), ModelFixtures::revision('2018-02-20'));
});

test('resolution lists dependencies before dependents', function (): void {
    $this->models->save(ModelFixtures::model('base'));
    $this->models->save(ModelFixtures::model('mid', dependencies: [ModelFixtures::dependsOn('base')]));
    $top = ModelFixtures::model('top', dependencies: [ModelFixtures::dependsOn('mid'), ModelFixtures::dependsOn('base')]);
    $this->models->save($top);

    $order = array_map(
        static fn($model): string => $model->identity()->name(),
        (new ResolveDependencies($this->models))($top->identity(), $top->revision()),
    );
    expect($order)->toBe(['base', 'mid']);
});

test('resolution picks the newest revision that meets the minimum', function (): void {
    $this->models->save(ModelFixtures::model('base', '2014-05-08'));
    $this->models->save(ModelFixtures::model('base', '2018-02-20'));
    $top = ModelFixtures::model('top', dependencies: [ModelFixtures::dependsOn('base', '2016-01-01')]);
    $this->models->save($top);

    $resolved = (new ResolveDependencies($this->models))($top->identity(), $top->revision());
    expect($resolved[0]->revision()->value())->toBe('2018-02-20');
});

test('resolution reports the exact missing identity', function (): void {
    $top = ModelFixtures::model('top', dependencies: [ModelFixtures::dependsOn('ghost')]);
    $this->models->save($top);
    expect(fn() => (new ResolveDependencies($this->models))($top->identity(), $top->revision()))->toThrow(function (MissingDependency $e): void {
        expect($e->identity())->toEqual(ModelFixtures::identity('ghost'));
    }, message: 'Expected a missing dependency');
});

test('resolution rejects a dependency below its minimum', function (): void {
    $this->models->save(ModelFixtures::model('base', '2014-05-08'));
    $top = ModelFixtures::model('top', dependencies: [ModelFixtures::dependsOn('base', '2018-02-20')]);
    $this->models->save($top);
    $this->expectException(UnsupportedModelRevision::class);
    (new ResolveDependencies($this->models))($top->identity(), $top->revision());
});

test('resolution detects a cycle already in the store', function (): void {
    $a = ModelFixtures::model('a', dependencies: [ModelFixtures::dependsOn('b')]);
    $b = ModelFixtures::model('b', dependencies: [ModelFixtures::dependsOn('a')]);
    $this->models->save($a);
    $this->models->save($b);
    expect(fn() => (new ResolveDependencies($this->models))($a->identity(), $a->revision()))->toThrow(function (CircularDependency $e): void {
        expect($e->getMessage())->toContain('a -> b -> a');
    }, message: 'Expected a cycle');
});

test('diamond dependencies are not a cycle', function (): void {
    $this->models->save(ModelFixtures::model('base'));
    $this->models->save(ModelFixtures::model('left', dependencies: [ModelFixtures::dependsOn('base')]));
    $this->models->save(ModelFixtures::model('right', dependencies: [ModelFixtures::dependsOn('base')]));
    $top = ModelFixtures::model('top', dependencies: [ModelFixtures::dependsOn('left'), ModelFixtures::dependsOn('right')]);
    $this->models->save($top);

    $resolved = (new ResolveDependencies($this->models))($top->identity(), $top->revision());
    expect($resolved)->toHaveCount(3);
});
