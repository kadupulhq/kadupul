<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\TestCase;

/**
 * Button and submit controls in a CactiTableFilter row take their tooltip from
 * the row's 'title' entry. The rows are arrays, but the renderer read the title
 * as an object property, so no tooltip was printed, and it always closed the tag
 * with a stray quote ("value='x''>").
 */
final class FilterButtonMarkupTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    /** @return array<string, string> the input tag text by element id */
    private function render(): array
    {
        $root = dirname(__DIR__, 4);
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $dir = realpath(sys_get_temp_dir()) . '/html-filter-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $process = proc_open(
            [PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/html-filter-buttons.php', $root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['HTML_FILTER_COVERAGE_DIRECTORY' => $coverage === null ? '' : $dir]),
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        try {
            self::assertSame(0, $status, $error . $output);
            if ($coverage !== null) {
                $reports = glob($dir . '/*.coverage');
                self::assertCount(1, $reports);
                $coverage->merge(unserialize(file_get_contents($reports[0])));
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        $html = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['html'];
        self::assertSame(4, preg_match_all('/<input type=\'(?:button|submit)\'[^>]*>/', $html, $tags));
        $byId = [];
        foreach ($tags[0] as $tag) {
            self::assertSame(1, preg_match("/ id='([a-z_]+)'/", $tag, $id));
            $byId[$id[1]] = $tag;
        }

        return $byId;
    }

    public function testControlsWithATitleCarryItAsAnEscapedAttribute(): void
    {
        $tags = $this->render();
        self::assertStringContainsString(" title='Apply the &lt;filter&gt; &amp; &#039;quote&#039;'>", $tags['go']);
        self::assertStringContainsString(" title='Reset &quot;filter&quot;'>", $tags['clear']);
    }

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
