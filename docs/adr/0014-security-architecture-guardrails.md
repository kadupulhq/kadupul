# 0014. Security architecture guardrails

## Status

Proposed.

## Context

Injection and access-control defects keep returning in new code because each
fix repairs one call site. The legacy code builds SQL from strings, prints
HTML without a template engine and checks access inside each page. Migrated
Symfony code mostly avoids these patterns, but only by convention. Reviews
catch some cases and miss others, and nothing stops the next change from
repeating a fixed mistake.

Symfony already provides the safe form of each operation. The missing piece
is a rule that new code uses those forms, checked by the existing static
analysis and security jobs, with the existing violations listed so that the
list can only get shorter.

## Decision

New and migrated code follows these rules. Legacy code reaches the same
policies through thin adapters in `Infrastructure/Legacy`, not by copying them.

- **Typed input.** Untrusted input becomes typed values at the HTTP or CLI
  boundary: a Form, a DTO, or a value object whose constructor validates.
  Application and domain code never read `Request`, superglobals or raw
  arrays.
- **Bound SQL.** Persistence passes values only as bound DBAL parameters,
  with `ArrayParameterType` for `IN` lists. SQL text comes from literals and
  constants. An identifier chosen at run time comes from a literal allowlist,
  such as a `match`, a constant map or a backed enum, and is quoted with
  `quoteIdentifier()` when it needs quoting.
- **Encoded output.** Twig autoescaping encodes output for its context. `|raw`,
  `{% autoescape false %}`, `Twig\Markup` and `is_safe` are forbidden except
  where allowlisted. URLs come from the `UrlGenerator`, redirects target
  routes, and JSON goes through `JsonResponse`.
- **Protected state changes.** Every state change is a POST with a CSRF
  token, through a Form or `#[IsCsrfTokenValid]`.
- **Declared authorization.** Each route declares its authorization with
  `#[IsGranted]` and a Voter, or calls `denyAccessUnlessGranted()`. Access is
  denied by default. A public route is listed with a reason.
- **Processes.** External programs run through Symfony Process with an
  argument array, never a shell string.
- **Outbound HTTP.** Requests go through HttpClient wrapped in
  `NoPrivateNetworkHttpClient`, unless the destination is configured by an
  administrator for a private network and the exception is documented.
- **Files.** File access goes through Filesystem with a contained path. A
  temporary file is created with `tempnam` in the destination directory and
  renamed into place.

### Enforcement

| Rule | Check | Existing violations |
| --- | --- | --- |
| Bound SQL | PHPStan rule `kadupul.dynamicSql` (`tools/phpstan/Rules/LiteralSqlRule.php`) on `src/`, plus `tests/security/check_sql_baseline.py` | `phpstan-sql-baseline.neon` |
| Encoded output | `tests/security/raw_output_inventory.py` | `tests/security/baselines/raw_output.baseline.tsv` |
| Declared authorization | `tests/security/route_authorization_inventory.php` | `tests/security/baselines/route_authorization.baseline.tsv` |

The SQL rule covers the SQL argument of DBAL `Connection` query, statement,
fetch, iterate and prepare methods, `PDO::prepare`, `query` and `exec`
(including the PDO from `getNativeConnection()`), every string argument of
`QueryBuilder` clause and CTE methods, `ExpressionBuilder` and
`CompositeExpression` (including its constructor), and the table name and column keys of
`Connection::insert()`, `update()` and `delete()`, which DBAL does not quote.
It checks instance, `parent::`, `self::` and static calls. Taking a sink as a
first-class callable, writing it as a callable array anywhere, or calling it
through a dynamic method name fails. Insert, update and delete data must be
an array whose keys are literal. It accepts an argument whose native type is a
literal string or an integer, and concatenation, interpolation, string casts,
ternaries, `match` and `??` built from those. It also accepts
`quoteIdentifier()` of a literal, enum case values, and placeholder lists made
with `implode`, `array_fill`, `array_keys`, `array_values`, `str_repeat`,
`rtrim` or `substr`, the SQL of a checked `QueryBuilder`, and platform SQL
generators called with safe arguments. It reads native types, not PHPDoc. A parameter documented as
`'ASC'|'DESC'` is still any string when legacy code calls it. A literal
fragment passed through a parameter therefore fails, and should become a
constant or an inline expression. The rule cannot see SQL that is built
outside `src/`, passed through a non-DBAL wrapper such as the legacy `db_*`
functions, or sent from a receiver PHPStan cannot type, such as a native PDO stored in
a variable from `getNativeConnection()`, or a sink invoked through
reflection. Integers are accepted
because they cannot carry SQL syntax.

The raw output inventory counts each kind of escape bypass per file in
templates (`*.twig` and every file under a `templates/` directory),
first-party PHP and Symfony configuration: `|raw`, `{% autoescape %}` with
anything but a named strategy, `{% apply raw %}`, `Twig\Markup` and its
aliases, `is_safe` options, escaper or default-strategy changes and
`autoescape` settings. It matches text and does not skip comments, because a
Twig comment can be closed early from inside a string. It does not see HTML
built in PHP and returned in a `Response`, or templates created from strings
at run time; those remain review rules. A file must match its baseline exactly, so a
removed use cannot leave room for a new one.

The route inventory boots the kernel and reads every route's controller. It
credits `#[IsGranted]` on the action or its class when its attribute is a
literal other than `PUBLIC_ACCESS` or `IS_AUTHENTICATED_ANONYMOUSLY`, and
`$this->denyAccessUnlessGranted()` with a literal attribute when it is the
first statement of an `AbstractController` action. Expressions are not
credited. Each baseline row names the route's controller, so a listed route
name cannot be reused for another action. It does not credit `access_control`
yet: those rules apply only inside a firewall, and the inventory does not prove
firewall coverage, so an `access_control` entry fails the check until it does.
The one exception is a rule that only repeats a firewall declared in the same
top-level `security` section, with the firewall's `pattern` as its path and
`IS_AUTHENTICATED_FULLY` as its role (ADR 0015, decision 12): it can only deny,
and no route is credited for it. The file may hold no other `access_control`
key, in any environment section or spelling, and it must hold the only
`security` section under `config/`, which may then use no `imports`, so no
environment or second file can switch that firewall off. Rules that do more,
such as the sign-in firewall's, pass only in `config/packages/security.yaml`
while the entry-point classifier pins that file's digest, so changing one takes
a reviewed change to the classifier; a route such a rule opens still needs its
public row. A public route needs a reason, and a new public route must also be
recorded as anonymous by the entry-point classifier, which pins reviewed code
by digest.

The rules for processes, outbound HTTP and files are review rules until a
check exists. The existing sink inventory and architectural hotspot ratchet
already hold their legacy uses at today's level.

### Legacy baselines

Each baseline is explicit. The SQL and raw output baselines may only
shrink. CI compares each baseline with the one at the base revision and
fails if an entry is added, a count rises or a route changes to a weaker
status. Two exceptions are described under Consequences: a new route may
join the route baseline as legacy while the firewall does not cover it, but
only when the entry-point classifier proves an access check for it, and a
template the raw output checker names may print plugin hook output. CI runs each checker from the change
and, once it exists on the base branch, also the base revision's copy against
the change, so a change cannot loosen a checker and grow its baseline at once. PHPStan fails when a baseline entry
no longer matches. The SQL check also fails if `kadupul.dynamicSql` appears
in the general PHPStan baseline, in `phpstan.neon` or in an inline ignore, or
if the rule is no longer registered. It reads the configuration PHPStan
actually resolves, with every include, and fails if the rule is ignored
anywhere but the dedicated baseline, if an ignore without an identifier
matches a message the rule emits, or if any path is excluded from `src/`. A change that fixes a violation removes
its baseline entry in the same commit.

At adoption the baselines hold 295 string-built SQL findings in 123 files,
13 escape bypasses in 4 files, and 363 routes with imperative checks. Four
routes declare their authorization and three are public: the health probe, the console login compatibility POST
and the logout message.

## Consequences

New SQL, templates and routes start in the safe form, and the size of each
legacy backlog is visible in a single file. Reviews can then focus on
whether a fix is correct.

None of the 230 SQL findings surveyed when this decision was drafted is a
confirmed injection. They are fragments
passed through parameters, placeholder lists, wrapper methods, column maps
built by a private method, and PDO calls chosen through callable arrays. Rewriting
them as constants or bound values is migration work and is not part of this
decision.

The 67 findings that arrived with migrations merged before adoption were
not surveyed one by one; the baseline lists them so that they are reviewed
as they are migrated.

Until the native-session firewall covers the migrated routes, a route cannot
use `#[IsGranted]` with a session. Until then a new route may be added to the
route baseline as legacy, with its controller and a reason, if every
entry-point classifier row for it records a `ConsoleAccess` realm or
`AuthenticatedAccess` gate. The classifier already pins that check by code
analysis. Extending the firewall is the next step, after which this
exception is removed and the route baseline only shrinks.

Legacy plugin hooks return HTML, and plugins are trusted in-process code. A
migrated page that keeps such a hook must print that HTML unescaped. The raw
output checker therefore names each such template, the hooks it prints and
how many `|raw` uses that takes, in `PLUGIN_HOOK_OUTPUT`; the baseline may
rise for those entries up to that count and for nothing else. Adding a name
is a reviewed change to the checker, which CI runs from the base revision as
well, so a change cannot add a name and use it at once. The entries are
the System Utilities page, for `utilities_action`, `utilities_array` and
`utilities_list`, and the Technical Support page, for `utilities_tab` and
`custom_version_info`.

Each check fails closed. A missing baseline, an unreadable base revision, an
unknown controller or an empty route list fails the run.

Rollback is a revert. No runtime behaviour, schema or dependency changes.

## Alternatives

Semgrep and CodeQL rules already run in CI. They report findings but do not
hold a per-file baseline, so they are not used as a merge gate on legacy code.
A taint-tracking PHPStan extension would accept more safe code. It would also
be harder to review, and its false negatives would be harder to see. Folding
the findings into the general PHPStan baseline would let a regenerated
baseline absorb new violations unnoticed. Waiting until the migration
finishes would keep adding to the backlog in the meantime.
