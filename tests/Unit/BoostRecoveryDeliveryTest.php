<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/BoostRecoveryContract.php';

abstract class BoostRecoveryDeliveryFixture extends BoostRecoveryContract {}

pest()->extend(BoostRecoveryDeliveryFixture::class);

registerBoostRecoveryContract();
