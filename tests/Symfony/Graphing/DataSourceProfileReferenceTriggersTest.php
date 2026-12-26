<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Graphing\DataSourceProfileReferenceTriggers;

use Kadupul\Graphing\Infrastructure\Persistence\DataSourceProfileReferenceTriggers;

test('definitions match legacy integrity helper', function (): void {
    require_once dirname(__DIR__, 3) . '/lib/data_source_profile_integrity.php';

    expect(DataSourceProfileReferenceTriggers::definitions())->toBe(\data_source_profile_reference_triggers());
});

test('custom identifiers are validated', function (): void {
    $definitions = DataSourceProfileReferenceTriggers::definitions('custom_profiles', 'custom_data', 'custom_prefix', 'custom_rra', 'custom_cf');
    expect($definitions)->toHaveCount(8);
    \PHPUnit\Framework\Assert::assertArrayHasKey('custom_prefix_insert', $definitions);
    expect($definitions['custom_prefix_insert']['table'])->toBe('custom_data');

    $this->expectException(\InvalidArgumentException::class);
    DataSourceProfileReferenceTriggers::definitions('bad-identifier');
});
