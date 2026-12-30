# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
"""Fixture checks that the entry-point classifier fails closed.

Each case is a page shape that must never be certified as gated or harmless.
A regression here would let the baseline record a wrong gate without the
unknown row that stops CI. The cases run through classify_entry_points.php
the way the generator calls it, one fixture tree per case.
"""
import json
import os
import subprocess
import sys
import tempfile
import shutil
import re
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parent))
import build_entry_point_inventory as inventory  # noqa: E402

GATED = "<?php\ninclude('./include/auth.php');\n"
AUTH = "include('./include/auth.php');\n"
CLI = "include('./include/cli_check.php');\n"

# page.php source -> the gate it must get.
CASES = {
    'baseline gated page': (GATED, 'realm:3'),
    'auth include inside a condition': (
        "<?php\nif (isset($_GET['x'])) { include('./include/auth.php'); }\n", 'unknown'),
    'side effect before the auth include': (
        "<?php\nfile_put_contents('/tmp/x', 'y');\n" + AUTH, 'unknown'),
    'array literal hiding a call': ("<?php\n$x = [rewrite_state()];\n", 'unknown'),
    'CLI include inside a condition': (
        "<?php\nif (!isset($_GET['k'])) { include('./include/cli_check.php'); }\n", 'unknown'),
    'write before the CLI include': (
        "<?php\nunlink($_GET['f']);\n" + CLI, 'unknown'),
    'call inside an early-exit condition': (
        "<?php\nif (!db_execute('DELETE FROM user_auth')) { exit; }\n" + AUTH, 'unknown'),
    'else branch ahead of an exit': (
        "<?php\nif ($a) { unlink($_GET['f']); } else if (1) { exit; }\n" + AUTH, 'unknown'),
    'call inside an exit condition before the CLI include': (
        "<?php\nif (unlink($_GET['f'])) { exit; }\n" + CLI, 'unknown'),
    'unreviewed library ahead of the auth include': (
        "<?php\ninclude_once('lib/evil.php');\n" + AUTH, 'unknown'),
    'reviewed preamble before the auth include': (
        "<?php\nob_start();\n$guest_account = true;\n" + AUTH, 'guest-or-realm:3'),
    'reviewed refusal before the auth include': (
        "<?php\nif (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {\n\thttp_response_code(405);\n\texit;\n}\n" + AUTH, 'realm:3'),
    'token refusal before the auth include': (
        "<?php\nif (!is_string($_POST['_csrf_token'] ?? null)) {\n\thttp_response_code(403);\n\texit;\n}\n" + AUTH, 'realm:3'),
    'token chain refusal before the auth include': (
        "<?php\nif (!is_string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf_token'] ?? $_POST['__csrf_magic'] ?? null)) {\n"
        "\thttp_response_code(403);\n\texit;\n}\n" + AUTH, 'realm:3'),
    'token chain ending in a call before the auth include': (
        "<?php\nif (!is_string($_POST['_csrf_token'] ?? unlink($_GET['f']))) {\n\texit;\n}\n" + AUTH, 'unknown'),
    'token chain through another global before the auth include': (
        "<?php\nif (!is_string($_SERVER['HTTP_X'] ?? $_GET['t'] ?? null)) {\n\texit;\n}\n" + AUTH, 'unknown'),
    'token chain through a server value that is not a header': (
        "<?php\nif (!is_string($_SERVER['DOCUMENT_ROOT'] ?? null)) {\n\texit;\n}\n" + AUTH, 'unknown'),
}

# Constructs the regex lexer misread as inert or gated.
NEW_CASES = {
    'braced namespace with a call': ("<?php\nnamespace X {\n\tsystem($_GET['c']);\n}\n", 'unknown'),
    'declare block with a call': ("<?php\ndeclare(ticks=1) {\n\tunlink($_GET['f']);\n}\n", 'unknown'),
    'declare block before the auth include': (
        "<?php\ndeclare(ticks=1) {\n\tunlink($_GET['f']);\n}\n" + AUTH, 'unknown'),
    'define with a computed value': ("<?php\ndefine('X', file_put_contents('/tmp/x', 'y'));\n", 'unknown'),
    'define with a computed value before the auth include': (
        "<?php\ndefine('X', unlink($_GET['f']));\n" + AUTH, 'unknown'),
    'error_reporting with a computed argument': ("<?php\nerror_reporting(unlink($_GET['f']));\n", 'unknown'),
    'call inside string interpolation': ("<?php\n$x = \"{$f($_GET['x'])}\";\n", 'unknown'),
    'interpolated call before the auth include': ("<?php\n$x = \"{$f($_GET['x'])}\";\n" + AUTH, 'unknown'),
    'CLI guard with an else branch': (
        "<?php\nif (php_sapi_name() !== 'cli') {\n\texit;\n} else {\n\tunlink($_GET['f']);\n}\n", 'unknown'),
    'auth include inside a try block': ("<?php\ntry {\n\t" + AUTH + "} catch (Exception $e) {\n}\n", 'unknown'),
    'auth include assigned from a ternary': (
        "<?php\n$_GET['x'] ? include('./include/auth.php') : null;\n", 'unknown'),
    'gated page that does not parse': (GATED + "function (\n", 'unknown'),
    # isset() is true for false, so the guest path still applies.
    'guest flag set to false': ("<?php\n$guest_account = false;\n" + AUTH, 'guest-or-realm:3'),
    'guest flag set to null': ("<?php\n$guest_account = null;\n" + AUTH, 'realm:3'),
    # Included from a function, global makes the literal write a global one.
    'global with a literal write before the auth include': ("<?php\nglobal $x;\n$x = 1;\n" + AUTH, 'unknown'),
    'global with a literal write': ("<?php\nglobal $x;\n$x = 'a';\n", 'unknown'),
    'global naming the guest flag': ("<?php\nglobal $guest_account;\n" + AUTH, 'unknown'),
    'global nothing writes before the auth include': ("<?php\nglobal $x;\n" + AUTH, 'realm:3'),
}

FRAGMENT_EFFECTS = {
    'top-level write': "<?php\ndb_execute('DELETE FROM x');\n",
    'dynamic include': "<?php\ninclude($_REQUEST['p']);\n",
    'eval': "<?php\neval($_POST['c']);\n",
}
NEW_FRAGMENT_EFFECTS = {
    'eval inside string interpolation': "<?php\n$x = \"{${eval($_POST['c'])}}\";\n",
    'include of an interpolated path': "<?php\ninclude \"$dir/x.php\";\n",
    'dynamic include inside a block': "<?php\nif ($a) {\n\tinclude($_GET['p']);\n}\n",
    'dynamic function call': "<?php\n$f($_GET['x']);\n",
    'method call': "<?php\n$obj->save();\n",
    'nullsafe method call': "<?php\n$obj?->save();\n",
    'static call': "<?php\nFoo::write();\n",
    'constructor': "<?php\n$w = new Writer();\n",
    'callable handed to call_user_func': "<?php\ncall_user_func('unlink', $_GET['f']);\n",
    'callable handed to array_map': "<?php\narray_map('unlink', $_GET['f']);\n",
    # Reviewed for include/session.php only, so it does not carry over.
    'reviewed call in another file': "<?php\nregister_shutdown_function('session_write_close');\n",
    'call to a function it declares': "<?php\nfunction top_level_mutation() {\n\tunlink('/tmp/x');\n}\ntop_level_mutation();\n",
    'call to a function a file it includes declares': "<?php\ninclude('./lib/helpers.php');\nhelper();\n",
    'unreviewed builtin': "<?php\nignore_user_abort(true);\n",
    'call to a function nothing declares': "<?php\nextension_only_call();\n",
    'effect behind a call that does not always run': "<?php\nif (1 || helper()) {\n\tunlink($_GET['f']);\n}\n",
    # The effect is in the included file, which the fragment's pin does not cover.
    'include of a file with top-level code': "<?php\ninclude('./lib/evil.php');\n",
    'echo of request data': "<?php\necho $_SERVER['HTTP_COOKIE'];\n",
    'echo of a literal joined to a variable': "<?php\necho 'a' . $x;\n",
    'print of a variable': "<?php\nprint $x;\n",
    'exit with a variable': "<?php\nexit($x);\n",
    # Reviewed for include/runtime.php only, so it does not carry over.
    'reviewed output in another file': "<?php\n$message = 'x';\necho $message;\n",
}
# helper() is declared only in lib/helpers.php, which a direct request of the
# fragment never loads, so PHP stops there and the unlink never runs.
# A require built from $config is not assumed to end a direct request: no
# fragment's is reviewed as halting, so code after it stays reachable.
HALTING = "<?php\nrequire_once($config['include_path'] . '/vendor/example/conf.php');\nsystem($_GET['c']);\n"
NOT_HALTING = "<?php\nrequire_once(__DIR__ . '/vendor/example/conf.php');\nsystem($_GET['c']);\n"
# include/csrf.php declares functions only; a direct request runs nothing.
CSRF_DECLARATIONS = ("<?php\nuse Kadupul\\Platform\\Infrastructure\\Legacy\\LegacyRequestForgeryGuard;\n"
                     "function kadupul_csrf_enforce(): void\n{\n\tif (!LegacyRequestForgeryGuard::admits($_SERVER, $_POST, false, LegacyRequestForgeryGuard::protection())) {\n\t\texit;\n\t}\n}\n")
FRAGMENT_INCLUDES_DECLARATIONS = "<?php\ninclude('./lib/declarations.php');\n"
# include/auth.php withdraws $guest_account from one page, nested as it ships.
GUEST_REFUSAL = ("<?php\nif ($auth_method != 0) {\n\tif (%s) {\n\t\tunset($guest_account);\n\t}\n}\n")
GUEST_REFUSAL_CASES = {
    'withdrawn from the page': ("isset($guest_account) && get_current_page() == 'page.php' && "
                                "(empty($_SESSION['sess_user_id']) || $_SESSION['sess_user_id'] == get_guest_account())", 'realm:3'),
    'withdrawn from another page': ("isset($guest_account) && get_current_page() == 'other.php' && "
                                    "(empty($_SESSION['sess_user_id']) || $_SESSION['sess_user_id'] == get_guest_account())",
                                    'guest-or-realm:3'),
    'withdrawn only from logged-in guests': ("isset($guest_account) && get_current_page() == 'page.php' && "
                                             "$_SESSION['sess_user_id'] == get_guest_account()", 'guest-or-realm:3'),
}
FRAGMENT_HALTS = "<?php\n$x = helper();\nunlink($_GET['f']);\n"
FRAGMENT_TEXT = "<?php\n$label = 'PHP Mail() and `quoted` text';\necho 'PHP Mail() and `quoted` text', 1;\n"
RUNTIME = "<?php\nif (PHP_VERSION_ID < 80400) {\n\t$message = 'too old';\n\techo $message;\n\texit(1);\n}\n"

# remote_agent.php is self-gated on !remote_client_authorized().
SELF_GATED = "<?php\nrequire(__DIR__ . '/include/global.php');\n%sif (!remote_client_authorized()) {\n\texit;\n}\n"
SELF_GATED_MOVED = {
    'check only in a comment': "<?php\nrequire(__DIR__ . '/include/global.php');\n// if (!remote_client_authorized()) {}\n",
    'check only in a function body': "<?php\nfunction f() {\n\tif (!remote_client_authorized()) {\n\t\texit;\n\t}\n}\n",
}
# The check counts only in its reviewed guard shape: the whole condition of a
# statement that stops the request on the refused side.
BOOT = "<?php\nrequire(__DIR__ . '/include/global.php');\n"
REFUSE = "if (!remote_client_authorized()) {\n\t%s\n}\n"
SESSION_SWITCH = "switch ($_GET['a']) {\n\tcase 'x':\n\t\t%s\n\tdefault:\n\t\tif (!isset($_SESSION['sess_user_id'])) {\n\t\t\texit;\n\t\t}\n}\n"
REALM_IF = "if (is_realm_allowed($page['id'] + 10000)) {\n\tprint 1;\n}%s\n"
SELF_GATED_SHAPES = {
    'realtime guest has an explicit realm refusal': (
        'graph_realtime.php', "<?php\n$guest_account = true;\n" + AUTH +
        "if ($user_id < 1 || !is_realm_allowed(25)) { http_response_code(403); exit; }\n", 'realm:25'),
    'realtime guest exemption is not the reviewed realm guard': (
        'graph_realtime.php', "<?php\n$guest_account = true;\n" + AUTH +
        "if (!$is_guest && !is_realm_allowed(25)) { http_response_code(403); exit; }\n", 'unknown'),
    'realtime guard comment grants nothing': (
        'graph_realtime.php', "<?php\n$guest_account = true;\n" + AUTH +
        "// if ($user_id < 1 || !is_realm_allowed(25)) { exit; }\n", 'unknown'),
    'realtime guard in a function grants nothing': (
        'graph_realtime.php', "<?php\n$guest_account = true;\n" + AUTH +
        "function f() { if ($user_id < 1 || !is_realm_allowed(25)) { exit; } }\n", 'unknown'),

    'refusal that exits': ('remote_agent.php', BOOT + REFUSE % 'exit;', 'anonymous-allowed'),
    'refusal that returns': ('remote_agent.php', BOOT + REFUSE % 'return;', 'anonymous-allowed'),
    'refusal that throws': ('remote_agent.php', BOOT + REFUSE % 'throw new Exception();', 'anonymous-allowed'),
    'discarded check': ('remote_agent.php', BOOT + '!remote_client_authorized();\n', 'unknown'),
    'check under another condition': (
        'remote_agent.php', BOOT + 'if ($x) {\n\t' + REFUSE % 'exit;' + '}\n', 'unknown'),
    'refusal that carries on': ('remote_agent.php', BOOT + REFUSE % "print 'denied';", 'unknown'),
    # Only statements at the top of the refusal body count as stopping it.
    'refusal whose exit is nested': ('remote_agent.php', BOOT + REFUSE % 'if ($flag) {\n\t\texit;\n\t}', 'unknown'),
    'check joined to another condition': (
        'remote_agent.php', BOOT + 'if (!remote_client_authorized() && $x) {\n\texit;\n}\n', 'unknown'),
    'refusal with an else branch': (
        'remote_agent.php', BOOT + (REFUSE % 'exit;').rstrip() + " else {\n\tprint 1;\n}\n", 'unknown'),
    'switch whose other case exits': ('auth_changepassword.php', BOOT + SESSION_SWITCH % 'exit;', 'authenticated'),
    'switch whose other case falls through': ('auth_changepassword.php', BOOT + SESSION_SWITCH % 'print 1;', 'unknown'),
    'switch whose other case breaks before exit': (
        'auth_changepassword.php', BOOT + SESSION_SWITCH % 'break;\n\t\texit;', 'unknown'),
    'admission whose else exits': ('link.php', BOOT + REALM_IF % ' else {\n\texit;\n}', 'realm:10000+id'),
    'admission without an else': ('link.php', BOOT + REALM_IF % '', 'unknown'),
    'admission whose else carries on': ('link.php', BOOT + REALM_IF % " else {\n\tprint 'no';\n}", 'unknown'),
}

SESSION = '''<?php
namespace Kadupul\\IdentityAccess\\Infrastructure\\Legacy;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
use Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess;
final class LegacyAuthenticatedSession implements ConsoleAccess, AuthenticatedAccess
{
    public function authenticatedActor(): ?Actor { return new Actor(); }

    public function consoleActor(): ?Actor
    {
        $id = 1;
        return $this->hasRealm($id, 8) ? new Actor() : null;
    }

    public function canManageDevices(Actor $actor): bool
    {
        return $this->hasRealm($actor->id, 3);
    }
}
'''
CONTROLLER = '''<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
use Symfony\\Component\\HttpFoundation\\BinaryFileResponse;
use Symfony\\Component\\HttpFoundation\\JsonResponse;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\HttpFoundation\\StreamedResponse;
use Symfony\\Component\\Routing\\Attribute\\Route;
final class TwoActions
{
    public function __construct(private ConsoleAccess $access) {}

    #[Route('/a', name: 'a')]
    public function checked(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/b', name: 'b')]
    public function open(): Response
    {
        return new Response();
    }

    #[Route('/discarded', name: 'discarded')]
    public function discarded(): Response
    {
        $this->access->consoleActor();
        return new Response();
    }

    #[Route('/unguarded', name: 'unguarded')]
    public function unguarded(): Response
    {
        $actor = $this->access->consoleActor();
        return new Response((string) $actor?->id);
    }

    #[Route('/late-guard', name: 'late_guard')]
    public function lateGuard(Sites $sites): Response
    {
        $actor = $this->access->consoleActor();
        $sites->unchecked();
        if ($actor === null) {
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/logged-only', name: 'logged_only')]
    public function loggedOnly(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            error_log('no actor');
        }
        return new Response();
    }

    #[Route('/effect-first', name: 'effect_first')]
    public function effectFirst(Sites $sites): Response
    {
        $sites->unchecked();
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/nested-guard', name: 'nested_guard')]
    public function nestedGuard(Sites $sites): Response
    {
        if ($this->access !== null) {
            $actor = $this->access->consoleActor();
            if ($actor === null) {
                return new Response('', 401);
            }
        }
        $sites->unchecked();
        return new Response();
    }

    #[Route('/effect-in-guard', name: 'effect_in_guard')]
    public function effectInGuard(Sites $sites): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            $sites->unchecked();
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/effect-before-null-check', name: 'effect_before_null_check')]
    public function effectBeforeNullCheck(Sites $sites): Response
    {
        $actor = $this->access->consoleActor();
        if ($sites->unchecked() || $actor === null) {
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/effect-in-device-guard', name: 'effect_in_device_guard')]
    public function effectInDeviceGuard(Sites $sites): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new Response('', 401);
        }
        if (!$this->access->canManageDevices($actor)) {
            $sites->unchecked();
            return new Response('', 403);
        }
        return new Response();
    }

    #[Route('/effect-before-device-check', name: 'effect_before_device_check')]
    public function effectBeforeDeviceCheck(Sites $sites): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new Response('', 401);
        }
        if ($sites->unchecked() || !$this->access->canManageDevices($actor)) {
            return new Response('', 403);
        }
        return new Response();
    }

    #[Route('/devices', name: 'devices')]
    public function devices(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null || !$this->access->canManageDevices($actor)) {
            return new Response('', 403);
        }
        return new Response();
    }

    #[Route('/devices-split', name: 'devices_split')]
    public function devicesSplit(): Response
    {
        $actor = $this->access->consoleActor();
        if (null === $actor) {
            throw new \\RuntimeException();
        }
        if (!$this->access->canManageDevices($actor)) {
            throw new \\RuntimeException();
        }
        return new Response();
    }

    #[Route('/json-refusal', name: 'json_refusal')]
    public function jsonRefusal(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new JsonResponse([], 401);
        }
        return new Response();
    }

    // The callback runs while the refused response is sent.
    #[Route('/streamed-refusal', name: 'streamed_refusal')]
    public function streamedRefusal(callable $callback): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new StreamedResponse($callback, 401);
        }
        return new Response();
    }

    #[Route('/file-refusal', name: 'file_refusal')]
    public function fileRefusal(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new BinaryFileResponse('/etc/hostname', 401);
        }
        return new Response();
    }

    #[Route('/devices-discarded', name: 'devices_discarded')]
    public function devicesDiscarded(): Response
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return new Response('', 401);
        }
        $this->access->canManageDevices($actor);
        return new Response();
    }
}
'''
# The used case checks access in one method; the action calls the other.
SERVICE = '''<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
final class Sites
{
    public function __construct(private ConsoleAccess $access) {}

    public function checked(): void
    {
        $actor = $this->access->consoleActor();
        if (!$actor) {
            throw new \\RuntimeException();
        }
    }

    public function unchecked(): void
    {
    }

    public function effectBeforeThrow(): void
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            $this->unchecked();
            throw new \\RuntimeException();
        }
    }

    // A callee's catch that returns hands control back to the action.
    public function catchReturns(): void
    {
        try {
            $this->checked();
        } catch (\\RuntimeException) {
            return;
        }
    }

    public function earlyReturn(bool $flag): void
    {
        if ($flag) {
            return;
        }
        $this->checked();
    }

    // A return leaves only this method; the action carries on.
    public function returnsOnNull(): void
    {
        $actor = $this->access->consoleActor();
        if ($actor === null) {
            return;
        }
    }
}
'''
SERVICE_CONTROLLER = '''<?php
namespace Kadupul\\Fixture;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\Routing\\Attribute\\Route;
final class ServiceActions
{
    #[Route('/via-unchecked', name: 'via_unchecked')]
    public function viaUnchecked(Sites $sites): Response
    {
        $sites->unchecked();
        return new Response();
    }

    #[Route(
        '/via-checked',
        name: 'via_checked',
        methods: ['GET'],
    )]
    public function viaChecked(Sites $sites): Response
    {
        $sites->checked();
        return new Response();
    }

    #[Route('/via-return', name: 'via_return')]
    public function viaReturn(Sites $sites): Response
    {
        $sites->returnsOnNull();
        return new Response();
    }

    #[Route('/free-call-first', name: 'free_call_first')]
    public function freeCallFirst(Sites $sites): Response
    {
        unlink('/tmp/x');
        $sites->checked();
        return new Response();
    }

    #[Route('/static-call-first', name: 'static_call_first')]
    public function staticCallFirst(Sites $sites): Response
    {
        Wiper::wipe();
        $sites->checked();
        return new Response();
    }

    #[Route('/new-first', name: 'new_first')]
    public function newFirst(Sites $sites): Response
    {
        (new Wiper())->run();
        $sites->checked();
        return new Response();
    }

    #[Route('/effect-in-arguments', name: 'effect_in_arguments')]
    public function effectInArguments(Sites $sites): Response
    {
        $sites->checked(unlink('/tmp/x'));
        return new Response();
    }

    #[Route('/conditional-call', name: 'conditional_call')]
    public function conditionalCall(Sites $sites, bool $flag): Response
    {
        if ($flag) {
            $sites->checked();
        }
        return new Response();
    }

    #[Route('/effect-in-catch', name: 'effect_in_catch')]
    public function effectInCatch(Sites $sites): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException) {
            unlink('/tmp/x');
        }
        return new Response();
    }

    #[Route('/via-effect-before-throw', name: 'via_effect_before_throw')]
    public function viaEffectBeforeThrow(Sites $sites): Response
    {
        $sites->effectBeforeThrow();
        return new Response();
    }

    #[Route('/catch-swallows', name: 'catch_swallows')]
    public function catchSwallows(Sites $sites): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException) {
            $status = 502;
        }
        $sites->unchecked();
        return new Response();
    }

    #[Route('/catch-empty', name: 'catch_empty')]
    public function catchEmpty(Sites $sites): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException) {
        }
        return new Response();
    }

    #[Route('/via-callee-catch', name: 'via_callee_catch')]
    public function viaCalleeCatch(Sites $sites): Response
    {
        $sites->catchReturns();
        return new Response();
    }

    #[Route('/pure-then-checked', name: 'pure_then_checked')]
    public function pureThenChecked(Sites $sites): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $count = is_array($headers) ? 1 : 0;
            $sites->checked();
        } catch (\\RuntimeException $error) {
            return new Response($error->getMessage(), 401, $headers);
        }
        return new Response();
    }

    // getMessage() is a pure read only on the exception the catch binds.
    #[Route('/message-from-other', name: 'message_from_other')]
    public function messageFromOther(Sites $sites, $writer): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException $error) {
            return new Response($writer->getMessage(), 401);
        }
        return new Response();
    }

    #[Route('/message-after-rebind', name: 'message_after_rebind')]
    public function messageAfterRebind(Sites $sites, $writer): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException $error) {
            $error = $writer;
            return new Response($error->getMessage(), 401);
        }
        return new Response();
    }

    #[Route('/message-after-foreach', name: 'message_after_foreach')]
    public function messageAfterForeach(Sites $sites, array $writers): Response
    {
        try {
            $sites->checked();
        } catch (\\RuntimeException $error) {
            foreach ($writers as $error) {
            }
            return new Response($error->getMessage(), 401);
        }
        return new Response();
    }

    #[Route('/via-early-return', name: 'via_early_return')]
    public function viaEarlyReturn(Sites $sites, bool $flag): Response
    {
        $sites->earlyReturn($flag);
        return new Response();
    }

    #[Route('/after-other-call', name: 'after_other_call')]
    public function afterOtherCall(Sites $sites): Response
    {
        $sites->unchecked();
        $sites->checked();
        return new Response();
    }
}
'''
# A query that only returns the actor passes the guard duty to its caller.
WHO = '''<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
final class Who
{
    public function __construct(private ConsoleAccess $access) {}

    public function __invoke(): ?Actor
    {
        return $this->access->consoleActor();
    }
}
'''
WHO_CONTROLLER = '''<?php
namespace Kadupul\\Fixture;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\Routing\\Attribute\\Route;
final class WhoActions
{
    #[Route('/who-guarded', name: 'who_guarded')]
    public function guarded(Who $who): Response
    {
        $actor = $who();
        if (is_null($actor)) {
            return new Response('', 401);
        }
        return new Response();
    }

    #[Route('/who-discarded', name: 'who_discarded')]
    public function discarded(Who $who): Response
    {
        $who();
        return new Response();
    }

    // Reviewed by name, but the review needs the actor to be read at all.
    #[Route('/session', name: 'session')]
    public function session(Who $who): Response
    {
        $who();
        return new Response();
    }
}
'''
# A query that throws on refusal, handed as a callable to a helper that turns
# the throw into a response, which the action returns.
CHECKED_QUERY = '''<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
final class CheckedQuery
{
    public function __construct(private ConsoleAccess $access) {}

    public function __invoke(array $ids): array
    {
        $actor = $this->access->consoleActor();
        if ($actor === null || !$this->access->canManageDevices($actor)) {
            throw new \\RuntimeException();
        }
        return [];
    }
}
'''
SELECTION = '''<?php
namespace Kadupul\\Fixture;
use Symfony\\Component\\HttpFoundation\\Request;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\HttpFoundation\\StreamedResponse;
final class Selection
{
    public function prepare(Request $request, callable $prepare): array|Response
    {
        try {
            $ids = $request->query->all();
            $rows = $prepare($ids);
            return [$rows];
        } catch (\\RuntimeException $error) {
            return $this->deny($error->getMessage());
        }
    }

    public function catchesNull(Request $request, callable $prepare): ?array
    {
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return null;
        }
        return $rows;
    }

    public function effectFirst(Request $request, callable $prepare): array|Response
    {
        unlink('/tmp/x');
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return $this->deny('');
        }
        return $rows;
    }

    public function earlyReturn(Request $request, callable $prepare): array|Response
    {
        if ($request->isMethod('HEAD')) {
            return [];
        }
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return $this->deny('');
        }
        return $rows;
    }

    public function streamed(Request $request, callable $prepare, callable $callback): array|Response
    {
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return new StreamedResponse($callback, 403);
        }
        return $rows;
    }

    public function nullableDeny(Request $request, callable $prepare): array|Response|null
    {
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return $this->maybeDeny();
        }
        return $rows;
    }

    public function publicDeny(Request $request, callable $prepare): array|Response
    {
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return $this->openDeny();
        }
        return $rows;
    }

    public function impureDeny(Request $request, callable $prepare): array|Response
    {
        try {
            $rows = $prepare([]);
        } catch (\\RuntimeException) {
            return $this->loggedDeny();
        }
        return $rows;
    }

    private function deny(string $message): Response
    {
        return new Response($message, 403);
    }

    private function maybeDeny(): ?Response
    {
        return null;
    }

    public function openDeny(): Response
    {
        return new Response('', 403);
    }

    private function loggedDeny(): Response
    {
        unlink('/tmp/x');
        return new Response('', 403);
    }
}
'''
HANDED_ACTION = '''
    #[Route('/%s', name: '%s')]
    public function %s(Request $request, CheckedQuery $query, Selection $selection, Sites $sites, $other, callable $callback): Response
    {
%s
        return new Response();
    }
'''
GUARD = '''        if ($prepared instanceof Response) {
            return $prepared;
        }'''
HANDED = {
    'handed': ('$prepared = $selection->prepare($request, $query);\n' + GUARD, 'symfony:handed'),
    'handed-unguarded': ('$prepared = $selection->prepare($request, $query);', 'unknown'),
    'handed-late-guard': ('$prepared = $selection->prepare($request, $query);\n$sites->unchecked();\n' + GUARD, 'unknown'),
    'handed-other-guard': ('$prepared = $selection->prepare($request, $query);\n' + GUARD.replace('($prepared', '($other'), 'unknown'),
    'handed-returns-other': ('$prepared = $selection->prepare($request, $query);\n' + GUARD.replace('return $prepared', 'return $other'), 'unknown'),
    'handed-rebound': ('$query = $other;\n$prepared = $selection->prepare($request, $query);\n' + GUARD, 'unknown'),
    'handed-untyped': ('$prepared = $selection->prepare($request, $other);\n' + GUARD, 'unknown'),
    'handed-null-catch': ('$prepared = $selection->catchesNull($request, $query);\n' + GUARD, 'unknown'),
    'handed-effect-first': ('$prepared = $selection->effectFirst($request, $query);\n' + GUARD, 'unknown'),
    'handed-early-return': ('$prepared = $selection->earlyReturn($request, $query);\n' + GUARD, 'unknown'),
    'handed-streamed': ('$prepared = $selection->streamed($request, $query, $callback);\n' + GUARD, 'unknown'),
    'handed-nullable-deny': ('$prepared = $selection->nullableDeny($request, $query);\n' + GUARD, 'unknown'),
    'handed-public-deny': ('$prepared = $selection->publicDeny($request, $query);\n' + GUARD, 'unknown'),
    'handed-impure-deny': ('$prepared = $selection->impureDeny($request, $query);\n' + GUARD, 'unknown'),
}
HANDED_CONTROLLER = '''<?php
namespace Kadupul\\Fixture;
use Symfony\\Component\\HttpFoundation\\Request;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\Routing\\Attribute\\Route;
final class HandedActions
{%s}
''' % ''.join(HANDED_ACTION % (route, route.replace('-', '_'), route.replace('-', '_'),
                               '\n'.join('        ' + line.strip() if not line.startswith('        ') else line
                                         for line in body.split('\n')))
              for route, (body, _) in HANDED.items())
ALIASED_CONTROLLER = '''<?php
namespace Kadupul\\Fixture;
use Symfony\\Component\\Routing\\Attribute\\Route as Path;
final class Aliased
{
    #[Path('/aliased', name: 'aliased')]
    public function open(): Response
    {
        return new Response();
    }
}
'''
ROUTES = {
    'app.php/a': 'symfony:a',
    'app.php/b': 'unknown',
    'app.php/discarded': 'unknown',
    'app.php/unguarded': 'unknown',
    'app.php/late-guard': 'unknown',
    'app.php/logged-only': 'unknown',
    'app.php/devices': 'symfony:devices',
    'app.php/devices-split': 'symfony:devices_split',
    'app.php/devices-discarded': 'symfony:devices_discarded',
    'app.php/via-unchecked': 'unknown',
    'app.php/via-checked': 'symfony:via_checked',
    'app.php/via-return': 'unknown',
    'app.php/after-other-call': 'unknown',
    'app.php/free-call-first': 'unknown',
    'app.php/static-call-first': 'unknown',
    'app.php/new-first': 'unknown',
    'app.php/effect-in-arguments': 'unknown',
    'app.php/conditional-call': 'unknown',
    'app.php/effect-in-catch': 'unknown',
    'app.php/pure-then-checked': 'symfony:pure_then_checked',
    'app.php/message-from-other': 'unknown',
    'app.php/message-after-rebind': 'unknown',
    'app.php/message-after-foreach': 'unknown',
    'app.php/catch-swallows': 'unknown',
    'app.php/effect-in-guard': 'unknown',
    'app.php/effect-before-null-check': 'unknown',
    'app.php/effect-in-device-guard': 'symfony:effect_in_device_guard',
    'app.php/effect-before-device-check': 'symfony:effect_before_device_check',
    'app.php/via-effect-before-throw': 'unknown',
    'app.php/catch-empty': 'unknown',
    'app.php/via-callee-catch': 'unknown',
    'app.php/effect-first': 'unknown',
    'app.php/nested-guard': 'unknown',
    'app.php/who-guarded': 'symfony:who_guarded',
    'app.php/who-discarded': 'unknown',
    'app.php/session': 'unknown',
    'app.php/json-refusal': 'symfony:json_refusal',
    'app.php/streamed-refusal': 'unknown',
    'app.php/file-refusal': 'unknown',
    'app.php/via-early-return': 'unknown',
    **{'app.php/' + route: expected for route, (_, expected) in HANDED.items()},
}
# canManageDevices() counts only in a guard on the checked actor.
GRANTS = {
    'app.php/a': 'ConsoleAccess realm 8',
    'app.php/devices': 'ConsoleAccess realm 8 + realm 3',
    'app.php/devices-split': 'ConsoleAccess realm 8 + realm 3',
    'app.php/devices-discarded': 'ConsoleAccess realm 8',
    'app.php/who-guarded': 'ConsoleAccess realm 8',
    'app.php/effect-in-device-guard': 'ConsoleAccess realm 8',
    'app.php/effect-before-device-check': 'ConsoleAccess realm 8',
    'app.php/handed': 'ConsoleAccess realm 8 + realm 3',
}

REALMS = "<?php\n$user_auth_realm_filenames = array(\n\t'page.php' => 3,\n\t\"dq.php\" => 3,\n\t'open.php' => -1,\n);\n"
UNREADABLE_REALMS = {
    'constant value': "<?php\n$user_auth_realm_filenames = array('page.php' => 3, 'x.php' => REALM_X);\n",
    'concatenated key': "<?php\n$user_auth_realm_filenames = array('page.php' => 3, 'a' . '.php' => 3);\n",
}


def tree(directory):
    root = Path(directory)
    for path, text in (('include/auth.php', '<?php\n'), ('include/cli_check.php', '<?php\n'),
                       ('include/global_arrays.php', REALMS), ('host.php', "<?php\ninclude('./fragment.php');\n"),
                       ('lib/evil.php', "<?php\nunlink('/tmp/x');\n"),
                       ('lib/helpers.php', "<?php\nfunction helper() {\n\tunlink('/tmp/x');\n}\n"),
                       ('lib/declarations.php', "<?php\nfunction declared() {\n}\n"),
                       ('include/vendor/example/conf.php', "<?php\n$GLOBALS['example']['x'] = 1;\n"),
                       ('csrf_host.php', "<?php\ninclude('./include/csrf.php');\n")):
        (root / path).parent.mkdir(parents=True, exist_ok=True)
        (root / path).write_text(text)
    return root


def run(root, served):
    files = sorted(str(p.relative_to(root)) for p in root.rglob('*.php'))
    return {row[0]: (row[1], row[2]) for row in inventory.classify(root, files, served)}


def gate(root, name, source):
    (root / name).write_text(source)
    return run(root, [name])[name]


def raw_classifier(request):
    return subprocess.run([os.environ.get('PHP', 'php'), str(inventory.CLASSIFIER)],
                          input=request if isinstance(request, str) else json.dumps(request),
                          capture_output=True, text=True)


def verify_inventory_pipeline():
    """Exercise tracked-file discovery, the real classifier and the CI verifier."""
    with tempfile.TemporaryDirectory(prefix='entry-point-pipeline-') as directory:
        root = Path(directory)
        security = root / 'tests/security'
        security.mkdir(parents=True)
        for name in ('build_entry_point_inventory.py', 'classify_entry_points.php',
                     'verify_entry_point_inventory.sh'):
            shutil.copyfile(inventory.ROOT / 'tests/security' / name, security / name)
        # The classifier uses the locked parser from this checkout. The fixture
        # repository tracks only its own inputs, not dependencies or these tools.
        (root / 'include').mkdir()
        (root / 'include/vendor').symlink_to(inventory.ROOT / 'include/vendor', target_is_directory=True)
        fixtures = {
            'gated.php': GATED,
            'include/auth.php': '<?php\n',
            'include/global_arrays.php': "<?php\n$user_auth_realm_filenames = ['gated.php' => 3, 'added.php' => 3];\n",
            'include/.htaccess': 'Require all denied\n',
            '.htaccess.dist': '# No additional opt-in denies in this fixture.\n',
            'tests/e2e/nginx.conf': 'location ~ ^/(include)(/|$) { return 404; }\n',
        }
        for path, text in fixtures.items():
            target = root / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(text)

        def command(arguments):
            return subprocess.run(arguments, cwd=root, capture_output=True, text=True,
                                  timeout=inventory.CLASSIFIER_TIMEOUT_SECONDS + 10)

        for arguments in (['git', 'init', '--quiet'], ['git', 'add', '--', *fixtures]):
            result = command(arguments)
            if result.returncode != 0:
                return ['pipeline fixture Git setup failed: ' + result.stderr]
        baseline = security / 'baselines/entry_points.baseline.tsv'
        baseline.parent.mkdir()
        generator = [sys.executable, str(security / 'build_entry_point_inventory.py')]
        verifier = ['bash', str(security / 'verify_entry_point_inventory.sh')]
        environment = {**os.environ, 'PYTHON': sys.executable}

        def check(condition, detail):
            if not condition:
                raise AssertionError(detail)

        def generate():
            result = command(generator)
            check(result.returncode == 0 and result.stderr == '', result.stderr or result.stdout)
            lines = result.stdout.splitlines()
            check(lines and lines[0] == 'entry\tgate\tdetail', result.stdout)
            rows = [line.split('\t') for line in lines[1:]]
            check(rows and all(len(row) == 3 for row in rows), result.stdout)
            check(len({row[0] for row in rows}) == len(rows), result.stdout)
            check(not (root / 'executed').exists(), 'classification executed the page')
            return result.stdout, {row[0]: row[1] for row in rows}

        def verify():
            result = subprocess.run(verifier, cwd=root, env=environment,
                                    capture_output=True, text=True,
                                    timeout=inventory.CLASSIFIER_TIMEOUT_SECONDS + 10)
            check(result.stderr == '', result.stderr)
            return result

        try:
            clean, rows = generate()
            check(rows == {'gated.php': 'realm:3', 'include/': 'web-server-denied'}, rows)
            baseline.write_text(clean)
            result = verify()
            check(result.returncode == 0 and result.stdout.startswith('OK:'), result.stdout)

            (root / 'added.php').write_text("<?php\nfile_put_contents(__DIR__ . '/executed', 'x');\n")
            # An untracked page is outside git ls-files; staging it must make
            # the same complete inventory command discover the missing gate.
            check(generate()[0] == clean, 'inventory included an untracked file')
            result = command(['git', 'add', '--', 'added.php'])
            check(result.returncode == 0, result.stderr)
            unknown, rows = generate()
            check(rows.get('added.php') == 'unknown', rows)
            result = verify()
            check(result.returncode == 1, result.stdout)
            check('ERROR: entry points without a recognised gate:' in result.stdout, result.stdout)
            check('ERROR: entry-point inventory drift detected:' in result.stdout, result.stdout)
            check('added.php' in result.stdout, result.stdout)

            # Refreshing the baseline cannot approve an unknown route.
            baseline.write_text(unknown)
            result = verify()
            check(result.returncode == 1, result.stdout)
            check('ERROR: entry points without a recognised gate:' in result.stdout, result.stdout)
            check('inventory drift detected' not in result.stdout, result.stdout)

            (root / 'added.php').write_text(GATED)
            corrected, rows = generate()
            check(rows.get('added.php') == 'realm:3' and 'unknown' not in rows.values(), rows)
            baseline.write_text(corrected)
            result = verify()
            check(result.returncode == 0 and result.stdout.startswith('OK:'), result.stdout)
        except (AssertionError, subprocess.SubprocessError, OSError) as error:
            return ['entry-point inventory pipeline: ' + str(error)]
    return []


def verify_installer_authentication_pins():
    project = Path(__file__).resolve().parents[2]
    classifier = inventory.CLASSIFIER.read_text()
    block = re.search(r'const INSTALLER_AUTHENTICATION_SOURCES = \[(.*?)\n\];', classifier, re.S)
    if block is None:
        return ['installer authentication source pins are missing'], 1
    paths = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1])
    if len(paths) < 10:
        return ['installer authentication handoff is incomplete'], 1
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='installer-authentication-pins-') as directory:
        root = tree(directory)
        (root / 'include/global_arrays.php').write_text(REALMS.replace("'page.php' => 3,", "'page.php' => 3, 'install.php' => 26,"))
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        entries = {'install/install.php': 'realm:26', 'install/background.php': 'cli-only',
                   'install/installer-bootstrap.php': 'guarded-fragment',
                   'app.php/installer': 'symfony:platform_installer'}
        rows = run(root, list(entries)[:-1])
        count += 1
        if any(rows.get(path, ('missing', ''))[0] != expected for path, expected in entries.items()):
            failures.append('reviewed native installer handoff was not admitted: ' + repr(rows))
        for path in paths:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n// unreviewed installer authentication change\n')
            rows = run(root, list(entries)[:-1])
            count += 1
            if any(rows.get(entry, ('missing', ''))[0] != 'unknown' for entry in entries):
                failures.append('changed installer authentication source retained admission: ' + path)
            (root / path).write_bytes(original)
        shutil.copyfile(root / 'src/Platform/Infrastructure/Symfony/Controller/InstallerController.php',
                        root / 'src/ZInstallerController.php')
        rows = run(root, [])
        count += 1
        if rows.get('app.php/installer', ('missing', ''))[0] != 'unknown':
            failures.append('counterfeit installer controller inherited the reviewed route admission')
    return failures, count


def verify_native_session_firewall_pins():
    project = Path(__file__).resolve().parents[2]
    classifier = inventory.CLASSIFIER.read_text()
    paths = []
    voter_paths = []
    for name in ('NATIVE_SESSION_FIREWALL_SOURCES', 'ABOUT_AUTHENTICATION_SOURCES', 'VOTER_ROUTE_SOURCES'):
        block = re.search(r'const ' + name + r' = \[(.*?)\n\];', classifier, re.S)
        if block is None:
            return [name + ' source pins are missing'], 1
        (voter_paths if name == 'VOTER_ROUTE_SOURCES' else paths).extend(re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1]))
    paths = sorted(set(paths))
    voter_paths = sorted(set(voter_paths) - set(paths))
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='native-firewall-pins-') as directory:
        root = tree(directory)
        for path in paths + voter_paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        voter_entries = {'app.php/templates/export': 'symfony:platform_template_export',
                         'app.php/templates/export/legacy': 'symfony:platform_template_export_legacy',
                         'app.php/templates/import': 'symfony:platform_template_import',
                         'app.php/templates/import/confirm': 'symfony:platform_template_import_confirm',
                         'app.php/templates/import/legacy': 'symfony:platform_template_import_legacy',
                         'app.php/templates/packages': 'symfony:platform_package_import',
                         'app.php/templates/packages/confirm': 'symfony:platform_package_import_confirm',
                         'app.php/templates/packages/legacy': 'symfony:platform_package_import_legacy',
                         'app.php/templates/packages/diff': 'symfony:platform_package_diff',
                         'app.php/utilities/rrd-cleaner': 'symfony:platform_rrd_cleaner',
                         'app.php/utilities/rrd-cleaner/actions/{operation}': 'symfony:platform_rrd_cleaner_action',
                         'app.php/utilities/rrd-cleaner/rescan': 'symfony:platform_rrd_cleaner_rescan',
                         'app.php/utilities/rrd-cleaner/legacy': 'symfony:platform_rrd_cleaner_legacy',
                         'app.php/graphing/spike-removal': 'symfony:graphing_spike_removal',
                         'app.php/graphing/spike-removal/legacy': 'symfony:graphing_spike_removal_legacy'}
        entries = {'app.php/session': 'symfony:session',
                   'app.php/about': 'symfony:platform_about',
                   'app.php/about/legacy': 'symfony:platform_about_legacy', **voter_entries}
        rows = run(root, [])
        count += 1
        if any(rows.get(path, ('missing',))[0] != gate for path, gate in entries.items()):
            failures.append('reviewed native session firewall was not admitted: ' + repr(rows))
        # A changed controller, gate or voter withdraws only the voter-decided routes.
        for path in voter_paths:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n// Unreviewed authorization change.\n')
            count += 1
            try:
                rows = run(root, [])
                if any(rows.get(entry, ('missing',))[0] != 'unknown' for entry in voter_entries):
                    failures.append('changed voter route source retained admission: ' + path)
            except SystemExit:
                pass
            finally:
                (root / path).write_bytes(original)
        for path in paths:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n# Unreviewed authentication change.\n')
            count += 1
            try:
                rows = run(root, [])
                if any(rows.get(entry, ('missing',))[0] != 'unknown' for entry in entries):
                    failures.append('changed firewall source retained admission: ' + path)
            except SystemExit:
                pass  # Existing native adapter pins may reject the whole tree.
            finally:
                (root / path).write_bytes(original)
        for override in ('config/services_test.yaml', 'config/packages/test/security.yaml'):
            target = root / override
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text('security: {}\n')
            count += 1
            try:
                rows = run(root, [])
                if any(rows.get(entry, ('missing',))[0] != 'unknown' for entry in entries):
                    failures.append('unreviewed firewall override retained admission: ' + override)
            except SystemExit:
                pass
            target.unlink()
    return failures, count


def verify_sign_in_firewall_pins():
    project = Path(__file__).resolve().parents[2]
    classifier = inventory.CLASSIFIER.read_text()
    paths = []
    for name in ('SIGN_IN_FIREWALL_SOURCES', 'NATIVE_SESSION_FIREWALL_SOURCES', 'ABOUT_AUTHENTICATION_SOURCES'):
        block = re.search(r'const ' + name + r' = \[(.*?)\n\];', classifier, re.S)
        if block is None:
            return [name + ' source pins are missing'], 1
        paths.extend(re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1]))
    signed = re.search(r'const SIGN_IN_FIREWALL_SOURCES = \[(.*?)\n\];', classifier, re.S)
    own = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", signed[1])
    paths = sorted(set(paths))
    entries = {'app.php/login': 'symfony:identity_login',
               'app.php/logout': 'symfony:identity_logout',
               'app.php/logout/confirm': 'symfony:identity_logout_confirm',
               'app.php/account/password': 'symfony:identity_password',
               'app.php/login/two-factor': 'symfony:identity_two_factor',
               'app.php/account/two-factor': 'symfony:identity_account_two_factor'}
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='sign-in-firewall-pins-') as directory:
        root = tree(directory)
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        rows = run(root, [])
        count += 1
        if any(rows.get(path, ('missing',))[0] != gate for path, gate in entries.items()):
            failures.append('reviewed sign-in firewall was not admitted: ' + repr({p: rows.get(p) for p in entries}))
        # Each pinned source of the sign-in firewall itself withdraws admission.
        for path in own:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n# Unreviewed authentication change.\n')
            count += 1
            try:
                rows = run(root, [])
                if any(rows.get(entry, ('missing',))[0] != 'unknown' for entry in entries):
                    failures.append('changed sign-in firewall source retained admission: ' + path)
            except SystemExit:
                pass
            finally:
                (root / path).write_bytes(original)
    return failures, count


def verify_logout_presentation_pins():
    project = Path(__file__).resolve().parents[2]
    classifier = inventory.CLASSIFIER.read_text()
    block = re.search(r'const LOGOUT_PRESENTATION_SOURCES = \[(.*?)\n\];', classifier, re.S)
    if block is None:
        return ['logout presentation source pins are missing'], 1
    paths = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1])
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='logout-presentation-pins-') as directory:
        root = tree(directory)
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        rows = run(root, [])
        count += 1
        entry = 'app.php/logout/message'
        if rows.get(entry, ('missing',))[0] != 'symfony:platform_logout_message':
            failures.append('reviewed logout presentation was not admitted')
        for path in paths:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n# Unreviewed presentation change.\n')
            count += 1
            try:
                if run(root, []).get(entry, ('missing',))[0] != 'unknown':
                    failures.append('changed logout presentation retained admission: ' + path)
            finally:
                (root / path).write_bytes(original)
    return failures, count


def verify_asset_authentication_pins():
    project = Path(__file__).resolve().parents[2]
    block = re.search(r'const ASSET_AUTHENTICATION_SOURCES = \[(.*?)\n\];', inventory.CLASSIFIER.read_text(), re.S)
    if block is None:
        return ['asset authentication source pins are missing'], 1
    paths = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1])
    if len(paths) < 10:
        return ['asset authentication handoff is incomplete'], 1
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='asset-authentication-pins-') as directory:
        root = tree(directory)
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        rows = run(root, [])
        count += 1
        if rows.get('app.php/assets', ('missing', ''))[0] != 'symfony:asset_register':
            failures.append('reviewed asset handoff was not admitted: ' + repr(rows))
        for path in paths:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n// unreviewed asset authorization change\n')
            rows = run(root, [])
            count += 1
            if rows.get('app.php/assets', ('missing', ''))[0] != 'unknown':
                failures.append('changed asset enforcing source retained admission: ' + path)
            (root / path).write_bytes(original)
        shutil.copyfile(root / 'src/AssetManagement/Infrastructure/Symfony/Controller/AssetController.php', root / 'src/ZAssetController.php')
        rows = run(root, [])
        count += 1
        if rows.get('app.php/assets', ('missing', ''))[0] != 'unknown':
            failures.append('counterfeit asset controller inherited admission')
    return failures, count


def verify_report_gate_pins():
    """Report routes are admitted only through the pinned gate and its exact opening statements."""
    project = Path(__file__).resolve().parents[2]
    classifier = inventory.CLASSIFIER.read_text()
    paths = []
    for name in ('REPORT_GATE_SOURCES', 'NATIVE_SESSION_FIREWALL_SOURCES'):
        block = re.search(r'const ' + name + r' = \[(.*?)\n\];', classifier, re.S)
        if block is None:
            return [name + ' source pins are missing'], 1
        paths.extend(re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1]))
    controllers = sorted(str(path.relative_to(project)) for path in (project / 'src/Reporting/Infrastructure/Symfony/Controller').glob('*.php'))
    paths = sorted(set(paths + controllers))
    failures = []
    count = 0
    with tempfile.TemporaryDirectory(prefix='report-gate-pins-') as directory:
        root = tree(directory)
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        rows = run(root, [])
        count += 1
        entries = {path: row for path, row in rows.items() if path.startswith('app.php/reports/')}
        if len(entries) != 12 or any(not row[0].startswith('symfony:reporting_') for row in entries.values()):
            failures.append('reviewed report gate was not admitted: ' + repr(entries))
        pinned = [path for path in paths if path not in controllers]
        for path in pinned:
            original = (root / path).read_bytes()
            (root / path).write_bytes(original + b'\n# Unreviewed authorization change.\n')
            count += 1
            try:
                if any(run(root, []).get(entry, ('missing',))[0] != 'unknown' for entry in entries):
                    failures.append('changed report gate source retained admission: ' + path)
            except SystemExit:
                pass  # Other pinned adapters may reject the whole tree.
            finally:
                (root / path).write_bytes(original)
        controller = root / 'src/Reporting/Infrastructure/Symfony/Controller/ReportController.php'
        original = controller.read_text()
        for label, needle, replacement in (
            ('gate call removed', '$actor = $gate->admit($scope);', '$actor = $gate->administers() ? null : null;'),
            ('refusal not returned', 'if ($actor instanceof Response) {\n            return $actor;', 'if ($actor instanceof Response) {\n            $actor = null;'),
        ):
            if needle not in original:
                failures.append('report controller fixture no longer contains: ' + label)
                continue
            controller.write_text(original.replace(needle, replacement, 1))
            count += 1
            if run(root, []).get('app.php/reports/admin', ('missing',))[0] != 'unknown':
                failures.append('report route without the gate retained admission: ' + label)
            controller.write_text(original)
    return failures, count


def verify_api_route_pins():
    """The /v1 routes come from #[ApiResource] classes, which have no #[Route]."""
    project = Path(__file__).resolve().parents[2]
    block = re.search(r'const API_ROUTE_SOURCES = \[(.*?)\n\];', inventory.CLASSIFIER.read_text(), re.S)
    if block is None:
        return ['API route source pins are missing'], 1
    paths = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1])
    failures = []
    count = 0
    resource = 'src/Inventory/Infrastructure/Symfony/Api/DeviceResource.php'
    provider = 'src/Inventory/Infrastructure/Symfony/Api/DeviceProvider.php'
    use_case = 'src/Inventory/Application/Query/FindDeviceDetails.php'
    access = 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
    entries = {'app.php/v1/devices': 'symfony:api_devices_list',
               'app.php/v1/devices/{device}': 'symfony:api_devices_get',
               'app.php/v1/openapi.json': 'symfony:api_openapi'}
    with tempfile.TemporaryDirectory(prefix='api-route-pins-') as directory:
        root = tree(directory)
        for path in paths + [resource, provider, provider.replace('DeviceProvider', 'DeviceListProvider'),
                             use_case, use_case.replace('FindDeviceDetails', 'ListDevices'), access]:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(project / path, root / path)
        admitted = run(root, [])
        count += 1
        if any(admitted.get(path, ('missing',))[0] != gate for path, gate in entries.items()):
            failures.append('reviewed API routes were not admitted: ' + repr(admitted))

        def changed(path, label, replace, refused):
            nonlocal count
            original = (root / path).read_text()
            text = replace(original)
            count += 1
            if text == original:
                failures.append('API fixture no longer contains: ' + label)
                return
            (root / path).write_text(text)
            rows = run(root, [])
            if not refused(rows):
                failures.append('API route admission survived: ' + label)
            (root / path).write_text(original)

        for path in paths:
            changed(path, path, lambda text: text + '\n# Unreviewed API change.\n',
                    lambda rows: all(rows.get(entry, ('missing',))[0] == 'unknown' for entry in entries))
        one = 'app.php/v1/devices/{device}'
        changed(provider, 'the use case call removed', lambda text: text.replace('($this->devices)((int) $id)', 'null'),
                lambda rows: rows.get(one) != admitted[one])
        changed(use_case, 'the access check removed from the use case',
                lambda text: text.replace('$this->access->consoleActor()', 'new Actor(1)'),
                lambda rows: rows.get(one) != admitted[one])
        changed(use_case, 'a use case without an access port',
                lambda text: text.replace('ConsoleAccess $access', 'DeviceDetailsReader $access'),
                lambda rows: rows.get(one, ('missing',))[0] == 'unknown')
        changed(access, 'another access adapter',
                lambda text: text.replace('function canManageDevices(', 'function canManageAnything('),
                lambda rows: rows.get(one) != admitted[one])
        for label, old, text in (
            ('a write operation', "new Get(\n            uriTemplate: '/devices/{device}'", "new Delete(\n            uriTemplate: '/devices/{device}'"),
            ('another controller', "name: 'api_devices_get',", "name: 'api_devices_get', controller: Open::class,"),
            ('a route that is not literal', "uriTemplate: '/devices/{device}'", 'uriTemplate: self::ONE'),
            ('no operations', 'operations: [', 'extra: ['),
        ):
            changed(resource, label, lambda source, old=old, text=text: source.replace(old, text),
                    lambda rows: any(row[0] == 'unknown' for row in rows.values()))
        moved = root / 'src/Inventory/Infrastructure/OpenResource.php'
        shutil.copyfile(root / resource, moved)
        count += 1
        if run(root, []).get('app.php/v1', ('missing',))[0] != 'unknown':
            failures.append('an API resource outside the reviewed directories was not reported')
        moved.unlink()
        extra = root / 'src/Inventory/Infrastructure/Symfony/Api/OpenThing.php'
        base = root / 'src/Inventory/Infrastructure/Symfony/Api/OpenResourceBase.php'
        base.write_text('<?php\nnamespace Kadupul\\Inventory\\Infrastructure\\Symfony\\Api;\n'
                        'class OpenResourceBase extends \\ApiPlatform\\Metadata\\ApiResource {}\n')
        for label, attribute in (('an operation attribute alone', '\\ApiPlatform\\Metadata\\Get'),
                                 ('a subclass of the resource attribute', 'OpenResourceBase')):
            extra.write_text('<?php\nnamespace Kadupul\\Inventory\\Infrastructure\\Symfony\\Api;\n'
                             '#[' + attribute + "(uriTemplate: '/open', name: 'open')]\nfinal class OpenThing {}\n")
            count += 1
            if run(root, []).get('app.php/v1', ('missing',))[0] != 'unknown':
                failures.append('an API resource was not reported: ' + label)
        extra.write_text('<?php\nnamespace Kadupul\\Inventory\\Infrastructure\\Symfony\\Api;\n'
                         'class OpenLocalBase extends \\ApiPlatform\\Metadata\\ApiResource {}\n'
                         "#[OpenLocalBase(uriTemplate: '/open', name: 'open')]\nfinal class OpenThing {}\n")
        count += 1
        if run(root, []).get('app.php/v1', ('missing',))[0] != 'unknown':
            failures.append('an API resource was not reported: a subclass in the same file')
        extra.unlink()
        base.unlink()
        for path, text in (
            ('src/Inventory/Infrastructure/Symfony/Api/open.yaml', 'resources: {}\n'),
            ('src/Inventory/Infrastructure/Symfony/Api/nested/open.xml', '<resources/>\n'),
            ('config/packages/open.yaml', 'api_platform:\n    mapping: {}\n'),
            ('config/routes/open.yaml', 'open:\n    resource: .\n    type: api_platform\n'),
            ('config/routes/again.yaml', 'again:\n    path: /again\n    controller: Kadupul\\Platform\\Infrastructure\\Symfony\\Controller\\ApiResourceController\n'),
            ('config/services/open.yaml', "services:\n    Open:\n        decorates: 'security.access.decision_manager'\n"),
            ('config/services/quoted.yaml', "services:\n    Open:\n        'decorates': security.access.decision_manager\n"),
            ('config/services/defined.yaml', 'services:\n    security.access.decision_manager:\n        class: Open\n'),
            ('config/services/alias.yaml', "services:\n    Symfony\\Component\\Security\\Core\\Authorization\\AuthorizationCheckerInterface: '@Open'\n"),
            ('config/services/escaped.yaml', 'services:\n    "Symfony\\\\Component\\\\Security\\\\Core\\\\Authorization\\\\AuthorizationCheckerInterface": "@Open"\n'),
            ('config/services/open.php', "<?php\n$services->set(Open::class)->decorate('security.access.decision_manager');\n"),
            ('src/Inventory/Infrastructure/OpenMetadata.php',
             '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n'
             'use ApiPlatform\\Metadata\\Resource\\Factory\\ResourceMetadataCollectionFactoryInterface;\n'
             'final class OpenMetadata implements ResourceMetadataCollectionFactoryInterface {}\n'),
            ('src/Inventory/Infrastructure/OpenGroup.php',
             '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n'
             'use ApiPlatform\\Metadata\\Resource\\{Factory\\ResourceMetadataCollectionFactoryInterface};\n'
             'final class OpenGroup implements ResourceMetadataCollectionFactoryInterface {}\n'),
            ('src/Inventory/Infrastructure/OpenDecorator.php',
             '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n'
             "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AsDecorator('api_platform.state_provider.read')]\n"
             'final class OpenDecorator {}\n'),
            ('src/Inventory/Infrastructure/OpenNamedDecorator.php',
             '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n'
             "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AsDecorator(priority: 1, decorates: 'api_platform.state_provider.read')]\n"
             'final class OpenNamedDecorator {}\n'),
            *(('src/Inventory/Infrastructure/OpenImport.php', '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n' + use + '\nfinal class OpenImport {}\n')
              for use in ('use ApiPlatform\\Metadata\\{Get, Resource\\Factory\\ResourceMetadataCollectionFactoryInterface};',
                          'use ApiPlatform\\Metadata\\Resource\\Factory as F;',
                          'use ApiPlatform\\Metadata\\Resource as R;',
                          'use ApiPlatform\\Metadata\\Resource;')),
        ):
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text(text)
            count += 1
            if run(root, []).get(one, ('missing',))[0] != 'unknown':
                failures.append('another source of API routes was not reported: ' + path)
            (root / path).unlink()
        # Local files that API Platform does not read. Symfony writes the last one for editors.
        for name in ('src/Inventory/Infrastructure/Symfony/Api/.DS_Store', 'src/Inventory/Infrastructure/Symfony/Api/DeviceResource.php~',
                     'config/packages/api_platform.yaml~', 'config/reference.php'):
            junk = root / name
            junk.write_text('api_platform: local')
            count += 1
            if run(root, []).get(one) != admitted[one]:
                failures.append('a local file changed an API route: ' + name)
            junk.unlink()
    return failures, count


def verify_mcp_tool_pins():
    """The MCP server has one reviewed endpoint, and each tool reads through a reviewed provider."""
    project = Path(__file__).resolve().parents[2]
    block = re.search(r'const API_ROUTE_SOURCES = \[(.*?)\n\];', inventory.CLASSIFIER.read_text(), re.S)
    paths = re.findall(r"'([^']+)' => '[a-f0-9]{64}'", block[1]) if block else []
    failures = []
    api = 'src/Inventory/Infrastructure/Symfony/Api/'
    resource = api + 'DeviceResource.php'
    provider = api + 'DeviceProvider.php'
    use_case = 'src/Inventory/Application/Query/FindDeviceDetails.php'
    endpoint, one, unread = 'app.php/mcp', 'app.php/mcp#get_device', 'app.php/mcp#'
    server = sorted(str(path.relative_to(project)) for path in (project / 'src/Platform/Infrastructure/Symfony/Mcp').rglob('*.php'))
    for path in ('config/packages/mcp.yaml', 'config/routes/mcp.yaml', *server):
        if path not in paths:
            failures.append('MCP source is not pinned: ' + path)
    count = 2 + len(server)
    with tempfile.TemporaryDirectory(prefix='mcp-tool-pins-') as directory:
        root = tree(directory)
        for path in paths + [resource, provider, api + 'DeviceListProvider.php', use_case,
                             use_case.replace('FindDeviceDetails', 'ListDevices'),
                             'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php']:
            if (project / path).is_file():
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(project / path, root / path)
        admitted = run(root, [])
        gates = {endpoint: 'symfony:mcp_endpoint', one: 'symfony:mcp_tool', 'app.php/mcp#list_devices': 'symfony:mcp_tool'}
        count += 1
        if {path: admitted.get(path, ('missing',))[0] for path in gates} != gates:
            return failures + ['reviewed MCP tools were not admitted: ' + repr(admitted)], count

        def changed(path, label, old, new, refused):
            nonlocal count
            count += 1
            original = (root / path).read_text()
            if old not in original:
                failures.append('MCP fixture no longer contains: ' + label)
                return
            (root / path).write_text(original.replace(old, new))
            if not refused(run(root, [])):
                failures.append('MCP tool admission survived: ' + label)
            (root / path).write_text(original)

        def closed(rows):
            return all(rows.get(path, ('missing',))[0] == 'unknown' for path in gates)

        settings = 'config/packages/mcp.yaml'
        changed(settings, 'a stdio transport', 'stdio: false', 'stdio: true', closed)
        changed(settings, 'a second server', '    servers:\n', '    servers:\n        other: { registry: { tools: ["*"] } }\n', closed)
        changed('config/packages/security.yaml', 'an open firewall', '(?:v1|mcp)', 'v1', closed)
        for path in server:
            changed(path, path, '<?php\n', '<?php\n// Unreviewed.\n', closed)
        for label, old, new in (
            ('another provider', "provider: DeviceProvider::class,\n        ),\n    ],\n)]", "provider: OpenProvider::class,\n        ),\n    ],\n)]"),
            ('a processor', "annotations: ['readOnlyHint' => true, 'openWorldHint' => false],", "annotations: ['readOnlyHint' => true, 'openWorldHint' => false], processor: Open::class,"),
            ('no read-only hint', "'readOnlyHint' => true", "'readOnlyHint' => false"),
            ('another kind of element', "'get_device' => new McpTool(", "'get_device' => new McpResource("),
            ('a name that is not its key', "'get_device' => new McpTool(", "'read_device' => new McpTool("),
            ('a name that is not literal', "name: 'get_device'", 'name: self::ONE'),
            ('no list', 'mcp: [', 'mcp: self::TOOLS, extra: ['),
        ):
            changed(resource, label, old, new, lambda rows: rows.get(unread, ('missing',))[0] == 'unknown'
                    or rows.get('app.php/v1', ('missing',))[0] == 'unknown')
        changed(provider, 'another query', '($this->devices)((int) $id)', 'null', lambda rows: rows.get(one) != admitted[one])
        changed(use_case, 'no access check', '$this->access->consoleActor()', 'new Actor(1)', lambda rows: rows.get(one) != admitted[one])
        opened = '<?php\nnamespace Kadupul\\Inventory\\Infrastructure;\n'
        for path, text in (
            ('config/packages/prod/mcp.yaml', 'mcp:\n    servers: {}\n'),
            ('config/packages/open.yaml', 'mcp:\n    servers: {}\n'),
            ('config/packages/when.yaml', 'when@prod:\n    "mcp":\n        servers: {}\n'),
            ('config/packages/open.php', "<?php\nreturn ['mcp' => ['servers' => []]];\n"),
            ('config/services/open.yaml', "services:\n    Open:\n        tags: [mcp.request_handler]\n"),
            ('config/routes/open.yaml', 'open:\n    resource: .\n    type: mcp\n'),
            ('config/routes/again.yaml', 'again:\n    path: /again\n    controller: Kadupul\\Platform\\Infrastructure\\Symfony\\Controller\\McpController\n'),
            ('config/routes/again.php', '<?php\nreturn static fn($routes) => $routes->add("again", "/again")->controller(McpController::class);\n'),
            ('src/Platform/Infrastructure/Symfony/Mcp/OpenHandler.php', opened + 'final class OpenHandler implements \\Mcp\\Server\\Handler\\Request\\RequestHandlerInterface {}\n'),
            *(('src/Inventory/Infrastructure/OpenTool.php', opened + text + 'final class OpenTool {}\n') for text in (
                'use Mcp\\Capability\\Attribute\\McpTool;\n',
                '#[\\Mcp\\Capability\\Attribute\\McpTool]\n',
                "#[AutoconfigureTag('mcp.loader')]\n",
                "#[AsDecorator('mcp.server.kadupul.session.store')]\n",
                "#[AsDecorator('api_platform.mcp.handler')]\n",
                'use Symfony\\AI\\McpBundle\\McpBundle;\n')),
        ):
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text(text)
            count += 1
            if not closed(run(root, [])):
                failures.append('another source of MCP tools was not reported: ' + path + ' ' + text)
            (root / path).unlink()
    return failures, count


def verify_api_access_reach():
    """A /v1 row changes with any code that decides what the account may read."""
    project = Path(__file__).resolve().parents[2]
    failures = []
    everywhere = ('/alertRules', '/devices', '/devices/{device}', '/graphs', '/graphs/{graph}', '/incidents', '/openapi.json', '/sites')
    cases = (
        ('src/Alerting/Infrastructure/Dbal/AlertingRealmCheck.php', ('/alertRules', '/incidents')),
        ('src/IdentityAccess/Infrastructure/Symfony/Security/RealmVoter.php', ('/graphs', '/graphs/{graph}')),
        ('src/Graphing/Infrastructure/Persistence/DbalVisibleGraphs.php', ('/graphs', '/graphs/{graph}')),
        ('src/IdentityAccess/Contract/VisibilitySql.php', ('/graphs', '/graphs/{graph}', '/devices')),
        # Any voter can grant what RealmVoter refuses.
        ('src/IdentityAccess/Infrastructure/Symfony/Security/ResourceAccessVoter.php', ('/graphs',)),
        # Read only for a constant.
        ('src/Alerting/Application/DeliverNotifications.php', ('/incidents',)),
        # The token check stands before every route, the API document included.
        ('src/IdentityAccess/Domain/ApiToken/ApiToken.php', everywhere),
        ('src/IdentityAccess/Domain/User.php', everywhere),
        ('src/IdentityAccess/Infrastructure/Persistence/DbalApiTokenStore.php', everywhere),
        ('src/IdentityAccess/Infrastructure/Persistence/DbalPasswordCredentialStore.php', everywhere),
        ('src/IdentityAccess/Infrastructure/Symfony/Security/TwoFactor/TwoFactorTrustResolver.php', everywhere),
    )
    # Each construct is added to the graph query, then the code behind it changes.
    query = 'src/Graphing/Infrastructure/Persistence/DbalVisibleGraphs.php'
    module = 'src/Graphing/Infrastructure/Persistence/OpenScope.php'
    platform = 'src/Platform/Infrastructure/Symfony/OpenScope.php'
    opened = '<?php\nnamespace Kadupul\\Graphing\\Infrastructure\\Persistence;\n'
    body = ' { public function open(): bool { return false; } }\n'
    member = '    public function __construct('
    checker = '\\Symfony\\Component\\Security\\Core\\Authorization\\AuthorizationCheckerInterface'
    structures = (
        ('a parent class', opened + 'abstract class OpenScope' + body, 'DbalVisibleGraphs implements', 'DbalVisibleGraphs extends OpenScope implements'),
        ('a trait', opened + 'trait OpenScope' + body, member, '    use OpenScope;\n' + member),
        ('a union type', opened + 'class OpenScope' + body, member, '    private OpenScope|null|\\Countable $scope;\n' + member),
        ('a parameter type', opened + 'class OpenScope' + body, member, '    public function scope(OpenScope $scope): void {}\n' + member),
        ('an indirect implementation', opened + 'class OpenScope implements NarrowGraphs' + body, None, None),
        ('an enum method', opened + 'enum OpenScope { case Open;' + body.removeprefix(' {'), member, '    public function scope(): bool { return OpenScope::Open->open(); }\n' + member),
        ('a voter outside the module', opened.replace('Graphing\\Infrastructure\\Persistence', 'Platform\\Infrastructure\\Symfony')
         + 'class OpenScope extends \\Symfony\\Component\\Security\\Core\\Authorization\\Voter\\Voter' + body, '', ''),
        *(('a replaced security service: ' + label, opened.replace('Graphing\\Infrastructure\\Persistence', 'Platform\\Infrastructure\\Symfony')
           + '#[\\Symfony\\Component\\DependencyInjection\\Attribute\\' + attribute + ']\nclass OpenScope'
           + {'an alias without a name': ' implements ' + checker,
              'an alias for what a parent implements': ' extends OpenBase'}.get(label, '') + body, '', '')
          for label, attribute in (
              ('a decorator', "AsDecorator('security.access.decision_manager')"),
              ('a decorator of an interface', "AsDecorator('" + checker.removeprefix('\\') + "')"),
              ('an alias', 'AsAlias(' + checker + '::class)'),
              ('an alias without a name', 'AsAlias'),
              ('an alias for what a parent implements', 'AsAlias'),
              # A name that is not literal could be any service.
              ('a constant name', 'AsDecorator(self::SERVICE)'),
              ('a joined name', "AsDecorator('security.access' . '.decision_manager')"),
              ('a joined alias', "AsAlias(public: true, id: 'security.access' . '.decision_manager')"),
              ('unpacked arguments', "AsDecorator(...['security.access.decision_manager'])"))),
    )
    with tempfile.TemporaryDirectory(prefix='api-access-reach-') as directory:
        root = Path(directory) / 'project'
        skip = {'.git', 'node_modules', 'var', 'tests', 'docs', 'public', 'cache', 'log', 'rra', 'locales'}
        shutil.copytree(project, root, symlinks=True, ignore=lambda folder, names: [
            name for name in names if (Path(folder) == project and name in skip) or name == 'vendor'])
        files = sorted(str(path.relative_to(root)) for path in (root / 'src').rglob('*.php')
                       if 'Controller' not in path.parts or path.name == 'OpenApiController.php')

        def rows():
            return {row[0]: (row[1], row[2]) for row in inventory.classify(root, files, [])}

        before = rows()
        for path, uris in cases:
            original = (root / path).read_text()
            position = original.rindex('}')
            (root / path).write_text(original[:position] + '    public function open(): bool { return true; }\n}\n')
            after = rows()
            for uri in uris:
                entry = 'app.php/v1' + uri
                if entry not in before or before[entry][0] == 'unknown':
                    failures.append('API route is missing or unknown: ' + uri)
                elif after.get(entry) == before[entry]:
                    failures.append('API route ' + uri + ' did not change with ' + path)
            (root / path).write_text(original)
        original = (root / query).read_text()
        narrow = root / 'src/Graphing/Infrastructure/Persistence/NarrowGraphs.php'
        files += [module, platform]
        for path in (module, platform):
            (root / path).write_text('<?php\n')
        for label, declaration, old, new in structures:
            if old is None:
                narrow.write_text(opened + 'interface NarrowGraphs extends \\Kadupul\\Graphing\\Application\\Port\\VisibleGraphs {}\n')
                files.append(str(narrow.relative_to(root)))
            elif old not in original:
                failures.append('graph query fixture no longer contains: ' + old)
                continue
            else:
                (root / query).write_text(original.replace(old, new, 1))
            scope = platform if label.startswith(('a voter outside the module', 'a replaced security service')) else module
            (root / scope).write_text(declaration)
            first = rows().get('app.php/v1/graphs', ('missing',))
            (root / scope).write_text(declaration.replace('false', 'true'))
            second = rows().get('app.php/v1/graphs', ('missing',))
            if first[0] in ('missing', 'unknown') or first == second:
                failures.append('API route /graphs did not change behind ' + label)
            (root / scope).write_text('<?php\n')
            (root / query).write_text(original)
    return failures, len(cases) + len(structures)


def main():
    failures = verify_inventory_pipeline()
    count = 4
    installer_failures, installer_count = verify_installer_authentication_pins()
    failures.extend(installer_failures)
    count += installer_count
    logout_failures, logout_count = verify_logout_presentation_pins()
    failures.extend(logout_failures)
    count += logout_count
    api_failures, api_count = verify_api_route_pins()
    failures.extend(api_failures)
    count += api_count
    mcp_failures, mcp_count = verify_mcp_tool_pins()
    failures.extend(mcp_failures)
    count += mcp_count
    reach_failures, reach_count = verify_api_access_reach()
    failures.extend(reach_failures)
    count += reach_count
    firewall_failures, firewall_count = verify_native_session_firewall_pins()
    failures.extend(firewall_failures)
    count += firewall_count
    sign_in_failures, sign_in_count = verify_sign_in_firewall_pins()
    failures.extend(sign_in_failures)
    count += sign_in_count
    asset_failures, asset_count = verify_asset_authentication_pins()
    failures.extend(asset_failures)
    count += asset_count
    report_failures, report_count = verify_report_gate_pins()
    failures.extend(report_failures)
    count += report_count
    # Real reviewed Data Input routes must pin private/application callees too.
    # Mutate owned copies of the actual source; unchanged action/adapter bytes
    # must not leave the realm annotation identical after removing enforcement.
    source_root = Path(__file__).resolve().parents[2]
    with tempfile.TemporaryDirectory(prefix='session-object-inventory-') as directory:
        root = tree(directory)
        (root / 'session_host.php').write_text("<?php require './include/session.php';\n")
        for relative in ['lib/session_store.php', 'lib/session_data.php', 'lib/session_metadata.php', 'src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php']:
            (root / relative).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source_root / relative, root / relative)
        original = (source_root / 'include/session.php').read_text()
        admitted = gate(root, 'include/session.php', original)
        count += 1
        if admitted[0] != 'anonymous-allowed':
            failures.append('actual native session object fragment must remain admitted: ' + repr(admitted))
        mutations = {
            'constructor': ('implements SessionHandlerInterface\n{', "implements SessionHandlerInterface\n{\n public function __construct() { unlink('/tmp/x'); }"),
            'destructor': ('implements SessionHandlerInterface\n{', "implements SessionHandlerInterface\n{\n public function __destruct() { unlink('/tmp/x'); }"),
            'parent': ('implements SessionHandlerInterface', 'extends UnknownParent implements SessionHandlerInterface'),
            'trait': ('implements SessionHandlerInterface\n{', 'implements SessionHandlerInterface\n{\n use UnknownTrait;'),
            'aliased interface': ('<?php', '<?php\nuse ForeignSessionHandler as SessionHandlerInterface;'),
            'extra open effect': ('return cacti_db_session_open($path, $name);', "unlink('/tmp/x'); return cacti_db_session_open($path, $name);"),
            'extra read effect': ('return cacti_db_session_read($id);', "unlink('/tmp/x'); return cacti_db_session_read($id);"),
            'changed open arguments': ('return cacti_db_session_open($path, $name);', 'return cacti_db_session_open($name, $path);'),
            'changed write arguments': ('return cacti_db_session_write($id, $data);', 'return cacti_db_session_write($data, $id);'),
            'changed close return': ('return cacti_db_session_close();', 'cacti_db_session_close(); return false;'),
            'changed read return': ('return cacti_db_session_read($id);', 'return "invented";'),
            'changed destroy return': ('return cacti_db_session_destroy($id);', 'return false;'),
            'changed gc signature': ('public function gc(int $max_lifetime): int|false', 'public function gc(int $max_lifetime): int'),
            'changed gc argument': ('return cacti_db_session_clean($max_lifetime);', 'return cacti_db_session_clean(0);'),
            'different registered object': ('new CactiDatabaseSessionHandler()', 'new OtherSessionHandler()'),
            'duplicate shutdown registration': ('new CactiDatabaseSessionHandler(), false', 'new CactiDatabaseSessionHandler(), true'),
            'constructor argument side effect': ('new CactiDatabaseSessionHandler()', "new CactiDatabaseSessionHandler(unlink('/tmp/x'))"),
            'deferred callback source drift': ('return $backend === false || $backend->close();', "unlink('/tmp/x'); return $backend === false || $backend->close();"),
            'unreviewed callback factory': ('$backend = new CactiSessionStore(', '$backend = new UnreviewedSessionStore('),
            'native registry source drift': ('LegacyConnectionRegistry::defaultTarget()', 'LegacyConnectionRegistry::handles()'),
            'captured context performs eager I/O': ('    static $selection = null;', "    file_put_contents('/tmp/x', 'unexpected'); static $selection = null;"),
        }
        for name, (before, after) in mutations.items():
            if before not in original:
                raise AssertionError('Native session mutation target missing: ' + name)
            count += 1
            if gate(root, 'include/session.php', original.replace(before, after, 1))[0] != 'unknown':
                failures.append('native session object mutation was admitted: ' + name)
        count += 1
        formatted = original.replace('return cacti_db_session_open', '/* formatting only */\n        return cacti_db_session_open', 1)
        if gate(root, 'include/session.php', formatted) != admitted:
            failures.append('native session delegate token pin changed on whitespace/comments')
    with tempfile.TemporaryDirectory(prefix='data-input-inventory-') as directory:
        root = tree(directory)
        paths = ('src/DataInput/Infrastructure/Symfony/Controller/DataInputController.php',
                 'src/DataInput/Infrastructure/Symfony/Controller/LegacyDataInputController.php',
                 'src/DataInput/Infrastructure/Legacy/LegacyDataInputAccess.php',
                 'src/DataInput/Application/DataInputMethods.php')
        for path in paths:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source_root / path, root / path)
        session_path = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session_path.parent.mkdir(parents=True, exist_ok=True)
        session_path.write_text(SESSION)
        admitted = run(root, [])
        for entry in ('app.php/data-inputs/new', 'app.php/data-inputs/{id}/edit'):
            count += 1
            if '+ realm 2' not in admitted.get(entry, ('', ''))[1]:
                failures.append('actual reviewed Data Input route lost its admitted realm annotation: ' + entry)
        mutations = (
            ('src/DataInput/Application/DataInputMethods.php', '$this->access->authorize()->id', '1'),
            ('src/DataInput/Infrastructure/Symfony/Controller/DataInputController.php', "$state = $methods->execute('find', $id);", '$state = [];'),
        )
        for path, before, after in mutations:
            original = (root / path).read_text()
            if before not in original:
                raise AssertionError('Actual enforcing fixture call not found: ' + before)
            (root / path).write_text(original.replace(before, after, 1))
            changed = run(root, [])
            for entry in ('app.php/data-inputs/new', 'app.php/data-inputs/{id}/edit'):
                count += 1
                if changed.get(entry) == admitted.get(entry):
                    failures.append('Data Input enforcing callee omission left the pinned gate unchanged: ' + path + ' / ' + entry)
            (root / path).write_text(original)
    count += 1
    classifier_source = (Path(__file__).resolve().parent / 'classify_entry_points.php').read_text()
    if '// Globals a file writes at its top level, traced by hand, each with why the\n// write cannot change what an includer trusts.\nconst REVIEWED_GLOBALS' not in classifier_source:
        failures.append('REVIEWED_GLOBALS explanation is not attached to its constant')

    count += 1
    timeout = subprocess.TimeoutExpired(['php', str(inventory.CLASSIFIER)], inventory.CLASSIFIER_TIMEOUT_SECONDS)

    def classifier_timeout(*args, **kwargs):
        if kwargs.get('timeout') != inventory.CLASSIFIER_TIMEOUT_SECONDS:
            raise AssertionError('classifier subprocess has no bounded timeout')
        raise timeout

    try:
        with patch.object(inventory.subprocess, 'run', side_effect=classifier_timeout):
            inventory.classify(Path('/tmp'), [], [])
        failures.append('classifier timeout: expected the inventory build to stop')
    except SystemExit as error:
        if 'classify_entry_points.php timed out after 120 seconds' not in str(error):
            failures.append('classifier timeout: expected a bounded-time diagnostic, got %s' % error)
    invalid_requests = [
        ('missing root', {'files': [], 'served': [], 'plugin_realms': {}}, 'root'),
        ('empty root', {'root': '  ', 'files': [], 'served': [], 'plugin_realms': {}}, 'root'),
        ('mistyped files', {'root': '/tmp', 'files': 'page.php', 'served': [], 'plugin_realms': {}}, 'files'),
        ('mistyped served entry', {'root': '/tmp', 'files': [], 'served': [7], 'plugin_realms': {}}, 'served[0]'),
        ('mistyped plugin realm', {'root': '/tmp', 'files': [], 'served': [], 'plugin_realms': {'page.php': '3'}}, 'plugin_realms'),
        ('scalar request', json.dumps('x'), 'JSON object'),
        ('numeric request', 5, 'JSON object'),
        ('null request', 'null', 'JSON object'),
        ('array request', [], 'JSON object'),
        ('files object', {'root': '/tmp', 'files': {'slot': 'page.php'}, 'served': [], 'plugin_realms': {}}, 'files'),
        ('empty files object', {'root': '/tmp', 'files': {}, 'served': [], 'plugin_realms': {}}, 'files'),
        ('served object', {'root': '/tmp', 'files': [], 'served': {'slot': 'page.php'}, 'plugin_realms': {}}, 'served'),
        ('empty served object', {'root': '/tmp', 'files': [], 'served': {}, 'plugin_realms': {}}, 'served'),
        ('files entry', {'root': '/tmp', 'files': [3], 'served': [], 'plugin_realms': {}}, 'files[0]'),
        ('missing plugin realms', {'root': '/tmp', 'files': [], 'served': []}, 'plugin_realms'),
        ('mistyped served', {'root': '/tmp', 'files': [], 'served': 'x', 'plugin_realms': {}}, 'served'),
        ('realm list', {'root': '/tmp', 'files': [], 'served': [], 'plugin_realms': [5]}, 'plugin_realms'),
        ('empty realm list', {'root': '/tmp', 'files': [], 'served': [], 'plugin_realms': []}, 'plugin_realms'),
    ]
    for case, request, key in invalid_requests:
        count += 1
        result = raw_classifier(request)
        if result.returncode != 2 or key not in result.stderr or result.stdout:
            failures.append('%s: expected exit 2 and an error naming %s, got %d: %s' % (
                case, key, result.returncode, result.stderr.strip()))

    count += 1
    result = raw_classifier('{')
    if result.returncode != 2 or 'invalid JSON request' not in result.stderr:
        failures.append('invalid JSON: expected a clear exit 2 diagnostic, got %d: %s' % (
            result.returncode, result.stderr.strip()))

    with tempfile.TemporaryDirectory(prefix='entry-classifier-') as directory:
        root = tree(directory)
        for source in ("<?php\ninclude($target);\n", "<?php\nrequire($_GET['target']);\n", "<?php\ninclude($target);\n" + AUTH):
            count += 1
            (root / 'dynamic.php').write_text(source)
            request = {'root': str(root), 'files': ['dynamic.php'], 'served': ['dynamic.php'], 'plugin_realms': {}}
            result = subprocess.run(
                [os.environ.get('PHP', 'php'), '-d', 'display_errors=1', '-d', 'error_reporting=-1', str(inventory.CLASSIFIER)],
                input=json.dumps(request), capture_output=True, text=True, timeout=inventory.CLASSIFIER_TIMEOUT_SECONDS)
            try:
                rows = json.loads(result.stdout)['rows']
            except (json.JSONDecodeError, KeyError):
                rows = []
            if result.returncode != 0 or result.stderr or len(rows) != 1 or rows[0][1] != 'unknown':
                failures.append('unresolved include must emit clean JSON and remain unknown: %s' % source.strip())
        (root / 'dynamic.php').unlink()
        for case, (source, expected) in {**CASES, **NEW_CASES}.items():
            count += 1
            got = gate(root, 'page.php', source)[0]
            if got != expected:
                failures.append('%s: expected %s, got %s' % (case, expected, got))
        (root / 'page.php').unlink()
        for case, source in {**FRAGMENT_EFFECTS, **NEW_FRAGMENT_EFFECTS}.items():
            count += 1
            got = gate(root, 'fragment.php', source)[0]
            if got != 'unknown':
                failures.append('fragment with %s: expected unknown, got %s' % (case, got))
        # Words inside string literals are data, not calls.
        count += 1
        got = gate(root, 'fragment.php', FRAGMENT_TEXT)[0]
        if got != 'anonymous-allowed':
            failures.append('fragment with call-like text in a string: expected anonymous-allowed, got %s' % got)
        count += 1
        got = gate(root, 'fragment.php', FRAGMENT_HALTS)[0]
        if got != 'anonymous-allowed':
            failures.append('fragment that stops at an undefined function: expected anonymous-allowed, got %s' % got)
        # Including declarations is fine, until the included file gains code.
        count += 1
        got = gate(root, 'fragment.php', FRAGMENT_INCLUDES_DECLARATIONS)[0]
        if got != 'anonymous-allowed':
            failures.append('fragment including declarations only: expected anonymous-allowed, got %s' % got)
        count += 1
        (root / 'lib/declarations.php').write_text("<?php\nfunction declared() {\n}\nunlink('/tmp/x');\n")
        got = gate(root, 'fragment.php', FRAGMENT_INCLUDES_DECLARATIONS)[0]
        (root / 'lib/declarations.php').write_text("<?php\nfunction declared() {\n}\n")
        if got != 'unknown':
            failures.append('fragment including a file that gained top-level code: expected unknown, got %s' % got)
        for source, expected in ((HALTING, 'unknown'), (NOT_HALTING, 'unknown'), (CSRF_DECLARATIONS, 'anonymous-allowed')):
            count += 1
            got = gate(root, 'include/csrf.php', source)[0]
            if got != expected:
                failures.append('include/csrf.php with %s: expected %s, got %s' % (source.splitlines()[1], expected, got))
        (root / 'include/csrf.php').unlink()
        # The one reviewed non-literal output, only where it was reviewed.
        count += 1
        (root / 'runtime_host.php').write_text("<?php\ninclude('./include/runtime.php');\n")
        got = gate(root, 'include/runtime.php', RUNTIME)[0]
        if got != 'anonymous-allowed':
            failures.append('include/runtime.php with its version notice: expected anonymous-allowed, got %s' % got)
        (root / 'include/runtime.php').unlink()
        (root / 'runtime_host.php').unlink()
        # Reformatting a fragment keeps its pin.
        count += 1
        spaced = FRAGMENT_TEXT.replace("echo 'PHP", "/* note */\necho   'PHP")
        if gate(root, 'fragment.php', spaced) != gate(root, 'fragment.php', FRAGMENT_TEXT):
            failures.append('fragment pin changed on a formatting-only edit')

        # An effect ahead of a self-gated check, or a change to it, moves the
        # pin, so it shows as drift against the baseline.
        count += 1
        clean = gate(root, 'remote_agent.php', SELF_GATED % '')
        moved = gate(root, 'remote_agent.php', SELF_GATED % "unlink($_GET['f']);\n")
        if clean[0] != 'anonymous-allowed' or moved[0] != 'anonymous-allowed' or clean[1] == moved[1]:
            failures.append('effect before a self-gated check: expected a new pin, got %s then %s' % (clean, moved))
        for case, source in SELF_GATED_MOVED.items():
            count += 1
            got = gate(root, 'remote_agent.php', source)[0]
            if got != 'unknown':
                failures.append('self-gated %s: expected unknown, got %s' % (case, got))
        for case, (name, source, expected) in SELF_GATED_SHAPES.items():
            count += 1
            got = gate(root, name, source)[0]
            (root / name).unlink()
            if got != expected:
                failures.append('self-gated %s: expected %s, got %s' % (case, expected, got))

        for case, text in UNREADABLE_REALMS.items():
            count += 1
            (root / 'include/global_arrays.php').write_text(text)
            try:
                run(root, [])
                failures.append('unreadable realm entry (%s): expected the generator to stop' % case)
            except SystemExit:
                pass
        (root / 'include/global_arrays.php').write_text(REALMS)
        count += 1
        if gate(root, 'dq.php', GATED)[0] != 'realm:3':
            failures.append('double-quoted realm key: expected realm:3')
        count += 1
        got = gate(root, 'open.php', "<?php\n$guest_account = true;\n" + AUTH)[0]
        if got != 'guest-or-authenticated':
            failures.append('guest page with realm -1: expected guest-or-authenticated, got %s' % got)
        for case, (condition, expected) in GUEST_REFUSAL_CASES.items():
            count += 1
            (root / 'include/auth.php').write_text(GUEST_REFUSAL % condition)
            got = gate(root, 'page.php', "<?php\n$guest_account = true;\n" + AUTH)[0]
            if got != expected:
                failures.append('guest flag %s: expected %s, got %s' % (case, expected, got))
        (root / 'include/auth.php').write_text('<?php\n')
        (root / 'page.php').unlink()

    with tempfile.TemporaryDirectory(prefix='entry-classifier-routes-') as directory:
        root = tree(directory)
        for path, text in (('src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', SESSION),
                           ('src/Fixture/TwoActions.php', CONTROLLER), ('src/Fixture/Sites.php', SERVICE),
                           ('src/Fixture/ServiceActions.php', SERVICE_CONTROLLER), ('src/Fixture/Who.php', WHO),
                           ('src/Fixture/WhoActions.php', WHO_CONTROLLER),
                           ('src/Fixture/CheckedQuery.php', CHECKED_QUERY), ('src/Fixture/Selection.php', SELECTION),
                           ('src/Fixture/HandedActions.php', HANDED_CONTROLLER)):
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text(text)
        # A check in one action, or in one method of a used class, must not
        # cover a sibling.
        rows = run(root, [])
        for entry, expected in ROUTES.items():
            count += 1
            got = rows.get(entry, ('missing',))[0]
            if got != expected:
                failures.append('route %s: expected %s, got %s' % (entry, expected, got))
        for entry, grant in GRANTS.items():
            count += 1
            if not rows.get(entry, ('', ''))[1].endswith('; ' + grant):
                failures.append('route %s: expected %s read from the session adapter, got %s' % (entry, grant, rows.get(entry)))

        authenticated = """<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
use Symfony\\Component\\Routing\\Attribute\\Route;
use Symfony\\Component\\HttpFoundation\\Response;
final class AuthenticatedOnly {
    #[Route('/authenticated-console', name: 'authenticated_console')]
    public function both(AuthenticatedAccess $access, ConsoleAccess $console): Response {
        $actor = $access->authenticatedActor();
        if ($actor === null) { return new Response('', 401); }
        $consoleActor = $console->consoleActor();
        if ($consoleActor === null || $consoleActor->id !== $actor->id) { return new Response('', 403); }
        return new Response();
    }
    #[Route('/authenticated', name: 'authenticated')]
    public function guarded(AuthenticatedAccess $access): Response {
        $actor = $access->authenticatedActor();
        if ($actor === null) { return new Response('', 401); }
        return new Response();
    }
    #[Route('/authenticated-unguarded', name: 'authenticated_unguarded')]
    public function unguarded(AuthenticatedAccess $access): Response {
        $actor = $access->authenticatedActor();
        return new Response();
    }
    #[Route('/authenticated-late', name: 'authenticated_late')]
    public function late(AuthenticatedAccess $access): Response {
        file_put_contents('/tmp/side-effect', 'x');
        $actor = $access->authenticatedActor();
        if ($actor === null) { return new Response('', 401); }
        return new Response();
    }
}
"""
        (root / 'src/Fixture/AuthenticatedOnly.php').write_text(authenticated)
        rows = run(root, [])
        for path, expected in [('app.php/authenticated', 'symfony:authenticated'), ('app.php/authenticated-unguarded', 'unknown'), ('app.php/authenticated-late', 'unknown')]:
            count += 1
            if rows.get(path, ('missing',))[0] != expected:
                failures.append('authenticated-only guard: ' + path + ' ' + str(rows.get(path)))
        count += 1
        if not rows['app.php/authenticated'][1].endswith('; AuthenticatedAccess signed-in account; no realm required'):
            failures.append('authenticated-only page acquired a realm')
        count += 1
        if not rows['app.php/authenticated-console'][1].endswith('; ConsoleAccess realm 8'):
            failures.append('combined authentication and console guard lost realm 8')

        nullable = """<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess;
use Symfony\\Component\\Routing\\Attribute\\Route;
use Symfony\\Component\\HttpFoundation\\Response;
final class NullableQuery {
    public function __construct(private AuthenticatedAccess $access) {}
    public function __invoke(): ?array {
        $actor = $this->access->authenticatedActor();
        if ($actor === null) { return null; }
        return ['allowed'];
    }
    #[Route('/nullable-refused', name: 'nullable_refused')]
    public function refused(NullableQuery $query): Response {
        $result = $query();
        if ($result === null) { return new Response('', 401); }
        return new Response();
    }
    #[Route('/nullable-ignored', name: 'nullable_ignored')]
    public function ignored(NullableQuery $query): Response {
        $result = $query();
        return new Response();
    }
    #[Route('/nullable-side-effect', name: 'nullable_side_effect')]
    public function sideEffect(NullableQuery $query): Response {
        $result = $query();
        if ($result === null) { file_put_contents('/tmp/side-effect', 'x'); return new Response('', 401); }
        return new Response();
    }
}
"""
        (root / 'src/Fixture/NullableQuery.php').write_text(nullable)
        rows = run(root, [])
        for path, expected in [('app.php/nullable-refused', 'symfony:nullable_refused'),
                               ('app.php/nullable-ignored', 'unknown'), ('app.php/nullable-side-effect', 'unknown')]:
            count += 1
            if rows.get(path, ('missing',))[0] != expected:
                failures.append('nullable application query refusal: ' + path + ' ' + str(rows.get(path)))

        count += 1
        (root / 'src/Fixture/OtherAccess.php').write_text("<?php namespace Kadupul\\Fixture; final class OtherAccess implements \\Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess { public function authenticatedActor(): ?Actor { return new Actor(); } }")
        try:
            run(root, [])
            failures.append('AuthenticatedAccess alternate implementation must stop classification')
        except SystemExit:
            pass
        (root / 'src/Fixture/OtherAccess.php').unlink()

        # The About-specific adapter is accepted only with the exact reviewed
        # principal/persistence bundle and actual service binding. Changes to
        # one delegated helper must invalidate the authentication declaration.
        checkout = Path(__file__).resolve().parents[2]
        about_bundle = [
            'src/IdentityAccess/Infrastructure/Legacy/' + name + '.php'
            for name in ('LegacyAboutAccess', 'LegacyBrowserAuthentication',
                         'BrowserAuthenticationSql', 'NativeAuthenticationSession',
                         'AuthenticationFileSessionHandler',
                         'AuthenticationDatabaseSessionHandler', 'SharedSession',
                         'ReadOnlyDatabaseSessionHandler', 'NativeSessionRevocation',
                         'LegacyPasswordHasher', 'NativeLocalCredentials', 'NativeLocalLoginPolicy', 'NativePasswordComplexity', 'NativeAccountLockoutStatus')
        ] + ['config/services.yaml', 'lib/auth.php', 'lib/session_metadata.php',
             'src/IdentityAccess/Application/Port/LocalCredentials.php',
             'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php',
             'src/IdentityAccess/Application/Port/LocalLoginPolicy.php',
             'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php',
             'src/IdentityAccess/Domain/PasswordComplexity.php',
             'src/IdentityAccess/Application/Port/AccountLockoutStatus.php',
             'src/IdentityAccess/Application/Query/IsAccountLocked.php',
             'src/IdentityAccess/Infrastructure/Symfony/Security/Api/ApiRequests.php']
        originals = {}
        for relative in about_bundle:
            target = root / relative
            target.parent.mkdir(parents=True, exist_ok=True)
            originals[relative] = (checkout / relative).read_text()
            target.write_text(originals[relative])
        rows = run(root, [])
        for path, expected in [('app.php/authenticated', 'symfony:authenticated'),
                               ('app.php/authenticated-unguarded', 'unknown'),
                               ('app.php/authenticated-late', 'unknown')]:
            count += 1
            if rows.get(path, ('missing',))[0] != expected:
                failures.append('About authenticated first-effect guard: ' + path)
        for relative in about_bundle:
            target = root / relative
            for mutation in ('changed', 'missing'):
                count += 1
                if mutation == 'changed':
                    target.write_text(originals[relative] + '\n// Unreviewed fixture change.\n')
                else:
                    target.unlink()
                try:
                    run(root, [])
                    failures.append('About ' + mutation + ' handoff must stop classification: ' + relative)
                except SystemExit:
                    pass
                finally:
                    target.write_text(originals[relative])
        changed_guards = [
            ('LegacyAboutAccess', '$snapshot = $this->session->read();',
             '$snapshot = []; return new Actor(9, "unverified");'),
            ('LegacyBrowserAuthentication', "['REMOTE_USER', 'REDIRECT_REMOTE_USER']",
             "['PHP_AUTH_USER']"),
            ('LegacyBrowserAuthentication', "$request->attributes->get('_route')",
             "'platform_about'"),
            ('NativeAuthenticationSession', "'use_cookies' => false",
             "'use_cookies' => true"),
            ('AuthenticationDatabaseSessionHandler', '$statement->rowCount() !== 1', 'false'),
            ('BrowserAuthenticationSql', "$state !== '00000'", "false"),
        ]
        for name, before, after in changed_guards:
            relative = 'src/IdentityAccess/Infrastructure/Legacy/' + name + '.php'
            target = root / relative
            count += 1
            if before not in originals[relative]:
                failures.append('About negative fixture does not change its intended guard: ' + name)
                continue
            target.write_text(originals[relative].replace(before, after, 1))
            try:
                run(root, [])
                failures.append('About unreviewed guard must stop classification: ' + name)
            except SystemExit:
                pass
            finally:
                target.write_text(originals[relative])
        overrides = root / 'config/services_test.yaml'
        overrides.write_text('services: {}\n')
        count += 1
        try:
            run(root, [])
            failures.append('About unreviewed environment service binding must stop classification')
        except SystemExit:
            pass
        finally:
            overrides.unlink()
        alternate = root / 'src/Fixture/OtherAccess.php'
        alternate.write_text("<?php namespace Kadupul\\Fixture; final class OtherAccess implements \\Kadupul\\IdentityAccess\\Contract\\AuthenticatedAccess { public function authenticatedActor(): ?Actor { return new Actor(); } }")
        count += 1
        try:
            run(root, [])
            failures.append('About alternate AuthenticatedAccess implementation must stop classification')
        except SystemExit:
            pass
        finally:
            alternate.unlink()
        for relative in about_bundle:
            (root / relative).unlink()

        # A route under an alias is not missed.
        count += 1
        (root / 'src/Fixture/Aliased.php').write_text(ALIASED_CONTROLLER)
        rows = run(root, [])
        if rows.get('app.php/aliased', ('missing',))[0] != 'unknown' or rows.get('app.php', ('missing',))[0] != 'unknown':
            failures.append('aliased #[Route]: expected unknown rows, got %s' % {k: v for k, v in rows.items() if 'aliased' in k or k == 'app.php'})

    project = Path(__file__).resolve().parents[2]
    feature_cases = {
        'direct': ("$access->authorize();", True),
        'delegated': ("$find(1);", True),
        'conditional': ("if ($request->query->has('check')) { $access->authorize(); }", False),
        'input first': ("$query = $request->query->all(); $access->authorize();", False),
        'effect first': ("unlink('/tmp/x'); $access->authorize();", False),
        'swallowed': ("try { $access->authorize(); } catch (\\Throwable) {}", False),
        'refused exception': ("try { $access->authorize(); } catch (\\Throwable) { return new Response('', 403); }", True),
        'missing': ("$query = $request->query->all();", False),
        'wrong guard': ("$console->consoleActor();", False),
        'early return': ("if (true) { return new Response('feature data'); } $access->authorize();", False),
    }
    # route, realm, module, contract, reviewed sources, one (original, tampered) edit per source;
    # the Graphing feature helpers are the access class, its feature SQL subclass, and the shared LegacyPdoSql whose '00000' guard they inherit
    feature_specs = {
        'Palette': ('/graphing/colors', 5, 'Graphing', 'PaletteColorAccess',
                    ['src/Graphing/Infrastructure/Legacy/LegacyPaletteColorAccess.php', 'src/Graphing/Infrastructure/Legacy/PaletteSql.php', 'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php'],
                    [('REALM_ID = 5', 'REALM_ID = 6'), ('extends LegacyPdoSql', 'extends \\stdClass'), ("!== '00000'", "=== '00000'")]),
        'GPRINT': ('/graphing/gprint-presets', 5, 'Graphing', 'GprintPresetAccess',
                   ['src/Graphing/Infrastructure/Legacy/LegacyGprintPresetAccess.php', 'src/Graphing/Infrastructure/Legacy/GprintPresetSql.php', 'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php'],
                   [('REALM_ID = 5', 'REALM_ID = 6'), ('extends LegacyPdoSql', 'extends \\stdClass'), ("!== '00000'", "=== '00000'")]),
        'Color template': ('/graphing/color-templates', 5, 'Graphing', 'ColorTemplateAccess',
                           ['src/Graphing/Infrastructure/Legacy/LegacyColorTemplateAccess.php', 'src/Graphing/Infrastructure/Legacy/ColorTemplateSql.php', 'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php'],
                           [('REALM_ID = 5', 'REALM_ID = 6'), ('extends LegacyPdoSql', 'extends \\stdClass'), ("!== '00000'", "=== '00000'")]),
        'RRD check': ('/utilities/rrd-check', 15, 'Platform', 'RrdCheckAccess',
                      ['src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php'],
                      [('UTILITIES_REALM = 15', 'UTILITIES_REALM = 16')]),
        'System diagnostics': ('/utilities/system', 15, 'Platform', 'RrdCheckAccess',
                               ['src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php'],
                               [('UTILITIES_REALM = 15', 'UTILITIES_REALM = 16')]),
        'Data source profile': ('/graphing/data-source-profiles', 9, 'Graphing', 'DataSourceProfileAccess',
                                ['src/Graphing/Infrastructure/Persistence/DbalDataSourceProfileAccess.php', 'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php'],
                                [('PROFILE_REALM = 9', 'PROFILE_REALM = 10'), ('CONSOLE_REALM = 8', 'CONSOLE_REALM = 9')]),
        'Graph item input': ('/graphing/graph-templates', 10, 'Graphing', 'GraphTemplateAccess',
                             ['src/Graphing/Infrastructure/Persistence/DbalGraphTemplateAccess.php', 'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php'],
                             [('TEMPLATES_REALM = 10', 'TEMPLATES_REALM = 11'), ('CONSOLE_REALM = 8', 'CONSOLE_REALM = 9')]),
        'CDEF': ('/graph-definitions/cdefs', 14, 'GraphDefinition', 'CdefAccess',
                 ['src/GraphDefinition/Infrastructure/Persistence/DbalCdefAccess.php'],
                 [('CDEF_REALM = 14', 'CDEF_REALM = 15')]),
        'Automation template': ('/automation/templates', 23, 'Automation', 'AutomationTemplateAccess',
                                ['src/Automation/Infrastructure/Persistence/DbalAutomationTemplateAccess.php'],
                                [('AUTOMATION_REALM = 23', 'AUTOMATION_REALM = 24')]),
        'Alert rule': ('/alerting/rules', 29, 'Alerting', 'RuleAccess',
                       ['src/Alerting/Infrastructure/Dbal/DbalRuleAccess.php', 'src/Alerting/Infrastructure/Dbal/AlertingRealmCheck.php'],
                       [('RULES_REALM = 29', 'RULES_REALM = 30'), ("$user['locked'] === 'on'", "$user['locked'] === 'no'")]),
        'Alert incident': ('/alerting/incidents', 30, 'Alerting', 'IncidentAccess',
                           ['src/Alerting/Infrastructure/Dbal/DbalIncidentAccess.php', 'src/Alerting/Infrastructure/Dbal/AlertingRealmCheck.php'],
                           [('INCIDENTS_REALM = 30', 'INCIDENTS_REALM = 29'), ('CONSOLE_REALM = 8', 'CONSOLE_REALM = 9')]),
    }
    for feature, (route, realm, module, contract, files, tampering) in feature_specs.items():
        for label, (body, admitted) in feature_cases.items():
            with tempfile.TemporaryDirectory(prefix='entry-classifier-feature-') as directory:
                root = tree(directory)
                for path in files:
                    (root / path).parent.mkdir(parents=True, exist_ok=True)
                    (root / path).write_text((project / path).read_text())
                delegated = root / ('src/%s/Application/Query/FindFeature.php' % module)
                delegated.parent.mkdir(parents=True, exist_ok=True)
                delegated.write_text('''<?php namespace Kadupul\\%s\\Application\\Query;
final class FindFeature {
    public function __construct(private \\Kadupul\\%s\\Application\\Port\\%s $authorization) {}
    public function __invoke(int $id): int { return $this->authorization->authorize(); }
}''' % (module, module, contract))
                session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
                session.parent.mkdir(parents=True, exist_ok=True)
                session.write_text(SESSION)
                controller = root / 'src/Fixture/FeatureAction.php'
                controller.parent.mkdir(parents=True, exist_ok=True)
                controller.write_text('''<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
use Kadupul\\%s\\Application\\Port\\%s as FeatureAccess;
use Kadupul\\%s\\Application\\Query\\FindFeature;
use Symfony\\Component\\HttpFoundation\\Request;
use Symfony\\Component\\HttpFoundation\\Response;
use Symfony\\Component\\Routing\\Attribute\\Route;
final class FeatureAction {
    #[Route('%s', name: 'feature_fixture')]
    public function run(Request $request, ConsoleAccess $console, FeatureAccess $access, FindFeature $find): Response {
        $actor = $console->consoleActor();
        if ($actor === null) { return new Response('', 401); }
        %s
        return new Response();
    }
}
''' % (module, contract, module, route, body))
                row = run(root, []).get('app.php' + route, ('missing', ''))
                count += 1
                if (row[0] == 'symfony:feature_fixture' and row[1].endswith(' + realm %d' % realm)) != admitted:
                    failures.append('%s feature %s: unexpected classification %s' % (feature, label, row))
                if not admitted:
                    continue
                for path, (original, tampered) in zip(files, tampering):
                    source = root / path
                    if original not in source.read_text():
                        failures.append('%s tamper marker missing from %s' % (feature, path))
                    source.write_text(source.read_text().replace(original, tampered))
                    count += 1
                    if run(root, []).get('app.php' + route, ('missing',))[0] != 'unknown':
                        failures.append('%s changed %s was still certified' % (feature, path))
                    source.write_text((project / path).read_text())
                if label == 'delegated':
                    delegated.write_text(delegated.read_text().replace('final class', 'class'))
                    count += 1
                    if run(root, []).get('app.php' + route, ('missing',))[0] != 'unknown':
                        failures.append('%s overridable delegated authorization was still certified' % feature)
                    delegated.write_text(delegated.read_text().replace('class FindFeature', 'final class FindFeature'))
                alternative = root / 'src/Fixture/OtherFeatureAccess.php'
                alternative.write_text('<?php namespace Kadupul\\Fixture; final class OtherFeatureAccess implements \\Kadupul\\%s\\Application\\Port\\%s {}' % (module, contract))
                count += 1
                if run(root, []).get('app.php' + route, ('missing',))[0] != 'unknown':
                    failures.append('%s alternative authorization implementation was still certified' % feature)
    # Screen-dependent grants must stay bound to the actual route defaults.
    list_sources = [
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',
        'src/Navigation/Contract/Administration/ListScreen.php',
        'src/Navigation/Application/Query/ViewAdministrationList.php',
        'src/Navigation/Infrastructure/Symfony/Controller/AdministrationListController.php',
    ]
    list_routes = {'templates/devices': 12, 'templates/graphs': 10, 'templates/data-sources': 11,
                   'templates/aggregates': 5, 'data-collection/queries': 13, 'automation/snmp-options': 23,
                   'automation/graph-rules': 23, 'automation/tree-rules': 23, 'automation/networks': 23,
                   'utilities/notification-receivers': 15,
                   'administration/users': 1, 'administration/user-groups': 1, 'administration/domains': 1, 'automation/discovered-devices': 23, 'data-collection/collectors': 3, 'graphing/trees': 4, 'utilities/rrd-candidates': 15, 'utilities/snmp-objects': 15, 'utilities/snmp-notifications': 15, 'utilities/login-history': 15}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-admin-lists-') as directory:
        root = tree(directory)
        for path in list_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realm in list_routes.items():
            count += 1
            row = rows.get('app.php/' + route, ('missing', ''))
            if not row[0].startswith('symfony:admin_') or not row[1].endswith(' + realm %d' % realm):
                failures.append('Administration list %s: unexpected classification %s' % (route, row))
        for path in list_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in list_routes:
                count += 1
                if rows.get('app.php/' + route, ('missing',))[0] != 'unknown':
                    failures.append('Administration list %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())

    # Management catalogs use a separate pinned route/screen mapping, including
    # scoped parent identities. An arbitrary caller cannot inherit its grant.
    management_sources = [
        'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php',
        'src/Navigation/Contract/Management/CatalogScreen.php',
        'src/Navigation/Application/Query/ViewManagementCatalog.php',
        'src/Navigation/Infrastructure/Symfony/Controller/ManagementCatalogController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/PersonalReportCatalogController.php',
    ]
    management_routes = {'graphs': 5, 'data-sources': 3, 'aggregate-graphs': 5, 'reports': 21, 'my-reports': 22, 'plugins': 101, 'graph-template-items/{id}': 10, 'graph-template-inputs/{id}': 10, 'device-template-graphs/{id}': 12, 'data-query-graphs/{id}': 13, 'graph-input-items/{id}': 10, 'query-data-sources/{id}': 13, 'query-graph-suggestions/{id}': 13, 'query-data-suggestions/{id}': 13, 'query-device-templates/{id}': 13, 'graph-device-templates/{id}': 10, 'snmp-mibs': 15, 'mib-objects/{id}': 15, 'mib-conventions/{id}': 15, 'mib-notification-attributes/{id}': 15}
    management_routes.update({'graph-items/{id}': 5, 'graph-data-sources/{id}': 5, 'aggregate-members/{id}': 5, 'data-source-definitions/{id}': 3, 'data-source-graphs/{id}': 3, 'report-items/{id}': 21, 'my-report-items/{id}': 22, 'tree-items/{id}': 4, 'collector-devices/{id}': 3, 'network-devices/{id}': 23})
    with tempfile.TemporaryDirectory(prefix='entry-classifier-management-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in management_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realm in management_routes.items():
            count += 1
            row = rows.get('app.php/management/' + route, ('missing', ''))
            suffix = ' + realm %d' % realm + (' + realm 12' if route.startswith(('query-device-templates/', 'graph-device-templates/')) else '')
            suffix += ' + realm 3' if route.startswith('graph-data-sources/') else (' + realm 5' if route.startswith('data-source-graphs/') else '')
            if not row[0].startswith('symfony:management_') or not row[1].endswith(suffix):
                failures.append('Management catalog %s: unexpected classification %s' % (route, row))
        for path in management_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in management_routes:
                count += 1
                if rows.get('app.php/management/' + route, ('missing',))[0] != 'unknown':
                    failures.append('Management catalog %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
        controller = root / management_sources[-2]
        original = controller.read_text()
        controller.write_text(original.replace('final readonly class ManagementCatalogController',
                                               'final readonly class OtherCatalogController'))
        rows = run(root, [])
        for route in management_routes:
            count += 1
            if rows.get('app.php/management/' + route, ('missing',))[0] != 'unknown':
                failures.append('An unpinned management controller inherited a feature grant: ' + route)
    # Template detail views pin both their primary and related feature grants.
    template_sources = [
        'src/Navigation/Contract/TemplateView.php',
        'src/Navigation/Application/Query/ViewTemplateDetails.php',
        'src/Navigation/Infrastructure/Symfony/Controller/TemplateDetailsController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php',
        'src/Navigation/Infrastructure/Persistence/RequiredTemplateDetailsAccess.php',
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',
        'src/Navigation/Contract/Administration/ListScreen.php',
    ]
    template_routes = {'data-settings': [11], 'data-input-fields': [11], 'data-graph-templates': [11, 10],
                       'data-query-mappings': [11, 13], 'graph-settings': [10], 'graph-data-sources': [10, 11],
                       'graph-query-mappings': [10, 13], 'graph-aggregate-templates': [10, 5],
                       'aggregate-settings': [5, 10], 'aggregate-graph-settings': [5]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in template_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in template_routes.items():
            count += 1
            row = rows.get('app.php/template-details/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:template_view_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in template_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in template_routes:
                count += 1
                if rows.get('app.php/template-details/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Template detail views pin both their primary and related feature grants.
    dependency_sources = ['src/Navigation/Contract/TemplateDependencyView.php', 'src/Navigation/Application/Query/ViewTemplateDependencies.php', 'src/Navigation/Infrastructure/Symfony/Controller/TemplateDependenciesController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Persistence/RequiredTemplateDependencyAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalTemplateDependencies.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php', 'src/Graphing/Contract/ProfileReadAccess.php', 'src/Graphing/Contract/ProfileReadDenied.php', 'src/Graphing/Infrastructure/Persistence/DbalProfileReadAccess.php', 'src/Graphing/Application/Port/DataSourceProfileAccess.php', 'src/Graphing/Infrastructure/Persistence/DbalDataSourceProfileAccess.php', 'src/Graphing/Infrastructure/Persistence/DbalRealmPolicy.php']
    dependency_routes = {'device-template-automation-selectors': [12, 23], 'data-template-profile-settings': [11, 9], 'data-template-consolidation-functions': [11, 9], 'data-template-retention': [11, 9], 'data-template-output-mappings': [11], 'graph-template-query-suggestions': [10, 13], 'graph-template-data-suggestions': [10, 13, 11], 'data-template-query-suggestions': [11, 13], 'device-template-print-formats': [12, 10, 5], 'device-template-source-definitions': [12, 10, 11]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in dependency_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in dependency_routes.items():
            count += 1
            row = rows.get('app.php/template-dependencies/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:template_dependency_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in dependency_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in dependency_routes:
                count += 1
                if rows.get('app.php/template-dependencies/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
        unexpected = root / 'src/Graphing/Infrastructure/Persistence/UnexpectedProfileAccess.php'
        for contract in ['Kadupul\\Graphing\\Contract\\ProfileReadAccess', 'Kadupul\\Graphing\\Application\\Port\\DataSourceProfileAccess']:
            actor = chr(92) + 'Kadupul' + chr(92) + 'IdentityAccess' + chr(92) + 'Contract' + chr(92) + 'Actor'
            methods = 'public function authorize(): void {}' if contract.endswith('ProfileReadAccess') else (
                'public function authorize(): ' + actor + ' { throw new ' + chr(92) + 'RuntimeException(); } '
                'public function assertCurrent(int $actorId): void {}')
            unexpected.write_text('<?php namespace ScopeFixture; final class UnexpectedProfileAccess implements ' + chr(92) + contract + ' { ' + methods + ' }')
            rows = run(root, [])
            for route in ['data-template-profile-settings', 'data-template-consolidation-functions', 'data-template-retention']:
                count += 1
                if rows.get('app.php/template-dependencies/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Alternate profile access implementation was certified: ' + route)
            unexpected.unlink()
    function_sources = ['src/Navigation/Contract/FunctionReferenceView.php', 'src/Navigation/Application/Query/ViewFunctionReferences.php', 'src/Navigation/Infrastructure/Symfony/Controller/FunctionReferencesController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Persistence/RequiredFunctionReferenceAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalFunctionReferences.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php', 'src/GraphDefinition/Contract/FunctionReadAccess.php', 'src/GraphDefinition/Contract/FunctionReadDenied.php', 'src/GraphDefinition/Infrastructure/Persistence/DbalFunctionReadAccess.php', 'src/GraphDefinition/Application/Port/CdefAccess.php', 'src/GraphDefinition/Infrastructure/Persistence/DbalCdefAccess.php']
    function_routes = {'graph-template-cdefs': [10, 14], 'graph-template-vdefs': [10, 14], 'device-template-cdefs': [12, 10, 14], 'device-template-vdefs': [12, 10, 14], 'data-template-cdefs': [11, 10, 14], 'data-template-vdefs': [11, 10, 14], 'query-cdefs': [13, 10, 14], 'query-vdefs': [13, 10, 14], 'aggregate-base-cdefs': [5, 10, 14], 'aggregate-override-cdefs': [5, 10, 14]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in function_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in function_routes.items():
            count += 1
            row = rows.get('app.php/function-references/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:function_reference_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in function_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in function_routes:
                count += 1
                if rows.get('app.php/function-references/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
        unexpected = root / 'src/GraphDefinition/Infrastructure/Persistence/UnexpectedFunctionAccess.php'
        for contract in ['Kadupul\\GraphDefinition\\Contract\\FunctionReadAccess', 'Kadupul\\GraphDefinition\\Application\\Port\\CdefAccess']:
            actor = chr(92) + 'Kadupul' + chr(92) + 'IdentityAccess' + chr(92) + 'Contract' + chr(92) + 'Actor'
            methods = 'public function authorize(): void {}' if contract.endswith('FunctionReadAccess') else (
                'public function authorize(): ' + actor + ' { throw new ' + chr(92) + 'RuntimeException(); } '
                'public function assertCurrent(int $actorId): void {}')
            unexpected.write_text('<?php namespace ScopeFixture; final class UnexpectedFunctionAccess implements ' + chr(92) + contract + ' { ' + methods + ' }')
            rows = run(root, [])
            for route in function_routes:
                count += 1
                if rows.get('app.php/function-references/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Alternate function access implementation was certified: ' + route)
            unexpected.unlink()
    # Template detail views pin both their primary and related feature grants.
    reference_sources = ['src/Navigation/Contract/ReferenceView.php', 'src/Navigation/Application/Query/ViewReferenceDetails.php', 'src/Navigation/Infrastructure/Symfony/Controller/ReferenceDetailsController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Persistence/RequiredReferenceDetailsAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalReferenceDetails.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php', 'src/Navigation/Contract/Management/CatalogScreen.php']
    reference_routes = {'domain-directory-settings': [1], 'domain-accounts': [1], 'user-login-history': [1, 15], 'user-owned-reports': [1, 21], 'data-template-output-fields': [11], 'graph-template-colors': [10, 5], 'graph-template-source-definitions': [10, 11], 'graph-template-input-bindings': [10], 'graph-template-print-formats': [10, 5], 'aggregate-template-color-items': [5, 10]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in reference_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in reference_routes.items():
            count += 1
            row = rows.get('app.php/references/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:reference_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in reference_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in reference_routes:
                count += 1
                if rows.get('app.php/references/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Template detail views pin both their primary and related feature grants.
    operational_sources = [
        'src/Navigation/Contract/OperationalView.php',
        'src/Navigation/Application/Query/ViewOperationalStatus.php',
        'src/Navigation/Infrastructure/Symfony/Controller/OperationalStatusController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php',
        'src/Navigation/Infrastructure/Persistence/RequiredOperationalStatusAccess.php',
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',
        'src/Navigation/Contract/Administration/ListScreen.php',
    ]
    operational_routes = {'network-notifications': [23], 'network-last-run': [23], 'network-scan-queue': [23], 'network-processes': [23], 'collector-timings': [3, 15], 'collector-networks': [3, 23], 'collector-discovery-processes': [3, 23], 'collector-command-summary': [3, 15], 'collector-polling-statistics': [3, 15], 'collector-synchronization': [3, 15]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in operational_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in operational_routes.items():
            count += 1
            row = rows.get('app.php/operations/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:operational_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in operational_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in operational_routes:
                count += 1
                if rows.get('app.php/operations/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Template detail views pin both their primary and related feature grants.
    report_plugin_sources = ['src/Navigation/Contract/ReportPluginView.php', 'src/Navigation/Application/Query/ViewReportPluginDetails.php', 'src/Navigation/Infrastructure/Symfony/Controller/ReportPluginDetailsController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Symfony/Controller/PersonalReportDetailsController.php', 'src/Navigation/Infrastructure/Persistence/RequiredReportPluginDetailsAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalReportPluginDetails.php', 'src/Navigation/Infrastructure/Persistence/DbalManagementCatalogAccess.php', 'src/Navigation/Contract/Management/CatalogScreen.php']
    report_plugin_routes = {'report-settings': [21], 'report-schedules': [21], 'report-items': [21], 'my-report-settings': [22], 'my-report-schedules': [22], 'my-report-items': [22], 'plugin-details': [101], 'plugin-hooks': [101], 'plugin-realms': [101], 'plugin-database-changes': [101]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-template-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in report_plugin_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in report_plugin_routes.items():
            count += 1
            row = rows.get('app.php/report-plugin/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:report_plugin_') or not row[1].endswith(suffix) or (realms == [22] and ('ConsoleAccess' in row[1] or 'realm 8' in row[1])):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in report_plugin_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in report_plugin_routes:
                count += 1
                if rows.get('app.php/report-plugin/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Template detail views pin both their primary and related feature grants.
    presentation_sources = ['src/Navigation/Contract/GraphPresentationView.php', 'src/Navigation/Application/Query/ViewGraphPresentation.php', 'src/Navigation/Infrastructure/Symfony/Controller/GraphPresentationController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Persistence/RequiredGraphPresentationAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalGraphPresentation.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php']
    presentation_routes = {'graph-scaling': [10], 'graph-grid': [10], 'graph-axes': [10], 'graph-legend': [10], 'graph-units': [10], 'aggregate-scaling': [5], 'aggregate-grid': [5], 'aggregate-axes': [5], 'aggregate-legend': [5], 'aggregate-units': [5]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-presentation-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in presentation_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in presentation_routes.items():
            count += 1
            row = rows.get('app.php/graph-presentation/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:presentation_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in presentation_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in presentation_routes:
                count += 1
                if rows.get('app.php/graph-presentation/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    queue_sources = ['src/Navigation/Contract/QueueInspectionView.php', 'src/Navigation/Application/Query/ViewQueueInspection.php', 'src/Navigation/Infrastructure/Symfony/Controller/QueueInspectionController.php', 'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php', 'src/Navigation/Infrastructure/Persistence/RequiredQueueInspectionAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalQueueInspection.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php']
    queue_routes = {'collector-polling-cache': [3, 15], 'collector-polling-schedules': [3, 15], 'collector-pending-samples': [3, 15], 'collector-rejected-samples': [3, 15], 'collector-boost-backlog': [3, 15], 'data-template-polling-cache': [11, 3, 15], 'data-template-polling-schedules': [11, 3, 15], 'data-template-pending-samples': [11, 3, 15], 'data-template-rejected-samples': [11, 3, 15], 'data-template-boost-backlog': [11, 3, 15]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-queue-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in queue_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in queue_routes.items():
            count += 1
            row = rows.get('app.php/queue-inspection/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:queue_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in queue_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in queue_routes:
                count += 1
                if rows.get('app.php/queue-inspection/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    collection_sources = [
        'src/Navigation/Contract/CollectionView.php',
        'src/Navigation/Application/Query/ViewCollectionDetails.php',
        'src/Navigation/Infrastructure/Symfony/Controller/CollectionDetailsController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php',
        'src/Navigation/Infrastructure/Persistence/RequiredCollectionDetailsAccess.php',
        'src/Navigation/Infrastructure/Persistence/DbalCollectionDetails.php',
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',  # gitleaks:allow
        'src/Navigation/Contract/Administration/ListScreen.php',
    ]
    collection_routes = {'collector-sites': [3], 'collector-device-templates': [3, 12], 'collector-query-assignments': [3, 13], 'collector-data-templates': [3, 11], 'collector-graph-templates': [3, 10, 5], 'collector-reindex-summary': [3, 13, 15], 'query-reindex-summary': [13, 3, 15], 'tree-automation-rules': [4, 23], 'graph-template-automation-rules': [10, 23, 13], 'query-automation-rules': [13, 23, 10]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-collection-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in collection_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in collection_routes.items():
            count += 1
            row = rows.get('app.php/collection-references/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:collection_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in collection_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in collection_routes:
                count += 1
                if rows.get('app.php/collection-references/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    usage_sources = [
        'src/Navigation/Contract/UsageView.php',
        'src/Navigation/Application/Query/ViewUsageDetails.php',
        'src/Navigation/Infrastructure/Symfony/Controller/UsageDetailsController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php',
        'src/Navigation/Infrastructure/Persistence/RequiredUsageDetailsAccess.php',
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',
        'src/Navigation/Contract/Administration/ListScreen.php',
    ]
    usage_routes = {'device-template-devices': [12, 3], 'data-template-instances': [11, 3], 'graph-template-instances': [10, 5], 'aggregate-template-instances': [5], 'query-devices': [13, 3], 'snmp-option-networks': [23], 'tree-rule-destination': [23, 4], 'tree-items': [4], 'collector-devices': [3], 'network-discoveries': [23]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-usage-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in usage_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in usage_routes.items():
            count += 1
            row = rows.get('app.php/usage/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:usage_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in usage_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in usage_routes:
                count += 1
                if rows.get('app.php/usage/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Template detail views pin both their primary and related feature grants.
    configuration_sources = [
        'src/Navigation/Contract/ConfigurationView.php',
        'src/Navigation/Application/Query/ViewConfigurationDetails.php',
        'src/Navigation/Infrastructure/Symfony/Controller/ConfigurationDetailsController.php',
        'src/Navigation/Infrastructure/Symfony/Controller/DetailsResponse.php',
        'src/Navigation/Infrastructure/Persistence/RequiredConfigurationDetailsAccess.php',
        'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php',
        'src/Navigation/Contract/Administration/ListScreen.php',
    ]
    configuration_routes = {'device-templates': [12], 'data-queries': [13], 'graph-rules': [23], 'tree-rules': [23], 'discovery-settings': [23], 'discovery-schedules': [23], 'collectors': [3], 'graph-trees': [4], 'authentication-domains': [1], 'notification-receivers': [15]}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-configuration-') as directory:
        root = Path(directory)
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        for path in configuration_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realms in configuration_routes.items():
            count += 1
            row = rows.get('app.php/configuration/' + route + '/{id}', ('missing', ''))
            suffix = ''.join(' + realm %d' % realm for realm in realms)
            if not row[0].startswith('symfony:configuration_') or not row[1].endswith(suffix):
                failures.append('Template details %s: unexpected classification %s' % (route, row))
        for path in configuration_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in configuration_routes:
                count += 1
                if rows.get('app.php/configuration/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Template view %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())
    # Parent-scoped admission is pinned to the complete screen/parent mapping.
    relationship_sources = ['src/Navigation/Infrastructure/Persistence/ParentRelationshipAccess.php', 'src/Navigation/Infrastructure/Persistence/DbalAdministrationListAccess.php', 'src/Navigation/Contract/Administration/ListScreen.php', 'src/Navigation/Contract/Relationships/RelationshipScreen.php', 'src/Navigation/Application/Query/ViewRelationships.php', 'src/Navigation/Infrastructure/Symfony/Controller/RelationshipController.php']
    relationship_routes = {'device-template-queries': 12, 'data-template-definitions': 11, 'aggregate-template-items': 5, 'snmp-option-entries': 23, 'graph-rule-device-criteria': 23, 'graph-rule-query-criteria': 23, 'tree-rule-device-criteria': 23, 'tree-rule-steps': 23, 'receiver-subscriptions': 15, 'receiver-history': 15, 'user-group-memberships': 1, 'group-members': 1, 'user-graphs-permissions': 1, 'user-devices-permissions': 1, 'user-templates-permissions': 1, 'user-trees-permissions': 1, 'group-graphs-permissions': 1, 'group-devices-permissions': 1, 'group-templates-permissions': 1, 'group-trees-permissions': 1, 'user-realm-grants': 1, 'user-display-preferences': 1, 'user-graph-preferences': 1, 'user-time-preferences': 1, 'user-login-options': 1, 'group-realm-grants': 1, 'group-display-preferences': 1, 'group-graph-preferences': 1, 'group-time-preferences': 1, 'group-login-options': 1}
    with tempfile.TemporaryDirectory(prefix='entry-classifier-relationships-') as directory:
        root = Path(directory)
        for path in relationship_sources:
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text((project / path).read_text())
        (root / 'include').mkdir()
        (root / 'include/global_arrays.php').write_text(REALMS)
        session = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
        session.parent.mkdir(parents=True, exist_ok=True)
        session.write_text(SESSION)
        rows = run(root, [])
        for route, realm in relationship_routes.items():
            count += 1
            row = rows.get('app.php/relationships/' + route + '/{id}', ('missing', ''))
            if not row[0].startswith('symfony:relationships_') or not row[1].endswith(' + realm %d' % realm):
                failures.append('Relationship %s: unexpected classification %s' % (route, row))
        for path in relationship_sources:
            (root / path).write_text((project / path).read_text() + '\n// Unreviewed admission change.\n')
            rows = run(root, [])
            for route in relationship_routes:
                count += 1
                if rows.get('app.php/relationships/' + route + '/{id}', ('missing',))[0] != 'unknown':
                    failures.append('Relationship %s still certified after changing %s' % (route, path))
            (root / path).write_text((project / path).read_text())

    # Verify realm metadata from the actual VDEF authorization path, including
    # the checked actor identity and side-effect ordering after console admission.
    project = Path(__file__).resolve().parents[2]
    adapter_source = (project / 'src/GraphDefinition/Infrastructure/Persistence/DoctrineVdefRealmAccess.php').read_text()
    authorization_source = (project / 'src/GraphDefinition/Application/Query/VdefAuthorization.php').read_text()
    controller_source = """<?php
namespace Kadupul\\Fixture;
use Kadupul\\IdentityAccess\\Contract\\ConsoleAccess;
use Kadupul\\GraphDefinition\\Application\\Query\\VdefAuthorization;
use Kadupul\\GraphDefinition\\Application\\Query\\VdefAccessDenied;
use Symfony\\Component\\Routing\\Attribute\\Route;
use Symfony\\Component\\HttpFoundation\\Response;
final class DefinitionActions {
    #[Route('/definition-review', name: 'definition_review', methods: ['GET'])]
    public function __invoke(ConsoleAccess $access, VdefAuthorization $authorization): Response {
        $actor = $access->consoleActor();
        if ($actor === null) { return new Response('Denied', 401); }
        try { $authorization->actor(); return new Response('Admitted', 200); }
        catch (VdefAccessDenied $error) { return new Response('Denied', 403); }
    }
}
"""
    variants = [
        ('actual realm', adapter_source, authorization_source, controller_source, ' + realm 14'),
        ('derive changed realm', adapter_source.replace('realm_id = 14', 'realm_id = 24'), authorization_source, controller_source, ' + realm 24'),
        ('wrong actor', adapter_source, authorization_source.replace('$actor->id)', '777)'), controller_source, ''),
        ('ignored refusal', adapter_source, authorization_source.replace("if (!$this->realm->canManageDefinitions($actor->id)) {\n            throw new VdefAccessDenied();\n        }", '$this->realm->canManageDefinitions($actor->id);'), controller_source, ''),
        ('write before feature', adapter_source, authorization_source, controller_source.replace('$authorization->actor();', "file_put_contents('/tmp/fixture', 'x'); $authorization->actor();"), ''),
        ('swallowed feature refusal', adapter_source, authorization_source, controller_source.replace("return new Response('Denied', 403);", "print 'ignored';"), ''),
    ]
    for label, adapter, authorization, controller, feature in variants:
        count += 1
        with tempfile.TemporaryDirectory(prefix='entry-classifier-vdef-') as directory:
            root = tree(directory)
            for path, text in [
                ('src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', SESSION),
                ('src/GraphDefinition/Infrastructure/Persistence/DoctrineVdefRealmAccess.php', adapter),
                ('src/GraphDefinition/Application/Query/VdefAuthorization.php', authorization),
                ('src/GraphDefinition/Application/Query/VdefAccessDenied.php', (project / 'src/GraphDefinition/Application/Query/VdefAccessDenied.php').read_text()),
                ('src/Fixture/DefinitionActions.php', controller),
            ]:
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                (root / path).write_text(text)
            row = run(root, []).get('app.php/definition-review', ('missing', ''))
            expected = '; ConsoleAccess realm 8' + feature
            if not row[1].endswith(expected):
                failures.append('VDEF %s: expected %s, got %s' % (label, expected, row))

    # Missing, ambiguous, or replaceable adapter metadata must stop generation.
    invalid_adapters = [
        ('dynamic realm', adapter_source.replace('realm_id = 14', 'realm_id = ?'), None),
        ('conflicting realms', adapter_source.replace('r.realm_id = 14', 'r.realm_id = 24'), None),
        ('second implementation', adapter_source, "<?php\nnamespace Kadupul\\Fixture; final class AlternateRealm implements \\Kadupul\\GraphDefinition\\Application\\Port\\VdefRealmAccess { public function canManageDefinitions(int $actorId): bool { return true; } }"),
    ]
    for label, adapter, additional in invalid_adapters:
        count += 1
        with tempfile.TemporaryDirectory(prefix='entry-classifier-vdef-invalid-') as directory:
            root = tree(directory)
            for path, text in [
                ('src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', SESSION),
                ('src/GraphDefinition/Infrastructure/Persistence/DoctrineVdefRealmAccess.php', adapter),
                ('src/GraphDefinition/Application/Query/VdefAuthorization.php', authorization_source),
                ('src/GraphDefinition/Application/Query/VdefAccessDenied.php', (project / 'src/GraphDefinition/Application/Query/VdefAccessDenied.php').read_text()),
                ('src/Fixture/DefinitionActions.php', controller_source),
            ]:
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                (root / path).write_text(text)
            if additional:
                (root / 'src/Fixture/AlternateRealm.php').write_text(additional)
            try:
                run(root, [])
                failures.append('VDEF %s: expected generation to stop' % label)
            except SystemExit:
                pass

    # A public installation signal getter is admitted only for the exact
    # reviewed contract/final implementation and an unrebound catch variable.
    upgrade_paths = [
        'src/Platform/Contract/InstallationUpgradeRequired.php',
        'src/Platform/Infrastructure/Legacy/ConsoleUpgradeRequired.php',
        'src/Platform/Infrastructure/Persistence/DbalRrdCheckAccess.php',
    ]
    upgrade_controller = r"""<?php
namespace Kadupul\Fixture;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Contract\InstallationUpgradeRequired;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
final class UpgradeGetter {
    #[Route('/utilities/rrd-check', name: 'upgrade_getter')]
    public function __invoke(ConsoleAccess $console, RrdCheckAccess $access, $writer): Response {
        $actor = $console->consoleActor();
        if ($actor === null) { return new Response('', 401); }
        try { $access->authorize(); }
        catch (InstallationUpgradeRequired $upgrade) {
            return new RedirectResponse($upgrade->location(), 302);
        }
        return new Response();
    }
}
"""
    upgrade_cases = [
        ('reviewed getter', None, None, True),
        ('rebound catch', 'controller', ("return new RedirectResponse", "$upgrade = $writer; return new RedirectResponse"), False),
        ('unbound receiver', 'controller', ('$upgrade->location()', '$writer->location()'), False),
        ('getter argument', 'controller', ('$upgrade->location()', "$upgrade->location('extra')"), False),
        ('catch side effect', 'controller', ('return new RedirectResponse', "unlink('/tmp/forbidden'); return new RedirectResponse"), False),
        ('changed getter body', upgrade_paths[1], ('return $this->location;', "unlink('/tmp/forbidden'); return $this->location;"), False),
        ('changed getter signature', upgrade_paths[1], ('location(): string', 'location(string $input): string'), False),
        ('changed signal contract', upgrade_paths[0], ('location(): string', 'location(): mixed'), False),
        ('missing signal contract', upgrade_paths[0], None, False),
        ('alternate implementation', 'extra', r'<?php namespace Kadupul\Fixture; final class OtherSignal extends \RuntimeException implements \Kadupul\Platform\Contract\InstallationUpgradeRequired { public function location(): string { return "/"; } }', False),
        ('derived interface', 'extra', r'<?php namespace Kadupul\Fixture; interface OtherSignal extends \Kadupul\Platform\Contract\InstallationUpgradeRequired {}', False),
        ('unparseable source', 'extra', '<?php this is invalid PHP !!!', False),
        ('anonymous alternate implementation', 'extra', r'<?php namespace Kadupul\Fixture; function otherSignal() { return new class extends \RuntimeException implements \Kadupul\Platform\Contract\InstallationUpgradeRequired { public function location(): string { return "/"; } }; }', False),
        ('case-variant alternate implementation', 'extra', r'<?php namespace Kadupul\Fixture; final class OtherSignal extends \RuntimeException implements \kadupul\platform\contract\installationupgraderequired { public function location(): string { return "/"; } }', False),
        ('case-variant derived interface', 'extra', r'<?php namespace Kadupul\Fixture; interface OtherSignal extends \kadupul\platform\contract\installationupgraderequired {}', False),
    ]
    for label, target, mutation, admitted in upgrade_cases:
        count += 1
        with tempfile.TemporaryDirectory(prefix='entry-upgrade-getter-') as directory:
            root = tree(directory)
            adapter = root / 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php'
            adapter.parent.mkdir(parents=True, exist_ok=True)
            adapter.write_text(SESSION)
            for relative in upgrade_paths:
                output = root / relative
                output.parent.mkdir(parents=True, exist_ok=True)
                output.write_text((project / relative).read_text())
            controller = root / 'src/Fixture/UpgradeGetter.php'
            controller.parent.mkdir(parents=True, exist_ok=True)
            controller.write_text(upgrade_controller)
            if target == 'extra':
                (controller.parent / 'OtherSignal.php').write_text(mutation)
            elif target is not None:
                output = controller if target == 'controller' else root / target
                if mutation is None:
                    output.unlink()
                else:
                    before, after = mutation
                    if before not in output.read_text():
                        failures.append('Upgrade getter mutation missed target: ' + label)
                        continue
                    output.write_text(output.read_text().replace(before, after, 1))
            row = run(root, []).get('app.php/utilities/rrd-check', ('missing', ''))
            if (row[0] == 'symfony:upgrade_getter') != admitted:
                failures.append('Upgrade getter %s: expected admitted=%s, got %s' % (label, admitted, row))

    for failure in failures:
        print('FAIL: ' + failure)
    if failures:
        return 1
    print('PASS: %d classifier fixtures fail closed' % count)
    return 0


if __name__ == '__main__':
    sys.exit(main())
