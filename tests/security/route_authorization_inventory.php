<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Requires every Symfony route to declare its authorization where Symfony can
 * see it: #[IsGranted] with a security attribute other than PUBLIC_ACCESS on
 * the action or its class, or `$this->denyAccessUnlessGranted('...')` as the
 * first statement of an AbstractController action. Anything else must be listed
 * in the baseline, either as public with a reason or as legacy.
 *
 * Legacy routes check access imperatively inside the action (ConsoleAccess and
 * a module's Access port). The entry-point classifier proves each of those
 * checks. A legacy row needs a classifier row for the same route that is not
 * anonymous. Until the native-session firewall covers migrated routes, a new
 * route cannot use #[IsGranted] with a session, so with --base a new legacy
 * row is accepted only when every classifier row for the route records a
 * ConsoleAccess realm or AuthenticatedAccess gate. The row still appears in
 * the diff with its reason. A public row needs a reason, and with --base a new
 * public row is accepted only when the classifier records the route as
 * anonymous-allowed, which takes a reviewed change to classify_entry_points.php.
 *
 * access_control rules are not credited: they apply only inside a firewall,
 * and this inventory does not prove firewall coverage. An access_control key
 * in config/packages fails the run unless it is the only one in its file,
 * sits directly under the top-level security section, and every rule under it
 * repeats a firewall declared beside it (the rule's path is the firewall's
 * pattern) and requires IS_AUTHENTICATED_FULLY: that can only deny, and
 * credits no route. Rules that do more are accepted only in
 * config/packages/security.yaml while classify_entry_points.php pins the
 * file's bytes as reviewed; they credit no route either, so each route they
 * open still needs its public row and its anonymous classification.
 *
 * Usage:
 *   php tests/security/route_authorization_inventory.php
 *       print each route and its declared authorization
 *   php tests/security/route_authorization_inventory.php --check [--base REF]
 *       fail on an undeclared route missing from the baseline, a stale or
 *       inconsistent baseline row, or, with --base, a baseline that admits a
 *       route the baseline at REF did not
 *   --routes FILE [--root DIR]
 *       read routes from JSON instead of booting the kernel, and the
 *       baselines and config/packages from DIR (tests)
 *   --facts FILE CLASS::METHOD
 *       print what the inventory reads from one action (tests)
 */

namespace Kadupul\Tests\Security\RouteAuthorization;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

const BASELINE = 'tests/security/baselines/route_authorization.baseline.tsv';
const ENTRY_POINTS = 'tests/security/baselines/entry_points.baseline.tsv';
const CONFIG = 'config/packages';
const SECURITY_CONFIGURATION = 'config/packages/security.yaml';
const CLASSIFIER = 'tests/security/classify_entry_points.php';
const HEADER = "route\tstatus\tcontroller\treason";
const STATUSES = ['public', 'legacy'];
const DECLARED = ['is-granted', 'deny-access-unless-granted'];

function fail(string $message): never
{
    fwrite(STDERR, 'route authorization: ' . $message . "\n");
    exit(1);
}

/**
 * How one controller action declares authorization, or 'none'.
 */
function declared(string $class, string $method): string
{
    if (!class_exists($class)) {
        fail("controller class $class does not exist");
    }
    $reflection = new \ReflectionClass($class);
    if (!$reflection->hasMethod($method)) {
        fail("controller $class has no method $method");
    }
    $action = $reflection->getMethod($method);
    // Only IsGranted itself: a subclass can pass any attribute to its parent.
    foreach ([...$action->getAttributes(IsGranted::class), ...$reflection->getAttributes(IsGranted::class)] as $attribute) {
        try {
            $arguments = $attribute->getArguments();
        } catch (\Error) {
            // An argument that cannot be built (an Expression without the
            // component) is not a literal security attribute either.
            continue;
        }
        // A `methods` list leaves the other HTTP methods unchecked.
        if (($arguments['methods'] ?? $arguments[5] ?? []) === []
            && denies_someone($arguments['attribute'] ?? $arguments[0] ?? null)) {
            return 'is-granted';
        }
    }

    return denies_first($reflection, $action) ? 'deny-access-unless-granted' : 'none';
}

/**
 * A security attribute that can refuse an anonymous caller. Expressions are
 * not credited: `new Expression('true')` admits everyone.
 */
function denies_someone(mixed $attribute): bool
{
    return is_string($attribute) && $attribute !== ''
        && !in_array($attribute, ['PUBLIC_ACCESS', 'IS_AUTHENTICATED_ANONYMOUSLY'], true);
}

/**
 * True when the action's first statement is
 * `$this->denyAccessUnlessGranted('LITERAL', ...)` and $this is an
 * AbstractController. Anywhere later it could sit behind a return or a
 * branch, and a call in a service the action uses is not credited: the
 * route must say it.
 */
function denies_first(\ReflectionClass $class, \ReflectionMethod $action): bool
{
    if (!$class->isSubclassOf(AbstractController::class) || $action->getFileName() === false
        || $class->getMethod('denyAccessUnlessGranted')->getDeclaringClass()->getName() !== AbstractController::class) {
        return false;
    }
    $source = file_get_contents($action->getFileName());
    if ($source === false) {
        fail("cannot read {$action->getFileName()}");
    }
    $statements = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
    $method = (new NodeFinder())->findFirst($statements, static fn(Node $node): bool => $node instanceof Stmt\ClassMethod
        && $node->name->toLowerString() === strtolower($action->getName())
        && $node->getStartLine() === $action->getStartLine());
    $first = $method instanceof Stmt\ClassMethod ? ($method->stmts[0] ?? null) : null;
    if (!$first instanceof Stmt\Expression || !$first->expr instanceof Expr\MethodCall) {
        return false;
    }
    $call = $first->expr;
    $argument = $call->getArgs()[0]->value ?? null;

    return $call->var instanceof Expr\Variable && $call->var->name === 'this'
        && $call->name instanceof Node\Identifier && $call->name->toLowerString() === 'denyaccessunlessgranted'
        && $argument instanceof Node\Scalar\String_ && denies_someone($argument->value);
}

/**
 * @return array<string, array{path: string, controller: string, declared: string}>
 */
function routes_from(RouteCollection $collection): array
{
    $routes = [];
    foreach ($collection->all() as $name => $route) {
        $controller = $route->getDefault('_controller');
        if (!is_string($controller) || $controller === '') {
            fail("route $name has no controller string");
        }
        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        $routes[$name] = [
            'path' => $route->getPath(),
            'controller' => $class . '::' . $method,
            'declared' => declared($class, $method),
        ];
    }
    ksort($routes);

    return $routes;
}

/**
 * @return array<string, array{path: string, controller: string, declared: string}>
 */
function kernel_routes(string $root): array
{
    require_once $root . '/include/vendor/autoload.php';
    $kernel = new \Kadupul\Kernel('prod', false);
    $kernel->boot();
    $router = $kernel->getContainer()->get('router');
    if (!$router instanceof \Symfony\Component\Routing\RouterInterface) {
        fail('the container has no router');
    }

    return routes_from($router->getRouteCollection());
}

/**
 * @return array<string, array{path: string, controller: string, declared: string}>
 */
function fixture_routes(string $file): array
{
    $decoded = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        fail("$file is not a JSON object");
    }
    $routes = [];
    foreach ($decoded as $name => $route) {
        if (!is_string($name) || !is_array($route) || !is_string($route['path'] ?? null)
            || !is_string($route['controller'] ?? null) || !in_array($route['declared'] ?? null, [...DECLARED, 'none'], true)) {
            fail("$file: route $name is malformed");
        }
        $routes[$name] = ['path' => $route['path'], 'controller' => $route['controller'], 'declared' => $route['declared']];
    }
    ksort($routes);

    return $routes;
}

/**
 * @return array<string, array{status: string, controller: string, reason: string}>
 */
function parse_baseline(string $text, string $origin): array
{
    $lines = explode("\n", rtrim($text, "\n"));
    if (array_shift($lines) !== HEADER) {
        fail("$origin does not start with the " . str_replace("\t", '/', HEADER) . ' header');
    }
    $rows = [];
    foreach ($lines as $index => $line) {
        $fields = explode("\t", $line);
        $number = $index + 2;
        if (count($fields) !== 4 || $fields[0] === '' || !in_array($fields[1], STATUSES, true)
            || !str_contains($fields[2], '::') || trim($fields[3]) === '') {
            fail("$origin line $number is malformed");
        }
        if (isset($rows[$fields[0]])) {
            fail("$origin line $number repeats route {$fields[0]}");
        }
        $rows[$fields[0]] = ['status' => $fields[1], 'controller' => $fields[2], 'reason' => $fields[3]];
    }

    return $rows;
}

/**
 * The classifier's detail for each Symfony route, keyed by route name.
 *
 * @return array<string, list<string>>
 */
function entry_point_details(string $text): array
{
    $details = [];
    foreach (explode("\n", $text) as $line) {
        $fields = explode("\t", $line);
        if (count($fields) >= 3 && str_starts_with($fields[1], 'symfony:')) {
            $details[substr($fields[1], strlen('symfony:'))][] = $fields[2];
        }
    }

    return $details;
}

function is_anonymous(string $detail): bool
{
    return str_contains($detail, 'anonymous-allowed');
}

/**
 * The classifier proved an access check in the action for every entry to
 * the route.
 *
 * @param list<string> $details
 */
function is_gated(array $details): bool
{
    return $details !== [] && array_all($details, static fn(string $detail): bool => !is_anonymous($detail)
        && preg_match('/(?:^|; )(?:ConsoleAccess realm \d|AuthenticatedAccess signed-in account)/', $detail) === 1);
}

/**
 * Whether every access_control rule in the security section only repeats a
 * firewall: its path is the pattern of a firewall that runs its listeners,
 * and it requires full authentication. Such a rule can only deny, and no
 * route is credited for it.
 *
 * @param array<array-key, mixed> $security
 */
function access_control_only_denies(array $security): bool
{
    $patterns = [];
    foreach (is_array($security['firewalls'] ?? null) ? $security['firewalls'] : [] as $firewall) {
        if (is_array($firewall) && is_string($firewall['pattern'] ?? null) && ($firewall['security'] ?? true) === true) {
            $patterns[] = $firewall['pattern'];
        }
    }
    $rules = $security['access_control'] ?? null;
    if (!is_array($rules) || $rules === [] || !array_is_list($rules)) {
        return false;
    }

    return array_all($rules, static fn(mixed $rule): bool => is_array($rule)
        && array_keys($rule) === ['path', 'roles']
        && in_array($rule['path'], $patterns, true)
        && in_array($rule['roles'], ['IS_AUTHENTICATED_FULLY', ['IS_AUTHENTICATED_FULLY']], true));
}

/**
 * How many keys anywhere in a parsed file configure access control. Symfony
 * reads access-control as access_control, and an alias repeats a key.
 */
function access_control_keys(mixed $config): int
{
    $count = 0;
    foreach (is_array($config) ? $config : [] as $key => $value) {
        $count += (int) (str_replace('-', '_', (string) $key) === 'access_control') + access_control_keys($value);
    }

    return $count;
}

/**
 * Whether the entry-point classifier pins these bytes of the security
 * configuration as reviewed. Every pin it holds for the file must match, so
 * changing any rule takes a reviewed change to classify_entry_points.php.
 */
function security_configuration_reviewed(string $root, string $text): bool
{
    $classifier = @file_get_contents($root . '/' . CLASSIFIER);
    // Only an array entry on its own line counts, not a pin quoted in a comment.
    $pins = preg_match_all("~^\\s*'" . preg_quote(SECURITY_CONFIGURATION, '~') . "' => '([0-9a-f]{64})',\\s*$~m", (string) $classifier, $matches);

    return $pins > 0 && array_unique($matches[1]) === [hash('sha256', $text)];
}

/**
 * The security sections of a parsed file: the top-level one and any under a
 * when@ environment key.
 *
 * @return list<mixed>
 */
function security_sections(mixed $config): array
{
    $sections = [];
    foreach (is_array($config) ? $config : [] as $key => $value) {
        if ($key === 'security') {
            $sections[] = $value;
        } elseif (str_starts_with((string) $key, 'when@') && is_array($value) && array_key_exists('security', $value)) {
            $sections[] = $value['security'];
        }
    }

    return $sections;
}

/**
 * Files whose access control this inventory cannot account for. A YAML file
 * passes with no such key, or with exactly one, written once as
 * access_control directly under the top-level security section and passing
 * access_control_only_denies(). Rules that do more pass only in
 * config/packages/security.yaml, under the same conditions, while
 * security_configuration_reviewed() holds. That file must then hold
 * the only security section anywhere under config/, with no when@ variant, no
 * imports in any file there, and no rule key (Symfony's other name for access_control), so no environment or
 * second file can switch the rule's firewall off or replace the rule. PHP and
 * XML files are not parsed: any mention fails, and so does one that names
 * security while a rule is accepted.
 *
 * @return list<string>
 */
function access_control_files(string $root): array
{
    $directory = $root . '/' . CONFIG;
    // A --routes run has not booted the kernel, so the parser is not loaded yet.
    // The ratchet runs the base tip's copy of this file from outside the tree,
    // where only the inspected root has the dependencies.
    foreach ([dirname(__DIR__, 2), $root] as $tree) {
        if (is_file($tree . '/include/vendor/autoload.php')) {
            require_once $tree . '/include/vendor/autoload.php';

            break;
        }
    }
    $found    = [];
    $accepted = [];
    $sections = 0;
    $code     = [];
    $files    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($directory), \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path     = $file->getPathname();
        $packaged = str_starts_with($path, $directory . '/');
        $text     = (string) file_get_contents($path);
        $mentions = preg_match_all('/access[-_]control/', $text);
        if (preg_match('/\.ya?ml$/', $file->getFilename()) === 1) {
            try {
                $config = Yaml::parse($text);
            } catch (ParseException) {
                if ($packaged) {
                    $found[] = $path;
                }
                continue;
            }
            $inFile = security_sections($config);
            // An import can bring a security section from a file this scan does not read.
            $sections += count($inFile) + (int) (is_array($config) && array_key_exists('imports', $config));
            if (!$packaged) {
                continue;
            }
            $keys     = access_control_keys($config);
            $security = is_array($config) && is_array($config['security'] ?? null) ? $config['security'] : [];
            $passes   = $keys === 1 && $mentions === 1 && count($inFile) === 1
                && array_key_exists('access_control', $security) && !array_key_exists('rule', $security)
                && (access_control_only_denies($security)
                    || ($path === $root . '/' . SECURITY_CONFIGURATION && security_configuration_reviewed($root, $text)));
            if ($passes) {
                $accepted[] = $path;
            } elseif ($keys > 0 || $mentions > 0) {
                $found[] = $path;
            }
        } elseif ($packaged && preg_match('/\.(php|xml)$/', $file->getFilename()) === 1) {
            if ($mentions > 0) {
                $found[] = $path;
            } elseif (str_contains($text, 'security')) {
                $code[] = $path;
            }
        }
    }
    if ($accepted !== [] && ($sections !== 1 || $code !== [])) {
        $found = [...$found, ...$accepted, ...$code];
    }
    sort($found);

    return array_values(array_unique($found));
}

/**
 * @param array<string, array{path: string, controller: string, declared: string}> $routes
 * @param array<string, array{status: string, controller: string, reason: string}> $baseline
 * @param array<string, list<string>> $details
 * @return list<string>
 */
function problems(array $routes, array $baseline, array $details): array
{
    $problems = [];
    foreach ($routes as $name => $route) {
        $row = $baseline[$name] ?? null;
        if ($route['declared'] !== 'none') {
            if ($row !== null) {
                $problems[] = "$name declares {$route['declared']}; remove its {$row['status']} baseline row";
            }
            continue;
        }
        if ($row === null) {
            $problems[] = "$name ({$route['path']}, {$route['controller']}) declares no authorization: add #[IsGranted] or call denyAccessUnlessGranted()";
            continue;
        }
        if ($row['controller'] !== $route['controller']) {
            $problems[] = "$name is listed for {$row['controller']} but now runs {$route['controller']}";
        }
        $gates = $details[$name] ?? [];
        if ($gates === []) {
            $problems[] = "$name has no row in " . ENTRY_POINTS;
        } elseif ($row['status'] === 'legacy' && array_any($gates, is_anonymous(...))) {
            $problems[] = "$name is legacy, but the entry-point classifier records it as anonymous";
        }
    }
    foreach (array_diff_key($baseline, $routes) as $name => $row) {
        $problems[] = "$name is in the baseline but is not a route; remove its row";
    }

    return $problems;
}

/**
 * @param array<string, array{status: string, controller: string, reason: string}> $base
 * @param array<string, array{status: string, controller: string, reason: string}> $head
 * @param array<string, list<string>> $details
 * @return list<string>
 */
function growth(array $base, array $head, array $details): array
{
    $problems = [];
    foreach ($head as $name => $row) {
        // A row moved to another controller is a new admission, not the old one.
        $before = ($base[$name]['controller'] ?? null) === $row['controller'] ? $base[$name]['status'] : null;
        if ($before === $row['status'] || ($before === 'public' && $row['status'] === 'legacy')) {
            continue;
        }
        if ($row['status'] === 'public' && array_any($details[$name] ?? [], is_anonymous(...))) {
            continue;
        }
        if ($before === null && $row['status'] === 'legacy' && is_gated($details[$name] ?? [])) {
            continue;
        }
        $problems[] = $before === null
            ? "$name was added to the baseline as {$row['status']} without a classifier-proven gate; new routes declare their authorization"
            : "$name moved from $before to {$row['status']} in the baseline";
    }

    return $problems;
}

function base_text(string $root, string $ref, string $path): string
{
    $command = ['git', '-C', $root, 'show', $ref . ':' . $path];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fail('cannot run git');
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        // A missing base baseline must not read as no limit.
        fail("cannot read $path at $ref: " . trim($err));
    }

    return $out;
}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $options = ['check' => false, 'root' => dirname(__DIR__, 2), 'base' => null, 'routes' => null];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--check') {
            $options['check'] = true;
        } elseif ($arg === '--facts' && isset($argv[$i + 2])) {
            require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';
            require_once $argv[$i + 1];
            [$class, $method] = explode('::', $argv[$i + 2], 2) + [1 => '__invoke'];
            echo declared($class, $method), "\n";

            return 0;
        } elseif (in_array(substr($arg, 2), ['root', 'base', 'routes'], true) && isset($argv[$i + 1])) {
            $options[substr($arg, 2)] = $argv[++$i];
        } else {
            fail("unknown argument $arg");
        }
    }
    $root = $options['root'];

    $routes = $options['routes'] === null ? kernel_routes($root) : fixture_routes($options['routes']);
    if ($routes === []) {
        fail('no routes found');
    }
    if (!$options['check']) {
        foreach ($routes as $name => $route) {
            echo $name, "\t", $route['declared'], "\t", $route['path'], "\t", $route['controller'], "\n";
        }

        return 0;
    }

    $baselinePath = $root . '/' . BASELINE;
    $text = @file_get_contents($baselinePath);
    if ($text === false) {
        fail("cannot read $baselinePath");
    }
    $baseline = parse_baseline($text, $baselinePath);
    $entryPoints = @file_get_contents($root . '/' . ENTRY_POINTS);
    if ($entryPoints === false) {
        fail('cannot read the entry-point baseline');
    }
    $details = entry_point_details($entryPoints);

    $problems = problems($routes, $baseline, $details);
    foreach (access_control_files($root) as $file) {
        $problems[] = "$file configures access_control, which this inventory does not credit yet";
    }
    if ($options['base'] !== null) {
        $base = parse_baseline(base_text($root, $options['base'], BASELINE), BASELINE . '@' . $options['base']);
        $problems = [...$problems, ...growth($base, $baseline, $details)];
    }
    foreach ($problems as $problem) {
        fwrite(STDERR, 'route authorization: ' . $problem . "\n");
    }
    if ($problems !== []) {
        fwrite(STDERR, "See docs/adr/0014-security-architecture-guardrails.md.\n");

        return 1;
    }
    $counts = array_count_values(array_column($baseline, 'status'));
    printf(
        "route authorization: %d routes; %d declared, %d public, %d legacy\n",
        count($routes),
        count($routes) - count($baseline),
        $counts['public'] ?? 0,
        $counts['legacy'] ?? 0
    );

    return 0;
}

exit(main($argv));
