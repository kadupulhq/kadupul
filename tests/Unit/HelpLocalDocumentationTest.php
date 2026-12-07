<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Local page help serves the HTML documentation the Local Page Help Only
 * setting tells administrators to host under docs/. help.php now forwards to
 * Symfony; tests/Symfony/Platform/HelpPageLocationTest.php runs the lookup.
 */

test('the local documentation setting describes HTML hosted under docs', function () {
    $settings = file_get_contents(__DIR__ . '/../../include/global_settings.php');
    $start    = strpos($settings, "'local_documentation' => array(");

    expect(substr($settings, $start, 600))->toContain('in HTML format');
});
