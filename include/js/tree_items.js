/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Progressive enhancement for the Symfony tree items editor. Every operation
 * submits cleanly without JavaScript; this module adds live filtering on the
 * rendered resource panels without inline handlers or hardcoded icon classes.
 */
(function () {
    'use strict';

    const root = document.getElementById('tree-items-editor');
    if (!root) {
        return;
    }

    const bindFilter = (inputId, panelKey) => {
        const input = document.getElementById(inputId);
        const panel = root.querySelector(`[data-available-panel="${panelKey}"]`);
        if (!input || !panel) {
            return;
        }
        input.addEventListener('input', () => {
            const needle = input.value.trim().toLowerCase();
            for (const item of panel.querySelectorAll('li')) {
                const text = (item.querySelector('span')?.textContent || '').toLowerCase();
                item.hidden = needle !== '' && !text.includes(needle);
            }
        });
    };

    bindFilter('sfilter', 'sites');
    bindFilter('hfilter', 'hosts');
    bindFilter('gfilter', 'graphs');
})();
