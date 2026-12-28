#!/usr/bin/env php
<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require(__DIR__ . '/../include/cli_check.php');
require_once($config['base_path'] . '/lib/import.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/utility.php');

/* switch to main database for cli's */
if ($config['poller_id'] > 1) {
    db_switch_remote_to_main();
}

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

global $preview_only;

if (cacti_sizeof($parms)) {
    $filename        = '';
    $with_profile    = false;
    $remove_orphans  = false;
    $replace_svalues = false;
    $preview_only    = 0;
    $profile_id      = '';

    foreach ($parms as $parameter) {
        if (strpos($parameter, '=')) {
            list($arg, $value) = explode('=', $parameter, 2);
        } else {
            $arg = $parameter;
            $value = '';
        }

        switch ($arg) {
            case '--filename':
                $filename = trim($value);

                break;
            case '--with-profile':
                $with_profile = true;

                break;
            case '--remove-orphans':
                $remove_orphans = true;

                break;
            case '--replace-svalues':
                $replace_svalues = true;

                break;
            case '--preview':
                $preview_only = 1;

                break;
            case '--profile-id':
                $profile_id = trim($value);

                break;
            case '--help':
            case '-H':
            case '-h':
                display_help();
                exit(0);
            case '--version':
            case '-V':
            case '-v':
                display_version();
                exit(0);
            default:
                print 'ERROR: Invalid Argument: ($arg)' . PHP_EOL . PHP_EOL;
                exit(1);
        }
    }

    if ($profile_id > 0) {
        if ($with_profile) {
            print "WARNING: '--with-profile' and '--profile-id=N' are exclusive. Ignoring '--with-profile'" . PHP_EOL;
        } else {
            $id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', array($profile_id));

            if (empty($id)) {
                print "WARNING: Data Source Profile ID $profile_id not found. Using System Default" . PHP_EOL;
                $id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
            }
        }
    } else {
        $id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
    }

    if (empty($id)) {
        print 'FATAL: No valid Data Source Profiles found on the system.  Exiting!' . PHP_EOL;
        exit(1);
    }

    if ($filename != '') {
        // CLI only (cli_check.php): the operator supplies this path and already has filesystem access.
        if (is_file($filename) && is_readable($filename)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
            $xml_data = file_get_contents($filename); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
            if ($xml_data === false) {
                fwrite(STDERR, "ERROR: Could not read template file '$filename'." . PHP_EOL);
                exit(1);
            }

            print 'Read ' . strlen($xml_data) . ' bytes of XML data' . PHP_EOL;

            $import_messages = array();
            $completed = array();
            $debug_data = import_xml_data($xml_data, false, $id, $remove_orphans, $replace_svalues, info_array: $completed);
            $failed = $debug_data === false || cacti_sizeof($import_messages) > 0;
            if (!$failed) {
                $failed = array_any($debug_data, static fn(array $items, string $type): bool => $type !== 'files'
                    && array_any($items, static fn(array $row): bool => ($row['result'] ?? null) === 'fail'));
            }

            if ($debug_data === false) {
                $debug_data = $completed;
            }

            import_display_results($debug_data, array(), false, $preview_only);
            if ($failed) {
                fwrite(STDERR, 'ERROR: Template import or preview failed. Check the XML file and cacti.log for details.' . PHP_EOL);
                foreach (array_unique($import_messages) as $message) {
                    if (isset($messages[$message]['message'])) {
                        fwrite(STDERR, strip_tags($messages[$message]['message']) . PHP_EOL);
                    }
                }
                exit(1);
            }
        } else {
            print "ERROR: file $filename is not readable, or does not exist" . PHP_EOL . PHP_EOL;
            exit(1);
        }
    } else {
        print 'ERROR: no filename specified' . PHP_EOL . PHP_EOL;
        display_help();
        exit(1);
    }
} else {
    print 'ERROR: no parameters given' . PHP_EOL . PHP_EOL;
    display_help();
    exit(1);
}

/*  display_version - displays version information */
function display_version()
{
    $version = get_cacti_cli_version();
    print "Kadupul Import Template Utility, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

function display_help()
{
    display_version();

    print PHP_EOL;
    print 'usage: import_template.php --filename=[filename] [--with-profile | --profile-id=N]' . PHP_EOL . PHP_EOL;
    print 'A utility to allow Kadupul Templates to be imported from the command line.' . PHP_EOL . PHP_EOL;
    print 'Required:' . PHP_EOL;
    print '    --filename        The name of the XML file to import' . PHP_EOL . PHP_EOL;
    print 'Optional:' . PHP_EOL;
    print '    --preview         Preview the Template Import, do not import' . PHP_EOL;
    print '    --with-profile    Use the default system Data Source Profile' . PHP_EOL;
    print '    --profile-id=N    Use the specific profile id when importing' . PHP_EOL;
    print '    --remove-orphans  If importing a new version of the template, old' . PHP_EOL;
    print '                      elements will be removed, if they do not exist' . PHP_EOL;
    print '                      in the new version of the template.';
    print '    --replace-svalues If replacing an old version of either a Device' . PHP_EOL;
    print '                      Template with Data Queries or a Data Query, when' . PHP_EOL;
    print '                      you select this option, all Data Query Suggested' . PHP_EOL;
    print '                      Value Patterns will be replaced with that of the' . PHP_EOL;
    print '                      Package Data Queries.' . PHP_EOL . PHP_EOL;
}
