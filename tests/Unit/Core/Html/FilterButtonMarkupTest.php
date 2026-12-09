<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Button and submit controls in a CactiTableFilter row take their tooltip from
 * the row's 'title' entry. The rows are arrays, but the renderer read the title
 * as an object property, so no tooltip was printed, and it always closed the tag
 * with a stray quote ("value='x''>"). The shipped class is loaded as is in its
 * own process, so the small stand-ins for the page helpers cannot collide with
 * other tests.
 */
final class FilterButtonMarkupTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // The Pest CLI loads Composer directly. PHPUnit needs the autoloader
        // path when it starts a fresh PHP process for each test below.
        if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
            define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 3) . '/vendor/autoload.php');
        }
    }

    /** @return array<string, string> the input tag text by element id */
    private function render(): array
    {
        eval('function __($text, ...$values) { return $values ? vsprintf($text, $values) : $text; }'
            . ' function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
            . ' function html_start_box(...$arguments) {} function html_end_box(...$arguments) {}'
            . ' function html_escape($value) { return htmlspecialchars((string) $value, ENT_QUOTES, \'UTF-8\'); }'
            . ' function html_escape_request_var($name) { return html_escape(\'shown \' . $name); }');
        require dirname(__DIR__, 4) . '/lib/html_filter.php';

        $filter = new CactiTableFilter('Fixture', 'fixture.php', 'fixture_form', '100%', 'sess_fixture');
        $filter->set_filter_array(['rows' => [[
            'go' => ['display' => 'Go', 'title' => 'Apply the <filter> & \'quote\'', 'method' => 'submit'],
            'clear' => ['display' => 'Clear', 'title' => 'Reset "filter"', 'method' => 'button'],
            'plain_go' => ['display' => 'Go', 'method' => 'submit'],
            'plain_clear' => ['display' => 'Clear', 'method' => 'button'],
        ]]]);
        $create = new ReflectionMethod($filter, 'create_filter');
        ob_start();
        $create->invoke($filter);
        $html = ob_get_clean();

        self::assertSame(4, preg_match_all('/<input type=\'(?:button|submit)\'[^>]*>/', $html, $tags));
        $byId = [];
        foreach ($tags[0] as $tag) {
            self::assertSame(1, preg_match("/ id='([a-z_]+)'/", $tag, $id));
            $byId[$id[1]] = $tag;
        }

        return $byId;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testControlsWithATitleCarryItAsAnEscapedAttribute(): void
    {
        $tags = $this->render();
        self::assertStringContainsString(" title='Apply the &lt;filter&gt; &amp; &#039;quote&#039;'>", $tags['go']);
        self::assertStringContainsString(" title='Reset &quot;filter&quot;'>", $tags['clear']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testControlsWithoutATitleCloseTheirTagWithoutAStrayQuote(): void
    {
        $tags = $this->render();
        self::assertStringEndsWith("value='shown plain_go'>", $tags['plain_go']);
        self::assertStringEndsWith("value='shown plain_clear'>", $tags['plain_clear']);
        foreach ($tags as $tag) {
            $document = new DOMDocument();
            self::assertTrue($document->loadHTML($tag, LIBXML_NOERROR));
            self::assertSame(['type', 'class', 'id', 'value'], array_slice(array_keys(iterator_to_array($document->getElementsByTagName('input')->item(0)->attributes)), 0, 4));
        }
    }
}
