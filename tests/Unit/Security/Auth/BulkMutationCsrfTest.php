<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Every bulk administration page now forwards through LegacyPageForwarder to
 * Symfony routes whose POST/CSRF and GET confirmation contracts are verified in
 * the Symfony HTTP route suites and RequestForgeryProtectionTest.
 */
test('migrated user_domains entry point forwards directly to the Symfony legacy controller', function () {
    $source = file_get_contents(dirname(__DIR__, 4) . '/user_domains.php');
    expect($source)->toBeString()
        ->and($source)->toContain("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/administration/domains/legacy');");
});
