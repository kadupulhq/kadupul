<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/** @return array{form: DOMElement, submitId: mixed} the rendered form and the form ID its script binds */
function html_filter_rendered_form(string $id, string $action): array
{
    $program = <<<'PHP'
    [$root, $id, $action] = array_slice($argv, 1);
    require $root . '/tests/Helpers/PhpSource.php';
    require $root . '/lib/headers_secure.php';
    require $root . '/lib/html_filter.php';
    $html = file_get_contents($root . '/lib/html.php');
    foreach (['html_escape_charset', 'html_escape'] as $name) {
        eval(test_php_function_source($html, $name));
    }
    function __($value) { return $value; }
    function cacti_sizeof($value) { return count($value); }
    function html_start_box(...$args) {}
    function html_end_box(...$args) {}
    $filter = new CactiTableFilter('Fixture', $action, $id);
    $filter->set_filter_array(['rows' => []]);
    (new ReflectionMethod($filter, 'create_filter'))->invoke($filter);
    (new ReflectionMethod($filter, 'create_javascript'))->invoke($filter);
    PHP;
    $result = test_php_run([PHP_BINARY, '-d', 'default_charset=UTF-8', '-r', $program, '--', dirname(__DIR__, 2), $id, $action]);
    expect($result['status'])->toBe(0, $result['err'])->and($result['err'])->toBe('');
    $document = new DOMDocument();
    $document->loadHTML('<meta charset="UTF-8">' . $result['out']);
    $form = $document->getElementsByTagName('form')->item(0);
    expect($form->attributes->length)->toBe(2);
    $script = $document->getElementsByTagName('script')->item(0)->textContent;
    expect(preg_match('/getElementById\((.+?)\)\)\.on\(\'submit\'/', $script, $match))->toBe(1);

    return ['form' => $form, 'submitId' => json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)];
}

// docs/testing/pest-discovery.json tracks these five tests by name.
test('form_id is escaped with htmlspecialchars in create_filter', function (): void {
    foreach (['filters', '"group"', '<b>'] as $id) {
        expect(html_filter_rendered_form($id, 'devices.php')['form']->getAttribute('id'))->toBe($id);
    }
});

test('form_action is escaped with htmlspecialchars in create_filter', function (): void {
    foreach (['devices.php', 'devices.php?a="1"&b=<2>'] as $action) {
        expect(html_filter_rendered_form('filters', $action)['form']->getAttribute('action'))->toBe($action);
    }
});

test('form_id escaping uses ENT_QUOTES and UTF-8', function (): void {
    foreach (["site's", 'café & 地点'] as $id) {
        expect(html_filter_rendered_form($id, 'devices.php')['form']->getAttribute('id'))->toBe($id);
    }
});

test('form_action escaping uses ENT_QUOTES and UTF-8', function (): void {
    foreach (["devices.php?name=O'Reilly", 'devices.php?view=all&site=Zürich'] as $action) {
        expect(html_filter_rendered_form('filters', $action)['form']->getAttribute('action'))->toBe($action);
    }
});

test('form_id is also escaped in create_javascript', function (): void {
    foreach (["site's", '"group"', 'café & 地点', '</script><b>'] as $id) {
        expect(html_filter_rendered_form($id, 'devices.php')['submitId'])->toBe($id);
    }
});
