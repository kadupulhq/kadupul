<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\AutomationTreeReplacementNative;

use DOMDocument;
use DOMXPath;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('native replacement fails closed or preserves exact results', function (array $scenario, array $expected, string $diagnostic): void {
    $state = runNative($scenario + array('mode' => 'helper'));
    expect($state['result'])->toBe($expected);
    if ($diagnostic !== '') {
        expect($state['log'])->toContain('AUTOM8 WARNING:')
            ->toContain($diagnostic)
            ->toContain(str_replace(chr(127), '\\x7f', json_encode($scenario['search'], JSON_INVALID_UTF8_SUBSTITUTE)))
            ->not->toContain(chr(127));
    } else {
        expect($state['log'])->not->toContain('WARNING:');
    }
    expect($state['nodes'])->toHaveCount(2);
})->with('replacements');

dataset('replacements', function (): array {
    return array(
        'case insensitive' => array(array('search' => 'host-[0-9]+', 'replace' => 'Device', 'target' => 'HOST-17'), array('Device'), ''),
        'delimiter' => array(array('search' => 'sensor~[0-9]+', 'replace' => 'disk', 'target' => 'sensor~3'), array('disk'), ''),
        'directive equals delimiter' => array(array('search' => '^[~#%!@;`]+$', 'replace' => 'matched', 'target' => '~#%!@;`'), array('matched'), ''),
        'directive underscore delimiter' => array(array('search' => '^[~#%!@;`=]+$', 'replace' => 'matched', 'target' => '~#%!@;`='), array('matched'), ''),
        'rare delimiter' => array(array('search' => '^[~#%!@;`=/_]+$', 'replace' => 'matched', 'target' => '~#%!@;`=/_'), array('matched'), ''),
        'fallback literal' => array(array('search' => '^[~#%!@;`=/_' . chr(127) . ']+$', 'replace' => 'matched', 'target' => chr(127)), array('matched'), ''),
        'fallback escaped' => array(array('search' => '^[~#%!@;`=/_\\' . chr(127) . ']+$', 'replace' => 'matched', 'target' => chr(127)), array('matched'), ''),
        'fallback even backslashes' => array(array('search' => '^[~#%!@;`=/_]+\\\\' . chr(127) . '$', 'replace' => 'matched', 'target' => '~#%!@;`=/_\\' . chr(127)), array('matched'), ''),
        'fallback odd backslashes' => array(array('search' => '^[~#%!@;`=/_]+\\\\\\' . chr(127) . '$', 'replace' => 'matched', 'target' => '~#%!@;`=/_\\' . chr(127)), array('matched'), ''),
        'fallback quoted literal' => array(array('search' => '\\Q~#%!@;`=/_' . chr(127) . '\\E', 'replace' => 'matched', 'target' => '~#%!@;`=/_' . chr(127)), array('matched'), ''),
        'fallback quoted backslash' => array(array('search' => '\\Q~#%!@;`=/_\\' . chr(127) . '\\E', 'replace' => 'matched', 'target' => '~#%!@;`=/_\\' . chr(127)), array('matched'), ''),
        'fallback quoted then regex' => array(array('search' => '\\Q~#%!@;`=/_' . chr(127) . '\\E[0-9]+', 'replace' => 'matched', 'target' => '~#%!@;`=/_' . chr(127) . '42'), array('matched'), ''),
        'fallback unclosed quoted literal' => array(array('search' => '\\Q~#%!@;`=/_' . chr(127), 'replace' => 'matched', 'target' => '~#%!@;`=/_' . chr(127)), array('matched'), ''),
        'fallback block comment quote' => array(array('search' => '(?#~#%!@;`=/_\Q)' . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback delimiter inside comment' => array(array('search' => '(?#~#%!@;`=/_\Q' . chr(127) . ')' . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback extended line comment quote' => array(array('search' => '(?x)#~#%!@;`=/_\Q' . "\n" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback default LF ignores bare CR' => array(array('search' => '(?x)#~#%!@;`=/_' . "\r" . '\Q' . "\n" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback explicit LF ignores bare CR' => array(array('search' => '(*LF)(?x)#~#%!@;`=/_' . "\r" . '\Q' . "\n" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback CR ignores bare LF' => array(array('search' => '(*CR)(?x)#~#%!@;`=/_' . "\n" . '\Q' . "\r" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback CRLF ignores individual newlines' => array(array('search' => '(*CRLF)(?x)#~#%!@;`=/_' . "\r" . '\Q' . "\n\r\n" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANYCRLF' => array(array('search' => '(*ANYCRLF)(?x)#~#%!@;`=/_\Q' . "\r" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY vertical tab' => array(array('search' => '(*ANY)(?x)#~#%!@;`=/_\Q' . "\v" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY form feed' => array(array('search' => '(*ANY)(?x)#~#%!@;`=/_\Q' . "\f" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY byte NEL' => array(array('search' => '(*ANY)(?x)#~#%!@;`=/_\Q' . "\x85" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY UTF NEL' => array(array('search' => '(*UTF)(*ANY)(?x)#~#%!@;`=/_\Q' . "\u{85}" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY UTF line separator' => array(array('search' => '(*UTF)(*ANY)(?x)#~#%!@;`=/_\Q' . "\u{2028}" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback ANY UTF paragraph separator' => array(array('search' => '(*UTF)(*ANY)(?x)#~#%!@;`=/_\Q' . "\u{2029}" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback NUL comments' => array(array('search' => '(*NUL)(?x)#~#%!@;`=/_\Q' . "\0" . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback control verb hash literal' => array(array('search' => '(?x)(*MARK:~#%!@;`=/_)\Q' . chr(127) . '\E', 'replace' => 'matched', 'target' => chr(127)), array('matched'), ''),
        'fallback control verb quote literal' => array(array('search' => '(?x)(*MARK:~#%!@;`=/_\Q)\Q' . chr(127) . '\E', 'replace' => 'matched', 'target' => chr(127)), array('matched'), ''),
        'fallback callout double quote' => array(array('search' => '(?C"~#%!@;`=/_\\Q")' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout single quote' => array(array('search' => '(?C\'~#%!@;`=/_\\Q\')' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout backtick' => array(array('search' => '(?C`~#%!@;``=/_\\Q`)' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout caret' => array(array('search' => '(?C^~#%!@;`=/_\\Q^)' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout percent' => array(array('search' => '(?C%~#%%!@;`=/_\\Q%)' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout hash' => array(array('search' => '(?C#~##%!@;`=/_\\Q#)' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout dollar' => array(array('search' => '(?C$~#%!@;`=/_\\Q$)' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout braces' => array(array('search' => '(?C{~#%!@;`=/_\\Q})' . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback doubled callout ending' => array(array('search' => '(?C"~#%!@;`=/_""\Q")' . chr(127) . '\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback callout parentheses and mode restoration' => array(array('search' => '(?x:(?C"~#%!@;`=/_()\Q")\Q' . chr(127) . '\E)#', 'replace' => 'matched', 'target' => chr(127) . '#'), array('matched'), ''),
        'fallback short MARK hash literal' => array(array('search' => '(?x)(*:~#%!@;`=/_)\Q' . chr(127) . '\E', 'replace' => 'matched', 'target' => chr(127)), array('matched'), ''),
        'fallback reset extended mode' => array(array('search' => '(?^x)#~#%!@;`=/_\\Q' . "\n" . chr(127) . '\\d+', 'replace' => 'matched', 'target' => chr(127) . '42'), array('matched'), ''),
        'fallback reset disables extended mode' => array(array('search' => '(?x)(?#~#%!@;`=/_)(?^)' . chr(127) . '#\\d+', 'replace' => 'matched', 'target' => chr(127) . '#42'), array('matched'), ''),
        'fallback scoped reset extended mode' => array(array('search' => '(?^x:#~#%!@;`=/_\\Q' . "\n" . chr(127) . '\\d+)#', 'replace' => 'matched', 'target' => chr(127) . '42#'), array('matched'), ''),
        'fallback scoped reset restores extended mode' => array(array('search' => '(?x)(?^:(?#~#%!@;`=/_)' . chr(127) . '#\\d+)#\\Q' . "\n" . '$', 'replace' => 'matched', 'target' => chr(127) . '#42'), array('matched'), ''),
        'fallback scoped extended mode' => array(array('search' => '(?x:(?#~#%!@;`=/_\Q)' . chr(127) . '\d+)#', 'replace' => 'matched', 'target' => chr(127) . '42#'), array('matched'), ''),
        'fallback disabled extended mode' => array(array('search' => '(?x)(?#~#%!@;`=/_)(?-x)' . chr(127) . '#\d+', 'replace' => 'matched', 'target' => chr(127) . '#42'), array('matched'), ''),
        'fallback nested flag restoration' => array(array('search' => '((?x)(?#~#%!@;`=/_)' . chr(127) . '\d+)#', 'replace' => 'matched', 'target' => chr(127) . '42#'), array('matched'), ''),
        'fallback quoted comment syntax' => array(array('search' => '\Q(?#~#%!@;`=/_' . chr(127) . ')\E', 'replace' => 'matched', 'target' => '(?#~#%!@;`=/_' . chr(127) . ')'), array('matched'), ''),
        'fallback class comment syntax' => array(array('search' => '^[~#%!@;`=/_()?' . chr(127) . ']+$', 'replace' => 'matched', 'target' => '(?#' . chr(127)), array('matched'), ''),
        'fallback initial class bracket' => array(array('search' => '^[]~#%!@;`=/_' . chr(127) . ']+$', 'replace' => 'matched', 'target' => ']' . chr(127)), array('matched'), ''),
        'fallback POSIX class' => array(array('search' => '^[[:digit:]~#%!@;`=/_' . chr(127) . ']+$', 'replace' => 'matched', 'target' => '42' . chr(127)), array('matched'), ''),
        'fallback invalid preserves diagnostic' => array(array('search' => '[~#%!@;`=/_' . chr(127), 'replace' => 'x', 'target' => 'y'), array(), 'Internal error'),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), array(), 'Internal error'),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'matched', 'target' => str_repeat('a', 255) . '!'), array(), 'Backtrack limit exhausted'),
        'split empty segments' => array(array('search' => '^host$', 'replace' => 'A\\n\\nB\\n', 'target' => 'host'), array('A', 'B'), ''),
        'nonmatching' => array(array('search' => '^other$', 'replace' => 'x', 'target' => 'host'), array('host'), ''),
        'slash' => array(array('search' => 'eth(\\d+)/(\\d+)', 'replace' => 'Port$1-$2', 'target' => 'eth12/5'), array('Port12-5'), ''),
    );
});

test('native tree handoff creates only complete nested headers', function (array $scenario, array $titles): void {
    $state = runNative($scenario + array('mode' => 'handoff', 'repeat' => true));
    expect($state['nodes'][0]['title'])->toBe('Parent')
        ->and($state['nodes'][1]['title'])->toBe('Unrelated')
        ->and((int) $state['nodes'][1]['graph_tree_id'])->toBe(9)
        ->and(array_column(array_slice($state['nodes'], 2), 'title'))->toBe($titles);
    $parent = 77;
    foreach (array_slice($state['nodes'], 2) as $node) {
        expect((int) $node['parent'])->toBe($parent)
            ->and((int) $node['graph_tree_id'])->toBe(8);
        $parent = (int) $node['id'];
    }
    expect((int) $state['result'])->toBe($parent);
    if (!$titles) {
        expect($state['log'])->toContain('AUTOM8 WARNING:');
    }
})->with('handoffs');

dataset('handoffs', function (): array {
    return array(
        'nested' => array(array('search' => '^host$', 'replace' => 'A\\nB', 'target' => 'host'), array('A', 'B')),
        'slash' => array(array('search' => 'eth(\\d+)/(\\d+)', 'replace' => 'Port$1-$2', 'target' => 'eth12/5'), array('Port12-5')),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), array()),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'x', 'target' => str_repeat('a', 255) . '!'), array()),
    );
});

test('native preview renders complete replacement or empty cell', function (array $scenario, string $expected): void {
    $state = runNative($scenario + array('mode' => 'preview'));
    $document = new DOMDocument();
    @$document->loadHTML($state['html']);
    $cells = (new DOMXPath($document))->query('//tr[@id="line7"]/td');
    expect($cells)->toHaveCount(6)
        ->and($cells->item(5)->textContent)->toBe($expected);
    if ($expected !== '') {
        expect($state['html'])->toContain('A<br>---&nbsp;B');
    }
    expect($state['html'])->not->toContain('Warning:')
        ->not->toContain('Fatal error:')
        ->and($state['nodes'])->toHaveCount(2);
})->with('previews');

dataset('previews', function (): array {
    return array(
        'nested' => array(array('search' => '^host$', 'replace' => 'A\\nB', 'target' => 'host'), "A---\xc2\xa0B"),
        'invalid' => array(array('search' => '(', 'replace' => 'x', 'target' => 'y'), ''),
        'limited' => array(array('search' => '^(a+)+$', 'replace' => 'x', 'target' => str_repeat('a', 255) . '!'), ''),
    );
});

function runNative(array $scenario): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/native-automation-regex-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    try {
        $fixture = 'automation-module-native.php';
        $transport = $scenario;
        if (isset($scenario['search'])) {
            $transport['search_base64'] = base64_encode($scenario['search']);
            unset($transport['search']);
        }
        $command = array(PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'pcov.directory=/', '-d', 'error_reporting=24575', '-d', 'display_errors=stderr', $root . '/tests/Fixtures/' . $fixture, json_encode($transport, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = $directory;
        }
        $environment = getenv();
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory, $environment);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)
            ->and($stderr)->toBe('')
            ->and($stdout)->toBe('');
        $state = json_decode(file_get_contents($directory . '/result.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
        return $state;
    } finally {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
