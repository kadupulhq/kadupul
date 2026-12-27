<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace SnmpAgentNotificationReceiverTest;

const SNMPAGENT_EVENT_SEVERITY_LOW      = 1;
const SNMPAGENT_EVENT_SEVERITY_MEDIUM   = 2;
const SNMPAGENT_EVENT_SEVERITY_HIGH     = 3;
const SNMPAGENT_EVENT_SEVERITY_CRITICAL = 4;
const POLLER_VERBOSITY_NONE             = 1;
const POLLER_VERBOSITY_MEDIUM           = 3;

function read_config_option($name) {
	return $name == 'path_snmptrap' ? '/usr/bin/snmptrap' : '';
}

function db_fetch_cell_prepared($sql, $params) {
	return '.1.3.6.1.4.1.500.1';
}

function db_fetch_assoc_prepared($sql, $params, $log = true, $db_conn = false) {
	return $GLOBALS['snmpagent_test_receivers'];
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log($message, $output, $environ, $level) {
	$GLOBALS['snmpagent_notification_logs'][] = array($message, $output, $environ, $level);

	return true;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/snmpagent.php');

if ($source === false) {
	throw new \RuntimeException('Unable to read lib/snmpagent.php for the notification receiver test.');
}

if (preg_match('/function snmpagent_notification\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract snmpagent_notification() for the notification receiver test.');
}

eval('namespace SnmpAgentNotificationReceiverTest;' . $matches[0]);

beforeEach(function () {
	$this->receiverKeys = ['config', 'snmpagent_notification_logs', 'snmpagent_test_receivers', 'snmpagent_event_severity'];
	$this->previousReceiverState = array_intersect_key($GLOBALS, array_flip($this->receiverKeys));
	$GLOBALS['snmpagent_test_receivers'] = array();
	$GLOBALS['config'] = array();
	$GLOBALS['snmpagent_notification_logs'] = array();
	$GLOBALS['snmpagent_event_severity']	= array(
		SNMPAGENT_EVENT_SEVERITY_LOW	  => 'low',
		SNMPAGENT_EVENT_SEVERITY_MEDIUM   => 'medium',
		SNMPAGENT_EVENT_SEVERITY_HIGH	 => 'high',
		SNMPAGENT_EVENT_SEVERITY_CRITICAL => 'critical'
	);
});

afterEach(function () {
	foreach ($this->receiverKeys as $key) {
		unset($GLOBALS[$key]);
		if (array_key_exists($key, $this->previousReceiverState)) {
			$GLOBALS[$key] = $this->previousReceiverState[$key];
		}
	}
});

test('missing receivers explain where to configure notifications', function () {
	$result = snmpagent_notification(
		'cactiNotifyDeviceFailedPoll',
		'CACTI-MIB',
		array(),
		SNMPAGENT_EVENT_SEVERITY_MEDIUM
	);

	expect($result)->toBeFalse()
		->and($GLOBALS['snmpagent_notification_logs'])->toHaveCount(1)
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toBe('INFO: No notification receivers configured for event: cactiNotifyDeviceFailedPoll (CACTI-MIB), severity: medium. Configure receivers in SNMP Notification Receivers.')
		->and($GLOBALS['snmpagent_notification_logs'][0][2])->toBe('SNMPAGENT')
		->and($GLOBALS['snmpagent_notification_logs'][0][3])->toBe(POLLER_VERBOSITY_MEDIUM);
});

test('medium-severity missing receiver notices remain suppressed after the first event', function () {
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_MEDIUM);
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_MEDIUM);

	expect($GLOBALS['snmpagent_notification_logs'])->toHaveCount(1)
		->and($GLOBALS['config']['snmpagent']['notifications']['ignore']['cactiNotifyDeviceFailedPoll'])->toBe(1);
});

test('high-severity missing receiver notices are not suppressed', function () {
	snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_HIGH);
	snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_HIGH);

	expect($GLOBALS['snmpagent_notification_logs'])->toHaveCount(2)
		->and($GLOBALS['config']['snmpagent']['notifications']['ignore']['cactiNotifyDeviceDown'] ?? null)->toBeNull();
});

test('a failed receiver query is logged and the next event can retry', function () {
	$GLOBALS['snmpagent_test_receivers'] = false;
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array());
	$GLOBALS['snmpagent_test_receivers'] = array();
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array());

	expect($GLOBALS['snmpagent_notification_logs'])->toHaveCount(2)
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toStartWith('ERROR:')
		->and($GLOBALS['snmpagent_notification_logs'][0][3])->toBe(POLLER_VERBOSITY_NONE)
		->and($GLOBALS['snmpagent_notification_logs'][1][0])->toStartWith('INFO:');
});
