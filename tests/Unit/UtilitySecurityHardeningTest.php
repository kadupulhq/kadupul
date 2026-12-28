<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$utilSource = file_get_contents(__DIR__ . '/../../lib/utility.php');

test('utility_php_extensions validates binary path before shell_exec', function () {
	require_once __DIR__ . '/../../src/Platform/Infrastructure/Legacy/PhpCliCheck.php';
	expect(\Kadupul\Platform\Infrastructure\Legacy\PhpCliCheck::accepts('/bin/sh'))->toBeFalse()
		->and(\Kadupul\Platform\Infrastructure\Legacy\PhpCliCheck::accepts('/nonexistent/php'))->toBeFalse();
});

test('utility_php_recommends validates binary path', function () use ($utilSource) {
	// The three checks share one guarded call, so none can start a command of its own.
	expect(substr_count($utilSource, 'utility_php_cli_check(\''))->toBe(3);
	expect($utilSource)->toContain('PhpCliCheck::accepts($php_binary)');
	expect($utilSource)->not->toContain('shell_exec(');
});

test('poller_update_poller_cache_from_buffer casts ids to intval', function () use ($utilSource) {
	expect($utilSource)->toContain("array_map('intval', \$local_data_ids)");
});

test('update_poller_cache_from_query casts ids to intval', function () use ($utilSource) {
	expect($utilSource)->toContain("array_map('intval', \$local_data_ids)");
});

test('update_replication_crc uses random_bytes', function () use ($utilSource) {
	expect($utilSource)->toContain('random_bytes(16)');
});

test('update_replication_crc uses parameterized query', function () use ($utilSource) {
	$start = strpos($utilSource, 'function update_replication_crc(');
	$body = substr($utilSource, $start, 500);
	expect($body)->toContain('REPLACE INTO settings (name, value) VALUES (?, ?)');
});

test('mysql recommendations output uses html_escape', function () use ($utilSource) {
	expect($utilSource)->toContain("html_escape(\$name)");
	expect($utilSource)->toContain("html_escape(\$value_display)");
	expect($utilSource)->toContain("html_escape(\$value_recommend)");
});
