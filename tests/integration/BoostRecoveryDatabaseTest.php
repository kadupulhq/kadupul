<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/BoostRecoveryContract.php';

abstract class BoostRecoveryDatabaseFixture extends BoostRecoveryContract
{
    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
    }

    protected function useMysql(): bool
    {
        return true;
    }
}

pest()->extend(BoostRecoveryDatabaseFixture::class);

registerBoostRecoveryContract();
