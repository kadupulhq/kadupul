<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Application\Command;

use Kadupul\Reporting\Application\Port\ReportSettings;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportChoices;
use Kadupul\Reporting\Domain\ReportMailtime;

/** The Details tab save of reports_form_save(). */
final readonly class SaveReport
{
    public function __construct(private ReportStore $store, private ReportSettings $settings) {}

    /**
     * @param array{name: string, enabled: bool, cformat: bool, format_file: string, font_size: int, alignment: int, graph_linked: bool, graph_columns: int, graph_width: int, graph_height: int, thumbnails: bool, mailtime: string, intrvl: int, count: int, subject: string, from_name: string, from_email: string, email: string, bcc: string, attachment_type: int, revision?: string} $data
     * @return array{id: int, moved: bool} moved when the send time was moved to tomorrow
     */
    public function __invoke(?int $id, int $ownerId, array $data, int $now): array
    {
        $mailtime = ReportMailtime::resolve($data['mailtime'], $now, $this->settings->pollerInterval());
        $fields = [
            'name' => $data['name'],
            'email' => $data['email'],
            'enabled' => $data['enabled'] ? 'on' : '',
            'cformat' => $data['cformat'] ? 'on' : '',
            'format_file' => basename($data['format_file']),
            'font_size' => $data['font_size'],
            'alignment' => $data['alignment'],
            'graph_linked' => $data['graph_linked'] ? 'on' : '',
            'graph_columns' => $data['graph_columns'],
            'graph_width' => $data['graph_width'],
            'graph_height' => $data['graph_height'],
            'thumbnails' => $data['thumbnails'] ? 'on' : '',
            'intrvl' => $data['intrvl'],
            'count' => $data['count'],
            'offset' => 0,
            'mailtime' => $mailtime->timestamp,
            // The report name was the default subject; reports.subject holds 64 characters.
            'subject' => $data['subject'] !== '' ? $data['subject'] : mb_substr($data['name'], 0, 64),
            'from_name' => $data['from_name'],
            'from_email' => $data['from_email'],
            'bcc' => $data['bcc'],
            'attachment_type' => in_array($data['attachment_type'], ReportChoices::KNOWN_ATTACHMENT_TYPES, true) ? $data['attachment_type'] : ReportChoices::ATTACH_INLINE_PNG,
            'lastsent' => 0,
        ];
        return ['id' => $this->store->save($id, $ownerId, $fields, $data['revision'] ?? ''), 'moved' => $mailtime->movedToTomorrow];
    }
}
