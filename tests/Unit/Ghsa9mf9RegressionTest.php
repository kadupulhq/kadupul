<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * Regression test for GHSA-9mf9-v3mh-89cv.
 *
 * Fix: rawurlencode keys and values in remote agent URL
 *
 * Source-scan invariants that would fail if the fix were reverted. Each
 * assertion targets a pattern introduced by the fix commit.
 */

test('the shared graph image and JSON transport encodes the option names and values', function () {
    $src = file_get_contents(__DIR__ . '/../../src/Graphing/Infrastructure/Legacy/NativeGraphMedia.php');
    expect($src)->not->toBeFalse();
    // Fix-specific assertion anchors below:
    expect($src)->toMatch('/rawurlencode\(\$variable\)/');
    expect($src)->toMatch('/rawurlencode\(\(string\)\s*\$value\)/');
});
