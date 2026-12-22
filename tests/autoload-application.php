<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Tests run the application's own Symfony packages. Its autoloader registers
 * itself first; only the test runner's classes keep coming from tests/vendor,
 * in the main process and in every parallel worker.
 */
$runner = spl_autoload_functions();
$application = dirname(__DIR__) . '/include/vendor/autoload.php';
if (!is_file($application)) {
    // Source checks run without the application's packages installed.
    return;
}
require_once $application;
spl_autoload_register(static function (string $class) use ($runner): void {
    if (preg_match('/\A(?:PHPUnit|SebastianBergmann|Pest|ParaTest)\\\\/', $class) === 1) {
        foreach ($runner as $load) {
            $load($class);
        }
    }
}, true, true);
