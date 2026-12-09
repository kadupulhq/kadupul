<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/* reject HTTP before the argument parsing below, which assumes the CLI */
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
} else {
    declare(ticks=100);
}

$parent_pid = '';
if (function_exists('posix_getppid')) {
    $parent_pid = posix_getppid();
}

if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, 'sig_handler');
    pcntl_signal(SIGINT, 'sig_handler');
    pcntl_signal(SIGABRT, 'sig_handler');
    pcntl_signal(SIGQUIT, 'sig_handler');
    pcntl_signal(SIGSEGV, 'sig_handler');
}

error_reporting(0);

/* define STDOUT/STDIN file descriptors if not running under CLI */
if (php_sapi_name() != 'cli') {
    define('STDIN', fopen('php://stdin', 'r'));
    define('STDOUT', fopen('php://stdout', 'w'));
}

/* make sure data is flushed immediately */
ob_implicit_flush();
ini_set('output_buffering', 'Off');

global $environ, $poller_id, $connection;

/* some debugging */
$pid         = getmypid();
$ctr         = 0;
$poller_id   = 1;
$environ     = 'cmd';
$conn_mode   = 'online';
$legacy      = true;
$options     = array();
$help        = false;
$version     = false;

$called_by_script_server = false;

$shortopts = 'VvHh';

$longopts = array(
    'environ::',
    'poller::',
    'mode::',
    'version',
    'help'
);

// Track declarations because getopt omits explicitly empty optional values.
$environment_arguments = array();
foreach (array_slice($_SERVER['argv'], 1) as $argument) {
    if ($argument === '--' || !str_starts_with($argument, '-')) {
        break;
    }
    if ($argument === '--environ' || str_starts_with($argument, '--environ=')) {
        $environment_arguments[] = $argument;
    }
}
$options = getopt($shortopts, $longopts);

if (sizeof($options)) {
    foreach ($options as $arg => $value) {
        $allow_multi = false;

        switch ($arg) {
            case 'environ':
                if (count($environment_arguments) === 1 && is_string($value) && in_array($value, array('cmd', 'spine', 'realtime', 'other'), true)) {
                    $environ = $value;
                }

                break;
            case 'v':
            case 'V':
                $version = true;

                break;
            case 'h':
            case 'H':
                $help = true;

                break;
            case 'poller':
                $poller_id = $value;

                break;
            case 'mode':
                $conn_mode = $value;

                break;
            case 'help':
                $help = true;

                break;
            case 'version':
                $version = true;

                break;
        }
    }
} elseif ($_SERVER['argc'] >= 2 && !$environment_arguments) {
    if (in_array('spine', $_SERVER['argv'])) {
        $environ = 'spine';
    } elseif (in_array('realtime', $_SERVER['argv'])) {
        $environ = 'realtime';
    } elseif (in_array('cmd', $_SERVER['argv']) || in_array('cmd.php', $_SERVER['argv'])) {
        $environ = 'cmd';
    } else {
        $environ = 'other';
    }

    if ($_SERVER['argc'] == 3) {
        $poller_id = $_SERVER['argv'][2];
    } else {
        $poller_id = 1;
    }
}

require(__DIR__ . '/include/cli_check.php');

if ($help) {
    display_help();
    exit(0);
} elseif ($version) {
    display_version();
    exit(0);
}

/* record the script start time */
$start = microtime(true);

if ($config['cacti_server_os'] == 'win32') {
    cacti_log('DEBUG: GETCWD: ' . strtolower(strtr(getcwd(), "\\", '/')), false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
    cacti_log('DEBUG: DIRNAM: ' . strtolower(strtr(dirname(__FILE__), "\\", '/')), false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
} else {
    cacti_log('DEBUG: GETCWD: ' . strtr(getcwd(), "\\", '/'), false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
    cacti_log('DEBUG: DIRNAM: ' . strtr(dirname(__FILE__), "\\", '/'), false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
}

cacti_log('DEBUG: SERVER: ' . $environ . ' PARENT: ' . $parent_pid, false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
cacti_log('DEBUG: FILENM: ' . __FILE__, false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);

/* if multiple polling intervals are defined, compensate for them */
$polling_interval = read_config_option('poller_interval');

if (!empty($polling_interval)) {
    define('MAX_POLLER_RUNTIME', $polling_interval);
} else {
    define('MAX_POLLER_RUNTIME', 300);
}

/* Let PHP only run 1 second longer than the max runtime */
ini_set('max_execution_time', MAX_POLLER_RUNTIME + 1);

/* send status back to the server */
cacti_log('PHP Script Server has Started - Parent is ' . $environ, false, 'PHPSVR', POLLER_VERBOSITY_HIGH);

fputs(STDOUT, 'PHP Script Server has Started - Parent is ' . $environ . "\n");
fflush(STDOUT);

/* process waits for input and then calls functions as required */
while (1) {
    $result = '';

    $input_string    = fgets(STDIN, 1024);
    $function        = '';
    $parameters      = '';
    $parameter_array = array();

    $isParentRunning = true;
    if (empty($input_string)) {
        if (!empty($parent_pid)) {
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                $out = [];
                exec("TASKLIST /FO LIST /FI \"PID eq $parent_pid\"", $out);

                $isParentRunning = (cacti_count($out) > 1);
            } elseif (function_exists('posix_kill')) {
                $isParentRunning = posix_kill(intval($parent_pid), 0);
            }
        }

        if ($isParentRunning) {
            if (!empty($parent_pid)) {
                cacti_log('WARNING: Input Expected, parent process ' . $parent_pid . ' should have sent non-blank line', false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
            } else {
                cacti_log('WARNING: Input Expected, unable to check parent process', false, 'PHPSVR', POLLER_VERBOSITY_MEDIUM);
            }
        } else {
            cacti_log('WARNING: Parent (' . $parent_pid . ') of Script Server (' . getmypid() . ') has been lost, forcing exit', false, 'PHPSVR', POLLER_VERBOSITY_HIGH);
            $input_string = 'quit';
        }
    }

    if (!empty($input_string)) {
        $input_string = trim($input_string);

        if (substr($input_string, 0, 4) == 'quit') {
            if (!$called_by_script_server) {
                fputs(STDOUT, 'PHP Script Server Shutdown request received, exiting' . PHP_EOL);
                fflush(STDOUT);
                cacti_log('DEBUG: PHP Script Server Shutdown request received, exiting', false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);
            }
            db_close();
            exit(0);
        }

        if ($input_string != '') {
            /* pull off the parameters */
            $i = 0;
            while (true) {
                $pos = strpos($input_string, ' ');

                if ($pos > 0) {
                    switch ($i) {
                        case 0:
                            /* cut off include file as first part of input string and keep rest for further parsing */
                            $include_file = trim(substr($input_string, 0, $pos));
                            $input_string = trim(strchr($input_string, ' ')) . ' ';
                            break;
                        case 1:
                            /* cut off function as second part of input string and keep rest for further parsing */
                            $function = trim(substr($input_string, 0, $pos), "' ");
                            $input_string = trim(strchr($input_string, ' ')) . ' ';
                            break;
                        case 2:
                            /* take the rest as parameter(s) to the function stripped off previously */
                            $parameters = trim($input_string);
                            break 2;
                    }
                } else {
                    break;
                }

                $i++;
            }

            if (!parseArgs($parameters, $parameter_array)) {
                cacti_log("WARNING: Script Server count not parse '$parameters' for $function", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            cacti_log("DEBUG: PID[$pid] CTR[$ctr] INC: '" . basename($include_file) .
                "' FUNC: '$function' PARMS: '" . implode('\', \'', $parameter_array) .
                "'", false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);

            /* Validate the include path unconditionally. Built-ins like system,
             * passthru, exec satisfy function_exists() without ever loading a
             * script file, so the path guard cannot be gated on the function
             * being undefined. include_once() is idempotent, so re-running it
             * on cached entries is a no-op. */
            $real_include = realpath($include_file);
            // Roots are deployment configuration and remain fixed during this
            // server process. Imported plugin scripts use plugins/<name>/scripts.
            if (!isset($script_roots)) {
                $roots = [$config['base_path'] . DIRECTORY_SEPARATOR . 'scripts'];
                if (isset($config['scripts_path']) && is_string($config['scripts_path'])) {
                    $roots[] = $config['scripts_path'];
                }
                foreach (glob($config['base_path'] . '/plugins/*/scripts', GLOB_ONLYDIR) ?: [] as $root) {
                    $roots[] = $root;
                }
                $script_roots = [];
                foreach ($roots as $root) {
                    $resolved_root = realpath($root);
                    if ($resolved_root !== false && is_dir($resolved_root)) {
                        $script_roots[] = rtrim(str_replace('\\', '/', $resolved_root), '/');
                    }
                }
            }

            if ($real_include !== false) {
                $real_include = str_replace('\\', '/', $real_include);
            }

            /* On Windows, realpath() may return mixed-case drive letters; use
             * case-insensitive comparison to avoid false rejections. */
            $path_cmp = (DIRECTORY_SEPARATOR === '\\') ? 'stripos' : 'strpos';
            $path_ok = false;
            foreach ($script_roots as $script_root) {
                if ($real_include !== false && $path_cmp($real_include, $script_root . '/') === 0) {
                    $path_ok = true;
                    break;
                }
            }

            if (!$path_ok) {
                if ($real_include !== false) {
                    cacti_log("WARNING: Script file '$include_file' resolves outside scripts directory. Rejected.", false, 'PHPSVR');
                } else {
                    cacti_log("WARNING: Script file '$include_file' could not be resolved. Rejected.", false, 'PHPSVR');
                }
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            $include_file = $real_include;

            if (!is_file($include_file)) {
                cacti_log('WARNING: PHP Script File to be included, does not exist', false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            if (strcasecmp(pathinfo($include_file, PATHINFO_EXTENSION), 'php') !== 0) {
                cacti_log('WARNING: Script Server requires a PHP script file. Rejected.', false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            /* quirk in php on Windows, believe it or not....path must be lower case */
            if ($config['cacti_server_os'] == 'win32') {
                $include_file = strtolower($include_file);
            }

            /* set this variable so the calling script can determine if it was
             * called by the script server or stand-alone */
            $called_by_script_server = true;

            /* turn on output buffering to avoid problems with nasty scripts */
            ob_start();
            include_once($include_file);
            ob_end_clean();

            error_reporting(0);

            if (!function_exists($function)) {
                cacti_log("WARNING: Function does not exist  INC: '" . basename($include_file) . "' FUNC: '" . $function . "' PARMS: '" . $parameters . "'", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            /* Refuse to call PHP internals (system, passthru, exec, ...) and
             * functions that were not declared by this script file. */
            try {
                $ref = new ReflectionFunction($function);
            } catch (ReflectionException $e) {
                cacti_log("WARNING: Function '$function' not introspectable. Rejected.", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            if ($ref->isInternal()) {
                cacti_log("WARNING: Refusing to dispatch PHP internal function '$function' from script server.", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            $fn_file = $ref->getFileName();

            if ($fn_file === false) {
                cacti_log("WARNING: Function '$function' has no source file. Rejected.", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            $fn_real = realpath($fn_file);

            if ($fn_real !== false) {
                $fn_real = str_replace('\\', '/', $fn_real);
            }

            $include_cmp = str_replace('\\', '/', $include_file);
            $path_matches = ($fn_real !== false) && ((DIRECTORY_SEPARATOR === '\\')
                ? strcasecmp($fn_real, $include_cmp) === 0
                : $fn_real === $include_cmp);

            if (!$path_matches) {
                cacti_log("WARNING: Function '$function' was not defined by script file '$include_file'. Rejected.", false, 'PHPSVR');
                fputs(STDOUT, "U\n");
                fflush(STDOUT);
                continue;
            }

            if ($parameters == '') {
                $result = call_user_func($function);
            } else {
                $result = call_user_func_array($function, $parameter_array);
            }

            fputs(STDOUT, trim($result) . "\n");
            fflush(STDOUT);

            cacti_log("DEBUG: PID[$pid] CTR[$ctr] RESPONSE:'$result'", false, 'PHPSVR', POLLER_VERBOSITY_DEBUG);

            $ctr++;
        }
    }

    /* end the process if the runtime exceeds MAX_POLLER_RUNTIME */
    if (($start + MAX_POLLER_RUNTIME) < time()) {
        cacti_log('Maximum runtime of ' . MAX_POLLER_RUNTIME . ' seconds exceeded for the Script Server. Exiting.', true, 'PHPSVR');
        exit(-1);
    }
}

function parseArgs($string, &$str_list, $debug = false)
{
    $delimiters = array("'",'"');
    $delimited  = false;
    $str_list   = array();

    if ($debug) {
        echo "String: '" . $string . "'\n";
    }

    foreach ($delimiters as $delimiter) {
        if (strpos($string, $delimiter) !== false) {
            $delimited = true;
            break;
        }
    }

    /* process the simple case */
    if (!$delimited) {
        $str_list = explode(' ', $string);

        if ($debug) {
            echo "Output: '" . implode(",", $str_list) . "'\n";
        }

        return true;
    }

    /* Break str down into an array of characters and process */
    $char_array = str_split($string);
    $escaping = false;
    $indelim  = false;
    $parse_ok = true;
    $curstr   = '';
    foreach ($char_array as $char) {
        switch ($char) {
            case '\'':
            case '"':
                if (!$indelim) {
                    if (!$escaping) {
                        $indelim = true;
                    } else {
                        $curstr .= $char;
                        $escaping = false;
                    }
                } elseif (!$escaping) {
                    $str_list[] = $curstr;
                    $curstr     = '';
                    $indelim    = false;
                } elseif ($escaping) {
                    $curstr  .= $char;
                    $escaping = false;
                }

                break;
            case '\\':
                if ($indelim) {
                    $curstr  .= $char;
                } elseif ($escaping) {
                    $curstr  .= $char;
                    $escaping = false;
                } else {
                    $escaping = true;
                }

                break;
            case ' ':
                if ($escaping) {
                    $parse_ok = false;
                    $msg = 'Parse error attempting to parse string';
                } elseif ($indelim) {
                    $curstr .= $char;
                } elseif ($curstr != '') {
                    $str_list[] = $curstr;
                    $curstr = '';
                }

                break;
            case '`':
                $parse_ok = false;
                $msg   = 'Backtic (`) characters not allowed';

                break;
            default:
                if ($escaping) {
                    $parse_ok = false;
                    $msg   = 'Parse error attempting to parse string';
                } else {
                    $curstr .= $char;
                }
                break;
        }

        if (!$parse_ok) {
            break;
        }
    }

    /* Add the last str to the string array */
    if ($indelim || $escaping) {
        $parse_ok = false;
        $msg = 'Parse error attempting to parse string';
    }

    if (!$parse_ok) {
        echo 'ERROR: ' . $msg . " '" . $string . "'\n";
    } elseif ($curstr != '') {
        $str_list[] = $curstr;
    }

    if ($debug) {
        echo "Output: '" . implode(",", $str_list) . "'\n";
    }

    return $parse_ok;
}

/**
 * sig_handler - properly handle signals and shutdown
 */
function sig_handler($signo)
{
    global $include_file, $function, $parameters;

    switch ($signo) {
        case SIGTERM:
        case SIGINT:
        case SIGABRT:
        case SIGQUIT:
        case SIGSEGV:
            cacti_log("WARNING: Script Server terminated with signal '$signo' in file:'" . basename($include_file) . "', function:'$function', params:'$parameters'", false, 'PHPSVR', POLLER_VERBOSITY_MEDIUM);
            db_close();

            exit;
            break;
        default:
            cacti_log("WARNING: Script Server received signal '$signo' in file:'$include_file', function:'$function', params:'$parameters'", false, 'PHPSVR', POLLER_VERBOSITY_HIGH);

            break;
    }
}

/**
 * display_version - displays version information
 *
 * @return (void)
 */
function display_version()
{
    $version = get_cacti_version();
    print "Kadupul Script Server, Version $version " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays help information
 *
 * @return (void)
 */
function display_help()
{
    display_version();

    print PHP_EOL;
    print 'usage: script_server.php [environ poller_id] | [ --environ=S --poller=N --mode [--force-level=N] ]' . PHP_EOL . PHP_EOL;
    print 'Kadupul\'s Script Server.  The Script Server provides a memory resident server for executing php' . PHP_EOL;
    print 'scripts saving reducing the time to process the scripts through pre-compiling them for all consumers.' . PHP_EOL;
    print 'The Script Server can be called using two methods.  The first method is the legacy method.  When using' . PHP_EOL;
    print 'the legacy method, the first argument will be the environment, and the second will be the poller id.' . PHP_EOL . PHP_EOL;

    print 'The modern calling method has multiple options processed by getopt.  Those options include:' . PHP_EOL . PHP_EOL;

    print '  --environ=S      The default being \'cmd\', and options being \'spine\', \'cmd\', \'realtime\', and \'other\'' . PHP_EOL;
    print '  --poller=N       The poller id for the Data Collector in use' . PHP_EOL;
    print '  --force-level=N  Force the logging at the level specified.' . PHP_EOL;
    print '  --mode=S         Force a Database mode \'online\' or \'offline\'.  This is only relevant for' . PHP_EOL;
    print '                   Remote Data Collectors.' . PHP_EOL . PHP_EOL;

    print 'If no options are passed to the Script Server, it assumes that the environ is \'cmd\' and the poller id' . PHP_EOL;
    print 'is 1 or the Main Data Collector.' . PHP_EOL . PHP_EOL;

    print 'It is common that when developing Kadupul Data Input methods one will use the Script Server to test' . PHP_EOL;
    print 'scripts prior to creating thousands of Graphs using them.  To to that simply create at least' . PHP_EOL;
    print 'one Data Source, start the Script Server, and then copy the Poller Cache entry into a running' . PHP_EOL;
    print 'Script Server.  When doing so you should see the output you expect printed to standard output.  When' . PHP_EOL;
    print 'running the Script Server, simply enter \'quit\' to exit.' . PHP_EOL . PHP_EOL;
}
