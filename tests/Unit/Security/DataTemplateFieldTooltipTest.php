<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace DataTemplateFieldTooltipTest;

use Kadupul\Graphing\Domain\DataTemplateEdit;

$root = dirname(__DIR__, 3);
require_once $root . '/src/Graphing/Domain/DataTemplateSelection.php';
require_once $root . '/src/Graphing/Domain/EditRefusal.php';
require_once $root . '/src/Graphing/Domain/DataTemplateRejected.php';
require_once $root . '/src/Graphing/Domain/DataTemplateEdit.php';

foreach (array('lib/html.php' => array('html_escape_charset', 'html_escape'), 'lib/html_utility.php' => array('display_tooltip')) as $file => $helpers) {
    $contents = file_get_contents($root . '/' . $file);
    if ($contents === false) {
        throw new \RuntimeException('Unreadable helper source: ' . $file);
    }
    require_once $root . '/tests/Helpers/PhpSource.php';
    foreach ($helpers as $helper) {
        eval('namespace DataTemplateFieldTooltipTest; ' . \test_php_function_source($contents, $helper));
    }
}

function tooltip_span(string $html): \DOMElement
{
    $doc = new \DOMDocument();
    $doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');

    foreach (array('img', 'script', 'svg', 'iframe') as $tag) {
        expect($doc->getElementsByTagName($tag)->length)->toBe(0);
    }

    foreach ($doc->getElementsByTagName('*') as $element) {
        foreach ($element->attributes as $attribute) {
            expect(strncmp($attribute->name, 'on', 2))->not->toBe(0);
        }
    }

    $spans = $doc->getElementsByTagName('span');
    expect($spans->length)->toBe(1);

    return $spans->item(0);
}

dataset('data template field names', array(
    'Index Value',
    'réseau 日本語',
    '<img src=x onerror=alert(1)>',
    '</span><script>alert(1)</script>',
    '"><svg onload=alert(1)>',
));

test('data input field names reach the template tooltip as text', function ($name) {
    $help = DataTemplateEdit::customFieldHelp(array('data_name' => 'custom_field', 'name' => $name), array());

    expect($help)->toBe($name)
        ->and(tooltip_span(display_tooltip(html_escape($help)))->textContent)->toBe($name);
})->with('data template field names');

test('host field descriptions keep their existing tooltip text', function () {
    $fields = array(
        'hostname'       => array('description' => 'Fully qualified hostname or IP address.'),
        'snmp_community' => array('description' => 'SNMP read community for this device.'),
    );

    expect(DataTemplateEdit::customFieldHelp(array('data_name' => 'management_ip', 'name' => 'IP'), $fields))->toBe('Fully qualified hostname or IP address.');
    expect(DataTemplateEdit::customFieldHelp(array('data_name' => 'snmp_community', 'name' => 'Community'), $fields))->toBe('SNMP read community for this device.');
});
