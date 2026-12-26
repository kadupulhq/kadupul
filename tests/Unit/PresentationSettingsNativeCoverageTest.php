<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\PresentationSettingsNativeCoverage;

use NativeChildCoverageEvidence;
use PresentationSettingsEvidence;

require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';
require_once __DIR__ . '/../Helpers/NativeChildCoverageEvidence.php';
require_once __DIR__ . '/../Helpers/PresentationSettingsEvidence.php';

test('actual settings save persists selected fields and preserves omitted and invalid values', function (string $case): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/presentation-settings-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $coverage = method_exists($this, 'getTestResultObject') ? $this->getTestResultObject()->getCodeCoverage() : null;
    try {
        $environment = getenv();
        $environment['PRESENTATION_SETTINGS_COVERAGE'] = $coverage === null ? '0' : '1';
        $process = proc_open(
            array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr',
                '-d', 'date.timezone=UTC', '-d', 'session.gc_maxlifetime=1440', '-d', 'upload_max_filesize=2M',
                '-d', 'post_max_size=8M', '-d', 'memory_limit=512M', '-d', 'max_execution_time=0', '-d', 'default_charset=UTF-8',
                '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
                $root . '/tests/Fixtures/presentation-settings-native.php', $root, $directory, $case),
            array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $directory . '/stdout', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
            $pipes,
            $root,
            $environment
        );
        expect($process)->toBeResource();
        $status = proc_close($process);
        $errors = file_get_contents($directory . '/stderr');
        expect($status)->toBe(0, $errors)
            ->and($errors)->toBe('');
        $result = json_decode(file_get_contents($directory . '/outcome.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($result['case'])->toBe($case)
            ->and(array_keys($result['after']))->toBe(PresentationSettingsEvidence::tables())
            ->and($result['after']['poller'])->toBe(array());
        if ($coverage !== null) {
            $sources = PresentationSettingsEvidence::sources();
            $markers = PresentationSettingsEvidence::markers($case);
            $hits = array('lib/settings_worker.php', 'src/Platform/Domain/Settings/SettingsSubmission.php', 'src/Platform/Infrastructure/Legacy/SettingsRuntime.php', 'lib/database.php');
            if (str_starts_with($case, 'font-')) {
                $hits = array_merge($hits, array('lib/functions.php', 'lib/graph_fonts.php', 'src/Graphing/Domain/Font/GraphFontResolver.php'));
                if (in_array($case, array('font-installed', 'font-uninstalled', 'font-unavailable'), true)) $hits[] = 'src/Graphing/Infrastructure/Fontconfig/InstalledFontFamilies.php';
            }
            $report = $directory . '/settings.coverage';
            $child = NativeChildCoverageEvidence::load($report, $root, 'tests/Fixtures/presentation-settings-native.php', $case, $sources, $markers, $hits);
            if ($case === 'general-selected' || $case === 'font-installed') {
                expect(NativeChildCoverageEvidence::verifyRejections(
                    $report,
                    $root,
                    'tests/Fixtures/presentation-settings-native.php',
                    $case,
                    $sources,
                    $markers,
                    $hits,
                    'cli/md5sum.php'
                ))->toBe(count($sources) + count($markers) + 10);
            }
            $coverage->merge($child);
        }
    } finally {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
})->with('mutations');

dataset('mutations', function (): array {
    $cases = array();
    foreach (array('general-selected', 'general-empty', 'general-multi-scalar', 'path-valid', 'path-invalid', 'auth-password-retain', 'auth-password-change', 'auth-password-mismatch', 'font-installed', 'font-uninstalled', 'font-empty', 'font-unavailable', 'font-malformed', 'font-theme-hidden') as $case) {
        $cases[$case] = array($case);
    }

    return $cases;
});

test('owned fontconfig port rejects an unexpected format argument', function (): void {
    $root = dirname(__DIR__, 2);
    $process = proc_open(
        array('/bin/sh', $root . '/tests/Fixtures/presentation-fontconfig-list.sh', '--format', '%{family}'),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        $root
    );
    expect($process)->toBeResource()
        ->and(stream_get_contents($pipes[1]))->toBe('')
        ->and(stream_get_contents($pipes[2]))->toBe('');
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(1);
});

test('incomplete or warning settings save cannot produce completed evidence', function (): void {
    $root = dirname(__DIR__, 2);
    $source = file_get_contents($root . '/tests/Fixtures/presentation-settings-native.php');
    expect($source)->toBeString()
        ->not->toBe('');
    foreach (array('omitted-save', 'captured-warning') as $control) {
        $case = 'general-selected';
        $call = $control === 'omitted-save' ? '$outcome = settings_worker_run(array(\'operation\' => \'save\', \'tab\' => $tab, \'fields\' => $request));'
            : 'if (($GLOBALS[\'diagnostics\'] ?? array()) !== array()) {';
        $directory = sys_get_temp_dir() . '/presentation-settings-control-' . bin2hex(random_bytes(8));
        expect(mkdir($directory, 0700))->toBeTrue();
        try {
            $replacement = $control === 'omitted-save' ? '/* Actual settings save omitted for outcome rejection control. */'
                : "trigger_error('native settings diagnostic control', E_USER_WARNING); " . $call;
            $altered = str_replace($call, $replacement, $source, $changed);
            expect($changed)->toBe(1)
                ->and(file_put_contents($directory . '/producer.php', $altered))->toBe(strlen($altered));
            $environment = getenv();
            $environment['PRESENTATION_SETTINGS_COVERAGE'] = '0';
            $process = proc_open(
                array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr',
                    '-d', 'date.timezone=UTC', $directory . '/producer.php', $root, $directory, $case),
                array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $directory . '/stdout', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
                $pipes,
                $root,
                $environment
            );
            expect($process)->toBeResource()
                ->and(proc_close($process))->toBe(255)
                ->and(file_get_contents($directory . '/stderr'))->toContain('RuntimeException')
                ->and($directory . '/outcome.json')->not->toBeFile()
                ->and(glob($directory . '/*.coverage'))->toBe(array());
        } finally {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }
});
