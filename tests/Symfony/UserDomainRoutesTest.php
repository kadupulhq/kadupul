<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserDomainStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalUserDomainStore;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\Fixtures\UserDomainRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class UserDomainRoutesTest extends TestCase
{
    use UserDomainRecords;

    private Kernel $kernel;
    private Connection $db;
    private ?Actor $actor;
    private bool $directRealm1 = true;
    private bool $groupOnlyRealm1 = false;
    private ?string $preferredLocale = null;
    /** How often the session still names the administrator; one read admits the request, the next is the page's own. */
    private int $actorReads = PHP_INT_MAX;
    /** @var (\Closure(string): void)|null what happens just before the store reads ("find", "select") or writes ("save", "apply") */
    private ?\Closure $interference = null;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'admin');

        $this->db = $this->userDomainDatabase();

        $console = new class (fn(): ?Actor => $this->actorReads-- > 0 ? $this->actor : null) implements AuthenticatedSession, ConsoleAccess {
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
        };
        $container->set(ConsoleAccess::class, $console);

        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(function (int $actorId, int $realm, bool $includeGroups = true): bool {
            if ($actorId !== 42) {
                return false;
            }
            if ($realm === 8) {
                return true;
            }
            if ($realm === 1) {
                return $this->directRealm1 || ($includeGroups && $this->groupOnlyRealm1);
            }

            return false;
        });
        $container->set(RealmAccessChecker::class, $realms);

        $audit = $this->createStub(AuditTrail::class);
        $store = new DbalUserDomainStore($this->db, $audit);
        $interrupted = $this->createStub(UserDomainStore::class);
        foreach (['find', 'select', 'save', 'apply'] as $method) {
            $interrupted->method($method)->willReturnCallback(function (mixed ...$arguments) use ($store, $method): mixed {
                if ($this->interference !== null) {
                    ($this->interference)($method);
                }

                return $store->{$method}(...$arguments);
            });
        }
        $container->set(UserDomainStore::class, $interrupted);

        $localePdo = new \PDO('sqlite::memory:');
        $localePdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $localePdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $localePdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
        $localePdo->exec("INSERT INTO settings VALUES ('i18n_language_support', '1'), ('i18n_default_language', 'en-US')");
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($localePdo);
        $container->set(DatabaseConnection::class, $database);

        $localePref = $this->createStub(LocalePreference::class);
        $localePref->method('preferredLocale')->willReturnCallback(fn(): ?string => $this->preferredLocale);
        $container->set(LocalePreference::class, $localePref);

        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        $this->kernel->shutdown();
    }

    public function testAuthenticationAndDirectOnlyRealmOneAreEnforced(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->request('GET', '/administration/domains/new')->getStatusCode());

        $this->actor = new Actor(42, 'admin');
        $this->directRealm1 = false;
        $this->groupOnlyRealm1 = true;
        self::assertSame(403, $this->request('GET', '/administration/domains/new')->getStatusCode());
        self::assertSame(403, $this->request('GET', '/administration/domains/3/edit')->getStatusCode());
        self::assertSame(403, $this->request('GET', '/administration/domains/actions/delete?ids[]=3')->getStatusCode());
    }

    public function testCreateAndEditPreserveStoredSearchPasswordUntilExplicitlyCleared(): void
    {
        // Existing domain 3 never leaks its stored specific_password in HTML.
        $editPage = $this->request('GET', '/administration/domains/3/edit');
        self::assertSame(200, $editPage->getStatusCode());
        $html = (string) $editPage->getContent();
        self::assertStringNotContainsString(self::STORED_VALUE, $html);
        self::assertStringContainsString('Corp &lt;LDAP&gt;', $html);
        self::assertStringContainsString('A search password is stored.', $html);

        $fields = $this->extractFormFields($html);
        // Leave specific_password blank and specific_password_clear unchecked: stored secret is preserved.
        $fields['user_domain_edit']['domain_name'] = 'Corp Directory';
        $fields['user_domain_edit']['user_id'] = '7';
        $fields['user_domain_edit']['specific_password'] = '';
        unset($fields['user_domain_edit']['specific_password_clear']);

        $save = $this->request('POST', '/administration/domains/3/edit', $fields);
        self::assertSame(303, $save->getStatusCode());
        self::assertSame('/administration/domains/3/edit?saved=1', $save->headers->get('Location'));
        self::assertSame(self::STORED_VALUE, $this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = 3'));
        // Selecting a template user disables that template account for direct sign-in.
        self::assertSame('', $this->db->fetchOne('SELECT enabled FROM user_auth WHERE id = 7'));

        // Stale revision is rejected with 409 Conflict.
        $conflict = $this->request('POST', '/administration/domains/3/edit', $fields);
        self::assertSame(409, $conflict->getStatusCode());

        // Reload and explicitly clear the stored search password.
        $reloaded = $this->request('GET', '/administration/domains/3/edit?saved=1');
        self::assertSame(200, $reloaded->getStatusCode());
        self::assertStringContainsString('<div class="messageBox"><output>User Domain saved.</output></div>', (string) $reloaded->getContent());
        $clearFields = $this->extractFormFields((string) $reloaded->getContent());
        $clearFields['user_domain_edit']['specific_password'] = '';
        $clearFields['user_domain_edit']['specific_password_clear'] = '1';

        $cleared = $this->request('POST', '/administration/domains/3/edit', $clearFields);
        self::assertSame(303, $cleared->getStatusCode());
        self::assertSame('', $this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = 3'));

        // Create a brand new domain.
        $createPage = $this->request('GET', '/administration/domains/new');
        self::assertSame(200, $createPage->getStatusCode());
        $newFields = $this->extractFormFields((string) $createPage->getContent());
        $newFields['user_domain_edit']['domain_name'] = 'Branch AD';
        $newFields['user_domain_edit']['type'] = '2';
        $newFields['user_domain_edit']['server'] = 'ad.branch.example.test';
        $newFields['user_domain_edit']['specific_password'] = 'branch-bind-secret';

        $created = $this->request('POST', '/administration/domains/new', $newFields);
        self::assertSame(303, $created->getStatusCode());
        $newId = (int) $this->db->fetchOne("SELECT domain_id FROM user_domains WHERE domain_name = 'Branch AD'");
        self::assertGreaterThan(3, $newId);
        self::assertSame('branch-bind-secret', $this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = ?', [$newId]));
    }

    /** @return iterable<string, array{int, string, bool, string}> domain (0 for a new one), typed password, clear, stored password */
    public static function searchPasswords(): iterable
    {
        yield 'a blank password keeps the stored one' => [3, '', false, 'stored-bind-example'];
        yield 'a typed password replaces the stored one' => [3, 'replacement', false, 'replacement'];
        yield 'clearing removes the stored one' => [3, '', true, ''];
        yield 'clearing wins over a typed password' => [3, 'typed', true, ''];
        yield 'a new domain without a password stores an empty one' => [0, '', false, ''];
    }

    #[DataProvider('searchPasswords')]
    public function testTheStoredSearchPasswordFollowsTheForm(int $domain, string $typed, bool $clear, string $stored): void
    {
        $path = $domain === 0 ? '/administration/domains/new' : "/administration/domains/$domain/edit";
        $fields = $this->extractFormFields((string) $this->request('GET', $path)->getContent());
        $fields['user_domain_edit']['domain_name'] = 'Directory';
        $fields['user_domain_edit']['server'] = 'ldap.example.test';
        $fields['user_domain_edit']['specific_password'] = $typed;
        if ($clear) {
            $fields['user_domain_edit']['specific_password_clear'] = '1';
        }

        self::assertSame(303, $this->request('POST', $path, $fields)->getStatusCode());
        self::assertSame($stored, $this->db->fetchOne("SELECT specific_password FROM user_domains_ldap INNER JOIN user_domains USING (domain_id) WHERE domain_name = 'Directory'"));
    }

    public function testValidationAndMissingDomainErrors(): void
    {
        self::assertSame(404, $this->request('GET', '/administration/domains/999/edit')->getStatusCode());

        $createPage = $this->request('GET', '/administration/domains/new');
        $fields = $this->extractFormFields((string) $createPage->getContent());
        // Domain name > 20 chars violates user_domains.domain_name varchar(20).
        $fields['user_domain_edit']['domain_name'] = 'TwentyOneCharsDomain!';
        $fields['user_domain_edit']['server'] = 'ldap.example.test';
        $invalid = $this->request('POST', '/administration/domains/new', $fields);
        self::assertSame(422, $invalid->getStatusCode());

        // TLS encryption with protocol version 2 is rejected.
        $fields['user_domain_edit']['domain_name'] = 'ValidName';
        $fields['user_domain_edit']['proto_version'] = '2';
        $fields['user_domain_edit']['encryption'] = '2';
        $tlsInvalid = $this->request('POST', '/administration/domains/new', $fields);
        self::assertSame(422, $tlsInvalid->getStatusCode());
    }

    public function testBulkActionsEnableDisableMakeDefaultDuplicateAndDelete(): void
    {
        // Make Default rejects multiple domains.
        self::assertSame(400, $this->request('GET', '/administration/domains/actions/make-default?ids[]=3&ids[]=4')->getStatusCode());

        // Make domain 4 default.
        $defaultConfirm = $this->request('GET', '/administration/domains/actions/make-default?ids[]=4');
        self::assertSame(200, $defaultConfirm->getStatusCode());
        $defaultFields = $this->extractFormFields((string) $defaultConfirm->getContent());
        $defaultPost = $this->request('POST', '/administration/domains/actions/make-default', $defaultFields);
        self::assertSame(303, $defaultPost->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT defdomain FROM user_domains WHERE domain_id = 3'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT defdomain FROM user_domains WHERE domain_id = 4'));

        // Disable domain 3, then re-enable it.
        $disableConfirm = $this->request('GET', '/administration/domains/actions/disable?ids[]=3');
        self::assertSame(200, $disableConfirm->getStatusCode());
        self::assertSame(303, $this->request('POST', '/administration/domains/actions/disable', $this->extractFormFields((string) $disableConfirm->getContent()))->getStatusCode());
        self::assertSame('', $this->db->fetchOne('SELECT enabled FROM user_domains WHERE domain_id = 3'));

        $enableConfirm = $this->request('GET', '/administration/domains/actions/enable?ids[]=3');
        self::assertSame(200, $enableConfirm->getStatusCode());
        self::assertSame(303, $this->request('POST', '/administration/domains/actions/enable', $this->extractFormFields((string) $enableConfirm->getContent()))->getStatusCode());
        self::assertSame('on', $this->db->fetchOne('SELECT enabled FROM user_domains WHERE domain_id = 3'));

        // Duplicate domain 4 with short title format <= 20 chars.
        $dupConfirm = $this->request('GET', '/administration/domains/actions/duplicate?ids[]=4');
        self::assertSame(200, $dupConfirm->getStatusCode());
        $dupFields = $this->extractFormFields((string) $dupConfirm->getContent());
        $dupFields['user_domain_action']['title_format'] = '<domain_title> Copy';
        self::assertSame(303, $this->request('POST', '/administration/domains/actions/duplicate', $dupFields)->getStatusCode());
        $copyId = (int) $this->db->fetchOne("SELECT domain_id FROM user_domains WHERE domain_name = 'Lab Copy'");
        self::assertGreaterThan(4, $copyId);

        // Delete the duplicated domain.
        $delConfirm = $this->request('GET', '/administration/domains/actions/delete?ids[]=' . $copyId);
        self::assertSame(200, $delConfirm->getStatusCode());
        self::assertSame(303, $this->request('POST', '/administration/domains/actions/delete', $this->extractFormFields((string) $delConfirm->getContent()))->getStatusCode());
        self::assertFalse($this->db->fetchOne('SELECT domain_id FROM user_domains WHERE domain_id = ?', [$copyId]));
        self::assertFalse($this->db->fetchOne('SELECT domain_id FROM user_domains_ldap WHERE domain_id = ?', [$copyId]));
    }

    /** @return iterable<string, array{string, string}> page with the form, its form name */
    public static function changes(): iterable
    {
        yield 'create' => ['/administration/domains/new', 'user_domain_edit'];
        yield 'save' => ['/administration/domains/3/edit', 'user_domain_edit'];
        foreach (['delete', 'disable', 'enable', 'make-default', 'duplicate'] as $operation) {
            yield $operation => ['/administration/domains/actions/' . $operation . '?ids[]=3', 'user_domain_action'];
        }
    }

    #[DataProvider('changes')]
    public function testAChangeNeedsAnAdministratorAndTheTokenOfItsForm(string $page, string $form): void
    {
        if (preg_match('~/(enable|make-default)\?~', $page) === 1) {
            $this->db->executeStatement("UPDATE user_domains SET enabled = '', defdomain = 0 WHERE domain_id = 3");
        }
        $fields = $this->filledForm($page, $form);
        $before = $this->userDomainRecords($this->db);
        foreach (['missing' => null, 'array' => [$fields[$form]['_token']], 'forged' => 'forged-token'] as $case => $token) {
            $answer = $this->request('POST', $page, [$form => array_replace($fields[$form], ['_token' => $token])]);
            self::assertSame(422, $answer->getStatusCode(), $case);
        }
        $foreign = $this->request('POST', $page, $fields, [], ['HTTP_ORIGIN' => 'https://other.example.test', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertSame(422, $foreign->getStatusCode(), 'form of another site');
        $extra = $this->request('POST', $page, [$form => $fields[$form] + ['defdomain' => '1']]);
        self::assertSame(422, $extra->getStatusCode(), 'unexpected field');
        self::assertStringContainsString('Unexpected fields were submitted.', (string) $extra->getContent());

        $this->directRealm1 = false;
        self::assertSame(403, $this->request('POST', $page, $fields)->getStatusCode(), 'realm revoked');
        $this->directRealm1 = true;
        // The session ends before the request, or after it was admitted.
        foreach ([0 => 'Authentication required.', 1 => 'Access denied.'] as $this->actorReads => $message) {
            $answer = $this->request('POST', $page, $fields);
            self::assertSame([401, $message], [$answer->getStatusCode(), $answer->getContent()]);
        }
        self::assertSame($before, $this->userDomainRecords($this->db));

        $this->actorReads = PHP_INT_MAX;
        self::assertSame(303, $this->request('POST', $page, $fields)->getStatusCode());
        self::assertNotSame($before, $this->userDomainRecords($this->db));
    }

    /** @return iterable<string, array{string, string, string, int, string}> page with the form, its form name, change made meanwhile, status, message */
    public static function overtakenChanges(): iterable
    {
        foreach (self::changes() as $change => [$page, $form]) {
            [$selected, $missing, $save] = $form === 'user_domain_action'
                ? ['One or more selected User Domains', 'One or more selected User Domains no longer exist.', 'Action']
                : ['The User Domain', 'User Domain not found.', 'Save'];
            if ($change !== 'create') {
                yield $change . ' of a changed domain' => [$page, $form, "UPDATE user_domains_ldap SET server = 'other.example.test' WHERE domain_id = 3", 409, $selected . ' changed since you opened this page. Reload before retrying.'];
                yield $change . ' of a deleted domain' => [$page, $form, 'DELETE FROM user_domains WHERE domain_id = 3', 404, $missing];
            }
            yield $change . ' after a revocation' => [$page, $form, 'DELETE FROM user_auth_realm WHERE realm_id = 1', 403, 'Access denied.'];
            yield $change . ' in a database that fails' => [$page, $form, 'DROP TABLE user_auth_realm', 502, $save . ' outcome is uncertain. Reload before retrying.'];
        }
    }

    /** What another administrator did between the reading of the page and the write decides the answer. */
    #[DataProvider('overtakenChanges')]
    public function testAWriteThatNoLongerAppliesIsRefused(string $page, string $form, string $statement, int $status, string $message): void
    {
        $fields = $this->filledForm($page, $form);
        $meanwhile = [];
        $this->interference = function (string $method) use ($statement, &$meanwhile): void {
            if (in_array($method, ['save', 'apply'], true)) {
                $this->db->executeStatement($statement);
                $meanwhile = $this->userDomainRecords($this->db);
            }
        };
        $answer = $this->request('POST', $page, $fields);
        self::assertSame($status, $answer->getStatusCode());
        self::assertStringContainsString($message, (string) $answer->getContent());
        self::assertStringNotContainsString('user_auth_realm', (string) $answer->getContent());
        self::assertNotSame([], $meanwhile, 'the request reached the write');
        self::assertSame($meanwhile, $this->userDomainRecords($this->db));
    }

    public function testRecordsThatCannotBeReadAreNeitherShownNorChanged(): void
    {
        $fields = [];
        foreach (self::changes() as [$page, $form]) {
            $fields[$page] = $this->filledForm($page, $form);
        }
        $before = $this->userDomainRecords($this->db);
        $this->interference = static fn(string $method) => throw new \RuntimeException('private detail');
        foreach ($fields as $page => $submitted) {
            foreach (['GET', 'POST'] as $method) {
                $answer = $this->request($method, $page, $method === 'POST' ? $submitted : []);
                self::assertSame([503, '30'], [$answer->getStatusCode(), $answer->headers->get('Retry-After')]);
                self::assertSame(str_contains($page, 'actions') ? 'Unable to load User Domains. Reload before retrying.' : 'Unable to load the User Domain. Reload before retrying.', $answer->getContent());
            }
        }
        $this->interference = static fn(string $method) => throw new UserDomainRejected('Select up to %count% rows at a time.', null, ['%count%' => 9]);
        $answer = $this->request('GET', '/administration/domains/actions/delete?ids[]=3');
        self::assertSame([400, 'Select up to 9 rows at a time.'], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame($before, $this->userDomainRecords($this->db));
    }

    /** @return iterable<string, array{string, int, string}> address, status, message */
    public static function malformedLinks(): iterable
    {
        yield 'id out of range' => ['/administration/domains/2147483648/edit', 404, 'User Domain not found.'];
        yield 'saved' => ['/administration/domains/new?saved[]=1', 400, 'Invalid User Domain request.'];
        $actions = '/administration/domains/actions/delete';
        yield 'no selection' => [$actions, 400, 'Select at least one User Domain.'];
        foreach (['ids[]=3 OR 1', 'ids[]=0', 'ids[]=2147483648', 'ids[a]=3', 'ids[][]=3', 'ids=3,x'] as $selection) {
            yield $selection => [$actions . '?' . $selection, 400, 'Invalid User Domain selection.'];
        }
        yield 'large selection' => [$actions . '?ids=' . implode(',', range(1, 101)), 400, 'Select up to 100 rows at a time.'];
        yield 'deleted domain' => [$actions . '?ids=3,99', 404, 'One or more selected User Domains no longer exist.'];
        yield 'old action type' => ['/administration/domains/legacy?action[]=edit', 400, 'Invalid User Domain link.'];
        yield 'old action by link' => ['/administration/domains/legacy?action=delete', 405, 'Open User Domains and use their current forms.'];
    }

    #[DataProvider('malformedLinks')]
    public function testAMalformedLinkIsRefused(string $uri, int $status, string $message): void
    {
        $answer = $this->request('GET', $uri);
        self::assertSame([$status, $message], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame($status === 405 ? 'GET, HEAD' : null, $answer->headers->get('Allow'));
    }

    /** A form without a usable revision cannot show which record it was opened for. */
    public function testAFormWithoutItsRevisionChangesNothing(): void
    {
        $before = $this->userDomainRecords($this->db);
        $edit = '/administration/domains/3/edit';
        $delete = '/administration/domains/actions/delete?ids[]=3';
        foreach ([null, '', 'x', ['x']] as $revision) {
            $fields = $this->filledForm($edit, 'user_domain_edit');
            $fields['user_domain_edit']['revision'] = $revision;
            self::assertSame(422, $this->request('POST', $edit, $fields)->getStatusCode());
        }
        foreach ([null, '', 'x', '[]', '{"3":"x"}', '{"4":"' . str_repeat('a', 64) . '"}', ['3' => str_repeat('a', 64)]] as $revisions) {
            $fields = $this->filledForm($delete, 'user_domain_action');
            $fields['user_domain_action']['revisions'] = $revisions;
            $answer = $this->request('POST', $delete, $fields);
            self::assertSame(422, $answer->getStatusCode());
            self::assertStringContainsString('Invalid User Domain selection.', (string) $answer->getContent());
        }
        self::assertSame($before, $this->userDomainRecords($this->db));

        // The session may also end while an old link is followed.
        $this->actorReads = 1;
        self::assertSame(401, $this->request('GET', '/administration/domains/legacy?action=edit&domain_id=3')->getStatusCode());
    }

    /** @return array<string, array<string, mixed>> the form of a page with a change to submit */
    private function filledForm(string $page, string $form): array
    {
        $fields = $this->extractFormFields((string) $this->request('GET', $page)->getContent());
        self::assertIsArray($fields[$form]);
        if ($form === 'user_domain_edit') {
            $fields[$form]['domain_name'] = 'Changed';
            $fields[$form]['server'] = 'ldap.changed.test';
        } elseif (str_contains($page, 'duplicate')) {
            $fields[$form]['title_format'] = 'Copy';
        }

        return [$form => $fields[$form]];
    }

    public function testLegacyRedirectsExpiredPostsAndFrenchLocale(): void
    {
        $listRedirect = $this->request('GET', '/administration/domains/legacy');
        self::assertSame(302, $listRedirect->getStatusCode());
        self::assertSame('/administration/domains', $listRedirect->headers->get('Location'));

        $createRedirect = $this->request('GET', '/administration/domains/legacy?action=edit');
        self::assertSame(302, $createRedirect->getStatusCode());
        self::assertSame('/administration/domains/new', $createRedirect->headers->get('Location'));

        $editRedirect = $this->request('GET', '/administration/domains/legacy?action=edit&domain_id=3');
        self::assertSame(302, $editRedirect->getStatusCode());
        self::assertSame('/administration/domains/3/edit', $editRedirect->headers->get('Location'));

        self::assertSame(400, $this->request('GET', '/administration/domains/legacy?action=edit&domain_id=abc')->getStatusCode());
        self::assertSame(400, $this->request('GET', '/administration/domains/3/edit?saved[]=1')->getStatusCode());
        self::assertSame(409, $this->request('POST', '/administration/domains/legacy', ['action' => 'save'])->getStatusCode());

        // Revoking direct Realm 1 on main_connection mid-flight must be caught inside DbalUserDomainStore's transaction.
        $editPage = $this->request('GET', '/administration/domains/3/edit');
        self::assertSame(200, $editPage->getStatusCode());
        $payload = $this->extractFormFields((string) $editPage->getContent());
        $this->db->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 1');
        self::assertSame(403, $this->request('POST', '/administration/domains/3/edit', $payload)->getStatusCode());
        $this->db->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);

        $this->preferredLocale = 'fr-FR';
        $frResponse = $this->request('GET', '/administration/domains/new', [], ['Cacti' => 'test-session-cookie-value-123456']);
        self::assertSame(200, $frResponse->getStatusCode());
        self::assertStringContainsString('Domaine utilisateur [nouveau]', (string) $frResponse->getContent());
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     */
    private function request(string $method, string $uri, array $parameters = [], array $cookies = [], array $server = []): Response
    {
        $server += ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
        if ($method === 'POST') {
            $server += ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        }
        $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

        return $this->kernel->handle($request);
    }

    /** @return array<string, mixed> */
    private function extractFormFields(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        $nested = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $control) {
            if (!$control instanceof \DOMElement || $control->hasAttribute('disabled')) {
                continue;
            }
            $name = $control->getAttribute('name');
            $tag = strtolower($control->tagName);
            if ($tag === 'input') {
                $type = strtolower($control->getAttribute('type'));
                if (in_array($type, ['submit', 'button', 'reset'], true)) {
                    continue;
                }
                if (($type === 'checkbox' || $type === 'radio') && !$control->hasAttribute('checked')) {
                    continue;
                }
                $val = $control->getAttribute('value');
            } elseif ($tag === 'select') {
                $selected = $xpath->query('.//option[@selected]', $control)->item(0) ?? $xpath->query('.//option', $control)->item(0);
                $val = $selected instanceof \DOMElement ? $selected->getAttribute('value') : '';
            } else {
                $val = $control->textContent;
            }
            $nested[] = rawurlencode($name) . '=' . rawurlencode($val);
        }
        parse_str(implode('&', $nested), $parsed);

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }
}
