<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

abstract class TreeCoverageChecksFixture extends TestCase
{
    protected const array CHECKS = [
        'tree CLI creates a node under an existing header in its tree',
        'tree CLI permits root placement',
        'tree CLI rejects a nonexistent parent without inserting a node',
        'tree CLI rejects a parent from another tree without inserting a node',
        'tree CLI rejects a graph item as a parent without inserting a node',
        'tree CLI rejects host site and empty header parents without writes',
        'tree CLI rejects missing tree and malformed parent grammar without writes',
        'tree CLI stores the complete site identity without a copied title',
        'tree CLI site placement preserves a valid header and rejects duplicates',
        'site tree nodes render renamed site identity and current devices',
        'tree CLI rejects invalid site identity with a diagnostic and no writes',
        'tree API rejects all non-header parents and preserves rejected updates',
        'authenticated graph tree placement renders its selected graph and destination',
        'authenticated graph tree placement rejects a foreign parent without writes',
        'authenticated graph tree placement admits one graph under a valid header',
        'automation tree placement rejects a host parent without writes',
        'automation tree placement admits one host under a valid header',
    ];

    public static function setUpBeforeClass(): void
    {
        $source = file_get_contents(__DIR__ . '/merge_coverage.php');
        self::assertIsString($source);
        eval(test_php_function_source($source, 'require_symfony_integration_checks'));
    }

    public static function omittedChecks(): iterable
    {
        foreach (self::CHECKS as $index => $check) {
            yield $check => [$index];
        }
    }
}
