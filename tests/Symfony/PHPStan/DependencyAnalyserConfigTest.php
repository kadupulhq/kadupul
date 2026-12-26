<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan\DependencyAnalyserConfig;

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// The in-repo PHPStan rules use PHPStan's bundled php-parser, which is not a
// Composer dependency. The analyser may accept that under tools/phpstan only.

test('php parser is a shadow dependency only for the phpstan rules', function (): void {
    $root = dirname(__DIR__, 3);
    $configuration = require $root . '/tools/composer-dependency-analyser.php';
    expect($configuration)->toBeInstanceOf(Configuration::class);
    $ignores = $configuration->getIgnoreList();

    expect($ignores->shouldIgnoreError(ErrorType::SHADOW_DEPENDENCY, $root . '/tools/phpstan/Rules/LiteralSqlRule.php', 'nikic/php-parser'))->toBeTrue()
        ->and($ignores->shouldIgnoreError(ErrorType::SHADOW_DEPENDENCY, $root . '/src/Kernel.php', 'nikic/php-parser'))->toBeFalse();
});
