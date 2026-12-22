<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * Regression test for GHSA-m544-32jr-54xw.
 *
 * auth_profile.php now forwards to Symfony/Twig without interpolating session
 * referers or inline JavaScript blocks.
 */

test('account profile renders through Symfony and Twig without inline referer script interpolation', function () {
    $shim = file_get_contents(__DIR__ . '/../../auth_profile.php');
    $twig = file_get_contents(__DIR__ . '/../../templates/identity_access/account_profile.html.twig');
    expect($shim)->toBeString()
        ->and($shim)->toContain("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/account/profile/legacy');")
        ->and($twig)->toBeString()
        ->and($twig)->not->toContain('profile_referer');
});
