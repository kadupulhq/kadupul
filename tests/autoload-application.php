<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Tests run the application's own Symfony packages. Its autoloader registers
 * itself first; only the test runner's classes keep coming from tests/vendor,
 * in the main process and in every parallel worker.
 */
// Only the runner's own loader: a child process can have registered the
// application's autoloader first, and asking both would declare a class twice.
$runner = Composer\Autoload\ClassLoader::getRegisteredLoaders()[realpath(__DIR__ . '/vendor')];
$application = dirname(__DIR__) . '/include/vendor/autoload.php';
if (!is_file($application)) {
    // Source checks run without the application's packages installed.
    return;
}
// The loader registered last is asked first. Register the application's again,
// because a child process can have loaded it before this tree.
$loader = require dirname(__DIR__) . '/include/vendor/autoload.php';
$loader->unregister();
$loader->register(true);
spl_autoload_register(static function (string $class) use ($runner): void {
    if (preg_match('/\A(?:PHPUnit|SebastianBergmann|Pest|ParaTest)\\\\/', $class) === 1) {
        $runner->loadClass($class);
    }
}, true, true);
