<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerPresentation;

use Kadupul\Platform\Infrastructure\Symfony\LocaleDirection;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

function render(array $overrides = [], string $locale = 'en'): \DOMXPath
{
    $root = dirname(__DIR__, 2);
    $translator = new Translator($locale);
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', $root . '/config/translations/installer.' . $locale . '.yaml', $locale, 'installer');
    $twig = new Environment(new FilesystemLoader($root . '/templates'), ['strict_variables' => true]);
    $twig->addExtension(new TranslationExtension($translator));
    $twig->addFunction(new TwigFunction('locale_direction', (new LocaleDirection())->direction(...)));
    $plan = array_replace([
        'mode' => 'install', 'target' => '1.2.38', 'schema' => 'new_install', 'collector' => 1,
        'job' => ['state' => 'not_started', 'phase' => 'Starting', 'progress' => 0, 'error' => null, 'attempt' => 0],
        'checks' => [['name' => 'PHP runtime', 'ok' => true, 'observed' => '8.4', 'remedy' => '']],
        'reviewed' => false, 'ready' => true, 'revision' => str_repeat('a', 64),
        'profiles' => [['id' => 1, 'name' => '<Default>']], 'profile' => 1,
        'discovery' => false, 'override' => false, 'range' => '127.0.0.1/32',
        'languages' => ['en' => 'English'], 'language' => 'en', 'themes' => ['modern'], 'theme' => 'modern',
        'snmp' => [['name' => 'password', 'label' => 'Password', 'choices' => [], 'value' => '', 'limit' => 255, 'secret' => true]],
        'tables' => [], 'cron' => '300', 'paths' => ['path_php_binary' => '/usr/bin/php'],
        'templates' => [['key' => 'local', 'name' => '<Local>', 'selected' => true], ['key' => 'other', 'name' => 'Other', 'selected' => false]],
    ], $overrides);
    $html = $twig->render('platform/installer.html.twig', ['plan' => $plan, 'error' => null,
        'view' => ['action' => '/monitor/install/install.php', 'root' => '/monitor', 'locale' => $locale, 'csrf' => 'fixture-token']]);
    $document = new \DOMDocument();
    expect($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    return new \DOMXPath($document);
}

test('optional groups retain successful form controls and current stage', function (): void {
    $xpath = render();
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Configure');
    foreach (['collector-settings', 'discovery-settings', 'advanced-settings', 'template-settings'] as $id) {
        expect($xpath->query('//details[@id="' . $id . '"]/summary')->length)->toBe(1)
            ->and($xpath->query('//details[@id="' . $id . '"][@open]')->length)->toBe(0);
    }
    expect($xpath->query('//details[@id="discovery-settings"]//input[@name="options[SnmpOptions][password]"][@value=""]')->length)->toBe(1)
        ->and($xpath->query('//details[@id="template-settings"]//input[@name="options[Templates][local]"][@checked]')->length)->toBe(1)
        ->and($xpath->evaluate('string(//form[input[@name="action"][@value="configure"]]/input[last()]/@name)'))->toBe('form_complete')
        ->and($xpath->query('//form[not(@data-installer-form)][input[@name="action"][@value="compare_runtime"]]//input[@name="runtime_confirmed"][@required]')->length)->toBe(1)
        ->and($xpath->evaluate('string(//form[input[@name="action"][@value="compare_runtime"]]/input[@name="_csrf_token"]/@value)'))->toBe('fixture-token')
        ->and($xpath->evaluate('string(//a[@download]/@href)'))->toBe('/monitor/install/install.php?view=diagnostics');
});

test('reviewed plan shows selected values and backups without treating them as verified', function (): void {
    $xpath = render(['reviewed' => true]);
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Review')
        ->and($xpath->evaluate('string(//section[h2[@id="review"]]//dt[.="Collection profile"]/following-sibling::dd[1])'))->toBe('<Default> (#1)')
        ->and($xpath->evaluate('string(//section[h2[@id="review"]]//details//li)'))->toBe('<Local>')
        ->and($xpath->query('//section[h2[@id="review"]]/ul[@class="checklist"]/li')->length)->toBe(3)
        ->and($xpath->query('//input[@name="confirmed"][@required]')->length)->toBe(1)
        ->and($xpath->query('//script[not(@src)]')->length)->toBe(0);
});

test('blocked checks are expanded and advisories remain separate', function (): void {
    $advisory = ['name' => 'Database privileges', 'status' => 'not_assessed', 'observed' => 'Not probed', 'remedy' => 'Review deployment privileges'];
    $xpath = render(['advisories' => [$advisory]]);
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Configure')
        ->and($xpath->query('//section[h2[@id="requirements"]]/aside')->length)->toBe(1);
    $xpath = render(['ready' => false, 'checks' => [['name' => 'PHP runtime', 'ok' => false, 'observed' => 'missing', 'remedy' => 'Enable PHP']], 'advisories' => [$advisory]]);
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Check requirements')
        ->and($xpath->query('//section[h2[@id="requirements"]]/details[@open]')->length)->toBe(1);
});

test('recovery and active worker keep distinct explicit actions', function (): void {
    foreach (['failed', 'partial'] as $state) {
        $xpath = render(['mode' => 'finish', 'job' => ['state' => $state, 'phase' => 'Stopped', 'progress' => 90, 'error' => 'Retain logs', 'attempt' => 2], 'reviewed' => true]);
        expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Recover')
            ->and($xpath->query('//section[h2[@id="recovery"]]//li')->length)->toBe(4)
            ->and($xpath->query('//input[@name="retry_confirmed"][@required]')->length)->toBe(1)
            ->and($xpath->query('//h2[@id="verification"]')->length)->toBe(0);
    }
    $xpath = render(['job' => ['state' => 'running', 'phase' => 'Working', 'progress' => 40, 'error' => null, 'attempt' => 3]]);
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Run')
        ->and($xpath->query('//details[not(@open)]//input[@name="recovery_confirmed"][@required]')->length)->toBe(1)
        ->and($xpath->evaluate('string(//input[@name="attempt"]/@value)'))->toBe('3')
        ->and($xpath->query('//input[@name="action"][@value="configure"]')->length)->toBe(0);
});

test('health evidence and missing evidence are explicit and translated', function (): void {
    $health = [['name' => 'Schema version', 'status' => 'verified', 'observed' => '1.2.38', 'remedy' => ''],
        ['name' => 'Collector', 'status' => 'action_required', 'observed' => '1', 'remedy' => 'Check requirements'],
        ['name' => 'RRD', 'status' => 'not_assessed', 'observed' => 'Backup restoration was not exercised.', 'remedy' => '']];
    $xpath = render(['mode' => 'complete', 'job' => ['state' => 'succeeded', 'phase' => 'Finished execution', 'progress' => 100, 'error' => null, 'health' => $health]], 'fr');
    expect($xpath->evaluate('string(//li[@aria-current="step"])'))->toBe('Vérifier')
        ->and(array_map(static fn($node): string => $node->textContent, iterator_to_array($xpath->query('//section[h2[@id="health"]]//tbody/tr/td[1]'))))->toBe(['Vérifié', 'Action requise', 'Non évalué'])
        ->and($xpath->evaluate('string(//section[h2[@id="health"]]//tbody/tr[3]/td[2])'))->toBe('La restauration des sauvegardes n’a pas été testée.');
    $xpath = render(['mode' => 'complete', 'job' => ['state' => 'succeeded', 'phase' => 'Finished', 'progress' => 100, 'error' => null]]);
    expect($xpath->evaluate('string(//section[h2[@id="health"]])'))->toContain('Operational checks still require operator verification.');
});

test('html root sets rtl direction only for rtl locales', function (): void {
    $ltr = render([], 'en');
    expect($ltr->evaluate('string(/html/@lang)'))->toBe('en')
        ->and($ltr->evaluate('string(/html/@dir)'))->toBe('');

    $rtl = render([], 'ar_SA');
    expect($rtl->evaluate('string(/html/@lang)'))->toBe('ar_SA')
        ->and($rtl->evaluate('string(/html/@dir)'))->toBe('rtl');
});
