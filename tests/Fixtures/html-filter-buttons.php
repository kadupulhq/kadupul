<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Renders the shipped CactiTableFilter rows that hold buttons and prints the markup.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = $argv[1];
if (getenv('HTML_FILTER_COVERAGE_DIRECTORY') !== false && getenv('HTML_FILTER_COVERAGE_DIRECTORY') !== '') {
    define('RRD_TEST_COVERAGE_DIRECTORY', getenv('HTML_FILTER_COVERAGE_DIRECTORY'));
    require $root . '/tests/Fixtures/rrd-process-coverage.php';
}

function __($text, ...$values) { return $values ? vsprintf($text, $values) : $text; }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function html_start_box(...$arguments) {}
function html_end_box(...$arguments) {}
function html_escape($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function html_escape_request_var($name) { return html_escape('shown ' . $name); }

require $root . '/lib/html_filter.php';

$filter = new CactiTableFilter('Fixture', 'fixture.php', 'fixture_form', '100%', 'sess_fixture');
$filter->set_filter_array(['rows' => [[
    'go' => ['display' => 'Go', 'title' => 'Apply the <filter> & \'quote\'', 'method' => 'submit'],
    'clear' => ['display' => 'Clear', 'title' => 'Reset "filter"', 'method' => 'button'],
    'plain_go' => ['display' => 'Go', 'method' => 'submit'],
    'plain_clear' => ['display' => 'Clear', 'method' => 'button'],
]]]);
$create = new ReflectionMethod($filter, 'create_filter');
ob_start();
$create->invoke($filter);
echo json_encode(['html' => ob_get_clean()], JSON_THROW_ON_ERROR);
