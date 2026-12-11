<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Infrastructure\Legacy\ExternalLinkContentRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The link worker's realm recheck through the production is_realm_allowed()
 * and its session realm cache, as bin/legacy-external-link.php runs it with
 * CACTI_LINK_SYNC_PERMISSIONS. Each case is one worker process.
 */
final class ExternalLinkWorkerRealmTest extends TestCase
{
    /** @return iterable<string, array{bool, int, bool, int, bool}> cached realm, cached epoch, stored grant, stored epoch, admitted */
    public static function caches(): iterable
    {
        yield 'committed grant replaces a cached denial' => [false, 0, true, 1, true];
        yield 'committed revocation replaces a cached grant' => [true, 1, false, 2, false];
        yield 'unchanged epoch keeps a cached denial' => [false, 0, true, 0, false];
        yield 'first lookup reads the stored grant' => [null, 0, true, 0, true];
        yield 'first lookup reads the stored denial' => [null, 0, false, 0, false];
        yield 'epoch wrap is a change' => [false, 4294967295, true, 0, true];
    }

    #[DataProvider('caches')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheWorkerUsesTheCurrentPermissionEpoch(?bool $cached, int $cachedEpoch, bool $granted, int $epoch, bool $admitted): void
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/link-worker-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include/content', 0700, true);
        file_put_contents($directory . '/include/content/page.php', '<?php print "content";');
        try {
            $GLOBALS['db'] = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $GLOBALS['db']->exec("CREATE TABLE user_auth (id INTEGER, enabled TEXT, reset_perms INTEGER); INSERT INTO user_auth VALUES (9, 'on', $epoch);
                CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER);
                CREATE TABLE user_auth_group (id INTEGER, enabled TEXT); CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER);
                CREATE TABLE user_auth_group_members (user_id INTEGER, group_id INTEGER);
                CREATE TABLE external_links (id INTEGER, contentfile TEXT); INSERT INTO external_links VALUES (1, 'page.php')");
            if ($granted) {
                $GLOBALS['db']->exec('INSERT INTO user_auth_realm VALUES (9, 10001)');
            }
            $GLOBALS['config'] = ['base_path' => $directory, 'cacti_db_version' => '1.2.32'];
            define('CACTI_LINK_SYNC_PERMISSIONS', true);
            eval(<<<'PHP'
                function db_fetch_cell_prepared($sql, $parameters = [])
                {
                    $query = $GLOBALS['db']->prepare($sql);
                    $query->execute($parameters);
                    return $query->fetchColumn();
                }

                function db_fetch_row_prepared($sql, $parameters = [])
                {
                    $query = $GLOBALS['db']->prepare($sql);
                    $query->execute($parameters);
                    return $query->fetch(\PDO::FETCH_ASSOC) ?: [];
                }

                function db_execute_prepared($sql, $parameters = [])
                {
                    return $GLOBALS['db']->prepare($sql)->execute($parameters);
                }

                function db_table_exists($name)
                {
                    return true;
                }

                function read_config_option($name, $force = false)
                {
                    return ['auth_method' => '1'][$name] ?? '';
                }

                function get_guest_account()
                {
                    return 0;
                }

                function cacti_version_compare($a, $b, $operator)
                {
                    return version_compare($a, $b, $operator);
                }
                PHP);
            require_once $root . '/tests/Helpers/PhpSource.php';
            foreach (['lib/auth.php' => ['is_realm_allowed', 'is_user_perms_valid'], 'lib/functions.php' => ['kill_session_var', 'cacti_path_is_within', 'cacti_normalize_windows_path']] as $file => $functions) {
                $source = file_get_contents($root . '/' . $file);
                self::assertIsString($source);
                foreach ($functions as $function) {
                    eval(test_php_function_source($source, $function));
                }
            }
            $_SESSION = ['sess_user_id' => 9, 'sess_user_perms_key' => $cachedEpoch, 'sess_user_realms' => $cached === null ? [] : [10001 => $cached]];

            ob_start();
            try {
                $result = (new ExternalLinkContentRuntime())->render(1, $directory);
                self::assertTrue($admitted, 'The worker admitted a viewer whose realm it should refuse.');
                self::assertSame(['found' => true, 'html' => 'content'], $result);
            } catch (\RuntimeException $error) {
                self::assertFalse($admitted, 'The worker refused an admitted viewer.');
                self::assertSame('External link access was revoked.', $error->getMessage());
            } finally {
                $printed = ob_get_clean();
            }
            // The worker answers in its envelope; it never prints the redirect marker.
            self::assertSame('', $printed);
            self::assertSame($admitted, $_SESSION['sess_user_realms'][10001]);
            self::assertSame($epoch, (int) $_SESSION['sess_user_perms_key']);
        } finally {
            unlink($directory . '/include/content/page.php');
            rmdir($directory . '/include/content');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
}
