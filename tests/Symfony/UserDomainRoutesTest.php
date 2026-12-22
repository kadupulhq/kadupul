<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserDomainStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalUserDomainStore;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class UserDomainRoutesTest extends TestCase
{
    private Kernel $kernel;
    private Connection $db;
    private ?Actor $actor;
    private bool $directRealm1 = true;
    private bool $groupOnlyRealm1 = false;
    private ?string $preferredLocale = null;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'admin');

        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createSchema();
        $this->seedFixtures();

        $console = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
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
        $container->set(UserDomainStore::class, new DbalUserDomainStore($this->db, $audit));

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
        self::assertStringNotContainsString('super-secret-bind-pw', $html);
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
        self::assertSame('super-secret-bind-pw', $this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = 3'));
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
        yield 'a blank password keeps the stored one' => [3, '', false, 'super-secret-bind-pw'];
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

    private function createSchema(): void
    {
        $this->db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $this->db->executeStatement('CREATE TABLE user_auth (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, realm INTEGER NOT NULL DEFAULT 0, enabled TEXT NOT NULL DEFAULT \'on\', locked TEXT NOT NULL DEFAULT \'\')');
        $this->db->executeStatement('CREATE TABLE user_auth_realm (user_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (user_id, realm_id))');
        $this->db->executeStatement('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, enabled TEXT NOT NULL DEFAULT \'on\')');
        $this->db->executeStatement('CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))');
        $this->db->executeStatement('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id))');
        $this->db->executeStatement('CREATE TABLE user_domains (domain_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_name TEXT NOT NULL, type INTEGER NOT NULL DEFAULT 0, enabled TEXT NOT NULL DEFAULT \'on\', defdomain INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0)');
        $this->db->executeStatement('CREATE TABLE user_domains_ldap (domain_id INTEGER PRIMARY KEY, server TEXT NOT NULL, port INTEGER NOT NULL DEFAULT 389, port_ssl INTEGER NOT NULL DEFAULT 636, proto_version INTEGER NOT NULL DEFAULT 3, encryption INTEGER NOT NULL DEFAULT 0, referrals INTEGER NOT NULL DEFAULT 0, mode INTEGER NOT NULL DEFAULT 0, dn TEXT NOT NULL DEFAULT \'\', group_require TEXT NOT NULL DEFAULT \'\', group_dn TEXT NOT NULL DEFAULT \'\', group_attrib TEXT NOT NULL DEFAULT \'\', group_member_type INTEGER NOT NULL DEFAULT 1, search_base TEXT NOT NULL DEFAULT \'\', search_filter TEXT NOT NULL DEFAULT \'\', specific_dn TEXT NOT NULL DEFAULT \'\', specific_password TEXT NOT NULL DEFAULT \'\', cn_full_name TEXT NOT NULL DEFAULT \'\', cn_email TEXT NOT NULL DEFAULT \'\')');
    }

    private function seedFixtures(): void
    {
        $this->db->insert('settings', ['name' => 'ldap_server', 'value' => 'ldap.default.test']);
        $this->db->insert('settings', ['name' => 'ldap_port', 'value' => '389']);
        $this->db->insert('settings', ['name' => 'ldap_port_ssl', 'value' => '636']);
        $this->db->insert('user_auth', ['id' => 42, 'username' => 'admin', 'realm' => 0, 'enabled' => 'on', 'locked' => '']);
        $this->db->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);
        $this->db->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
        $this->db->insert('user_auth', ['id' => 7, 'username' => 'ldap_template', 'realm' => 0, 'enabled' => 'on', 'locked' => '']);
        $this->db->insert('user_domains', [
            'domain_id' => 3,
            'domain_name' => 'Corp <LDAP>',
            'type' => 1,
            'enabled' => 'on',
            'defdomain' => 1,
            'user_id' => 0,
        ]);
        $this->db->insert('user_domains_ldap', [
            'domain_id' => 3,
            'server' => 'ldap.corp.test',
            'port' => 389,
            'port_ssl' => 636,
            'proto_version' => 3,
            'encryption' => 1,
            'referrals' => 0,
            'mode' => 1,
            'dn' => 'uid=<username>,ou=People,dc=corp,dc=test',
            'specific_dn' => 'cn=binder,dc=corp,dc=test',
            'specific_password' => 'super-secret-bind-pw',
            'cn_full_name' => 'cn',
            'cn_email' => 'mail',
        ]);
        $this->db->insert('user_domains', [
            'domain_id' => 4,
            'domain_name' => 'Lab',
            'type' => 2,
            'enabled' => 'on',
            'defdomain' => 0,
            'user_id' => 7,
        ]);
        $this->db->insert('user_domains_ldap', [
            'domain_id' => 4,
            'server' => 'ad.lab.test',
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     */
    private function request(string $method, string $uri, array $parameters = [], array $cookies = []): Response
    {
        $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
        if ($method === 'POST') {
            $server['HTTP_ORIGIN'] = 'https://example.test';
            $server['HTTP_SEC_FETCH_SITE'] = 'same-origin';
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
