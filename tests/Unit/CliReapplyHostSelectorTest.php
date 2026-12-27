<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\GraphSelection;

require_once dirname(__DIR__, 2) . '/src/Graphing/Domain/GraphSelection.php';
require_once __DIR__ . '/../Fixtures/legacy-cli/reapply_names.php';

test('reapply-name host selectors accept the deviceless selector, all and valid positive IDs', function () {
    foreach (['all', 'ALL', '1', '0', '1,42,4294967295'] as $selector) {
        expect(validate_reapply_host_selector($selector))->toBeTrue()
            ->and(GraphSelection::parse($selector))->not->toBeNull();
    }
});

test('reapply-name host selectors reject mixed zero, malformed, empty, and out-of-range IDs', function () {
    foreach (['', '00', '0,1', '1,0', '1,invalid', ' 1', '1,', '4294967296'] as $selector) {
        expect(validate_reapply_host_selector($selector))->toBeFalse()
            ->and(GraphSelection::parse($selector))->toBeNull();
    }
});
