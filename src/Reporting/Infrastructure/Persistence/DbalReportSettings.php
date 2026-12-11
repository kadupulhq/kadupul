<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Kadupul\Reporting\Application\Port\ReportSettings;
use Kadupul\Reporting\Domain\ReportChoices;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(ReportSettings::class)]
final class DbalReportSettings implements ReportSettings
{
    /** @var array<string, string>|null */
    private ?array $settings = null;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private readonly Connection $database,
        #[Autowire('%kernel.project_dir%/formats')]
        private readonly string $formatDirectory,
        private readonly bool $gd = false,
    ) {}

    #[\Override]
    public function pollerInterval(): int
    {
        $interval = filter_var($this->setting('poller_interval'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($interval) ? $interval : 300;
    }

    #[\Override]
    public function defaults(): array
    {
        $type = filter_var($this->setting('reports_default_image_format'), FILTER_VALIDATE_INT);
        return [
            'from_name' => $this->setting('settings_from_name'),
            'from_email' => $this->setting('settings_from_email'),
            'attachment_type' => is_int($type) && in_array($type, ReportChoices::KNOWN_ATTACHMENT_TYPES, true) ? $type : ReportChoices::ATTACH_INLINE_PNG,
        ];
    }

    #[\Override]
    public function formatFiles(): array
    {
        $formats = [];
        $files = is_dir($this->formatDirectory) ? scandir($this->formatDirectory) : false;
        foreach ($files === false ? [] : $files as $file) {
            // reports_get_format_files() took any name containing ".format" and its "# Description:" line.
            if (!str_contains($file, '.format') || !is_file($this->formatDirectory . '/' . $file)) {
                continue;
            }
            $lines = file($this->formatDirectory . '/' . $file, FILE_IGNORE_NEW_LINES);
            foreach ($lines === false ? [] : $lines as $line) {
                $line = trim($line);
                if (str_starts_with($line, '#') && str_contains($line, 'Description:')) {
                    $formats[$file] = trim(explode(':', $line)[1]) . ' (' . $file . ')';
                }
            }
        }
        return $formats;
    }

    #[\Override]
    public function attachmentTypes(): array
    {
        return ReportChoices::attachmentTypes($this->gd || extension_loaded('gd'), $this->setting('reports_allow_ln') !== '');
    }

    private function setting(string $name): string
    {
        if ($this->settings === null) {
            $this->settings = [];
            $names = ['poller_interval', 'reports_default_image_format', 'settings_from_name', 'settings_from_email', 'reports_allow_ln'];
            foreach ($this->database->fetchAllNumeric('SELECT name, value FROM settings WHERE name IN (?)', [$names], [ArrayParameterType::STRING]) as [$key, $value]) {
                $this->settings[is_scalar($key) ? (string) $key : ''] = is_scalar($value) ? (string) $value : '';
            }
        }
        return $this->settings[$name] ?? '';
    }
}
