<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\PresentationPageNativeCoverage;

require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';

// Every page this test rendered is now served by Symfony and Twig, so no
// native page scenario or recorded page oracle may remain. Restoring either
// one without restoring the native rendering comparison fails here.
test('no legacy page scenario or oracle remains unverified', function (): void {
    $scenarios = require dirname(__DIR__) . '/Fixtures/legacy-form-golden-scenarios.php';

    expect($scenarios['pages'])->toBe(array())
        ->and(glob(dirname(__DIR__) . '/Golden/forms/pages/*'))->toBe(array());
});

test('clock patched source cannot qualify as native page evidence', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/presentation-clock-control-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    try {
        $goldenSource = file_get_contents($root . '/tests/Fixtures/legacy-form-golden.php');
        $producerSource = file_get_contents($root . '/tests/Fixtures/presentation-pages-native.php');
        expect($goldenSource)->not->toBeFalse()
            ->and($producerSource)->not->toBeFalse();
        $goldenSource = str_replace("if (!defined('PRESENTATION_PAGE_NATIVE'))", 'if (true)', $goldenSource, $changedMode);
        expect($changedMode)->toBe(1);
        $producerSource = str_replace("require \$root . '/tests/Fixtures/legacy-form-golden.php';", 'require ' . var_export($directory . '/clock-patched.php', true) . ';', $producerSource, $changedInclude);
        expect($changedInclude)->toBe(1);
        // No page scenario remains, so the control renders a field-method
        // scenario through the same producer and observer.
        $producerSource = str_replace("\$scenario = \$cases['pages'][\$case];", "\$scenario = \$cases['methods'][\$case];", $producerSource, $changedScenario);
        $producerSource = str_replace("!isset(\$cases['pages'][\$case])", "!isset(\$cases['methods'][\$case])", $producerSource, $changedGuard);
        expect(array($changedScenario, $changedGuard))->toBe(array(1, 1))
            ->and(file_put_contents($directory . '/clock-patched.php', $goldenSource))->toBe(strlen($goldenSource))
            ->and(file_put_contents($directory . '/producer.php', $producerSource))->toBe(strlen($producerSource));
        $environment = getenv();
        $environment['PRESENTATION_PAGE_COVERAGE'] = '0';
        $process = proc_open(
            array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'date.timezone=UTC', $directory . '/producer.php', $root, $directory, 'textbox-default'),
            array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $directory . '/stdout', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
            $pipes,
            $root,
            $environment
        );
        expect($process)->toBeResource()
            ->and(proc_close($process))->toBe(255)
            ->and(file_get_contents($directory . '/stderr'))->toContain('Clock-patched sources cannot establish native coverage')
            ->and(glob($directory . '/*.coverage'))->toBe(array());
    } finally {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
});
