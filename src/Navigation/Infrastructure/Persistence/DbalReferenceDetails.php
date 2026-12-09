<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\ReferenceDetails;
use Kadupul\Navigation\Contract\ReferenceView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(ReferenceDetails::class)]
final readonly class DbalReferenceDetails implements ReferenceDetails
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(ReferenceView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid reference sort.');
        }
        [$table, $key, $label] = match ($view->parentScreen()) {
            ListScreen::UserDomains => ['user_domains', 'domain_id', 'domain_name'],
            ListScreen::Users => ['user_auth', 'id', 'username'],
            ListScreen::DataTemplates => ['data_template', 'id', 'name'],
            ListScreen::GraphTemplates => ['graph_templates', 'id', 'name'],
            ListScreen::AggregateTemplates => ['aggregate_graph_templates', 'id', 'name'],
            default => throw new \LogicException('Unsupported reference owner.'),
        };
        $name = $this->database->fetchOne("SELECT `$label` FROM `$table` WHERE `$key` = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $source = match ($view) {
            // LDAP bind identities/passwords and stored input values are excluded.
            ReferenceView::DomainDirectory => 'SELECT ldap.domain_id AS id, domain.domain_name AS name, domain.type AS domain_type,
                ldap.server, ldap.port, ldap.port_ssl AS ssl_port, ldap.proto_version AS protocol, ldap.encryption, ldap.referrals,
                ldap.mode, ldap.group_require, ldap.group_member_type AS member_type, ldap.cn_full_name AS full_name_attribute,
                ldap.cn_email AS email_attribute FROM user_domains_ldap ldap INNER JOIN user_domains domain ON domain.domain_id = ldap.domain_id WHERE ldap.domain_id = ?',
            ReferenceView::DomainAccounts => 'SELECT id, username AS name, full_name, realm, enabled, locked FROM user_auth WHERE realm = 1000 + ?',
            // The log has no realm column. Match the recorded ID and username;
            // do not infer a historical realm from the current account.
            ReferenceView::UserHistory => "SELECT CONCAT(HEX(log.username), ':', log.user_id, ':', log.time) AS id,
                log.username AS name, log.time AS login_time, log.result, log.ip FROM user_log log
                INNER JOIN user_auth account ON account.id = log.user_id AND account.username = log.username WHERE account.id = ?",
            ReferenceView::UserReports => 'SELECT id, name, enabled, intrvl AS interval_id, count AS repeat_count, mailtime, lastsent FROM reports WHERE user_id = ?',
            ReferenceView::DataOutputs => "SELECT field.id, field.name, field.data_name AS field, field.sequence, field.type_code,
                field.update_rra, field.allow_nulls, field.regexp_match AS expression FROM data_input_fields field
                WHERE field.input_output = 'out' AND EXISTS (SELECT 1 FROM data_template_data data
                WHERE data.data_template_id = ? AND data.local_data_id = 0 AND data.data_input_id = field.data_input_id)",
            ReferenceView::GraphColors => 'SELECT item.id, item.text_format AS name, item.sequence, item.color_id, color.name AS color_name,
                color.hex, item.alpha, (color.id IS NOT NULL) AS resolved FROM graph_templates_item item
                LEFT JOIN colors color ON color.id = item.color_id WHERE item.graph_template_id = ? AND item.local_graph_id = 0',
            ReferenceView::GraphSources => 'SELECT item.id, item.text_format AS name, item.sequence, item.task_item_id AS source_id,
                source.data_template_id AS template_id, source.data_source_name AS source_name, source.data_source_type_id AS type_id,
                source.rrd_minimum AS minimum, source.rrd_maximum AS maximum, source.rrd_heartbeat AS heartbeat, (source.id IS NOT NULL) AS resolved
                FROM graph_templates_item item LEFT JOIN data_template_rrd source ON source.id = item.task_item_id AND source.local_data_id = 0
                WHERE item.graph_template_id = ? AND item.local_graph_id = 0',
            ReferenceView::GraphBindings => "SELECT CONCAT(definition.id, ':', link.graph_template_item_id) AS id, definition.name,
                definition.id AS input_id, link.graph_template_item_id AS item_id, definition.column_name AS field,
                item.sequence, (item.id IS NOT NULL) AS resolved FROM graph_template_input definition
                INNER JOIN graph_template_input_defs link ON link.graph_template_input_id = definition.id
                LEFT JOIN graph_templates_item item ON item.id = link.graph_template_item_id
                    AND item.graph_template_id = definition.graph_template_id AND item.local_graph_id = 0
                WHERE definition.graph_template_id = ?",
            ReferenceView::GraphPrints => 'SELECT item.id, item.text_format AS name, item.sequence, item.gprint_id AS preset_id,
                preset.name AS preset_name, preset.gprint_text AS format_text, (preset.id IS NOT NULL) AS resolved
                FROM graph_templates_item item LEFT JOIN graph_templates_gprint preset ON preset.id = item.gprint_id
                WHERE item.graph_template_id = ? AND item.local_graph_id = 0',
            ReferenceView::AggregateColors => "SELECT CONCAT(link.graph_templates_item_id, ':', COALESCE(palette.color_template_item_id, 0)) AS id,
                item.text_format AS name, link.graph_templates_item_id AS item_id, link.color_template AS color_template_id,
                color_template.name AS color_template_name, palette.color_template_item_id AS palette_item_id, palette.sequence,
                palette.color_id, color.name AS color_name, color.hex, (item.id IS NOT NULL) AS item_found,
                (color_template.color_template_id IS NOT NULL) AS template_found, (palette.color_template_item_id IS NOT NULL) AS palette_found,
                (color.id IS NOT NULL) AS color_found FROM aggregate_graph_templates_item link
                INNER JOIN aggregate_graph_templates owner ON owner.id = link.aggregate_template_id
                LEFT JOIN graph_templates_item item ON item.id = link.graph_templates_item_id AND item.graph_template_id = owner.graph_template_id AND item.local_graph_id = 0
                LEFT JOIN color_templates color_template ON color_template.color_template_id = link.color_template
                LEFT JOIN color_template_items palette ON palette.color_template_id = color_template.color_template_id
                LEFT JOIN colors color ON color.id = palette.color_id WHERE link.aggregate_template_id = ?",
        };
        $search = $view === ReferenceView::UserHistory ? ['name', 'login_time', 'ip'] : ['name'];
        $where = implode(' OR ', array_map(static fn(string $field): string => "COALESCE(listing.`$field`, '') LIKE ?", $search));
        $parameters = [$parentId, ...array_fill(0, count($search), '%' . $filters->filter . '%')];
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE (' . $where . ') ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC LIMIT ' . ($filters->rows + 1)
            . ' OFFSET ' . (($filters->page - 1) * $filters->rows), $parameters);
        return CatalogPage::fromRows($records, $name);
    }
}
