<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\ConsoleExtensionLink;

use Kadupul\Platform\Infrastructure\Legacy\ConsoleExtensionRuntime;

use function Kadupul\Tests\isolated;

test('a console link is framed by address or reported missing', function (): void {
    isolated(function (): void {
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

        expect($result['full_page'])->toBeFalse()
            ->and($result['before'])->toBe('<iframe class="content" src="https://example.test/status?a=1&amp;b=2" frameborder="0"></iframe>')
            ->and($result['after'])->toBe('<div id="content"><h1>The file \'../&lt;outside&gt;.php\' does not exist!!</h1></div>');
    });
});
