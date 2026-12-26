<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BoostImageCacheCommand;

use Kadupul\Graphing\Application\Command\PurgeBoostImageCache;
use Kadupul\Graphing\Application\Port\BoostImageCacheUnavailable;
use Kadupul\Graphing\Domain\BoostGraphCacheKey;
use Kadupul\Graphing\Infrastructure\Legacy\InstallationBoostImageCache;
use Kadupul\Graphing\Infrastructure\Symfony\BoostImageCacheCommand;
use Kadupul\Graphing\Infrastructure\Symfony\PurgeBoostImageCacheHandler;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function (): void {
    $this->base = sys_get_temp_dir() . '/kadupul-boost-cache-' . bin2hex(random_bytes(8));
    $this->cache = $this->base . '/cache';
    mkdir($this->cache, 0700, true);
    $this->base = (string) realpath($this->base);
    $this->cache = $this->base . '/cache';
});

afterEach(function (): void {
    (new Filesystem())->remove($this->base);
});

/** @param array<string, string> $settings */
function adapter(array $settings): InstallationBoostImageCache
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    foreach ($settings as $name => $value) {
        $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
    }
    $connection = new class ($pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };

    return new InstallationBoostImageCache($connection, test()->base);
}

function configured(string $enabled = 'on'): InstallationBoostImageCache
{
    return adapter(['boost_png_cache_enable' => $enabled, 'boost_png_cache_directory' => test()->cache]);
}

function file(string $name, int $age): string
{
    $path = test()->cache . '/' . $name;
    file_put_contents($path, 'image');
    touch($path, time() - $age);

    return $path;
}

test('deletes only expired cache files', function (): void {
    $old = file('modern_lgi_7_rrai_1_rk_' . HASH . '.png', 7200);
    $oldThumb = file('modern_lgi_7_rrai_0_tsi_86400_height_120_width_200_rk_' . HASH . '_thumb.png', 7200);
    $fresh = file('modern_lgi_8_rrai_1_rk_' . HASH . '.png', 60);

    expect(configured()->purgeOlderThan(3600))->toBe(2)
        ->and($old)->not->toBeFile()
        ->and($oldThumb)->not->toBeFile()
        ->and($fresh)->toBeFile();
});

test('ignores symlink and foreign files', function (): void {
    $outside = $this->base . '/outside.png';
    file_put_contents($outside, 'image');
    touch($outside, time() - 7200);
    $link = $this->cache . '/modern_lgi_7_rrai_1_rk_' . HASH . '.png';
    symlink($outside, $link);
    $notes = file('notes.txt', 7200);
    $foreignPng = file('other.png', 7200);
    mkdir($this->cache . '/modern_lgi_9_rrai_1_rk_' . HASH . '.png');

    expect(configured()->purgeOlderThan(3600))->toBe(0)
        ->and(is_link($link))->toBeTrue()
        ->and($outside)->toBeFile();
    foreach ([$notes, $foreignPng] as $kept) {
        expect($kept)->toBeFile();
    }
    expect($this->cache . '/modern_lgi_9_rrai_1_rk_' . HASH . '.png')->toBeDirectory();
});

test('deletes expired temp files left by interrupted writes', function (): void {
    expect(preg_match("/define\\('BOOST_PNG_TEMP_PREFIX', '([^']+)'\\);/", (string) file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), $prefix))->toBe(1);
    $old = file($prefix[1] . '0123456789abcdef', 7200);
    $fresh = file($prefix[1] . 'fedcba9876543210', 60);
    $outside = $this->base . '/outside';
    file_put_contents($outside, 'image');
    touch($outside, time() - 7200);
    $link = $this->cache . '/' . $prefix[1] . 'aaaaaaaaaaaaaaaa';
    symlink($outside, $link);
    mkdir($this->cache . '/' . $prefix[1] . 'bbbbbbbbbbbbbbbb');
    touch($this->cache . '/' . $prefix[1] . 'bbbbbbbbbbbbbbbb', time() - 7200);

    expect(configured()->purgeOlderThan(3600))->toBe(1)
        ->and($old)->not->toBeFile()
        ->and($fresh)->toBeFile()
        ->and(is_link($link))->toBeTrue()
        ->and($outside)->toBeFile()
        ->and($this->cache . '/' . $prefix[1] . 'bbbbbbbbbbbbbbbb')->toBeDirectory();
});

test('symlinked cache directory outside the installation is refused', function (): void {
    $elsewhere = sys_get_temp_dir() . '/kadupul-boost-elsewhere-' . bin2hex(random_bytes(8));
    mkdir($elsewhere);
    try {
        $victim = $elsewhere . '/modern_lgi_7_rrai_1_rk_' . HASH . '.png';
        file_put_contents($victim, 'image');
        touch($victim, time() - 7200);
        symlink($elsewhere, $this->base . '/linked');
        $cache = adapter(['boost_png_cache_enable' => 'on', 'boost_png_cache_directory' => $this->base . '/linked']);

        try {
            $cache->purgeOlderThan(3600);
            $this->fail('A cache directory resolving outside the installation was purged.');
        } catch (BoostImageCacheUnavailable) {
            expect($victim)->toBeFile();
        }
    } finally {
        (new Filesystem())->remove($elsewhere);
    }
});

test('unconfigured directory is a failure not a noop', function (array $settings): void {
    $this->expectException(BoostImageCacheUnavailable::class);
    adapter($settings)->purgeOlderThan(3600);
})->with('unconfigured');

dataset('unconfigured', function (): iterable {
    yield 'no setting' => [[]];
    yield 'empty' => [['boost_png_cache_directory' => '']];
    yield 'missing directory' => [['boost_png_cache_directory' => '/nonexistent/kadupul-boost-cache']];
    yield 'filesystem root' => [['boost_png_cache_directory' => '/']];
});

test('installation root is not a cache directory', function (): void {
    $this->expectException(BoostImageCacheUnavailable::class);
    adapter(['boost_png_cache_directory' => $this->base])->purgeOlderThan(3600);
});

test('command reports count as json', function (): void {
    file('modern_lgi_7_rrai_1_rk_' . HASH . '.png', 7200);
    $tester = new CommandTester(new BoostImageCacheCommand(configured('off')));

    expect($tester->execute(['--json' => true]))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR))->toBe(['status' => 'ok', 'removed' => 1]);
});

test('command fails when unconfigured', function (): void {
    $tester = new CommandTester(new BoostImageCacheCommand(adapter([])));

    expect($tester->execute(['--json' => true]))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('failed')
        ->and($tester->execute([]))->toBe(1)
        ->and($tester->getDisplay())->toContain('boost_png_cache_directory');
});

test('handler skips when cache is disabled and purges when enabled', function (): void {
    $path = file('modern_lgi_7_rrai_1_rk_' . HASH . '.png', 7200);

    (new PurgeBoostImageCacheHandler(configured('off')))(new PurgeBoostImageCache());
    expect($path)->toBeFile();

    (new PurgeBoostImageCacheHandler(configured('on')))(new PurgeBoostImageCache());
    expect($path)->not->toBeFile();
});

test('file pattern matches every name the cache key produces', function (): void {
    $viewer = ['theme' => 'modern', 'selected_theme' => 'my-theme_2', 'color_mode' => '', 'fonts' => '', 'date_format' => '1',
        'datechar' => '1', 'php_tz' => 'UTC', 'tz' => '', 'lang' => '', 'locale' => '', 'country' => ''];
    foreach ([[1, []], [0, ['graph_height' => 120, 'graph_width' => '200']], [0, ['graph_nolegend' => 'on']], [0, ['graph_height' => -5]]] as [$rra, $graph]) {
        $name = basename(BoostGraphCacheKey::fromGraphRequest(7, $rra, 86400, $graph, $viewer)->fileName('/c'));
        expect(preg_match(BoostGraphCacheKey::FILE_PATTERN, $name))->toBe(1, $name);
    }
    expect(preg_match(BoostGraphCacheKey::FILE_PATTERN, 'x_lgi_1_rrai_1_rk_abc.png'))->toBe(0)
        ->and(preg_match(BoostGraphCacheKey::FILE_PATTERN, "modern_lgi_1_rrai_1_rk_" . HASH . ".png\n"))->toBe(0);
});
