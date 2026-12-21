/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

document.addEventListener('DOMContentLoaded', () => {
    const frame = document.getElementById('profile-plugin-tab');
    if (frame) {
        const fit = () => {
            const content = frame.contentDocument?.body;
            if (content) {
                frame.style.height = `${content.scrollHeight}px`;
            }
        };
        const watch = () => {
            fit();
            new ResizeObserver(fit).observe(frame.contentDocument.body);
        };
        frame.style.border = '0';
        frame.addEventListener('load', watch);
        if (frame.contentDocument?.readyState === 'complete') {
            watch();
        }
    }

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
