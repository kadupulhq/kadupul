<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum QueueInspectionView: string
{
    case CollectorCache = 'collector-polling-cache';
    case CollectorSchedule = 'collector-polling-schedules';
    case CollectorPending = 'collector-pending-samples';
    case CollectorRejected = 'collector-rejected-samples';
    case CollectorBoost = 'collector-boost-backlog';
    case TemplateCache = 'data-template-polling-cache';
    case TemplateSchedule = 'data-template-polling-schedules';
    case TemplatePending = 'data-template-pending-samples';
    case TemplateRejected = 'data-template-rejected-samples';
    case TemplateBoost = 'data-template-boost-backlog';

    public function title(): string
    {
        return match ($this) {
            self::CollectorCache => 'Collector Polling Cache Records',
            self::CollectorSchedule => 'Collector Polling Schedule Summary',
            self::CollectorPending => 'Collector Pending Sample Summary',
            self::CollectorRejected => 'Collector Rejected Sample Summary',
            self::CollectorBoost => 'Collector Boost Backlog Summary',
            self::TemplateCache => 'Data Template Polling Cache Records',
            self::TemplateSchedule => 'Data Template Polling Schedule Summary',
            self::TemplatePending => 'Data Template Pending Sample Summary',
            self::TemplateRejected => 'Data Template Rejected Sample Summary',
            self::TemplateBoost => 'Data Template Boost Backlog Summary',
        };
    }

    public function collectorScope(): bool
    {
        return in_array($this, [self::CollectorCache, self::CollectorSchedule, self::CollectorPending, self::CollectorRejected, self::CollectorBoost], true);
    }

    public function parentScreen(): ListScreen
    {
        return $this->collectorScope() ? ListScreen::Collectors : ListScreen::DataTemplates;
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return $this->collectorScope() ? [ListScreen::Collectors, ListScreen::RrdCandidates]
            : [ListScreen::DataTemplates, ListScreen::Collectors, ListScreen::RrdCandidates];
    }

    public function maximumId(): int
    {
        return $this->collectorScope() ? 65535 : 16777215;
    }

    public function route(): string
    {
        return 'queue_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Display and sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::CollectorCache, self::TemplateCache => ['source_id' => 'Local Data ID', 'device_id' => 'Recorded Device ID', 'collector_id' => 'Recorded Collector ID', 'action_id' => 'Action ID', 'present' => 'Present Flag', 'step' => 'RRD Step', 'next_step' => 'Next Polling Step', 'updated' => 'Last Updated (Stored)'],
            self::CollectorSchedule, self::TemplateSchedule => ['step' => 'RRD Step', 'next_step' => 'Next Polling Step', 'record_count' => 'Cache Record Count', 'source_count' => 'Distinct Data Source Count'],
            self::CollectorPending, self::TemplatePending, self::CollectorBoost, self::TemplateBoost => ['device_id' => 'Current Device ID', 'collector_id' => 'Current Collector ID', 'record_count' => 'Sample Record Count', 'field_count' => 'Distinct RRD Field Count', 'first_sample' => 'First Sample (Stored)', 'last_sample' => 'Last Sample (Stored)'],
            self::CollectorRejected, self::TemplateRejected => ['device_id' => 'Current Device ID', 'collector_id' => 'Current Collector ID', 'record_count' => 'Sample Record Count', 'field_count' => 'Distinct RRD Field Count', 'first_sample' => 'First Sample (Stored)', 'last_sample' => 'Last Sample (Stored)', 'first_rejected' => 'First Rejected (Stored)', 'last_rejected' => 'Last Rejected (Stored)'],
        };
    }
}
