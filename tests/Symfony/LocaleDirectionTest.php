<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LocaleDirection;

use Kadupul\IdentityAccess\Infrastructure\Symfony\LoginPageRenderer;
use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Symfony\LocaleDirection;
use Twig\Environment;
use Twig\Markup;

dataset('locale directions', function (): iterable {
    yield 'null defaults to ltr' => [null, 'ltr'];
    yield 'empty defaults to ltr' => ['', 'ltr'];
    yield 'en-US is ltr' => ['en-US', 'ltr'];
    yield 'fr short tag is ltr' => ['fr', 'ltr'];
    yield 'ar-SA hyphenated is rtl' => ['ar-SA', 'rtl'];
    yield 'ar_EG underscored is rtl' => ['ar_EG', 'rtl'];
    yield 'ar-MA mixed case is rtl' => ['AR-ma', 'rtl'];
    yield 'fa-IR is rtl' => ['fa-IR', 'rtl'];
    yield 'he_IL is rtl' => ['he_IL', 'rtl'];
    yield 'ur-PK is rtl' => ['ur-PK', 'rtl'];
    yield 'bare ar resolves via LocaleResolver to rtl' => ['ar', 'rtl'];
    yield 'Twig Markup rtl locale' => [new Markup('he-IL', 'UTF-8'), 'rtl'];
    yield 'unknown locale defaults to ltr' => ['xx-YY', 'ltr'];
});

test('resolves direction from known locales', function (string|\Stringable|null $locale, string $expected): void {
    $helper = new LocaleDirection();

    expect($helper->direction($locale))->toBe($expected);
})->with('locale directions');

test('twig root templates render dir attribute for rtl and ltr locales', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $twig = $container->get('twig');
        expect($twig)->toBeInstanceOf(Environment::class);

        $login = $container->get(LoginPageRenderer::class);
        expect($login)->toBeInstanceOf(LoginPageRenderer::class)
            ->and($login->begin(new Markup('ar-SA', 'UTF-8')))->toContain("<html lang='ar-SA' dir='rtl'>")
            ->and($login->begin(new Markup('fr-FR', 'UTF-8')))->toContain("<html lang='fr-FR'>");
    } finally {
        $kernel->shutdown();
    }
});
