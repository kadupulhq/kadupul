<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function api_user_domain_form_save(): void
{
    $domain_id = 0;

    if (isset_request_var('save_component_domain_ldap')) {
        get_filter_request_var('domain_id');
        get_filter_request_var('type');
        get_filter_request_var('user_id');

        $save = [];
        $save['domain_id'] = get_nfilter_request_var('domain_id');
        $save['type'] = get_nfilter_request_var('type');
        $save['user_id'] = get_nfilter_request_var('user_id');
        $save['domain_name'] = form_input_validate(get_nfilter_request_var('domain_name'), 'domain_name', '', false, 3);
        $save['enabled'] = isset_request_var('enabled') ? form_input_validate(get_nfilter_request_var('enabled'), 'enabled', '', true, 3) : '';

        if (!is_error_message()) {
            $domain_id = sql_save($save, 'user_domains', 'domain_id');

            if ($domain_id) {
                db_execute_prepared('UPDATE user_auth SET enabled = "" WHERE id = ?', [$save['user_id']]);
                raise_message(1);
            } else {
                raise_message(2);
            }

            if (!is_error_message()) {
                get_filter_request_var('domain_id');
                get_filter_request_var('port');
                get_filter_request_var('port_ssl');
                get_filter_request_var('proto_version');
                get_filter_request_var('encryption');
                get_filter_request_var('referrals');
                get_filter_request_var('mode');
                get_filter_request_var('group_member_type');

                $ldap = [];
                $ldap['domain_id'] = $domain_id;
                $ldap['server'] = form_input_validate(get_nfilter_request_var('server'), 'server', '', false, 3);
                $ldap['port'] = get_nfilter_request_var('port');
                $ldap['port_ssl'] = get_nfilter_request_var('port_ssl');
                $ldap['proto_version'] = get_nfilter_request_var('proto_version');
                $ldap['encryption'] = get_nfilter_request_var('encryption');
                $ldap['referrals'] = get_nfilter_request_var('referrals');
                $ldap['mode'] = get_nfilter_request_var('mode');
                $ldap['group_member_type'] = get_nfilter_request_var('group_member_type');
                $ldap['dn'] = form_input_validate(get_nfilter_request_var('dn'), 'dn', '', true, 3);
                $ldap['group_require'] = isset_request_var('group_require') ? 'on' : '';
                $ldap['group_dn'] = form_input_validate(get_nfilter_request_var('group_dn'), 'group_dn', '', true, 3);
                $ldap['group_attrib'] = form_input_validate(get_nfilter_request_var('group_attrib'), 'group_attrib', '', true, 3);
                $ldap['search_base'] = form_input_validate(get_nfilter_request_var('search_base'), 'search_base', '', true, 3);
                $ldap['search_filter'] = form_input_validate(get_nfilter_request_var('search_filter'), 'search_filter', '', true, 3);
                $ldap['specific_dn'] = form_input_validate(get_nfilter_request_var('specific_dn'), 'specific_dn', '', true, 3);
                if (isset_request_var('specific_password_clear')) {
                    $ldap['specific_password'] = '';
                } elseif (get_nfilter_request_var('specific_password') != '' || !db_fetch_cell_prepared('SELECT COUNT(*) FROM user_domains_ldap WHERE domain_id = ?', [$domain_id])) {
                    $ldap['specific_password'] = form_input_validate(get_nfilter_request_var('specific_password'), 'specific_password', '', true, 3);
                }
                $ldap['cn_full_name'] = get_nfilter_request_var('cn_full_name');
                $ldap['cn_email'] = get_nfilter_request_var('cn_email');

                if (!is_error_message()) {
                    $insert_id = sql_save($ldap, 'user_domains_ldap', 'domain_id', false);
                    if ($insert_id) {
                        raise_message(1);
                    } else {
                        raise_message(2);
                    }
                }
            }
        }
    } elseif (isset_request_var('save_component_domain')) {
        get_filter_request_var('domain_id');
        get_filter_request_var('type');
        get_filter_request_var('user_id');

        $save = [];
        $save['domain_id'] = get_nfilter_request_var('domain_id');
        $save['domain_name'] = form_input_validate(get_nfilter_request_var('domain_name'), 'domain_name', '', false, 3);
        $save['type'] = get_nfilter_request_var('type');
        $save['user_id'] = get_nfilter_request_var('user_id');
        $save['enabled'] = isset_request_var('enabled') ? form_input_validate(get_nfilter_request_var('enabled'), 'enabled', '', true, 3) : '';

        if (!is_error_message()) {
            $domain_id = sql_save($save, 'user_domains', 'domain_id');
            if ($domain_id) {
                raise_message(1);
            } else {
                raise_message(2);
            }
        }
    }

    header('Location: user_domains.php?header=false&action=edit&domain_id=' . (empty($domain_id) ? get_filter_request_var('domain_id') : $domain_id));
}

function domain_remove(int|string $domain_id): void
{
    db_execute_prepared('DELETE FROM user_domains WHERE domain_id = ?', [(int) $domain_id]);
    db_execute_prepared('DELETE FROM user_domains_ldap WHERE domain_id = ?', [(int) $domain_id]);
}

function domain_disable(int|string $domain_id): void
{
    db_execute_prepared('UPDATE user_domains SET enabled = "" WHERE domain_id = ?', [(int) $domain_id]);
}

function domain_enable(int|string $domain_id): void
{
    db_execute_prepared('UPDATE user_domains SET enabled = "on" WHERE domain_id = ?', [(int) $domain_id]);
}

function domain_default(int|string $domain_id): void
{
    db_execute('UPDATE user_domains SET defdomain = 0');
    db_execute_prepared('UPDATE user_domains SET defdomain = 1 WHERE domain_id = ?', [(int) $domain_id]);
}
