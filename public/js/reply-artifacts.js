/*
 * Renders assistant replies as interactive cards in the AI workspace.
 * All data comes from MCP tools, so it is inserted with textContent only.
 */
(function () {
    'use strict';

    var PAGE = 8;
    var send = function () {};

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        return node;
    }

    function add(parent) {
        for (var i = 1; i < arguments.length; i++) {
            if (arguments[i]) { parent.appendChild(arguments[i]); }
        }
        return parent;
    }

    function icon(name) {
        var node = el('i', 'bi bi-' + String(name || 'grid-1x2').replace(/[^a-z0-9-]/g, ''));
        node.setAttribute('aria-hidden', 'true');
        return node;
    }

    function button(className, label, iconName, onClick, iconOnly) {
        var node = el('button', className);
        node.type = 'button';
        if (iconName) { node.appendChild(icon(iconName)); }
        if (iconOnly) {
            node.setAttribute('aria-label', label);
            node.title = label;
        } else {
            node.appendChild(el('span', '', label));
        }
        node.addEventListener('click', onClick);
        return node;
    }

    function safeUrl(url) {
        return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null;
    }

    function badge(status) {
        return status ? el('span', 'art-badge tone-' + status.tone, status.label) : null;
    }

    function flash(node, name) {
        var glyph = node.querySelector('i');
        glyph.className = 'bi bi-check2';
        setTimeout(function () { glyph.className = 'bi bi-' + name; }, 1400);
    }

    function copy(text, node) {
        var done = function () { flash(node, 'clipboard'); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () {});
            return;
        }
        var area = el('textarea', 'visually-hidden');
        area.value = text;
        document.body.appendChild(area);
        area.select();
        try { document.execCommand('copy'); done(); } catch (error) { /* clipboard unavailable */ }
        area.remove();
    }

    function csvCell(value) {
        var text = String(value == null ? '' : value);
        // Stop spreadsheet apps from running cell text as a formula.
        if (/^[=+\-@\t\r]/.test(text) && !/^-?[\d,.]+$/.test(text)) { text = "'" + text; }
        return '"' + text.replace(/"/g, '""') + '"';
    }

    function downloadCsv(data) {
        var head = ['Name', 'Reference'];
        if (data.has_status) { head.push('Status'); }
        data.columns.forEach(function (column) { head.push(column.label); });
        var lines = [head.map(csvCell).join(',')];
        data.rows.forEach(function (row) {
            var line = [row.label, row.meta];
            if (data.has_status) { line.push(row.status ? row.status.label : ''); }
            row.cells.forEach(function (cell) { line.push(cell.text); });
            lines.push(line.map(csvCell).join(','));
        });
        var link = el('a');
        link.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
        link.download = (String(data.title || 'export').toLowerCase().replace(/[^a-z0-9]+/g, '-') || 'export') + '.csv';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
    }

    /* Full-screen view. The same card moves into a dialog and back. */
    function expand(card) {
        var slot = el('div');
        slot.style.height = card.offsetHeight + 'px';
        var dialog = el('dialog', 'art-dialog');
        dialog.setAttribute('aria-label', 'Expanded reply');
        card.parentNode.insertBefore(slot, card);
        card.classList.add('is-expanded');
        dialog.appendChild(card);
        document.body.appendChild(dialog);
        dialog.addEventListener('close', function () {
            card.classList.remove('is-expanded');
            if (slot.parentNode) { slot.parentNode.replaceChild(card, slot); }
            dialog.remove();
        });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
        dialog.showModal();
    }

    function ask(prompt) {
        var open = document.querySelector('dialog.art-dialog[open]');
        if (open) { open.close(); }
        send(prompt);
    }

    function shell(data, context, extraTools) {
        var card = el('section', 'art art-kind-' + data.type);
        var head = el('header', 'art-head');
        var glyph = add(el('span', 'art-icon'), icon(data.icon));
        var titles = el('div', 'art-titles');
        if (data.eyebrow) { titles.appendChild(el('div', 'art-eyebrow', data.eyebrow)); }
        var line = add(el('div', 'art-title-line'), el('h3', 'art-title', data.title), badge(data.status));
        if (data.type === 'table') { line.appendChild(el('span', 'art-count', Number(data.total).toLocaleString())); }
        titles.appendChild(line);
        if (data.subtitle) { titles.appendChild(el('div', 'art-sub', data.subtitle)); }
        if (data.meta) { titles.appendChild(el('div', 'art-meta', data.meta)); }

        var tools = el('div', 'art-tools');
        (extraTools || []).forEach(function (tool) { tools.appendChild(tool); });
        if (context.text) {
            var copyBtn = button('art-tool', 'Copy', 'clipboard', function () { copy(context.text, copyBtn); }, true);
            tools.appendChild(copyBtn);
        }
        if (data.type !== 'empty') {
            var grow = button('art-tool art-grow', 'Expand', 'arrows-angle-expand', function () {
                var dialog = card.closest('dialog');
                if (dialog) { dialog.close(); } else { expand(card); }
                var open = card.classList.contains('is-expanded');
                grow.querySelector('i').className = 'bi bi-' + (open ? 'x-lg' : 'arrows-angle-expand');
                grow.setAttribute('aria-label', open ? 'Close' : 'Expand');
                grow.title = open ? 'Close' : 'Expand';
                if (dialog === null && card.closest('dialog')) {
                    card.closest('dialog').addEventListener('close', function () {
                        grow.querySelector('i').className = 'bi bi-arrows-angle-expand';
                        grow.setAttribute('aria-label', 'Expand');
                        grow.title = 'Expand';
                    });
                }
            }, true);
            tools.appendChild(grow);
        }
        var body = el('div', 'art-body');
        add(card, add(head, glyph, titles, tools), body);
        return { card: card, body: body };
    }

    function chips(items) {
        if (!items || !items.length) { return null; }
        var row = el('div', 'art-chips');
        items.forEach(function (item) {
            row.appendChild(button('art-chip', item.label, 'arrow-return-right', function () { ask(item.prompt); }));
        });
        return row;
    }

    function metrics(items) {
        if (!items || !items.length) { return null; }
        var grid = el('div', 'art-metrics');
        items.forEach(function (item) {
            grid.appendChild(add(el('div', 'art-metric tone-' + item.tone), el('span', '', item.label), el('strong', '', item.value)));
        });
        return grid;
    }

    function fields(items, limit) {
        if (!items || !items.length) { return null; }
        var wrap = el('div');
        var list = el('dl', 'art-fields');
        var max = limit || 8;
        var extra = [];
        items.forEach(function (item, index) {
            var cell = add(el('div', 'art-field'), el('dt', '', item.label), el('dd', '', item.value));
            if (index >= max && items.length > max + 2) { cell.hidden = true; extra.push(cell); }
            list.appendChild(cell);
        });
        wrap.appendChild(list);
        if (extra.length) {
            var more = button('art-more', 'Show ' + extra.length + ' more', 'chevron-down', function () {
                var hide = !extra[0].hidden;
                extra.forEach(function (cell) { cell.hidden = hide; });
                more.querySelector('span').textContent = hide ? 'Show ' + extra.length + ' more' : 'Show less';
                more.querySelector('i').className = 'bi bi-chevron-' + (hide ? 'down' : 'up');
            });
            wrap.appendChild(more);
        }
        return wrap;
    }

    function prose(item) {
        var block = el('div', 'art-prose');
        var text = el('p', '', item.value);
        add(block, el('h4', 'art-label', item.label), text);
        if (item.value.length > 260) {
            text.classList.add('is-clamped');
            var toggle = button('art-link-btn', 'Read more', null, function () {
                var clamped = text.classList.toggle('is-clamped');
                toggle.querySelector('span').textContent = clamped ? 'Read more' : 'Show less';
            });
            block.appendChild(toggle);
        }
        return block;
    }

    function tags(items) {
        if (!items || !items.length) { return null; }
        var row = el('div', 'art-tags');
        items.forEach(function (tag) { row.appendChild(el('span', 'art-tag', tag)); });
        return row;
    }

    function links(items) {
        if (!items || !items.length) { return null; }
        var row = el('div', 'art-chips');
        items.forEach(function (item) {
            var url = safeUrl(item.url);
            if (!url) { return; }
            var link = add(el('a', 'art-chip'), icon('box-arrow-up-right'), el('span', '', item.label));
            link.href = url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            row.appendChild(link);
        });
        return row.childNodes.length ? row : null;
    }

    /* ---------- Table ---------- */
    function table(data, context, nested) {
        var state = { sort: null, dir: 1, query: '', shown: nested ? 5 : PAGE, view: 'table' };
        var key = 'gk-art-view-' + (context.id || '');
        if (!nested) {
            try { state.view = localStorage.getItem(key) || 'table'; } catch (error) { /* private mode */ }
        }
        var host = el('div', 'art-table-host');
        var foot = el('div', 'art-foot');
        var clickable = data.rows.some(function (row) { return !!row.prompt; });

        function visible() {
            var rows = data.rows.filter(function (row) {
                if (!state.query) { return true; }
                var hay = [row.label, row.meta, row.status ? row.status.label : ''].concat(row.cells.map(function (c) { return c.text; })).join(' ').toLowerCase();
                return hay.indexOf(state.query) !== -1;
            });
            if (state.sort === null) { return rows; }
            var value = function (row) {
                if (state.sort === -2) { return row.label.toLowerCase(); }
                if (state.sort === -1) { return row.status ? row.status.label.toLowerCase() : ''; }
                var v = row.cells[state.sort].sort;
                return typeof v === 'number' ? v : String(v).toLowerCase();
            };
            return rows.slice().sort(function (a, b) {
                var x = value(a), y = value(b);
                if (x === y) { return 0; }
                return (x > y ? 1 : -1) * state.dir;
            });
        }

        function heading(label, index, className) {
            var th = el('th', className);
            th.scope = 'col';
            var active = state.sort === index;
            if (active) { th.setAttribute('aria-sort', state.dir === 1 ? 'ascending' : 'descending'); }
            var control = button('art-sort', label, null, function () {
                state.dir = active ? -state.dir : 1;
                state.sort = index;
                draw();
            });
            control.appendChild(icon(active ? (state.dir === 1 ? 'arrow-up' : 'arrow-down') : 'arrow-down-up'));
            return add(th, control);
        }

        function nameCell(row) {
            var name = add(el('div', 'art-name'), el('strong', '', row.label), row.meta ? el('small', '', row.meta) : null);
            name.title = row.label;
            return name;
        }

        function drawTable(rows) {
            var grid = el('table', 'art-table');
            var headRow = el('tr');
            headRow.appendChild(heading('Name', -2, 'grow'));
            if (data.has_status) { headRow.appendChild(heading('Status', -1, 'fit')); }
            data.columns.forEach(function (column, index) {
                headRow.appendChild(heading(column.label, index, (column.numeric ? 'num' : 'fit') + ' col-' + index));
            });
            if (clickable) { headRow.appendChild(add(el('th', 'fit'), el('span', 'visually-hidden', 'Open'))); }
            var body = el('tbody');
            rows.forEach(function (row) {
                var tr = el('tr', row.prompt ? 'is-link' : '');
                tr.appendChild(add(el('td', 'grow'), nameCell(row)));
                if (data.has_status) { tr.appendChild(add(el('td', 'fit'), badge(row.status))); }
                row.cells.forEach(function (cell, index) {
                    var td = el('td', (data.columns[index].numeric ? 'num' : 'fit') + ' col-' + index);
                    td.setAttribute('data-label', data.columns[index].label);
                    var span = el('span', 'art-cell', cell.text || '—');
                    span.title = cell.text;
                    if (!cell.text) { td.classList.add('is-empty'); }
                    tr.appendChild(add(td, span));
                });
                if (clickable) {
                    var action = el('td', 'fit act');
                    if (row.prompt) {
                        action.appendChild(button('art-open', 'Open ' + row.label, 'chevron-right', function (event) { event.stopPropagation(); ask(row.prompt); }, true));
                        tr.addEventListener('click', function () {
                            if (String(window.getSelection()) === '') { ask(row.prompt); }
                        });
                    }
                    tr.appendChild(action);
                }
                body.appendChild(tr);
            });
            return add(grid, add(el('thead'), headRow), body);
        }

        function drawCards(rows) {
            var grid = el('div', 'art-cards');
            rows.forEach(function (row) {
                var card = el(row.prompt ? 'button' : 'div', 'art-mini' + (row.prompt ? ' is-link' : ''));
                if (row.prompt) {
                    card.type = 'button';
                    card.addEventListener('click', function () { ask(row.prompt); });
                }
                add(card, nameCell(row), badge(row.status));
                row.cells.forEach(function (cell, index) {
                    if (cell.text) { card.appendChild(add(el('div', 'art-mini-row'), el('span', '', data.columns[index].label), el('b', '', cell.text))); }
                });
                grid.appendChild(card);
            });
            return grid;
        }

        function draw() {
            var rows = visible();
            var page = rows.slice(0, state.shown);
            host.replaceChildren(page.length ? (state.view === 'cards' ? drawCards(page) : drawTable(page)) : el('p', 'art-none', 'No rows match this filter.'));
            foot.replaceChildren();
            var total = state.query ? rows.length : Math.max(data.total || 0, rows.length);
            if (total > (nested ? 5 : PAGE) || state.query) {
                foot.appendChild(el('span', '', 'Showing ' + page.length + ' of ' + total.toLocaleString()));
            }
            if (rows.length > state.shown) {
                foot.appendChild(button('art-more', 'Show more', 'chevron-down', function () { state.shown += nested ? 10 : 20; draw(); }));
            }
            foot.hidden = !foot.childNodes.length;
        }

        var tools = [];
        var filter = null;
        if (!nested) {
            var toggle = button('art-tool', 'Switch between table and cards', state.view === 'cards' ? 'table' : 'grid', function () {
                state.view = state.view === 'cards' ? 'table' : 'cards';
                toggle.querySelector('i').className = 'bi bi-' + (state.view === 'cards' ? 'table' : 'grid');
                try { localStorage.setItem(key, state.view); } catch (error) { /* private mode */ }
                draw();
            }, true);
            tools.push(toggle, button('art-tool', 'Download CSV', 'download', function () { downloadCsv(data); }, true));
            if (data.rows.length > 5) {
                var input = el('input', 'art-filter-input');
                input.type = 'search';
                input.placeholder = 'Filter results';
                input.setAttribute('aria-label', 'Filter results');
                input.addEventListener('input', function () { state.query = input.value.trim().toLowerCase(); draw(); });
                filter = add(el('label', 'art-filter'), icon('search'), input);
            }
        }
        draw();
        return { host: host, foot: foot, tools: tools, filter: filter };
    }

    /* ---------- Sections ---------- */
    function breakdown(section) {
        var total = section.bars.reduce(function (sum, bar) { return sum + bar.raw; }, 0) || 1;
        var wrap = el('div', 'art-bars');
        section.bars.forEach(function (bar) {
            var fill = el('span', 'art-fill tone-' + bar.tone);
            fill.style.width = Math.max(bar.raw > 0 ? 2 : 0, (bar.raw / total) * 100) + '%';
            wrap.appendChild(add(el('div', 'art-bar'), el('span', 'art-bar-label', bar.label), add(el('span', 'art-track'), fill), el('b', '', bar.value)));
        });
        return wrap;
    }

    function chart(section, context) {
        var wrap = el('div', 'art-chart');
        var key = 'gk-art-tab-' + (context.id || '') + '-' + section.title;
        var current = 0;
        try { current = Math.min(section.series.length - 1, parseInt(localStorage.getItem(key), 10) || 0); } catch (error) { /* private mode */ }
        var tabs = el('div', 'art-tabs');
        tabs.setAttribute('role', 'tablist');
        var plot = el('div', 'art-plot');
        var ns = 'http://www.w3.org/2000/svg';
        function svg(tag, attrs) {
            var node = document.createElementNS(ns, tag);
            Object.keys(attrs).forEach(function (name) { node.setAttribute(name, attrs[name]); });
            return node;
        }
        function draw() {
            Array.prototype.forEach.call(tabs.children, function (tab, index) {
                tab.classList.toggle('active', index === current);
                tab.setAttribute('aria-selected', index === current ? 'true' : 'false');
            });
            var points = section.series[current].points;
            var max = Math.max.apply(null, points), min = Math.min(0, Math.min.apply(null, points));
            var span = (max - min) || 1;
            var coords = points.map(function (p, i) { return [(i / (points.length - 1)) * 600, 150 - ((p - min) / span) * 140]; });
            var path = coords.map(function (c, i) { return (i ? 'L' : 'M') + c[0].toFixed(1) + ' ' + c[1].toFixed(1); }).join(' ');
            var canvas = svg('svg', { viewBox: '0 0 600 160', preserveAspectRatio: 'none', role: 'img', 'aria-label': section.series[current].label + ' trend' });
            canvas.appendChild(svg('path', { d: path + ' L600 160 L0 160 Z', class: 'art-area' }));
            canvas.appendChild(svg('path', { d: path, class: 'art-stroke', 'vector-effect': 'non-scaling-stroke' }));
            plot.replaceChildren(
                add(el('div', 'art-axis'), el('span', '', 'Peak ' + max.toLocaleString()), el('span', '', 'Latest ' + points[points.length - 1].toLocaleString())),
                canvas,
                add(el('div', 'art-axis'), el('span', '', section.labels[0]), el('span', '', section.labels[section.labels.length - 1]))
            );
        }
        if (section.series.length > 1) {
            section.series.forEach(function (series, index) {
                var tab = button('art-tab', series.label, null, function () {
                    current = index;
                    try { localStorage.setItem(key, String(index)); } catch (error) { /* private mode */ }
                    draw();
                });
                tab.setAttribute('role', 'tab');
                tabs.appendChild(tab);
            });
            wrap.appendChild(tabs);
        }
        draw();
        return add(wrap, plot);
    }

    function sections(items, context) {
        if (!items || !items.length) { return null; }
        var wrap = el('div', 'art-sections');
        items.forEach(function (section) {
            var block = el('section', 'art-section art-section-' + section.type);
            var title = add(el('h4', 'art-section-title'), icon(section.icon), el('span', '', section.title));
            if (section.total) { title.appendChild(el('span', 'art-count', section.total)); }
            block.appendChild(title);
            if (section.type === 'metrics') {
                add(block, metrics(section.metrics), fields(section.fields, 6));
            } else if (section.type === 'breakdown') {
                block.appendChild(breakdown(section));
            } else if (section.type === 'chart') {
                block.appendChild(chart(section, context));
            } else if (section.type === 'table') {
                var inner = table(section, context, true);
                block.appendChild(add(el('div', 'art-inset'), inner.host, inner.foot));
            } else if (section.type === 'feed') {
                var list = el('ul', 'art-feed');
                section.items.forEach(function (item) {
                    list.appendChild(add(el('li'), el('span', '', item.text), item.meta ? el('small', '', item.meta) : null));
                });
                block.appendChild(list);
            }
            wrap.appendChild(block);
        });
        return wrap;
    }

    /* ---------- Renderers ---------- */
    var renderers = {
        table: function (data, context) {
            var grid = table(data, context, false);
            var view = shell(data, context, grid.tools);
            if ((data.filters && data.filters.length) || grid.filter) {
                view.body.appendChild(add(el('div', 'art-toolbar'), tags(data.filters), grid.filter));
            }
            add(view.body, grid.host, grid.foot);
            return add(el('div', 'art-stack'), data.lead ? el('p', 'art-lead', data.lead) : null, view.card);
        },
        empty: function (data, context) {
            var view = shell(data, context);
            add(view.body, add(el('div', 'art-empty'), icon('inbox'), el('strong', '', 'No results'), el('span', '', data.text), tags(data.filters)), context.latest ? chips(data.suggestions) : null);
            return view.card;
        },
        record: function (data, context) {
            var view = shell(data, context);
            var image = safeUrl(data.image);
            if (image) {
                var img = el('img', 'art-image');
                img.src = image;
                img.alt = data.title;
                img.loading = 'lazy';
                img.referrerPolicy = 'no-referrer';
                img.addEventListener('error', function () { img.remove(); });
                view.body.appendChild(img);
            }
            add(view.body, metrics(data.metrics));
            (data.texts || []).slice(0, 1).forEach(function (item) { view.body.appendChild(prose(item)); });
            add(view.body, fields(data.fields), tags(data.tags));
            (data.texts || []).slice(1).forEach(function (item) { view.body.appendChild(prose(item)); });
            add(view.body, sections(data.sections, context), links(data.links));
            return add(el('div', 'art-stack'), view.card, context.latest ? chips(data.suggestions) : null);
        },
        dashboard: function (data, context) {
            var view = shell(data, context);
            add(view.body, metrics(data.metrics), fields(data.fields));
            (data.texts || []).forEach(function (item) { view.body.appendChild(prose(item)); });
            add(view.body, tags(data.tags), sections(data.sections, context), links(data.links));
            return view.card;
        },
        notice: function (data, context) {
            var card = el('section', 'art-notice tone-' + data.tone);
            var copyBlock = add(el('div', 'art-notice-copy'), el('strong', '', data.title), el('p', '', data.text), fields(data.fields, 8));
            add(card, icon(data.icon), copyBlock);
            return add(el('div', 'art-stack'), card, context.latest ? chips(data.suggestions) : null);
        },
        choices: function (data, context) {
            var stack = add(el('div', 'art-stack'), el('p', 'art-lead', data.title));
            var active = context.latest && data.open !== false;
            var list = el('div', 'art-choices');
            data.options.forEach(function (option) {
                var item = el(active ? 'button' : 'div', 'art-choice');
                if (active) {
                    item.type = 'button';
                    item.addEventListener('click', function () { ask('#' + option.id); });
                }
                add(item, add(el('span', 'art-name'), el('strong', '', option.label || '#' + option.id), el('small', '', '#' + option.id)), badge(option.status), active ? icon('chevron-right') : null);
                list.appendChild(item);
            });
            stack.appendChild(list);
            if (data.note) { stack.appendChild(el('small', 'art-hint', data.note)); }
            if (data.more && active) { stack.appendChild(el('small', 'art-hint', data.more + ' more not shown. Type a name or ID to pick another.')); }
            return stack;
        },
        question: function (data) {
            return add(el('section', 'art art-question'),
                add(el('header', 'art-head'), add(el('span', 'art-icon'), icon('question-circle')),
                    add(el('div', 'art-titles'), el('div', 'art-eyebrow', 'More details needed'), el('p', 'art-question-text', data.text))),
                el('div', 'art-body'));
        },
        approval: function (data, context) {
            var card = el('section', 'art art-approval');
            var head = add(el('header', 'art-head'), add(el('span', 'art-icon'), icon('shield-check')),
                add(el('div', 'art-titles'), el('div', 'art-eyebrow', 'Approval request'), el('h3', 'art-title', data.title),
                    el('div', 'art-meta', data.risk.label + ' risk')),
                badge(data.state));
            return add(card, head, add(el('div', 'art-body'), el('p', 'art-approval-text', data.text || context.text)));
        }
    };

    window.ReplyArtifacts = {
        onSend: function (handler) { send = handler; },
        /* Returns the element that should hold follow-up forms, or null when the plain reply stays. */
        mount: function (container, data, context) {
            if (!data || !renderers[data.type]) { return null; }
            var node;
            try { node = renderers[data.type](data, context); } catch (error) { return null; }
            var plain = container.querySelector('.message-body');
            if (plain) { plain.hidden = true; }
            if (context.fresh) { node.classList.add('is-new'); }
            container.insertBefore(node, container.firstChild);
            container.classList.add('has-art');
            var bubble = container.closest('.bubble');
            if (bubble) { bubble.classList.add('with-art'); }
            if (data.type === 'approval' || data.type === 'question') { return node.querySelector('.art-body'); }
            if (data.type === 'choices' && !data.note) { return false; }
            return container;
        },
        typing: function (text) {
            var frag = document.createDocumentFragment();
            if (text) {
                frag.appendChild(add(el('article', 'bubble user is-pending'), el('div', 'who', 'You'), add(el('div', 'text'), el('div', 'message-body', text))));
            }
            var dots = add(el('div', 'art-typing'), el('span'), el('span'), el('span'));
            dots.setAttribute('role', 'status');
            dots.setAttribute('aria-label', 'GekkoAi is working');
            frag.appendChild(add(el('article', 'bubble assistant is-pending'), el('div', 'who', 'AI'), add(el('div', 'text'), dots)));
            return frag;
        }
    };
})();
