<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace FilterLabelFixture;

// Preserve each original finding and compare the same control with its new page-size caption.
function currentCaption(array $finding): array {
	if (!str_contains($finding['after'], "<label for='rows'>")) {
		return $finding;
	}

	foreach (array('before', 'after') as $key) {
		$finding[$key] = preg_replace("/__\('([^']+)'\)/", "__('Rows')", $finding[$key], 1);
	}
	$finding['label'] = 'Rows';

	return $finding;
}
