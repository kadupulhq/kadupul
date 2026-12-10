<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PHPStan;

use PHPUnit\Framework\TestCase;
use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/**
 * The in-repo PHPStan rules use PHPStan's bundled php-parser, which is not a
 * Composer dependency. The analyser may accept that under tools/phpstan only.
 */
final class DependencyAnalyserConfigTest extends TestCase
{
    public function testPhpParserIsAShadowDependencyOnlyForThePhpstanRules(): void
    {
        $root = dirname(__DIR__, 3);
        $configuration = require $root . '/tools/composer-dependency-analyser.php';
        self::assertInstanceOf(Configuration::class, $configuration);
        $ignores = $configuration->getIgnoreList();

        self::assertTrue($ignores->shouldIgnoreError(ErrorType::SHADOW_DEPENDENCY, $root . '/tools/phpstan/Rules/LiteralSqlRule.php', 'nikic/php-parser'));
        self::assertFalse($ignores->shouldIgnoreError(ErrorType::SHADOW_DEPENDENCY, $root . '/src/Kernel.php', 'nikic/php-parser'));
    }
}
