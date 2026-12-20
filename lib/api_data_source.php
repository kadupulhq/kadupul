<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once __DIR__ . '/rrd_maintenance.php';

/* api_data_source_crc_update - update hash stored in settings table to inform
   remote pollers to update their caches
   @arg $poller_id - the id of the poller impacted by hash update
   @arg $variable  - the hash variable prefix for the replication setting. */
function api_data_source_cache_crc_update($poller_id, $variable = 'poller_replicate_data_source_cache_crc', $web_scope = null)
{
    $hash = hash('ripemd160', date('Y-m-d H:i:s') . rand() . $poller_id);

    $write = static fn() => db_execute_prepared(
        'REPLACE INTO settings
		SET value = ?, name = ?',
        array($hash, $variable . '_' . $poller_id)
    );
    if ($web_scope === null) {
        $write();
    } else {
        $web_scope->checked($write);
    }
}

/* api_data_source_deletable - tells you if a data source can be removed
   @arg $local_data_id - the id of the poller impacted by hash update */
function api_data_source_deletable($local_data_id)
{
    $graphs = db_fetch_cell_prepared(
        'SELECT COUNT(DISTINCT gti.local_graph_id)
		FROM data_local AS dl
		INNER JOIN data_template_rrd AS dtr
		ON dl.id=dtr.local_data_id
		LEFT JOIN graph_templates_item AS gti
		ON gti.task_item_id=dtr.id
		WHERE dl.id = ?
		AND gti.id IS NOT NULL',
        array($local_data_id)
    );

    if ($graphs > 0) {
        return false;
    } else {
        return true;
    }
}

function api_data_source_remove($local_data_id)
{
    if (empty($local_data_id)) {
        return;
    }

    api_plugin_hook_function('data_source_remove', array($local_data_id));

    $autoclean = read_config_option('rrd_autoclean');
    $acmethod  = read_config_option('rrd_autoclean_method');
    if ($autoclean == 'on' && !rrd_maintenance_cleanup_supported()) {
        cacti_log('WARNING: Windows automatic local RRD cleanup is unsupported; files and cleanup requests retained for manual cleanup.', false, 'MAINT');
    }


    if ($autoclean == 'on') {
        $dsinfo = db_fetch_row_prepared('SELECT local_data_id, data_source_path
			FROM data_template_data
			WHERE local_data_id = ?', array($local_data_id));

        if (cacti_sizeof($dsinfo)) {
            $filename = str_replace('<path_rra>/', '', $dsinfo['data_source_path']);
            db_execute_prepared(
                'INSERT INTO data_source_purge_action
				(local_data_id, name, action) VALUES (?, ?, ?)
				ON DUPLICATE KEY UPDATE action=VALUES(action)',
                array($local_data_id, $filename, $acmethod)
            );
        }
    }

    $data_template_data_id = db_fetch_cell_prepared('SELECT id
		FROM data_template_data
		WHERE local_data_id = ?', array($local_data_id));

    $poller_id = db_fetch_cell_prepared(
        'SELECT poller_id
		FROM host AS h
		INNER JOIN data_local AS dl
		ON h.id=dl.host_id
		WHERE dl.id = ?',
        array($local_data_id)
    );

    if (!empty($data_template_data_id)) {
        db_execute_prepared(
            'DELETE
			FROM data_input_data
			WHERE data_template_data_id = ?',
            array($data_template_data_id)
        );

        if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
            db_execute_prepared(
                'DELETE
				FROM data_input_data
				WHERE data_template_data_id = ?',
                array($data_template_data_id),
                true,
                $rcnn_id
            );
        }
    }

    /* base data */
    db_execute_prepared('DELETE FROM data_template_data
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_template_rrd
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM poller_item
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_local
		WHERE id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_debug
		WHERE datasource = ?', array($local_data_id));

    /* dsstats */
    db_execute_prepared('DELETE FROM data_source_stats_daily
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_hourly
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_hourly_cache
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_hourly_last
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_monthly
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_weekly
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM data_source_stats_yearly
		WHERE local_data_id = ?', array($local_data_id));

    /* boost */
    db_execute_prepared('DELETE FROM poller_output
		WHERE local_data_id = ?', array($local_data_id));

    db_execute_prepared('DELETE FROM poller_output_boost
		WHERE local_data_id = ?', array($local_data_id));

    if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
        /* base data */
        db_execute_prepared('DELETE FROM data_template_data
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

        db_execute_prepared('DELETE FROM data_template_rrd
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

        db_execute_prepared('DELETE FROM poller_item
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

        db_execute_prepared('DELETE FROM data_local
			WHERE id = ?', array($local_data_id), true, $rcnn_id);

        /* boost */
        db_execute_prepared('DELETE FROM poller_output
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

        db_execute_prepared('DELETE FROM poller_output_boost
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);
    }

    /* update the database to document the cache change */
    api_data_source_cache_crc_update($poller_id);
}

/**
 * Determine whether the current user can access a data source through its device.
 *
 * @param int $local_data_id Local data source ID
 * @return bool
 */
function api_data_source_is_allowed($local_data_id)
{
    $data_source = db_fetch_row_prepared(
        'SELECT host_id
		FROM data_local
		WHERE id = ?',
        array((int) $local_data_id)
    );

    if (!cacti_sizeof($data_source)) {
        return false;
    }

    return (int) $data_source['host_id'] === 0 || ((int) $data_source['host_id'] > 0 && is_device_allowed((int) $data_source['host_id']));
}

function api_data_source_remove_multi($local_data_ids, $propagate_remote = true, $verify_reviewed_scope = null, $web_scope = null)
{
    $execute = $web_scope === null ? static fn(...$arguments) => db_execute(...$arguments) : [$web_scope, 'execute'];
    $fetch = $web_scope === null ? static fn(...$arguments) => db_fetch_assoc(...$arguments) : [$web_scope, 'fetch'];
    $remote = $web_scope === null ? static fn(...$arguments) => poller_push_to_remote_db_connect(...$arguments) : [$web_scope, 'remote'];
    // Shortcut out if no data
    if (!cacti_sizeof($local_data_ids)) {
        return;
    }

    api_plugin_hook_function('data_source_remove', $local_data_ids);
    if ($verify_reviewed_scope !== null) {
        $verify_reviewed_scope();
    }

    $autoclean = read_config_option('rrd_autoclean');
    $acmethod  = read_config_option('rrd_autoclean_method');
    if ($autoclean == 'on' && !rrd_maintenance_cleanup_supported()) {
        cacti_log('WARNING: Windows automatic local RRD cleanup is unsupported; files and cleanup requests retained for manual cleanup.', false, 'MAINT');
    }


    $local_data_ids_chunks = array_chunk($local_data_ids, 1000);
    foreach ($local_data_ids_chunks as $ids_to_delete) {
        $poller_ids = $propagate_remote ? ($web_scope === null ? get_remote_poller_ids_from_data_sources($ids_to_delete) : $web_scope->pollers($ids_to_delete)) : array();

        if (is_array($ids_to_delete)) {
            cacti_log("Found as an array");
            $ids_to_delete = implode(', ', array_map('intval', $ids_to_delete));
        }

        $data_template_data_ids = $fetch('SELECT id
			FROM data_template_data
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        if (cacti_sizeof($data_template_data_ids)) {
            $dtd_ids_to_delete = array();

            foreach ($data_template_data_ids as $data_template_data_id) {
                $dtd_ids_to_delete[] = $data_template_data_id['id'];

                if (cacti_sizeof($dtd_ids_to_delete) >= 1000) {
                    $execute('DELETE FROM data_input_data
						WHERE data_template_data_id IN (' . implode(',', array_map('intval', $dtd_ids_to_delete)) . ')');

                    if (cacti_sizeof($poller_ids)) {
                        foreach ($poller_ids as $poller_id) {
                            if (($rcnn_id = $remote($poller_id, true)) !== false) {
                                $execute('DELETE FROM data_input_data
									WHERE data_template_data_id IN (' . implode(',', array_map('intval', $dtd_ids_to_delete)) . ')', true, $rcnn_id);
                            }
                        }
                    }

                    $dtd_ids_to_delete = array();
                }
            }

            if (cacti_sizeof($dtd_ids_to_delete)) {
                $execute('DELETE FROM data_input_data
					WHERE data_template_data_id IN (' . implode(',', array_map('intval', $dtd_ids_to_delete)) . ')');

                if (cacti_sizeof($poller_ids)) {
                    foreach ($poller_ids as $poller_id) {
                        if (($rcnn_id = $remote($poller_id, true)) !== false) {
                            $execute('DELETE FROM data_input_data
								WHERE data_template_data_id IN (' . implode(',', array_map('intval', $dtd_ids_to_delete)) . ')', true, $rcnn_id);
                        }
                    }
                }
            }

        }

        /* prepare auto-clean if enabled */
        if ($autoclean == 'on') {
            $execute("INSERT INTO data_source_purge_action (local_data_id, name, action)
				SELECT local_data_id, REPLACE(data_source_path, '<path_rra>/', ''), '" . $acmethod . "'
				FROM data_template_data
				WHERE local_data_id IN (" . $ids_to_delete . ')
				ON DUPLICATE KEY UPDATE action=VALUES(action)');
        }

        /* core data */
        $execute('DELETE FROM data_template_data
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        $execute('DELETE FROM data_template_rrd
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        $execute('DELETE FROM poller_item
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        $execute('DELETE FROM data_local
			WHERE id IN (' . $ids_to_delete . ')');

        $execute('DELETE FROM data_debug
			WHERE datasource IN (' . $ids_to_delete . ')');

        /* dsstats */
        $execute('DELETE FROM data_source_stats_daily
			WHERE local_data_id IN(' . $ids_to_delete . ')');

        $execute('DELETE FROM data_source_stats_hourly
			WHERE local_data_id IN(' . $ids_to_delete . ')');

        if ($web_scope !== null) {
            $web_scope->queueVolatileDelete('data_source_stats_hourly_cache', $ids_to_delete);
            $web_scope->queueVolatileDelete('data_source_stats_hourly_last', $ids_to_delete);
        } else {
            $execute('DELETE FROM data_source_stats_hourly_cache
			WHERE local_data_id IN(' . $ids_to_delete . ')');

            $execute('DELETE FROM data_source_stats_hourly_last
			WHERE local_data_id IN(' . $ids_to_delete . ')');
        }

        $execute('DELETE FROM data_source_stats_monthly
			WHERE local_data_id IN(' . $ids_to_delete . ')');

        $execute('DELETE FROM data_source_stats_weekly
			WHERE local_data_id IN(' . $ids_to_delete . ')');

        $execute('DELETE FROM data_source_stats_yearly
			WHERE local_data_id IN(' . $ids_to_delete . ')');

        /* boost */
        $execute('DELETE FROM poller_output
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        $execute('DELETE FROM poller_output_boost
			WHERE local_data_id IN (' . $ids_to_delete . ')');

        if (cacti_sizeof($poller_ids)) {
            foreach ($poller_ids as $poller_id) {
                if (($rcnn_id = $remote($poller_id, true)) !== false) {
                    /* core data */
                    $execute('DELETE FROM data_template_data
						WHERE local_data_id IN (' . $ids_to_delete . ')', true, $rcnn_id);

                    $execute('DELETE FROM data_template_rrd
						WHERE local_data_id IN (' . $ids_to_delete . ')', true, $rcnn_id);

                    $execute('DELETE FROM poller_item
						WHERE local_data_id IN (' . $ids_to_delete . ')', true, $rcnn_id);

                    $execute('DELETE FROM data_local
						WHERE id IN (' . $ids_to_delete . ')', true, $rcnn_id);

                    /* boost */
                    $execute('DELETE FROM poller_output
						WHERE local_data_id IN (' . $ids_to_delete . ')', true, $rcnn_id);

                    $execute('DELETE FROM poller_output_boost
						WHERE local_data_id IN (' . $ids_to_delete . ')', true, $rcnn_id);
                }

                api_data_source_cache_crc_update($poller_id, 'poller_replicate_data_source_cache_crc', $web_scope);
            }
        }
    }
}

function api_data_source_enable($local_data_id)
{
    db_execute_prepared(
        "UPDATE data_template_data
		SET active = 'on'
		WHERE local_data_id = ?",
        array($local_data_id)
    );

    $device_id = db_fetch_cell_prepared(
        'SELECT host_id
		FROM data_local
		WHERE id = ?',
        array($local_data_id)
    );

    if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
        db_execute_prepared(
            "UPDATE data_template_data
			SET active = 'on'
			WHERE local_data_id = ?",
            array($local_data_id),
            true,
            $rcnn_id
        );
    }

    update_poller_cache($local_data_id, true);
}

function api_data_source_disable($local_data_id)
{
    db_execute_prepared(
        'DELETE FROM poller_item
		WHERE local_data_id = ?',
        array($local_data_id)
    );

    db_execute_prepared(
        "UPDATE data_template_data
		SET active=''
		WHERE local_data_id = ?",
        array($local_data_id)
    );

    $device_id = db_fetch_cell_prepared(
        'SELECT host_id
		FROM data_local
		WHERE id = ?',
        array($local_data_id)
    );

    if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
        db_execute_prepared(
            'DELETE FROM poller_item
			WHERE local_data_id = ?',
            array($local_data_id),
            true,
            $rcnn_id
        );

        db_execute_prepared(
            "UPDATE data_template_data
			SET active=''
			WHERE local_data_id = ?",
            array($local_data_id),
            true,
            $rcnn_id
        );
    }
}

function api_data_source_disable_multi($local_data_ids, $propagate_remote = true)
{
    /* initialize variables */
    $ids_to_disable = '';
    $i = 0;

    /* Accumulate poller_ids across every chunk so the trailing CRC update
     * below covers every poller this batch ever touched, not only the
     * pollers seen in the last chunk. The `+` union preserves keys and
     * dedupes when array_rekey hands back poller_id => poller_id pairs. */
    $all_poller_ids = array();

    /* build the array */
    if (cacti_sizeof($local_data_ids)) {
        foreach ($local_data_ids as $local_data_id) {
            /* the ids are joined into SQL lists */
            $local_data_id = (int) $local_data_id;

            if ($i == 0) {
                $ids_to_disable .= $local_data_id;
            } else {
                $ids_to_disable .= ', ' . $local_data_id;
            }

            $i++;

            if (!($i % 1000)) {
                $poller_ids = $propagate_remote ? array_rekey(db_fetch_assoc('SELECT poller_id
					FROM poller_item
					WHERE local_data_id IN(' . $ids_to_disable . ')'), 'poller_id', 'poller_id') : array();

                $all_poller_ids = $all_poller_ids + $poller_ids;

                db_execute("DELETE FROM poller_item WHERE local_data_id IN ($ids_to_disable)");
                db_execute("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_to_disable)");

                if (cacti_sizeof($poller_ids)) {
                    foreach ($poller_ids as $poller_id) {
                        if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
                            db_execute("DELETE FROM poller_item WHERE local_data_id IN ($ids_to_disable)", true, $rcnn_id);
                            db_execute("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_to_disable)", true, $rcnn_id);
                        }
                    }
                }

                $i = 0;
                $ids_to_disable = '';
            }
        }

        if ($i > 0) {
            $poller_ids = $propagate_remote ? array_rekey(
                db_fetch_assoc('SELECT poller_id
					FROM poller_item
					WHERE local_data_id IN(' . $ids_to_disable . ')'),
                'poller_id',
                'poller_id'
            ) : array();

            $all_poller_ids = $all_poller_ids + $poller_ids;

            db_execute("DELETE FROM poller_item WHERE local_data_id IN ($ids_to_disable)");
            db_execute("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_to_disable)");

            if (cacti_sizeof($poller_ids)) {
                foreach ($poller_ids as $poller_id) {
                    if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
                        db_execute("DELETE FROM poller_item WHERE local_data_id IN ($ids_to_disable)", true, $rcnn_id);
                        db_execute("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_to_disable)", true, $rcnn_id);
                    }
                }
            }
        }
    }

    if (cacti_sizeof($all_poller_ids)) {
        foreach ($all_poller_ids as $poller_id) {
            api_data_source_cache_crc_update($poller_id);
        }
    }
}

function api_data_source_get_interface_speed($data_local)
{
    $ifHighSpeed = db_fetch_cell_prepared(
        'SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifHighSpeed"',
        array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
    );

    $ifSpeed = db_fetch_cell_prepared(
        'SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifSpeed"',
        array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
    );

    if (!empty($ifHighSpeed)) {
        $speed = $ifHighSpeed * 1000000;

        if (read_config_option('data_source_trace') == 'on') {
            cacti_log('Interface Speed Detected by ifHighSpeed: "' . $speed . '"', false, 'DSTRACE');
        }
    } elseif (!empty($ifSpeed)) {
        $speed = $ifSpeed;

        if (read_config_option('data_source_trace') == 'on') {
            cacti_log('Interface Speed Detected by ifSpeed: "' . $speed . '"', false, 'DSTRACE');
        }
    } else {
        $speed = read_config_option('default_interface_speed');

        if (empty($speed)) {
            $speed = '10000000000000';

            if (read_config_option('data_source_trace') == 'on') {
                cacti_log('Interface Speed Detected by Default: "' . $speed . '"', false, 'DSTRACE');
            }
        } else {
            $speed = $speed * 1000000;

            if (read_config_option('data_source_trace') == 'on') {
                cacti_log('Interface Speed Detected by Settings: "' . $speed . '"', false, 'DSTRACE');
            }
        }
    }

    return $speed;
}

function api_data_source_change_host($data_sources, $device_id)
{
    if (cacti_sizeof($data_sources)) {
        foreach ($data_sources as $data_source) {
            db_execute_prepared(
                'UPDATE data_local
				SET host_id = ?
				WHERE id = ?',
                array($device_id, $data_source)
            );

            if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
                db_execute_prepared(
                    'UPDATE data_local
					SET host_id = ?
					WHERE id = ?',
                    array($device_id, $data_source),
                    true,
                    $rcnn_id
                );
            }

            push_out_host($device_id, $data_source);

            update_data_source_title_cache($data_source);
        }
    }
}

function api_reapply_suggested_data_source_data($local_data_id)
{
    $data_template_data_id = db_fetch_cell_prepared(
        'SELECT id
		FROM data_template_data
		WHERE local_data_id = ?',
        array($local_data_id)
    );

    if (empty($data_template_data_id)) {
        return;
    }

    /* require query type data sources only (snmp_query_id > 0) */
    $data_local = db_fetch_row_prepared(
        'SELECT id, host_id,
		data_template_id, snmp_query_id, snmp_index
		FROM data_local
		WHERE snmp_query_id > 0
		AND id = ?',
        array($local_data_id)
    );

    /* if this is not a data query graph, simply return */
    if (!isset($data_local['host_id'])) {
        return;
    }

    $snmp_query_graph_id = db_fetch_cell_prepared(
        "SELECT did.value
		FROM data_input_data AS did
		INNER JOIN data_input_fields AS dif
		ON did.data_input_field_id = dif.id
		INNER JOIN data_template_data AS dtd
		ON dtd.id = did.data_template_data_id
		WHERE dif.type_code = 'output_type'
		AND dtd.local_data_id = ?",
        array($data_local['id'])
    );

    /* no snmp query graph id found */
    if ($snmp_query_graph_id == 0) {
        return;
    }

    $svs = db_fetch_assoc_prepared(
        "SELECT
		text, field_name
		FROM snmp_query_graph_rrd_sv
		WHERE snmp_query_graph_id = ?
		AND data_template_id = ?
		ORDER BY sequence",
        array($snmp_query_graph_id, $data_local['data_template_id'])
    );

    $matches = array();

    if (cacti_sizeof($svs)) {
        foreach ($svs as $sv) {
            $sv['text'] = trim($sv['text']);

            if (($sv['text'] == '|query_ifSpeed|' || $sv['text'] == '|query_ifHighSpeed|') && $sv['field_name'] == 'rrd_maximum') {
                $subs_string = api_data_source_get_interface_speed($data_local);
                $sv['text']  = $subs_string;
            } else {
                $subs_string = substitute_snmp_query_data(
                    $sv['text'],
                    $data_local['host_id'],
                    $data_local['snmp_query_id'],
                    $data_local['snmp_index'],
                    read_config_option('max_data_query_field_length')
                );
            }

            /* if there are no '|query' characters, all of the substitutions were successful */
            if (strpos($subs_string, '|query') === false) {
                if (in_array($sv['field_name'], $matches)) {
                    continue;
                }

                if (db_column_exists('data_template_data', $sv['field_name'])) {
                    $matches[] = $sv['field_name'];
                    db_execute_prepared(
                        'UPDATE data_template_data
						SET ' . $sv['field_name'] . ' = ?
						WHERE local_data_id = ?',
                        array($sv['text'], $local_data_id)
                    );
                } elseif (db_column_exists('data_template_rrd', $sv['field_name'])) {
                    $matches[] = $sv['field_name'];
                    db_execute_prepared(
                        'UPDATE data_template_rrd
						SET ' . $sv['field_name'] . ' = ?
						WHERE local_data_id = ?',
                        array($sv['text'], $local_data_id)
                    );
                } else {
                    cacti_log('ERROR: Suggested value column error.  Column ' . $sv['field_name'] . ' for Data Template ID ' . $data_local['data_template_id'] . ' is not a compatible field name for tables data_template_data and data_template_rrd.  Please correct this suggested value mapping', false);
                }
            }
        }
    }
}

function api_duplicate_data_source($_local_data_id, $_data_template_id, $data_source_title)
{
    global $struct_data_source, $struct_data_source_item;

    if (!empty($_local_data_id)) {
        $data_local = db_fetch_row_prepared(
            'SELECT *
			FROM data_local
			WHERE id = ?',
            array($_local_data_id)
        );

        if (!cacti_sizeof($data_local)) {
            return false;
        }

        $data_template_data = db_fetch_row_prepared(
            'SELECT *
			FROM data_template_data
			WHERE local_data_id = ?',
            array($_local_data_id)
        );

        $data_template_rrds = db_fetch_assoc_prepared(
            'SELECT *
			FROM data_template_rrd
			WHERE local_data_id = ?',
            array($_local_data_id)
        );

        $data_input_datas   = db_fetch_assoc_prepared(
            'SELECT *
			FROM data_input_data
			WHERE data_template_data_id = ?',
            array($data_template_data['id'])
        );

        /* create new entry: data_local */
        $save['id']               = 0;
        $save['data_template_id'] = $data_local['data_template_id'];
        $save['host_id']          = $data_local['host_id'];
        $save['snmp_query_id']    = $data_local['snmp_query_id'];
        $save['snmp_index']       = $data_local['snmp_index'];

        $local_data_id = sql_save($save, 'data_local');

        $data_template_data['name'] = str_replace('<ds_title>', $data_template_data['name'], $data_source_title);
    } elseif (!empty($_data_template_id)) {
        $data_template = db_fetch_row_prepared(
            'SELECT *
			FROM data_template
			WHERE id = ?',
            array($_data_template_id)
        );

        if (!cacti_sizeof($data_template)) {
            return false;
        }

        $data_template_data = db_fetch_row_prepared(
            'SELECT *
			FROM data_template_data
			WHERE data_template_id = ?
			AND local_data_id = 0',
            array($_data_template_id)
        );

        $data_template_rrds = db_fetch_assoc_prepared(
            'SELECT *
			FROM data_template_rrd
			WHERE data_template_id = ?
			AND local_data_id = 0',
            array($_data_template_id)
        );

        $data_input_datas = db_fetch_assoc_prepared(
            'SELECT *
			FROM data_input_data
			WHERE data_template_data_id = ?',
            array($data_template_data['id'])
        );

        /* create new entry: data_template */
        $save['id']   = 0;
        $save['hash'] = get_hash_data_template(0);
        $save['name'] = str_replace('<template_title>', $data_template['name'], $data_source_title);

        $data_template_id = sql_save($save, 'data_template');
    }

    unset($save);
    unset($struct_data_source['data_source_path']);

    /* create new entry: data_template_data */
    $save['id']                          = 0;
    $save['local_data_id']               = (isset($local_data_id) ? $local_data_id : 0);
    $save['local_data_template_data_id'] = (isset($data_template_data['local_data_template_data_id']) ? $data_template_data['local_data_template_data_id'] : 0);
    $save['data_template_id']            = (!empty($_local_data_id) ? $data_template_data['data_template_id'] : $data_template_id);
    $save['name_cache']                  = $data_template_data['name_cache'];

    foreach ($struct_data_source as $field => $array) {
        $save[$field] = $data_template_data[$field];

        if ($array['flags'] != 'ALWAYSTEMPLATE') {
            $save['t_' . $field] = $data_template_data['t_' . $field];
        }
    }

    $data_template_data_id = sql_save($save, 'data_template_data');

    /* create new entry(s): data_template_rrd */
    if (cacti_sizeof($data_template_rrds)) {
        foreach ($data_template_rrds as $data_template_rrd) {
            unset($save);

            $save['id']                         = 0;
            $save['local_data_id']              = (isset($local_data_id) ? $local_data_id : 0);
            $save['local_data_template_rrd_id'] = (isset($data_template_rrd['local_data_template_rrd_id']) ? $data_template_rrd['local_data_template_rrd_id'] : 0);
            $save['data_template_id']           = (!empty($_local_data_id) ? $data_template_rrd['data_template_id'] : $data_template_id);

            if ($save['local_data_id'] == 0) {
                $save['hash'] = get_hash_data_template($data_template_rrd['local_data_template_rrd_id'], 'data_template_item');
            } else {
                $save['hash'] = '';
            }

            foreach ($struct_data_source_item as $field => $array) {
                $save[$field] = $data_template_rrd[$field];

                if (isset($data_template_rrd['t_' . $field])) {
                    $save['t_' . $field] = $data_template_rrd['t_' . $field];
                }
            }

            $data_template_rrd_id = sql_save($save, 'data_template_rrd');
        }
    }

    /* create new entry(s): data_input_data */
    if (cacti_sizeof($data_input_datas)) {
        foreach ($data_input_datas as $data_input_data) {
            db_execute_prepared(
                'INSERT IGNORE INTO data_input_data
				(data_input_field_id, data_template_data_id, t_value, value)
				VALUES (?, ?, ?, ?)',
                array($data_input_data['data_input_field_id'], $data_template_data_id, $data_input_data['t_value'], $data_input_data['value'])
            );
        }
    }

    if (!empty($_local_data_id)) {
        update_data_source_title_cache($local_data_id);
    }

    if ($_local_data_id > 0) {
        return $local_data_id;
    } elseif ($_data_template_id > 0) {
        return $data_template_id;
    } else {
        return false;
    }
}

function api_data_input_duplicate($_data_input_id, $input_title)
{
    $orig_input = db_fetch_row_prepared(
        'SELECT *
		FROM data_input
		WHERE id = ?',
        array($_data_input_id)
    );

    if (cacti_sizeof($orig_input)) {
        unset($save);
        $save['id']           = 0;
        $save['hash']         = get_hash_data_input(0);
        $save['name']         = str_replace('<input_title>', $orig_input['name'], $input_title);
        $save['input_string'] = $orig_input['input_string'];
        $save['type_id']      = $orig_input['type_id'];

        $data_input_id = sql_save($save, 'data_input');

        if (!empty($data_input_id)) {
            $data_input_fields = db_fetch_assoc_prepared(
                'SELECT *
				FROM data_input_fields
				WHERE data_input_id = ?',
                array($_data_input_id)
            );

            if (cacti_sizeof($data_input_fields)) {
                foreach ($data_input_fields as $dif) {
                    unset($save);
                    $save['id']            = 0;
                    $save['hash']          = get_hash_data_input(0, 'data_input_field');
                    $save['data_input_id'] = $data_input_id;
                    $save['name']          = $dif['name'];
                    $save['data_name']     = $dif['data_name'];
                    $save['input_output']  = $dif['input_output'];
                    $save['update_rra']    = $dif['update_rra'];
                    $save['sequence']      = $dif['sequence'];
                    $save['type_code']     = $dif['type_code'];
                    $save['regexp_match']  = $dif['regexp_match'];
                    $save['allow_nulls']   = $dif['allow_nulls'];

                    $data_input_field_id = sql_save($save, 'data_input_fields');
                }
            }
        }

        return $data_input_id;
    }

    return false;
}

function api_data_input_remove($id)
{
    $data_input_fields = db_fetch_assoc_prepared(
        'SELECT id
		FROM data_input_fields
		WHERE data_input_id = ?',
        array($id)
    );

    if (is_array($data_input_fields)) {
        foreach ($data_input_fields as $data_input_field) {
            db_execute_prepared(
                'DELETE FROM data_input_data
				WHERE data_input_field_id = ?',
                array($data_input_field['id'])
            );
        }
    }

    db_execute_prepared(
        'DELETE FROM data_input
		WHERE id = ?',
        array($id)
    );

    db_execute_prepared(
        'DELETE FROM data_input_fields
		WHERE data_input_id = ?',
        array($id)
    );

    update_replication_crc(0, 'poller_replicate_data_input_fields_crc');
    update_replication_crc(0, 'poller_replicate_data_input_crc');
}

function api_data_input_more_inputs($id, $input_string)
{
    $input_string = str_replace('<path_cacti>', '', $input_string);
    $inputs = substr_count($input_string, '<');

    $existing = db_fetch_cell_prepared(
        'SELECT COUNT(*)
		FROM data_input_fields
		WHERE data_input_id = ?
		AND input_output = "in"',
        array($id)
    );

    if ($inputs > $existing) {
        return true;
    } else {
        return false;
    }
}

/**
 * Check whether a data source belongs to a device visible to the current user.
 *
 * @param int $local_data_id Data source identifier.
 *
 * @return bool
 */
function data_source_device_is_allowed($local_data_id)
{
    $host_id = db_fetch_cell_prepared('SELECT host_id FROM data_local WHERE id = ?', array($local_data_id));

    return $host_id !== false && $host_id !== null && ((int) $host_id === 0 || ((int) $host_id > 0 && is_device_allowed($host_id)));
}

/**
 * Check an explicitly selected device, including verifying that it exists.
 *
 * @param int $host_id Device identifier.
 *
 * @return bool
 */
function data_source_device_id_is_allowed($host_id)
{
    // Only None (0) is a persisted device-less destination. Any (-1) is a list filter.
    if ((int) $host_id === 0) {
        return true;
    }
    if ((int) $host_id < 0) {
        return false;
    }

    $found_host_id = db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', array($host_id));

    return !empty($host_id) && $found_host_id !== false && $found_host_id !== null && is_device_allowed($host_id);
}

/**
 * Check access to the data source referenced by a data-template form row.
 *
 * @return bool
 */
function data_source_data_form_is_allowed()
{
    $local_data_id = get_filter_request_var('local_data_id');
    $data_id       = get_filter_request_var('data_template_data_id');

    // A new data source posts no data row yet, and api_data_source_form_save() writes nothing for it.
    if (empty($data_id)) {
        return true;
    }

    $row = db_fetch_row_prepared('SELECT local_data_id FROM data_template_data WHERE id = ?', array($data_id));

    return !empty($local_data_id) && !empty($row) && (int) $row['local_data_id'] === (int) $local_data_id && data_source_device_is_allowed($local_data_id);
}

/**
 * Check that the data and item rows a data source save names belong to that
 * data source, so a save cannot rewrite another data source's rows.
 *
 * @return bool
 */
function data_source_save_rows_are_owned()
{
    $local_data_id = (int) get_filter_request_var('local_data_id');
    $data_id       = get_filter_request_var('data_template_data_id');

    if (!empty($data_id)) {
        $owner = db_fetch_cell_prepared('SELECT local_data_id FROM data_template_data WHERE id = ?', array($data_id));

        if ($local_data_id === 0 || $owner === false || $owner === null || (int) $owner !== $local_data_id) {
            return false;
        }
    }

    if (isset_request_var('save_component_data_source') && isempty_request_var('_data_template_id') && !isempty_request_var('current_rrd')) {
        $owner = db_fetch_cell_prepared('SELECT local_data_id FROM data_template_rrd WHERE id = ?', array(get_filter_request_var('current_rrd')));

        if ($local_data_id === 0 || $owner === false || $owner === null || (int) $owner !== $local_data_id) {
            return false;
        }
    }

    return true;
}

/**
 * Check access to the data source that owns an RRD item.
 *
 * @param int $rrd_id Data-source RRD item identifier.
 *
 * @return bool
 */
function data_source_rrd_item_is_allowed($rrd_id)
{
    $local_data_id = db_fetch_cell_prepared('SELECT local_data_id FROM data_template_rrd WHERE id = ?', array($rrd_id));

    return $local_data_id !== false && $local_data_id !== null && data_source_device_is_allowed($local_data_id);
}

/**
 * Check that an RRD path resolves inside the configured RRA directory.
 *
 * @param string $path Stored path, optionally using the <path_rra> prefix.
 *
 * @return bool
 */
function data_source_path_is_allowed($path)
{
    global $config;

    if ($path === '') {
        return true;
    }

    $base = realpath($config['rra_path']);
    if ($base === false || strpbrk($path, "\0\r\n") !== false || str_contains($path, '\\')) {
        return false;
    }

    if (str_starts_with($path, '<path_rra>/')) {
        $relative = substr($path, strlen('<path_rra>/'));
        if (str_contains($relative, '<path_rra>')) {
            return false;
        }
        $candidate = $base . '/' . $relative;
    } elseif (str_contains($path, '<path_rra>')) {
        return false;
    } elseif (!str_contains($path, '/')) {
        $candidate = $base . '/' . $path;
    } elseif (str_starts_with($path, $base . '/')) {
        $candidate = $path;
    } elseif (str_starts_with($path, rtrim($config['rra_path'], '/') . '/')) {
        $candidate = $base . '/' . substr($path, strlen(rtrim($config['rra_path'], '/')) + 1);
    } else {
        // An absolute path elsewhere is allowed only below a directory config.php
        // lists. rrd_additional_roots() accepts a drive-letter root, so accept a
        // drive-letter path here too, or the poller would honour a root the form refuses.
        return (str_starts_with($path, '/') || preg_match('~^[A-Za-z]:/~', $path) === 1) && !rrdtool_uses_proxy() && rrd_path_in_additional_root($path);
    }

    // The poller, graphing and maintenance paths apply the same rule.
    return rrd_path_is_contained($candidate, $base);
}

/**
 * Stop a data-source operation when its device is outside the user's scope.
 *
 * @return never
 */
function data_source_access_denied()
{
    cacti_log('User attempted to access an unauthorized data source', false, 'AUTH');
    header('Location: data_sources.php');
    exit;
}

function get_poller_interval($seconds, $data_source_profile_id)
{
    if ($seconds == 0 || $data_source_profile_id == 0) {
        return '<em>' . __('External') . '</em>';
    } elseif ($seconds < 60) {
        return '<em>' . __('%d Seconds', $seconds) . '</em>';
    } elseif ($seconds == 60) {
        return __('1 Minute');
    } else {
        return '<em>' . __('%d Minutes', ($seconds / 60)) . '</em>';
    }
}

function data_source_list_rfilter_where()
{
    if (get_request_var('rfilter') != '') {
        return "WHERE (dtd.name_cache " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR dtd.local_data_id " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR dt.name " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR dl.id = " . (int) get_request_var('rfilter') . ")";
    }

    return '';
}

function api_data_source_form_save()
{
    if (isset_request_var('save_component_data_source_new') || isset_request_var('save_component_data_source')) {
        $local_data_id = get_filter_request_var('local_data_id');
        $host_id       = get_filter_request_var('host_id');

        if (!empty($local_data_id) && !data_source_device_is_allowed($local_data_id)) {
            data_source_access_denied();
        }

        if (!data_source_device_id_is_allowed($host_id)) {
            data_source_access_denied();
        }

        if (isset_request_var('save_component_data_source') && !data_source_save_rows_are_owned()) {
            data_source_access_denied();
        }
    }

    if (isset_request_var('save_component_data') && !data_source_data_form_is_allowed()) {
        data_source_access_denied();
    }

    if ((isset_request_var('save_component_data_source_new')) && (!isempty_request_var('data_template_id'))) {
        $save['id']               = get_filter_request_var('local_data_id');
        $save['host_id']          = get_filter_request_var('host_id');
        $save['data_template_id'] = get_filter_request_var('data_template_id');

        $local_data_id = sql_save($save, 'data_local');

        change_data_template($local_data_id, get_request_var('data_template_id'));

        /* update the title cache */
        update_data_source_title_cache($local_data_id);

        /* update host data */
        if (!isempty_request_var('host_id')) {
            push_out_host(get_request_var('host_id'), $local_data_id);
        }

        if (empty($save['id'])) {
            set_config_option('time_last_change_data_source', time());
        }
    }

    if ((isset_request_var('save_component_data')) && (!is_error_message())) {
        get_filter_request_var('data_template_data_id');

        $input_fields = db_fetch_assoc_prepared(
            "SELECT dtd.data_input_id, dl.host_id, dif.id, dif.input_output,
			dif.data_name, dif.regexp_match, dif.allow_nulls, dif.type_code
			FROM data_template_data AS dtd
			LEFT JOIN data_input_fields AS dif
			ON dif.data_input_id = dtd.data_input_id
			LEFT JOIN data_local AS dl
			ON dtd.local_data_id = dl.id
			WHERE dtd.id = ?
			AND dif.input_output='in'",
            array(get_request_var('data_template_data_id'))
        );

        if (cacti_sizeof($input_fields)) {
            foreach ($input_fields as $input_field) {
                if (isset_request_var('value_' . $input_field['id'])) {
                    $form_value = get_nfilter_request_var('value_' . $input_field['id']);

                    $data_template_id = db_fetch_cell_prepared(
                        'SELECT local_data_template_data_id
						FROM data_template_data
						WHERE id = ?',
                        array(get_request_var('data_template_data_id'))
                    );

                    $is_templated = db_fetch_cell_prepared(
                        'SELECT t_value
						FROM data_input_data
						WHERE data_input_field_id = ?
						AND data_template_data_id = ?',
                        array($input_field['id'], $data_template_id)
                    );

                    if ($is_templated == '') {
                        $allow_nulls = true;
                    } elseif ($input_field['allow_nulls'] == 'on') {
                        $allow_nulls = true;
                    } else {
                        $allow_nulls = false;
                    }

                    $form_value = form_input_validate($form_value, 'value_' . $input_field['id'], $input_field['regexp_match'], $allow_nulls, 3);

                    if (!is_error_message()) {
                        db_execute_prepared(
                            "REPLACE INTO data_input_data
							(data_input_field_id, data_template_data_id, t_value, value)
							VALUES
							(?, ?, '', ?)",
                            array($input_field['id'], get_request_var('data_template_data_id'), $form_value)
                        );
                    }
                }
            }
        }
    }

    if ((isset_request_var('save_component_data_source')) && (!is_error_message())) {
        get_filter_request_var('current_rrd');
        get_filter_request_var('rrd_step');
        get_filter_request_var('data_input_id');
        get_filter_request_var('data_source_profile_id');
        get_filter_request_var('host_id');
        get_filter_request_var('_host_id');
        get_filter_request_var('_data_template_id');

        $save1['id']               = get_filter_request_var('local_data_id');
        $save1['data_template_id'] = get_filter_request_var('data_template_id');
        $save1['host_id']          = get_filter_request_var('host_id');

        $save2['id']                          = get_filter_request_var('data_template_data_id');
        $save2['local_data_template_data_id'] = get_filter_request_var('local_data_template_data_id');
        $save2['data_template_id']            = get_filter_request_var('data_template_id');
        $save2['data_input_id']               = form_input_validate(get_request_var('data_input_id'), 'data_input_id', '^[0-9]+$', true, 3);
        $save2['name']                        = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
        $save2['data_source_path']            = form_input_validate(get_nfilter_request_var('data_source_path'), 'data_source_path', '', true, 3);
        if (!is_error_message() && !data_source_path_is_allowed($save2['data_source_path'])) {
            $_SESSION['sess_error_fields']['data_source_path'] = 'data_source_path';
            raise_message(2);
        }
        $save2['active']                      = form_input_validate((isset_request_var('active') ? get_nfilter_request_var('active') : ''), 'active', '', true, 3);
        $save2['data_source_profile_id']      = form_input_validate(get_request_var('data_source_profile_id'), 'data_source_profile_id', '^[0-9]+$', false, 3);
        $save2['rrd_step']                    = form_input_validate(get_request_var('rrd_step'), 'rrd_step', '^[0-9]+$', false, 3);

        if (!is_error_message()) {
            $local_data_id = sql_save($save1, 'data_local');

            $save2['local_data_id'] = $local_data_id;
            $data_template_data_id = sql_save($save2, 'data_template_data');

            if ($data_template_data_id) {
                raise_message(1);

                if (empty($save['id'])) {
                    set_config_option('time_last_change_data_source', time());
                }
            } else {
                raise_message(2);
            }
        }

        if (!is_error_message()) {
            if (!isempty_request_var('local_data_id') || isempty_request_var('data_template_id')) {
                if (isempty_request_var('_data_template_id')) {
                    $rrds[0]['id'] = get_nfilter_request_var('current_rrd');
                } else {
                    $rrds = db_fetch_assoc_prepared(
                        'SELECT id
						FROM data_template_rrd
						WHERE local_data_id = ?',
                        array(get_filter_request_var('local_data_id'))
                    );
                }

                if (cacti_sizeof($rrds)) {
                    foreach ($rrds as $rrd) {
                        if (isempty_request_var('_data_template_id')) {
                            $name_modifier = '';
                        } else {
                            $name_modifier = '_' . $rrd['id'];
                        }

                        $save3['id'] = $rrd['id'];
                        $save3['local_data_id'] = $local_data_id;

                        $save3['local_data_template_rrd_id'] = db_fetch_cell_prepared(
                            'SELECT local_data_template_rrd_id
							FROM data_template_rrd
							WHERE id = ?',
                            array($rrd['id'])
                        );

                        $save3['data_template_id'] = get_filter_request_var('data_template_id');

                        $save3['rrd_maximum'] = form_input_validate(get_nfilter_request_var("rrd_maximum$name_modifier"), "rrd_maximum$name_modifier", data_source_limit_pattern(array('ifSpeed', 'ifHighSpeed')), false, 3);

                        $save3['rrd_minimum'] = form_input_validate(get_nfilter_request_var("rrd_minimum$name_modifier"), "rrd_minimum$name_modifier", data_source_limit_pattern(), false, 3);

                        $save3['rrd_heartbeat'] = form_input_validate(get_nfilter_request_var("rrd_heartbeat$name_modifier"), "rrd_heartbeat$name_modifier", '^[0-9]+$', false, 3);

                        $save3['data_source_type_id'] = form_input_validate(get_nfilter_request_var("data_source_type_id$name_modifier"), "data_source_type_id$name_modifier", '^[0-9]+$', false, 3);

                        $save3['data_source_name'] = form_input_validate(get_nfilter_request_var("data_source_name$name_modifier"), "data_source_name$name_modifier", '^[a-zA-Z0-9_-]{1,19}$', false, 3);

                        $save3['data_input_field_id'] = form_input_validate((isset_request_var("data_input_field_id$name_modifier") ? get_nfilter_request_var("data_input_field_id$name_modifier") : '0'), "data_input_field_id$name_modifier", '', true, 3);

                        if ($save3['rrd_minimum'] != 'U' && $save3['rrd_maximum'] != 'U') {
                            if ($save3['rrd_minimum'] >= $save3['rrd_maximum']) {
                                raise_message(43);

                                $_SESSION['sess_error_fields']['rrd_maximum'] = 'rrd_maximum';

                                header('Location: data_sources.php?header=false&action=ds_edit&id=' . (empty($local_data_id) ? get_filter_request_var('local_data_id') : $local_data_id) . '&host_id=' . get_request_var('host_id') . '&view_rrd=' . (isset_request_var('current_rrd') ? get_nfilter_request_var('current_rrd') : '0'));

                                exit;
                            }
                        }

                        $item_fields = array("rrd_maximum$name_modifier", "rrd_minimum$name_modifier", "rrd_heartbeat$name_modifier", "data_source_type_id$name_modifier", "data_source_name$name_modifier", "data_input_field_id$name_modifier");
                        if (array_intersect($item_fields, array_keys($_SESSION['sess_error_fields'] ?? array()))) {
                            continue;
                        }

                        $data_template_rrd_id = sql_save($save3, 'data_template_rrd');

                        if ($data_template_rrd_id) {
                            raise_message(1);
                        } else {
                            raise_message(2);
                        }
                    }
                }
            }
        }

        if (!is_error_message()) {
            if (get_request_var('data_template_id') != get_request_var('_data_template_id')) {
                change_data_template($local_data_id, get_request_var('data_template_id'));
            } elseif (!isempty_request_var('data_template_id')) {
                update_data_source_data_query_cache($local_data_id);
            }

            if (get_request_var('host_id') != get_request_var('_host_id')) {
                push_out_host(get_request_var('host_id'), $local_data_id);

                $_SESSION['sess_data_source_current_host_id'] = get_request_var('host_id');
            }

            if (isempty_request_var('data_source_path')) {
                generate_data_source_path($local_data_id);
            }

            update_data_source_title_cache($local_data_id);
        }
    }

    if ((!is_error_message()) && (!empty($local_data_id))) {
        update_poller_cache($local_data_id, true);
    }

    if (isset_request_var('save_component_data_source_new') && isempty_request_var('data_template_id')) {
        header('Location: data_sources.php?header=false&action=ds_edit&host_id=' . get_request_var('host_id') . '&new=1');
    } elseif ((is_error_message()) || (get_filter_request_var('data_template_id') != get_filter_request_var('_data_template_id')) || (get_filter_request_var('data_input_id') != get_filter_request_var('_data_input_id')) || (get_filter_request_var('host_id') != get_filter_request_var('_host_id'))) {
        header('Location: data_sources.php?header=false&action=ds_edit&id=' . (empty($local_data_id) ? get_filter_request_var('local_data_id') : $local_data_id) . '&host_id=' . get_request_var('host_id') . '&view_rrd=' . (isset_request_var('current_rrd') ? get_nfilter_request_var('current_rrd') : '0'));
    } else {
        header('Location: data_sources.php?header=false');
    }
}
