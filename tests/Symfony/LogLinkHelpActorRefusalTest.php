<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LogLinkHelpActorRefusal;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Application\Query\ViewExternalLink;
use Kadupul\Navigation\Infrastructure\Symfony\Controller\ExternalLinkViewController;
use Kadupul\Navigation\Infrastructure\Symfony\Controller\LegacyExternalLinkViewController;
use Kadupul\Platform\Application\Command\PurgeLog;
use Kadupul\Platform\Application\Command\ReportPageError;
use Kadupul\Platform\Application\Port\HelpTopics;
use Kadupul\Platform\Application\Port\LogFiles;
use Kadupul\Platform\Application\Port\PageErrorReports;
use Kadupul\Platform\Application\Query\LocateHelpPage;
use Kadupul\Platform\Application\Query\ViewLog;
use Kadupul\Platform\Contract\InstallationPaths;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\Controller\LegacyHelpController;
use Kadupul\Platform\Infrastructure\Symfony\Controller\LogPurgeController;
use Kadupul\Platform\Infrastructure\Symfony\LegacyLogForward;
use Kadupul\Platform\Infrastructure\Symfony\LogPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

// The firewall admits only authenticated sessions to these routes, and each
// entry still refuses a session that resolves to no account before it checks
// a grant, reads a file or a link, or builds a URL.

test('every entry answers 401 before any grant or read when the session has no account', function (): void {
    $security = $this->createStub(SecurityActor::class);
    $security->method('current')->willReturn(null);
    $authorization = $this->createMock(AuthorizationCheckerInterface::class);
    $authorization->expects($this->never())->method('isGranted');
    $files = $this->createMock(LogFiles::class);
    $files->expects($this->never())->method($this->anything());
    $links = $this->createMock(ExternalLinkPages::class);
    $links->expects($this->never())->method($this->anything());
    $topics = $this->createMock(HelpTopics::class);
    $topics->expects($this->never())->method($this->anything());
    $reports = $this->createMock(PageErrorReports::class);
    $reports->expects($this->never())->method($this->anything());
    $urls = $this->createMock(UrlGeneratorInterface::class);
    $urls->expects($this->never())->method('generate');
    $csrf = $this->createMock(CsrfTokenManagerInterface::class);
    $csrf->expects($this->never())->method($this->anything());
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->expects($this->never())->method('values');
    $translator = translator();
    $twig = new Environment(new ArrayLoader());
    $page = new LogPage($security, $authorization, new ViewLog($files), $twig, $translator);
    $request = Request::create('/', 'POST', ['filename' => 'cacti.log']);

    $responses = [
        'link view' => (new ExternalLinkViewController())(1, $security, $authorization, new ViewExternalLink($links), $twig, $translator, $this->createStub(InstallationPaths::class)),
        'legacy link view' => (new LegacyExternalLinkViewController())($request, $security, $urls, $translator),
        'legacy help' => (new LegacyHelpController())($request, $security, new LocateHelpPage($topics), new ReportPageError($reports), $urls, $translator),
        'log purge' => (new LogPurgeController())($request, $security, $authorization, $page, new PurgeLog($files), $csrf, $urls, $twig, $translator),
        'legacy log forward' => (new LegacyLogForward($security, $authorization, $configuration, $urls, $translator))->forward($request, 'platform_logs', true),
        'log page' => $page->render($request, 'platform_logs', true),
    ];

    foreach ($responses as $entry => $response) {
        expect($response->getStatusCode())->toBe(401, $entry)
            ->and($response->getContent())->toBe('Access denied.', $entry)
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private', $entry);
    }
});

test('a link whose store fails answers 502 without the failure', function (): void {
    $security = $this->createStub(SecurityActor::class);
    $security->method('current')->willReturn(new Actor(7, 'operator'));
    $authorization = $this->createStub(AuthorizationCheckerInterface::class);
    $authorization->method('isGranted')->willReturn(true);
    $links = $this->createMock(ExternalLinkPages::class);
    $links->expects($this->once())->method('find')->with(3)->willThrowException(new \RuntimeException('private-link-diagnostic'));

    $response = (new ExternalLinkViewController())(3, $security, $authorization, new ViewExternalLink($links), new Environment(new ArrayLoader()), translator(), $this->createStub(InstallationPaths::class));

    expect($response->getStatusCode())->toBe(502)
        ->and($response->getContent())->toBe('The page could not be loaded. Reload before retrying.')
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
});

function translator(): TranslatorInterface
{
    $translator = test()->createStub(TranslatorInterface::class);
    $translator->method('trans')->willReturnArgument(0);

    return $translator;
}
