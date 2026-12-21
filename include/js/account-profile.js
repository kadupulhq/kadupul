/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

document.addEventListener('DOMContentLoaded', () => {
    const frame = document.getElementById('profile-plugin-tab');
    if (frame) {
        const watch = () => {
            const tab = frame.contentDocument;
            const root = tab.documentElement;
            // Themes give the page a fixed size and no overflow, and Midwinter hides it until its own script
            // runs, which this frame does not load. The tab's height has to follow its content.
            root.style.overflow = 'auto';
            tab.body.style.overflow = 'visible';
            tab.body.style.opacity = '1';
            for (const element of [root, tab.body]) {
                element.style.minHeight = '0';
                element.style.setProperty('height', 'auto', 'important');
                element.style.setProperty('width', 'auto', 'important');
            }
            // Content sized in vh grows with the frame, so the frame stops at a limit and scrolls beyond it.
            const fit = () => {
                const scrollbar = tab.defaultView.innerHeight - root.clientHeight;
                frame.style.height = `${Math.min(Math.ceil(root.getBoundingClientRect().height) + scrollbar, 5000)}px`;
            };
            // A form without an action submits to its document, which in this frame has no address of its own.
            const address = () => {
                for (const form of tab.getElementsByTagName('form')) {
                    if (!Element.prototype.getAttribute.call(form, 'action')) {
                        Element.prototype.setAttribute.call(form, 'action', window.location.href);
                    }
                }
            };
            fit();
            address();
            new ResizeObserver(fit).observe(root);
            new MutationObserver(address).observe(root, { childList: true, subtree: true });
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
