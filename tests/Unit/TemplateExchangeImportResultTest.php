<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * templates_import.php once reported "The Template Import Succeeded." for
 * every import that was not a preview, even when import_xml_data() returned
 * false after rolling the import back. The template exchange worker now makes
 * that decision; its result function and the row builder are loaded from
 * bin/legacy-template-exchange.php and run here.
 */

namespace Kadupul\Tests\TemplateExchangeImportResult;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

$source = file_get_contents(dirname(__DIR__, 2) . '/bin/legacy-template-exchange.php');
if (!is_string($source)) {
    throw new \RuntimeException('Unable to read bin/legacy-template-exchange.php.');
}
foreach (['template_exchange_template_result', 'template_exchange_rows', 'template_exchange_found_files', 'template_exchange_codes', 'template_exchange_texts', 'template_exchange_text'] as $function) {
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . test_php_function_source($source, $function)); // nosemgrep: php.lang.security.eval-use.eval-use
}

function debug(): array
{
    return ['host_template' => [[
        'hash' => 'hash_0d0000a1b2c3', 'type' => 'updated', 'title' => 'Router &lt;b&gt;', 'dep' => ['x' => 'met', 'y' => 'unmet'],
        'differences' => ['<span class="deviceUp">changed</span>'], 'orphans' => [],
    ]]];
}

test('a successful template import succeeds', function () {
    expect(template_exchange_template_result(false, debug(), []))->toBe(['succeeded' => true, 'messages' => [], 'files' => []]);
});

test('a failed template import does not succeed', function () {
    expect(template_exchange_template_result(false, false, [])['succeeded'])->toBeFalse();
});

test('a malformed template file that only adds an import message does not succeed', function () {
    $result = template_exchange_template_result(false, [], [7]);

    expect($result['succeeded'])->toBeFalse()
        ->and($result['messages'])->toBe([7]);
});

test('an import that leaves nothing to change still succeeds', function () {
    expect(template_exchange_template_result(false, [], [])['succeeded'])->toBeTrue();
});

test('a successful preview returns the template rows as plain text keyed by hash type', function () {
    $result = template_exchange_template_result(true, debug(), []);

    expect($result)->not->toHaveKey('succeeded')
        ->and($result['messages'])->toBe([])
        ->and($result['files'])->toBe([])
        ->and($result['templates'])->toBe([[
            'hash' => 'hash_0d0000a1b2c3', 'type' => 'host_template', 'name' => 'Router <b>', 'status' => 'updated',
            'met' => 1, 'unmet' => 1, 'differences' => ['changed'], 'orphans' => [],
        ]]);
});

test('a preview lists the script and resource files the template uses', function () {
    $debug = debug() + ['files' => ['/base/scripts/a.php' => 'found', '/base/resource/q.xml' => 'notreadable', '/base/scripts/b.php' => 'missing', '/base/scripts/c.php' => 'other']];

    expect(template_exchange_template_result(true, $debug, [])['files'])->toBe([
        ['name' => '/base/scripts/a.php', 'statuses' => ['found']],
        ['name' => '/base/resource/q.xml', 'statuses' => ['notreadable']],
        ['name' => '/base/scripts/b.php', 'statuses' => ['missing']],
        ['name' => '/base/scripts/c.php', 'statuses' => ['missing']],
    ]);
});

test('a failed preview reports why', function (mixed $debug, array $codes, array $expected) {
    $result = template_exchange_template_result(true, $debug, $codes);

    expect($result['messages'])->toBe($expected)
        ->and($result['templates'])->toBe($debug === false ? [] : template_exchange_rows($debug));
})->with([
    'unreadable file' => [false, [], [7]],
    'import message' => [false, [16], [16]],
    'rows with a message' => [debug(), [45], [45]],
]);

test('raised message codes are reported once each, in order', function () {
    expect(template_exchange_codes([18, '7', 18, 'x', null, 7]))->toBe([18, 7])
        ->and(template_exchange_codes(false))->toBe([]);
});
