<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 2) . '/Helpers/GraphItemOrderingContract.php';

abstract class ThemeOrderingCoverageFixture extends GraphItemOrderingContract {}

pest()->extend(ThemeOrderingCoverageFixture::class);

registerGraphItemOrderingContract();
