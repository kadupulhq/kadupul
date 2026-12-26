<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AssetManagement;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\AssetManagement\Application\AssetRegistry;
use Kadupul\AssetManagement\Application\Port\AssetAccess;
use Kadupul\AssetManagement\Application\ViewAssets;
use Kadupul\AssetManagement\Domain\AssetError;
use Kadupul\AssetManagement\Domain\AssetFields;
use Kadupul\AssetManagement\Infrastructure\Persistence\DoctrineAssetStore;
use Kadupul\AssetManagement\Infrastructure\Persistence\MonitoringSnapshot;
use Kadupul\IdentityAccess\Contract\Actor;

require_once __DIR__ . '/AssetRegistryFixture.php';

pest()->extend(AssetRegistryFixture::class);

registerAssetRegistryTest();
