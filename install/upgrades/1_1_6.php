<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function upgrade_to_1_1_6()
{
    db_install_execute(
        'ALTER TABLE `data_input`
		MODIFY COLUMN `input_string` varchar(512) default NULL'
    );

    db_install_add_key('data_input', 'key', 'name_type_id', array('name', 'type_id'));
    db_install_add_key('snmp_query_graph', 'key', 'graph_template_id_name', array('graph_template_id', 'name'));

    if (!db_index_exists('graph_templates', 'multiple_name')) {
        db_install_execute(
            "ALTER TABLE `graph_templates`
				ADD `multiple` CHAR(2) NOT NULL DEFAULT '' AFTER `name`,
				ADD KEY `multiple_name` (`multiple`, `name`(171))"
        );
    }

    db_install_execute(
        "UPDATE graph_templates
		SET multiple = 'on'
		WHERE hash = '010b90500e1fc6a05abfd542940584d0'"
    );

    db_install_execute(
        "ALTER TABLE poller_output
		MODIFY COLUMN output VARCHAR(512) NOT NULL default '',
		ENGINE=InnoDB ROW_FORMAT=Dynamic"
    );

    db_install_add_key('graph_templates_gprint', 'key', 'name', array('name'));

    db_install_add_key('data_source_profiles', 'key', 'name', array('name'));
    db_install_add_key('cdef', 'key', 'name', array('name'));
    db_install_add_key('vdef', 'key', 'name', array('name'));
    db_install_add_key('poller', 'key', 'name', array('name'));
    db_install_add_key('host_template', 'key', 'name', array('name'));
    db_install_add_key('data_template', 'key', 'name', array('name'));
    db_install_add_key('automation_tree_rules', 'key', 'name', array('name'));
    db_install_add_key('automation_graph_rules', 'key', 'name', array('name'));
    db_install_add_key('graph_templates', 'key', 'name', array('name'));
    db_install_add_key('graph_tree', 'key', 'name', array('name'));
    db_install_add_key('snmp_query_graph', 'key', 'snmp_query_id_name', array('snmp_query_id', 'name'));

    db_install_execute("REPLACE INTO settings (name, value) VALUES ('max_display_rows', '1000')");
}
