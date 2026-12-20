/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

document.addEventListener('DOMContentLoaded', () => {
    const button = document.getElementById('clear-private-data');
    const notice = document.getElementById('private-data-cleared');
    if (!button) {
        return;
    }

    button.addEventListener('click', () => {
        try {
            window.localStorage.clear();
            window.sessionStorage.clear();
        } catch {
            // Browser storage may be unavailable in restricted contexts.
        }
        if (notice) {
            notice.hidden = false;
        }
    });
});
