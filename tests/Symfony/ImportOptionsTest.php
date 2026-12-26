<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ImportOptions;

use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;

// The import options lib/import.php is given hold a real profile, a supported image format and a graph size in range.

test('options in range are kept as given', function (): void {
    $options = new ImportOptions(7, true, false, 1, 1, ImportOptions::MAX_GRAPH_SIZE);

    expect([$options->profileId, $options->removeOrphans, $options->replaceSuggestedValues, $options->imageFormat, $options->graphWidth, $options->graphHeight])->toBe([7, true, false, 1, 1, ImportOptions::MAX_GRAPH_SIZE])
        ->and((new ImportOptions(null, false, true, 3, 700, 200))->profileId)->toBeNull('No profile means the template names its own');
});

dataset('refused options', function (): iterable {
    yield 'profile zero' => [0, 3, 700, 200, 'Invalid Data Source Profile.'];
    yield 'negative profile' => [-1, 3, 700, 200, 'Invalid Data Source Profile.'];
    yield 'GIF, which Cacti no longer renders' => [null, 2, 700, 200, 'Invalid image format.'];
    yield 'unknown image format' => [null, 0, 700, 200, 'Invalid image format.'];
    yield 'zero width' => [null, 3, 0, 200, 'Invalid graph size.'];
    yield 'width beyond the limit' => [null, 3, ImportOptions::MAX_GRAPH_SIZE + 1, 200, 'Invalid graph size.'];
    yield 'zero height' => [null, 3, 700, 0, 'Invalid graph size.'];
    yield 'height beyond the limit' => [null, 3, 700, ImportOptions::MAX_GRAPH_SIZE + 1, 'Invalid graph size.'];
});

test('options out of range are refused', function (?int $profile, int $format, int $width, int $height, string $message): void {
    $this->expectExceptionObject(new \InvalidArgumentException($message));
    new ImportOptions($profile, false, false, $format, $width, $height);
})->with('refused options');
