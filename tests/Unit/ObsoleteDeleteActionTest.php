<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
$applicationLoader->unregister();
$applicationLoader->register(false);

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\LegacyDataSourcesController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

function obsolete_delete_dispatch(string $method, string $action): int
{
    $actor = new Actor(1, 'admin');
    $console = new class ($actor) implements ConsoleAccess {
        public function __construct(private readonly Actor $actor) {}

        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $access = new class ($actor) implements DataSourceEditorAccess {
        public function __construct(private readonly Actor $actor) {}

        public function authorize(): Actor
        {
            return $this->actor;
        }
    };
    $urls = new class implements UrlGeneratorInterface {
        public function setContext(\Symfony\Component\Routing\RequestContext $context): void {}

        public function getContext(): \Symfony\Component\Routing\RequestContext
        {
            return new \Symfony\Component\Routing\RequestContext();
        }

        public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
        {
            return '/' . $name;
        }
    };
    $translator = new class implements TranslatorInterface {
        public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
        {
            return $id;
        }

        public function getLocale(): string
        {
            return 'en';
        }
    };

    $controller = new LegacyDataSourcesController();
    $request = Request::create('/management/data-sources/legacy', $method, $action === '' ? [] : ['action' => $action]);

    return $controller($request, $console, $access, $urls, $translator)->getStatusCode();
}

test('obsolete delete actions are refused while list redirects and expired POST answers 409', function (string $method, string $action, int $expected): void {
    expect(obsolete_delete_dispatch($method, $action))->toBe($expected);
})->with(array(
    'data source obsolete' => array('GET', 'ds_remove', 405),
    'data source unknown' => array('GET', 'unknown', 405),
    'data source list' => array('GET', 'list', 302),
    'data source expired bulk post' => array('POST', 'actions', 409),
));
