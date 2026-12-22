<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DataTemplateRoutesTest extends TestCase
{
    private const string REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $inUse = false;
    private bool $conflict = false;
    private int $usageCount = 0;
    /** @var list<array{int, DataTemplateEdit, ?string}> */
    private array $saves = [];
    /** @var list<string> */
    private array $operations = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');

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
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [8, 11], true));
        $container->set(RealmAccessChecker::class, $realms);

        $access = $this->createMock(DataTemplateAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
            $this->actor === null => throw new DataTemplateAccessDenied(true),
            $this->denied => throw new DataTemplateAccessDenied(false),
            default => $this->actor,
        });
        $container->set(DataTemplateAccess::class, $access);

        $gateway = $this->createMock(DataTemplateEditorGateway::class);
        $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $viewRrd): array {
            if ($id === 999) {
                throw new DataTemplateNotFound('Data Template not found.');
            }
            if ($viewRrd === 999) {
                throw new DataTemplateNotFound('Data Template item not found.');
            }

            return [
                'template' => $id === 0 ? null : ['id' => $id, 'name' => 'Interface - Traffic <in>'],
                'data_template_data_id' => $id === 0 ? 0 : 30,
                'data_template_rrd_id' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
                'view_rrd' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
                'in_use' => $this->inUse,
                'data_sources' => $this->inUse ? 3 : 0,
                'is_snmp_get' => false,
                'nonsystem_data_input_id' => 2,
                'data_input_name' => 'Get SNMP Data <script>',
                'has_output_field_selector' => true,
                'revision' => $id === 0 ? '' : self::REVISION,
                'rrd_tabs' => $id === 0 ? [] : [
                    ['id' => 70, 'name' => 'traffic_in'],
                    ['id' => 71, 'name' => 'traffic_out'],
                ],
                'values' => [
                    'data_input_id' => 2,
                    't_name' => false,
                    'name' => '|host_description| - Traffic',
                    't_active' => false,
                    'active' => true,
                    't_data_source_profile_id' => false,
                    'data_source_profile_id' => 1,
                    't_rrd_maximum' => false,
                    'rrd_maximum' => '|query_ifSpeed|',
                    't_rrd_minimum' => false,
                    'rrd_minimum' => '0',
                    't_data_source_type_id' => false,
                    'data_source_type_id' => 2,
                    't_data_source_name' => false,
                    'data_source_name' => 'traffic_in',
                    't_data_input_field_id' => false,
                    'data_input_field_id' => 5,
                ],
                'custom_fields' => $id === 0 ? [] : [
                    [
                        'id' => 101,
                        'data_name' => 'snmp_password',
                        'name' => 'SNMP Password',
                        'help' => 'SNMP v3 password',
                        'secret' => true,
                        'has_stored_secret' => true,
                        'disabled' => false,
                        'override' => true,
                        'value' => 'TOP_SECRET_MUST_NEVER_RENDER',
                        'derived_hint' => false,
                    ],
                ],
                'choices' => [
                    'data_inputs' => ['2' => 'Get SNMP Data'],
                    'profiles' => ['1' => '5 Minute Collection'],
                    'source_types' => ['1' => 'GAUGE', '2' => 'COUNTER'],
                    'output_fields' => ['5' => 'octets - Octets'],
                ],
                'missing_output_warnings' => [],
            ];
        });
        $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, DataTemplateEdit $edit, ?string $revision): array {
            if ($this->conflict) {
                throw new DataTemplateConflict();
            }
            $this->saves[] = [$id, $edit, $revision];

            return ['id' => $id > 0 ? $id : 12, 'rrd_id' => $id > 0 ? $edit->dataTemplateRrdId : 88];
        });
        $gateway->method('addRrdItem')->willReturnCallback(function (): int {
            $this->operations[] = 'rrd_add';

            return 72;
        });
        $gateway->method('removeRrdItem')->willReturnCallback(function (): void {
            $this->operations[] = 'rrd_remove';
        });
        $gateway->method('select')->willReturnCallback(fn(int $actorId, array $ids): array => [
            'templates' => array_map(fn(int $tid): array => [
                'id' => $tid,
                'name' => "Template $tid <tag>",
                'usage' => $this->usageCount,
                'revision' => self::REVISION,
            ], $ids),
            'profiles' => ['1' => '5 Minute Collection', '2' => '1 Minute Collection'],
        ]);
        $gateway->method('delete')->willReturnCallback(function (): void {
            $this->operations[] = 'delete';
        });
        $gateway->method('duplicate')->willReturnCallback(function (): array {
            $this->operations[] = 'duplicate';

            return [101];
        });
        $gateway->method('changeProfile')->willReturnCallback(function (): void {
            $this->operations[] = 'change_profile';
        });
        $container->set(DataTemplateEditorGateway::class, $gateway);
    }

    public function testLimitAndNameValidationRules(): void
    {
        $valid = DataTemplateEdit::fromArray([
            'template_name' => 'Traffic',
            'name' => '|host_description|',
            'data_source_profile_id' => 1,
            'rrd_minimum' => '-2.5',
            'rrd_maximum' => '|query_ifSpeed|',
            'data_source_type_id' => 1,
            'data_source_name' => 'traffic_in',
        ]);
        self::assertSame(['-2.5', '|query_ifSpeed|'], [$valid->rrdMinimum, $valid->rrdMaximum]);

        foreach ([
            ['rrd_minimum' => '5 x', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '0;x', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '|query_ifSpeed|', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '0', 'rrd_maximum' => '|query_ifHighSpeed|'],
            ['rrd_minimum' => '100', 'rrd_maximum' => '50'],
            ['rrd_minimum' => '0', 'rrd_maximum' => 'U', 'data_source_name' => 'bad name!'],
        ] as $invalid) {
            try {
                DataTemplateEdit::fromArray($invalid + [
                    'template_name' => 'Traffic',
                    'name' => 'Traffic',
                    'data_source_profile_id' => 1,
                    'data_source_type_id' => 1,
                    'data_source_name' => 'ds',
                ]);
                self::fail('Expected DataTemplateRejected for ' . json_encode($invalid));
            } catch (DataTemplateRejected) {
            }
        }
    }

    public function testEditorNeverEchoesSecretsAndEnforcesCsrfAndItemOperations(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->get('/templates/data-sources/new')->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        $this->denied = true;
        self::assertSame(403, $this->get('/templates/data-sources/new')->getStatusCode());
        $this->denied = false;

        $editPage = $this->get('/templates/data-sources/4/edit');
        self::assertSame(200, $editPage->getStatusCode());
        $html = (string) $editPage->getContent();
        self::assertStringContainsString('Interface - Traffic &lt;in&gt;', $html);
        self::assertStringNotContainsString('Interface - Traffic <in>', $html);
        self::assertStringNotContainsString('TOP_SECRET_MUST_NEVER_RENDER', $html);
        self::assertStringContainsString('A value is currently stored. Leave blank to keep it.', $html);

        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        $token = (string) $xpath->query('//input[@name="data_template_edit[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $addToken = (string) $xpath->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        self::assertNotSame('', $token);
        self::assertNotSame('', $addToken);
        // The name of a removal link is its visible text followed by the item's.
        foreach (['70' => '1: traffic_in', '71' => '2: traffic_out'] as $item => $name) {
            $labels = explode(' ', $xpath->evaluate('string(//a[@href="/templates/data-sources/4/items/' . $item . '/remove"]/@aria-labelledby)'));
            self::assertSame(['Remove', $name], array_map(static fn(string $id): string => trim((string) $dom->getElementById($id)?->textContent), $labels));
        }

        $saveResponse = $this->post('/templates/data-sources/4/edit', [
            'data_template_edit' => [
                'template_name' => 'Updated Template',
                'name' => '|host_description| - Traffic',
                'data_input_id' => '2',
                'data_source_profile_id' => '1',
                'active' => '1',
                'data_source_name' => 'traffic_in',
                'rrd_minimum' => '0',
                'rrd_maximum' => '|query_ifSpeed|',
                'data_source_type_id' => '2',
                'data_input_field_id' => '5',
                't_custom_snmp_password' => '1',
                'custom_snmp_password' => '',
                'data_template_data_id' => '30',
                'data_template_rrd_id' => '70',
                'revision' => self::REVISION,
                '_token' => $token,
            ],
        ]);
        self::assertSame(303, $saveResponse->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?view_rrd=70&saved=1', $saveResponse->headers->get('Location'));
        self::assertCount(1, $this->saves);

        $addResponse = $this->post('/templates/data-sources/4/items/new', [
            'data_template_rrd_action' => [
                'revision' => self::REVISION,
                '_token' => $addToken,
            ],
        ]);
        self::assertSame(303, $addResponse->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?view_rrd=72&item=added', $addResponse->headers->get('Location'));

        $removeConfirm = $this->get('/templates/data-sources/4/items/71/remove');
        self::assertSame(200, $removeConfirm->getStatusCode());
        $removeDom = new \DOMDocument();
        self::assertTrue(@$removeDom->loadHTML((string) $removeConfirm->getContent()));
        $removeToken = (string) (new \DOMXPath($removeDom))->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $removed = $this->post('/templates/data-sources/4/items/71/remove', [
            'data_template_rrd_action' => [
                'revision' => self::REVISION,
                '_token' => $removeToken,
            ],
        ]);
        self::assertSame(303, $removed->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?item=removed', $removed->headers->get('Location'));
        self::assertSame(['rrd_add', 'rrd_remove'], $this->operations);
    }

    public function testBulkActionsAndLegacyShimCompatibility(): void
    {
        $confirm = $this->get('/templates/data-sources/actions/delete?ids[]=4');
        self::assertSame(200, $confirm->getStatusCode());
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $confirm->getContent()));
        $xpath = new \DOMXPath($dom);
        self::assertSame('Template 4 <tag> (References: 0)', $xpath->evaluate('string(//main//ul/li)'));
        self::assertStringContainsString('<li>Template 4 &lt;tag&gt;</li>', (string) $this->get('/templates/data-sources/actions/duplicate?ids[]=4')->getContent());
        $token = (string) $xpath->query('//input[@name="data_template_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $selection = (string) $xpath->query('//input[@name="data_template_action[selection]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $revisions = (string) $xpath->query('//input[@name="data_template_action[revisions]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;

        $this->usageCount = 2;
        $blockedDelete = $this->post('/templates/data-sources/actions/delete?ids[]=4', [
            'data_template_action' => [
                'selection' => $selection,
                'revisions' => $revisions,
                '_token' => $token,
            ],
        ]);
        self::assertSame(422, $blockedDelete->getStatusCode());
        self::assertSame([], $this->operations);

        $this->usageCount = 0;
        $deleted = $this->post('/templates/data-sources/actions/delete?ids[]=4', [
            'data_template_action' => [
                'selection' => $selection,
                'revisions' => $revisions,
                '_token' => $token,
            ],
        ]);
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame('/templates/data-sources', $deleted->headers->get('Location'));
        self::assertSame(['delete'], $this->operations);

        // Legacy forwarding endpoint checks.
        self::assertSame(409, $this->post('/templates/data-sources/legacy', ['action' => 'actions'])->getStatusCode());
        self::assertSame(405, $this->get('/templates/data-sources/legacy?action=rrd_remove&id=71&data_template_id=4')->getStatusCode());
        self::assertSame('/templates/data-sources', $this->get('/templates/data-sources/legacy')->headers->get('Location'));
        self::assertSame('/templates/data-sources/new', $this->get('/templates/data-sources/legacy?action=template_edit')->headers->get('Location'));
        self::assertSame('/templates/data-sources/4/edit?view_rrd=71', $this->get('/templates/data-sources/legacy?action=template_edit&id=4&view_rrd=71')->headers->get('Location'));
    }

    /** @return iterable<string, array{string, string, array<string, string>}> the path, the form's name and the fields without the token */
    public static function changes(): iterable
    {
        $revision = ['revision' => self::REVISION];
        $template = [
            'template_name' => 'Updated Template',
            'name' => '|host_description| - Traffic',
            'data_input_id' => '2',
            'data_source_profile_id' => '1',
            'active' => '1',
            'data_source_name' => 'traffic_in',
            'rrd_minimum' => '0',
            'rrd_maximum' => '|query_ifSpeed|',
            'data_source_type_id' => '2',
            'data_input_field_id' => '5',
        ];
        yield 'create' => ['/templates/data-sources/new', 'data_template_edit', $template + ['data_template_data_id' => '0', 'data_template_rrd_id' => '0', 'revision' => '']];
        yield 'edit' => ['/templates/data-sources/4/edit', 'data_template_edit', $template + ['t_custom_snmp_password' => '1', 'custom_snmp_password' => '', 'data_template_data_id' => '30', 'data_template_rrd_id' => '70'] + $revision];
        yield 'item add' => ['/templates/data-sources/4/items/new', 'data_template_rrd_action', $revision];
        yield 'item remove' => ['/templates/data-sources/4/items/71/remove', 'data_template_rrd_action', $revision];
        yield 'bulk action' => ['/templates/data-sources/actions/delete?ids[]=4', 'data_template_action', [
            'selection' => '[4]',
            'revisions' => '{"4":"' . self::REVISION . '"}',
        ]];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('changes')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path, string $form, array $fields): void
    {
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            self::assertSame(422, $this->post($path, [$form => $fields + $token])->getStatusCode(), $case);
            self::assertSame(0, count($this->saves) + count($this->operations), $case);
        }
        // With its token the same request is a change, so the token alone was refused above.
        self::assertSame(303, $this->post($path, [$form => $fields + ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(1, count($this->saves) + count($this->operations));
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
