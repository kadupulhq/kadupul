<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Bootstrap of the application tests, for Pest and for PHPUnit.
 *
 * A test in its own process finds the autoloader through this constant. The
 * phpunit command defines it; Pest defines it only in its parallel workers. It
 * belongs here and not in Pest.php: PHPUnit loads all its classes at the start
 * when the constant exists, and Pest must replace some of them first.
 */
require_once dirname(__DIR__) . '/include/vendor/autoload.php';

defined('PHPUNIT_COMPOSER_INSTALL') || define('PHPUNIT_COMPOSER_INSTALL', __DIR__ . '/vendor/autoload.php');
