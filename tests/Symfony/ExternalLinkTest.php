<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Infrastructure\Symfony\LinkListParameters;

require_once __DIR__ . '/ExternalLinkFixture.php';

pest()->extend(ExternalLinkFixture::class);

dataset('invalid', ExternalLinkFixture::invalid(...));

test('raw fields and allowed protocols', function (): void {
    foreach (['http', 'https', 'ftp', 'ftps'] as $scheme) {
        $fields = self::fields();
        $fields['fileurl'] = $scheme . '://example.org/?a=1&b=2';
        $values = ExternalLink::validate($fields, []);
        expect($values['title'])->toBe($fields['title']);
        expect($values['contentfile'])->toBe($fields['fileurl']);
    }
});

test('rejects invalid fields', function (array $change): void {
    $this->expectException(\InvalidArgumentException::class);
    ExternalLink::validate(array_replace(self::fields(), $change), ['valid.php']);
})->with('invalid');

test('installed file and sections', function (): void {
    $fields = array_replace(self::fields(), ['filename' => 'valid.php', 'style' => 'CONSOLE', 'consolesection' => ExternalLink::NEW_SECTION_SELECTION, 'consolenewsection' => 'Section 東京']);
    $value = ExternalLink::validate($fields, ['valid.php']);
    expect($value['contentfile'])->toBe('valid.php');
    expect($value['extendedstyle'])->toBe('Section 東京');
});

test('filters and selections', function (): void {
    $filter = LinkListParameters::parse(['filter' => '" onclick="x', 'sort_direction' => 'DESC'], 40);
    expect($filter['sort_direction'])->toBe('ASC');
    expect($filter['limit'])->toBe(40);
    expect(LinkListParameters::ids(['5','2']))->toBe([2,5]);
});

test('duplicate selection fails', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    LinkListParameters::ids(['1','1']);
});
