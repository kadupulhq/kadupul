<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Classifies HTTP entry points from the PHP AST for
 * build_entry_point_inventory.py, which owns the file list and the web
 * server rules and calls this once.
 *
 * Reads {"root", "files", "served", "plugin_realms"} as JSON on stdin and
 * prints {"rows": [[entry, gate, detail], ...]} for every served file and
 * every Symfony route. A tree this script cannot read exits 2.
 *
 * Every rule is an allowlist of node shapes. A statement, gate or route that
 * matches none of them is effectful or unknown, so a construct nobody has
 * reviewed fails CI instead of being certified.
 */

require __DIR__ . '/../../include/vendor/autoload.php';

// The syntax trees a run keeps peak near 400 MB, above PHP's 128 MB CLI
// default. A higher or unlimited configured limit is left alone.
$memory_limit = ini_parse_quantity((string) ini_get('memory_limit'));
if ($memory_limit !== -1 && $memory_limit < 1024 * 1024 * 1024) {
    ini_set('memory_limit', '1G');
}

use PhpParser\Error as ParseError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/*
 * Pages that bootstrap with include/global.php or nothing at all and then
 * apply their own check. The check is a PHP expression, and the detail pins
 * every top-level statement up to and including the one that holds it, so
 * code added ahead of the check or an edit to it shows as drift.
 *
 * The shape says where the check must sit to count:
 * - refusal: the whole condition of an if with no other branch whose body
 *   reaches exit, return or throw (see exits()), at the top level or opening the default case of a top-level switch
 *   whose other cases all exit;
 * - admission: the whole condition of an if whose else exits, at the top
 *   level or ending the else of a top-level if whose own branch exits;
 * - anchor: anywhere outside functions. It only marks the end of the pinned
 *   code, so it is allowed only on a page that claims no gate.
 */
const SELF_GATED = [
    'auth_login.php' => [
        'anonymous-allowed',
        "db_execute_prepared('INSERT IGNORE INTO user_log\n\t\t\t(username, user_id, result, ip, time)\n\t\t\tVALUES (?, ?, 1, ?, NOW())', array(\$username, \$user['id'], \$client_addr))",
        'login handler; include/auth.php includes it after bootstrap, so a direct request stops at the first undefined function',
        'anchor',
    ],
    'auth_changepassword.php' => [
        'authenticated',
        "!isset(\$_SESSION['sess_user_id'])",
        'own session check; action=checkpass answers anonymously with the password policy verdict',
        'refusal',
    ],
    'graph_realtime.php' => [
        'realm:25',
        '$user_id < 1 || !is_realm_allowed(25)',
        'guest identity from include/auth.php; own realm 25 check for every caller',
        'refusal',
    ],
    'link.php' => [
        'realm:10000+id',
        "is_realm_allowed(\$page['id'] + 10000)",
        'persisted session eligibility before protected lookup; own realm check per external link id',
        'admission',
    ],
    'remote_agent.php' => [
        'anonymous-allowed',
        '!remote_client_authorized()',
        'no user session; remote_client_authorized() admits registered poller addresses only',
        'refusal',
    ],
    'service_check.php' => [
        'anonymous-allowed',
        "db_fetch_cell('SELECT cacti FROM version')",
        'service probe; prints success or fail for the schema version only',
        'anchor',
    ],
];

// Reachable without the gate they need. Each is reported, not fixed, here,
// and must leave this list in the pull request that adds the gate.
const UNGATED = [];

// Symfony routes that deliberately answer without an actor.
const ANONYMOUS_ROUTES = [
    'health' => 'liveness probe; returns a fixed status document',
    'platform_csp_report' => 'CSP violation report sink; browsers post reports without credentials; bounded body, per-address log cap, no session or database read',
    'platform_console_login_post' => 'compatibility POST uses a fixed installation login URL and preserves the body with 307; no request-selected destination',
];
// Actions that read the actor without the guard shape, traced by hand. The
// detail pins the action body, so an edit to it shows as drift.
const REVIEWED_ROUTES = [
    'session' => 'answers 401 with no identity when the actor is null',
];

// Native installer authentication crosses the pre-install bootstrap rather
// than the normal Symfony identity adapter. Pin the complete reviewed handoff;
// an edit to any enforcing source must become unknown until reviewed again.
const INSTALLER_AUTHENTICATION_SOURCES = [
    'install/install.php' => '4eed8d3fb1466cecceb898096bb13649c142b0b6e1befce98d8ad0f651d75433',
    'install/background.php' => 'e5f6566d90a88eae13d0fa05c7d818a876f968bb75a37083f570d86642bbf237',
    'install/installer-bootstrap.php' => '1dc2ba4f219239ebf06e6f1da1d0423ef1203314244cec3a27b21a013b596793',
    'include/auth.php' => 'f741e672a88463b8869e07c0638ef81ecf7d87b25172568ceeeb06e7b76e9697', // gitleaks:allow
    'lib/auth.php' => 'd388d193368e965cde02bfebf52f63802f3695a41455ee0e4fec1cd719ce9f19', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php' => '86ca5ffef79deb6c0e9c5fb46c917f77e6b90f2bddbe4440238e158b60ec6d61', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalCredentials.php' => '432479473a433f8d56f87ff25d7b5fe371bcbf550c566301a48de2beeb2149dd', // gitleaks:allow
    'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php' => '4ff595b598d8abb098fa79f115510ac3c274f15a51a5cbded312b28307f5200f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php' => '76e0cba5ea72d72d66897b7fbd0eef83d73682fda1ab6bbb695d8801874b1513', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalLoginPolicy.php' => '37b743bec5bf6c457ae873d5f3283d886e65415b1ef145d0d8979a0777e08e2b',
    'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php' => '9f81c2c0b7972ba4b9bdb3458640a476d24a7e16068b27ea1ec21549e663e6c9',
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php' => 'fc1025255442265c73b4e5ab4dc448fde33575ccbbf5f31b12b1682888da19e9',
    'src/IdentityAccess/Domain/PasswordComplexity.php' => '131e4da11b549f8bafa796f6991775a8cced259b9aa0d475c6bf0782e72c0b82', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php' => 'e0559129d8f98450108b53913cc8fe137b0ef94d0b23f669412a1d66ef89ad1d', // gitleaks:allow
    'src/IdentityAccess/Application/Port/AccountLockoutStatus.php' => '54d4a8d16b5df9320d99752c35e5173e96ceac8500eab86945115809e41c1e32',
    'src/IdentityAccess/Application/Query/IsAccountLocked.php' => 'cdf547461024111a7f55f5613717404f916a53f0c8e613a755f6a764d1492eed',
    'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php' => 'e81e2186bc6ccebf82a2af65a1a15528485a134651ec8c5507a314dfd426f469',
    'src/IdentityAccess/Infrastructure/Legacy/NativeSessionRevocation.php' => 'f2fdce34944fc5cd44f4f181b6fefdf2140d71d73a0d45306c2c9646e4375348',
    'include/csrf.php' => '6e8c5d6c9b382a2c897e09c4d38962e4e58a2aa5b50d1229ffdeeb36a7eedd73',
    'src/Platform/Application/Port/RequestForgeryProtection.php' => 'c3f99ca535ea2f9c52d718ce47337cea5a9edc6db80955d1c660b9bae8cbf4b1',
    'src/Platform/Infrastructure/Legacy/LegacyRequestForgeryGuard.php' => '260a539e53d2c490d1adf22f2b78b87ca2fcfbb15747b79c42972821570f26ee',
    'src/Platform/Infrastructure/Symfony/Csrf/SymfonyRequestForgeryProtection.php' => '0d7782b359b446f8c03ec2b7c02d07d482c3fdccf49428c10b460380815bb60d',
    'src/Platform/Infrastructure/Symfony/Csrf/CsrfTokenIds.php' => '682f08fe072fb22a422919a8805f54618574506d7e18e3dff396b44562e2e91f',
    'src/Platform/Infrastructure/Symfony/Csrf/CsrfTokenManagerConfiguration.php' => '494cc5926eff7d2a0ce2da8af7e1f3082be1f58bfe1e4e65108e9ce8490f4cac',
    'config/services.yaml' => 'f41c55d943e7a7b9803e8756f1144e31d846226521fe3ef8abf91fb7153ed878',
    'bin/legacy-installer.php' => '2dd7e716d0034718c1cc8bb351605125e2820101279929ed8bdfb4764d411a19',
    'src/Platform/Application/Installer/InstallerWorkflow.php' => '4a64c61932ea89558b0c7fa21b069f78cbbf27e0a1f9a5ab4888db4f2f29ad39',
    'src/Platform/Application/Installer/InstallerBackend.php' => 'a970bf951de3274bb1953d55aa177c9793990f0a1b7baa35a539187aa0f0133b',
    'src/Platform/Infrastructure/Legacy/NativeInstallerBackend.php' => 'ba260d1221abf7f856b13221672fa91809dbcb89674f42a38f705c0164662252',
    'src/Platform/Infrastructure/Legacy/NativeInstallerFunctions.php' => 'dcfe857232fd2c30139e501dcc0f65c78e821743b8e60a83a2a1e46c38c5bdbf',
    'src/Platform/Infrastructure/Legacy/NativeInstallerWebContext.php' => '860dc53cb4f601a5b5e9794341872a76f988389bc3ebc9458b916cd2de4b3f90',
    'src/Platform/Infrastructure/Legacy/InstallerReviewSigner.php' => '8b65ff4392619b813b3cd43b8f2c8028e13ed38697ec858254f9c901cc759124',
    'src/Platform/Infrastructure/Symfony/InstallerWebContext.php' => 'f41b35432ad9702c688b86283a474cd3bc11a39a6f68cae7f5169b5db539a725',
    'src/Platform/Infrastructure/Symfony/Controller/InstallerController.php' => 'ceb30d4a494fa90f949aef9ae67aaee3502ef2e4c4f2fec0be41ba5c5c9ccbf7',
    'include/global.php' => 'bbce0c6a59b564b833a7bfab01603a59c82ceeb77975c81e115a129ea7eab3b7',
    'bin/legacy-installer-verification.php' => 'cfa7b428cbf47633387211fbdaacf71cf72d4bdb7c09d8c126872399b05a9578',
    'src/Platform/Application/Installer/VerifyInstallationOperation.php' => '61a12e8468fa852d35686b98c02a64efb5a3ecd2530abb75dd717faf02fc1510',
    'src/Platform/Infrastructure/Legacy/NativeOperationalEvidence.php' => '8f213f004b5ae9df6ed20d3436502918c5b9b6dcfc5c198beff5aa885e217a4e',
    'lib/installer.php' => 'fe4372f7794a7290dc7609328d6d64610203ccdecb47b9c334b1a75662feb43c',
    'src/Platform/Application/Installer/InstallationActions.php' => '1386b0ce92389bb0b6bea0908bff0ed1dd650f42a17262d83e49c28d45aedb94',
    'src/Platform/Application/Installer/InstallationExecution.php' => 'e7ea59b92aed263d059ba7e30693b913de96f34d33cd0cb57b0757918e2f6087',
    'src/Platform/Domain/Installer/InstallationMode.php' => '71e56d248203b9c4f5b832795dc07c929cbdd7a74260602fb912ce198da4956c',
    'src/Platform/Infrastructure/Persistence/InstallerVersionWriter.php' => '36cd2dfb4f20fba829a26b274b107e77ee21c8313cf8a4e5602f77c6b54daf40',
];

// Asset admission precedes locale loading, then runs again in the controller
// and command worker. Changes to the reviewed handoff must fail closed.
const ASSET_AUTHENTICATION_SOURCES = [
    'src/AssetManagement/Infrastructure/Symfony/AssetRequestAccess.php' => '72a9aaea134db538c24a48d113bc175523e889367c9a93fb32c742bed01e2e42', // gitleaks:allow
    'src/AssetManagement/Infrastructure/Symfony/WebAssetAccess.php' => 'f615acf2936cb4b7ebc2868bbae48cf8063f7e385f9a6abf6c301fdf9cc243f8', // gitleaks:allow
    'src/AssetManagement/Infrastructure/Symfony/Controller/AssetController.php' => '14321e0681dae1331ec6f0c72f2821e5c77afb1b5ce42cdaf6054dd57f89094e',
    'src/AssetManagement/Infrastructure/Symfony/AssetWorker.php' => '6ea76f32d21736ba2b147db69ce8f77957652f83800476938f2f44a76013d581',
    'src/AssetManagement/Infrastructure/Console/CliAssetAccess.php' => '36ecdfc785c4fdd777a905a15b17836374704a73b4ace7df95fda0a36855be86', // gitleaks:allow
    'src/AssetManagement/Infrastructure/Console/AssetCommand.php' => '0a6d1e5a8765873b494ce45109db28a0e781c2f9b3308b5cb708e4052f2424b1',
    'src/AssetManagement/Application/AssetRegistry.php' => '67bdd6eff21f91c4abe46ef84685cfb27dcad8efa748ff92a5502aa6fdd86400',
    'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php' => 'c7f54cadf0b5b792f6495a557d8ac6d9e0038c3f4e8d54fc8cdf8d59cdfebd76', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Cli/CliConsoleAccess.php' => 'edfe9da71e4f5d68ed466ad87f67af03f16e50d652b01df0bca28ea3d7200106', // gitleaks:allow
    'src/Platform/Infrastructure/Legacy/CollectorIdentity.php' => 'd79950f41ab9b026bc5f18204d00af252b53c19205a7db4f029c86f5513bf7e8',
    'config/services.yaml' => 'f41c55d943e7a7b9803e8756f1144e31d846226521fe3ef8abf91fb7153ed878',
];

function asset_authentication_review(string $root): ?string
{
    foreach (ASSET_AUTHENTICATION_SOURCES as $relative => $expected) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $expected) {
            return null;
        }
    }
    return hash('sha256', json_encode(ASSET_AUTHENTICATION_SOURCES, JSON_THROW_ON_ERROR));
}

function installer_authentication_review(string $root): ?string
{
    if (INSTALLER_AUTHENTICATION_SOURCES === []) {
        return null;
    }
    foreach (INSTALLER_AUTHENTICATION_SOURCES as $relative => $expected) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || hash_file('sha256', $path) !== $expected) {
            return null;
        }
    }
    return hash('sha256', json_encode(INSTALLER_AUTHENTICATION_SOURCES, JSON_THROW_ON_ERROR));
}

// Additional manually audited feature gates. Both the action and adapter
// bodies are pinned in inventory output, so a changed call or refusal causes
// baseline drift and requires review rather than inheriting this annotation.
const REVIEWED_DATA_INPUT_ROUTES = ['data_inputs', 'data_input_bulk', 'data_input_legacy', 'data_input_create', 'data_input_edit', 'data_input_field', 'data_input_action'];

const BOOTSTRAP = [
    'include/auth.php' => 'auth',
    'include/global.php' => 'global',
    'include/cli_check.php' => 'cli',
    'install/cli_check.php' => 'cli',
    'config/bootstrap.php' => 'symfony',
    'public/index.php' => 'symfony',
];

// Includes built at run time that were traced by hand, each pinned to the
// variable it includes, so a new dynamic include still reports unknown.
// global_languages.php loads the provider files get_src_language_files()
// lists; the handler comes from settings, never the request.
const REVIEWED_INCLUDES = [
    'include/global_languages.php' => 'providerFull',
];
// Globals a file writes at its top level, traced by hand, each with why the
// write cannot change what an includer trusts.
const REVIEWED_GLOBALS = [
    'install/cli_check.php' => [
        'original_memory_limit' => 'saves ini_get(\'memory_limit\') for the memory report in lib/utility.php; no gate reads it',
    ],
];
const SIDE_EFFECT_CALLS = [
    'file_put_contents', 'fputs', 'unlink', 'rename', 'copy', 'mkdir', 'rmdir', 'touch', 'chmod', 'chown', 'symlink',
    'move_uploaded_file', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'mail',
    'mb_send_mail', 'setcookie', 'assert', 'unserialize',
];
const SIDE_EFFECT_PREFIXES = ['db_execute', 'db_insert', 'db_replace'];
// Builtins a fragment may call at its top level: they read, format or
// compare, or set response headers and the locale for this request only.
const PURE_CALLS = [
    'array_combine', 'array_key_exists', 'array_keys', 'array_values', 'asort', 'basename', 'date', 'define',
    'defined', 'dir', 'explode', 'extension_loaded', 'file_exists', 'function_exists', 'gethostname', 'header',
    'http_response_code', 'ini_get', 'is_array', 'is_dir', 'is_executable', 'is_string', 'php_sapi_name', 'range',
    'setlocale', 'sprintf', 'str_replace', 'strpos', 'strstr', 'strtotime', 'ucwords', 'version_compare',
];
// Calls that run whatever callable they are given, so the name alone says
// nothing about the effect.
const CALLBACK_CALLS = [
    'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'array_map',
    'array_walk', 'array_walk_recursive', 'array_filter', 'array_reduce', 'usort', 'uasort', 'uksort',
    'iterator_apply', 'preg_replace_callback', 'preg_replace_callback_array', 'register_shutdown_function',
    'register_tick_function', 'spl_autoload_register', 'set_error_handler', 'set_exception_handler', 'ob_start',
    'session_set_save_handler',
];
// Object and callback calls at a fragment's top level that were traced by
// hand, each matched as a whole node, with the reason it is harmless.
const REVIEWED_FRAGMENT_CALLS = [
    'include/global_session.php' => [
        ['CactiSecureHeaders::getNonceAttribute()', 'returns the per-request CSP nonce attribute; generates the nonce once and stores nothing'],
        ['CactiSecureHeaders::getNonce()', 'returns the same per-request CSP nonce'],
    ],
    'include/global_languages.php' => [
        ['get_list_of_locales()', 'declared in the same file; returns the KnownLocales class constant, a literal locale map'],
        ["i18n_locale_input(read_config_option('i18n_language_support'), read_config_option('i18n_auto_detection'), read_config_option('i18n_default_language'))", 'declared in the same file; its arguments call read_config_option(), which only the bootstrap declares, so a direct request stops before it runs'],
    ],
    'include/global_settings.php' => [
        ['$dir->read()', 'lists the theme directory opened by dir() on a fixed path'],
        ['$dir->close()', 'closes that directory handle'],
    ],
    'include/session.php' => [
        ["session_set_save_handler(new CactiDatabaseSessionHandler(), false)", 'registers the native object callbacks; they run only once a session starts'],
        ["new CactiDatabaseSessionHandler()", 'the constructor admission check below proves instantiation runs no user code'],
        ['\\Kadupul\\Platform\\Infrastructure\\Legacy\\LegacyConnectionRegistry::defaultTarget()', 'deferred native registry lookup bound to the complete facade and helper source'],
        ['\\Kadupul\\Platform\\Infrastructure\\Legacy\\LegacyConnectionRegistry::hasSession($key)', 'deferred native registry lookup bound to the complete facade and helper source'],
        ['\\Kadupul\\Platform\\Infrastructure\\Legacy\\LegacyConnectionRegistry::session($key)', 'deferred native registry lookup bound to the complete facade and helper source'],
        ['is_int($port)', 'deferred native port shape check bound to the complete facade'],
        ["register_shutdown_function('session_write_close')", 'writes an open session back at shutdown; a fragment requested alone has none'],
    ],
];

// Non-literal output at a fragment's top level, traced by hand, each matched
// as a whole expression with why it shows nothing to an anonymous caller.
const REVIEWED_FRAGMENT_OUTPUT = [
    'include/runtime.php' => [
        ['$message', 'the PHP version notice, assigned from a literal in the same block'],
    ],
];

const INCLUDE_PREFIXES = ['base_path' => '', 'include_path' => 'include', 'library_path' => 'lib'];

const SUPERGLOBALS = ['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

const ROUTE_ATTRIBUTES = ['Symfony\Component\Routing\Attribute\Route', 'Symfony\Component\Routing\Annotation\Route'];
const ACCESS_CHECKS = ['consoleActor', 'canManageDevices'];
const VDEF_AUTHORIZATION = 'Kadupul\\GraphDefinition\\Application\\Query\\VdefAuthorization';
const VDEF_REALM_ADAPTER = 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DoctrineVdefRealmAccess';
const VDEF_ACCESS_TYPES = ['Kadupul\\GraphDefinition\\Application\\Port\\VdefRealmAccess', VDEF_REALM_ADAPTER];
const SESSION_ADAPTER = 'Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession';
const ABOUT_ACCESS_ADAPTER = 'Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAboutAccess';
// Complete reviewed native-identity and persistence handoff, plus its scoped
// service binding. A changed helper or binding must be reviewed again.
const ABOUT_AUTHENTICATION_SOURCES = [
    'lib/session_metadata.php' => '5f6dbc41496610da1404620d84494c3833485be60ab4ec90091540d29230c5e3',
    'lib/auth.php' => 'd388d193368e965cde02bfebf52f63802f3695a41455ee0e4fec1cd719ce9f19', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php' => '86ca5ffef79deb6c0e9c5fb46c917f77e6b90f2bddbe4440238e158b60ec6d61', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalCredentials.php' => '432479473a433f8d56f87ff25d7b5fe371bcbf550c566301a48de2beeb2149dd', // gitleaks:allow
    'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php' => '4ff595b598d8abb098fa79f115510ac3c274f15a51a5cbded312b28307f5200f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php' => '76e0cba5ea72d72d66897b7fbd0eef83d73682fda1ab6bbb695d8801874b1513', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalLoginPolicy.php' => '37b743bec5bf6c457ae873d5f3283d886e65415b1ef145d0d8979a0777e08e2b',
    'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php' => '9f81c2c0b7972ba4b9bdb3458640a476d24a7e16068b27ea1ec21549e663e6c9',
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php' => 'fc1025255442265c73b4e5ab4dc448fde33575ccbbf5f31b12b1682888da19e9',
    'src/IdentityAccess/Domain/PasswordComplexity.php' => '131e4da11b549f8bafa796f6991775a8cced259b9aa0d475c6bf0782e72c0b82', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php' => 'e0559129d8f98450108b53913cc8fe137b0ef94d0b23f669412a1d66ef89ad1d', // gitleaks:allow
    'src/IdentityAccess/Application/Port/AccountLockoutStatus.php' => '54d4a8d16b5df9320d99752c35e5173e96ceac8500eab86945115809e41c1e32',
    'src/IdentityAccess/Application/Query/IsAccountLocked.php' => 'cdf547461024111a7f55f5613717404f916a53f0c8e613a755f6a764d1492eed',
    'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php' => 'e81e2186bc6ccebf82a2af65a1a15528485a134651ec8c5507a314dfd426f469',
    'src/IdentityAccess/Infrastructure/Legacy/NativeSessionRevocation.php' => 'f2fdce34944fc5cd44f4f181b6fefdf2140d71d73a0d45306c2c9646e4375348',
    'src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php' => 'b405b4eabee2e7caf495e64710711eb152a2b6b4cffb60821f1fdd7fe17096c8', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyBrowserAuthentication.php' => '8f08a8872756f25a5664bec778c9e82cb0b8e55b2b0b5992c0e28da8ea13b46e', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php' => '4ea5051e7f3c5a3811fc5a451cf29caa5cb448c74bdfcfbd3fb7544076d89146', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationSession.php' => '9905a9a03b6a7cd22f88e9d364f8c582f228d4ec2d5556b2d75eb9257c3b3e4c',
    'src/IdentityAccess/Infrastructure/Legacy/AuthenticationFileSessionHandler.php' => '941e8b6a6673a9a6956a1c6bf15397428f66a515c6b12fe812a31b1419b33a2a',
    'src/IdentityAccess/Infrastructure/Legacy/AuthenticationDatabaseSessionHandler.php' => 'f49399fdaba341da56ca6727655662b626f1e0e40aa398ca17f44a776d7523c7',
    'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php' => '41b81338cf642f0a34e4db195515a79dbafe9c6bf768cbe9f5e8a90b77192123',
    'src/IdentityAccess/Infrastructure/Symfony/Security/Api/ApiRequests.php' => '987a1b8f4fc7609a4f1dc48579d764f58be59d300814bee2c3f3f0a29e110f6f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/ReadOnlyDatabaseSessionHandler.php' => '50b750792fb499b0254a5123aed3a5144b7e0ce737b2ac6c0ff997b9d438246a',
    'config/services.yaml' => 'f41c55d943e7a7b9803e8756f1144e31d846226521fe3ef8abf91fb7153ed878',
];

// The IdentityAccess types whose check methods count as a gate. The adapter
// is the only implementation, and the realms it checks label the route.
const ACCESS_TYPES = [
    'Kadupul\IdentityAccess\Contract\ConsoleAccess',
    'Kadupul\IdentityAccess\Application\Port\AuthenticatedSession',
    SESSION_ADAPTER,
];
// Service methods and value parsers an action may call before the service
// that guards it: each reads the request, translates, builds a URL, or
// validates plain values, and none reaches a repository.
const PURE_METHODS = [
    'Symfony\Component\HttpFoundation\Request' => ['isMethod', 'getRequestFormat'],
    'Symfony\Contracts\Translation\TranslatorInterface' => ['trans'],
    'Symfony\Component\Routing\Generator\UrlGeneratorInterface' => ['generate'],
    // Maps a failed management details read to its response: a translation and a Response, nothing else.
    // Its source is pinned in every details access source list that names a details controller.
    'Kadupul\Navigation\Infrastructure\Symfony\Controller\DetailsResponse' => ['failure'],
];
// Responses whose constructor only stores its arguments. StreamedResponse
// and BinaryFileResponse run a callback or read a file while the response is
// sent, so building one ahead of a guard is not pure.
const PURE_RESPONSES = [
    'Symfony\Component\HttpFoundation\Response',
    'Symfony\Component\HttpFoundation\JsonResponse',
    'Symfony\Component\HttpFoundation\RedirectResponse',
];
const PURE_STATIC_CALLS = [
    'Kadupul\Inventory\Infrastructure\Symfony\DeviceListParameters' => ['parse', 'context'],
    'Kadupul\Inventory\Infrastructure\Symfony\SiteListParameters' => ['parse', 'context'],
    'Kadupul\Inventory\Domain\DeviceSelection' => ['validateIds'],
    'Kadupul\Inventory\Domain\SiteSelection' => ['validateIds'],
];
// Controller, use case, adapter.
const CALL_DEPTH = 3;

final class TreeError extends RuntimeException {}

function fail(string $message): never
{
    throw new TreeError($message);
}

/**
 * A scan of the whole tree passes $keep = false: holding every file's syntax
 * tree at once takes close to 2 GB, and only the few files a classification
 * reads again are worth keeping.
 *
 * @return list<Stmt>|null null when the file does not parse
 */
function parse_file(string $root, string $path, bool $names = false, bool $keep = true): ?array
{
    static $cache = [];
    $key = ($names ? 'n:' : 'p:') . $root . '/' . $path;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmts = null;
    $code = is_file($root . '/' . $path) ? file_get_contents($root . '/' . $path) : false;
    if ($code !== false) {
        try {
            $stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);
            if ($names && $stmts !== null) {
                $stmts = (new NodeTraverser(new NameResolver()))->traverse($stmts);
            }
        } catch (ParseError) {
            $stmts = null;
        }
    }
    if ($keep) {
        $cache[$key] = $stmts;
    }

    return $stmts;
}

/**
 * The statements that run when the file is requested, in order. A namespace
 * declared with a semicolon wraps the rest of the file, so its body is
 * lifted to the top level; a braced namespace is left as one statement.
 *
 * @param list<Stmt> $stmts
 * @return list<Stmt>
 */
function top_level(array $stmts): array
{
    $out = [];
    foreach ($stmts as $stmt) {
        if ($stmt instanceof Stmt\Namespace_ && $stmt->getAttribute('kind') === Stmt\Namespace_::KIND_SEMICOLON) {
            $header = clone $stmt;
            $header->stmts = [];
            $out[] = $header;
            array_push($out, ...top_level($stmt->stmts));
        } else {
            $out[] = $stmt;
        }
    }

    return $out;
}

/**
 * The file's top-level statements, or null when it does not parse. PHP skips
 * a leading shebang line, so it is not output.
 *
 * @return list<Stmt>|null
 */
function program(string $root, string $path): ?array
{
    $stmts = parse_file($root, $path);
    if ($stmts === null) {
        return null;
    }
    $stmts = top_level($stmts);
    if ($stmts !== [] && $stmts[0] instanceof Stmt\InlineHTML && preg_match('/\A#![^\n]*\n?\z/', $stmts[0]->value) === 1) {
        array_shift($stmts);
    }

    return $stmts;
}

/**
 * Every node under $nodes. Function and class bodies are skipped unless
 * $declarations is set, because they do not run when the file is requested.
 *
 * @return iterable<Node>
 */
function walk(mixed $nodes, bool $declarations = true): iterable
{
    if (is_array($nodes)) {
        foreach ($nodes as $node) {
            yield from walk($node, $declarations);
        }
        return;
    }
    if (!$nodes instanceof Node) {
        return;
    }
    yield $nodes;
    if (!$declarations && ($nodes instanceof Node\FunctionLike || $nodes instanceof Stmt\ClassLike)) {
        return;
    }
    foreach ($nodes->getSubNodeNames() as $name) {
        yield from walk($nodes->$name, $declarations);
    }
}

/**
 * Every class a source file declares, in source order. The guard for a
 * reviewed feature asks this of every source file once per route. The parsed
 * tree is already kept by parse_file(); this keeps the result of walking it,
 * because walking each tree again for each route dominated the run time.
 *
 * @return list<Stmt\Class_>
 */
function declared_classes(string $root, string $path): array
{
    static $cache = [];
    $key = $root . '/' . $path;
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = [];
        foreach (walk(parse_file($root, $path, true) ?? []) as $node) {
            if ($node instanceof Stmt\Class_) {
                $cache[$key][] = $node;
            }
        }
    }

    return $cache[$key];
}

function same_node(mixed $a, mixed $b): bool
{
    if ($a instanceof Node) {
        if (!$b instanceof Node || get_class($a) !== get_class($b)) {
            return false;
        }
        foreach ($a->getSubNodeNames() as $name) {
            if (!same_node($a->$name, $b->$name)) {
                return false;
            }
        }
        return true;
    }
    if (is_array($a)) {
        if (!is_array($b) || array_keys($a) !== array_keys($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (!same_node($value, $b[$key])) {
                return false;
            }
        }
        return true;
    }

    return $a === $b;
}

/**
 * The statements as the printer writes them with comments and source
 * spelling dropped, so only a change to the code alters the digest.
 *
 * @param list<Stmt> $stmts
 */
function digest(array $stmts, bool $full = false): string
{
    $strip = new class extends NodeVisitorAbstract {
        public function enterNode(Node $node)
        {
            $node->setAttributes([]);
            return null;
        }
    };
    $copy = (new NodeTraverser(new CloningVisitor(), $strip))->traverse($stmts);

    $hash = hash('sha256', (new Standard())->prettyPrint($copy));
    return $full ? $hash : substr($hash, 0, 12);
}

function call_name(Node $node): ?string
{
    if (($node instanceof Expr\FuncCall) && $node->name instanceof Name && !$node->isPartialFunctionApplication()) {
        return $node->name->toLowerString();
    }

    return null;
}

/**
 * Positional arguments, or null when any is named, spread or by reference.
 *
 * @return list<Expr>|null
 */
function plain_args(Expr\CallLike $call): ?array
{
    if ($call->isPartialFunctionApplication()) {
        return null;
    }
    $args = [];
    foreach ($call->args as $arg) {
        if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
            return null;
        }
        $args[] = $arg->value;
    }

    return $args;
}

/**
 * @param list<callable(Expr): bool> $shapes one per argument
 */
function is_call(Node $node, string $name, array $shapes = []): bool
{
    if (call_name($node) !== $name) {
        return false;
    }
    $args = plain_args($node);
    if ($args === null || count($args) !== count($shapes)) {
        return false;
    }
    foreach ($shapes as $i => $shape) {
        if (!$shape($args[$i])) {
            return false;
        }
    }

    return true;
}

function is_string_node(Node $node, ?string $pattern = null): bool
{
    return $node instanceof Scalar\String_ && ($pattern === null || preg_match($pattern, $node->value) === 1);
}

function is_const(Node $node, string ...$names): bool
{
    return $node instanceof Expr\ConstFetch && in_array($node->name->toLowerString(), $names, true);
}

function is_variable(Node $node, ?string $name = null): bool
{
    return $node instanceof Expr\Variable && is_string($node->name) && ($name === null || $node->name === $name);
}

// A value PHP computes without calling anything: scalars, constants and
// arrays or operators over them. Interpolated strings are excluded because
// "{$f()}" calls $f.
function is_literal(Node $node): bool
{
    if ($node instanceof Scalar\String_ || $node instanceof Scalar\Int_ || $node instanceof Scalar\Float_
        || $node instanceof Scalar\MagicConst || $node instanceof Expr\ConstFetch) {
        return true;
    }
    if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
        return is_literal($node->expr);
    }
    if ($node instanceof Expr\BinaryOp) {
        return is_literal($node->left) && is_literal($node->right);
    }
    if ($node instanceof Expr\Array_) {
        foreach ($node->items as $item) {
            if ($item === null || $item->byRef || $item->unpack || !is_literal($item->value)
                || ($item->key !== null && !is_literal($item->key))) {
                return false;
            }
        }
        return true;
    }

    return false;
}

// $name or $name[<literal>]...; superglobals are request and session state,
// not scratch variables.
function is_assignable(Node $node): bool
{
    while ($node instanceof Expr\ArrayDimFetch) {
        if ($node->dim !== null && !is_literal($node->dim)) {
            return false;
        }
        $node = $node->var;
    }

    return is_variable($node) && !in_array($node->name, SUPERGLOBALS, true);
}

function expression_of(Stmt $stmt): ?Expr
{
    return $stmt instanceof Stmt\Expression ? $stmt->expr : null;
}

function is_declaration(Stmt $stmt): bool
{
    return $stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\ClassLike;
}

function inert_statement(Stmt $stmt, string $root, string $source): bool
{
    if (is_declaration($stmt) || $stmt instanceof Stmt\Use_ || $stmt instanceof Stmt\GroupUse
        || $stmt instanceof Stmt\Nop) {
        return true;
    }
    if ($stmt instanceof Stmt\Global_) {
        return inert_global($stmt, $root, $source);
    }
    if ($stmt instanceof Stmt\Namespace_) {
        return $stmt->stmts === [] && $stmt->getAttribute('kind') === Stmt\Namespace_::KIND_SEMICOLON;
    }
    if ($stmt instanceof Stmt\Declare_) {
        return $stmt->stmts === null;
    }
    if ($stmt instanceof Stmt\InlineHTML) {
        return trim($stmt->value) === '';
    }
    $expr = expression_of($stmt);
    if ($expr === null) {
        return false;
    }
    if ($expr instanceof Expr\Assign) {
        return is_assignable($expr->var) && is_literal($expr->expr);
    }
    if (call_name($expr) === 'define') {
        $args = plain_args($expr);
        return $args !== null && in_array(count($args), [2, 3], true) && is_string_node($args[0])
            && is_literal($args[1]) && (count($args) === 2 || is_literal($args[2]));
    }
    if (call_name($expr) === 'error_reporting') {
        $args = plain_args($expr);
        return $args !== null && count($args) <= 1 && ($args === [] || is_literal($args[0]));
    }
    if ($expr instanceof Expr\Include_) {
        // Upgrade steps pull in function libraries through $config before
        // declaring their own function; that is still declaration only.
        $target = resolve($expr->expr, $root, $source);
        return $target !== null && inert_file($root, $target);
    }

    return false;
}

/**
 * Variables the nodes may rebind, or ['*' => true] when a variable variable
 * could rebind any of them. Array element writes count, which is stricter
 * than needed but keeps the list simple.
 *
 * @return array<string, true>
 */
function rebound(mixed $nodes, bool $declarations): array
{
    $names = [];
    foreach (walk($nodes, $declarations) as $node) {
        if ($node instanceof Expr\Variable && !is_string($node->name)) {
            return ['*' => true];
        }
        $targets = match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignRef, $node instanceof Expr\AssignOp => [$node->var],
            $node instanceof Stmt\Foreach_ => [$node->valueVar, $node->keyVar],
            $node instanceof Stmt\Global_, $node instanceof Stmt\Unset_ => $node->vars,
            $node instanceof Stmt\Static_ => array_map(fn(Node\StaticVar $v) => $v->var, $node->vars),
            $node instanceof Stmt\Catch_ => [$node->var],
            $node instanceof Expr\ClosureUse && $node->byRef => [$node->var],
            default => [],
        };
        foreach (walk($targets, $declarations) as $inner) {
            if (is_variable($inner)) {
                $names[$inner->name] = true;
            }
        }
    }

    return $names;
}

/**
 * At the top level of a requested page global changes nothing, but in a file
 * included from a function it binds the name to the caller's global. The
 * classifier credits inert and preamble statements without review as if
 * their writes were local scratch, and reads the auth.php flags as the
 * page's own, so a global naming either is not inert. Writes elsewhere run
 * behind a gate or in code the classifier already refuses or pins.
 */
function inert_global(Stmt\Global_ $stmt, string $root, string $source): bool
{
    $others = array_filter(program($root, $source) ?? [], fn(Stmt $s) => !$s instanceof Stmt\Global_
        && (inert_statement($s, $root, $source) || preamble_statement($s)));
    $written = rebound($others, false) + array_fill_keys(['guest_account', 'auth_json', 'auth_text'], true);
    foreach ($stmt->vars as $var) {
        if (!is_variable($var) || isset($written['*'])
            || (isset($written[$var->name]) && !array_key_exists($var->name, REVIEWED_GLOBALS[$source] ?? []))) {
            return false;
        }
    }

    return true;
}

function inert_file(string $root, string $path): bool
{
    static $cache = [];
    $key = $root . '/' . $path;
    if (!array_key_exists($key, $cache)) {
        // A file that includes itself is not proven inert by the recursion.
        $cache[$key] = false;
        $stmts = program($root, $path);
        $cache[$key] = $stmts !== null && inert_statements($stmts, $root, $path);
    }

    return $cache[$key];
}

/**
 * @param list<Stmt> $stmts
 */
function inert_statements(array $stmts, string $root, string $source): bool
{
    foreach ($stmts as $stmt) {
        if (!inert_statement($stmt, $root, $source)) {
            return false;
        }
    }

    return true;
}

/*
 * Reviewed setup that may precede a gate: output buffering, the working
 * directory, refusals that only exit, the installer's function library, the
 * JSON response flag, and process setup in long-running CLI tools. None of
 * them acts on the request.
 */
function preamble_statement(Stmt $stmt): bool
{
    $expr = expression_of($stmt);
    if ($expr !== null) {
        $dir = fn(Expr $e) => $e instanceof Scalar\MagicConst\Dir
            || ($e instanceof Expr\BinaryOp\Concat && $e->left instanceof Scalar\MagicConst\Dir && is_string_node($e->right));
        $int = fn(Expr $e) => $e instanceof Scalar\Int_;
        $string = fn(Expr $e) => is_string_node($e);
        $setting = fn(Expr $e) => is_string_node($e, '/\A\w+\z/');
        if (is_call($expr, 'ob_start') || is_call($expr, 'chdir', [$dir])
            || is_call($expr, 'set_request_var', [fn(Expr $e) => is_string_node($e, '/\Ajson\z/'), fn(Expr $e) => is_const($e, 'true')])
            || is_call($expr, 'ini_set', [$setting, $string]) || is_call($expr, 'set_time_limit', [$int])) {
            return true;
        }
        // The installer's function library, traced by hand.
        if ($expr instanceof Expr\Include_ && $expr->type === Expr\Include_::TYPE_INCLUDE_ONCE
            && is_string_node($expr->expr, '/\Alib\/functions\.php\z/')) {
            return true;
        }
        if ($expr instanceof Expr\Assign && is_variable($expr->var) && !in_array($expr->var->name, SUPERGLOBALS, true)
            && (is_call($expr->expr, 'gethostname') || is_call($expr->expr, 'ini_get', [$setting]))) {
            return true;
        }
        return false;
    }
    if (!$stmt instanceof Stmt\If_) {
        return false;
    }
    if (is_pcntl_setup($stmt)) {
        return true;
    }
    if ($stmt->elseifs !== [] || $stmt->else !== null || !is_refusal_condition($stmt->cond)) {
        return false;
    }
    // Headers and a status, then exit, and nothing else.
    $body = $stmt->stmts;
    $last = array_pop($body);
    if ($last === null || !(expression_of($last) instanceof Expr\Exit_) || expression_of($last)->expr !== null) {
        return false;
    }
    foreach ($body as $line) {
        $call = expression_of($line);
        if ($call === null || !(is_call($call, 'header', [fn(Expr $e) => is_string_node($e)])
            || is_call($call, 'http_response_code', [fn(Expr $e) => $e instanceof Scalar\Int_]))) {
            return false;
        }
    }

    return true;
}

// Only the request checks the tree uses today:
// ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' and !is_string($_POST['k'] ?? null).
function is_refusal_condition(Expr $cond): bool
{
    $field = fn(Node $n, string $global, string $key) => $n instanceof Expr\BinaryOp\Coalesce
        && $n->left instanceof Expr\ArrayDimFetch && is_variable($n->left->var, $global)
        && $n->left->dim !== null && is_string_node($n->left->dim, $key);
    if ($cond instanceof Expr\BinaryOp\NotIdentical) {
        return $field($cond->left, '_SERVER', '/\AREQUEST_METHOD\z/') && is_string_node($cond->left->right, '/\A\z/')
            && is_string_node($cond->right, '/\A[A-Z]+\z/');
    }

    // !is_string($_POST['k'] ?? null), or a chain such as the CSRF token's
    // $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['k'] ?? $_POST['k2'] ?? null.
    $chain = function (Expr $e) use (&$chain, $field): bool {
        return ($field($e, '_POST', '/\A\w+\z/') || $field($e, '_SERVER', '/\AHTTP_\w+\z/'))
            && (is_const($e->right, 'null') || $chain($e->right));
    };

    return $cond instanceof Expr\BooleanNot && is_call($cond->expr, 'is_string', [$chain]);
}

// if (function_exists('pcntl_async_signals')) { pcntl_async_signals(true); } else { declare(ticks = N); }
function is_pcntl_setup(Stmt\If_ $stmt): bool
{
    if (!is_call($stmt->cond, 'function_exists', [fn(Expr $e) => is_string_node($e, '/\Apcntl_async_signals\z/')])
        || $stmt->elseifs !== [] || $stmt->else === null || count($stmt->stmts) !== 1 || count($stmt->else->stmts) !== 1) {
        return false;
    }
    $call = expression_of($stmt->stmts[0]);
    $declare = $stmt->else->stmts[0];

    return $call !== null && is_call($call, 'pcntl_async_signals', [fn(Expr $e) => is_const($e, 'true')])
        && $declare instanceof Stmt\Declare_ && $declare->stmts === null && count($declare->declares) === 1
        && $declare->declares[0]->key->toLowerString() === 'ticks' && $declare->declares[0]->value instanceof Scalar\Int_;
}

// if (php_sapi_name() !== 'cli') { [http_response_code(N);] exit|die[(literal)]; }
function is_cli_guard(Stmt $stmt): bool
{
    if (!$stmt instanceof Stmt\If_ || $stmt->elseifs !== [] || $stmt->else !== null) {
        return false;
    }
    $cond = $stmt->cond;
    if (!($cond instanceof Expr\BinaryOp\NotIdentical || $cond instanceof Expr\BinaryOp\NotEqual)
        || !is_call($cond->left, 'php_sapi_name') || !is_string_node($cond->right, '/\Acli\z/')) {
        return false;
    }
    $body = $stmt->stmts;
    $last = array_pop($body);
    $exit = $last === null ? null : expression_of($last);
    if (!$exit instanceof Expr\Exit_ || ($exit->expr !== null && !is_literal($exit->expr))) {
        return false;
    }
    if (count($body) === 1) {
        $status = expression_of($body[0]);
        return $status !== null && is_call($status, 'http_response_code', [fn(Expr $e) => $e instanceof Scalar\Int_]);
    }

    return $body === [];
}

/**
 * Resolves a static include expression to a repository path, or null.
 */
function resolve(Expr $expr, string $root, string $source): ?string
{
    $parts = [];
    $flatten = function (Expr $e) use (&$flatten, &$parts): void {
        if ($e instanceof Expr\BinaryOp\Concat) {
            $flatten($e->left);
            $flatten($e->right);
        } else {
            $parts[] = $e;
        }
    };
    $flatten($expr);
    $here = dirname($source) === '.' ? '' : dirname($source);
    $base = null;
    $literal = '';
    foreach ($parts as $part) {
        if ($part instanceof Scalar\String_) {
            $literal .= $part->value;
        } elseif ($part instanceof Scalar\MagicConst\Dir || is_call($part, 'dirname', [fn(Expr $e) => $e instanceof Scalar\MagicConst\File])) {
            $base = $here;
        } elseif (is_call($part, 'dirname', [fn(Expr $e) => $e instanceof Scalar\MagicConst\Dir])) {
            $base = dirname($here) === '.' ? '' : dirname($here);
        } elseif ($part instanceof Expr\ArrayDimFetch && is_variable($part->var, 'config') && $part->dim !== null
            && is_string_node($part->dim) && array_key_exists($part->dim->value, INCLUDE_PREFIXES)) {
            $base = INCLUDE_PREFIXES[$part->dim->value];
        } else {
            return null;
        }
    }
    if ($literal === '') {
        return null;
    }
    // A relative path is tried against the document root first, where
    // pages run, then the including file's directory.
    $candidates = $base !== null ? [$base] : ['', $here];
    foreach ($candidates as $i => $start) {
        $stack = [];
        foreach (explode('/', $start . '/' . $literal) as $segment) {
            if ($segment === '..') {
                array_pop($stack);
            } elseif ($segment !== '' && $segment !== '.') {
                $stack[] = $segment;
            }
        }
        $path = implode('/', $stack);
        if (is_file($root . '/' . $path) || $i === count($candidates) - 1) {
            return $path;
        }
    }

    return null;
}

/**
 * @param list<string> $files
 * @return array<string, list<string>>
 */
function includers(string $root, array $files): array
{
    $found = [];
    foreach ($files as $path) {
        if (preg_match('#\A(?:tests|include/vendor|docs)/#', $path)) {
            continue;
        }
        $stmts = parse_file($root, $path, false, false);
        foreach ($stmts === null ? [] : walk($stmts) as $node) {
            if ($node instanceof Expr\Include_) {
                $target = resolve($node->expr, $root, $path);
                if ($target !== null && $target !== $path) {
                    $found[$target][$path] = true;
                }
            }
        }
    }

    return array_map(fn(array $by) => array_keys($by), $found);
}

/**
 * The files that declare each named function, keyed by lower-case name.
 *
 * @param list<string> $files
 * @return array<string, list<string>>
 */
function declared_functions(string $root, array $files): array
{
    $found = [];
    foreach ($files as $path) {
        foreach (walk(parse_file($root, $path, true, false) ?? []) as $node) {
            if ($node instanceof Stmt\Function_) {
                $found[strtolower($node->namespacedName?->toString() ?? $node->name->toString())][] = $path;
            }
        }
    }

    return $found;
}

/**
 * The file and every file it includes by a path the generator can resolve,
 * or null when one of them includes a path it cannot.
 *
 * @return list<string>|null
 */
function reached_files(string $root, string $path): ?array
{
    $seen = [$path => true];
    $queue = [$path];
    while ($queue !== []) {
        $current = array_shift($queue);
        foreach (walk(parse_file($root, $current) ?? []) as $node) {
            if (!$node instanceof Expr\Include_) {
                continue;
            }
            $target = resolve($node->expr, $root, $current);
            $reviewed = REVIEWED_INCLUDES[$current] ?? null;
            if ($target === null && !($reviewed !== null && is_variable($node->expr, $reviewed))) {
                return null;
            }
            if ($target !== null && !isset($seen[$target])) {
                $seen[$target] = true;
                $queue[] = $target;
            }
        }
    }

    return array_keys($seen);
}

/**
 * @return array<string, int>
 */
function realm_map(string $root): array
{
    $stmts = parse_file($root, 'include/global_arrays.php');
    if ($stmts === null) {
        fail('include/global_arrays.php does not parse');
    }
    $arrays = [];
    foreach (walk($stmts, false) as $node) {
        if ($node instanceof Expr\Assign && is_variable($node->var, 'user_auth_realm_filenames')) {
            $arrays[] = $node->expr;
        }
    }
    if (count($arrays) !== 1 || !$arrays[0] instanceof Expr\Array_) {
        fail('$user_auth_realm_filenames is not assigned one array literal in include/global_arrays.php');
    }
    $realms = [];
    foreach ($arrays[0]->items as $item) {
        $value = $item?->value;
        $realm = $value instanceof Scalar\Int_ ? $value->value
            : ($value instanceof Expr\UnaryMinus && $value->expr instanceof Scalar\Int_ ? -$value->expr->value : null);
        // Any other element would silently become realm:0.
        if ($item === null || $item->byRef || $item->unpack || $item->key === null || !is_string_node($item->key) || $realm === null) {
            fail('unparsed entry in $user_auth_realm_filenames on line ' . ($item?->getStartLine() ?? '?'));
        }
        $realms[$item->key->value] = $realm;
    }

    return $realms;
}

/**
 * @return list<string>
 */
function auth_early_returns(string $root): array
{
    $pages = [];
    foreach (program($root, 'include/auth.php') ?? [] as $stmt) {
        if ($stmt instanceof Stmt\If_ && $stmt->elseifs === [] && $stmt->else === null
            && $stmt->cond instanceof Expr\BinaryOp\Equal && is_call($stmt->cond->left, 'get_current_page')
            && is_string_node($stmt->cond->right) && count($stmt->stmts) === 1
            && $stmt->stmts[0] instanceof Stmt\Return_ && $stmt->stmts[0]->expr !== null && is_const($stmt->stmts[0]->expr, 'true')) {
            $pages[] = $stmt->cond->right->value;
        }
    }

    return $pages;
}

// The one shape include/auth.php uses to withdraw $guest_account from a page:
// anonymous callers and the guest account itself get the login form there.
const GUEST_REFUSAL = "isset(\$guest_account) && get_current_page() == %s && (empty(\$_SESSION['sess_user_id']) || \$_SESSION['sess_user_id'] == get_guest_account())";

/**
 * Pages include/auth.php refuses to the guest account even though they set
 * $guest_account.
 *
 * @return list<string>
 */
function auth_guest_refusals(string $root): array
{
    $pages = [];
    foreach (walk(program($root, 'include/auth.php') ?? [], false) as $node) {
        if (!$node instanceof Stmt\If_ || $node->elseifs !== [] || $node->else !== null || count($node->stmts) !== 1) {
            continue;
        }
        $unset = $node->stmts[0];
        if (!$unset instanceof Stmt\Unset_ || count($unset->vars) !== 1 || !is_variable($unset->vars[0], 'guest_account')) {
            continue;
        }
        foreach (walk($node->cond) as $page) {
            if (!is_string_node($page)) {
                continue;
            }
            $shape = (new ParserFactory())->createForNewestSupportedVersion()
                ->parse('<?php ' . sprintf(GUEST_REFUSAL, var_export($page->value, true)) . ';');
            if (same_node($node->cond, $shape[0]->expr)) {
                $pages[] = $page->value;
            }
        }
    }

    return $pages;
}

/**
 * True when the statements reach exit, return or throw. At a page's top level
 * each of them ends the request. A break, continue or goto ahead of it, even
 * nested, can leave the block first, so it does not count.
 *
 * @param list<Stmt> $stmts
 */
function exits(array $stmts): bool
{
    foreach ($stmts as $stmt) {
        $expr = expression_of($stmt);
        if ($stmt instanceof Stmt\Return_ || $expr instanceof Expr\Exit_ || $expr instanceof Expr\Throw_) {
            return true;
        }
        foreach (walk($stmt, false) as $node) {
            if ($node instanceof Stmt\Break_ || $node instanceof Stmt\Continue_ || $node instanceof Stmt\Goto_) {
                return false;
            }
        }
    }

    return false;
}

function refusal_if(?Stmt $stmt, Expr $check): bool
{
    return $stmt instanceof Stmt\If_ && $stmt->elseifs === [] && $stmt->else === null
        && same_node($stmt->cond, $check) && exits($stmt->stmts);
}

function admission_if(?Stmt $stmt, Expr $check): bool
{
    return $stmt instanceof Stmt\If_ && $stmt->elseifs === [] && $stmt->else !== null
        && same_node($stmt->cond, $check) && exits($stmt->else->stmts);
}

function guards(Stmt $stmt, Expr $check, string $shape): bool
{
    if ($shape === 'anchor') {
        foreach (walk($stmt, false) as $node) {
            if (same_node($node, $check)) {
                return true;
            }
        }
        return false;
    }
    if ($shape === 'refusal') {
        if (refusal_if($stmt, $check)) {
            return true;
        }
        // Without a default case an unmatched value skips the whole switch,
        // so the guard must open the default and every other case must exit.
        if (!$stmt instanceof Stmt\Switch_) {
            return false;
        }
        $guarded = false;
        foreach ($stmt->cases as $case) {
            $body = array_values(array_filter($case->stmts, fn(Stmt $s) => !$s instanceof Stmt\Nop));
            if ($case->cond === null && refusal_if($body[0] ?? null, $check)) {
                $guarded = true;
            } elseif (!exits($case->stmts)) {
                return false;
            }
        }
        return $guarded;
    }
    if ($shape === 'admission') {
        if (admission_if($stmt, $check)) {
            return true;
        }
        $else = $stmt instanceof Stmt\If_ && $stmt->elseifs === [] && $stmt->else !== null && exits($stmt->stmts)
            ? $stmt->else->stmts : [];
        return $else !== [] && admission_if($else[count($else) - 1], $check);
    }
    fail('unknown self-gated shape ' . $shape);
}

/**
 * @param list<Stmt> $stmts
 * @return array{0: string, 1: string}|null
 */
function self_gated(string $path, array $stmts): ?array
{
    [$gate, $fingerprint, $reason, $shape] = SELF_GATED[$path];
    if ($shape === 'anchor' && $gate !== 'anonymous-allowed') {
        fail($path . ': an anchor proves no gate, so it cannot label ' . $gate);
    }
    $parsed = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $fingerprint . ';');
    $check = $parsed[0]->expr;
    foreach ($stmts as $i => $stmt) {
        if (!is_declaration($stmt) && guards($stmt, $check, $shape)) {
            return [$gate, $reason . '; reviewed at ' . digest(array_slice($stmts, 0, $i + 1))];
        }
    }

    return ['unknown', 'self-gated check not found as a ' . $shape . ': ' . $fingerprint];
}

/**
 * @param list<Stmt> $before
 */
function preamble_clean(array $before, string $root, string $path): bool
{
    foreach ($before as $stmt) {
        if (!inert_statement($stmt, $root, $path) && !preamble_statement($stmt)) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, int> $realms
 * @param list<string> $early
 * @param list<string> $guest_refused
 * @param array<string, list<string>> $includers
 * @return array{0: string, 1: string}
 */
function classify(string $root, string $path, array $realms, array $early, array $guest_refused, array $includers, array $functions): array
{
    $stmts = program($root, $path);
    if ($stmts === null) {
        return ['unknown', 'file does not parse'];
    }
    $installer = [
        'install/install.php' => ['realm:26', 'native login/account policy and uncached realm 26 before workflow; CSRF before mutations'],
        'install/background.php' => ['cli-only', 'native CLI guard; reserved installer token and current actor eligibility before execution'],
        'install/installer-bootstrap.php' => ['guarded-fragment', 'direct requests return 404 before includes; only authenticated installer or trusted CLI bootstrap defines the capability'],
    ];
    if (isset($installer[$path])) {
        $review = installer_authentication_review($root);
        if ($review === null || ($realms['install.php'] ?? 0) !== 26) {
            return ['unknown', 'native installer authentication handoff changed or is incomplete'];
        }
        return [$installer[$path][0], $installer[$path][1] . '; reviewed at ' . $review];
    }
    if (array_key_exists($path, UNGATED)) {
        return ['ungated', UNGATED[$path]];
    }
    if (array_key_exists($path, SELF_GATED)) {
        return self_gated($path, $stmts);
    }

    $before = [];
    foreach ($stmts as $stmt) {
        if (is_declaration($stmt)) {
            continue;
        }
        $kind = null;
        foreach (walk($stmt) as $node) {
            if ($node instanceof Expr\Include_) {
                $target = resolve($node->expr, $root, $path);
                if ($target !== null) {
                    $kind ??= BOOTSTRAP[$target] ?? null;
                }
            }
        }
        // auth.php is the gate itself; its own bootstrap include starts it.
        if ($path === 'include/auth.php' && $kind === 'global') {
            $kind = 'auth';
        }
        $bare = expression_of($stmt) instanceof Expr\Include_;
        $guard = is_cli_guard($stmt);
        if ($kind === 'cli' || $guard) {
            // Same rule as the auth gate: unconditional, and nothing with an
            // effect ahead of it.
            if ($kind === 'cli' && !$bare) {
                return ['unknown', 'CLI include is not a bare top-level statement'];
            }
            if (!preamble_clean($before, $root, $path)) {
                return ['unknown', 'CLI guard follows statements with effects'];
            }
            return ['cli-only', 'guard: ' . ($guard ? 'php_sapi_name() check' : 'include/cli_check.php')];
        }
        if ($kind === 'auth') {
            if (!$bare) {
                return ['unknown', 'auth include is not a bare top-level statement'];
            }
            if (!preamble_clean($before, $root, $path)) {
                return ['unknown', 'statements with effects run before the auth include'];
            }
            return auth_gate($path, $stmts, $before, $realms, $early, $guest_refused);
        }
        if ($kind === 'symfony') {
            $expr = expression_of($stmt);
            $kernel = $expr instanceof Expr\Assign && is_variable($expr->var) ? $expr->expr : $expr;
            if (!$kernel instanceof Expr\Include_ || !inert_statements($before, $root, $path)) {
                return ['unknown', 'Symfony bootstrap is not the first top-level statement with an effect'];
            }
            foreach (walk($stmts) as $node) {
                if ($node instanceof Scalar\String_ && preg_match('#app\.php(/[\w/.-]+)#', $node->value, $m)) {
                    return ['symfony:forward', 'forwards to app.php' . $m[1]];
                }
            }
            return ['symfony:front-controller', 'Symfony kernel; routes listed as app.php/... rows'];
        }
        if ($kind === 'global') {
            return ['unknown', 'bootstraps include/global.php without a known gate'];
        }
        $before[] = $stmt;
    }

    $active = [];
    foreach ($stmts as $stmt) {
        if (!inert_statement($stmt, $root, $path)) {
            $active[] = $stmt;
        }
    }
    if ($active === []) {
        return ['anonymous-allowed', 'inert: declarations and literal assignments only'];
    }
    if (is_redirect($active)) {
        return ['anonymous-allowed', 'redirect-only'];
    }
    if (array_key_exists($path, $includers)) {
        return fragment($root, $path, $active, $includers[$path], $functions);
    }

    return ['unknown', 'no gate recognised'];
}

/**
 * @param list<Stmt> $stmts
 * @param list<Stmt> $before
 * @param array<string, int> $realms
 * @param list<string> $early
 * @param list<string> $guest_refused
 * @return array{0: string, 1: string}
 */
function auth_gate(string $path, array $stmts, array $before, array $realms, array $early, array $guest_refused): array
{
    // auth.php tests isset($guest_account), so any value but null opts in.
    $guest = false;
    foreach ($before as $stmt) {
        $expr = expression_of($stmt);
        if ($expr instanceof Expr\Assign && is_variable($expr->var, 'guest_account') && !is_const($expr->expr, 'null')) {
            $guest = true;
        }
    }
    $name = basename($path);
    $extras = [];
    if ($guest && in_array($name, $guest_refused, true)) {
        $guest = false;
        $extras[] = 'guest_account withdrawn from anonymous and guest callers';
    } elseif ($guest) {
        $extras[] = 'guest_account';
    }
    foreach (['auth_json', 'auth_text'] as $flag) {
        foreach (walk($stmts, false) as $node) {
            if ($node instanceof Expr\Assign && is_variable($node->var, $flag) && is_const($node->expr, 'true')) {
                $extras[] = $flag;
                break;
            }
        }
    }
    $suffix = $extras === [] ? '' : '; ' . implode(', ', $extras);
    if (in_array($name, $early, true)) {
        return ['anonymous-allowed', 'include/auth.php returns before the session check' . $suffix];
    }
    // With a guest user configured, auth.php admits these pages as that
    // user before it looks up the realm.
    $prefix = $guest ? 'guest-or-' : '';
    $realm = $realms[$name] ?? 0;
    if ($realm === -1) {
        return [$prefix . 'authenticated', 'include/auth.php realm -1' . $suffix];
    }
    if ($realm === 0) {
        return [$prefix . 'realm:0', 'include/auth.php; unmapped page, denied to every account' . $suffix];
    }

    return [$prefix . 'realm:' . $realm, 'include/auth.php' . $suffix];
}

/**
 * @param list<Stmt> $active
 */
function is_redirect(array $active): bool
{
    $header = expression_of($active[0]);
    if (count($active) > 2 || $header === null
        || !is_call($header, 'header', [fn(Expr $e) => is_string_node($e, '/\Alocation\s*:/i')])) {
        return false;
    }
    if (count($active) === 2) {
        $exit = expression_of($active[1]);
        return $exit instanceof Expr\Exit_ && ($exit->expr === null || is_literal($exit->expr));
    }

    return true;
}

// A string or number written in the source, or a concatenation of them.
function literal_text(Expr $expr): bool
{
    if ($expr instanceof Expr\BinaryOp\Concat) {
        return literal_text($expr->left) && literal_text($expr->right);
    }

    return $expr instanceof Scalar\String_ || $expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_;
}

function reviewed_output(string $path, Expr $expr): bool
{
    foreach (REVIEWED_FRAGMENT_OUTPUT[$path] ?? [] as [$snippet]) {
        $parsed = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $snippet . ';');
        if (same_node($expr, $parsed[0]->expr)) {
            return true;
        }
    }

    return false;
}

function reviewed_native_session_facade(string $root): bool
{
    $source = parse_file($root, 'include/session.php');
    $registry = $root . '/src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php';
    return $source !== null && digest($source, true) === '7ce9b27d504eab0eee584a07ff8112fd15250bd5c203391f012088875277804a'
        && is_file($registry) && hash_file('sha256', $registry) === 'e9c0e52a6a4b90858a7dff447ccb904749e2800f8c4220c9080bf33a3c32ec42';
}

function reviewed_call(string $root, string $path, Node $node): bool
{
    // The exact initializer only captures configuration; it performs no I/O.
    if ($path === 'include/session.php' && $node instanceof Expr\FuncCall
        && call_name($node) === 'cacti_db_session_context') {
        $arguments = plain_args($node);
        return reviewed_native_session_facade($root)
            && $arguments !== null && count($arguments) === 1 && $arguments[0] instanceof Expr\Closure;
    }

    foreach (REVIEWED_FRAGMENT_CALLS[$path] ?? [] as [$snippet]) {
        $parsed = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $snippet . ';');
        if (same_node($node, $parsed[0]->expr)) {
            // Bind registration and every deferred callback to the reviewed facade.
            if ($path === 'include/session.php') {
                if (!reviewed_native_session_facade($root)) return false;
            }
            if ($node instanceof Expr\New_) {
                // Named declarations are outside the fragment's active digest.
                // Never bless a future constructor/destructor, inherited code,
                // trait or aliased interface behind this reviewed expression.
                $stmts = parse_file($root, $path);
                if ($path !== 'include/session.php' || $stmts === null) return false;
                foreach ($stmts as $stmt) {
                    if ($stmt instanceof Stmt\Use_ || $stmt instanceof Stmt\GroupUse) return false;
                }
                foreach ($stmts as $stmt) {
                    if (!$stmt instanceof Stmt\Class_ || $stmt->name?->toString() !== 'CactiDatabaseSessionHandler') continue;
                    // Reviewed native delegate signatures and bodies, including
                    // open/read before authentication, are part of admission.
                    return digest([$stmt]) === '23e9048e67e5';
                }
                return false;
            }
            return true;
        }
    }

    return false;
}

/**
 * Calls an expression makes whenever it is evaluated, in evaluation order.
 * Only the left side of a short-circuit operator and the condition of a
 * ternary always run.
 *
 * @return iterable<Expr\FuncCall>
 */
function always_calls(Expr $expr): iterable
{
    if ($expr instanceof Expr\FuncCall) {
        foreach (plain_args($expr) ?? [] as $arg) {
            yield from always_calls($arg);
        }
        yield $expr;
    } elseif ($expr instanceof Expr\BooleanNot || $expr instanceof Expr\Cast || $expr instanceof Expr\UnaryMinus) {
        yield from always_calls($expr->expr);
    } elseif ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\BooleanOr
        || $expr instanceof Expr\BinaryOp\LogicalAnd || $expr instanceof Expr\BinaryOp\LogicalOr
        || $expr instanceof Expr\BinaryOp\Coalesce) {
        yield from always_calls($expr->left);
    } elseif ($expr instanceof Expr\BinaryOp) {
        yield from always_calls($expr->left);
        yield from always_calls($expr->right);
    } elseif ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignOp) {
        yield from always_calls($expr->expr);
    } elseif ($expr instanceof Expr\Ternary) {
        yield from always_calls($expr->cond);
    }
}

/**
 * A fragment is harmless on its own only while nothing at its top level
 * writes, executes, sends or loads code the generator cannot name. The sweep
 * separately checks it emits no content.
 *
 * Every named call must be a reviewed builtin, a reviewed call, or a function
 * declared only in files the fragment does not load. That last kind is
 * undefined on a direct request, so PHP stops there, and a top-level
 * statement that always reaches one ends the review: nothing after it runs.
 *
 * @param list<Stmt> $active
 * @param list<string> $by
 * @param array<string, list<string>> $functions
 * @return array{0: string, 1: string}
 */
function fragment(string $root, string $path, array $active, array $by, array $functions): array
{
    $reviewed = REVIEWED_INCLUDES[$path] ?? null;
    $reached = reached_files($root, $path);
    // A name nothing declares may belong to an extension the classifier
    // lacks, and a dynamic include may load its declaration, so neither stops.
    $stops = fn(string $name) => $reached !== null && ($functions[$name] ?? []) !== []
        && array_intersect($functions[$name], $reached) === [];
    foreach ($active as $stmt) {
        $head = $stmt instanceof Stmt\If_ ? $stmt->cond : ($stmt instanceof Stmt\Expression ? $stmt->expr : null);
        $halts = false;
        foreach ($head === null ? [] : always_calls($head) as $call) {
            $name = call_name($call);
            if ($name !== null && !function_exists($name) && $stops($name)) {
                $halts = true;
                break;
            }
        }
        foreach (walk($halts ? $head : $stmt) as $node) {
            if ($node instanceof Expr\Eval_) {
                return ['unknown', 'fragment calls eval'];
            }
            if ($node instanceof Expr\ShellExec) {
                return ['unknown', 'fragment runs a backtick command'];
            }
            if ($node instanceof Expr\Include_) {
                $target = resolve($node->expr, $root, $path);
                if ($target === null && !($reviewed !== null && is_variable($node->expr, $reviewed))) {
                    return ['unknown', 'fragment includes a path the generator cannot resolve'];
                }
                // The pin covers only this file, so what it loads must be
                // declarations that cannot change behaviour without drift here.
                if ($target !== null && !inert_file($root, $target) && !($halts && $node === $head)) {
                    return ['unknown', 'fragment includes ' . $target . ', whose top level runs code'];
                }
            }
            if ($node instanceof Expr\FuncCall && !$node->name instanceof Name) {
                return ['unknown', 'fragment makes a dynamic function call'];
            }
            // A digest proves only that the output code is unchanged, not that
            // what it prints is safe to show an anonymous caller.
            $printed = match (true) {
                $node instanceof Stmt\Echo_ => $node->exprs,
                $node instanceof Expr\Print_ => [$node->expr],
                $node instanceof Expr\Exit_ && $node->expr !== null && !$node->expr instanceof Scalar\Int_ => [$node->expr],
                default => [],
            };
            foreach ($printed as $expr) {
                if (!literal_text($expr) && !reviewed_output($path, $expr)) {
                    return ['unknown', 'fragment prints a value that is not a literal on line ' . $node->getStartLine()];
                }
            }
            // A method, static call or constructor runs code the name list
            // cannot see, and so does a function handed a callable.
            $object = $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall
                || $node instanceof Expr\StaticCall || $node instanceof Expr\New_;
            $callback = in_array(call_name($node), CALLBACK_CALLS, true);
            if (($object || $callback) && !reviewed_call($root, $path, $node)) {
                return ['unknown', 'fragment makes an unreviewed ' . ($object ? 'object' : 'callback') . ' call on line ' . $node->getStartLine()];
            }
            $name = call_name($node);
            if ($name === null) {
                continue;
            }
            $args = plain_args($node);
            $console = $name === 'fwrite' && $args !== null && $args !== [] && is_const($args[0], 'stderr', 'stdout');
            if (in_array($name, SIDE_EFFECT_CALLS, true) || ($name === 'fwrite' && !$console)
                || array_filter(SIDE_EFFECT_PREFIXES, fn(string $p) => str_starts_with($name, $p)) !== []) {
                return ['unknown', 'fragment has a top-level side effect: ' . $name . '()'];
            }
            if (in_array($name, PURE_CALLS, true) || $console || reviewed_call($root, $path, $node)) {
                continue;
            }
            if (function_exists($name) || !$stops($name)) {
                return ['unknown', 'fragment makes an unreviewed call on line ' . $node->getStartLine() . ': ' . $name . '()'];
            }
        }
        if ($halts) {
            break;
        }
    }
    // A call list cannot prove a fragment harmless, so its top-level code is
    // pinned: any change to it shows up as drift and needs a fresh review.
    sort($by);

    return ['anonymous-allowed', 'fragment without bootstrap, reviewed at ' . digest($active)
        . '; included by ' . implode(', ', array_slice($by, 0, 3))];
}

/*
 * Symfony routes. Each #[Route] is credited only with the IdentityAccess
 * checks its own action reaches: calls in the action body, then the methods
 * it invokes on typed parameters, $this->property services and $this, one
 * class file at a time. A check elsewhere in a used class does not count.
 */

function load_class(string $root, string $name): ?Stmt\ClassLike
{
    static $cache = [];
    $key = $root . '|' . $name;
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = null;
        if (str_starts_with($name, 'Kadupul\\')) {
            $path = 'src/' . str_replace('\\', '/', substr($name, strlen('Kadupul\\'))) . '.php';
            foreach (walk(parse_file($root, $path, true) ?? []) as $node) {
                if ($node instanceof Stmt\ClassLike && $node->namespacedName?->toString() === $name) {
                    $cache[$key] = $node;
                    break;
                }
            }
        }
    }

    return $cache[$key];
}

function type_name(?Node $type): ?string
{
    if ($type instanceof Node\NullableType) {
        $type = $type->type;
    }

    return $type instanceof Name ? $type->toString() : null;
}

/**
 * @return array<string, string> property name => class
 */
function property_types(Stmt\ClassLike $class): array
{
    $types = [];
    foreach ($class->stmts as $member) {
        if ($member instanceof Stmt\Property && type_name($member->type) !== null) {
            foreach ($member->props as $prop) {
                $types[$prop->name->toString()] = type_name($member->type);
            }
        }
        if ($member instanceof Stmt\ClassMethod && $member->name->toLowerString() === '__construct') {
            foreach ($member->params as $param) {
                if ($param->flags !== 0 && is_variable($param->var) && type_name($param->type) !== null) {
                    $types[$param->var->name] = type_name($param->type);
                }
            }
        }
    }

    return $types;
}

function find_method(Stmt\ClassLike $class, string $method): ?Stmt\ClassMethod
{
    foreach ($class->stmts as $member) {
        if ($member instanceof Stmt\ClassMethod && $member->name->toLowerString() === strtolower($method)) {
            return $member;
        }
    }

    return null;
}

/**
 * The class a receiver holds inside one method: $this, a typed parameter or a
 * typed $this->property. $bound gives the class a caller passed for a
 * callable parameter. A parameter the body can rebind has no known class.
 *
 * @param array<string, string> $bound
 * @return Closure(Expr): ?string
 */
function receiver_types(string $root, string $class, Stmt\ClassMethod $method, array $bound = []): Closure
{
    $loaded = load_class($root, $class);
    $properties = $loaded === null ? [] : property_types($loaded);
    $written = rebound($method->stmts ?? [], true);
    $params = [];
    foreach ($method->params as $param) {
        $type = is_variable($param->var) ? (type_name($param->type) ?? $bound[$param->var->name] ?? null) : null;
        if ($type !== null && !$param->byRef && !isset($written[$param->var->name]) && !isset($written['*'])) {
            $params[$param->var->name] = $type;
        }
    }

    return function (Expr $receiver) use ($params, $properties, $class): ?string {
        if (is_variable($receiver, 'this')) {
            return $class;
        }
        if (is_variable($receiver)) {
            return $params[$receiver->name] ?? null;
        }
        if ($receiver instanceof Expr\PropertyFetch && is_variable($receiver->var, 'this') && $receiver->name instanceof Node\Identifier) {
            return $properties[$receiver->name->toString()] ?? null;
        }
        return null;
    };
}

/**
 * @return array{0: string, 1: string}|null class and method a call runs
 */
function call_target(Node $node, Closure $type_of): ?array
{
    if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier) {
        $type = $type_of($node->var);
        return $type === null ? null : [$type, $node->name->toString()];
    }
    if ($node instanceof Expr\FuncCall && $node->name instanceof Expr) {
        // $useCase($criteria) runs the invokable's __invoke.
        $type = $type_of($node->name);
        return $type === null ? null : [$type, '__invoke'];
    }

    return null;
}

function is_access_call(?array $target, string $check): bool
{
    $types = $check === 'canManageDefinitions' ? VDEF_ACCESS_TYPES : ACCESS_TYPES;
    return $target !== null && in_array($target[0], $types, true) && $target[1] === $check;
}

/**
 * True when the expression is consoleActor(), or a call to a method whose
 * whole body returns one, such as the CurrentActor query.
 */
function yields_actor(string $root, Expr $expr, Closure $type_of, int $depth): bool
{
    $target = call_target($expr, $type_of);
    if (is_access_call($target, 'consoleActor')) {
        return true;
    }
    if ($target === null || $depth >= CALL_DEPTH) {
        return false;
    }
    $class = load_class($root, $target[0]);
    $callee = $class === null ? null : find_method($class, $target[1]);
    $body = $callee?->stmts ?? [];

    return count($body) === 1 && $body[0] instanceof Stmt\Return_ && $body[0]->expr !== null
        && yields_actor($root, $body[0]->expr, receiver_types($root, $target[0], $callee), $depth + 1);
}

/**
 * The variable an assignment of the console actor writes, or null.
 */
function actor_assignment(string $root, Stmt $stmt, Closure $type_of): ?string
{
    if (!$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign || !is_variable($stmt->expr->var)) {
        return null;
    }

    return yields_actor($root, $stmt->expr->expr, $type_of, 0) ? $stmt->expr->var->name : null;
}

/**
 * @return list<Expr>
 */
function disjuncts(Expr $cond): array
{
    return $cond instanceof Expr\BinaryOp\BooleanOr ? [...disjuncts($cond->left), ...disjuncts($cond->right)] : [$cond];
}

function is_null_check(Expr $expr, string $var): bool
{
    if ($expr instanceof Expr\BinaryOp\Identical) {
        return (is_variable($expr->left, $var) && is_const($expr->right, 'null'))
            || (is_const($expr->left, 'null') && is_variable($expr->right, $var));
    }

    return ($expr instanceof Expr\BooleanNot && is_variable($expr->expr, $var))
        || is_call($expr, 'is_null', [fn(Expr $arg) => is_variable($arg, $var)]);
}

function is_device_denial(Expr $expr, string $var, Closure $type_of): bool
{
    if (!$expr instanceof Expr\BooleanNot || !$expr->expr instanceof Expr\CallLike) {
        return false;
    }
    $args = plain_args($expr->expr);

    return is_access_call(call_target($expr->expr, $type_of), 'canManageDevices')
        && $args !== null && count($args) === 1 && is_variable($args[0], $var);
}

function is_definition_denial(Expr $expr, string $var, Closure $type_of): bool
{
    if (!$expr instanceof Expr\BooleanNot || !$expr->expr instanceof Expr\CallLike) {
        return false;
    }
    $args = plain_args($expr->expr);
    $actorId = $args[0] ?? null;
    return is_access_call(call_target($expr->expr, $type_of), 'canManageDefinitions')
        && $args !== null && count($args) === 1 && $actorId instanceof Expr\PropertyFetch
        && is_variable($actorId->var, $var) && $actorId->name instanceof Node\Identifier
        && $actorId->name->toString() === 'id';
}

/**
 * The condition of an if with no other branch whose body ends in throw, or in
 * a return $stops accepts, so a true condition stops the action.
 *
 * @param (Closure(?Expr): bool)|null $stops
 */
function refusal_guard(string $root, ?Stmt $stmt, ?Closure $stops, Closure $type_of): ?Expr
{
    if (!$stmt instanceof Stmt\If_ || $stmt->elseifs !== [] || $stmt->else !== null || $stmt->stmts === []) {
        return null;
    }
    // Nothing but the refusal itself may run for the caller being refused.
    $body = $stmt->stmts;
    $last = array_pop($body);
    $refusal = $last instanceof Stmt\Return_ && $stops !== null && $stops($last->expr) ? $last->expr
        : ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Throw_ ? $last->expr->expr : false);

    return $refusal !== false && pure($root, $body, $type_of) && pure($root, $refusal, $type_of) ? $stmt->cond : null;
}

/**
 * Checks that guard everything the method does. consoleActor() counts when
 * its result is assigned at the method's top level, only literal assignments
 * come before it, and the next statement stops on a null actor; a negated
 * canManageDevices() of that variable counts in the same guard or the one
 * right after it. Only the action itself may stop with any return: a return
 * in a callee hands control back to the caller, so there only throw stops,
 * or a return the caller is known to refuse on (see refused_on()).
 *
 * @param list<Stmt> $stmts
 * @param (Closure(?Expr): bool)|null $stops
 * @return array<string, true>
 */
function guarded_checks(string $root, array $stmts, Closure $type_of, ?Closure $stops, ?array &$after = null): array
{
    // Authenticated-only pages have no realm. Recognize this specific contract
    // only when the action immediately refuses its null actor before any effect.
    $first = isset($stmts[0]) ? expression_of($stmts[0]) : null;
    if ($first instanceof Expr\Assign && is_variable($first->var)) {
        $target = call_target($first->expr, $type_of);
        if ($target === ['Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess', 'authenticatedActor']) {
            $guard = refusal_guard($root, $stmts[1] ?? null, $stops, $type_of);
            if ($guard !== null && is_null_check($guard, $first->var->name)) {
                $remaining = guarded_checks($root, array_slice($stmts, 2), $type_of, $stops, $after);

                return ['authenticatedActor' => true] + $remaining;
            }
        }
    }

    $list = array_values($stmts);
    foreach ($list as $i => $stmt) {
        $var = actor_assignment($root, $stmt, $type_of);
        if ($var === null) {
            $expr = expression_of($stmt);
            if ($expr instanceof Expr\Assign && is_variable($expr->var) && is_literal($expr->expr)) {
                continue;
            }
            return [];
        }
        // The null check comes first, so no other disjunct runs before it, and
        // the rest may only check the device grant or compute.
        $guard = refusal_guard($root, $list[$i + 1] ?? null, $stops, $type_of);
        $terms = $guard === null ? [] : disjuncts($guard);
        if ($terms === [] || !is_null_check($terms[0], $var)) {
            return [];
        }
        $after = array_slice($list, $i + 2);
        $checks = ['consoleActor' => true];
        $next = refusal_guard($root, $list[$i + 2] ?? null, $stops, $type_of);
        foreach ([$terms, $next === null ? [] : disjuncts($next)] as $group) {
            $denials = [];
            foreach ($group as $expr) {
                if (is_device_denial($expr, $var, $type_of)) {
                    $denials['canManageDevices'] = true;
                } elseif (is_definition_denial($expr, $var, $type_of)) {
                    $denials['canManageDefinitions'] = true;
                } elseif (!is_null_check($expr, $var) && !pure($root, $expr, $type_of)) {
                    if ($group === $terms) {
                        return [];
                    }
                    $denials = [];
                    break;
                }
            }
            $checks += $denials;
        }
        return $checks;
    }

    return [];
}

/** Admit only the reviewed, sole final installation-signal getter. */
function reviewed_upgrade_signal(string $root): bool
{
    static $cache = [];
    if (array_key_exists($root, $cache)) {
        return $cache[$root];
    }
    $cache[$root] = false;
    foreach ([
        'src/Platform/Contract/InstallationUpgradeRequired.php' => 'd3be0468e515e2dddef3ed1319ad52d1c2bf036c0d4dc3a682d18e2bbefdcf29',
        'src/Platform/Infrastructure/Legacy/ConsoleUpgradeRequired.php' => '593466e65b5551bcedbd76ef28d7a28c01b08215a8cf5190fcae891759e7d5cd',
    ] as $source => $hash) {
        if (!is_file($root . '/' . $source) || hash_file('sha256', $root . '/' . $source) !== $hash) {
            return false;
        }
    }
    $contract = 'Kadupul\\Platform\\Contract\\InstallationUpgradeRequired';
    $expected = 'Kadupul\\Platform\\Infrastructure\\Legacy\\ConsoleUpgradeRequired';
    $directory = new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($directory) as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $source = substr($file->getPathname(), strlen($root) + 1);
        $nodes = parse_file($root, $source, true);
        if ($nodes === null) {
            return false;
        }
        foreach (walk($nodes) as $node) {
            $interfaces = match (true) {
                $node instanceof Stmt\Class_, $node instanceof Stmt\Enum_ => $node->implements,
                $node instanceof Stmt\Interface_ => $node->extends,
                default => [],
            };
            foreach ($interfaces as $interface) {
                if (strcasecmp($interface->toString(), $contract) === 0 && $node->namespacedName?->toString() !== $expected) {
                    return false;
                }
            }
        }
    }
    return $cache[$root] = true;
}

/**
 * True when every node under $nodes only reads, computes or builds a response,
 * so running it ahead of a guard changes nothing. Anything else, including a
 * call to a service the lists above do not name, is not pure.
 */
function pure(string $root, mixed $nodes, Closure $type_of): bool
{
    // Exception and Error declare getMessage() final, so on the variable a
    // catch binds it only reads the exception. Any use of that variable in the
    // catch body other than that call or a property read could rebind it, so
    // then no call there counts.
    $messages = [];
    foreach (walk($nodes, false) as $node) {
        if (!$node instanceof Stmt\Catch_ || $node->var === null || !is_string($node->var->name)) {
            continue;
        }
        $calls = [];
        $receivers = [];
        $upgrade = count($node->types) === 1
            && $node->types[0]->toString() === 'Kadupul\\Platform\\Contract\\InstallationUpgradeRequired'
            && reviewed_upgrade_signal($root);
        foreach (walk($node->stmts, false) as $inner) {
            if ($inner instanceof Expr\MethodCall && is_variable($inner->var, $node->var->name) && $inner->args === []
                && $inner->name instanceof Node\Identifier
                && ($inner->name->toLowerString() === 'getmessage' || $upgrade && $inner->name->toLowerString() === 'location')) {
                $calls[spl_object_id($inner)] = true;
                $receivers[spl_object_id($inner->var)] = true;
            } elseif (($inner instanceof Expr\PropertyFetch || $inner instanceof Expr\NullsafePropertyFetch)
                && is_variable($inner->var, $node->var->name)) {
                $receivers[spl_object_id($inner->var)] = true;
            }
        }
        foreach (walk($node->stmts, false) as $inner) {
            if (is_variable($inner, $node->var->name) && !isset($receivers[spl_object_id($inner)])) {
                continue 2;
            }
        }
        $messages += $calls;
    }
    foreach (walk($nodes, false) as $node) {
        if ($node instanceof Expr\Include_ || $node instanceof Expr\Eval_ || $node instanceof Expr\ShellExec
            || $node instanceof Expr\Exit_ || $node instanceof Expr\Print_ || $node instanceof Stmt\Echo_
            || $node instanceof Stmt\InlineHTML || $node instanceof Node\FunctionLike || $node instanceof Expr\Clone_
            || $node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom || $node instanceof Expr\AssignRef) {
            return false;
        }
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            $var = $node->var;
            while ($var instanceof Expr\ArrayDimFetch) {
                $var = $var->var;
            }
            if (!is_variable($var) || is_variable($var, 'this') || in_array($var->name, SUPERGLOBALS, true)) {
                return false;
            }
        }
        if ($node instanceof Expr\FuncCall && !in_array(call_name($node), PURE_CALLS, true)) {
            return false;
        }
        if ($node instanceof Expr\StaticCall && !($node->class instanceof Name && $node->name instanceof Node\Identifier
            && in_array($node->name->toString(), PURE_STATIC_CALLS[$node->class->toString()] ?? [], true))) {
            return false;
        }
        if ($node instanceof Expr\New_ && !($node->class instanceof Name && pure_new($root, $node->class->toString()))) {
            return false;
        }
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
            && !isset($messages[spl_object_id($node)]) && !pure_method_call($root, $node, $type_of)) {
            return false;
        }
    }

    return true;
}

/**
 * A plain Symfony response, a builtin exception, or a project exception whose
 * constructor only passes pure values to its parent.
 */
function pure_new(string $root, string $class): bool
{
    if (in_array($class, PURE_RESPONSES, true)) {
        return true;
    }
    if (class_exists($class, false) || interface_exists($class, false)) {
        return is_a($class, Throwable::class, true) && (new ReflectionClass($class))->isInternal();
    }
    $loaded = load_class($root, $class);
    if (!$loaded instanceof Stmt\Class_ || $loaded->extends === null || !pure_new($root, $loaded->extends->toString())) {
        return false;
    }
    $constructor = find_method($loaded, '__construct');
    foreach ($constructor?->stmts ?? [] as $stmt) {
        $call = expression_of($stmt);
        if (!$call instanceof Expr\StaticCall || !$call->class instanceof Name || $call->class->toLowerString() !== 'parent'
            || !$call->name instanceof Node\Identifier || $call->name->toLowerString() !== '__construct'
            || !pure($root, $call->getRawArgs(), fn(Expr $e): ?string => null)) {
            return false;
        }
    }

    return true;
}

function pure_method_call(string $root, Expr\MethodCall|Expr\NullsafeMethodCall $call, Closure $type_of): bool
{
    if (!$call->name instanceof Node\Identifier) {
        return false;
    }
    $name = $call->name->toString();
    $target = call_target($call, $type_of);
    if ($target !== null) {
        return in_array($name, PURE_METHODS[$target[0]] ?? [], true)
            || (is_variable($call->var, 'this') && pure_private($root, $target[0], $name));
    }
    // $request->query->all() reads a request bag.
    $bag = $call->var instanceof Expr\PropertyFetch && $call->var->name instanceof Node\Identifier
        && in_array($call->var->name->toString(), ['query', 'request', 'attributes'], true)
        && $type_of($call->var->var) === 'Symfony\Component\HttpFoundation\Request';

    return $bag && in_array($name, ['all', 'get', 'has'], true);
}

/**
 * A private method whose body is pure. $this->name() always runs this class's
 * own private method, so no subclass can replace it. A reference parameter
 * could rebind a caller's receiver, so a method with one is refused.
 */
function pure_private(string $root, string $class, string $name): bool
{
    static $open = [];
    $key = strtolower($root . '|' . $class . '::' . $name);
    $loaded = load_class($root, $class);
    $method = $loaded === null ? null : find_method($loaded, $name);
    if (isset($open[$key]) || $method === null || !$method->isPrivate() || $method->isStatic() || $method->stmts === null
        || array_filter($method->params, fn(Node\Param $p) => $p->byRef) !== []) {
        return false;
    }
    $open[$key] = true;
    try {
        return pure($root, $method->stmts, receiver_types($root, $class, $method));
    } finally {
        unset($open[$key]);
    }
}

/**
 * True when the value is certainly a response: a plain response built here,
 * or a call to a private method of $class whose declared return type is one,
 * which PHP enforces on every return.
 */
function returns_response(string $root, string $class, ?Expr $expr): bool
{
    if ($expr instanceof Expr\New_) {
        return $expr->class instanceof Name && in_array($expr->class->toString(), PURE_RESPONSES, true);
    }
    if ($expr instanceof Expr\Ternary) {
        return $expr->if !== null && returns_response($root, $class, $expr->if) && returns_response($root, $class, $expr->else);
    }
    if (!$expr instanceof Expr\MethodCall || !is_variable($expr->var, 'this') || !$expr->name instanceof Node\Identifier) {
        return false;
    }
    $loaded = load_class($root, $class);
    $method = $loaded === null ? null : find_method($loaded, $expr->name->toString());

    return $method !== null && $method->isPrivate() && !$method->isStatic() && $method->returnType instanceof Name
        && in_array($method->returnType->toString(), PURE_RESPONSES, true);
}

/**
 * True when no return under $nodes leaves before the guard runs, other than
 * one $stops accepts.
 *
 * @param (Closure(?Expr): bool)|null $stops
 */
function stops_on_return(mixed $nodes, ?Closure $stops): bool
{
    foreach (walk($nodes, false) as $node) {
        if ($node instanceof Stmt\Return_ && ($stops === null || !$stops($node->expr))) {
            return false;
        }
    }

    return true;
}

/**
 * The service call a method makes first, when everything that can run before
 * it is pure: the statements ahead of it, the other parts of its statement,
 * its arguments, and the catch blocks of a try it sits in, which run when an
 * earlier statement or the guard throws. Those must also stop the method, or
 * code after the try runs with the refusal swallowed. A return ahead of the
 * call leaves before the guard, so it too must be one $stops accepts.
 *
 * @param list<Stmt> $stmts
 * @param (Closure(?Expr): bool)|null $stops
 * @return array{0: array{0: string, 1: string}, 1: Expr\CallLike}|null the target and the call
 */
function first_service_call(string $root, array $stmts, Closure $type_of, ?Closure $stops): ?array
{
    foreach ($stmts as $stmt) {
        if ($stmt instanceof Stmt\TryCatch) {
            if ($stmt->finally !== null || !pure($root, $stmt->catches, $type_of)) {
                return null;
            }
            $found = first_service_call($root, $stmt->stmts, $type_of, $stops);
            if ($found !== null) {
                foreach ($stmt->catches as $catch) {
                    $last = $catch->stmts === [] ? null : $catch->stmts[count($catch->stmts) - 1];
                    $returns = $last instanceof Stmt\Return_ && $stops !== null && $stops($last->expr);
                    $throws = $last instanceof Stmt\Expression && $last->expr instanceof Expr\Throw_;
                    if (!($returns || $throws) || !stops_on_return($catch->stmts, $stops)) {
                        return null;
                    }
                }
                return $found;
            }
            if (!pure($root, $stmt->stmts, $type_of) || !stops_on_return($stmt, $stops)) {
                return null;
            }
            continue;
        }
        $service = null;
        foreach (walk($stmt, false) as $node) {
            $target = call_target($node, $type_of);
            if ($target !== null && !in_array($target[1], PURE_METHODS[$target[0]] ?? [], true)) {
                $service = [$node, $target];
                break;
            }
        }
        if ($service === null) {
            if (!pure($root, $stmt, $type_of) || !stops_on_return($stmt, $stops)) {
                return null;
            }
            continue;
        }
        // Only a plain call, alone or assigned to a variable, runs
        // unconditionally with nothing but its arguments ahead of it.
        [$node, $target] = $service;
        $expr = $stmt instanceof Stmt\Return_ ? $stmt->expr : expression_of($stmt);
        if ($expr instanceof Expr\Assign && is_variable($expr->var) && !is_variable($expr->var, 'this')) {
            $expr = $expr->expr;
        }
        if ($expr !== $node || !pure($root, $node->getRawArgs(), $type_of)) {
            return null;
        }
        return [$target, $node];
    }

    return null;
}

/**
 * True when the action assigns the call's result at its top level and the
 * very next statement is if ($result instanceof Response) { return $result; }.
 * A helper that answers a refusal by returning a response then stops the
 * action as surely as a throw.
 *
 * @param list<Stmt> $stmts
 */
function refused_on(array $stmts, Expr\CallLike $call): bool
{
    $list = array_values($stmts);
    foreach ($list as $i => $stmt) {
        $assign = expression_of($stmt);
        if (!$assign instanceof Expr\Assign || $assign->expr !== $call || !is_variable($assign->var)) {
            continue;
        }
        $var = $assign->var->name;
        $guard = $list[$i + 1] ?? null;
        $cond = $guard instanceof Stmt\If_ ? $guard->cond : null;

        return $guard instanceof Stmt\If_ && $guard->elseifs === [] && $guard->else === null
            && $cond instanceof Expr\Instanceof_ && is_variable($cond->expr, $var) && $cond->class instanceof Name
            && $cond->class->toString() === 'Symfony\Component\HttpFoundation\Response'
            && count($guard->stmts) === 1 && $guard->stmts[0] instanceof Stmt\Return_
            && $guard->stmts[0]->expr !== null && is_variable($guard->stmts[0]->expr, $var);
    }

    return false;
}

/**
 * @param array<string, true> $seen
 * @param array<string, string> $bound classes the caller passed for callable parameters
 * @param (Closure(?Expr): bool)|null $stops returns the caller refuses on
 * @return array<string, true>
 */
function method_checks(string $root, string $class, Stmt\ClassMethod $method, int $depth, array &$seen, array $bound = [], ?Closure $stops = null): array
{
    $type_of = receiver_types($root, $class, $method, $bound);
    // Any return ends the action itself.
    if ($depth === 0) {
        $stops = fn(?Expr $e): bool => true;
    }
    $after = null;
    $checks = guarded_checks($root, $method->stmts ?? [], $type_of, $stops, $after);
    if (isset($checks['consoleActor']) && !isset($checks['canManageDefinitions']) && $after !== null && $depth < CALL_DEPTH) {
        $feature = first_service_call($root, $after, $type_of, $stops);
        if ($feature !== null && $feature[0] === [VDEF_AUTHORIZATION, 'actor']) {
            $authorization = load_class($root, VDEF_AUTHORIZATION);
            $guard = $authorization === null ? null : find_method($authorization, 'actor');
            if ($guard !== null) {
                $checks += method_checks($root, VDEF_AUTHORIZATION, $guard, $depth + 1, $seen);
            }
        }
    }
    if ($checks !== [] || $depth >= CALL_DEPTH) {
        return $checks;
    }
    // Without its own guard, a method is covered only by the first service it
    // calls, and only when that service guards and nothing but pure code can
    // run ahead of it.
    $found = first_service_call($root, $method->stmts ?? [], $type_of, $stops);
    if ($found === null) {
        return [];
    }
    [$target, $call] = $found;
    if (in_array($target[0], ACCESS_TYPES, true) && $target[1] !== 'consoleActor') {
        return [];
    }
    [$type, $name] = $target;
    $key = strtolower($type . '::' . $name);
    if (isset($seen[$key])) {
        return [];
    }
    $seen[$key] = true;
    $loaded = load_class($root, $type);
    $callee = $loaded === null ? null : find_method($loaded, $name);
    if ($callee === null) {
        return [];
    }
    // A service handed as a callable is the class the caller's variable holds.
    $args = plain_args($call) ?? [];
    $handed = [];
    foreach ($callee->params as $i => $param) {
        $arg = $args[$i] ?? null;
        if ($param->type instanceof Node\Identifier && $param->type->toLowerString() === 'callable'
            && is_variable($param->var) && !$param->variadic && $arg !== null && $type_of($arg) !== null) {
            $handed[$param->var->name] = $type_of($arg);
        }
    }
    // Only the action's own guard ends the request; one level down a
    // returned response would go back to a caller that carries on.
    $nullRefusal = false;
    if ($depth === 0) {
        $statements = array_values($method->stmts ?? []);
        foreach ($statements as $index => $statement) {
            $assignment = expression_of($statement);
            if ($assignment instanceof Expr\Assign && $assignment->expr === $call && is_variable($assignment->var)) {
                $condition = refusal_guard(
                    $root,
                    $statements[$index + 1] ?? null,
                    fn(?Expr $value): bool => returns_response($root, $class, $value),
                    $type_of
                );
                $nullRefusal = $condition !== null && is_null_check($condition, $assignment->var->name);
                break;
            }
        }
    }
    $refuses = $depth === 0 && refused_on($method->stmts ?? [], $call)
        ? fn(?Expr $e): bool => returns_response($root, $type, $e)
        : ($nullRefusal ? fn(?Expr $e): bool => $e instanceof Expr\ConstFetch && $e->name->toLowerString() === 'null' : null);

    return method_checks($root, $type, $callee, $depth + 1, $seen, $handed, $refuses);
}

/** Select only the exact reviewed About authentication implementation. */
function authenticated_access_adapter(string $root): string
{
    $about = $root . '/src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php';
    $services = $root . '/config/services.yaml';
    if (!is_file($about)) {
        if (is_file($services) && str_contains(file_get_contents($services), ABOUT_ACCESS_ADAPTER)) {
            fail('About authentication service binding has no reviewed adapter');
        }
        return SESSION_ADAPTER;
    }
    foreach (ABOUT_AUTHENTICATION_SOURCES as $relative => $hash) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || hash_file('sha256', $path) !== $hash) {
            fail('About authentication handoff is not reviewed: ' . $relative);
        }
    }
    if (glob($root . '/config/services_*.yaml') !== []) {
        fail('About authentication environment service overrides are not reviewed');
    }
    return ABOUT_ACCESS_ADAPTER;
}

// CurrentUser alone is not a gate. Bind these three migrated actions to the
// complete firewall, request reset and native authentication implementation.
const NATIVE_SESSION_FIREWALL_SOURCES = [
    'config/bundles.php' => 'c684769413eaceec2f40fedaf78f57143baa22a65fd203a2b66dff088301a371',
    'config/packages/framework.yaml' => '994eedd1e3edc05ed31c7aff3cf4d503719be5d718d036cb9ca57da12c07e419',
    'config/packages/security.yaml' => '75351886e66ca547dbec490e8fcf2f47afd5bc7f8fe250c8d8bfcc4915499971',
    'config/routes.yaml' => '769caeaa867b184cb918e4a20bf4563b42f0c3115d7bdf4293f48ce27c662eb6',
    'src/Kernel.php' => '10280a34784ffa502f9fe1b1b5fa96d2730618fa9ce3b97848416218b5f504d0',
    'src/IdentityAccess/Application/Query/CurrentActor.php' => '30e90e34b52f2112794ae68c894fc3fb8ff599ff75fe0d49a90727de153f7a73',
    'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php' => 'c7f54cadf0b5b792f6495a557d8ac6d9e0038c3f4e8d54fc8cdf8d59cdfebd76', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Controller/SessionController.php' => '01f99f2bba9cf4d2aae8bf46e92fd42cc9a7f4fd236442898d1910dcfade2c0f',
    'src/Platform/Infrastructure/Symfony/Controller/AboutController.php' => '1d37faf43b29a69b37b2059ff0e593f10784f1b85308a238293ecfe2cddbaac6',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyAboutController.php' => '7085680d76b359c646c97123aa78258117cb28347a7198faba1f86d8d1e93821',
    'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionAuthenticator.php' => 'd65b96677759fb1a70f40e03b858a34396140b7344e554ef841cf7baf1020cc3', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionRoutes.php' => 'c044e289b3e9038efe44f91ae07b001edc0c7222d075d2fcca182d9d40c24a6c',
    'src/IdentityAccess/Infrastructure/Symfony/Security/RequestAuthenticationReset.php' => 'eb8b57257e4f913f9e7da76f9503d293c1776ff5f13d98841eeed525ad386f67', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/SessionIdentity.php' => 'f7d06b84ca9cbac4c0e2cc9ad1dfc700455fc3ed9099f2e248c29ef42ae9316b',
    'src/IdentityAccess/Contract/AccessAttribute.php' => '2f1f311eb007c611f0e9a7bcafec7056ee2d35d0fc9dcbf1ee9138ca5c053e0d', // gitleaks:allow
    'src/IdentityAccess/Contract/SecurityActor.php' => '6ad5ccdbd850352ffc13ef05c62c0a94c4103a6f9e30ccb4b46c4882bd848c56',
    'src/IdentityAccess/Contract/ViewerAccess.php' => '21be53e66df9795c1ca3f4829c859f80c64de929b1c77fd6439df8bdc3be697f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyViewerAccess.php' => 'e963cccee4a7c2c582b955aac21ac416b51179cf12315d900597bb3735fff0dd', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/TokenSecurityActor.php' => '072e0546200c92bf2d3d315970204a33f6c107d08dc7c3ebb22f1ee875aa01dc', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php' => '891ac5c065dfb5ccf94995fd9a65c534ae0169d16f7a55832f58dc01fbf73cc5',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/ExternalLinkVoter.php' => '1db5d6a0c44939c5911bd5f11ff90f775733a24b5e40515de10913930adfe49e',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyHelpController.php' => '73de00f2ec9407cada9afba0b34ef20f1d1cc6cc4cbd09adfd877d6f3cb19e76',
    'src/Platform/Infrastructure/Symfony/LogPage.php' => '2580ea627b8d6dbf30027ad2cb52573584e2862afa64e1a0dd8014bd339fa432',
    'src/Platform/Infrastructure/Symfony/LegacyLogForward.php' => '2ec3e2b54a7ff30b2ed6a08a2d2ec813a898356a71e3a2815f3342637f760aa9',
    'src/Platform/Infrastructure/Symfony/Controller/LogController.php' => '93d94e90acdab1d6d5278dbff0da031945374be041013bb15bc2a6a7bcef5b05',
    'src/Platform/Infrastructure/Symfony/Controller/UserLogController.php' => 'd942b98dcd2dde91187e1f3ecaa30e351817246d7a90e641cad976723a846c7a',
    'src/Platform/Infrastructure/Symfony/Controller/LogPurgeController.php' => '88d2d3c5b974cd701ff487b1f4ecc1426bf59aa702555e11274c155506074f06',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyLogController.php' => 'e11266f70eb1b89010a6141c121104facdeb8ef8caca66941a19b44b2a6a25a5',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyUserLogController.php' => '7d9886448e7eced84e6541927f21eb638f8bead6c17b568dceffea318426ba4f',
    'src/Navigation/Infrastructure/Symfony/Controller/ExternalLinkViewController.php' => '01e16e8276eb2b204549dd5ad6982d5d1ce99377e047aed15a060eabac8f1ed9',
    'src/Navigation/Infrastructure/Symfony/Controller/LegacyExternalLinkViewController.php' => '3e8990e4040013d9d8a54f29b939d8b17d851e183a426283eeae18c5d18e1a86',
];

// Report routes admit through ReportGate::admit(): AuthenticatedAccess, then
// the Security realm voter for realm 21 (admin scope) or 22 (user scope); each
// report is then checked by the resource voter. The gate, voters and their
// adapters are pinned together with the native session firewall, and every
// action must open with the exact admission statements checked below.
const REPORT_GATE_CLASS = 'Kadupul\\Reporting\\Infrastructure\\Symfony\\ReportGate';
const REPORT_GATE_ROUTES = [
    'reporting_reports_admin', 'reporting_reports_user', 'reporting_report_create', 'reporting_report_edit', 'reporting_report_preview',
    'reporting_report_send', 'reporting_report_item_create', 'reporting_report_item_edit', 'reporting_report_item_operation',
    'reporting_report_options', 'reporting_report_action', 'reporting_reports_legacy',
];
const REPORT_GATE_SOURCES = [
    'src/Reporting/Infrastructure/Symfony/ReportGate.php' => 'aed331f053b2fda489a98244cc547eb38c8d9bb78ddb29ee6218c4c6f05636ae',
    'src/Reporting/Domain/ReportScope.php' => '8937c8d24a2a38a3b5cec61e314ed5bbb219196e7ba3dee270ac4d836e5967b3',
    'src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php' => '891ac5c065dfb5ccf94995fd9a65c534ae0169d16f7a55832f58dc01fbf73cc5',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/ResourceAccessVoter.php' => '46ce110398ea602a17de1835e84f527091ef82f9143adf0f2dfd99046573bb6a', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Persistence/DbalRealmAccessChecker.php' => 'ca890ee51dbfc884eecbb2d63b3af3401653abcecf0d0422ca812c6aeb45b230', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyResourceAccess.php' => '31c73647a62089af495b5a28c8050bbf9a770c196352d7ed90165605776090ab', // gitleaks:allow
    'src/IdentityAccess/Domain/AuthRealm.php' => 'ff041c8491635bee43088133c3db52acf9cbb6886318d2faf26cbeb8b4e721c6', // gitleaks:allow
];

function report_gate_reviewed(string $root): bool
{
    foreach (REPORT_GATE_SOURCES + NATIVE_SESSION_FIREWALL_SOURCES as $relative => $hash) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
            return false;
        }
    }
    return glob($root . '/config/services_*.yaml') === [];
}

/** The action opens with $actor = $gate->admit($scope); if ($actor instanceof Response) { return $actor; }. */
function report_gate_admits(Stmt\ClassMethod $method): bool
{
    $gate = false;
    foreach ($method->params as $param) {
        if ($param->var instanceof Expr\Variable && $param->var->name === 'gate') {
            $gate = type_name($param->type) === REPORT_GATE_CLASS;
        }
    }
    [$first, $second] = array_pad($method->stmts ?? [], 2, null);
    $call = $first instanceof Stmt\Expression && $first->expr instanceof Expr\Assign && is_variable($first->expr->var, 'actor') ? $first->expr->expr : null;
    $admits = $call instanceof Expr\MethodCall && is_variable($call->var, 'gate') && $call->name instanceof Node\Identifier
        && $call->name->toString() === 'admit' && count($call->args) === 1 && $call->args[0] instanceof Node\Arg
        && !$call->args[0]->unpack && $call->args[0]->name === null && is_variable($call->args[0]->value, 'scope');
    $returns = $second instanceof Stmt\If_ && $second->elseifs === [] && $second->else === null
        && $second->cond instanceof Expr\Instanceof_ && is_variable($second->cond->expr, 'actor')
        && $second->cond->class instanceof Name && $second->cond->class->toString() === 'Symfony\\Component\\HttpFoundation\\Response'
        && count($second->stmts) === 1 && $second->stmts[0] instanceof Stmt\Return_ && $second->stmts[0]->expr !== null
        && is_variable($second->stmts[0]->expr, 'actor');

    return $gate && $admits && $returns;
}

// This route renders only an in-process native logout presentation object.
const LOGOUT_PRESENTATION_SOURCES = [
    'logout.php' => '865552a0c437764fc8355025ec0bb1f85d98192dbe9a532f7efb823cb4d19fc0',
    'src/Platform/Infrastructure/Symfony/LegacyLogoutPage.php' => 'f04ba795dc6a316cdced97d8d691e7e5f29d94d574f294e9d2e13dd778973178',
    'src/Platform/Infrastructure/Symfony/NativeLogoutPage.php' => '8f52f7476673b9a3c1d3e148274696f5e506875b0b9b146f34dfde216d8977a7',
    'src/Platform/Infrastructure/Symfony/Controller/LogoutMessageController.php' => '20a13f081e47d27cad5832203b3acfcd75930167b2d21a6547ca6f63a9675eba',
    'src/Platform/Infrastructure/Symfony/LegacyPageForwarder.php' => '3d2033c408e114661e8dbb16c584b67e5eb3dfc49224fde9bf9fda2e41a4edaf',
    'src/Platform/Infrastructure/Symfony/ConsoleHomeResponse.php' => '96bbde17e5755f7b5c79ad384da79953f6702d32ad705f320f9a38a95abcfca9',
    'src/Platform/Infrastructure/Symfony/SecurityHeaders.php' => 'a7f7a96445ef2c9eabe5f274a34e6f817a8bf811ea3834ed0d47144085d9e387',
    'templates/platform/logout_message.html.twig' => 'd9fc15148873c0bded05bada3f811a74eb77daf970fc77654a4a155388c43125',
    'include/auth.php' => 'f741e672a88463b8869e07c0638ef81ecf7d87b25172568ceeeb06e7b76e9697', // gitleaks:allow
    'include/global.php' => 'bbce0c6a59b564b833a7bfab01603a59c82ceeb77975c81e115a129ea7eab3b7',
    'include/csrf.php' => '6e8c5d6c9b382a2c897e09c4d38962e4e58a2aa5b50d1229ffdeeb36a7eedd73',
    'src/Platform/Application/Port/RequestForgeryProtection.php' => 'c3f99ca535ea2f9c52d718ce47337cea5a9edc6db80955d1c660b9bae8cbf4b1',
    'src/Platform/Infrastructure/Legacy/LegacyRequestForgeryGuard.php' => '260a539e53d2c490d1adf22f2b78b87ca2fcfbb15747b79c42972821570f26ee',
    'src/Platform/Infrastructure/Symfony/Csrf/SymfonyRequestForgeryProtection.php' => '0d7782b359b446f8c03ec2b7c02d07d482c3fdccf49428c10b460380815bb60d',
    'src/Platform/Infrastructure/Symfony/Csrf/CsrfTokenIds.php' => '682f08fe072fb22a422919a8805f54618574506d7e18e3dff396b44562e2e91f',
    'src/Platform/Infrastructure/Symfony/Csrf/CsrfTokenManagerConfiguration.php' => '494cc5926eff7d2a0ce2da8af7e1f3082be1f58bfe1e4e65108e9ce8490f4cac',
    'lib/auth.php' => 'd388d193368e965cde02bfebf52f63802f3695a41455ee0e4fec1cd719ce9f19', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php' => '86ca5ffef79deb6c0e9c5fb46c917f77e6b90f2bddbe4440238e158b60ec6d61', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalCredentials.php' => '432479473a433f8d56f87ff25d7b5fe371bcbf550c566301a48de2beeb2149dd', // gitleaks:allow
    'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php' => '4ff595b598d8abb098fa79f115510ac3c274f15a51a5cbded312b28307f5200f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php' => '76e0cba5ea72d72d66897b7fbd0eef83d73682fda1ab6bbb695d8801874b1513', // gitleaks:allow
    'src/IdentityAccess/Application/Port/LocalLoginPolicy.php' => '37b743bec5bf6c457ae873d5f3283d886e65415b1ef145d0d8979a0777e08e2b',
    'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php' => '9f81c2c0b7972ba4b9bdb3458640a476d24a7e16068b27ea1ec21549e663e6c9',
    'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php' => 'fc1025255442265c73b4e5ab4dc448fde33575ccbbf5f31b12b1682888da19e9',
    'src/IdentityAccess/Domain/PasswordComplexity.php' => '131e4da11b549f8bafa796f6991775a8cced259b9aa0d475c6bf0782e72c0b82', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php' => 'e0559129d8f98450108b53913cc8fe137b0ef94d0b23f669412a1d66ef89ad1d', // gitleaks:allow
    'src/IdentityAccess/Application/Port/AccountLockoutStatus.php' => '54d4a8d16b5df9320d99752c35e5173e96ceac8500eab86945115809e41c1e32',
    'src/IdentityAccess/Application/Query/IsAccountLocked.php' => 'cdf547461024111a7f55f5613717404f916a53f0c8e613a755f6a764d1492eed',
    'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php' => 'e81e2186bc6ccebf82a2af65a1a15528485a134651ec8c5507a314dfd426f469',
    'include/layout.js' => 'ba6ecd935840fb09401063cf576af7a902020ae2e1e83ef1a405ef56f74ff555',
];

function logout_presentation_reviewed(string $root): bool
{
    foreach (LOGOUT_PRESENTATION_SOURCES as $relative => $hash) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
            return false;
        }
    }
    return true;
}

// A route whose defaults set _native_session to console is authenticated by
// the native session firewall with console admission (CurrentActor, realm 8),
// and its single #[IsGranted('KADUPUL_REALM_<n>')] is decided by RealmVoter.
const IS_GRANTED_ATTRIBUTE = 'Symfony\\Component\\Security\\Http\\Attribute\\IsGranted';
const NATIVE_SESSION_CONSOLE_SOURCES = [
    'src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php' => '891ac5c065dfb5ccf94995fd9a65c534ae0169d16f7a55832f58dc01fbf73cc5',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
    'src/IdentityAccess/Domain/AuthRealm.php' => 'ff041c8491635bee43088133c3db52acf9cbb6886318d2faf26cbeb8b4e721c6', // gitleaks:allow
    'src/IdentityAccess/Application/Port/RealmAccessChecker.php' => 'e33cdb9e4921c70e44afaa874edffa75688e12245e1d6ee46697e8ab622d28e0', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Persistence/DbalRealmAccessChecker.php' => 'ca890ee51dbfc884eecbb2d63b3af3401653abcecf0d0422ca812c6aeb45b230', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionAccessDenied.php' => 'd9cbfad16b78cbf3226687ea60003620008f8b20d51f9771ed8f22fc626c3966', // gitleaks:allow
];

function native_session_console_reviewed(string $root): bool
{
    foreach (NATIVE_SESSION_CONSOLE_SOURCES as $relative => $hash) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
            return false;
        }
    }

    return native_session_firewall_reviewed($root);
}

const NATIVE_SESSION_FIREWALL_ROUTES = [
    'session' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/SessionController.php', '/session'],
    'platform_about' => ['src/Platform/Infrastructure/Symfony/Controller/AboutController.php', '/about'],
    'platform_about_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyAboutController.php', '/about/legacy'],
    'platform_help_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyHelpController.php', '/help/legacy'],
    'platform_logs' => ['src/Platform/Infrastructure/Symfony/Controller/LogController.php', '/logs'],
    'platform_logs_user' => ['src/Platform/Infrastructure/Symfony/Controller/UserLogController.php', '/logs/user'],
    'platform_log_purge' => ['src/Platform/Infrastructure/Symfony/Controller/LogPurgeController.php', '/logs/purge'],
    'platform_logs_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyLogController.php', '/logs/legacy'],
    'platform_logs_user_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyUserLogController.php', '/logs/user/legacy'],
    'navigation_link_view' => ['src/Navigation/Infrastructure/Symfony/Controller/ExternalLinkViewController.php', '/links/{id}/view'],
    'navigation_link_view_legacy' => ['src/Navigation/Infrastructure/Symfony/Controller/LegacyExternalLinkViewController.php', '/links/view/legacy'],
];

// What each reviewed firewall route admits beyond the signed-in account.
// Guest-capable routes accept an established guest session, never create one.
const NATIVE_SESSION_FIREWALL_GRANTS = [
    'platform_help_legacy' => 'signed-in account or established guest session; no realm required',
    'platform_logs' => 'signed-in account or established guest session; RealmVoter realm 18',
    'platform_logs_user' => 'signed-in account or established guest session; RealmVoter realm 18 or 19',
    'platform_log_purge' => 'signed-in account or established guest session; RealmVoter realm 18; CSRF before mutation',
    'platform_logs_legacy' => 'signed-in account or established guest session; RealmVoter realm 18; redirect only',
    'platform_logs_user_legacy' => 'signed-in account or established guest session; RealmVoter realm 18 or 19; redirect only',
    'navigation_link_view' => 'signed-in account or established guest session; ExternalLinkVoter realm 10000 + link id',
    'navigation_link_view_legacy' => 'signed-in account or established guest session; redirect only',
];

// ADR 0015 stage b sign-in firewall. The routes are served only while
// kadupul.security.session_firewall is true (the test environment until
// stage e); the pins cover the authenticator, its gate and the controllers.
const SIGN_IN_FIREWALL_SOURCES = [
    'config/routes/identity_access_security.yaml' => '682fb2f6780c6a41c4aaa3eb9f5a20548f52ce67a1e95f939ed020b5294de3a7', // gitleaks:allow
    'config/services.yaml' => 'f41c55d943e7a7b9803e8756f1144e31d846226521fe3ef8abf91fb7153ed878',
    'config/packages/security.yaml' => '75351886e66ca547dbec490e8fcf2f47afd5bc7f8fe250c8d8bfcc4915499971',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticationGate.php' => '06b8e13b3d0ed844f179d05e2e221b34dac169ecbbed55ccf9ed0de5d74f0674', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/ClientAddress.php' => '7b8f6268253544dfeb1b6dbec0524d8b5fa958ce61345fa623af3e07d1f86921',
    'src/IdentityAccess/Infrastructure/Symfony/Security/LoginPage.php' => '4ca88b46612ad4f7c22be4d03097344fe2f7bd0cf106c9860e4df7632a95f99a',
    'src/IdentityAccess/Infrastructure/Symfony/Security/LoginRedirect.php' => '41ddaeb00b0503770a5aaf0afdb96e623f3ec18bcdfe57b8943002e42929bee8',
    'src/IdentityAccess/Infrastructure/Symfony/Security/LoginThrottlingLimiter.php' => '948c7fbbf9a4861ec806f360153cbf45adf899e05866a23079581c18c6a4b66c',
    'src/IdentityAccess/Infrastructure/Symfony/Security/LoginTimingFloor.php' => '662563dc6c5426310ede9491e1e83d362e311c8887d9b05492cd85aab6d242d1',
    'src/IdentityAccess/Infrastructure/Symfony/Security/LocalLoginAuthenticator.php' => '3a78ad8f86b8ae3dc21fdf9ed17841d0deb46a2f14de923ae010c9bfcec336c6', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/SessionFirewallRoutes.php' => 'b9b1bfe1188296ca1dfb19149465859459492423196dd987d6a488ead75d81c0',
    'src/IdentityAccess/Infrastructure/Symfony/Security/SessionFirewallSession.php' => '98399b281d97b2378db76ac4084a65f202cfbf1d4524a8d9e5a3740afccaa7e0',
    'src/IdentityAccess/Infrastructure/Symfony/Security/Controller/LoginController.php' => 'b9d9192992b5a95fb38dbd8b89abd5003eb2f225b3b79b71c0fc51924482b996',
    'src/IdentityAccess/Infrastructure/Symfony/Security/Controller/LogoutController.php' => '6e9c6973838d0ff003be51c7f0142d65c76e284de0431a5705bb2b9300830e8b',
    'src/IdentityAccess/Infrastructure/Symfony/Security/Controller/PasswordChangeController.php' => 'ad0674c3b4e60afd299799fac737beffbf75f95f450f395e54a536646b6f8850', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/Controller/TwoFactorController.php' => 'af3f608dbf98e85c53dd646740732f3ddbf560e97123389a642afd8457d4235b',
    'src/IdentityAccess/Infrastructure/Symfony/Security/Controller/AccountTwoFactorController.php' => 'f4f28dc4e27534ba141becbba854fea485a530d7ee2310fcd079a4ef0787c61a',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorAuthenticator.php' => '0620aab3a0320c8805cda53ce63b62f5550a3cac1bbb36634dd693f08dadad5f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorPendingToken.php' => 'b1c27968b92a4d40731cb95e3813150603f1b2ccdcbfcc379f42861773013d81', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorPendingVoter.php' => 'a01e9d37e62be5d650cb00353a220966f931704e94d80c24ebe4e67c46f6ced7',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorTrustResolver.php' => '091e28436c0f853329c63e3ee1dcd354b19130f99c73cfd619b4f13f62201f50',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/SessionFirewallEntryPoint.php' => '9ed6ae98432327ba388518d96632d24d9e608d3f84ac23dda72ee2ed1bf7765f',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorPage.php' => '93ba2983bc412cdf0c6e6ccfb89a28258f6748f9272f60e10f621c4485331be4',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/SymfonySecondFactorAttemptLimiter.php' => 'b217b2aa0c02d2a2970e51f0fdcc7ba19066aa03e3cfbf17ba09625e53768c02',
    'src/IdentityAccess/Application/Command/VerifySecondFactor.php' => '732975fad391b396affd9b5870b7795fe071f1d6334874f30a9ab6103d7006b8',
    'config/packages/rate_limiter.yaml' => 'd0271f6937d088a020bf3ad797f87fa4a576c348391ef45fb084ad6998e6426f',
    'src/IdentityAccess/Application/Query/SecondFactorStatus.php' => 'e34d880ca0e24b83e0fc47a1ff62e4994cd239705c83d1fb13708887f02991b5',
    'src/IdentityAccess/Domain/TwoFactor/TwoFactorPolicy.php' => 'e598cd99045f311d17efa089b9cba0270d076be57711e18cadca83bc18c2f3f5',
    'src/IdentityAccess/Infrastructure/Persistence/DbalTwoFactorPolicies.php' => 'e45dfe8317004872de7e6bf2b6980e8bd22ec7bc8af2c1372f5c5ecf980dfbdf',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AccountUser.php' => '5032a82877008a333825ae8cbcde32c8d51cff0bf84d78ee48e0152c2487ecca',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AccountUserProvider.php' => 'f4b04f186f27137d29594a9a6e7e36988f672d5f2bf138b94fc3fcad54386c15',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AccountUserChecker.php' => 'daf2e06654ef2dd7f2903499377dcdc5904dd638255644e6506403d2afce53b5',
    'src/IdentityAccess/Application/Command/ConfirmSecondFactorEnrolment.php' => '25012da791e9dc6114205f0c26e121946c2e8951628fe027bb4a89755dbe3056',
    'src/IdentityAccess/Application/Command/BeginSecondFactorEnrolment.php' => 'c935c3de704c89868bd66fdf05bf32ee2db0ef5d5750157310c046fdd2c3599e',
    'src/IdentityAccess/Domain/TwoFactor/Totp.php' => '6f83f6fa59727bd51954910687c30a240daa439da9dcc99f8b8075f525a798bd',
    'src/IdentityAccess/Domain/TwoFactor/RecoveryCodes.php' => '2c11345eb133d188e625755a421afaa2e16c1bdfc3461427c430fd857360c5ca',
    'src/IdentityAccess/Infrastructure/Persistence/DbalTwoFactorCredentials.php' => 'c4c5c29d304a56c20e59e86b5470bbf9252bc43510eefb526b5f7d98ce360ce1', // gitleaks:allow
    'src/IdentityAccess/Application/Command/RemoveSecondFactor.php' => '8f5d24129fad47f0315f4f876814ab139e286f41114d13b88ae40f2cc2c3df39',
    'src/IdentityAccess/Application/Command/RegenerateRecoveryCodes.php' => 'd80c0bf1ebc86da5226aadab2a62331ce114969f5b5421005cfd085f42dafd01',
    'src/IdentityAccess/Infrastructure/Crypto/SodiumSecretCipher.php' => '28a584099009bbb56d377f068117a2bb4939a2997f8330f755f504a07dce0d32', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Crypto/TwoFactorKeyFile.php' => '02986455d10faa13590ec7a34576b0341029085464ef8561246639c7060b95da',
    'src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorKeyFileFactory.php' => '4c61af146155f7977099c878e600cd74003030dbc1e429318552125e6f826117',
];

/** @var array<string, array{0: string, 1: string, 2: string, 3: string}> */
const SIGN_IN_FIREWALL_ROUTES = [
    'identity_login' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/LoginController.php', '/login', '__invoke',
        'anonymous-allowed: sign-in form; LocalLoginAuthenticator checks CSRF, rate limit and lockout before the password'],
    'identity_logout_confirm' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/LogoutController.php', '/logout/confirm', 'confirm',
        'anonymous-allowed: confirmation form only; no session mutation'],
    'identity_logout' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/LogoutController.php', '/logout', 'logout',
        'Symfony logout listener; CSRF before session invalidation'],
    'identity_password' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/PasswordChangeController.php', '/account/password', '__invoke',
        'signed-in account (IS_AUTHENTICATED_REMEMBERED); CSRF before mutation; no realm required'],
    'identity_two_factor' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/TwoFactorController.php', '/login/two-factor', '__invoke',
        'pending second factor only (PUBLIC_ACCESS rule; authenticator and controller require TwoFactorPendingToken); verify: expiry, session-bound CSRF, attempt limit, lockout; enrol: expiry, CSRF, attempt limit; skip: grace period re-checked; GET in enrol mode stores a pending key'],
    'identity_account_two_factor' => ['src/IdentityAccess/Infrastructure/Symfony/Security/Controller/AccountTwoFactorController.php', '/account/two-factor', '__invoke',
        'signed-in account (IS_AUTHENTICATED_FULLY); session-bound CSRF before mutation; a current code before a change; no realm required'],
];

function sign_in_firewall_reviewed(string $root): bool
{
    foreach (SIGN_IN_FIREWALL_SOURCES as $relative => $hash) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || hash_file('sha256', $path) !== $hash) {
            return false;
        }
    }

    return native_session_firewall_reviewed($root);
}

// Routes decided by Symfony Security voters behind the native session firewall:
// route name => [controller, path, grant, action method]. The firewall is reviewed
// above; these are the reviewed bytes of the controllers, their gate and the voter.
const VOTER_ROUTES = [
    'platform_rrd_cleaner' => ['src/Platform/Infrastructure/Symfony/Controller/RrdCleanerController.php', '/utilities/rrd-cleaner', 'ConsoleAccess realm 8 + realm 15 (voter)', '__invoke'],
    'platform_rrd_cleaner_action' => ['src/Platform/Infrastructure/Symfony/Controller/RrdCleanerActionController.php', '/utilities/rrd-cleaner/actions/{operation}', 'ConsoleAccess realm 8 + realm 15 (voter); CSRF before mutation', '__invoke'],
    'platform_rrd_cleaner_rescan' => ['src/Platform/Infrastructure/Symfony/Controller/RrdCleanerRescanController.php', '/utilities/rrd-cleaner/rescan', 'ConsoleAccess realm 8 + realm 15 (voter); CSRF before mutation', '__invoke'],
    'platform_rrd_cleaner_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyRrdCleanerController.php', '/utilities/rrd-cleaner/legacy', 'ConsoleAccess realm 8 + realm 15 (voter); never mutates', '__invoke'],
    'graphing_spike_removal' => ['src/Graphing/Infrastructure/Symfony/Controller/SpikeRemovalController.php', '/graphing/spike-removal', 'AuthenticatedAccess + realm 1043 (voter) + graph visibility (voter); CSRF before mutation', '__invoke'],
    'graphing_spike_removal_legacy' => ['src/Graphing/Infrastructure/Symfony/Controller/SpikeRemovalController.php', '/graphing/spike-removal/legacy', 'AuthenticatedAccess + realm 1043 (voter) + graph visibility (voter); CSRF before mutation', '__invoke'],
    'platform_template_export' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateExportController.php', '/templates/export', 'ConsoleAccess realm 8 + realm 16 (voter); CSRF before export', '__invoke'],
    'platform_template_export_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyTemplateExchangeController.php', '/templates/export/legacy', 'ConsoleAccess realm 8 + realm 16 (voter); never exports', '__invoke'],
    'platform_template_import' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php', '/templates/import', 'ConsoleAccess realm 8 + realm 17 (voter); CSRF before staging', 'upload'],
    'platform_template_import_confirm' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php', '/templates/import/confirm', 'ConsoleAccess realm 8 + realm 17 (voter); CSRF before mutation', 'confirm'],
    'platform_template_import_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyTemplateExchangeController.php', '/templates/import/legacy', 'ConsoleAccess realm 8 + realm 17 (voter); never mutates', '__invoke'],
    'platform_package_import' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php', '/templates/packages', 'ConsoleAccess realm 8 + realm 17 (voter); CSRF and signature before staging', 'upload'],
    'platform_package_import_confirm' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php', '/templates/packages/confirm', 'ConsoleAccess realm 8 + realm 17 (voter); CSRF before mutation', 'confirm'],
    'platform_package_import_legacy' => ['src/Platform/Infrastructure/Symfony/Controller/LegacyTemplateExchangeController.php', '/templates/packages/legacy', 'ConsoleAccess realm 8 + realm 17 (voter); never mutates', '__invoke'],
    'platform_package_diff' => ['src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php', '/templates/packages/diff', 'ConsoleAccess realm 8 + realm 17 (voter); read-only, own staged upload', 'diff'],
    'account_profile' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/AccountProfileController.php', '/account/profile', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF before mutation', 'edit'],
    'account_profile_reset' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/AccountProfileController.php', '/account/profile/reset', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF before mutation', 'reset'],
    'account_profile_logout_everywhere' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/AccountProfileController.php', '/account/profile/logout-everywhere', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF before session revocation', 'logoutEverywhere'],
    'account_profile_legacy' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/LegacyAccountProfileController.php', '/account/profile/legacy', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF before update_data mutation', '__invoke'],
    'account_api_tokens' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/AccountApiTokenController.php', '/account/api-tokens', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF and current password before mutation', 'tokens'],
    'account_api_token_revoke' => ['src/IdentityAccess/Infrastructure/Symfony/Controller/AccountApiTokenController.php', '/account/api-tokens/{id}/revoke', 'AuthenticatedAccess non-guest + realm 20 (voter); CSRF before mutation, own tokens only', 'revoke'],
];

const VOTER_ROUTE_SOURCES = [
    'src/Platform/Infrastructure/Symfony/RrdCleanerGate.php' => '637628b586ba29d0abf1ff8f0b1f1f9962b07766dc780306804bb614423f480f',
    'src/Platform/Infrastructure/Symfony/Controller/RrdCleanerController.php' => '07e97d08893407cac34143420c775d2dfe2b81bcc204413e6aa8ccd8d0b1e162',
    'src/Platform/Infrastructure/Symfony/Controller/RrdCleanerActionController.php' => 'edd9db011b309675505cd531ddeee2fc93d2a92c2cb08414a10b5cdc87651069',
    'src/Platform/Infrastructure/Symfony/Controller/RrdCleanerRescanController.php' => '90481d213814f188ea7545c01315b8cf3ea59b02deb1274d808a9205eefffbfc',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyRrdCleanerController.php' => 'afb8edf1cad2dfbad964ca323dd25c48c730d9510f817f3e3b48aaff8d51d8c9',
    'src/Graphing/Infrastructure/Symfony/Controller/SpikeRemovalController.php' => '05c9561d7c9ba0f7ed0773e0049251d11e69cf0a1f7478acd2ea6e6a44f5a09a',
    'src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php' => '891ac5c065dfb5ccf94995fd9a65c534ae0169d16f7a55832f58dc01fbf73cc5',
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/ResourceAccessVoter.php' => '46ce110398ea602a17de1835e84f527091ef82f9143adf0f2dfd99046573bb6a', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Legacy/LegacyResourceAccess.php' => '31c73647a62089af495b5a28c8050bbf9a770c196352d7ed90165605776090ab', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/TemplateExchangeGate.php' => 'd207eb3641199b87c3da1d08faec1b503d6d8f08d24efdd14923030be5f9bf8c',
    'src/Platform/Infrastructure/Symfony/Controller/TemplateExportController.php' => '51a06000fbfd7677e50e9cefff0e9ea5fc34f6bb5c930cd04f76f71c4e71837f',
    'src/Platform/Infrastructure/Symfony/Controller/TemplateImportController.php' => '2ac1e93ccdd3f738718bf4342985ce720060c24bb23282838a1958f49b4d3275',
    'src/Platform/Infrastructure/Symfony/Controller/LegacyTemplateExchangeController.php' => '664cdfd91e50ae6cbdbd700bb910a51fc5c0dc8396cd64ecd7ad0568db3bcc86',
    'src/IdentityAccess/Infrastructure/Symfony/Controller/AccountProfileController.php' => 'e0831ad0525feaaf92f1ec0febdecadba68ef3a7d0de56164939f46c344af28c',
    'src/IdentityAccess/Infrastructure/Symfony/Controller/LegacyAccountProfileController.php' => '18b9c5cdfe51e799bc84bd12b31d13a03c4ae1dd523d8c10055e3b2a5a097722',
    'src/IdentityAccess/Infrastructure/Symfony/Controller/AccountApiTokenController.php' => '826105b02996a21f2e5cde3152ffccb73bbd6e5c376bfaa7792fa808098e4c1e', // gitleaks:allow
];

function voter_routes_reviewed(string $root): bool
{
    foreach (VOTER_ROUTE_SOURCES as $relative => $hash) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
            return false;
        }
    }
    return native_session_firewall_reviewed($root);
}

function native_session_firewall_reviewed(string $root): bool
{
    foreach (NATIVE_SESSION_FIREWALL_SOURCES + ABOUT_AUTHENTICATION_SOURCES as $relative => $hash) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || hash_file('sha256', $path) !== $hash) {
            return false;
        }
    }
    // Environment overrides can replace the firewall or its injected policy.
    if (glob($root . '/config/services_*.yaml') !== []) {
        return false;
    }
    foreach (glob($root . '/config/packages/*', GLOB_ONLYDIR) as $directory) {
        foreach (glob($directory . '/security.*') as $override) {
            return false;
        }
    }
    return true;
}

// The tree settings editor, lock, order and bulk actions check the Trees realm and each
// tree's permissions themselves; these keys precede the list page's prefix.
const TREE_ACCESS_SOURCES = [
    'src/Graphing/Infrastructure/Persistence/DbalTreeAccess.php' => '8049558c1e98c23c919fbf1d28ab8d1f399e65a49174774ecadde5aaa1f72664', // gitleaks:allow
    'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
];

// Reviewed list admission includes the route-to-screen-to-realm mapping.
const ADMINISTRATION_LIST_ACCESS_SOURCES = [
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
    'src/Navigation/Application/Query/ViewAdministrationList.php' => '0ade5f27d35fbe6fe590f8fe8f32e54ccf8b489658bf02d82a31cffd4a99d177',
    'src/Navigation/Infrastructure/Symfony/Controller/AdministrationListController.php' => '5bd595a60cba44d1c7d83f4a5a5b0ad2a5347e5ce04292602c68d74965cac331',
];

// Reviewed management route defaults, actor/realm admission and scoped inputs.
const MANAGEMENT_CATALOG_ACCESS_SOURCES = [
    'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php' => '8b94808f21edc4eee06755454b97e88313a6193e5dcd95ff765eb2331a41af9d', // gitleaks:allow
    'src/Navigation/Contract/Management/CatalogScreen.php' => 'e7fbd0f1499fd5430947c67870d278fc71552a41c6d7d311a5a994a55aa549d2',
    'src/Navigation/Application/Query/ViewManagementCatalog.php' => 'b4cedea44bad8fd0aeb4cc17160fbe5c651f41a136360cbfbaae21ce6385582f',
    'src/Navigation/Infrastructure/Symfony/Controller/ManagementCatalogController.php' => 'b34d6c6aae7dc955ac1b25b9b0e68869ccd62a9e21f20d8e0797856335433e1e',
    'src/Navigation/Infrastructure/Symfony/Controller/PersonalReportCatalogController.php' => '39471dce6f92fba80018c87e7325081a03b945071d09c687cc23147c44aac4f6',
];

// Route prefix => feature realm, its access contract, the contract's only
// adapter and the reviewed bytes of the files that decide it. A changed file
// needs a fresh review.
const RELATIONSHIP_ACCESS_SOURCES = [
    'src/Navigation/Infrastructure/Persistence/ParentRelationshipAccess.php' => '5f8cea5579e4b0a18842f324f54565fe2fe0e804d923db97fbde29d2e7d3449d', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
    'src/Navigation/Contract/Relationships/RelationshipScreen.php' => 'd0b154dcf7561058558fef0aa4cbe8f84be5ef0ed720c1a9954ace4177eb4fa1',
    'src/Navigation/Application/Query/ViewRelationships.php' => '121a8185cddef4421c55bc3c935aba7b322b67ecc4d21fe14ac820b570569a96',
    'src/Navigation/Infrastructure/Symfony/Controller/RelationshipController.php' => '52fba10445f01c6127c6e9148c7cebcfb58152563171003ed102e57e98e0dfcd',
];

/** The reviewed grant of every aggregate template editor route: the Aggregate Templates realm, checked before a worker starts. */
const AGGREGATE_TEMPLATE_EDITOR_ACCESS = [
    'label' => 'aggregate template',
    'realm' => 5,
    'contract' => 'Kadupul\\Graphing\\Application\\Port\\AggregateTemplateEditorAccess',
    'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Legacy\\LegacyAggregateTemplateEditorAccess',
    'sources' => [
        'src/Graphing/Infrastructure/Legacy/LegacyAggregateTemplateEditorAccess.php' => 'b3adb387fa4375b5e2f5992efc4bb04601b8e035b311fca22fcfc24c57cf9e93', // gitleaks:allow
        'src/Graphing/Infrastructure/Legacy/LegacyRealmPolicy.php' => 'bd74bee5218d6ada48b3bf8c06149eb834081d57a741e77cadaf51334fb4ee80',
    ],
];

/** The reviewed grant of every graph template editor route: the Graph Templates realm, checked before a worker starts. */
const GRAPH_TEMPLATE_EDITOR_ACCESS = [
    'label' => 'graph template',
    'realm' => 10,
    'contract' => 'Kadupul\\Graphing\\Application\\Port\\GraphTemplateAccess',
    'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalGraphTemplateAccess',
    'sources' => [
        'src/Graphing/Infrastructure/Persistence/DbalGraphTemplateAccess.php' => '614989103804b901195b1c4f82e2364cbf6208abf25e6e1755a84cb39984d13b', // gitleaks:allow
        'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
    ],
];

// Reviewed template routes, required related grants and admission before parsing.
const TEMPLATE_DETAILS_ACCESS_SOURCES = [
    'src/Navigation/Contract/TemplateView.php' => '66f4242cdbe3ed75f78b32193235e95fb53fa238147fa9f10c3a829524b0598e',
    'src/Navigation/Application/Query/ViewTemplateDetails.php' => '2de2eba7e9b8973a7fa7ffeb19d7b6da978f9ac507c002c506044fc6cd48c816',
    'src/Navigation/Infrastructure/Symfony/Controller/TemplateDetailsController.php' => '556f169fcc287c13b6396c2beb76b70425ec32f864007492ee4a80f94ea9925b',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredTemplateDetailsAccess.php' => 'da74a2ed34dba3fc9347aaa11b832b6811b5383ee67652c2948e067dca4b6906', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];

// Reviewed configuration routes and feature grants and admission before parsing.
const CONFIGURATION_DETAILS_ACCESS_SOURCES = [
    'src/Navigation/Contract/ConfigurationView.php' => '71e331a16c10abcb1d4cd31ba959ea040c87cf4fbc20fa691dce95f139c0028c',
    'src/Navigation/Application/Query/ViewConfigurationDetails.php' => '6140cefdbb6ddaab2247740035e7d4eb96ea8967201cb66f561c49351c42d30d',
    'src/Navigation/Infrastructure/Symfony/Controller/ConfigurationDetailsController.php' => '1c6dad8b504122f964db6425994ffc3fb886d0002b1e945f1e00c0222b4b7a8d',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredConfigurationDetailsAccess.php' => '5a0fbe7e48fd86d0145aeaf06808bee2d6d85983756c5ae96e7796e7729a614f', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];


// Reviewed usage routes, required related grants and admission before parsing.
const USAGE_DETAILS_ACCESS_SOURCES = [
    'src/Navigation/Contract/UsageView.php' => 'ede3ee801a98f6403f3c624d160fafed9d94be4c0a566e62cae33045fba780ee',
    'src/Navigation/Application/Query/ViewUsageDetails.php' => 'da8f785bb58bbf4688a370376aa963cef36184dddb6276b9ba0d35006c881b9e',
    'src/Navigation/Infrastructure/Symfony/Controller/UsageDetailsController.php' => 'aa610898ab56ca5eebecaf2821629508ccfe33b9a6da52e21c1dfdcc25a32359',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredUsageDetailsAccess.php' => '1efafea811691c27d8973582ac9c8642edc20a06dd16e953f64e0deabda52eee', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];


// Report/plugin admission includes the owner predicate on both report reads.
const REPORT_PLUGIN_ACCESS_SOURCES = [
    'src/Navigation/Contract/ReportPluginView.php' => 'dedc4aafd83cba672790031fea7492197a3876d70c901d7552c970155b73cd23',
    'src/Navigation/Application/Query/ViewReportPluginDetails.php' => '24a0f5e6989b91433d0f80009a4e65f6b8e7a5c783888e954688068957030d68',
    'src/Navigation/Infrastructure/Symfony/Controller/ReportPluginDetailsController.php' => '8ce5df2e043661d4f8c8cea0d58fcb00ef91a3253aa3663b3d5425966835bac6',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Symfony/Controller/PersonalReportDetailsController.php' => '1455384eb7fd20b2833d378fdf0c17dd91559baab6e40bbcbc0fe040a16666e7',
    'src/Navigation/Infrastructure/Persistence/RequiredReportPluginDetailsAccess.php' => 'af274bf7a67dd553080363025d39d4e7f518c3470869da219da73fa9f0c89e63', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalReportPluginDetails.php' => '74bf569ce1bf5ccc41509c1401bbbb16fe75dc85afd6872e394d263e445e5868',
    'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php' => '8b94808f21edc4eee06755454b97e88313a6193e5dcd95ff765eb2331a41af9d', // gitleaks:allow
    'src/Navigation/Contract/Management/CatalogScreen.php' => 'e7fbd0f1499fd5430947c67870d278fc71552a41c6d7d311a5a994a55aa549d2',
];

// Reviewed operational routes, required related grants and admission before parsing.
const OPERATIONAL_STATUS_ACCESS_SOURCES = [
    'src/Navigation/Contract/OperationalView.php' => 'e08949b39276042f3ea64f5fb2f80314a9f18d1b27b9e42470ee417cad7eb798',
    'src/Navigation/Application/Query/ViewOperationalStatus.php' => '2c1f7ef61462b1907d6aaec8060ff353a22b3a56586e019d75e374171b9babf7',
    'src/Navigation/Infrastructure/Symfony/Controller/OperationalStatusController.php' => '2d1006f7537ff91a3d7452e38f0697125f4940a5fc2754e8314ab2ad35b3e551',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredOperationalStatusAccess.php' => 'fb6cda494fb3fa8db17d4dba14dcb64ef34bdc6ceaa0b2069c1e407c77224ac6', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];


// Account and template references pin their identity/scope-enforcing reader.
const REFERENCE_DETAILS_ACCESS_SOURCES = [
    'src/Navigation/Contract/ReferenceView.php' => '06f67c3447c833cc2b66595a2bcd8059862416c1900dc37629fc50c905eae503',
    'src/Navigation/Application/Query/ViewReferenceDetails.php' => '5cb3b1b61cd2ff1cb04f3c9b58d14a2332bbfbbfbeb0df5c6e853f78cf1af7c9',
    'src/Navigation/Infrastructure/Symfony/Controller/ReferenceDetailsController.php' => '7185b1cfdf21ad085421f4e4b668b7ad6823eff825aad6cc75d351383382d742',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredReferenceDetailsAccess.php' => 'f82aef1868f7c6650d645b0e09504a067ab3efe35c6cd3d9b5ebbf9209573eac', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalReferenceDetails.php' => 'f51a0eabebfd2fc6859b9527f4958cc2008d643289f4009f1bc21c290bb937b2',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php' => '8b94808f21edc4eee06755454b97e88313a6193e5dcd95ff765eb2331a41af9d', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
    'src/Navigation/Contract/Management/CatalogScreen.php' => 'e7fbd0f1499fd5430947c67870d278fc71552a41c6d7d311a5a994a55aa549d2',
];

// Profile dependencies retain the native realm-9 policy through its read contract.
const TEMPLATE_DEPENDENCY_ACCESS_SOURCES = [
    'src/Navigation/Contract/TemplateDependencyView.php' => '90f718c89214eaef16112d5d4b939dfc8b4fb4fe7a091255bc5ad8b265fe46a0',
    'src/Navigation/Application/Query/ViewTemplateDependencies.php' => '57b23454a2039613679a502f67d54f676aa233f94b63c6d2ba31b1f87d9d7cfc',
    'src/Navigation/Infrastructure/Symfony/Controller/TemplateDependenciesController.php' => '953bca63f4b005ca92da6c60db45a884225a7d5ef5406297b5f68b457b146c5a',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredTemplateDependencyAccess.php' => '0bb2d5aac0afbd421b7a3192227c8555069701cf22c808f39da1d8eba68f5d2e', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalTemplateDependencies.php' => 'f6a37a03772211e2531b4e00980c257a22f7682c006d7ab9f3dacf84c2feeb7d',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
    'src/Graphing/Contract/ProfileReadAccess.php' => '78b46605403403a03c8e74c1c63f1b639724ad7ab738a37083ca4069b61fefe7', // gitleaks:allow
    'src/Graphing/Contract/ProfileReadDenied.php' => '893616825a1147ae94b2cda9285a037b2edc3705f0b3a90819a3685d07eccb66',
    'src/Graphing/Infrastructure/Persistence/DbalProfileReadAccess.php' => 'b19c1f4dac0b1112311a14b82d81e364ccad57cf9f2d7b9bc625b3fc7823c0b6', // gitleaks:allow
    'src/Graphing/Application/Port/DataSourceProfileAccess.php' => '01390b890696be0feb6aee49c4960e07e28eb1bd5c9ab655951e49f2a56a8f03', // gitleaks:allow
    'src/Graphing/Infrastructure/Persistence/DbalDataSourceProfileAccess.php' => '72b0cd8c0bd0c85e15c436fa7307065b81ad034e6f0c4f919f94589b62e3d0ca', // gitleaks:allow
    'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
];

const FUNCTION_REFERENCE_ACCESS_SOURCES = [
    'src/Navigation/Contract/FunctionReferenceView.php' => '6b53caec0320d2fcf6a1d3c8b2fa76f86702414a498e81dbb8c1a6e066f636de',
    'src/Navigation/Application/Query/ViewFunctionReferences.php' => '54b6606531a5f0a428fc8193f0b4ba6aa91bbf6a6cfdce893e346485be0ad12e',
    'src/Navigation/Infrastructure/Symfony/Controller/FunctionReferencesController.php' => '06833be5f6f1e1893e50311d4b3c6c36620566b5d18518583b4e9e0a50225fab',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredFunctionReferenceAccess.php' => 'ac002306160d349b36b372da6d9b80a8cc8ad99f78495dade3e39b569fddce0d', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalFunctionReferences.php' => '5f064739d3cd42800f0911df81a5704e513483bce40e01f3594aee16b1faceaa',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
    'src/GraphDefinition/Contract/FunctionReadAccess.php' => '74dea95032293677505111449aca12b1596bd66eb8a800f9700b8a5ca5e072e9', // gitleaks:allow
    'src/GraphDefinition/Contract/FunctionReadDenied.php' => '62354adc34353200088e69daf2788aa17496bda1b8d123b720d50cdc16d53ff6',
    'src/GraphDefinition/Infrastructure/Persistence/DbalFunctionReadAccess.php' => '2ab3b7de66e1e8fab37f36a86f00e34de76d7bd173bea34804424830cd655243', // gitleaks:allow
    'src/GraphDefinition/Application/Port/CdefAccess.php' => 'de93093496b29d2967826dc6dc16b2d240aa45ce6e1c2d2a5616b2c003ce44e9', // gitleaks:allow
    'src/GraphDefinition/Infrastructure/Persistence/DbalCdefAccess.php' => '7644761cd9f0dbc57524b26db6761118575f954a0b29d44a9c73b7c76670f0b7', // gitleaks:allow
];

const COLLECTION_DETAILS_ACCESS_SOURCES = [
    'src/Navigation/Contract/CollectionView.php' => 'c4ff76633ad4d62e0da0dfb619c50d372a82ea7ed7eba71ba6e0f260582795f1',
    'src/Navigation/Application/Query/ViewCollectionDetails.php' => '408d7a591153f383c556bf1dd96c04b0b07cba6b21125408876f53e352ccc89f',
    'src/Navigation/Infrastructure/Symfony/Controller/CollectionDetailsController.php' => '12829a8f74c8390e0c0463586d80ce8aa28274077aa35914263e0af9348ea4d1',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredCollectionDetailsAccess.php' => 'bc37128a377fea57abfee99bb85820119c0c35a38018be8ae0dad29831f687bb', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalCollectionDetails.php' => '4d979eb15347f4fc9b26911fb5316b7315c0681b2648ac07f879c3914bcdcd3f',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];

const GRAPH_PRESENTATION_ACCESS_SOURCES = [
    'src/Navigation/Contract/GraphPresentationView.php' => '35cec57e9659d9858362ef9dd0e62dae474a23124f33269b4cde656d5163e3c8',
    'src/Navigation/Application/Query/ViewGraphPresentation.php' => '1a58564ac3def9f971114f08866a7e907c22696c8ff34ad4bd1d42848eed4563',
    'src/Navigation/Infrastructure/Symfony/Controller/GraphPresentationController.php' => 'fc185f9c23733f0049687502487ecbcf5ef9e6d889ec641ea2e455782d8c016c',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredGraphPresentationAccess.php' => 'de8133c6a094b99155dd757863424db5c21394d47edb86edb66d52140f584787', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalGraphPresentation.php' => 'd2fffe1bf7610c9c844e54d6ec04878cd4a110a94ea8c35047165b22ec98acd7',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];

const QUEUE_INSPECTION_ACCESS_SOURCES = [
    'src/Navigation/Contract/QueueInspectionView.php' => '448c3d62d4a0495f09c16d7e835a5ec95d6614c04bc027e4d29ee341f29539ae',
    'src/Navigation/Application/Query/ViewQueueInspection.php' => '5df061afd3f1dcfb2d5c5185c040f3c7d8532a5636f16e2a2cb1dc9b7cdb99e7',
    'src/Navigation/Infrastructure/Symfony/Controller/QueueInspectionController.php' => 'ade6d7d178cde064e45e15ed12e652bff27d38f22e96ac53e9897e0e641d0985',
    'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php' => '31cdc8e3c0d0009edabee2d8295494dccef7e5d8c56d3ffe5102e323d2be6678',
    'src/Navigation/Infrastructure/Persistence/RequiredQueueInspectionAccess.php' => 'd9b087c7c0d48d14021dc76074e853ba083ee3320346debd5fe142eae742f03f', // gitleaks:allow
    'src/Navigation/Infrastructure/Persistence/DbalQueueInspection.php' => 'c1eb84657775db01d85c947704db4c4b92a405cfdffa954a18da11a062bf589f',
    'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php' => 'c1ed9e7ed681b08f91a74375de11300f9156647e84743a10b303242229b4780f', // gitleaks:allow
    'src/Navigation/Contract/Administration/ListScreen.php' => '639c90ef82e20c52d54eb8fd153bbab712cf63a498ada3e2deeada9ea226fef2',
];

const REVIEWED_FEATURE_ACCESS = [
    '/queue-inspection/collector-polling-cache' => [
        'label' => 'queue inspection',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/queue-inspection/collector-polling-schedules' => [
        'label' => 'queue inspection',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/queue-inspection/collector-pending-samples' => [
        'label' => 'queue inspection',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/queue-inspection/collector-rejected-samples' => [
        'label' => 'queue inspection',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/queue-inspection/collector-boost-backlog' => [
        'label' => 'queue inspection',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/queue-inspection/data-template-polling-cache' => [
        'label' => 'queue inspection',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/queue-inspection/data-template-polling-schedules' => [
        'label' => 'queue inspection',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/queue-inspection/data-template-pending-samples' => [
        'label' => 'queue inspection',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/queue-inspection/data-template-rejected-samples' => [
        'label' => 'queue inspection',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/queue-inspection/data-template-boost-backlog' => [
        'label' => 'queue inspection',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredQueueInspectionAccess',
        'sources' => QUEUE_INSPECTION_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/graph-presentation/graph-scaling' => [
        'label' => 'graph presentation',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/graph-grid' => [
        'label' => 'graph presentation',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/graph-axes' => [
        'label' => 'graph presentation',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/graph-legend' => [
        'label' => 'graph presentation',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/graph-units' => [
        'label' => 'graph presentation',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/aggregate-scaling' => [
        'label' => 'graph presentation',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/aggregate-grid' => [
        'label' => 'graph presentation',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/aggregate-axes' => [
        'label' => 'graph presentation',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/aggregate-legend' => [
        'label' => 'graph presentation',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/graph-presentation/aggregate-units' => [
        'label' => 'graph presentation',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredGraphPresentationAccess',
        'sources' => GRAPH_PRESENTATION_ACCESS_SOURCES,
    ],
    '/collection-references/collector-sites' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [],
    ],
    '/collection-references/collector-device-templates' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [12],
    ],
    '/collection-references/collector-query-assignments' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [13],
    ],
    '/collection-references/collector-data-templates' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [11],
    ],
    '/collection-references/collector-graph-templates' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [10, 5],
    ],
    '/collection-references/collector-reindex-summary' => [
        'label' => 'collection references',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [13, 15],
    ],
    '/collection-references/query-reindex-summary' => [
        'label' => 'collection references',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [3, 15],
    ],
    '/collection-references/tree-automation-rules' => [
        'label' => 'collection references',
        'realm' => 4,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [23],
    ],
    '/collection-references/graph-template-automation-rules' => [
        'label' => 'collection references',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [23, 13],
    ],
    '/collection-references/query-automation-rules' => [
        'label' => 'collection references',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredCollectionDetailsAccess',
        'sources' => COLLECTION_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [23, 10],
    ],
    '/function-references/graph-template-cdefs' => [
        'label' => 'function references',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/graph-template-vdefs' => [
        'label' => 'function references',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/device-template-cdefs' => [
        'label' => 'function references',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/device-template-vdefs' => [
        'label' => 'function references',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/data-template-cdefs' => [
        'label' => 'function references',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/data-template-vdefs' => [
        'label' => 'function references',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/query-cdefs' => [
        'label' => 'function references',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/query-vdefs' => [
        'label' => 'function references',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/aggregate-base-cdefs' => [
        'label' => 'function references',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/function-references/aggregate-override-cdefs' => [
        'label' => 'function references',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredFunctionReferenceAccess',
        'sources' => FUNCTION_REFERENCE_ACCESS_SOURCES,
        'additional_realms' => [10, 14],
        'additional_contracts' => [
            'Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalFunctionReadAccess',
            'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        ],
    ],
    '/template-dependencies/device-template-automation-selectors' => [
        'label' => 'template dependencies',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [23],
    ],
    '/template-dependencies/data-template-profile-settings' => [
        'label' => 'template dependencies',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [9],
        'additional_contracts' => [
            'Kadupul\\Graphing\\Contract\\ProfileReadAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalProfileReadAccess',
            'Kadupul\\Graphing\\Application\\Port\\DataSourceProfileAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataSourceProfileAccess',
        ],
    ],
    '/template-dependencies/data-template-consolidation-functions' => [
        'label' => 'template dependencies',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [9],
        'additional_contracts' => [
            'Kadupul\\Graphing\\Contract\\ProfileReadAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalProfileReadAccess',
            'Kadupul\\Graphing\\Application\\Port\\DataSourceProfileAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataSourceProfileAccess',
        ],
    ],
    '/template-dependencies/data-template-retention' => [
        'label' => 'template dependencies',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [9],
        'additional_contracts' => [
            'Kadupul\\Graphing\\Contract\\ProfileReadAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalProfileReadAccess',
            'Kadupul\\Graphing\\Application\\Port\\DataSourceProfileAccess' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataSourceProfileAccess',
        ],
    ],
    '/template-dependencies/data-template-output-mappings' => [
        'label' => 'template dependencies',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
    ],
    '/template-dependencies/graph-template-query-suggestions' => [
        'label' => 'template dependencies',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [13],
    ],
    '/template-dependencies/graph-template-data-suggestions' => [
        'label' => 'template dependencies',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [13, 11],
    ],
    '/template-dependencies/data-template-query-suggestions' => [
        'label' => 'template dependencies',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [13],
    ],
    '/template-dependencies/device-template-print-formats' => [
        'label' => 'template dependencies',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [10, 5],
    ],
    '/template-dependencies/device-template-source-definitions' => [
        'label' => 'template dependencies',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDependencyAccess',
        'sources' => TEMPLATE_DEPENDENCY_ACCESS_SOURCES,
        'additional_realms' => [10, 11],
    ],

    '/references/domain-directory-settings' => [
        'label' => 'reference details',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
    ],
    '/references/domain-accounts' => [
        'label' => 'reference details',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
    ],
    '/references/user-login-history' => [
        'label' => 'reference details',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/references/user-owned-reports' => [
        'label' => 'reference details',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [21],
    ],
    '/references/data-template-output-fields' => [
        'label' => 'reference details',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
    ],
    '/references/graph-template-colors' => [
        'label' => 'reference details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [5],
    ],
    '/references/graph-template-source-definitions' => [
        'label' => 'reference details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [11],
    ],
    '/references/graph-template-input-bindings' => [
        'label' => 'reference details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
    ],
    '/references/graph-template-print-formats' => [
        'label' => 'reference details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [5],
    ],
    '/references/aggregate-template-color-items' => [
        'label' => 'reference details',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReferenceDetailsAccess',
        'sources' => REFERENCE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [10],
    ],

    '/operations/network-notifications' => [
        'label' => 'operational status',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
    ],
    '/operations/network-last-run' => [
        'label' => 'operational status',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
    ],
    '/operations/network-scan-queue' => [
        'label' => 'operational status',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
    ],
    '/operations/network-processes' => [
        'label' => 'operational status',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
    ],
    '/operations/collector-timings' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/operations/collector-networks' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [23],
    ],
    '/operations/collector-discovery-processes' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [23],
    ],
    '/operations/collector-command-summary' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/operations/collector-polling-statistics' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],
    '/operations/collector-synchronization' => [
        'label' => 'operational status',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredOperationalStatusAccess',
        'sources' => OPERATIONAL_STATUS_ACCESS_SOURCES,
        'additional_realms' => [15],
    ],

    '/report-plugin/report-settings' => [
        'label' => 'report/plugin details',
        'realm' => 21,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/report-schedules' => [
        'label' => 'report/plugin details',
        'realm' => 21,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/report-items' => [
        'label' => 'report/plugin details',
        'realm' => 21,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/my-report-settings' => [
        'label' => 'report/plugin details',
        'realm' => 22,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/my-report-schedules' => [
        'label' => 'report/plugin details',
        'realm' => 22,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/my-report-items' => [
        'label' => 'report/plugin details',
        'realm' => 22,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/plugin-details' => [
        'label' => 'report/plugin details',
        'realm' => 101,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/plugin-hooks' => [
        'label' => 'report/plugin details',
        'realm' => 101,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/plugin-realms' => [
        'label' => 'report/plugin details',
        'realm' => 101,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],
    '/report-plugin/plugin-database-changes' => [
        'label' => 'report/plugin details',
        'realm' => 101,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredReportPluginDetailsAccess',
        'sources' => REPORT_PLUGIN_ACCESS_SOURCES,
    ],

    '/usage/device-template-devices' => [
        'label' => 'usage details',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [3],
    ],
    '/usage/data-template-instances' => [
        'label' => 'usage details',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [3],
    ],
    '/usage/graph-template-instances' => [
        'label' => 'usage details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [5],
    ],
    '/usage/aggregate-template-instances' => [
        'label' => 'usage details',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
    ],
    '/usage/query-devices' => [
        'label' => 'usage details',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [3],
    ],
    '/usage/snmp-option-networks' => [
        'label' => 'usage details',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
    ],
    '/usage/tree-rule-destination' => [
        'label' => 'usage details',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
        'additional_realms' => [4],
    ],
    '/usage/tree-items' => [
        'label' => 'usage details',
        'realm' => 4,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
    ],
    '/usage/collector-devices' => [
        'label' => 'usage details',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
    ],
    '/usage/network-discoveries' => [
        'label' => 'usage details',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredUsageDetailsAccess',
        'sources' => USAGE_DETAILS_ACCESS_SOURCES,
    ],

    '/configuration/device-templates' => [
        'label' => 'stored configuration',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/data-queries' => [
        'label' => 'stored configuration',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/graph-rules' => [
        'label' => 'stored configuration',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/tree-rules' => [
        'label' => 'stored configuration',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/discovery-settings' => [
        'label' => 'stored configuration',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/discovery-schedules' => [
        'label' => 'stored configuration',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/collectors' => [
        'label' => 'stored configuration',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/graph-trees' => [
        'label' => 'stored configuration',
        'realm' => 4,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/authentication-domains' => [
        'label' => 'stored configuration',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],
    '/configuration/notification-receivers' => [
        'label' => 'stored configuration',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredConfigurationDetailsAccess',
        'sources' => CONFIGURATION_DETAILS_ACCESS_SOURCES,
    ],

    '/template-details/data-settings' => [
        'label' => 'template details',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/data-input-fields' => [
        'label' => 'template details',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/data-graph-templates' => [
        'label' => 'template details',
        'realm' => 11,
        'additional_realms' => [10],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/data-query-mappings' => [
        'label' => 'template details',
        'realm' => 11,
        'additional_realms' => [13],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/graph-settings' => [
        'label' => 'template details',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/graph-data-sources' => [
        'label' => 'template details',
        'realm' => 10,
        'additional_realms' => [11],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/graph-query-mappings' => [
        'label' => 'template details',
        'realm' => 10,
        'additional_realms' => [13],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/graph-aggregate-templates' => [
        'label' => 'template details',
        'realm' => 10,
        'additional_realms' => [5],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/aggregate-settings' => [
        'label' => 'template details',
        'realm' => 5,
        'additional_realms' => [10],
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],
    '/template-details/aggregate-graph-settings' => [
        'label' => 'template details',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\RequiredTemplateDetailsAccess',
        'sources' => TEMPLATE_DETAILS_ACCESS_SOURCES,
    ],

    '/management/graph-items' => [
        'label' => 'management catalog',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/graph-data-sources' => [
        'additional_realms' => [3],
        'label' => 'management catalog',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/aggregate-members' => [
        'label' => 'management catalog',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/data-source-definitions' => [
        'label' => 'management catalog',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/data-source-graphs' => [
        'additional_realms' => [5],
        'label' => 'management catalog',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/report-items' => [
        'label' => 'management catalog',
        'realm' => 21,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/my-report-items' => [
        'label' => 'management catalog',
        'realm' => 22,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/tree-items' => [
        'label' => 'management catalog',
        'realm' => 4,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/collector-devices' => [
        'label' => 'management catalog',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/network-devices' => [
        'label' => 'management catalog',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/graph-input-items' => [
        'label' => 'management catalog',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/query-data-sources' => [
        'label' => 'management catalog',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/query-graph-suggestions' => [
        'label' => 'management catalog',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/query-data-suggestions' => [
        'label' => 'management catalog',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/query-device-templates' => [
        'additional_realms' => [12],
        'label' => 'management catalog',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/graph-device-templates' => [
        'additional_realms' => [12],
        'label' => 'management catalog',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/snmp-mibs' => [
        'label' => 'management catalog',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/mib-objects' => [
        'label' => 'management catalog',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/mib-conventions' => [
        'label' => 'management catalog',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/mib-notification-attributes' => [
        'label' => 'management catalog',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/relationships/user-realm-grants' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-display-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-graph-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-time-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-login-options' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-realm-grants' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-display-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-graph-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-time-preferences' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-login-options' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],

    '/relationships/user-group-memberships' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-members' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-graphs-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-devices-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-templates-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/user-trees-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-graphs-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-devices-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-templates-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/group-trees-permissions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],

    '/relationships/device-template-queries' => [
        'label' => 'parent-scoped relationships',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/data-template-definitions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/aggregate-template-items' => [
        'label' => 'parent-scoped relationships',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/snmp-option-entries' => [
        'label' => 'parent-scoped relationships',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/graph-rule-device-criteria' => [
        'label' => 'parent-scoped relationships',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/graph-rule-query-criteria' => [
        'label' => 'parent-scoped relationships',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/tree-rule-device-criteria' => [
        'label' => 'parent-scoped relationships',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/tree-rule-steps' => [
        'label' => 'parent-scoped relationships',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/receiver-subscriptions' => [
        'label' => 'parent-scoped relationships',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],
    '/relationships/receiver-history' => [
        'label' => 'parent-scoped relationships',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\ParentRelationshipAccess',
        'sources' => RELATIONSHIP_ACCESS_SOURCES,
    ],

    '/administration/users' => [
        'label' => 'administration list',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/administration/user-groups' => [
        'label' => 'administration list',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/administration/domains' => [
        'label' => 'administration list',
        'realm' => 1,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // Discovered Device actions, export, purge and the legacy forwarder share the reviewed automation realm check.
    '/automation/discovered-devices/actions' => [
        'label' => 'discovered device',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/discovered-devices/export' => [
        'label' => 'discovered device',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/discovered-devices/purge' => [
        'label' => 'discovered device',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/discovered-devices/legacy' => [
        'label' => 'discovered device',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/discovered-devices' => [
        'label' => 'administration list',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The collector editor, bulk actions and legacy URLs use the reviewed
    // Data Collector realm check; these keys precede the list page's prefix.
    '/data-collection/collectors/actions' => [
        'label' => 'Data Collector',
        'realm' => 3,
        'contract' => 'Kadupul\\Collection\\Application\\Port\\CollectorAccess',
        'adapter' => 'Kadupul\\Collection\\Infrastructure\\Persistence\\DbalCollectorAccess',
        'sources' => [
            'src/Collection/Infrastructure/Persistence/DbalCollectorAccess.php' => 'da779b7f2226068260acb662d31f4b6be48f4cb70f10b4a32c70dda1c6e8b66a', // gitleaks:allow
        ],
    ],
    '/data-collection/collectors/legacy' => [
        'label' => 'Data Collector',
        'realm' => 3,
        'contract' => 'Kadupul\\Collection\\Application\\Port\\CollectorAccess',
        'adapter' => 'Kadupul\\Collection\\Infrastructure\\Persistence\\DbalCollectorAccess',
        'sources' => [
            'src/Collection/Infrastructure/Persistence/DbalCollectorAccess.php' => 'da779b7f2226068260acb662d31f4b6be48f4cb70f10b4a32c70dda1c6e8b66a', // gitleaks:allow
        ],
    ],
    '/data-collection/collectors/timezones' => [
        'label' => 'Data Collector',
        'realm' => 3,
        'contract' => 'Kadupul\\Collection\\Application\\Port\\CollectorAccess',
        'adapter' => 'Kadupul\\Collection\\Infrastructure\\Persistence\\DbalCollectorAccess',
        'sources' => [
            'src/Collection/Infrastructure/Persistence/DbalCollectorAccess.php' => 'da779b7f2226068260acb662d31f4b6be48f4cb70f10b4a32c70dda1c6e8b66a', // gitleaks:allow
        ],
    ],
    '/data-collection/collectors/{id}' => [
        'label' => 'Data Collector',
        'realm' => 3,
        'contract' => 'Kadupul\\Collection\\Application\\Port\\CollectorAccess',
        'adapter' => 'Kadupul\\Collection\\Infrastructure\\Persistence\\DbalCollectorAccess',
        'sources' => [
            'src/Collection/Infrastructure/Persistence/DbalCollectorAccess.php' => 'da779b7f2226068260acb662d31f4b6be48f4cb70f10b4a32c70dda1c6e8b66a', // gitleaks:allow
        ],
    ],
    '/data-collection/collectors' => [
        'label' => 'administration list',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/graphing/trees/new' => [
        'label' => 'tree',
        'realm' => 4,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\TreeAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalTreeAccess',
        'sources' => TREE_ACCESS_SOURCES,
    ],
    '/graphing/trees/{id}' => [
        'label' => 'tree',
        'realm' => 4,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\TreeAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalTreeAccess',
        'sources' => TREE_ACCESS_SOURCES,
    ],
    '/graphing/trees/actions' => [
        'label' => 'tree',
        'realm' => 4,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\TreeAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalTreeAccess',
        'sources' => TREE_ACCESS_SOURCES,
    ],
    '/graphing/trees/sort' => [
        'label' => 'tree',
        'realm' => 4,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\TreeAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalTreeAccess',
        'sources' => TREE_ACCESS_SOURCES,
    ],
    '/graphing/trees' => [
        'label' => 'administration list',
        'realm' => 4,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/utilities/rrd-candidates' => [
        'label' => 'administration list',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/utilities/snmp-objects' => [
        'label' => 'administration list',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/utilities/snmp-notifications' => [
        'label' => 'administration list',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/utilities/login-history' => [
        'label' => 'administration list',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/management/graphs' => [
        'label' => 'management catalog',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/data-sources' => [
        'label' => 'management catalog',
        'realm' => 3,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/aggregate-graphs' => [
        'label' => 'management catalog',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/reports' => [
        'label' => 'management catalog',
        'realm' => 21,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/my-reports' => [
        'label' => 'management catalog',
        'realm' => 22,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/plugins' => [
        'label' => 'management catalog',
        'realm' => 101,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/graph-template-items' => [
        'label' => 'management catalog',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/graph-template-inputs' => [
        'label' => 'management catalog',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/device-template-graphs' => [
        'label' => 'management catalog',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    '/management/data-query-graphs' => [
        'label' => 'management catalog',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalManagementCatalogAccess',
        'sources' => MANAGEMENT_CATALOG_ACCESS_SOURCES,
    ],
    // The aggregate template editor checks the Aggregate Templates realm itself, before the
    // worker that reads or writes starts; these keys precede the list page's prefix,
    // which uses AdministrationListAccess.
    '/templates/aggregates/actions' => AGGREGATE_TEMPLATE_EDITOR_ACCESS,
    '/templates/aggregates/legacy' => AGGREGATE_TEMPLATE_EDITOR_ACCESS,
    '/templates/aggregates/new' => AGGREGATE_TEMPLATE_EDITOR_ACCESS,
    '/templates/aggregates/{id}' => AGGREGATE_TEMPLATE_EDITOR_ACCESS,
    // The graph template editor checks the Graph Templates realm itself, before the worker that reads
    // or writes starts; these keys precede the list page's prefix, which uses AdministrationListAccess.
    '/templates/graphs/actions' => GRAPH_TEMPLATE_EDITOR_ACCESS,
    '/templates/graphs/legacy' => GRAPH_TEMPLATE_EDITOR_ACCESS,
    '/templates/graphs/new' => GRAPH_TEMPLATE_EDITOR_ACCESS,
    '/templates/graphs/{id}' => GRAPH_TEMPLATE_EDITOR_ACCESS,
    // The device template editor checks the Device Templates realm itself, before the
    // worker that reads or writes starts; these keys precede the list page's prefix,
    // which uses AdministrationListAccess.
    '/templates/devices/new' => [
        'label' => 'device template',
        'realm' => 12,
        'contract' => 'Kadupul\\Inventory\\Application\\Port\\DeviceTemplateEditorAccess',
        'adapter' => 'Kadupul\\Inventory\\Infrastructure\\Legacy\\LegacyDeviceTemplateEditorAccess',
        'sources' => [
            'src/Inventory/Infrastructure/Legacy/LegacyDeviceTemplateEditorAccess.php' => '6114f43d54f44fb1bd6ca854bf9e366a501b1a8014a35c3a5942840a39aadc15', // gitleaks:allow
        ],
    ],
    '/templates/devices/actions' => [
        'label' => 'device template',
        'realm' => 12,
        'contract' => 'Kadupul\\Inventory\\Application\\Port\\DeviceTemplateEditorAccess',
        'adapter' => 'Kadupul\\Inventory\\Infrastructure\\Legacy\\LegacyDeviceTemplateEditorAccess',
        'sources' => [
            'src/Inventory/Infrastructure/Legacy/LegacyDeviceTemplateEditorAccess.php' => '6114f43d54f44fb1bd6ca854bf9e366a501b1a8014a35c3a5942840a39aadc15', // gitleaks:allow
        ],
    ],
    '/templates/devices/legacy' => [
        'label' => 'device template',
        'realm' => 12,
        'contract' => 'Kadupul\\Inventory\\Application\\Port\\DeviceTemplateEditorAccess',
        'adapter' => 'Kadupul\\Inventory\\Infrastructure\\Legacy\\LegacyDeviceTemplateEditorAccess',
        'sources' => [
            'src/Inventory/Infrastructure/Legacy/LegacyDeviceTemplateEditorAccess.php' => '6114f43d54f44fb1bd6ca854bf9e366a501b1a8014a35c3a5942840a39aadc15', // gitleaks:allow
        ],
    ],
    '/templates/devices/{id}' => [
        'label' => 'device template',
        'realm' => 12,
        'contract' => 'Kadupul\\Inventory\\Application\\Port\\DeviceTemplateEditorAccess',
        'adapter' => 'Kadupul\\Inventory\\Infrastructure\\Legacy\\LegacyDeviceTemplateEditorAccess',
        'sources' => [
            'src/Inventory/Infrastructure/Legacy/LegacyDeviceTemplateEditorAccess.php' => '6114f43d54f44fb1bd6ca854bf9e366a501b1a8014a35c3a5942840a39aadc15', // gitleaks:allow
        ],
    ],
    '/templates/devices' => [
        'label' => 'administration list',
        'realm' => 12,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/templates/graphs' => [
        'label' => 'administration list',
        'realm' => 10,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/templates/data-sources' => [
        'label' => 'administration list',
        'realm' => 11,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/templates/aggregates' => [
        'label' => 'administration list',
        'realm' => 5,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // data_queries.php's bulk actions, Graph Template associations and legacy
    // forwarder check the Data Queries realm through DbalRealmPolicy; these keys
    // precede the settings editor's {id} key and the list page's prefix.
    '/data-collection/queries/actions' => [
        'label' => 'data query template',
        'realm' => 13,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\DataQueryTemplateAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataQueryTemplateAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Persistence/DbalDataQueryTemplateAccess.php' => 'a7029554e1c0b31632780a2d6299e9ab4bf8fc5b484b08d10ba7bb8d06961fff', // gitleaks:allow
            'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
        ],
    ],
    '/data-collection/queries/legacy' => [
        'label' => 'data query template',
        'realm' => 13,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\DataQueryTemplateAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataQueryTemplateAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Persistence/DbalDataQueryTemplateAccess.php' => 'a7029554e1c0b31632780a2d6299e9ab4bf8fc5b484b08d10ba7bb8d06961fff', // gitleaks:allow
            'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
        ],
    ],
    '/data-collection/queries/{id}/graphs' => [
        'label' => 'data query template',
        'realm' => 13,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\DataQueryTemplateAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataQueryTemplateAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Persistence/DbalDataQueryTemplateAccess.php' => 'a7029554e1c0b31632780a2d6299e9ab4bf8fc5b484b08d10ba7bb8d06961fff', // gitleaks:allow
            'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
        ],
    ],
    // The data query settings editor checks the Data Queries realm through the
    // reviewed data input account rules; these keys precede the list page's prefix,
    // which uses AdministrationListAccess.
    '/data-collection/queries/new' => [
        'label' => 'data query',
        'realm' => 13,
        'contract' => 'Kadupul\\DataInput\\Application\\Port\\DataQueryAccess',
        'adapter' => 'Kadupul\\DataInput\\Infrastructure\\Legacy\\LegacyDataQueryAccess',
        'sources' => [
            'src/DataInput/Infrastructure/Legacy/LegacyDataQueryAccess.php' => '84e4617a6b4cd77bd4c74afb0886ef9f383c0d35fd93d3cf945b6f2c80f75ade', // gitleaks:allow
            'src/DataInput/Infrastructure/Legacy/LegacyDataInputAccess.php' => '3ac88db0a7f8ed02dac857df51805f63ecd30e955b318b9745904de842583d7a', // gitleaks:allow
        ],
    ],
    '/data-collection/queries/{id}' => [
        'label' => 'data query',
        'realm' => 13,
        'contract' => 'Kadupul\\DataInput\\Application\\Port\\DataQueryAccess',
        'adapter' => 'Kadupul\\DataInput\\Infrastructure\\Legacy\\LegacyDataQueryAccess',
        'sources' => [
            'src/DataInput/Infrastructure/Legacy/LegacyDataQueryAccess.php' => '84e4617a6b4cd77bd4c74afb0886ef9f383c0d35fd93d3cf945b6f2c80f75ade', // gitleaks:allow
            'src/DataInput/Infrastructure/Legacy/LegacyDataInputAccess.php' => '3ac88db0a7f8ed02dac857df51805f63ecd30e955b318b9745904de842583d7a', // gitleaks:allow
        ],
    ],
    '/data-collection/queries' => [
        'label' => 'administration list',
        'realm' => 13,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The SNMP Option Set editor, bulk actions and legacy forwarder check the
    // Automation realm themselves; these keys precede the list page's prefix,
    // which uses AdministrationListAccess.
    '/automation/snmp-options/new' => [
        'label' => 'SNMP option set',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/snmp-options/{id}' => [
        'label' => 'SNMP option set',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/snmp-options/actions' => [
        'label' => 'SNMP option set',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/snmp-options/legacy' => [
        'label' => 'SNMP option set',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/snmp-options' => [
        'label' => 'administration list',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The graph rule editor and bulk actions share the reviewed automation realm
    // check; these keys precede the list page's prefix, which uses AdministrationListAccess.
    '/automation/graph-rules/new' => [
        'label' => 'graph rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/graph-rules/{id}' => [
        'label' => 'graph rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/graph-rules/actions' => [
        'label' => 'graph rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/graph-rules' => [
        'label' => 'administration list',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The tree rule editor and bulk actions share the reviewed automation realm
    // check; these keys precede the list page's prefix, which uses AdministrationListAccess.
    '/automation/tree-rules/new' => [
        'label' => 'tree rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/tree-rules/{id}' => [
        'label' => 'tree rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/tree-rules/actions' => [
        'label' => 'tree rule',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/tree-rules' => [
        'label' => 'administration list',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The network editor, bulk actions and legacy forwarder share the reviewed automation realm check; these keys
    // precede the list page's prefix, which uses AdministrationListAccess.
    '/automation/networks/new' => [
        'label' => 'discovery network',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/networks/{id}' => [
        'label' => 'discovery network',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/networks/actions' => [
        'label' => 'discovery network',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/networks/legacy' => [
        'label' => 'discovery network',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/automation/networks' => [
        'label' => 'administration list',
        'realm' => 23,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    // The receiver editor delegates to the reviewed Utilities realm check; these
    // keys precede the list page's prefix, which uses AdministrationListAccess.
    '/utilities/notification-receivers/actions' => [
        'label' => 'notification receiver',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\NotificationReceiverAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalNotificationReceiverAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalNotificationReceiverAccess.php' => '5b2013e9eefbb9159906dcf43a9030dafa674da6ea964f9d9b65365ee4214ee3', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/notification-receivers/legacy' => [
        'label' => 'notification receiver',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\NotificationReceiverAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalNotificationReceiverAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalNotificationReceiverAccess.php' => '5b2013e9eefbb9159906dcf43a9030dafa674da6ea964f9d9b65365ee4214ee3', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/notification-receivers/new' => [
        'label' => 'notification receiver',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\NotificationReceiverAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalNotificationReceiverAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalNotificationReceiverAccess.php' => '5b2013e9eefbb9159906dcf43a9030dafa674da6ea964f9d9b65365ee4214ee3', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/notification-receivers/{id}' => [
        'label' => 'notification receiver',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\NotificationReceiverAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalNotificationReceiverAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalNotificationReceiverAccess.php' => '5b2013e9eefbb9159906dcf43a9030dafa674da6ea964f9d9b65365ee4214ee3', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/notification-receivers' => [
        'label' => 'administration list',
        'realm' => 15,
        'contract' => 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess',
        'adapter' => 'Kadupul\\Navigation\\Infrastructure\\Persistence\\DbalAdministrationListAccess',
        'sources' => ADMINISTRATION_LIST_ACCESS_SOURCES,
    ],
    '/graphing/colors' => [
        'label' => 'palette',
        'realm' => 5,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\PaletteColorAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Legacy\\LegacyPaletteColorAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Legacy/LegacyPaletteColorAccess.php' => '0fe7bd5c36070595b603d474504738a2517d55d9fb99b66084490e81b8cc77e2', // gitleaks:allow
            'src/Graphing/Infrastructure/Legacy/PaletteSql.php' => 'db26907108c0c5904da5da4cea55582f94c68a687aa7a6d3e94f729d9d896f08',

            'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php' => '19ea13ddebfa2b7066c9d0f1efd810ca43e05cd746f6aec3bd359976a1bb3f15',
        ],
    ],
    '/graphing/gprint-presets' => [
        'label' => 'GPRINT',
        'realm' => 5,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\GprintPresetAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Legacy\\LegacyGprintPresetAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Legacy/LegacyGprintPresetAccess.php' => '34959ce1e38e69f655f202edbce56694732de2e300992b40131e841b0806ac16', // gitleaks:allow
            'src/Graphing/Infrastructure/Legacy/GprintPresetSql.php' => 'c50153666b0c3ab89a716523a846a16557635537c5892ddf7855303ced5f291c',

            'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php' => '19ea13ddebfa2b7066c9d0f1efd810ca43e05cd746f6aec3bd359976a1bb3f15',
        ],
    ],
    '/graphing/color-templates' => [
        'label' => 'color template',
        'realm' => 5,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\ColorTemplateAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Legacy\\LegacyColorTemplateAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Legacy/LegacyColorTemplateAccess.php' => 'b2afe992ad9a6202506d42e15f11ab2d7ce500781b98a972be19748ec29781ac', // gitleaks:allow
            'src/Graphing/Infrastructure/Legacy/ColorTemplateSql.php' => '3dd150496d5439c051673de98c99512aff2f41948be084242fde2081643a5f0b',

            'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php' => '19ea13ddebfa2b7066c9d0f1efd810ca43e05cd746f6aec3bd359976a1bb3f15',
        ],
    ],
    // Settings delegate to the reviewed RRD check realm 15 policy.
    '/settings' => [
        'label' => 'settings',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\SettingsAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalSettingsAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalSettingsAccess.php' => '44f6bf650ae70eba3d223dc184f4e8873a5784deb5bf00cb441ac1648c0096b0', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/legacy/settings' => [
        'label' => 'settings',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\SettingsAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalSettingsAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalSettingsAccess.php' => '44f6bf650ae70eba3d223dc184f4e8873a5784deb5bf00cb441ac1648c0096b0', // gitleaks:allow
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    // Plugin Management: RealmVoter realms 8 and 101 before the list or any plugin worker.
    '/plugins' => [
        'label' => 'plugin management',
        'realm' => 101,
        'contract' => 'Kadupul\\Extensions\\Application\\Port\\PluginManagementAccess',
        'adapter' => 'Kadupul\\Extensions\\Infrastructure\\Symfony\\SecurityPluginManagementAccess',
        'sources' => [
            'src/Extensions/Infrastructure/Symfony/SecurityPluginManagementAccess.php' => 'f5655ee0704fe7785d8175d31518db6643423a277ffa58c337b3cad273f3008c', // gitleaks:allow
            'src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php' => '891ac5c065dfb5ccf94995fd9a65c534ae0169d16f7a55832f58dc01fbf73cc5',
            'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
            'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionRoutes.php' => 'c044e289b3e9038efe44f91ae07b001edc0c7222d075d2fcca182d9d40c24a6c',
        ],
    ],
    '/utilities/rrd-check' => [
        'label' => 'RRD check',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\RrdCheckAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalRrdCheckAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/system' => [
        'label' => 'system diagnostics',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\RrdCheckAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalRrdCheckAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/legacy' => [
        'label' => 'System Utilities legacy entry',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\RrdCheckAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalRrdCheckAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities/maintenance' => [
        'label' => 'System Utilities maintenance',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\RrdCheckAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalRrdCheckAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/utilities' => [
        'label' => 'System Utilities menu',
        'realm' => 15,
        'contract' => 'Kadupul\\Platform\\Application\\Port\\RrdCheckAccess',
        'adapter' => 'Kadupul\\Platform\\Infrastructure\\Persistence\\DbalRrdCheckAccess',
        'sources' => [
            'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php' => 'd9be1a87c47f432353144f1507af986723a946cf2ad08ccf2707e152ae70b3ab', // gitleaks:allow
        ],
    ],
    '/graphing/data-source-profiles' => [
        'label' => 'data source profile',
        'realm' => 9,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\DataSourceProfileAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalDataSourceProfileAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Persistence/DbalDataSourceProfileAccess.php' => '72b0cd8c0bd0c85e15c436fa7307065b81ad034e6f0c4f919f94589b62e3d0ca', // gitleaks:allow
            'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
        ],
    ],
    '/graphing/graph-templates' => [
        'label' => 'graph item input',
        'realm' => 10,
        'contract' => 'Kadupul\\Graphing\\Application\\Port\\GraphTemplateAccess',
        'adapter' => 'Kadupul\\Graphing\\Infrastructure\\Persistence\\DbalGraphTemplateAccess',
        'sources' => [
            'src/Graphing/Infrastructure/Persistence/DbalGraphTemplateAccess.php' => '614989103804b901195b1c4f82e2364cbf6208abf25e6e1755a84cb39984d13b', // gitleaks:allow
            'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php' => '8c972a76fe79dedc7a0bade73ffbf6b7db4e0145c2770ab7ac3f47aa6816daed',
        ],
    ],
    '/graph-definitions/cdefs' => [
        'label' => 'CDEF',
        'realm' => 14,
        'contract' => 'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess',
        'adapter' => 'Kadupul\\GraphDefinition\\Infrastructure\\Persistence\\DbalCdefAccess',
        'sources' => [
            'src/GraphDefinition/Infrastructure/Persistence/DbalCdefAccess.php' => '7644761cd9f0dbc57524b26db6761118575f954a0b29d44a9c73b7c76670f0b7', // gitleaks:allow
        ],
    ],    '/automation/templates' => [
        'label' => 'automation template',
        'realm' => 23,
        'contract' => 'Kadupul\\Automation\\Application\\Port\\AutomationTemplateAccess',
        'adapter' => 'Kadupul\\Automation\\Infrastructure\\Persistence\\DbalAutomationTemplateAccess',
        'sources' => [
            'src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php' => '3ced0c765ea05aab676e22795eaaf849937ce39736f8371ede4f2ad6c9352f8e', // gitleaks:allow
        ],
    ],
    '/alerting/rules' => [
        'label' => 'Alert rule',
        'realm' => 29,
        'contract' => 'Kadupul\\Alerting\\Application\\Port\\RuleAccess',
        'adapter' => 'Kadupul\\Alerting\\Infrastructure\\Dbal\\DbalRuleAccess',
        'sources' => [
            'src/Alerting/Infrastructure/Dbal/DbalRuleAccess.php' => '176049d020978dac426818640989b8e7c4012d52a09d9b6e379468e740a6c5ad', // gitleaks:allow
            'src/Alerting/Infrastructure/Dbal/AlertingRealmCheck.php' => '219dc7351559e6128e3d8532d0ad8fb1ea9e154d8c7864fca7774302daeb4b7e',
        ],
    ],
    '/alerting/incidents' => [
        'label' => 'Alert incident',
        'realm' => 30,
        'contract' => 'Kadupul\\Alerting\\Application\\Port\\IncidentAccess',
        'adapter' => 'Kadupul\\Alerting\\Infrastructure\\Dbal\\DbalIncidentAccess',
        'sources' => [
            'src/Alerting/Infrastructure/Dbal/DbalIncidentAccess.php' => '5d8a14ec1dd3148f631b781e210364d30d86ab5f7abdf9be2bc19180822d25cb', // gitleaks:allow
            'src/Alerting/Infrastructure/Dbal/AlertingRealmCheck.php' => '219dc7351559e6128e3d8532d0ad8fb1ea9e154d8c7864fca7774302daeb4b7e',
        ],
    ],
];

/** @return array{label: string, realm: int, contract: string, adapter: string, sources: array<string, string>}|null */
function reviewed_feature_access(string $path): ?array
{
    foreach (REVIEWED_FEATURE_ACCESS as $prefix => $feature) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return $feature;
        }
    }
    return null;
}

/** Prove a direct feature check or the first check of a final delegated use case. */
function feature_access_call(string $root, array $target, array $feature, int $depth = 0): bool
{
    if ($target === [$feature['contract'], 'authorize']) {
        // Exact reviewed current-account and feature-realm authorization contract.
        foreach ($feature['sources'] as $relative => $hash) {
            if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
                return false;
            }
        }
        return true;
    }
    if ($depth >= CALL_DEPTH) {
        return false;
    }
    $loaded = load_class($root, $target[0]);
    $callee = $loaded === null ? null : find_method($loaded, $target[1]);
    if ($callee === null || !$loaded instanceof Stmt\Class_ || !$loaded->isFinal()) {
        return false;
    }
    $found = first_service_call($root, $callee->stmts ?? [], receiver_types($root, $target[0], $callee), null);
    return $found !== null && feature_access_call($root, $found[0], $feature, $depth + 1);
}

function feature_access_guard(string $root, string $class, Stmt\ClassMethod $method, array $files, array $feature): bool
{
    $contract = $feature['contract'];
    $adapter = $feature['adapter'];
    // A screen-dependent realm is certified only for the pinned controller's
    // fixed route defaults, not for arbitrary callers of the same contract.
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\AdministrationListAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\AdministrationListController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess') {
        $expectedController = $feature['realm'] === 22
            ? 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\PersonalReportCatalogController'
            : 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\ManagementCatalogController';
        if ($class !== $expectedController) {
            return false;
        }
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess') {
        $expectedController = $feature['realm'] === 22
            ? 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\PersonalReportDetailsController'
            : 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\ReportPluginDetailsController';
        if ($class !== $expectedController) {
            return false;
        }
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\TemplateDetailsAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\TemplateDetailsController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\FunctionReferenceAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\FunctionReferencesController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\TemplateDependencyAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\TemplateDependenciesController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\ReferenceDetailsAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\ReferenceDetailsController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\OperationalStatusAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\OperationalStatusController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\GraphPresentationAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\GraphPresentationController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\QueueInspectionAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\QueueInspectionController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\CollectionDetailsAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\CollectionDetailsController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\UsageDetailsAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\UsageDetailsController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\ConfigurationDetailsAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\ConfigurationDetailsController') {
        return false;
    }
    if ($contract === 'Kadupul\\Navigation\\Application\\Port\\RelationshipAccess'
        && $class !== 'Kadupul\\Navigation\\Infrastructure\\Symfony\\Controller\\RelationshipController') {
        return false;
    }
    $bindings = [$contract => $adapter] + ($feature['additional_contracts'] ?? []);
    foreach ($files as $path) {
        foreach (declared_classes($root, $path) as $node) {
            foreach ($node->implements as $interface) {
                $expected = $bindings[$interface->toString()] ?? null;
                if ($expected !== null && $node->namespacedName?->toString() !== $expected) {
                    return false;
                }
            }
        }
    }
    $typeOf = receiver_types($root, $class, $method);
    $stmts = array_values($method->stmts ?? []);
    foreach ($stmts as $index => $stmt) {
        $authenticated = $feature['realm'] === 22
            && in_array($contract, ['Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess', 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess'], true)
            && $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign
            && is_variable($stmt->expr->var)
            && call_target($stmt->expr->expr, $typeOf) === ['Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess', 'authenticatedActor'];
        if (actor_assignment($root, $stmt, $typeOf) !== null || $authenticated) {
            // guarded_checks already proved the actor assignment and its
            // immediate refusal. The next service must authorize before
            // request parsing, database reads, or another side effect.
            $found = first_service_call($root, array_slice($stmts, $index + 2), $typeOf, fn(?Expr $e): bool => true);
            if ($found !== null) {
                foreach (walk(array_slice($stmts, $index + 2), false) as $node) {
                    if ($node instanceof Stmt\Return_ && $node->getStartFilePos() < $found[1]->getStartFilePos()) {
                        return false;
                    }
                    if ($node instanceof Expr\MethodCall && $node->getStartFilePos() < $found[1]->getEndFilePos()) {
                        $receiver = $node->var;
                        while ($receiver instanceof Expr\PropertyFetch) {
                            $receiver = $receiver->var;
                        }
                        if ($typeOf($receiver) === 'Symfony\\Component\\HttpFoundation\\Request') {
                            return false;
                        }
                    }
                }
            }
            return $found !== null && feature_access_call($root, $found[0], $feature);
        }
    }
    return false;
}

/**
 * @return array<string, int> check method => realm it requires
 */
function session_realms(string $root, array $files): array
{
    // Console contracts retain their sole implementation. Authenticated-only
    // About has a separate source-bound implementation with no console realm.
    $authenticatedAdapter = authenticated_access_adapter($root);
    foreach ($files as $path) {
        foreach (walk(parse_file($root, $path, true) ?? []) as $node) {
            if ($node instanceof Stmt\Class_ && $node->namespacedName?->toString() !== SESSION_ADAPTER
                && !($authenticatedAdapter === ABOUT_ACCESS_ADAPTER && $node->namespacedName?->toString() === ABOUT_ACCESS_ADAPTER)) {
                foreach ($node->implements as $interface) {
                    if (in_array($interface->toString(), [...ACCESS_TYPES, 'Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess'], true)) {
                        fail($path . ' also implements ' . $interface->toString());
                    }
                }
            }
        }
    }
    $adapter = load_class($root, SESSION_ADAPTER);
    if ($adapter === null) {
        fail(SESSION_ADAPTER . ' not found');
    }
    $realms = [];
    foreach (ACCESS_CHECKS as $check) {
        $method = find_method($adapter, $check);
        $found = [];
        foreach (walk($method?->stmts ?? []) as $node) {
            if ($node instanceof Expr\MethodCall && is_variable($node->var, 'this') && $node->name instanceof Node\Identifier
                && $node->name->toString() === 'hasRealm') {
                $args = plain_args($node);
                if ($args !== null && count($args) === 2 && $args[1] instanceof Scalar\Int_) {
                    $found[] = $args[1]->value;
                }
            }
        }
        if (count($found) !== 1) {
            fail('realm check for ' . $check . ' not found in LegacyAuthenticatedSession');
        }
        $realms[$check] = $found[0];
    }

    $definitions = load_class($root, VDEF_REALM_ADAPTER);
    if ($definitions !== null) {
        foreach ($files as $path) {
            foreach (walk(parse_file($root, $path, true) ?? []) as $node) {
                if ($node instanceof Stmt\Class_ && $node->namespacedName?->toString() !== VDEF_REALM_ADAPTER) {
                    foreach ($node->implements as $interface) {
                        if ($interface->toString() === VDEF_ACCESS_TYPES[0]) {
                            fail($path . ' also implements ' . VDEF_ACCESS_TYPES[0]);
                        }
                    }
                }
            }
        }
        $definitionMethod = find_method($definitions, 'canManageDefinitions');
        $found = [];
        foreach (walk($definitionMethod?->stmts ?? []) as $node) {
            if ($node instanceof Scalar\String_ && preg_match_all('/\b(?:[a-z]+\.)?realm_id\s*=\s*([0-9]+)\b/i', $node->value, $matches)) {
                foreach ($matches[1] as $realm) {
                    $found[(int) $realm] = true;
                }
            }
        }
        if (count($found) !== 1) {
            fail('unique realm check for canManageDefinitions not found in DoctrineVdefRealmAccess');
        }
        $realms['canManageDefinitions'] = array_key_first($found);
    }

    return $realms;
}

// The REST API (ADR 0016). API Platform builds these routes from #[ApiResource]
// classes. The api firewall admits only a working API token, the one controller
// repeats that with #[IsGranted], and the use case behind each provider decides
// what the account may read. Each row holds a digest of the token check and one
// of the provider, both with the project code they reach, so a change to a token
// rule, an access check, a query or the visibility rule shows as drift.
// The MCP server at /mcp stands behind the same firewall, and each of its tools
// is declared beside those routes and reads through the same providers.
const API_ROUTE_SOURCES = [
    'src/Kernel.php' => '10280a34784ffa502f9fe1b1b5fa96d2730618fa9ce3b97848416218b5f504d0', // gitleaks:allow
    'config/packages/security.yaml' => '75351886e66ca547dbec490e8fcf2f47afd5bc7f8fe250c8d8bfcc4915499971', // gitleaks:allow
    'config/packages/api_platform.yaml' => '83fa2016af6da183d6f7254c0b9bc4c55aaa469b501732eacafcc37dde72b5b1', // gitleaks:allow
    'config/routes/api_platform.yaml' => '8304105da2c90d15585eb2ad82bee4058d4238c34ed6badae61dc1e3e9bbada3', // gitleaks:allow
    'config/packages/mcp.yaml' => 'aa38de3d2014aed86ee38ccecc7d5c5f13ae80de2f8fce3a92ab74504e56a913', // gitleaks:allow
    'config/routes/mcp.yaml' => '358b1cada692ad27d280597492bb374370b4dbbef617a0cb2eb4ba5fae3988f0', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Controller/McpController.php' => 'bc624f873c30b243f641c9ea55707dfeabee2f22ea36978131149533416a1a0e', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/AccountSessionStore.php' => 'e83d557f7ea1ef5c37e2e7449ff6058f77fd212b6b7443f218d0a77c04741e41', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/McpConfiguration.php' => '9c3ad53c08f5348ade09c02aa91d335ffbac6ab54420365a0cb34a52a8a8bea4', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/McpRequestLimits.php' => '3ef7d9d004fb09e7dcca0b3430aa1439d0c905a8968505641638b22f3671ede7', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/McpSwitch.php' => '1ce1a50abce54494aa9b68b2c0a36fb2e4689b37bd56b2bcb07535811213f4b4', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/ToolErrorProvider.php' => 'ab7f8e3027c59a1b9604ae156721fd15c23d5071bd65fe381b9b8fd43f766652', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Mcp/ToolInputSchema.php' => '3ae2deab31138357283e27ce9db88f6d942957202fdd3a5488794d236bb3dbf2', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/Api/ApiAccessTokenHandler.php' => '83c2bf348f8c8f04317e092e85c2ef55dcd2e0f5c51646ed98e808b341203580', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/Api/ApiRefusals.php' => '8086b4f871ad57b361806f7e921a28dd98f5514aa64dabe35d2413678a5a83f6', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/Api/ApiRequests.php' => '987a1b8f4fc7609a4f1dc48579d764f58be59d300814bee2c3f3f0a29e110f6f', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/AccountUserChecker.php' => 'daf2e06654ef2dd7f2903499377dcdc5904dd638255644e6506403d2afce53b5', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/AccountUserProvider.php' => 'f4b04f186f27137d29594a9a6e7e36988f672d5f2bf138b94fc3fcad54386c15', // gitleaks:allow
    'src/IdentityAccess/Infrastructure/Symfony/Security/AuthenticatedActor.php' => '910fa9ef19d579d3fde6ba33084b77b1c4b5dfac459ae706bbefed4b330e81bf', // gitleaks:allow
    'src/IdentityAccess/Application/Command/AuthenticateApiToken.php' => 'da69ac747a553999f395f6cfce2522b97a399481f8bfbf7116fae468ff8d8303', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Api/ApiPlatformConfiguration.php' => '598e740f08a4f37e40d5c777a6cdc9366a111b71fe800d32a18242a624c56431', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Api/ApiResourceRoutes.php' => '55b27532a555e7b7b42befc67222465410dd85c347f7269001134c265e6ef3bc', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Controller/ApiResourceController.php' => '49008a4ca9818d6fffe488ba5fc576deea8ba986c98a679eb2dc1cbeaf01dae4', // gitleaks:allow
    'src/Platform/Infrastructure/Symfony/Controller/OpenApiController.php' => 'fb2df0cae2c116b39d2ecf2e7a83549ee02b44ac11cd34bbe99df9359220add4', // gitleaks:allow
];
const API_METADATA = 'ApiPlatform\\Metadata\\';
const API_RESOURCE_ATTRIBUTE = 'ApiPlatform\\Metadata\\ApiResource';
const API_READ_OPERATION = 'ApiPlatform\\Metadata\\Get';
const MCP_TOOL = 'ApiPlatform\\Metadata\\McpTool';
const MCP_TOOL_ARGUMENTS = ['name', 'description', 'annotations', 'uriVariables', 'input', 'output', 'provider'];
const API_OPERATION_ARGUMENTS = ['uriTemplate', 'uriVariables', 'requirements', 'name', 'output', 'provider', 'openapi'];

function api_routes_reviewed(string $root): bool
{
    foreach (API_ROUTE_SOURCES as $relative => $hash) {
        if (!is_file($root . '/' . $relative) || hash_file('sha256', $root . '/' . $relative) !== $hash) {
            return false;
        }
    }
    foreach (glob($root . '/config/packages/*', GLOB_ONLYDIR) as $directory) {
        if (glob($directory . '/{security,api_platform,mcp}.*', GLOB_BRACE) !== []) {
            return false;
        }
    }

    // API Platform also reads routes from YAML and XML files, further
    // configuration, replaced metadata factories and decorated services, and
    // configuration can replace a Symfony security service. None of them is
    // reviewed. A decorator of the schema, the OpenAPI document or the
    // resource names changes no route and no access.
    // The MCP server also takes servers and routes from other configuration,
    // and tools, handlers and loaders from tags and the attributes of its SDK.
    foreach (glob($root . '/src/*/Infrastructure/Symfony/Api', GLOB_ONLYDIR) as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (in_array(strtolower($file->getExtension()), ['xml', 'yaml', 'yml'], true)) {
                return false;
            }
        }
    }
    $sources = [
        'config' => [['php', 'xml', 'yaml', 'yml'], '~api_platform|(?<![\w.])mcp(?:\.\w|[\'"]?\s*(?::|=>))|type:\s*[\'"]?mcp\b|(?<![\w.])security\.\w|Symfony\\\\+Component\\\\+Security\\\\|SecurityBundle\\\\+Security\b|\b(?:ApiResource|Mcp)Controller\b~'],
        'src' => [['php'], '~ApiPlatform\\\\Metadata\\\\(?:\{[^}]*\b)?Resource(?:\\\\(?:Factory\b|\{)|\s*[;,}]|\s+as\b)'
            . '|AsDecorator\([^)\]]*[\'"]api_platform\.(?!json_schema\.|openapi\.|symfony\.iri_converter\.)'
            . '|loadFromExtension\(\s*[\'"](?:api_platform|mcp)\b'
            . '|(?<![\w\\\\])\\\\?(?:Mcp|Symfony\\\\AI)\\\\|[\'"]mcp\.~'],
    ];
    foreach ($sources as $directory => [$extensions, $pattern]) {
        if (!is_dir($root . '/' . $directory)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            // Symfony writes config/reference.php for editors and never loads it.
            if (!isset(API_ROUTE_SOURCES[$relative]) && $relative !== 'config/reference.php' && in_array(strtolower($file->getExtension()), $extensions, true)
                && preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                return false;
            }
        }
    }

    return glob($root . '/config/services_*.yaml') === [];
}

/**
 * The value of each named argument, or null when one is positional or unpacked.
 *
 * @param array<Node\Arg|Node\VariadicPlaceholder> $arguments
 * @return array<string, Expr>|null
 */
function named_arguments(array $arguments): ?array
{
    $named = [];
    foreach ($arguments as $argument) {
        if (!$argument instanceof Node\Arg || $argument->unpack || $argument->name === null) {
            return null;
        }
        $named[$argument->name->toString()] = $argument->value;
    }

    return $named;
}

/** Whether API Platform reads this class attribute as a resource or an operation. */
function is_api_metadata(string $root, string $name): bool
{
    for ($depth = 0; $depth < 10 && !str_starts_with($name, API_METADATA); $depth++) {
        $class = load_class($root, $name);
        if ($class === null && str_starts_with($name, 'Kadupul\\')) {
            // Declared outside its own file, so what it extends is not known.
            return true;
        }
        if (!$class instanceof Stmt\Class_ || $class->extends === null) {
            return false;
        }
        $name = $class->extends->toString();
    }

    return true;
}

/**
 * The classes, interfaces and enums in src/ that name each type as a parent.
 *
 * @param list<string> $sources
 * @return array<string, list<Stmt\ClassLike>>
 */
function children(string $root, array $sources): array
{
    static $cache = [];
    if (!isset($cache[$root])) {
        $cache[$root] = [];
        foreach ($sources as $path) {
            foreach (walk(parse_file($root, $path, true) ?? []) as $class) {
                if (!$class instanceof Stmt\ClassLike) {
                    continue;
                }
                $extends = $class->extends ?? [];
                foreach ([...(is_array($extends) ? $extends : [$extends]), ...($class->implements ?? [])] as $parent) {
                    $cache[$root][$parent->toString()][] = $class;
                }
            }
        }
    }

    return $cache[$root];
}

/**
 * Everything in src/ that extends or implements a type, directly or not.
 *
 * @param list<string> $sources
 * @return array<string, Stmt\ClassLike>
 */
function descendants(string $root, array $sources, string $type): array
{
    $found = [];
    $pending = [$type];
    while (($name = array_pop($pending)) !== null) {
        foreach (children($root, $sources)[$name] ?? [] as $class) {
            // An anonymous class has no name of its own, and nothing extends it.
            $child = $class->namespacedName?->toString() ?? '';
            if ($child !== '' && !isset($found[$child])) {
                $found[$child] = $class;
                $pending[] = $child;
            }
        }
    }

    return $found;
}

/**
 * The classes in src/ that implement an interface.
 *
 * @param list<string> $sources
 * @return list<Stmt\ClassLike>
 */
function implementers(string $root, array $sources, string $interface): array
{
    return array_values(array_filter(descendants($root, $sources, $interface), static fn(Stmt\ClassLike $class): bool => !$class instanceof Stmt\Interface_));
}

/**
 * The project classes that some classes reach: every class they name, whatever
 * extends or implements those, and for a Symfony authorization check every
 * voter, because any of them can grant what the others refuse. A class read
 * only for a constant is included but not followed, unless it is an enum. The
 * Platform module is left out, except for a voter or a class to start from: what
 * the API reaches there connects to the database and reads settings.
 *
 * @param list<string> $sources
 * @param list<string> $start
 * @return array<string, Stmt\ClassLike>
 */
function reached_classes(string $root, array $sources, array $start): array
{
    $reached = [];
    $constants = [];
    $included = array_fill_keys($start, true);
    $pending = $start;
    while (($name = array_pop($pending)) !== null) {
        if ($name === 'Symfony\\Component\\Security\\Core\\Authorization\\AuthorizationCheckerInterface' || $name === 'Symfony\\Bundle\\SecurityBundle\\Security') {
            foreach (['VoterInterface', 'CacheableVoterInterface', 'Voter'] as $voter) {
                foreach (array_keys(descendants($root, $sources, 'Symfony\\Component\\Security\\Core\\Authorization\\Voter\\' . $voter)) as $class) {
                    $included[$class] = true;
                    $pending[] = $class;
                }
            }
            continue;
        }
        if (isset($reached[$name]) || !str_starts_with($name, 'Kadupul\\') || (!isset($included[$name]) && str_starts_with($name, 'Kadupul\\Platform\\'))) {
            continue;
        }
        array_push($pending, ...array_keys(descendants($root, $sources, $name)));
        $class = load_class($root, $name);
        if ($class === null) {
            continue;
        }
        $reached[$name] = $class;
        $read = [];
        foreach (walk([$class]) as $node) {
            if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Name && !load_class($root, $node->class->toString()) instanceof Stmt\Enum_) {
                $constants[] = $node->class->toString();
                $read[spl_object_id($node->class)] = true;
            } elseif ($node instanceof Name && !isset($read[spl_object_id($node)])) {
                $pending[] = $node->toString();
            }
        }
    }
    foreach ($constants as $name) {
        $class = str_starts_with($name, 'Kadupul\\Platform\\') ? null : load_class($root, $name);
        if ($class !== null) {
            $reached[$name] = $class;
        }
    }
    ksort($reached);

    return $reached;
}

/**
 * The code that decides who may read an operation: its provider, the use case
 * the provider calls, and everything they reach, down to the queries. Null when
 * a use case has no access port, or no adapter for it.
 *
 * @param list<string> $sources
 */
function api_access_digest(string $root, array $sources, Stmt\ClassLike $provider): ?string
{
    $guarded = false;
    foreach (property_types($provider) as $type) {
        $useCase = load_class($root, $type);
        if (!$useCase instanceof Stmt\Class_) {
            return null;
        }
        $adapters = [];
        foreach (property_types($useCase) as $port) {
            if (str_ends_with($port, 'Access')) {
                array_push($adapters, ...implementers($root, $sources, $port));
            }
        }
        if ($adapters === []) {
            return null;
        }
        $guarded = true;
    }

    return $guarded ? digest(array_values(reached_classes($root, $sources, [(string) $provider->namespacedName]))) : null;
}

/**
 * The code that decides whether a token works: the reviewed classes of the api
 * firewall, every voter, every class that replaces a Symfony security service,
 * and everything they reach, down to the queries.
 *
 * @param list<string> $sources
 */
function api_token_digest(string $root, array $sources): string
{
    static $cache = [];
    if (!isset($cache[$root])) {
        $start = ['Symfony\\Component\\Security\\Core\\Authorization\\AuthorizationCheckerInterface'];
        foreach (array_keys(API_ROUTE_SOURCES) as $path) {
            if (str_starts_with($path, 'src/IdentityAccess/')) {
                $start[] = 'Kadupul\\' . strtr(substr($path, strlen('src/'), -strlen('.php')), '/', '\\');
            }
        }
        foreach ($sources as $path) {
            foreach (walk(parse_file($root, $path, true) ?? []) as $class) {
                if ($class instanceof Stmt\Class_ && $class->namespacedName !== null && replaces_security($class)) {
                    $start[] = $class->namespacedName->toString();
                }
            }
        }
        $cache[$root] = digest(array_values(reached_classes($root, $sources, $start)));
    }

    return $cache[$root];
}

/**
 * Whether a class takes the place of a Symfony security service, as a decorator
 * or an alias. An alias without a name stands for the interfaces of the class,
 * so one on a class with a parent counts. So does a name that cannot be read here.
 */
function replaces_security(Stmt\Class_ $class): bool
{
    $security = static fn(string $id): bool => preg_match('~^\\\\?(?:security\.|Symfony\\\\(?:Component\\\\Security|Bundle\\\\SecurityBundle)\\\\)~', $id) === 1;
    foreach ($class->attrGroups as $group) {
        foreach ($group->attrs as $attribute) {
            $kind = substr($attribute->name->toString(), strlen('Symfony\\Component\\DependencyInjection\\Attribute\\'));
            if (!in_array($kind, ['AsAlias', 'AsDecorator'], true)) {
                continue;
            }
            $value = null;
            foreach ($attribute->args as $position => $argument) {
                if ($argument->unpack) {
                    return true;
                }
                if ($argument->name === null ? $position === 0 : in_array($argument->name->toString(), ['id', 'decorates'], true)) {
                    $value = $argument->value;
                }
            }
            if ($value === null && $kind === 'AsDecorator') {
                return true;
            }
            if ($value !== null) {
                $className = $value instanceof Expr\ClassConstFetch && $value->class instanceof Name && !$value->class->isSpecialClassName()
                    && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class' ? $value->class->toString() : null;
                $id = is_string_node($value) ? $value->value : $className;
                if ($id === null || $security($id)) {
                    return true;
                }
                continue;
            }
            if ($class->extends !== null || array_any($class->implements, static fn(Name $interface): bool => $security($interface->toString()))) {
                return true;
            }
        }
    }

    return false;
}

/**
 * One row for each operation of an #[ApiResource]. Only a Get whose path, name
 * and provider are literal is read; anything else is an unknown entry point.
 *
 * @param list<string> $sources
 * @return list<array{string, string, string}>
 */
function api_resource_rows(string $root, array $sources, string $path, Node\Attribute $attribute): array
{
    $file = basename($path);
    $arguments = named_arguments($attribute->args);
    $operations = $arguments['operations'] ?? null;
    if ($attribute->name->toString() !== API_RESOURCE_ATTRIBUTE || $arguments === null || !$operations instanceof Expr\Array_ || $operations->items === []
        || array_diff(array_keys($arguments), ['shortName', 'operations', 'mcp']) !== []
        || preg_match('~^src/[A-Za-z]+/Infrastructure/Symfony/Api/[A-Za-z]+Resource\.php$~', $path) !== 1) {
        return [['app.php/v1', 'unknown', 'unreviewed API Platform attribute in ' . $file]];
    }
    $reviewed = api_routes_reviewed($root);
    $rows = [];
    foreach ($operations->items as $item) {
        $operation = $item?->value;
        $named = $operation instanceof Expr\New_ && $operation->class instanceof Name && $operation->class->toString() === API_READ_OPERATION
            ? named_arguments($operation->args) : null;
        $uri = $named['uriTemplate'] ?? null;
        $name = $named['name'] ?? null;
        $class = $named['provider'] ?? null;
        $provider = $class instanceof Expr\ClassConstFetch && $class->class instanceof Name ? load_class($root, $class->class->toString()) : null;
        if ($named === null || $uri === null || $name === null || !is_string_node($uri) || !is_string_node($name) || $provider === null
            || array_diff(array_keys($named), API_OPERATION_ARGUMENTS) !== []) {
            $rows[] = ['app.php/v1', 'unknown', 'unreviewed operation in ' . $file];
            continue;
        }
        $access = $reviewed ? api_access_digest($root, $sources, $provider) : null;
        $rows[] = ['app.php/v1' . $uri->value, $access !== null ? 'symfony:' . $name->value : 'unknown',
            $access !== null ? 'methods=GET; API token firewall reviewed at ' . api_token_digest($root, $sources) . '; ' . $provider->name . ' and the project code it reaches reviewed at ' . $access
                : 'API firewall or controller changed, or a use case without an access check'];
    }

    return isset($arguments['mcp']) ? [...$rows, ...mcp_tool_rows($root, $sources, $file, $arguments['mcp'], $reviewed)] : $rows;
}

/**
 * One row for each MCP tool of an #[ApiResource]. Only a tool that says it
 * reads and whose name and provider are literal is read.
 *
 * @param list<string> $sources
 * @return list<array{string, string, string}>
 */
function mcp_tool_rows(string $root, array $sources, string $file, Expr $tools, bool $reviewed): array
{
    $rows = [];
    foreach ($tools instanceof Expr\Array_ ? $tools->items : [null] as $item) {
        $tool = $item?->value;
        $named = $tool instanceof Expr\New_ && $tool->class instanceof Name && $tool->class->toString() === MCP_TOOL ? named_arguments($tool->args) : null;
        $name = $named['name'] ?? null;
        $class = $named['provider'] ?? null;
        $provider = $class instanceof Expr\ClassConstFetch && $class->class instanceof Name ? load_class($root, $class->class->toString()) : null;
        if ($name === null || !is_string_node($name) || $item->key === null || !is_string_node($item->key) || $item->key->value !== $name->value
            || $provider === null || array_diff(array_keys($named), MCP_TOOL_ARGUMENTS) !== [] || !reads_only($named['annotations'] ?? null)) {
            $rows[] = ['app.php/mcp#', 'unknown', 'unreviewed MCP tool in ' . $file];
            continue;
        }
        $access = $reviewed ? api_access_digest($root, $sources, $provider) : null;
        $rows[] = ['app.php/mcp#' . $name->value, $access !== null ? 'symfony:mcp_tool' : 'unknown',
            $access !== null ? 'tools/call; ' . $provider->name . ' and the project code it reaches reviewed at ' . $access
                : 'MCP server or API firewall changed, or a use case without an access check'];
    }

    return $rows;
}

/** Whether the annotations of an MCP tool say, literally, that it only reads. */
function reads_only(?Expr $annotations): bool
{
    return $annotations instanceof Expr\Array_ && array_any($annotations->items, static fn(?Node\ArrayItem $item): bool => $item?->key !== null
        && is_string_node($item->key) && $item->key->value === 'readOnlyHint'
        && $item->value instanceof Expr\ConstFetch && $item->value->name->toLowerString() === 'true');
}

function is_route(Node\Attribute $attribute): bool
{
    return in_array($attribute->name->toString(), ROUTE_ATTRIBUTES, true);
}

/**
 * @return array{path: string, name: string, detail: string, native_session: ?string}|null null when an argument is not a literal
 */
function route_arguments(Node\Attribute $attribute): ?array
{
    $named = [];
    foreach ($attribute->args as $i => $arg) {
        // Only the path is read by position; a later positional argument
        // would be misread, so it is refused.
        if ($arg->unpack || $arg->byRef || ($arg->name === null && $i > 0)) {
            return null;
        }
        $named[$arg->name?->toString() ?? 'path'] = $arg->value;
    }
    $path = $named['path'] ?? null;
    $name = $named['name'] ?? null;
    if ($path === null || $name === null || !is_string_node($path) || !is_string_node($name)) {
        return null;
    }
    $methods = 'ANY';
    if (isset($named['methods'])) {
        $list = $named['methods'] instanceof Expr\Array_ ? $named['methods']->items : [$named['methods']];
        $verbs = [];
        foreach ($list as $item) {
            $value = $item instanceof Node\ArrayItem ? ($item->key === null && !$item->unpack ? $item->value : null) : $item;
            if ($value === null || !is_string_node($value)) {
                return null;
            }
            $verbs[] = $value->value;
        }
        $methods = implode('|', $verbs);
    }
    $detail = 'methods=' . $methods;
    if (isset($named['requirements'])) {
        if (!$named['requirements'] instanceof Expr\Array_) {
            return null;
        }
        $pairs = [];
        foreach ($named['requirements']->items as $item) {
            if ($item->unpack || $item->key === null || !is_string_node($item->key) || !is_string_node($item->value)) {
                return null;
            }
            $pairs[] = $item->key->value . '=' . $item->value->value;
        }
        $detail .= $pairs === [] ? '' : ' requirements=' . implode(',', $pairs);
    }

    $nativeSession = null;
    if (isset($named['defaults'])) {
        if (!$named['defaults'] instanceof Expr\Array_) {
            return null;
        }
        foreach ($named['defaults']->items as $item) {
            if ($item->unpack || $item->key === null || !is_string_node($item->key)) {
                return null;
            }
            if ($item->key->value === '_native_session') {
                if (!is_string_node($item->value)) {
                    return null;
                }
                $nativeSession = $item->value->value;
            }
        }
    }

    return ['path' => $path->value, 'name' => $name->value, 'detail' => $detail, 'native_session' => $nativeSession];
}

/**
 * The realm of a method's single #[IsGranted('KADUPUL_REALM_<n>')], or null
 * when the method has none, several, or one with any other argument.
 */
function is_granted_realm(Stmt\ClassMethod $method): ?int
{
    $realms = [];
    foreach ($method->attrGroups as $group) {
        foreach ($group->attrs as $attribute) {
            if ($attribute->name->toString() !== IS_GRANTED_ATTRIBUTE) {
                continue;
            }
            $args = $attribute->args;
            if (count($args) !== 1 || $args[0]->name !== null || $args[0]->unpack
                || !is_string_node($args[0]->value, '/\AKADUPUL_REALM_[1-9][0-9]{0,3}\z/D')) {
                return null;
            }
            $realms[] = (int) substr($args[0]->value->value, strlen('KADUPUL_REALM_'));
        }
    }

    return count($realms) === 1 ? $realms[0] : null;
}

/**
 * @param list<string> $files
 * @return list<array{0: string, 1: string, 2: string}>
 */
function symfony_routes(string $root, array $files): array
{
    $sources = array_values(array_filter($files, fn(string $f) => str_starts_with($f, 'src/')));
    $rows = [];
    $realms = null;
    foreach ($sources as $path) {
        $stmts = parse_file($root, $path, true);
        if ($stmts === null) {
            $rows[] = ['app.php', 'unknown', 'file does not parse: ' . $path];
            continue;
        }
        $file = basename($path);
        $found = 0;
        foreach (walk($stmts) as $class) {
            if (!$class instanceof Stmt\ClassLike) {
                continue;
            }
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if (is_api_metadata($root, $attribute->name->toString())) {
                        array_push($rows, ...api_resource_rows($root, $sources, $path, $attribute));
                    }
                    if (is_route($attribute)) {
                        $found++;
                        $rows[] = ['app.php', 'unknown', 'class-level #[Route] prefix in ' . $file];
                    }
                }
            }
            foreach ($class->getMethods() as $method) {
                foreach ($method->attrGroups as $group) {
                    foreach ($group->attrs as $attribute) {
                        if (!is_route($attribute)) {
                            continue;
                        }
                        $found++;
                        $route = route_arguments($attribute);
                        if ($route === null) {
                            $rows[] = ['app.php', 'unknown', 'unreadable #[Route] arguments in ' . $file];
                            continue;
                        }
                        if (!$method->isPublic() || $method->isStatic()) {
                            $rows[] = ['app.php' . $route['path'], 'unknown', 'route on a method that is not a public action in ' . $file];
                            continue;
                        }
                        $seen = [];
                        $name = $class->namespacedName?->toString() ?? '';
                        $nativeGraphRoutes = [
                            'graphing_browser' => ['GraphViewController', 'GraphViewRequest', '/graphing/browser'],
                            'graphing_viewer_realtime' => ['RealtimeGraphController', 'RealtimeGraphRequest', '/graphing/viewer/realtime'],
                        ];
                        if (isset($nativeGraphRoutes[$route['name']])) {
                            [$controller, $token, $routePath] = $nativeGraphRoutes[$route['name']];
                            $contextClass = '\\Kadupul\\Graphing\\Infrastructure\\Legacy\\' . $token;
                            $gate = (new ParserFactory())->createForNewestSupportedVersion()->parse(sprintf('<?php
                                $context = $request->attributes->get(%1$s::class);
                                if (!$context instanceof %1$s || $context->actorId < 1) {
                                    return new \Symfony\Component\HttpFoundation\Response(\'\', 403, self::HEADERS);
                                }', $contextClass));
                            $valid = $path === 'src/Graphing/Infrastructure/Symfony/Controller/' . $controller . '.php'
                                && $route['path'] === $routePath && $route['detail'] === 'methods=GET|HEAD|POST'
                                && $method->name->toString() === '__invoke'
                                && digest(array_slice($method->stmts, 0, 2), true) === digest($gate, true);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; native page realm and action-specific write guards required'
                                    : 'native graph admission changed'];
                            continue;
                        }
                        if (in_array($route['name'], ['graphing_display_detail', 'graphing_display_export'], true)) {
                            $action = $route['name'] === 'graphing_display_detail' ? 'detail' : 'export';
                            $gate = (new ParserFactory())->createForNewestSupportedVersion()->parse(sprintf('<?php
                                $actorId = $request->attributes->get(\'graph_display_actor\');
                                if ($request->attributes->get(\Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage::class)
                                    !== \Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage::%s || !is_int($actorId) || $actorId < 1) {
                                    return new \Symfony\Component\HttpFoundation\Response(\'\', 403, self::PRIVATE_HEADERS);
                                }', ucfirst($action)));
                            $valid = $path === 'src/Graphing/Infrastructure/Symfony/Controller/GraphDisplayController.php'
                                && $route['path'] === '/graphing/display/' . $action && $route['detail'] === 'methods=GET|HEAD|POST'
                                && $method->name->toString() === $action
                                && digest(array_slice($method->stmts, 0, 2), true) === digest($gate, true);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; native graph page and admitted actor required' : 'native display admission changed'];
                            continue;
                        }
                        if ($route['name'] === 'platform_logout_message') {
                            $valid = $path === 'src/Platform/Infrastructure/Symfony/Controller/LogoutMessageController.php'
                                && $route['path'] === '/logout/message' && $method->name->toString() === '__invoke'
                                && logout_presentation_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:platform_logout_message' : 'unknown',
                                $valid ? $route['detail'] . '; native logout presentation object required; no credential mutation'
                                    : 'native logout presentation handoff changed or is incomplete'];
                            continue;
                        }
                        if ($route['name'] === 'asset_register') {
                            $review = asset_authentication_review($root);
                            $valid = $review !== null && $path === 'src/AssetManagement/Infrastructure/Symfony/Controller/AssetController.php'
                                && $name === 'Kadupul\\AssetManagement\\Infrastructure\\Symfony\\Controller\\AssetController'
                                && $route['path'] === '/assets' && $method->name->toString() === '__invoke';
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:asset_register' : 'unknown',
                                $valid ? $route['detail'] . '; opt-in; primary collector; ConsoleAccess realm 8 + realm 15; CSRF before mutation; reviewed at ' . $review
                                    : 'asset authentication handoff changed or is incomplete'];
                            continue;
                        }
                        if (in_array($route['name'], REPORT_GATE_ROUTES, true)) {
                            $valid = str_starts_with($path, 'src/Reporting/Infrastructure/Symfony/Controller/')
                                && str_starts_with($name, 'Kadupul\\Reporting\\Infrastructure\\Symfony\\Controller\\')
                                && str_starts_with($route['path'], '/reports/') && report_gate_admits($method) && report_gate_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; Symfony Security native session; AuthenticatedAccess signed-in account + realm 21 (admin) or 22 (user) by scope; per-report resource voter'
                                    : 'report gate admission changed or is incomplete'];
                            continue;
                        }
                        if ($route['name'] === 'platform_installer') {
                            $review = installer_authentication_review($root);
                            $valid = $review !== null && $path === 'src/Platform/Infrastructure/Symfony/Controller/InstallerController.php'
                                && $name === 'Kadupul\\Platform\\Infrastructure\\Symfony\\Controller\\InstallerController'
                                && $route['path'] === '/installer' && $method->name->toString() === '__invoke';
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:platform_installer' : 'unknown',
                                $valid ? $route['detail'] . '; authenticated native installer capability + realm 26; CSRF before mutation; reviewed at ' . $review
                                    : 'native installer authentication handoff changed or is incomplete'];
                            continue;
                        }
                        if ($route['name'] === 'api_openapi') {
                            $valid = $path === 'src/Platform/Infrastructure/Symfony/Controller/OpenApiController.php'
                                && $route['path'] === '/v1/openapi.json' && api_routes_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:api_openapi' : 'unknown',
                                $valid ? $route['detail'] . '; API token firewall reviewed at ' . api_token_digest($root, $sources) . '; the document of the API, without data'
                                    : 'API firewall or controller changed'];
                            continue;
                        }
                        if (isset(SIGN_IN_FIREWALL_ROUTES[$route['name']])) {
                            [$controller, $routePath, $action, $grant] = SIGN_IN_FIREWALL_ROUTES[$route['name']];
                            $valid = $path === $controller && $route['path'] === $routePath
                                && $method->name->toString() === $action && sign_in_firewall_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; Symfony Security session firewall; ' . $grant
                                    : 'sign-in firewall handoff changed or is incomplete'];
                            continue;
                        }
                        if (isset(NATIVE_SESSION_FIREWALL_ROUTES[$route['name']]) && is_file($root . '/config/packages/security.yaml')) {
                            [$controller, $routePath] = NATIVE_SESSION_FIREWALL_ROUTES[$route['name']];
                            $valid = $path === $controller && $route['path'] === $routePath
                                && $method->name->toString() === '__invoke' && native_session_firewall_reviewed($root);
                            $grant = NATIVE_SESSION_FIREWALL_GRANTS[$route['name']] ?? 'signed-in account; no realm required';
                            if ($valid && $route['name'] === 'session') {
                                $realms ??= session_realms($root, $sources);
                                $grant = 'ConsoleAccess realm ' . $realms['consoleActor'];
                            }
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; Symfony Security native session; ' . $grant
                                    : 'native session firewall handoff changed or is incomplete'];
                            continue;
                        }
                        if (isset(VOTER_ROUTES[$route['name']])) {
                            [$controller, $routePath, $grant, $action] = VOTER_ROUTES[$route['name']];
                            $valid = $path === $controller && $route['path'] === $routePath
                                && $method->name->toString() === $action && voter_routes_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; Symfony Security native session; ' . $grant
                                    : 'voter-gated route or its native session firewall changed or is incomplete'];
                            continue;
                        }
                        if ($route['native_session'] !== null) {
                            $realm = is_granted_realm($method);
                            $valid = $route['native_session'] === 'console' && $realm !== null
                                && is_file($root . '/config/packages/security.yaml') && native_session_console_reviewed($root);
                            $rows[] = ['app.php' . $route['path'], $valid ? 'symfony:' . $route['name'] : 'unknown',
                                $valid ? $route['detail'] . '; Symfony Security native session; ConsoleAccess realm 8 + #[IsGranted] realm ' . $realm
                                    : 'native session console admission changed or has no single reviewed #[IsGranted] realm'];
                            continue;
                        }
                        $checks = method_checks($root, $name, $method, 0, $seen);
                        $detail = $route['detail'];
                        $reviewed = '';
                        if (!isset($checks['consoleActor']) && isset(REVIEWED_ROUTES[$route['name']])) {
                            $type_of = receiver_types($root, $name, $method);
                            foreach ($method->stmts ?? [] as $stmt) {
                                if (actor_assignment($root, $stmt, $type_of) !== null) {
                                    $checks['consoleActor'] = true;
                                    $reviewed = '; reviewed at ' . digest($method->stmts) . ': ' . REVIEWED_ROUTES[$route['name']];
                                    break;
                                }
                            }
                        }
                        if (isset($checks['authenticatedActor']) && !isset($checks['consoleActor'])) {
                            $adapterName = authenticated_access_adapter($root);
                            $adapter = load_class($root, $adapterName);
                            $contracts = array_map(static fn(Name $name): string => $name->toString(), $adapter?->implements ?? []);
                            if (!in_array('Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess', $contracts, true) || find_method($adapter, 'authenticatedActor') === null) {
                                fail('AuthenticatedAccess adapter binding is missing');
                            }
                            // Validate sole implementation just as for console contracts.
                            $realms ??= session_realms($root, $sources);
                            $feature = reviewed_feature_access($route['path']);
                            if ($feature !== null) {
                                // Personal reports retain realm 22 without console realm 8.
                                // The exact controller, route defaults and enforcing sources
                                // are pinned; arbitrary authenticated callers receive no grant.
                                if (!in_array($feature['contract'], ['Kadupul\\Navigation\\Application\\Port\\ManagementCatalogAccess', 'Kadupul\\Navigation\\Application\\Port\\ReportPluginDetailsAccess'], true)
                                    || $feature['realm'] !== 22 || !feature_access_guard($root, $name, $method, $sources, $feature)) {
                                    $rows[] = ['app.php' . $route['path'], 'unknown', $detail . '; no reviewed authenticated feature admission'];
                                    continue;
                                }
                                $rows[] = ['app.php' . $route['path'], 'symfony:' . $route['name'], $detail . '; AuthenticatedAccess signed-in account + realm 22'];
                            } else {
                                $rows[] = ['app.php' . $route['path'], 'symfony:' . $route['name'], $detail . '; AuthenticatedAccess signed-in account; no realm required'];
                            }
                        } elseif (isset($checks['consoleActor'])) {
                            $realms ??= session_realms($root, $sources);
                            $grant = 'realm ' . $realms['consoleActor'];
                            if (isset($checks['canManageDefinitions'])) {
                                if (!isset($realms['canManageDefinitions'])) {
                                    fail('VDEF realm adapter not found');
                                }
                                $grant .= ' + realm ' . $realms['canManageDefinitions'];
                            }
                            if (isset($checks['canManageDevices'])) {
                                $grant .= ' + realm ' . $realms['canManageDevices'];
                            }
                            if (in_array($route['name'], REVIEWED_DATA_INPUT_ROUTES, true)) {
                                $adapter = load_class($root, 'Kadupul\\DataInput\\Infrastructure\\Legacy\\LegacyDataInputAccess');
                                if ($adapter === null) {
                                    fail('Reviewed DataInputAccess adapter not found');
                                }
                                $workflow = load_class($root, 'Kadupul\\DataInput\\Application\\DataInputMethods');
                                if ($workflow === null) {
                                    fail('Reviewed DataInputMethods workflow not found');
                                }
                                $grant .= ' + realm 2';
                                // The private editor and application execute() enforce
                                // this realm for create/edit; pin their actual bodies.
                                $reviewed .= '; reviewed DataInputAccess at ' . digest($adapter->stmts) . ' and action ' . digest($method->stmts) . ' and controller ' . digest($class->stmts) . ' and workflow ' . digest($workflow->stmts) . ': feature realm 2';
                            }
                            $feature = reviewed_feature_access($route['path']);
                            if ($feature !== null) {
                                if (!feature_access_guard($root, $name, $method, $sources, $feature)) {
                                    $rows[] = ['app.php' . $route['path'], 'unknown', $detail . '; no reviewed first-effect ' . $feature['label'] . ' realm-' . $feature['realm'] . ' check'];
                                    continue;
                                }
                                $grant .= ' + realm ' . $feature['realm'];
                                foreach ($feature['additional_realms'] ?? [] as $realm) {
                                    $grant .= ' + realm ' . $realm;
                                }
                            }
                            $rows[] = ['app.php' . $route['path'], 'symfony:' . $route['name'], $detail . '; ConsoleAccess ' . $grant . $reviewed];
                        } elseif (array_key_exists($route['name'], ANONYMOUS_ROUTES)) {
                            $rows[] = ['app.php' . $route['path'], 'symfony:' . $route['name'], $detail . '; anonymous-allowed: ' . ANONYMOUS_ROUTES[$route['name']]
                                . ($route['name'] === 'platform_console_login_post' ? '; reviewed at ' . digest($method->stmts) : '')];
                        } else {
                            $rows[] = ['app.php' . $route['path'], 'unknown', $detail . '; no IdentityAccess check reached from ' . $file];
                        }
                    }
                }
            }
        }
        // A #[Route] the walk above did not see, such as one under an alias
        // or on a closure, must fail the check rather than vanish.
        $text = (string) file_get_contents($root . '/' . $path);
        if (substr_count($text, '#[Route') !== $found) {
            $rows[] = ['app.php', 'unknown', 'unparsed #[Route] attribute in ' . $file];
        }
    }

    if (is_file($root . '/config/routes/mcp.yaml')) {
        $valid = api_routes_reviewed($root);
        $rows[] = ['app.php/mcp', $valid ? 'symfony:mcp_endpoint' : 'unknown',
            $valid ? 'methods=GET|POST|DELETE|OPTIONS; not found until KADUPUL_MCP_HOSTS names its hosts; API token firewall reviewed at ' . api_token_digest($root, $sources)
                : 'MCP server or API firewall changed'];
    }

    return $rows;
}

function main(): int
{
    try {
        $request = json_decode((string) stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        fwrite(STDERR, 'ERROR: invalid JSON request: ' . $error->getMessage() . PHP_EOL);

        return 2;
    }

    if (!$request instanceof stdClass) {
        fwrite(STDERR, 'ERROR: request must be a JSON object' . PHP_EOL);

        return 2;
    }

    $request = get_object_vars($request);

    foreach (['root' => 'string', 'files' => 'array', 'served' => 'array', 'plugin_realms' => 'object'] as $key => $type) {
        $valid_type = 'is_' . $type;
        if (!array_key_exists($key, $request) || !$valid_type($request[$key])) {
            fwrite(STDERR, 'ERROR: request key "' . $key . '" must be ' . ($type === 'string' ? 'a string' : ($type === 'object' ? 'a JSON object' : 'an array')) . PHP_EOL);

            return 2;
        }
    }

    if (trim($request['root']) === '') {
        fwrite(STDERR, 'ERROR: request key "root" must not be empty' . PHP_EOL);

        return 2;
    }

    foreach (['files', 'served'] as $key) {
        foreach ($request[$key] as $index => $path) {
            if (!is_string($path)) {
                fwrite(STDERR, 'ERROR: request key "' . $key . '[' . $index . ']" must be a string' . PHP_EOL);

                return 2;
            }
        }
    }

    foreach ($request['plugin_realms'] as $name => $realm) {
        if (!is_string($name) || !is_int($realm)) {
            fwrite(STDERR, 'ERROR: request key "plugin_realms" must map string names to integer realm ids' . PHP_EOL);

            return 2;
        }
    }

    $root = rtrim($request['root'], '/');
    $files = $request['files'];
    try {
        $realms = realm_map($root);
        foreach ($request['plugin_realms'] as $name => $realm) {
            $realms[$name] = $realm;
        }
        $early = auth_early_returns($root);
        $guest_refused = auth_guest_refusals($root);
        $includers = includers($root, $files);
        $functions = declared_functions($root, $files);
        $rows = [];
        foreach ($request['served'] as $path) {
            [$gate, $detail] = classify($root, $path, $realms, $early, $guest_refused, $includers, $functions);
            $rows[] = [$path, $gate, $detail];
        }
        array_push($rows, ...symfony_routes($root, $files));
    } catch (TreeError $error) {
        fwrite(STDERR, 'ERROR: ' . $error->getMessage() . PHP_EOL);
        return 2;
    }
    print json_encode(['rows' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;

    return 0;
}

exit(main());
