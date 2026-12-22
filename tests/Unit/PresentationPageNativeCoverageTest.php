<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\TestCase;

final class PresentationPageNativeCoverageTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    // Every page this test rendered is now served by Symfony and Twig, so no
    // native page scenario or recorded page oracle may remain. Restoring either
    // one without restoring the native rendering comparison fails here.
    public function testNoLegacyPageScenarioOrOracleRemainsUnverified(): void
    {
        $scenarios = require dirname(__DIR__) . '/Fixtures/legacy-form-golden-scenarios.php';

        self::assertSame(array(), $scenarios['pages']);
        self::assertSame(array(), glob(dirname(__DIR__) . '/Golden/forms/pages/*'));
    }

    public function testClockPatchedSourceCannotQualifyAsNativePageEvidence(): void
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/presentation-clock-control-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $goldenSource = file_get_contents($root . '/tests/Fixtures/legacy-form-golden.php');
            $producerSource = file_get_contents($root . '/tests/Fixtures/presentation-pages-native.php');
            self::assertNotFalse($goldenSource);
            self::assertNotFalse($producerSource);
            $goldenSource = str_replace("if (!defined('PRESENTATION_PAGE_NATIVE'))", 'if (true)', $goldenSource, $changedMode);
            self::assertSame(1, $changedMode);
            $producerSource = str_replace("require \$root . '/tests/Fixtures/legacy-form-golden.php';", 'require ' . var_export($directory . '/clock-patched.php', true) . ';', $producerSource, $changedInclude);
            self::assertSame(1, $changedInclude);
            // No page scenario remains, so the control renders a field-method
            // scenario through the same producer and observer.
            $producerSource = str_replace("\$scenario = \$cases['pages'][\$case];", "\$scenario = \$cases['methods'][\$case];", $producerSource, $changedScenario);
            $producerSource = str_replace("!isset(\$cases['pages'][\$case])", "!isset(\$cases['methods'][\$case])", $producerSource, $changedGuard);
            self::assertSame(array(1, 1), array($changedScenario, $changedGuard));
            self::assertSame(strlen($goldenSource), file_put_contents($directory . '/clock-patched.php', $goldenSource));
            self::assertSame(strlen($producerSource), file_put_contents($directory . '/producer.php', $producerSource));
            $environment = getenv();
            $environment['PRESENTATION_PAGE_COVERAGE'] = '0';
            $process = proc_open(
                array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'date.timezone=UTC', $directory . '/producer.php', $root, $directory, 'textbox-default'),
                array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $directory . '/stdout', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
                $pipes,
                $root,
                $environment
            );
            self::assertIsResource($process);
            self::assertSame(255, proc_close($process));
            self::assertStringContainsString('Clock-patched sources cannot establish native coverage', file_get_contents($directory . '/stderr'));
            self::assertSame(array(), glob($directory . '/*.coverage'));
        } finally {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }
}
