<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallationProductVersion;

use Kadupul\Platform\Infrastructure\Legacy\InstallationProductVersion;
use Symfony\Component\Filesystem\Filesystem;

test('version and optional beta read without executing globals', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-about-version-' . bin2hex(random_bytes(8));
    $fs = new Filesystem();
    $fs->mkdir($root . '/include');
    try {
        $fs->dumpFile($root . '/include/cacti_version', " 1.2.31\n");
        foreach (["// define('CACTI_VERSION_BETA', 1);" => null, "if (false) { define('CACTI_VERSION_BETA', 8); }" => null, "if (false) define('CACTI_VERSION_BETA', 8);" => null, "define('CACTI_VERSION_BETA', 2);" => '2', "define('CACTI_VERSION_BETA', '<beta>');" => '<beta>'] as $source => $beta) {
            $fs->dumpFile($root . '/include/global.php', "<?php\nthrow new \RuntimeException('must not execute');\n" . $source);
            $release = (new InstallationProductVersion($root, $fs))->release();
            expect($release->version)->toBe('1.2.31')
                ->and($release->beta)->toBe($beta);
        }
        expect(defined('CACTI_VERSION_BETA'))->toBeFalse();
    } finally {
        $fs->remove($root);
    }
});
