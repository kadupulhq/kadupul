<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\ConsoleExtensionRuntime;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ConsoleExtensionLinkTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAConsoleLinkIsFramedByAddressOrReportedMissing(): void
    {
        require_once __DIR__ . '/console_link_helpers.php';
        $GLOBALS['config'] = ['base_path' => dirname(__DIR__, 2), 'url_path' => '/kadupul/', 'poller_id' => 1, 'cacti_version' => '1.3.0', 'cacti_server_os' => 'unix'];
        $GLOBALS['console_links'] = [
            'FRONTTOP' => [['id' => 1, 'contentfile' => 'https://example.test/status?a=1&b=2']],
            'FRONT' => [['id' => 2, 'contentfile' => '../<outside>.php']],
        ];
        $_SESSION = [];
        $_SERVER['SCRIPT_NAME'] = '/kadupul/index.php';
        $_SERVER['REQUEST_URI'] = '/kadupul/index.php';

        $result = (new ConsoleExtensionRuntime())->capture();

        self::assertFalse($result['full_page']);
        self::assertSame('<iframe class="content" src="https://example.test/status?a=1&amp;b=2" frameborder="0"></iframe>', $result['before']);
        self::assertSame('<div id="content"><h1>The file \'../&lt;outside&gt;.php\' does not exist!!</h1></div>', $result['after']);
    }
}
