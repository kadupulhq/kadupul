<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/** Where host_templates.php sends the editor URLs it no longer serves; every target is relative so a subdirectory install keeps working. */
final class DeviceTemplateLegacyPageTest extends TestCase
{
    #[DataProvider('targets')]
    public function testEditorUrlsForwardToTheirSymfonyPage(string $kind, int $template, int $item, string $target): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/host_templates.php');
        if (!function_exists('device_template_symfony_target')) {
            eval(\test_php_function_source($source, 'device_template_symfony_target'));
        }

        self::assertSame($target, \device_template_symfony_target($kind, $template, $item));
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function targets(): iterable
    {
        yield 'new template' => ['', 0, 0, 'app.php/templates/devices/new'];
        yield 'edit' => ['', 7, 0, 'app.php/templates/devices/7/edit'];
        yield 'graph template removal' => ['graph-templates', 7, 5, 'app.php/templates/devices/7/graph-templates/5/remove'];
        yield 'data query removal' => ['data-queries', 7, 6, 'app.php/templates/devices/7/data-queries/6/remove'];
        yield 'removal without an item opens the editor' => ['data-queries', 7, 0, 'app.php/templates/devices/7/edit'];
        yield 'removal without a template opens the list' => ['graph-templates', 0, 5, 'app.php/templates/devices'];
    }
}
