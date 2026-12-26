<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\FormRendererOutputContext;

use DOMDocument;
use DOMXPath;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('native form encoding round trips', function (array $scenario, string $expectedId): void {
    $html = render($scenario)['html'];
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($html, LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($document);
    expect($xpath->query('//form'))->toHaveCount(1);
    $form = $xpath->query('//form')->item(0);
    expect($form->getAttribute('action'))->toBe($scenario['action'])
        ->and($form->getAttribute('id'))->toBe($expectedId)
        ->and($form->getAttribute('name'))->toBe($expectedId)
        ->and($form->hasAttribute('onfocus'))->toBeFalse()
        ->and($form->getAttribute('enctype'))->toBe(!empty($scenario['multipart']) ? 'multipart/form-data' : '');
    $scripts = $xpath->query('//script');
    expect($scripts)->toHaveCount(1);
    $script = $scripts->item(0)->textContent;
    foreach (array("/getElementById\\('([^']*)'\\)/" => $expectedId, "/formArray\\['([^']*)'\\]/" => $expectedId, "/strURL\\s*=\\s*'([^']*)'/" => $scenario['action']) as $pattern => $expected) {
        expect(preg_match($pattern, $script, $match))->toBe(1)
            ->and(json_decode('"' . $match[1] . '"', true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
    }
})->with('forms');

dataset('forms', function (): array {
    return array(
        array(array('action' => "save.php' autofocus onfocus='alert(1)</script><script>", 'id' => "form' onfocus='alert(1)</script><script>"), "form' onfocus='alert(1)</script><script>"),
        array(array('action' => 'user_admin.php?tab=permsg&id=5', 'id' => ''), 'form1'),
        array(array('action' => 'save.php?value=%26%23%20&array[]=1', 'id' => '  a.b  ', 'multipart' => true), 'a.b')
    );
});

test('orphan and non ajax forms are warning free', function (): void {
    $orphan = render(array('orphan' => true))['html'];
    expect($orphan)->toContain("getElementById('')")
        ->toContain("strURL  = ''");
    $plain = render(array('action' => 'save.php', 'id' => 'plain', 'ajax' => false))['html'];
    expect($plain)->not->toContain('<script')
        ->toContain('</form>');
});

test('shared native input state preserves defaults and errors', function (array $scenario, string $value, bool $error): void {
    $result = render($scenario);
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    expect($document->getElementsByTagName('input')->item(0)->getAttribute('value'))->toBe($value)
        ->and(str_contains($result['html'], 'txtErrorTextBox'))->toBe($error);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('fixture', $result['session']['sess_error_fields'] ?? array());
})->with('inputs');

dataset('inputs', function (): array {
    $cases = array();
    foreach (array('directory', 'font') as $input) {
        $cases[] = array(array('input' => $input), 'default', false);
        $cases[] = array(array('input' => $input, 'value' => 'saved', 'current_id' => 1, 'session' => array('sess_error_fields' => array('fixture' => true), 'sess_field_values' => array('fixture' => "submitted'&"))), "submitted'&", true);
        $cases[] = array(array('input' => $input, 'value' => '', 'current_id' => 1, 'session' => array('sess_error_fields' => array())), '', false);
    }
    return $cases;
});

test('native edit form hands off checkbox file font and colour controls', function (): void {
    $result = render(array('controls' => true));
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $xpath = new DOMXPath($document);
    foreach (array('filepath', 'font') as $id) {
        $input = $xpath->query('//input[@id="' . $id . '"]')->item(0);
        expect($input->getAttribute('name'))->toBe($id)
            ->and($input->getAttribute('value'))->toBe('saved')
            ->and($input->getAttribute('maxlength'))->toBe('64');
    }
    expect($xpath->query('//input[@id="enabled"]')->item(0)->hasAttribute('checked'))->toBeTrue();
    $file = $xpath->query('//input[@id="file"]')->item(0);
    expect($file->getAttribute('type'))->toBe('file')
        ->and($file->getAttribute('accept'))->toBe('.xml');
    $colour = $xpath->query('//select[@id="drop_color"]')->item(0);
    expect($colour->getAttribute('style'))->toBe('background-color: #FFFFFF;')
        ->and($xpath->query('//select[@id="drop_color"]/option[@value="5"]')->item(0)->hasAttribute('selected'))->toBeTrue();
});

function render(array $scenario): array
{
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    $directory = sys_get_temp_dir() . '/form-renderer-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $command = array(PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'auto_prepend_file=', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', __DIR__ . '/../Fixtures/form-renderer-native.php', json_encode($scenario, JSON_THROW_ON_ERROR));
        if ($coverage !== null) {
            $command[] = $directory;
        }
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error)
            ->and($error)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
}
