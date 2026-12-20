/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
(function () {
    'use strict';

    if (typeof document === 'undefined') {
        return;
    }
    var warning = document.getElementById('custom-data-warning');
    if (!warning) {
        return;
    }
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target instanceof HTMLInputElement && target.hasAttribute('data-custom-override') && !target.checked) {
            warning.hidden = false;
        }
    });
})();
