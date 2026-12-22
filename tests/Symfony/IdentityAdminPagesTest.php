<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\PageTokenVerifier;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\SelectionPartlyChanged;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
use Kadupul\Kernel;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** What the User and User Group pages share: the request guard and the way they show a reason. */
final class IdentityAdminPagesTest extends TestCase
{
    private const string REVISION = '1111111111111111111111111111111111111111111111111111111111111111';

    private Kernel $kernel;
    /** @var list<string> the gateway writes that a request reached */
    private array $writes = [];
    private ?\Throwable $refusal = null;
    private ?\Throwable $readFailure = null;
    private bool $permitted = true;
    /** How often the session still names the administrator; one read admits the request, the next is the page's own. */
    private int $actorReads = PHP_INT_MAX;
    /** @var array<string, bool> what the page of an account finds instead of an ordinary one */
    private array $account = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleAccess::class, new class (fn(): ?Actor => $this->actorReads-- > 0 ? new Actor(1, 'admin') : null) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return true;
            }
        });
        $realms = $this->createStub(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(): bool => $this->permitted);
        $container->set(RealmAccessChecker::class, $realms);

        $shared = [
            'enabled' => true, 'graph_settings' => true, 'login_opts' => 1, 'revision' => self::REVISION, 'realm_sections' => [],
            'permission_items' => [['id' => 12, 'name' => 'Core', 'detail' => '', 'associated' => false, 'effective' => 'Restricted', 'reason' => 'Device <img src=x onerror=alert(1)>']],
            'has_next_items' => false, 'policy_column' => '', 'policy_value' => 1, 'setting_sections' => [],
        ];
        $selection = function (array $ids): array {
            $this->failRead();

            return array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Name <' . $id . '>', 'revision' => self::REVISION], $ids);
        };
        $record = function (int $id, string $tab) use ($shared): array {
            $this->failRead();

            return ['id' => $id, 'current_tab' => $tab] + $shared;
        };
        $user = $this->createStub(UserAdminGateway::class);
        $user->method('find')->willReturnCallback(fn(int $actor, int $id, string $tab): array => $this->account + $record($id, $tab) + [
            'username' => 'operator', 'full_name' => '', 'email_address' => '', 'realm' => 0, 'locked' => false, 'has_password' => true, 'must_change_password' => false,
            'password_change' => true, 'show_tree' => true, 'show_list' => true, 'show_preview' => true, 'is_primary_admin' => false, 'is_template_account' => false, 'auth_realms' => [0 => 'Local'],
        ]);
        $user->method('select')->willReturnCallback(static fn(int $actor, string $operation, array $ids): array => ['items' => $selection($ids), 'realms' => [0 => 'Local'], 'template_users' => [4 => 'guest']]);
        $group = $this->createStub(UserGroupGateway::class);
        $group->method('find')->willReturnCallback(static fn(int $actor, int $id, string $tab): array => $record($id, $tab) + [
            'name' => 'Operators', 'description' => '', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1',
        ]);
        $group->method('select')->willReturnCallback(static fn(int $actor, string $operation, array $ids): array => $selection($ids));
        foreach ([$user, $group] as $gateway) {
            $gateway->method('submitPluginForm')->willReturnCallback(function (int $actor, int $id, array $query, array $post): void {
                $this->writes[] = [$actor, $id, $query, $post];
                if ($this->refusal !== null) {
                    throw $this->refusal;
                }
            });
            foreach (['saveGeneral' => 7, 'saveRealms' => null, 'saveSettings' => null, 'updatePolicy' => null, 'changePermissions' => null, 'apply' => []] as $write => $result) {
                $gateway->method($write)->willReturnCallback(function () use ($write, $result): array|int|null {
                    $this->writes[] = $write;
                    if ($this->refusal !== null) {
                        throw $this->refusal;
                    }

                    return $result;
                });
            }
        }
        $container->set(UserAdminGateway::class, $user);
        $container->set(UserGroupGateway::class, $group);
        $tokens = $this->createStub(PageTokenVerifier::class);
        $tokens->method('isValid')->willReturnCallback(static fn(string $token, bool $https): bool => $https && $token === 'page-token');
        $container->set(PageTokenVerifier::class, $tokens);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $pdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $container->set(LocalePreference::class, $this->createStub(LocalePreference::class));
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int, string}> page with the form, target, fields, status without a token, write */
    public static function changes(): iterable
    {
        $general = ['revision' => self::REVISION, 'login_opts' => '1', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1'];
        $section = ['revision' => self::REVISION, 'tab' => 'permsg'];
        foreach (['users' => ['username' => 'operator', 'realm' => '0'], 'user-groups' => ['name' => 'Operators', 'description' => '']] as $page => $own) {
            $base = '/administration/' . $page;
            yield $page . ' create' => [$base . '/new', $base . '/new', ['revision' => ''] + $own + $general, 422, 'saveGeneral'];
            yield $page . ' save' => [$base . '/7/edit', $base . '/7/edit', $own + $general, 422, 'saveGeneral'];
            yield $page . ' realms' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'realms', 'realms' => ['8']] + $section, 403, 'saveRealms'];
            yield $page . ' settings' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'settings', 'settings' => ['a' => 'b']] + $section, 403, 'saveSettings'];
            yield $page . ' policy' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'policy', 'policy_column' => 'policy_graphs', 'policy_value' => '2'] + $section, 403, 'updatePolicy'];
            foreach (['add', 'remove'] as $operation) {
                yield $page . ' ' . $operation => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'items', 'perm_kind' => 'graphs', 'operation' => $operation, 'item_ids' => ['12']] + $section, 403, 'changePermissions'];
            }
            foreach (['delete', 'copy', 'enable', 'disable', ...($page === 'users' ? ['batch-copy'] : [])] as $operation) {
                yield $page . ' ' . $operation . ' selection' => [$base . '/actions/' . $operation . '?ids[]=7', $base . '/actions/' . $operation,
                    ['ids' => ['7'], 'revisions' => ['7' => self::REVISION], 'group_prefix' => 'Copied', 'new_username' => 'copied', 'new_realm' => '0'], 422, 'apply'];
            }
        }
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changes')]
    public function testAChangeNeedsAPostWithTheTokenOfItsForm(string $form, string $target, array $fields, int $refused, string $write): void
    {
        $token = $this->token($form, $target);
        foreach (['missing' => [], 'array' => ['_token' => ['bad']], 'forged' => ['_token' => 'forged-token'], 'legacy field' => ['__csrf_magic' => $token]] as $case => $submitted) {
            self::assertSame($refused, $this->request('POST', $target, $submitted + $fields)->getStatusCode(), $case);
        }
        self::assertSame($refused, $this->request('POST', $target . '?_token=' . rawurlencode($token), $fields)->getStatusCode(), 'query string');
        foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
            // A form page still answers a read; nothing else is accepted.
            $status = $this->request($method, $target, ['_token' => $token] + $fields)->getStatusCode();
            $readable = in_array($method, ['GET', 'HEAD'], true) && !str_ends_with($target, '/permissions');
            $readable ? self::assertContains($status, [200, 400], $method) : self::assertSame(405, $status, $method);
        }
        self::assertSame([], $this->writes);

        self::assertSame(303, $this->request('POST', $target, ['_token' => $token] + $fields)->getStatusCode());
        self::assertSame([$write], $this->writes);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> page with the form, target, fields */
    public static function changeRequests(): iterable
    {
        foreach (self::changes() as $name => [$form, $target, $fields]) {
            yield $name => [$form, $target, $fields];
        }
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changeRequests')]
    public function testAChangeNeedsAnAdministratorUntilItIsMade(string $form, string $target, array $fields): void
    {
        $fields['_token'] = $this->token($form, $target);
        $this->permitted = false;
        self::assertSame(403, $this->request('POST', $target, $fields)->getStatusCode(), 'realm revoked');
        $this->permitted = true;
        // The session ends before the request, or after it was admitted.
        foreach ([0 => 'Authentication required.', 1 => 'Access denied.'] as $this->actorReads => $message) {
            $answer = $this->request('POST', $target, $fields);
            self::assertSame([401, $message], [$answer->getStatusCode(), $answer->getContent()]);
        }
        self::assertSame([], $this->writes);
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changes')]
    public function testARefusedChangeGivesItsReasonAndNoDetailOfAFailure(string $form, string $target, array $fields, int $refused, string $write): void
    {
        $user = str_starts_with($target, '/administration/users');
        $name = $user ? 'User' : 'User Group';
        $bulk = $write === 'apply';
        $fields['_token'] = $this->token($form, $target);
        foreach ([
            [422, $user ? new UserAdminRejected('Use at most %max%.', null, ['%max%' => 9]) : new UserGroupRejected('Use at most %max%.', null, ['%max%' => 9]), 'Use at most 9.'],
            [409, $user ? new UserAdminConflict('private detail') : new UserGroupConflict('private detail'), ($bulk ? 'One or more selected ' . $name . 's' : 'The ' . $name) . ' changed since you opened this page. Reload before retrying.'],
            [404, $user ? new UserAdminNotFound('private detail') : new UserGroupNotFound('private detail'), $bulk ? 'One or more selected ' . $name . 's no longer exist.' : $name . ' not found.'],
            [502, new \RuntimeException('private detail'), ($bulk ? 'Action' : 'Save') . ' outcome is uncertain. Reload before retrying.'],
        ] as [$status, $this->refusal, $message]) {
            $answer = $this->request('POST', $target, $fields);
            self::assertSame($status, $answer->getStatusCode());
            self::assertNull($answer->headers->get('Location'));
            self::assertStringContainsString($message, (string) $answer->getContent());
            self::assertStringNotContainsString('private detail', (string) $answer->getContent());
        }
        // One attempt for each: a refused change is not tried again.
        self::assertSame(array_fill(0, 4, $write), $this->writes);
    }

    /** The administrator's own account can neither be disabled nor lose User Management: the page says so and keeps the form. */
    public function testTheAdministratorsOwnAccountIsKept(): void
    {
        $editor = '/administration/users/1/edit';
        $fields = ['_token' => $this->token($editor, $editor), 'revision' => self::REVISION, 'username' => 'renamed <admin>', 'realm' => '0'];
        $this->refusal = new UserAdminRejected('You are not allowed to disable the current login account.', 'enabled');
        $answer = $this->request('POST', $editor, $fields);
        self::assertSame(422, $answer->getStatusCode());
        self::assertStringContainsString('You are not allowed to disable the current login account.', (string) $answer->getContent());
        self::assertStringContainsString('value="renamed &lt;admin&gt;"', (string) $answer->getContent());

        $permissions = '/administration/users/1/permissions';
        $this->refusal = new UserAdminRejected('You cannot remove User Management permission from your own active account.');
        $answer = $this->request('POST', $permissions, ['_token' => $this->token($editor . '?tab=realms', $permissions), 'revision' => self::REVISION, 'tab' => 'realms', 'section' => 'realms', 'realms' => ['8']]);
        self::assertSame([422, $this->refusal->getMessage()], [$answer->getStatusCode(), $answer->getContent()]);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int, string}> method, address, fields, status, message; %s is the name of the record */
    public static function malformedRequests(): iterable
    {
        foreach (['users' => ['User', 16_777_216, 'username'], 'user-groups' => ['User Group', 2_147_483_648, 'name']] as $page => [$name, $tooLarge, $field]) {
            $base = '/administration/' . $page;
            $revision = ['revision' => self::REVISION];
            foreach (['/edit' => 'GET', '/permissions' => 'POST'] as $address => $method) {
                yield $page . ' id out of range' . $address => [$method, $base . '/' . $tooLarge . $address, [], 404, $name . ' not found.'];
            }
            foreach (['saved[]=1', 'filter[]=x', 'filter=%00', 'filter=%FF', 'filter=' . str_repeat('a', 256), 'associated=yes', 'page=0', 'page[]=1', 'page=1000000'] as $query) {
                yield $page . ' ' . substr($query, 0, 20) => ['GET', $base . '/7/edit?' . $query, [], 400, 'Invalid ' . $name . ' filter.'];
            }
            foreach (['tab=other', 'tab[]=general'] as $query) {
                yield $page . ' ' . $query => ['GET', $base . '/7/edit?' . $query, [], 400, 'Invalid ' . $name . ' editor tab.'];
            }
            yield $page . ' array field' => ['POST', $base . '/7/edit', [$field => ['x']] + $revision, 400, 'Invalid ' . $name . ' submission.'];
            foreach (['missing' => [], 'short' => ['revision' => 'abc'], 'array' => ['revision' => [self::REVISION]]] as $case => $fields) {
                yield $page . ' editor revision ' . $case => ['POST', $base . '/7/edit', $fields + [$field => 'operator'], 400, 'Invalid ' . $name . ($case === 'array' ? ' submission.' : ' revision.')];
                yield $page . ' permission revision ' . $case => ['POST', $base . '/7/permissions', $fields + ['section' => 'realms', 'tab' => 'realms'], 400, 'Invalid ' . $name . ' revision.'];
            }
            foreach ([
                'section type' => [['section' => ['realms']], 'Invalid ' . $name . ' permission request.'],
                'tab' => [['section' => 'realms', 'tab' => 'other'], 'Invalid ' . $name . ' permission request.'],
                'tab type' => [['section' => 'realms', 'tab' => ['realms']], 'Invalid ' . $name . ' permission request.'],
                'section' => [['section' => 'other'], 'Unsupported ' . $name . ' permission section.'],
                'realms type' => [['section' => 'realms', 'realms' => '8'], 'Invalid realm selection.'],
                'realm' => [['section' => 'realms', 'realms' => ['8', '8 OR 1']], 'Invalid realm selection.'],
                'realm type' => [['section' => 'realms', 'realms' => [['8']]], 'Invalid realm selection.'],
                'realm out of range' => [['section' => 'realms', 'realms' => ['12345678']], 'Invalid realm selection.'],
                'settings type' => [['section' => 'settings', 'settings' => 'x'], 'Invalid ' . $name . ' settings submission.'],
                'setting without a name' => [['section' => 'settings', 'settings' => ['x']], 'Invalid ' . $name . ' settings submission.'],
                'setting name' => [['section' => 'settings', 'settings' => ['a-b' => 'x']], 'Invalid ' . $name . ' settings submission.'],
                'setting value' => [['section' => 'settings', 'settings' => ['a' => ['x']]], 'Invalid ' . $name . ' settings submission.'],
                'policy column' => [['section' => 'policy', 'policy_column' => ['policy_graphs'], 'policy_value' => '1'], 'Select a valid default policy.'],
                'policy value' => [['section' => 'policy', 'policy_column' => 'policy_graphs', 'policy_value' => '3'], 'Select a valid default policy.'],
                'policy value type' => [['section' => 'policy', 'policy_column' => 'policy_graphs', 'policy_value' => ['1']], 'Select a valid default policy.'],
                'permission kind' => [['section' => 'items', 'perm_kind' => ['graphs'], 'operation' => 'add', 'item_ids' => ['1']], 'Invalid permission change request.'],
                'permission operation' => [['section' => 'items', 'perm_kind' => 'graphs', 'operation' => ['add'], 'item_ids' => ['1']], 'Invalid permission change request.'],
                'permission items' => [['section' => 'items', 'perm_kind' => 'graphs', 'operation' => 'add', 'item_ids' => '1'], 'Invalid permission change request.'],
                'permission item' => [['section' => 'items', 'perm_kind' => 'graphs', 'operation' => 'add', 'item_ids' => ['1', '01']], 'Invalid permission item selection.'],
            ] as $case => [$fields, $message]) {
                yield $page . ' ' . $case => ['POST', $base . '/7/permissions', $fields + ['tab' => 'realms'] + $revision, 400, $message];
            }
            $selected = ['ids' => ['7'], 'revisions' => ['7' => self::REVISION]];
            yield $page . ' no selection' => ['GET', $base . '/actions/delete', [], 400, 'Select at least one ' . $name . '.'];
            yield $page . ' malformed selection' => ['POST', $base . '/actions/delete', ['ids' => ['7', '7 OR 1']] + $selected, 400, 'Select at least one ' . $name . '.'];
            yield $page . ' selection out of range' => ['POST', $base . '/actions/delete', ['ids' => [(string) $tooLarge]] + $selected, 400, 'Select at least one ' . $name . '.'];
            yield $page . ' large selection' => ['POST', $base . '/actions/delete', ['ids' => array_map('strval', range(1, 101))], 400, 'Select up to 100 rows at a time.'];
            foreach (['missing' => null, 'other record' => ['8' => self::REVISION], 'malformed' => ['7' => 'x']] as $case => $revisions) {
                yield $page . ' selection revisions ' . $case => ['POST', $base . '/actions/delete', ['revisions' => $revisions] + $selected, 400, 'Invalid ' . $name . ' revision map.'];
            }
            yield $page . ' action field' => ['POST', $base . '/actions/copy', [$page === 'users' ? 'new_username' : 'group_prefix' => ['x']] + $selected, 400, 'Invalid ' . $name . ' action request.'];
        }
        yield 'copy of two users' => ['POST', '/administration/users/actions/copy', ['ids' => ['7', '8']], 400, 'Select a single User to copy.'];
    }

    /**
     * Even with the token of its form, a malformed request reaches no write.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('malformedRequests')]
    public function testAMalformedRequestIsRefusedBeforeAnyWrite(string $method, string $uri, array $fields, int $status, string $message): void
    {
        if ($method === 'POST') {
            [, , $page, $record] = explode('/', $uri);
            $base = '/administration/' . $page;
            $form = $record === 'actions' ? $uri . '?ids[]=7' : $base . '/7/edit' . (str_ends_with($uri, '/permissions') ? '?tab=realms' : '');
            $fields['_token'] = $this->token($form, $record === 'actions' ? $uri : (string) preg_replace('~/[0-9]+/~', '/7/', $uri));
        }
        $answer = $this->request($method, $uri, $fields);
        self::assertSame([$status, $message], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        self::assertSame([], $this->writes);
    }

    /** A record that cannot be read is neither shown nor changed. */
    public function testAFailedReadEndsTheRequest(): void
    {
        foreach (['users' => 'User', 'user-groups' => 'User Group'] as $page => $name) {
            $editor = '/administration/' . $page . '/7/edit';
            $action = '/administration/' . $page . '/actions/delete';
            $fields = [
                $editor => ['_token' => $this->token($editor, $editor), 'revision' => self::REVISION, 'username' => 'operator', 'name' => 'Operators'],
                $action . '?ids[]=7' => ['_token' => $this->token($action . '?ids[]=7', $action), 'ids' => ['7'], 'revisions' => ['7' => self::REVISION]],
            ];
            $rejected = $page === 'users' ? new UserAdminRejected('Invalid selection of %max%.', null, ['%max%' => 9]) : new UserGroupRejected('Invalid selection of %max%.', null, ['%max%' => 9]);
            foreach (['GET', 'POST'] as $method) {
                foreach ([
                    [new \RuntimeException('private detail'), 503, '30', ['Unable to load the ' . $name . '. Reload before retrying.', 'Unable to load ' . $name . 's. Reload before retrying.']],
                    [$page === 'users' ? new UserAdminNotFound('private detail') : new UserGroupNotFound('private detail'), 404, null, [$name . ' not found.', 'One or more selected ' . $name . 's no longer exist.']],
                ] as [$this->readFailure, $status, $retry, $messages]) {
                    foreach (array_keys($fields) as $index => $uri) {
                        $answer = $this->request($method, $uri, $method === 'POST' ? $fields[$uri] : []);
                        self::assertSame([$status, $retry, $messages[$index]], [$answer->getStatusCode(), $answer->headers->get('Retry-After'), $answer->getContent()]);
                    }
                }
                $this->readFailure = $rejected;
                $answer = $this->request($method, $action . '?ids[]=7', $method === 'POST' ? $fields[$action . '?ids[]=7'] : []);
                self::assertSame([400, 'Invalid selection of 9.'], [$answer->getStatusCode(), $answer->getContent()]);
            }
            $this->readFailure = null;
        }
        self::assertSame([], $this->writes);
    }

    private function failRead(): void
    {
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
    }

    /** The operator learns which records a stopped action had changed, and cannot send the old selection again. */
    public function testAStoppedBulkActionNamesWhatItDid(): void
    {
        foreach (['/administration/users' => new UserAdminRejected('Invalid User selection.'), '/administration/user-groups' => new UserGroupRejected('Invalid User Group selection.')] as $base => $rejection) {
            $target = $base . '/actions/disable';
            $post = ['_token' => $this->token($target . '?ids[]=7&ids[]=8&ids[]=9', $target), 'ids' => ['7', '8', '9'], 'revisions' => array_fill_keys([7, 8, 9], self::REVISION)];
            $skipped = [['id' => 7, 'name' => 'Name <7>', 'message' => 'Kept <b>.']];
            foreach ([[new \RuntimeException('private detail'), 502, 'The action stopped before it was complete.'], [$rejection, 422, $rejection->getMessage()]] as [$reason, $status, $message]) {
                $this->refusal = new SelectionPartlyChanged([8], $skipped, $reason);
                $answer = $this->request('POST', $target, $post);
                $html = (string) $answer->getContent();
                self::assertSame($status, $answer->getStatusCode());
                self::assertStringContainsString($message, $html);
                self::assertStringNotContainsString('private detail', $html);
                self::assertStringNotContainsString('name="revisions[', $html);
                $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(substr($html, (int) strpos($html, '<p><output>Done: 1</output></p>')))));
                self::assertStringStartsWith('Done: 1 Name &lt;8&gt; (#8) Not done: 2 Name &lt;7&gt; (#7): Kept &lt;b&gt;. Name &lt;9&gt; (#9) Back to', $text);
            }

            // Without a report of what it did, the outcome stays open and the page as it was.
            $this->refusal = new \RuntimeException('private detail');
            $answer = $this->request('POST', $target, $post);
            self::assertSame(502, $answer->getStatusCode());
            self::assertStringContainsString('Action outcome is uncertain.', (string) $answer->getContent());
            self::assertStringNotContainsString('Done:', (string) $answer->getContent());
        }
    }

    /** @return iterable<string, array{string, string}> page, one of its built-in forms */
    public static function legacyPages(): iterable
    {
        yield 'users' => ['/administration/users', 'save_component_user'];
        yield 'user groups' => ['/administration/user-groups', 'save_component_group'];
    }

    /** An old link leads to its new page, or is refused with the reason; it changes nothing. */
    #[TestWith(['/administration/users'], 'users')]
    #[TestWith(['/administration/user-groups'], 'user groups')]
    public function testAMalformedOldLinkIsRefused(string $page): void
    {
        [$edit, $name] = $page === '/administration/users' ? ['user_edit', 'User'] : ['edit', 'User Group'];
        $link = 'Invalid ' . $name . ' link.';
        foreach ([
            'action[]=list' => $link, 'action=list&sort_column=password' => $link, 'action=' . $edit . '&id=7x' => $link, 'action=' . $edit . '&id[]=7' => $link,
            'action=' . $edit . '&id=7&tab=other' => 'Invalid ' . $name . ' editor tab.', 'action=' . $edit . '&id=7&tab[]=realms' => 'Invalid ' . $name . ' editor tab.',
        ] as $query => $message) {
            $answer = $this->request('GET', $page . '/legacy?' . $query);
            self::assertSame([400, $message], [$answer->getStatusCode(), $answer->getContent()], $query);
        }

        // The session ends after the request was admitted: neither a link nor a plugin's form goes on.
        $form = ['action' => 'save', 'id' => '7', '__csrf_magic' => 'page-token'];
        foreach (['GET' => [], 'POST' => $form] as $method => $fields) {
            $this->actorReads = 1;
            $answer = $this->request($method, $page . '/legacy', $fields);
            self::assertSame([401, 'Access denied.'], [$answer->getStatusCode(), $answer->getContent()], $method);
        }
        self::assertSame([], $this->writes);
    }

    /** Only a plugin's own form goes on to the save hook, with the page token of the session. */
    #[DataProvider('legacyPages')]
    public function testAPluginsOwnFormIsForwardedWithThePageToken(string $page, string $builtIn): void
    {
        $target = $page . '/legacy?tab=probe';
        $form = ['action' => 'save', 'id' => '7', 'probe' => ['a' => 'on']];
        $token = ['__csrf_magic' => 'page-token'];
        foreach ([$builtIn, 'save_component_realm_perms', 'save_component_graph_settings', 'update_policy'] as $own) {
            self::assertSame(409, $this->request('POST', $target, [$own => '1'] + $form + $token)->getStatusCode(), $own);
        }
        self::assertSame(409, $this->request('POST', $target, ['action' => 'actions'] + $form + $token)->getStatusCode());
        foreach (['missing' => [], 'array' => ['__csrf_magic' => ['page-token']], 'forged' => ['__csrf_magic' => 'forged'], 'other field' => ['_token' => 'page-token']] as $case => $submitted) {
            self::assertSame(403, $this->request('POST', $target, $submitted + $form)->getStatusCode(), $case);
        }
        self::assertSame(403, $this->request('POST', $target . '&__csrf_magic=page-token', $form)->getStatusCode(), 'query string');
        foreach (['id' => '7 OR 1', 'probe' => "\xff", 'action' => 'save', 'large' => str_repeat('a', 100_000)] as $field => $value) {
            self::assertSame($field === 'action' ? 303 : 400, $this->request('POST', $target, [$field => $value] + $form + $token)->getStatusCode(), $field);
        }
        self::assertSame([[1, 7, ['tab' => 'probe'], $form]], $this->writes);

        self::assertSame($page . '/7/edit', $this->request('POST', $target, $form + ['_csrf_token' => 'page-token'])->headers->get('Location'));
        self::assertSame($page . '/new', $this->request('POST', $target, ['id' => ''] + $form + $token)->headers->get('Location'));
        self::assertSame($form, $this->writes[1][3]);
        foreach ([422 => new UserAdminRejected('Invalid User submission.'), 502 => new \RuntimeException('failed')] as $status => $this->refusal) {
            self::assertSame($status, $this->request('POST', $target, $form + $token)->getStatusCode());
        }
    }

    /** A browser does not submit a disabled box, so the page would clear a lock of the primary administrator that it shows in one. */
    public function testTheLockOfThePrimaryAdministratorCanBeClearedButNotSet(): void
    {
        foreach ([[false, false], [false, true], [true, true], [true, false]] as [$primary, $locked]) {
            $this->account = ['is_primary_admin' => $primary, 'locked' => $locked];
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML((string) $this->request('GET', '/administration/users/7/edit')->getContent(), LIBXML_NOERROR | LIBXML_NONET));
            $box = new \DOMXPath($document)->query('//input[@name="locked"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $box);
            self::assertSame([$locked, $primary && !$locked], [$box->hasAttribute('checked'), $box->hasAttribute('disabled')]);
        }
    }

    /** Device, template and group names reach the page inside the reason. */
    public function testTheReasonOfAPermissionIsShownAsText(): void
    {
        foreach (['users', 'user-groups'] as $page) {
            $html = (string) $this->request('GET', '/administration/' . $page . '/7/edit?tab=permsg')->getContent();
            self::assertStringContainsString('Device &lt;img src=x onerror=alert(1)&gt;', $html);
            self::assertStringNotContainsString('<img src=x', $html);
        }
    }

    /** The search of a permission grid comes back as it was typed, for the record and tab it belongs to. */
    public function testTheSearchOfAPermissionGridIsShownAsText(): void
    {
        $search = "\"'><img src=x onerror=alert(1)> A &amp; B `";
        foreach (['users', 'user-groups'] as $page) {
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML((string) $this->request('GET', '/administration/' . $page . '/7/edit?tab=permsg&filter=' . rawurlencode($search))->getContent(), LIBXML_NOERROR | LIBXML_NONET));
            $xpath = new \DOMXPath($document);
            self::assertSame(0, $xpath->query('//img[@onerror]')->length);
            $input = $xpath->query('//form[@method="get"]//input[@name="filter"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $input);
            self::assertSame($search, $input->getAttribute('value'));
            self::assertSame('permsg', $xpath->query('//form[@method="get"]//input[@name="tab"]')->item(0)?->getAttribute('value'));
            self::assertSame(1, $xpath->query('//label[@for="' . $input->getAttribute('id') . '"]')->length);
        }
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, string $uri, array $parameters = []): Response
    {
        $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test', 'HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];

        return $this->kernel->handle(Request::create('https://example.test' . $uri, $method, $parameters, [], [], $server));
    }

    private function token(string $page, string $action): string
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML((string) $this->request('GET', $page)->getContent(), LIBXML_NOERROR | LIBXML_NONET));
        $input = new \DOMXPath($document)->query('//form[@action="' . $action . '"]//input[@name="_token"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $input, $page);

        return $input->getAttribute('value');
    }

    public function testTheListsSortOnlyByAColumnTheyShow(): void
    {
        foreach ([ListScreen::Users, ListScreen::UserGroups] as $screen) {
            self::assertSame('name', ListFilters::fromQuery($screen, ['sort_column' => 'name'])->sortColumn);
            foreach (['password', 'name DESC', 'name, id', ''] as $column) {
                try {
                    ListFilters::fromQuery($screen, ['sort_column' => $column]);
                    self::fail('The list accepted the sort column: ' . $column);
                } catch (\InvalidArgumentException $exception) {
                    self::assertSame('Invalid list filters.', $exception->getMessage());
                }
            }
        }
    }
}
