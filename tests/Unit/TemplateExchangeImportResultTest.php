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
foreach (['template_exchange_template_result', 'template_exchange_rows', 'template_exchange_texts', 'template_exchange_text'] as $function) {
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . test_php_function_source($source, $function)); // nosemgrep: php.lang.security.eval-use.eval-use
}

const TYPES = ['host_template' => 'Device Template'];

function debug(): array
{
    return ['host_template' => [[
        'hash' => 'hash_0d0000a1b2c3', 'type' => 'updated', 'title' => 'Router &lt;b&gt;', 'dep' => ['x' => 'met', 'y' => 'unmet'],
        'differences' => ['<span class="deviceUp">changed</span>'], 'orphans' => [],
    ]]];
}

test('a successful template import succeeds', function () {
    expect(template_exchange_template_result(false, debug(), [], TYPES))->toBe(['succeeded' => true, 'messages' => [], 'files' => []]);
});

test('a failed template import does not succeed', function () {
    expect(template_exchange_template_result(false, false, [], TYPES)['succeeded'])->toBeFalse();
});

test('a malformed template file that only adds an import message does not succeed', function () {
    $result = template_exchange_template_result(false, [], ['Invalid XML: unexpected end of file'], TYPES);

    expect($result['succeeded'])->toBeFalse()
        ->and($result['messages'])->toBe(['Invalid XML: unexpected end of file']);
});

test('an import that leaves nothing to change still succeeds', function () {
    expect(template_exchange_template_result(false, [], [], TYPES)['succeeded'])->toBeTrue();
});

test('a successful preview returns the template rows as plain text', function () {
    $result = template_exchange_template_result(true, debug(), [], TYPES);

    expect($result)->not->toHaveKey('succeeded')
        ->and($result['messages'])->toBe([])
        ->and($result['templates'])->toBe([[
            'hash' => 'hash_0d0000a1b2c3', 'type' => 'Device Template', 'name' => 'Router <b>', 'status' => 'updated',
            'met' => 1, 'unmet' => 1, 'differences' => ['changed'], 'orphans' => [],
        ]]);
});

test('a failed preview reports why', function (mixed $debug, array $texts, array $expected) {
    $result = template_exchange_template_result(true, $debug, $texts, TYPES);

    expect($result['messages'])->toBe($expected)
        ->and($result['templates'])->toBe($debug === false ? [] : template_exchange_rows($debug, TYPES));
})->with([
    'unreadable file' => [false, [], ['The XML file could not be read.']],
    'import message' => [false, ['Invalid XML'], ['Invalid XML']],
    'rows with a message' => [debug(), ['Unmet dependency'], ['Unmet dependency']],
]);
