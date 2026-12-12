<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\UtilityExtensions;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\ReadModel\TechnicalSupportExtensions;
use Kadupul\Platform\Application\ReadModel\UtilityMenuEntry;
use Kadupul\Platform\Application\ReadModel\UtilityMenuSection;
use Kadupul\Platform\Application\ReadModel\UtilityPage;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs the System Utilities plugin hooks in bin/legacy-utilities.php and checks every value it returns. */
#[AsAlias(UtilityExtensions::class)]
final readonly class LegacyUtilityExtensions implements UtilityExtensions
{
    private const string WORKER = 'legacy-utilities.php';
    private const int TEXT_LIMIT = 65536;

    public function __construct(private BrowserWorkerRunner $runner, private InstallationConfiguration $configuration) {}

    public function page(int $actorId, string $action): UtilityPage
    {
        // A utilities_action plugin reads its own request variables, as on utilities.php.
        $result = $this->run(['mode' => 'page', 'action' => $action], $actorId, true);
        $policies = self::policies($result['policies'] ?? null);
        if (array_key_exists('document', $result)) {
            return new UtilityPage(self::fragment($result['document']), policies: $policies);
        }
        if (!is_array($result['sections'] ?? null) || !array_is_list($result['sections']) || !is_array($result['messages'] ?? null) || !array_is_list($result['messages'])) {
            throw new \RuntimeException('Invalid System Utilities menu.');
        }
        $base = $this->configuration->urlPath();
        $sections = [];
        foreach ($result['sections'] as $section) {
            if (!is_array($section) || !is_array($section['entries'] ?? null) || !array_is_list($section['entries']) || $section['entries'] === []) {
                throw new \RuntimeException('Invalid System Utilities menu.');
            }
            $entries = [];
            foreach ($section['entries'] as $entry) {
                $entries[] = self::entry($entry, $base);
            }
            $sections[] = new UtilityMenuSection(self::text($section['header'] ?? null), $entries);
        }
        $messages = [];
        foreach ($result['messages'] as $message) {
            if (!is_array($message) || !is_bool($message['error'] ?? null)) {
                throw new \RuntimeException('Invalid System Utilities message.');
            }
            $messages[] = ['text' => self::text($message['text'] ?? null), 'error' => $message['error']];
        }
        $csrf = $result['csrf'] ?? null;
        if (!is_array($csrf) || !is_string($csrf['name'] ?? null) || !is_string($csrf['token'] ?? null)
            || preg_match('/\A[A-Za-z0-9_]{1,64}\z/D', $csrf['name']) !== 1
            || preg_match('/\A[\x21-\x7e]{1,1024}\z/D', $csrf['token']) !== 1) {
            throw new \RuntimeException('Invalid System Utilities form token.');
        }
        // CactiSecureHeaders::getNonce(): 18 bytes, base64url without padding.
        $nonce = $result['nonce'] ?? null;
        if (!is_string($nonce) || preg_match('/\A[A-Za-z0-9_-]{24}\z/D', $nonce) !== 1) {
            throw new \RuntimeException('Invalid System Utilities script nonce.');
        }

        return new UtilityPage(
            null,
            self::text($result['heading'] ?? null),
            $sections,
            $messages,
            self::fragment($result['before'] ?? null),
            self::fragment($result['after'] ?? null),
            $csrf['name'],
            $csrf['token'],
            $policies,
            $nonce,
        );
    }

    public function technicalSupport(int $actorId, string $tab): TechnicalSupportExtensions
    {
        $result = $this->run(['mode' => 'tech', 'tab' => $tab], $actorId);

        return new TechnicalSupportExtensions(self::fragment($result['tabs'] ?? null), self::fragment($result['version'] ?? null), self::policies($result['policies'] ?? null));
    }

    public function deviceSuggestions(int $actorId, string $term, bool $includeAny): array
    {
        $result = $this->run(['mode' => 'hosts', 'term' => $term, 'any' => $includeAny], $actorId);
        if (!is_array($result['hosts'] ?? null) || !array_is_list($result['hosts'])) {
            throw new \RuntimeException('Invalid device suggestions.');
        }
        $hosts = [];
        foreach ($result['hosts'] as $host) {
            if (!is_array($host) || !(is_int($host['id'] ?? null) || is_string($host['id'] ?? null))) {
                throw new \RuntimeException('Invalid device suggestions.');
            }
            // get_allowed_ajax_hosts() HTML-escaped label and value itself; they, and the id's JSON type, stay as it sent them.
            $hosts[] = ['label' => self::text($host['label'] ?? null), 'value' => self::text($host['value'] ?? null), 'id' => $host['id']];
        }

        return $hosts;
    }

    /**
     * The page a link in the menu leads to: a path below the installation
     * root for a relative link, a root-relative path, or an http(s) URL.
     * Anything else, such as another scheme or a network-path reference, has
     * no destination. The second value says whether the link stays below the
     * installation path, which decides whether a POST form may carry its token.
     *
     * @return array{?string, bool}
     */
    public static function destination(string $link, string $base): array
    {
        if ($link === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $link) === 1 || str_starts_with($link, '//')) {
            return [null, false];
        }
        if (preg_match('~\A[a-z][a-z0-9+.-]*:~i', $link) === 1) {
            return preg_match('~\Ahttps?://[^/?#]~i', $link) === 1 ? [$link, false] : [null, false];
        }
        if (!str_starts_with($link, '/')) {
            return [$base . '/' . $link, true];
        }

        // Another application on this host shares the origin but not the installation.
        return [$link, str_starts_with($link, $base . '/')];
    }

    /** Whether a link leads to utilities.php or its compatibility route, however its path is spelled. */
    private static function isLegacyEntry(string $href, string $base): bool
    {
        $path = parse_url($href, PHP_URL_PATH);
        if (!is_string($path)) {
            return false;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);

        return in_array($path, [$base . '/utilities.php', $base . '/app.php/utilities/legacy'], true);
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function run(array $entry, int $actorId, bool $forwardRequest = false): array
    {
        try {
            return $this->runner->run(self::WORKER, ['page_path' => $this->configuration->urlPath() . '/utilities.php'] + $entry, $actorId, 60.0, $forwardRequest);
        } catch (BrowserWorkerDenied) {
            throw new RrdCheckAccessDenied(false);
        }
    }

    private static function entry(mixed $entry, string $base): UtilityMenuEntry
    {
        if (!is_array($entry) || !is_bool($entry['post'] ?? null) || !is_string($entry['link'] ?? null) || strlen($entry['link']) > 4096) {
            throw new \RuntimeException('Invalid System Utilities menu entry.');
        }
        [$href, $local] = self::destination($entry['link'], $base);
        // Only the maintenance links the worker wrote resolve to a Symfony form.
        $operation = $entry['post'] ? UtilityOperation::fromLink($entry['link']) : null;
        // The legacy route refuses every POST with 409, so a plugin's POST entry
        // aimed at utilities.php would be a button that always fails: show its title only.
        if ($entry['post'] && $operation === null && $href !== null && self::isLegacyEntry($href, $base)) {
            $local = false;
        }

        return new UtilityMenuEntry(
            self::text($entry['title'] ?? null),
            self::text($entry['description'] ?? null),
            $href,
            $entry['post'],
            $operation,
            self::text($entry['note'] ?? null),
            self::text($entry['note_class'] ?? null),
            $local,
        );
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > self::TEXT_LIMIT) {
            throw new \RuntimeException('Invalid System Utilities text.');
        }

        return $value;
    }

    private static function fragment(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > UtilityFragments::LIMIT * 2) {
            throw new \RuntimeException('Invalid System Utilities plugin output.');
        }

        return $value;
    }

    /** @return array<string, string> */
    private static function policies(mixed $policies): array
    {
        if (!is_array($policies) || $policies === []) {
            throw new \RuntimeException('Invalid System Utilities security policy.');
        }
        foreach ($policies as $name => $value) {
            if (!in_array($name, ['Content-Security-Policy', 'Content-Security-Policy-Report-Only'], true)
                || !is_string($value) || strlen($value) > 16384 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new \RuntimeException('Invalid System Utilities security policy.');
            }
        }

        /** @var array<string, string> $policies */
        return $policies;
    }
}
