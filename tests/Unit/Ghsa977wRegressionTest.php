<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once __DIR__ . '/../Helpers/GraphXport.php';

test('GHSA-977w-79m7-xjc4: HTML preview escapes the graph title', function () {
	$meta = \Kadupul\Tests\GraphXport\exportMeta(array('title_cache' => 'Traffic <b>in & out</b>'));
	[$html] = \Kadupul\Tests\GraphXport\runExportResponse(array(
		'meta' => $meta,
		'data' => array(array('col1' => '1', 'timestamp' => 0)),
	), array('format' => 'table', 'stdout' => 1));

	expect($html)->toContain('Traffic &lt;b&gt;in &amp; out&lt;/b&gt;')
		->not->toContain($meta['title_cache']);
});

test('GHSA-977w-79m7-xjc4: HTML preview escapes each legend column', function () {
	$meta = \Kadupul\Tests\GraphXport\exportMeta(array(
		'columns' => 2,
		'legend' => array('col1' => 'In <i>first</i>', 'col2' => 'Out <b>last</b>'),
	));
	[$html] = \Kadupul\Tests\GraphXport\runExportResponse(array(
		'meta' => $meta,
		'data' => array(array('col1' => '1', 'col2' => '2', 'timestamp' => 0)),
	), array('format' => 'table', 'stdout' => 1));

	expect($html)->toContain('In &lt;i&gt;first&lt;/i&gt;', 'Out &lt;b&gt;last&lt;/b&gt;')
		->not->toContain($meta['legend']['col1'])
		->not->toContain($meta['legend']['col2']);
});

test('GHSA-977w-79m7-xjc4: CSV legend export applies RFC 4180 quote doubling', function () {
	[$csv] = \Kadupul\Tests\GraphXport\runExport(\Kadupul\Tests\GraphXport\exportMeta(array('legend' => array('col1' => "In\r\n\"bound\",value"))));
	$rows = \Kadupul\Tests\GraphXport\parseCsv($csv);
	$header = $rows[array_key_last($rows) - 1];

	expect($header)->toBe(array('Date', 'In  "bound",value'))
		->and($csv)->toContain(',"In  ""bound"",value"');
});

test('GHSA-977w-79m7-xjc4: CSV cells are wrapped in quotes after sanitisation', function () {
	$legend = "safe\",\"injected\"\n\"row";
	[$csv] = \Kadupul\Tests\GraphXport\runExport(\Kadupul\Tests\GraphXport\exportMeta(array('legend' => array('col1' => $legend))));
	$rows = \Kadupul\Tests\GraphXport\parseCsv($csv);
	$header = $rows[array_key_last($rows) - 1];

	expect($header)->toBe(array('Date', 'safe","injected" "row'))
		->and($rows[array_key_last($rows)])->toBe(array('1970-01-01 00:00:00', '1'));
});
