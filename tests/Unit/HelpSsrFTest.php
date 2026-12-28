<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * Tests for SSRF hardening in help.php's page lookup, which help.php now
 * forwards to LegacyHelpTopics (tests/Symfony/Platform/HelpPageLocationTest.php
 * runs it).
 *
 * Local document paths are reduced to a basename. Online help returns a
 * fixed destination without fetching a user-influenced URL.
 */

$helpPath = __DIR__ . '/../../src/Platform/Infrastructure/Legacy/LegacyHelpTopics.php';
$pagePath = __DIR__ . '/../../src/Platform/Domain/Help/HelpPageName.php';

// --- the page lookup: local paths and the fixed online destination ---

test('the page name is reduced with basename', function () use ($helpPath, $pagePath) {
    expect(file_get_contents($pagePath))->toContain('return basename($value);');
    expect(file_get_contents($helpPath))->toContain("\$page === basename(\$page)");
});

test('online help uses a fixed destination without fetching a URL', function () use ($helpPath) {
    $contents = file_get_contents($helpPath) . file_get_contents(dirname($helpPath) . '/OnlineHelp.php');

    expect($contents)->toContain('$this->online->url($page)');
    expect($contents)->not->toContain('cacti_http(');
    expect($contents)->not->toContain('file_get_contents(');
});
