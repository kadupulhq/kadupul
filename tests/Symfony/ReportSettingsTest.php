<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportSettings;

use Doctrine\DBAL\DriverManager;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportSettings;

// DbalReportSettings over a settings table and a formats directory, as the report form reads them.

beforeEach(function (): void {
    $this->directory = '';
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
});

afterEach(function (): void {
    if ($this->directory === '') {
        return;
    }
    foreach ((array) scandir($this->directory) as $entry) {
        if (is_string($entry) && !in_array($entry, ['.', '..'], true)) {
            $path = $this->directory . '/' . $entry;
            is_dir($path) ? rmdir($path) : unlink($path);
        }
    }
    rmdir($this->directory);
});

test('stored settings are read once and unusable ones fall back', function (): void {
    $settings = settings(['poller_interval' => '60', 'reports_default_image_format' => '11', 'settings_from_name' => 'Ops', 'settings_from_email' => 'ops@example.test']);
    expect($settings->pollerInterval())->toBe(60)
        ->and($settings->defaults())->toBe(['from_name' => 'Ops', 'from_email' => 'ops@example.test', 'attachment_type' => 11]);
    // The settings were read once; a later change is not seen by this request.
    $this->database->executeStatement("UPDATE settings SET value = '30' WHERE name = 'poller_interval'");
    expect($settings->pollerInterval())->toBe(60);

    // An interval below one, and an attachment type the save never accepted, use the legacy defaults.
    $fallback = settings(['poller_interval' => '0', 'reports_default_image_format' => '7']);
    expect($fallback->pollerInterval())->toBe(300)
        ->and($fallback->defaults())->toBe(['from_name' => '', 'from_email' => '', 'attachment_type' => 1])
        ->and(settings(['poller_interval' => 'five'])->pollerInterval())->toBe(300)
        ->and(settings([])->defaults()['attachment_type'])->toBe(1);
});

test('attachment types follow gd and the ln setting', function (): void {
    expect(array_keys(settings([], gd: true)->attachmentTypes()))->toBe([1, 2, 3, 11, 12, 13])
        ->and(array_keys(settings(['reports_allow_ln' => 'on'], gd: true)->attachmentTypes()))->toBe([1, 2, 3, 11, 12, 13, 91, 92, 93]);
});

test('format files are the described format files', function (): void {
    $this->directory = (string) realpath(sys_get_temp_dir()) . '/report-formats-' . bin2hex(random_bytes(8));
    expect(mkdir($this->directory, 0700))->toBeTrue()
        ->and(file_put_contents($this->directory . '/mine.format', "# Description: Mine: extra\n<style></style>\n"))->not->toBeFalse()
        ->and(file_put_contents($this->directory . '/plain.format', "<style></style>\n"))->not->toBeFalse()
        ->and(file_put_contents($this->directory . '/notes.txt', "# Description: Not a format\n"))->not->toBeFalse()
        ->and(mkdir($this->directory . '/folder.format', 0700))->toBeTrue();
    // As reports_get_format_files(): only files with a description, and only its first field.
    expect(settings([], $this->directory)->formatFiles())->toBe(['mine.format' => 'Mine (mine.format)'])
        ->and(settings([], $this->directory . '/missing')->formatFiles())->toBe([]);

    $shipped = settings([], dirname(__DIR__, 2) . '/formats')->formatFiles();
    expect($shipped['default.format'] ?? null)->toBe('Standard Formating (default.format)');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('index.php', $shipped);
});

/** @param array<string, string> $values */
function settings(array $values, string $formats = '/nonexistent', bool $gd = false): DbalReportSettings
{
    test()->database->executeStatement('DELETE FROM settings');
    foreach ($values as $name => $value) {
        test()->database->insert('settings', ['name' => $name, 'value' => $value]);
    }

    return new DbalReportSettings(test()->database, $formats, $gd);
}
