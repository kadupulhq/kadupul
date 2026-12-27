<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

include('./include/global.php');

cacti_require_post_actions(array('changepassword'));

set_default_action();

$action = get_request_var('action');
switch ($action) {
    case 'checkpass':
        $error = secpass_check_pass(get_nfilter_request_var('password'));

        if ($error != '') {
            print $error;
        } else {
            print 'ok';
        }

        exit;

        break;
    default:
        /**
         * If the user is not logged in, redirect back to the page they came
         * of the login page.
         */
        if (!isset($_SESSION['sess_user_id'])) {
            cacti_header('index.php');

            exit;
        }
}

$return = validate_redirect_url($_SERVER['HTTP_REFERER'] ?? '', 'index.php');

if (basename($return) != 'auth_changepassword.php') {
    if (strpos($return, '/plugins/') !== false) {
        $parts  = explode('/plugins/', $return);
        $return = $config['url_path'] . 'plugins/' . $parts[1];
    } else {
        $return = $config['url_path'] . basename($return);
    }

    $_SESSION['acp_return'] = $return;
} else {
    if (isset($_SESSION['acp_return'])) {
        $return = $_SESSION['acp_return'];
    } else {
        $return = $config['url_path'] . 'index.php';
    }
}

$user = db_fetch_row_prepared(
    'SELECT *
    FROM user_auth
    WHERE id = ?',
    array($_SESSION['sess_user_id'])
);

/* A session opened before the last password change or reset is not logged in. */
if (cacti_sizeof($user) && !auth_session_credentials_valid($user['password'])) {
    clear_auth_cookie();
    unset($_COOKIE['cacti_remembers']);
    kill_session_var('sess_change_password');
    kill_session_var('sess_user_id');

    cacti_header('index.php');

    exit;
}

/* This page does not load include/auth.php, so it checks account eligibility itself. */
if (cacti_sizeof($user) && ($user['enabled'] != 'on' || $user['locked'] == 'on')) {
    kill_session_var('sess_change_password');
    kill_session_var('sess_user_id');

    cacti_header('index.php');

    exit;
}

$version = get_cacti_version();

if (!cacti_sizeof($user) || $user['realm'] != 0) {
    if (!cacti_sizeof($user)) {
        raise_message(44);
    } else {
        raise_message('nodomainpassword');
    }

    cacti_header($return);

    exit;
}

if ($user['password_change'] != 'on') {
    raise_message('nopassword');

    /* destroy session information */
    kill_session_var('sess_user_id');

    cacti_cookie_logout();

    cacti_header('index.php');

    exit;
}

/* find out if we are logged in as a 'guest user' or not, if we are redirect away from password change */
if (cacti_sizeof($user) && $user['id'] === get_guest_account()) {
    header('Location: graph_view.php');
    exit;
}

/* default to !bad_password */
$bad_password = false;
$errorMessage = '';

switch ($action) {
    case 'changepassword':
        // Get current user
        $user_id = intval($_SESSION['sess_user_id']);

        // Get passwords entered for change
        $password         = get_nfilter_request_var('password');
        $password_confirm = get_nfilter_request_var('password_confirm');

        // Get current password as entered
        $current_password = get_nfilter_request_var('current_password');

        // Compare current password with stored password. This runs first
        // because the history and reuse checks below also test a guess
        // against the stored hash, and every miss counts toward lockout.
        if ((!empty($user['password']) || !empty($current_password)) && !compat_password_verify($current_password, $user['password'])) {
            auth_process_lockout($user['username'], 0);

            if (db_fetch_cell_prepared('SELECT `locked` FROM user_auth WHERE id = ?', array($user_id)) == 'on') {
                kill_session_var('sess_change_password');
                kill_session_var('sess_user_id');

                cacti_header('index.php');

                exit;
            }

            $bad_password = true;
            $errorMessage = __('Your current password is not correct. Please try again.');
            break;
        }

        // Secpass checking
        $error = secpass_check_pass($password);

        // Check new password passes basic checks
        if ($error != 'ok') {
            $bad_password = true;
            $errorMessage = $error;
            break;
        }

        // Check user password history
        if (!secpass_check_history($user_id, $password)) {
            $bad_password = true;
            $errorMessage = __('You cannot use a previously entered password!');
            break;
        }

        // Password and Confirmed password checks
        if ($password !== $password_confirm) {
            $bad_password = true;
            $errorMessage = __('Your new passwords do not match, please retype.');
            break;
        }

        // Check new password does not match stored password
        if (compat_password_verify($password, $user['password'])) {
            $bad_password = true;
            $errorMessage = __('Your new password cannot be the same as the old password. Please try again.');
            break;
        }

        // If password isn't blank, password change is good to go
        if ($password != '') {
            if (read_config_option('secpass_expirepass') > 0) {
                db_execute_prepared(
                    "UPDATE user_auth
                SET lastchange = ?
                WHERE id = ?
                AND realm = 0
                AND enabled = 'on'",
                    array(time(), $user_id)
                );
            }

            $history = intval(read_config_option('secpass_history'));
            if ($history > 0) {
                $h = db_fetch_row_prepared(
                    "SELECT password, password_history
                FROM user_auth
                WHERE id = ?
                AND realm = 0
                AND enabled = 'on'",
                    array($user_id)
                );

                $op = $h['password'];
                $h = explode('|', $h['password_history']);

                while (cacti_count($h) > $history - 1) {
                    array_shift($h);
                }

                $h[] = $op;
                $h = implode('|', $h);

                db_execute_prepared(
                    "UPDATE user_auth
                SET password_history = ?
                WHERE id = ?
                AND realm = 0
                AND enabled = 'on'",
                    array($h, $user_id)
                );
            }

            db_execute_prepared(
                'INSERT IGNORE INTO user_log
            (username, result, time, ip)
            VALUES (?, 3, NOW(), ?)',
                array($user['username'], get_client_addr())
            );

            db_check_password_length();

            db_execute_prepared(
                "UPDATE user_auth
            SET must_change_password = '', password = ?
            WHERE id = ?",
                array(compat_password_hash($password, PASSWORD_DEFAULT), $user_id)
            );

            // Clear the auth cache for the user
            db_execute_prepared(
                "DELETE FROM user_auth_cache
            WHERE user_id = ?",
                array($_SESSION['sess_user_id'])
            );

            // Delete any user login sessions if using database sessions
            db_execute_prepared(
                "DELETE FROM sessions
            WHERE user_id = ?",
                array($_SESSION['sess_user_id'])
            );

            kill_session_var('sess_change_password');
            kill_session_var('sess_user_id');

            raise_message('password_success');

            // End the session here, then sign in again with the new password.
            auth_end_session();
            header('Location: index.php', true, 303);

            exit;
        } else {
            $bad_password = true;
        }

        break;
}

if (api_plugin_hook_function('custom_password', OPER_MODE_NATIVE) == OPER_MODE_RESKIN) {
    exit;
}

if (get_request_var('action') == 'force') {
    $errorMessage = '*** ' . __('Forced password change') . ' ***';
}

/* Create tooltip for password complexity */
$requirements = [];

if (read_config_option('secpass_minlen') > 0) {
    $requirements[] = __('Must be at least %d characters in length', read_config_option('secpass_minlen'));
}

if (read_config_option('secpass_reqmixcase') == 'on') {
    $requirements[] = __('Must include mixed case');
}

if (read_config_option('secpass_reqnum') == 'on') {
    $requirements[] = __('Must include at least 1 number');
}

if (read_config_option('secpass_reqspec') == 'on') {
    $requirements[] = __('Must include at least 1 special character');
}

$historyDepth = (int) read_config_option('secpass_history');
if ($historyDepth > 0) {
    $requirements[] = __('Cannot be reused for %d password changes', $historyDepth + 1);
}

$selectedTheme = get_selected_theme();

if (isset_request_var('ref')) {
    $ref_parts   = parse_url(get_nfilter_request_var('ref'));
    $valid       = true;

    if (isset($ref_parts['user']) || isset($ref_parts['pass'])) {
        $valid = false;
    } elseif (!isset($ref_parts['host'])) {
        $valid = true;
    } elseif (isset($ref_parts['host'])) {
        $server_addr = $_SERVER['SERVER_ADDR'];
        if (!filter_var($_SERVER['SERVER_NAME'], FILTER_VALIDATE_IP)) {
            $server_info = dns_get_record($_SERVER['SERVER_NAME'], DNS_ANY);
            $server_ref  = gethostbyname($ref_parts['host']);

            if ($server_ref != $server_addr) {
                $valid = false;
            }

            if (!$valid && cacti_sizeof($server_info)) {
                foreach ($server_info as $record) {
                    if (isset($record['host']) && $record['host'] == $server_ref) {
                        $valid = true;
                        break;
                    } elseif (isset($record['target']) && $record['target'] == $server_ref) {
                        $valid = true;
                        break;
                    } elseif (isset($record['ip']) && $record['ip'] == $server_addr) {
                        $valid = true;
                        break;
                    }
                }
            }
        } else {
            $server_ip   = gethostbyname($_SERVER['SERVER_NAME']);
            $server_ref  = gethostbyname($ref_parts['host']);
            if ($server_ip == $server_ref) {
                $valid = true;
            }
        }
    } else {
        $valid = false;
    }

    if (!$valid) {
        cacti_log('WARNING: User attempted to access Kadupul from unknown URL', false, 'AUTH');

        raise_message('problems_with_page', __('There are problems with the Change Password page.  Contact your Kadupul administrator right away.'), MESSAGE_LEVEL_ERROR);
        header('Location:index.php');
        exit;
    }
}

$passwordKernel = (static fn(): \Kadupul\Kernel => require __DIR__ . '/config/bootstrap.php')();
$passwordKernel->boot();
$passwordPage = $passwordKernel->getContainer()->get(\Kadupul\IdentityAccess\Infrastructure\Symfony\ChangePasswordPage::class);

print $passwordPage->begin();
html_common_header(api_plugin_hook_function('change_password_title', __('Change Password')));

$skip_current = empty($user['password']);
print $passwordPage->form([
    'heading' => __('Change Password'),
    'version' => __('Version %s | %s', $version, COPYRIGHT_YEARS_SHORT),
    'target' => (string) get_current_page(),
    'ref' => (string) get_request_var('ref'),
    'username' => $user['username'] ?? '',
    'skipCurrent' => $skip_current,
    'instructions' => $skip_current
        ? [__('Please enter your new Kadupul password.')]
        : explode('<br>', __('Please enter your current password and your new<br>Kadupul password.')),
    'usernameLabel' => __('Username'),
    'currentLabel' => __('Current password'),
    'passwordLabel' => __('New password'),
    'confirmationLabel' => __('Confirm new password'),
    'requirementsLabel' => __('Password requirements include:'),
    'requirements' => $requirements,
    'saveLabel' => __('Save'),
    'canReturn' => $user['must_change_password'] != 'on',
    'returnUrl' => $return,
    'returnLabel' => __('Return'),
    'error' => $errorMessage,
    'forced' => $action === 'force',
    'minimum' => (int) read_config_option('secpass_minlen'),
    'shortLabel' => __('Password Too Short'),
    'passLabel' => __('Password Validation Passes'),
    'mismatchLabel' => __('Passwords do Not Match'),
    'matchLabel' => __('Passwords Match'),
    'nonce' => CactiSecureHeaders::getNonce(),
]);

include_once('./include/global_session.php');

print $passwordPage->end();
