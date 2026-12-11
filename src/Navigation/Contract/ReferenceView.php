<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogScreen;

enum ReferenceView: string
{
    case DomainDirectory = 'domain-directory-settings';
    case DomainAccounts = 'domain-accounts';
    case UserHistory = 'user-login-history';
    case UserReports = 'user-owned-reports';
    case DataOutputs = 'data-template-output-fields';
    case GraphColors = 'graph-template-colors';
    case GraphSources = 'graph-template-source-definitions';
    case GraphBindings = 'graph-template-input-bindings';
    case GraphPrints = 'graph-template-print-formats';
    case AggregateColors = 'aggregate-template-color-items';

    public function title(): string
    {
        return match ($this) {
            self::DomainDirectory => 'Domain Directory Settings',
            self::DomainAccounts => 'Accounts in Authentication Domain',
            self::UserHistory => 'Account Login History',
            self::UserReports => 'Reports Owned by Account',
            self::DataOutputs => 'Data Template Output Fields',
            self::GraphColors => 'Graph Template Colors',
            self::GraphSources => 'Graph Template Source Definitions',
            self::GraphBindings => 'Graph Template Input Bindings',
            self::GraphPrints => 'Graph Template Print Formats',
            self::AggregateColors => 'Aggregate Template Color Items',
        };
    }

    public function maximumId(): int
    {
        return match ($this) {
            self::DomainDirectory => 4294967295,
            self::DomainAccounts => 4294967295,
            self::UserHistory => 16777215,
            self::UserReports => 16777215,
            self::DataOutputs => 16777215,
            self::GraphColors => 16777215,
            self::GraphSources => 16777215,
            self::GraphBindings => 16777215,
            self::GraphPrints => 16777215,
            self::AggregateColors => 4294967295,
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::DomainDirectory => [ListScreen::UserDomains],
            self::DomainAccounts => [ListScreen::UserDomains],
            self::UserHistory => [ListScreen::Users, ListScreen::LoginHistory],
            self::UserReports => [ListScreen::Users],
            self::DataOutputs => [ListScreen::DataTemplates],
            self::GraphColors => [ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::GraphSources => [ListScreen::GraphTemplates, ListScreen::DataTemplates],
            self::GraphBindings => [ListScreen::GraphTemplates],
            self::GraphPrints => [ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::AggregateColors => [ListScreen::AggregateTemplates, ListScreen::GraphTemplates],
        };
    }

    /** @return list<CatalogScreen> */
    public function requiredCatalogs(): array
    {
        return $this === self::UserReports ? [CatalogScreen::AdminReports] : [];
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function route(): string
    {
        return 'reference_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::DomainDirectory => ['domain_type' => 'Domain Type ID', 'server' => 'Directory Server', 'port' => 'Directory Port', 'ssl_port' => 'Directory SSL Port', 'protocol' => 'Protocol Version ID', 'encryption' => 'Encryption ID', 'referrals' => 'Referrals Flag', 'mode' => 'Directory Mode ID', 'group_require' => 'Require Group Flag', 'member_type' => 'Group Member Type ID', 'full_name_attribute' => 'Full Name Attribute', 'email_attribute' => 'Email Attribute'],
            self::DomainAccounts => ['full_name' => 'Full Name', 'realm' => 'Authentication Realm ID', 'enabled' => 'Enabled', 'locked' => 'Locked'],
            self::UserHistory => ['login_time' => 'Login Time (Stored)', 'result' => 'Recorded Result ID', 'ip' => 'IP Address'],
            self::UserReports => ['enabled' => 'Enabled', 'interval_id' => 'Interval ID', 'repeat_count' => 'Interval Count', 'mailtime' => 'Next Run (Unix Seconds)', 'lastsent' => 'Last Sent (Unix Seconds)'],
            self::DataOutputs => ['field' => 'Field', 'sequence' => 'Sequence', 'type_code' => 'Type Code', 'update_rra' => 'Update RRA Flag', 'allow_nulls' => 'Allow Nulls Flag', 'expression' => 'Validation Expression'],
            self::GraphColors => ['sequence' => 'Sequence', 'color_id' => 'Color ID', 'color_name' => 'Color Name', 'hex' => 'Hex Value', 'alpha' => 'Alpha (Stored)', 'resolved' => 'Color Found'],
            self::GraphSources => ['sequence' => 'Sequence', 'source_id' => 'Data Source ID', 'template_id' => 'Data Template ID', 'source_name' => 'Data Source Name', 'type_id' => 'Data Source Type ID', 'minimum' => 'Minimum (Stored)', 'maximum' => 'Maximum (Stored)', 'heartbeat' => 'Heartbeat Interval', 'resolved' => 'Source Found'],
            self::GraphBindings => ['input_id' => 'Graph Input ID', 'item_id' => 'Graph Item ID', 'field' => 'Field', 'sequence' => 'Sequence', 'resolved' => 'Template Item Found'],
            self::GraphPrints => ['sequence' => 'Sequence', 'preset_id' => 'Print Format ID', 'preset_name' => 'Print Format Name', 'format_text' => 'Print Format (Stored)', 'resolved' => 'Print Format Found'],
            self::AggregateColors => ['item_id' => 'Graph Item ID', 'color_template_id' => 'Color Template ID', 'color_template_name' => 'Color Template Name', 'palette_item_id' => 'Palette Item ID', 'sequence' => 'Sequence', 'color_id' => 'Color ID', 'color_name' => 'Color Name', 'hex' => 'Hex Value', 'item_found' => 'Template Item Found', 'template_found' => 'Color Template Found', 'palette_found' => 'Palette Item Found', 'color_found' => 'Color Found'],
        };
    }
}
