<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTemplateDetails;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\CollectionView;
use Kadupul\Navigation\Contract\ConfigurationView;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Contract\OperationalView;
use Kadupul\Navigation\Contract\QueueInspectionView;
use Kadupul\Navigation\Contract\ReferenceView;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Contract\TemplateView;
use Kadupul\Navigation\Contract\UsageView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalCollectionDetails;
use Kadupul\Navigation\Infrastructure\Persistence\DbalConfigurationDetails;
use Kadupul\Navigation\Infrastructure\Persistence\DbalFunctionReferences;
use Kadupul\Navigation\Infrastructure\Persistence\DbalGraphPresentation;
use Kadupul\Navigation\Infrastructure\Persistence\DbalOperationalStatus;
use Kadupul\Navigation\Infrastructure\Persistence\DbalQueueInspection;
use Kadupul\Navigation\Infrastructure\Persistence\DbalReferenceDetails;
use Kadupul\Navigation\Infrastructure\Persistence\DbalReportPluginDetails;
use Kadupul\Navigation\Infrastructure\Persistence\DbalTemplateDependencies;
use Kadupul\Navigation\Infrastructure\Persistence\DbalUsageDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each management reader refuses a sort its view does not offer before it touches the database. */
final class DetailsGuardTest extends TestCase
{
    /** @return iterable<string, array{class-string, \BackedEnum}> */
    public static function readers(): iterable
    {
        yield 'templates' => [DbalTemplateDetails::class, TemplateView::DataSettings];
        yield 'collections' => [DbalCollectionDetails::class, CollectionView::CollectorSites];
        yield 'configuration' => [DbalConfigurationDetails::class, ConfigurationView::cases()[0]];
        yield 'function references' => [DbalFunctionReferences::class, FunctionReferenceView::GraphCdefs];
        yield 'graph presentation' => [DbalGraphPresentation::class, GraphPresentationView::cases()[0]];
        yield 'operational status' => [DbalOperationalStatus::class, OperationalView::cases()[0]];
        yield 'queue inspection' => [DbalQueueInspection::class, QueueInspectionView::cases()[0]];
        yield 'references' => [DbalReferenceDetails::class, ReferenceView::cases()[0]];
        yield 'report and plugin' => [DbalReportPluginDetails::class, ReportPluginView::cases()[0]];
        yield 'template dependencies' => [DbalTemplateDependencies::class, TemplateDependencyView::DeviceAutomation];
        yield 'usage' => [DbalUsageDetails::class, UsageView::cases()[0]];
    }

    /** @param class-string $reader */
    #[DataProvider('readers')]
    public function testAnUnofferedSortIsRefusedBeforeAnyQuery(string $reader, \BackedEnum $view): void
    {
        $database = $this->createMock(Connection::class);
        $database->expects(self::never())->method(self::anything());
        $filters = ListFilters::fromColumns(['unoffered' => 'Unoffered'], [], 'unoffered');
        $arguments = $reader === DbalReportPluginDetails::class ? [$view, $filters, 4, 1] : [$view, $filters, 4];

        $this->expectException(\InvalidArgumentException::class);
        $details = new $reader($database);
        $details->read(...$arguments); // @phpstan-ignore method.notFound
    }

    public function testAnUnknownViewerIsRefusedByTheReportReaderBeforeAnyQuery(): void
    {
        $database = $this->createMock(Connection::class);
        $database->expects(self::never())->method(self::anything());
        $view = ReportPluginView::cases()[0];

        $this->expectException(\InvalidArgumentException::class);
        (new DbalReportPluginDetails($database))->read($view, ListFilters::fromColumns($view->columns(), []), 4, 0);
    }
}
