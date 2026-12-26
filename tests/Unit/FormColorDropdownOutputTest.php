<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\FormColorDropdownOutput;

use DOMDocument;
use DOMXPath;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('native dropdown encodes every output and keeps its session key', function (array $scenario): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/color-dropdown-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    try {
        $command = array(PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'auto_prepend_file=', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/color-dropdown-native.php', json_encode($scenario, JSON_THROW_ON_ERROR));
        if ($coverage !== null) {
            $command[] = $directory;
        }
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stdout . $stderr)
            ->and($stderr)->toBe('');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            expect($document->loadHTML($result['html'], LIBXML_NONET))->toBeTrue();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        expect($xpath->query('//select'))->toHaveCount(1);
        $select = $xpath->query('//select')->item(0);
        expect($select->getAttribute('id'))->toBe($scenario['name'])
            ->and($select->getAttribute('name'))->toBe($scenario['name'])
            ->and($select->getAttribute('class'))->toBe('colordropdown' . ($scenario['class'] !== '' ? ' ' . $scenario['class'] : ''))
            ->and($select->hasAttribute('onfocus'))->toBeFalse();
        $expectedPrevious = $scenario['previous'] === '' ? $scenario['default'] : $scenario['previous'];
        $expectedColor = '';
        $selected = '';
        foreach ($scenario['colors'] as $color) {
            if ($color[0] === $expectedPrevious) {
                $expectedColor = $color[1];
                $selected = (string) (int) $color[0];
            }
        }
        expect($select->getAttribute('style'))->toBe('background-color: #' . $expectedColor . ';');
        $none = !empty($scenario['handoff']) ? 'None' : $scenario['none'];
        $options = $xpath->query('//select/option');
        expect($options)->toHaveCount(count($scenario['colors']) + ($none !== '' ? 1 : 0));
        if ($none !== '') {
            expect($options->item(0)->getAttribute('value'))->toBe('0')
                ->and($options->item(0)->textContent)->toBe($none);
        }
        foreach ($scenario['colors'] as $index => $color) {
            $option = $options->item($index + ($none !== '' ? 1 : 0));
            expect($option->getAttribute('value'))->toBe((string) (int) $color[0])
                ->and($option->getAttribute('data-color'))->toBe($color[1])
                ->and($option->getAttribute('style'))->toBe('background-color: #' . $color[1] . ';')
                ->and($option->hasAttribute('selected'))->toBe($color[0] === $expectedPrevious)
                ->and($option->textContent)->toBe($color[2] === '' ? 'Kadupul Color (' . $color[1] . ')' : $color[2] . ' (' . $color[1] . ')');
        }
        $handler = 'this.style.backgroundColor=this.options[this.selectedIndex].style.backgroundColor;setColour()';
        if (!empty($scenario['handoff'])) {
            \PHPUnit\Framework\Assert::assertArrayNotHasKey('form_change_actions', $result['session']);
            $scripts = $xpath->query('//script');
            expect($scripts)->toHaveCount(1)
                ->and($scripts->item(0)->getAttribute('nonce'))->not->toBe('')
                ->and($scripts->item(0)->textContent)->toContain($handler);
        } else {
            expect($result['session']['form_change_actions'][$scenario['name']])->toBe($handler)
                ->and($xpath->query('//script'))->toHaveCount(0);
        }
        expect($xpath->query('//x'))->toHaveCount(0);
        if (!empty($scenario['handoff']) && !empty($scenario['spacer'])) {
            $spacer = $xpath->query('//div[contains(@class, "formHeaderText")]');
            expect($spacer)->toHaveCount(1)
                ->and($spacer->item(0)->textContent)->toBe('Header <x>untrusted</x>')
                ->and($xpath->query('//*[@onfocus]'))->toHaveCount(0);
        }
        if (!empty($scenario['handoff'])) {
            $row = $xpath->query('//div[contains(@class, "formRow")]')->item(0);
            expect($row->getAttribute('id'))->toBe('row_' . $scenario['name']);
        }
        if (!empty($scenario['controls'])) {
            foreach (array('font', 'dirpath', 'filepath') as $id) {
                $input = $xpath->query('//input[@id="' . $id . '"]')->item(0);
                $value = $scenario['session']['sess_field_values'][$id] ?? (!empty($scenario['controls_empty']) ? 'default' : 'saved');
                expect($input->getAttribute('value'))->toBe($value)
                    ->and($input->getAttribute('maxlength'))->toBe('64')
                    ->and(str_contains($input->getAttribute('class'), 'txtErrorTextBox'))->toBe(!empty($scenario['session']['sess_error_fields'][$id]));
            }
            expect($xpath->query('//input[@id="enabled"]')->item(0)->hasAttribute('checked'))->toBeTrue()
                ->and($xpath->query('//input[@id="file"]')->item(0)->getAttribute('accept'))->toBe('.xml');
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        } rmdir($directory);
    }
})->with('dropdowns');

dataset('dropdowns', function (): array {
    $plain = array('name' => 'colour', 'previous' => '5', 'default' => '', 'none' => 'None', 'class' => '', 'colors' => array(array('5', 'FFFFFF', 'White')));
    $hostile = array_replace($plain, array('name' => "n'><x", 'class' => "c' onfocus='alert(1)", 'none' => 'None<i>', 'colors' => array(array('5', "A'\"><x", 'Name<i>'))));
    $plain['spacer'] = true;
    return array(array($hostile), array(array_replace($plain, array('previous' => '', 'default' => '5', 'none' => ''))), array(array_replace($plain, array('previous' => 'missing', 'colors' => array()))), array(array_replace($plain, array('colors' => array(array('7junk', '123456', 'Prefix'), array('junk', 'ABCDEF', ''))))), array(array_replace($hostile, array('handoff' => true))), array(array_replace($plain, array('handoff' => true, 'controls' => true, 'controls_empty' => true))), array(array_replace($plain, array('handoff' => true, 'controls' => true, 'session' => array('sess_error_fields' => array('font' => true, 'dirpath' => true), 'sess_field_values' => array('font' => 'submitted', 'dirpath' => 'submitted'))))));
});
