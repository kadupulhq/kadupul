<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\TemplateSelectionForm;

test('aggregate graph actions receive distinct integer IDs in order', function (): void {
    $ids = TemplateSelectionForm::ids(['12', '3', '12'], 'empty', 'oversized', 'invalid', AggregateTemplateSelection::validateIds(...));
    expect($ids)->toBe([3, 12]);
});

test('one malformed graph ID rejects the entire aggregate selection', function (mixed $badId): void {
    expect(fn() => TemplateSelectionForm::ids(['1', '2', $badId], 'empty', 'oversized', 'invalid', AggregateTemplateSelection::validateIds(...)))
        ->toThrow(InvalidArgumentException::class, 'invalid');
})->with([['3abc'], ['3,4'], ['0'], [['3']], ['4294967296']]);
