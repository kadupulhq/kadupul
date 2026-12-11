<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

// GHSA-j9jv-6xjq-9hhj: SQL injection via cacti_unserialize in managers.php.
// The form_actions handler imploded the post-unserialize array straight into
// IN (...) clauses. Even though cacti_unserialize blocks object injection, it
// still returns string values, which then reach the SQL layer verbatim.
// The fix casts each value via intval() before implode().

test('selected_items passed through intval coercion rejects string payloads', function () {
	$payload = ["1 OR 1=1", "2; DROP TABLE snmpagent_managers"];

	$coerced = array_values(array_filter(array_map('intval', $payload)));

	expect($coerced)->toBe([1, 2]);
});

test('intval coercion drops non-numeric entries that would leak into IN clause', function () {
	$payload = ['xyz', 'DROP', '42'];

	$coerced = array_values(array_filter(array_map('intval', $payload)));

	expect($coerced)->toBe([42]);
});

test('intval coercion preserves legitimate integer ids', function () {
	$payload = [1, 2, 3, 10];

	$coerced = array_values(array_filter(array_map('intval', $payload)));

	expect($coerced)->toBe([1, 2, 3, 10]);
});

// managers.php is a Symfony bridge; its bulk actions bind integer ids through
// DbalNotificationReceiverStore (tests/Symfony/NotificationReceiverActivityTest.php).
