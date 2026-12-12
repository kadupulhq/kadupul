#!/usr/bin/env php
<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

global $config;

if (!isset($called_by_script_server)) {
	include_once(dirname(__FILE__) . '/../include/cli_check.php');
	include_once(dirname(__FILE__) . '/../lib/snmp.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array('ss_net_snmp_disk_bytes', $_SERVER['argv']);
} else {
	include_once(dirname(__FILE__) . '/../lib/snmp.php');
}

function ss_net_snmp_disk_bytes($host_id_or_hostname = '') {
	global $environ, $poller_id, $config;

	if (empty($host_id_or_hostname) || $host_id_or_hostname === NULL) {
		return 'reads:0 writes:0';
	} elseif (!is_numeric($host_id_or_hostname)) {
		$host_id = db_fetch_cell_prepared('SELECT id
			FROM host
			WHERE hostname = ?',
			array($host_id_or_hostname));
	} else {
		$host_id = $host_id_or_hostname;
	}

	$store = \Kadupul\Platform\Infrastructure\Legacy\PrivateStateStore::fromEnvironment();

	if ($environ != 'realtime') {
		$tmpdir = $store->directory('kadupul-net-snmp-devio');
		$tmpfile = $host_id . '_bytes';
	} else {
		$tmpdir = $store->directory('kadupul-net-snmp-devio-rt');
		$tmpfile = $host_id . '_' . $poller_id . '_bytes_rt';
	}

	$found    = false;
	$previous = array();

	/* Without a private state directory every run reports no previous sample. */
	if ($tmpdir === null) {
		$store->reportRefusal(
			'ss_net_snmp_disk_bytes',
			static function ($message) {
				cacti_log($message, false, 'POLLER');
			},
			static function () {
				return (int) read_config_option('state_refusal_logged_ss_net_snmp_disk_bytes', true);
			},
			static function ($when) {
				set_config_option('state_refusal_logged_ss_net_snmp_disk_bytes', (string) $when);
			}
		);
	}

	$state = $tmpdir !== null ? $store->read("$tmpdir/$tmpfile") : null;

	if ($state !== null) {
		$previous = json_decode($state, true);
		$found = true;
	}

	$indexes = array();

	$host = db_fetch_row_prepared('SELECT *
		FROM host
		WHERE id = ?',
		array($host_id));

	if (!cacti_sizeof($host)) {
		return 'reads:0 writes:0';
	}

	$uptime  = cacti_snmp_get($host['hostname'],
		$host['snmp_community'],
		'.1.3.6.1.2.1.1.3.0',
		$host['snmp_version'],
		$host['snmp_username'],
		$host['snmp_password'],
		$host['snmp_auth_protocol'],
		$host['snmp_priv_passphrase'],
		$host['snmp_priv_protocol'],
		$host['snmp_context'],
		$host['snmp_port'],
		$host['snmp_timeout'],
		$host['ping_retries'],
		SNMP_POLLER,
		$host['snmp_engine_id']);

	$current['uptime'] = $uptime;

	$names  = cacti_snmp_walk($host['hostname'],
		$host['snmp_community'],
		'.1.3.6.1.4.1.2021.13.15.1.1.2',
		$host['snmp_version'],
		$host['snmp_username'],
		$host['snmp_password'],
		$host['snmp_auth_protocol'],
		$host['snmp_priv_passphrase'],
		$host['snmp_priv_protocol'],
		$host['snmp_context'],
		$host['snmp_port'],
		$host['snmp_timeout'],
		$host['ping_retries'],
		SNMP_POLLER,
		$host['snmp_engine_id']);

	foreach($names as $measure) {
		if (substr($measure['value'],0,2) == 'sd' || substr($measure['value'],0,4) == 'nvme' || substr($measure['value'],0,2) == 'vm') {
			if (is_numeric(substr(strrev($measure['value']),0,1))) {
				continue;
			}

			$parts = explode('.', $measure['oid']);
			$indexes[$parts[cacti_sizeof($parts)-1]] = $parts[cacti_sizeof($parts)-1];
		}
	}

	$bytesread = $byteswritten = 0;

	if (cacti_sizeof($indexes)) {
		$bytes = cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			'.1.3.6.1.4.1.2021.13.15.1.1.12',
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['ping_retries'],
			$host['max_oids'],
			SNMP_POLLER,
			$host['snmp_engine_id']);

		foreach($bytes as $measure) {
			$parts = explode('.', $measure['oid']);
			$index = $parts[cacti_sizeof($parts)-1];

			if (array_key_exists($index, $indexes)) {
				if (!isset($previous['uptime'])) {
					$bytesread = 'U';
				} elseif ($current['uptime'] < $previous['uptime']) {
					$bytesread = 'U';
				} elseif (!isset($previous["br$index"])) {
					$bytesread = 'U';
				} elseif ($previous["br$index"] > $measure['value']) {
					if ($bytesread != 'U') {
						$bytesread += intval($measure['value']) + 18446744073709551615 - intval($previous["br$index"]) - intval($previous["br$index"]);
					} else {
						$bytesread = intval($measure['value']) + 18446744073709551615 - intval($previous["br$index"]) - intval($previous["br$index"]);
					}
				} else {
					if ($bytesread != 'U') {
						$bytesread += $measure['value'] - $previous["br$index"];
					} else {
						$bytesread = $measure['value'] - $previous["br$index"];
					}
				}

				$current["br$index"] = $measure['value'];
			}
		}

		$bytes = cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			'.1.3.6.1.4.1.2021.13.15.1.1.13',
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['ping_retries'],
			$host['max_oids'],
			SNMP_POLLER,
			$host['snmp_engine_id']);

		foreach($bytes as $measure) {
			$parts = explode('.', $measure['oid']);
			$index = $parts[cacti_sizeof($parts)-1];

			if (array_key_exists($index, $indexes)) {
				if (!isset($previous['uptime'])) {
					$byteswritten = 'U';
				} elseif ($current['uptime'] < $previous['uptime']) {
					$byteswritten = 'U';
				} elseif (!isset($previous["bw$index"])) {
					$byteswritten = 'U';
				} elseif ($previous["bw$index"] > $measure['value']) {
					if ($byteswritten != 'U') {
						$byteswritten += intval($measure['value']) + 18446744073709551615 - intval($previous["bw$index"]) - intval($previous["bw$index"]);
					} else {
						$byteswritten = intval($measure['value']) + 18446744073709551615 - intval($previous["bw$index"]) - intval($previous["bw$index"]);
					}
				} else {
					if ($byteswritten != 'U') {
						$byteswritten += $measure['value'] - $previous["bw$index"];
					} else {
						$byteswritten = $measure['value'] - $previous["bw$index"];
					}
				}

				$current["bw$index"] = $measure['value'];
			}
		}

		$data = json_encode($current);
		if ($tmpdir !== null) {
			$store->write("$tmpdir/$tmpfile", $data);
		}
	}

	if ($found) {
		return "bytesread:$bytesread byteswritten:$byteswritten";
	} else {
		return 'bytesread:0 byteswritten:0';
	}
}

