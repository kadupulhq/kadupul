<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportSettings;
use PHPUnit\Framework\TestCase;

/** DbalReportSettings over a settings table and a formats directory, as the report form reads them. */
final class ReportSettingsTest extends TestCase
{
    private Connection $database;
    private string $directory = '';

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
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
    }

    public function testStoredSettingsAreReadOnceAndUnusableOnesFallBack(): void
    {
        $settings = $this->settings(['poller_interval' => '60', 'reports_default_image_format' => '11', 'settings_from_name' => 'Ops', 'settings_from_email' => 'ops@example.test']);
        self::assertSame(60, $settings->pollerInterval());
        self::assertSame(['from_name' => 'Ops', 'from_email' => 'ops@example.test', 'attachment_type' => 11], $settings->defaults());
        // The settings were read once; a later change is not seen by this request.
        $this->database->executeStatement("UPDATE settings SET value = '30' WHERE name = 'poller_interval'");
        self::assertSame(60, $settings->pollerInterval());

        // An interval below one, and an attachment type the save never accepted, use the legacy defaults.
        $fallback = $this->settings(['poller_interval' => '0', 'reports_default_image_format' => '7']);
        self::assertSame(300, $fallback->pollerInterval());
        self::assertSame(['from_name' => '', 'from_email' => '', 'attachment_type' => 1], $fallback->defaults());
        self::assertSame(300, $this->settings(['poller_interval' => 'five'])->pollerInterval());
        self::assertSame(1, $this->settings([])->defaults()['attachment_type']);
    }

    public function testAttachmentTypesFollowGdAndTheLnSetting(): void
    {
        self::assertSame([1, 2, 3, 11, 12, 13], array_keys($this->settings([], gd: true)->attachmentTypes()));
        self::assertSame([1, 2, 3, 11, 12, 13, 91, 92, 93], array_keys($this->settings(['reports_allow_ln' => 'on'], gd: true)->attachmentTypes()));
    }

    public function testFormatFilesAreTheDescribedFormatFiles(): void
    {
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/report-formats-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        self::assertNotFalse(file_put_contents($this->directory . '/mine.format', "# Description: Mine: extra\n<style></style>\n"));
        self::assertNotFalse(file_put_contents($this->directory . '/plain.format', "<style></style>\n"));
        self::assertNotFalse(file_put_contents($this->directory . '/notes.txt', "# Description: Not a format\n"));
        self::assertTrue(mkdir($this->directory . '/folder.format', 0700));
        // As reports_get_format_files(): only files with a description, and only its first field.
        self::assertSame(['mine.format' => 'Mine (mine.format)'], $this->settings([], $this->directory)->formatFiles());
        self::assertSame([], $this->settings([], $this->directory . '/missing')->formatFiles());

        $shipped = $this->settings([], dirname(__DIR__, 2) . '/formats')->formatFiles();
        self::assertSame('Standard Formating (default.format)', $shipped['default.format'] ?? null);
        self::assertArrayNotHasKey('index.php', $shipped);
    }

    /** @param array<string, string> $values */
    private function settings(array $values, string $formats = '/nonexistent', bool $gd = false): DbalReportSettings
    {
        $this->database->executeStatement('DELETE FROM settings');
        foreach ($values as $name => $value) {
            $this->database->insert('settings', ['name' => $name, 'value' => $value]);
        }

        return new DbalReportSettings($this->database, $formats, $gd);
    }
}
