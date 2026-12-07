/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Report details and report item forms. Every field is also submitted and
 * validated without this script; it only hides fields the chosen type does
 * not use and fills the device, graph template and graph pickers.
 */

const details = document.getElementById('report-details');
if (details) {
    // Custom format HTML replaces the font size and alignment defaults.
    const cformat = document.getElementById('report_cformat');
    const toggleFormat = () => {
        const custom = cformat !== null && cformat.checked;
        for (const [id, shown] of [['report_font_size', !custom], ['report_alignment', !custom], ['report_format_file', custom]]) {
            const field = document.getElementById(id);
            const row = field ? field.closest('div') : null;
            if (row) {
                row.hidden = !shown;
            }
        }
    };
    if (cformat) {
        cformat.addEventListener('change', toggleFormat);
    }
    toggleFormat();
}

const item = document.getElementById('report-item');
if (item) {
    const css = item.dataset.css === '1';
    // Fields shown for each item type: 1 graph, 2 text, 3 tree, 4 horizontal rule, 5 device.
    const visible = {
        1: ['align', 'site_id', 'host_template_id', 'host_id', 'graph_template_id', 'local_graph_id', 'timespan'],
        2: ['align', 'item_text', ...(css ? [] : ['font_size'])],
        3: ['align', 'tree_id', 'branch_id', 'tree_cascade', 'graph_name_regexp', 'timespan', ...(css ? [] : ['font_size'])],
        4: [],
        5: ['align', 'graph_name_regexp', 'site_id', 'host_template_id', 'host_id', 'graph_template_id', 'timespan'],
    };
    const fields = ['align', 'tree_id', 'branch_id', 'tree_cascade', 'graph_name_regexp', 'site_id', 'host_template_id', 'host_id', 'graph_template_id', 'local_graph_id', 'timespan', 'item_text', 'font_size'];
    const type = document.getElementById('report_item_item_type');
    const row = name => {
        const picker = item.querySelector(`[data-picker="${name}"]`);
        if (picker) {
            return picker;
        }
        const field = document.getElementById(`report_item_${name}`);
        return field ? field.closest('div') : null;
    };
    const toggleType = () => {
        const shown = visible[type.value] || [];
        for (const name of fields) {
            const element = row(name);
            if (element) {
                element.hidden = !shown.includes(name);
            }
        }
    };
    type.addEventListener('change', toggleType);
    toggleType();

    // A new tree reloads the page so the server lists that tree's branches.
    const tree = document.getElementById('report_item_tree_id');
    if (tree) {
        tree.addEventListener('change', () => {
            // The current address keeps the front controller and any installation prefix.
            const target = new URL(window.location.href);
            target.searchParams.set('tree_id', tree.value);
            window.location.assign(target);
        });
    }

    const value = id => {
        const element = document.getElementById(`report_item_${id}`);
        return element ? element.value : '0';
    };
    for (const picker of item.querySelectorAll('[data-picker]')) {
        const search = picker.querySelector('input[type="search"]');
        const list = picker.querySelector('datalist');
        const hidden = document.getElementById(`report_item_${picker.dataset.picker}`);
        let choices = [];
        let pending = null;
        const load = async () => {
            const target = new URL(item.dataset.options.replace(/hosts$/, picker.dataset.kind), window.location.origin);
            target.searchParams.set('term', search.value === search.defaultValue ? '' : search.value);
            for (const filter of ['site_id', 'host_id', 'host_template_id', 'graph_template_id']) {
                if (filter !== picker.dataset.picker) {
                    target.searchParams.set(filter, value(filter));
                }
            }
            const response = await fetch(target, {credentials: 'same-origin', headers: {Accept: 'application/json'}});
            if (!response.ok) {
                return;
            }
            choices = await response.json();
            list.replaceChildren(...choices.map(choice => {
                const option = document.createElement('option');
                option.value = choice.label;
                return option;
            }));
        };
        search.addEventListener('focus', load);
        search.addEventListener('input', () => {
            window.clearTimeout(pending);
            pending = window.setTimeout(load, 250);
            const match = choices.find(choice => choice.label === search.value);
            if (match) {
                hidden.value = String(match.id);
            }
        });
    }
}
