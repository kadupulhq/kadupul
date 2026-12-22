<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$aggregateTemplateSource = file_get_contents(__DIR__ . '/../../templates/graphing/aggregate_graph_edit.html.twig');
$aggregateWorkerSource   = file_get_contents(__DIR__ . '/../../bin/legacy-aggregate-graph-editor.php');

test('GHSA-cfhh-pwvx-gp5g: aggregate rfilter text input is Twig auto-escaped', function () use ($aggregateTemplateSource) {
    expect($aggregateTemplateSource)->toContain('value="{{ itemsFilters.rfilter }}"')
        ->and($aggregateTemplateSource)->not->toContain('itemsFilters.rfilter|raw');
});

test('GHSA-cfhh-pwvx-gp5g: the encoded rfilter is emitted as the input value attribute', function () use ($aggregateTemplateSource) {
    expect($aggregateTemplateSource)->toContain('<input id="rfilter" name="rfilter" value="{{ itemsFilters.rfilter }}" maxlength="50">');
});

test('GHSA-cfhh-pwvx-gp5g: rfilter SQL side still runs through db_qstr_rlike', function () use ($aggregateWorkerSource) {
    expect($aggregateWorkerSource)->toContain('db_qstr_rlike($rfilter)');
});
