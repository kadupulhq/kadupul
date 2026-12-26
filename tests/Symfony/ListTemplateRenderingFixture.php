<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\GraphDefinition\Domain\VdefListCriteria;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Domain\PaletteColorPage;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/**
 * The list macros must not change what the palette and VDEF lists submit or
 * link to. Each case is compared with HTML captured from the templates before
 * they used templates/_list.html.twig. Class attributes are dropped before the
 * comparison because the macros add the legacy theme hooks.
 */
abstract class ListTemplateRenderingFixture extends TestCase
{
    protected const string GOLDEN_DIR = __DIR__ . '/Fixtures/list-rendering';

    /** @return array<string, array{string, string, \Closure(): array<string, mixed>}> */
    public static function cases(): array
    {
        $palette = static function (array $query, array $colors, int $total, bool $deleted = false): \Closure {
            return static function () use ($query, $colors, $total, $deleted): array {
                $filters = PaletteColorFilters::fromQuery($query, 30);

                return [
                    'page' => new PaletteColorPage($colors, $total, $filters),
                    'filters' => $filters->query(), 'defaultRows' => 30, 'saved' => false, 'deleted' => $deleted,
                ];
            };
        };
        $vdefs = static function (VdefListCriteria $criteria, array $rows, int $page, int $pages): \Closure {
            return static fn(): array => ['rows' => $rows, 'total' => count($rows), 'page' => $page, 'pages' => $pages, 'criteria' => $criteria];
        };
        $hostile = 'x" onmouseover="alert(1)<script>';

        return [
            'palette default' => ['palette-default', 'graphing/palette_colors.html.twig', $palette(
                [],
                [new PaletteColor(1, 'Red', 'ff0000', false), new PaletteColor(2, '', '00ff00', true), new PaletteColor(3, 'Used', '0000ff', false, 2)],
                3,
            )],
            'palette sorted by hex descending, page 2' => ['palette-sorted-page-2', 'graphing/palette_colors.html.twig', $palette(
                ['filter' => $hostile, 'rows' => '2', 'page' => '2', 'sort_column' => 'hex', 'sort_direction' => 'DESC', 'has_graphs' => 'true', 'named' => 'false'],
                [new PaletteColor(4, $hostile, 'abcdef', false), new PaletteColor(5, 'Blue', '0000ff', false)],
                7,
                true,
            )],
            'palette empty' => ['palette-empty', 'graphing/palette_colors.html.twig', $palette(['sort_column' => 'graphs', 'sort_direction' => 'ASC'], [], 0)],
            'vdefs first page' => ['vdefs-first-page', 'graph_definition/vdefs.html.twig', $vdefs(
                new VdefListCriteria($hostile, 1, 50, 'graphs', 'desc', true),
                [['id' => 1, 'name' => 'Maximum', 'inUse' => true, 'graphs' => 3, 'templates' => 1, 'referencingVdefs' => 0],
                    ['id' => 2, 'name' => $hostile, 'inUse' => false, 'graphs' => 0, 'templates' => 0, 'referencingVdefs' => 0]],
                1,
                3,
            )],
            'vdefs middle page' => ['vdefs-middle-page', 'graph_definition/vdefs.html.twig', $vdefs(
                new VdefListCriteria('', 2, 30, 'name', 'asc', false),
                [['id' => 9, 'name' => 'Average', 'inUse' => false, 'graphs' => 0, 'templates' => 2, 'referencingVdefs' => 1]],
                2,
                3,
            )],
            'vdefs empty' => ['vdefs-empty', 'graph_definition/vdefs.html.twig', $vdefs(new VdefListCriteria(), [], 1, 1)],
        ];
    }

    /** @param array<string, mixed> $context */
    public static function render(string $template, array $context): string
    {
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $container->set(ConsoleAccess::class, new class implements ConsoleAccess {
                public function consoleActor(): ?\Kadupul\IdentityAccess\Contract\Actor
                {
                    return null;
                }

                public function canManageDevices(\Kadupul\IdentityAccess\Contract\Actor $actor): bool
                {
                    return false;
                }
            });
            $container->set(AuthenticatedAccess::class, new class implements AuthenticatedAccess {
                public function authenticatedActor(): ?\Kadupul\IdentityAccess\Contract\Actor
                {
                    return null;
                }
            });
            $pdo = new \PDO('sqlite::memory:');
            $container->set(DatabaseConnection::class, new class ($pdo) implements DatabaseConnection {
                public function __construct(private \PDO $pdo) {}

                public function get(): \PDO
                {
                    return $this->pdo;
                }
            });

            // A closure builds a value that needs the booted container, such as a form view.
            $context = array_map(static fn(mixed $value): mixed => $value instanceof \Closure ? $value($container) : $value, $context);

            return $container->get('twig')->render($template, $context);
        } finally {
            $kernel->shutdown();
        }
    }

    /** The <main> element with class attributes removed and whitespace between tags collapsed. */
    public static function listRegion(string $html): string
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
        $main = $document->getElementsByTagName('main')->item(0);
        self::assertNotNull($main);
        foreach ((new \DOMXPath($document))->query('.//*[@class]', $main) as $element) {
            $element->removeAttribute('class');
        }
        $markup = (string) $document->saveHTML($main);
        $markup = preg_replace('/>\s+</', '><', $markup);

        return trim((string) preg_replace('/\s+/', ' ', $markup)) . "\n";
    }
}
