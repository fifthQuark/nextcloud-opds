/* global OC, OCP */
(function () {
    'use strict';

    const root = document.getElementById('opds-library');
    if (!root) {
        return;
    }
    const state = OCP.InitialState.loadState('opds', 'library');
    const $ = (id) => document.getElementById(id);
    const content = $('ol-content');
    const dialog = $('ol-dialog');
    const KINDS = {
        author: 'Authors', series: 'Series', subject: 'Genres', publisher: 'Publishers',
        language: 'Languages', year: 'Years', format: 'Formats',
    };
    const FILTERS = ['author', 'series', 'subject', 'publisher', 'language', 'year', 'format', 'rating', 'column', 'value', 'standalone', 'virtual', 'saved', 'category', 'q'];
    const COLUMN = 'column-';
    const SEARCH_KINDS = { virtual: 'Virtual libraries', saved: 'Saved searches', category: 'User categories' };
    const SCOPE_KEY = 'opds-library-scope';
    const extraKinds = new Set();
    let scope = ''; // virtual library that every list is limited to

    let requestId = 0; // newest view; answers for older ones are dropped
    let list = null; // { params, page, pages, grid }
    let shownList = null; // hash of the list behind the dialog
    let languageNames = {};
    const valueLabels = {};
    let notice = ''; // shown once by the next view
    let shelfCache = null; // the shelves, for the page of a book
    let shelvesChanged = false; // a book was put on or taken off a shelf in the dialog

    // -------------------------------------------------------------- helpers

    function el(tag, props, ...children) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(props || {})) {
            if (value === undefined || value === null || value === false) {
                continue;
            }
            if (key === 'class') {
                node.className = value;
            } else if (key.startsWith('on')) {
                node.addEventListener(key.slice(2), value);
            } else if (key in node && key !== 'list' && key !== 'form') {
                node[key] = value;
            } else {
                node.setAttribute(key, value === true ? '' : value);
            }
        }
        for (const child of children.flat()) {
            if (child !== null && child !== undefined && child !== false) {
                node.append(child);
            }
        }
        return node;
    }

    async function api(method, path, body) {
        const headers = { requesttoken: OC.requestToken, Accept: 'application/json' };
        let payload;
        if (body instanceof FormData) {
            payload = body;
        } else if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            payload = JSON.stringify(body);
        }
        const response = await fetch(OC.generateUrl('/apps/opds' + path), { method, headers, body: payload, credentials: 'same-origin' });
        let data = {};
        try {
            data = await response.json();
        } catch (e) {
            // not JSON
        }
        if (!response.ok) {
            throw new Error(data.error || data.message || 'The server answered with error ' + response.status);
        }
        return data;
    }

    function query(params) {
        const q = new URLSearchParams();
        for (const [key, value] of Object.entries(params)) {
            if (value !== '' && value !== undefined && value !== null && value !== false) {
                q.set(key, value);
            }
        }
        const s = q.toString();
        return s ? '?' + s : '';
    }

    function plural(n, one, many) {
        return n + ' ' + (n === 1 ? one : (many || one + 's'));
    }

    function size(bytes) {
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        while (bytes >= 1024 && i < units.length - 1) {
            bytes /= 1024;
            i++;
        }
        return (i > 0 && bytes < 10 ? bytes.toFixed(1) : Math.round(bytes)) + ' ' + units[i];
    }

    function hue(text) {
        let h = 0;
        for (const c of text) {
            h = (h * 31 + c.codePointAt(0)) % 360;
        }
        return h;
    }

    function cover(book, url, lazy) {
        const blank = () => {
            const node = el('span', { class: 'ol-blank', 'aria-hidden': 'true' },
                el('span', { class: 'ol-blank-title' }, book.title),
                el('span', { class: 'ol-blank-author' }, (book.authors || []).join(', ')));
            node.style.setProperty('--ol-hue', hue(book.title));
            return node;
        };
        if (!url) {
            return blank();
        }
        const img = el('img', { alt: '', loading: lazy ? 'lazy' : 'eager', decoding: 'async' });
        img.addEventListener('error', () => img.replaceWith(blank()), { once: true });
        img.src = url;
        return img;
    }

    function seriesText(book) {
        return book.series ? book.series + (book.seriesIndex ? ' ' + String(book.seriesIndex) : '') : '';
    }

    // -------------------------------------------------------------- routing

    function parse() {
        const raw = location.hash.replace(/^#\/?/, '');
        const [view, search] = raw.split('?');
        return { view: view || 'home', params: Object.fromEntries(new URLSearchParams(search || '')) };
    }

    function go(view, params) {
        location.hash = '#/' + view + query(params || {});
    }

    function withoutBook() {
        const r = parse();
        delete r.params.book;
        return '#/' + r.view + query(r.params);
    }

    function route() {
        const { view, params } = parse();
        const bookId = params.book;
        const here = withoutBook();
        if (here !== shownList) {
            shownList = here;
            show(view, params);
        }
        if (bookId) {
            openBook(bookId);
        } else if (dialog.open) {
            dialog.close();
        }
    }

    function openLink(id) {
        const r = parse();
        return '#/' + r.view + query({ ...r.params, book: id });
    }

    function show(view, params) {
        const mine = ++requestId;
        list = null;
        content.replaceChildren();
        $('ol-more').hidden = true;
        $('ol-count').textContent = '';
        message(notice);
        notice = '';
        $('ol-scroll').scrollTop = 0;
        for (const a of root.querySelectorAll('.ol-nav a[data-view]')) {
            const own = view === 'books' ? activeView(params) : view === 'shelf' ? 'shelves' : view;
            a.toggleAttribute('aria-current', a.dataset.view === own);
            if (a.dataset.view === own) {
                a.setAttribute('aria-current', 'page');
            }
        }
        if (document.activeElement !== $('ol-search')) {
            $('ol-search').value = params.q || '';
        }
        drawScopeNote(view);
        if (view === 'shelves' || view === 'shelf') {
            $('ol-sort').hidden = true;
            return view === 'shelves' ? showShelves(mine) : showShelf(Number(params.id), mine);
        }
        const isList = !(view in KINDS);
        $('ol-sort').hidden = !isList;
        if (!isList) {
            return showKind(view, mine, params.parent || '');
        }
        if (view === 'home') {
            return showBooks({ ...params }, params.q ? 'Search results' : 'All books', mine);
        }
        if (view === 'recent') {
            return showBooks({ sort: 'added', order: 'desc', ...params }, 'Recently added', mine);
        }
        if (view === 'books') {
            return showBooks(params, titleOf(params), mine);
        }
        go('home');
    }

    /** Parameters of the list of books with this value */
    function filterFor(kind, value) {
        return kind.startsWith(COLUMN) ? { column: kind.slice(COLUMN.length), value } : { [kind]: value };
    }

    function stars(n) {
        return '★'.repeat(Math.floor(n / 2)) + (n % 2 ? '½' : '');
    }

    function activeView(params) {
        if (params.column) {
            return COLUMN + params.column;
        }
        return Object.keys(KINDS).find((k) => params[k]) || 'home';
    }

    function titleOf(params) {
        if (params.author && params.series) {
            return params.series;
        }
        if (params.language) {
            return languageNames[params.language] || params.language;
        }
        if (params.format) {
            return params.format.toUpperCase();
        }
        if (params.rating) {
            return stars(Number(params.rating));
        }
        if (params.virtual) {
            return params.virtual;
        }
        if (params.saved) {
            return params.saved;
        }
        if (params.category) {
            return params.category;
        }
        if (params.column && params.value) {
            return (KINDS[COLUMN + params.column] || params.column) + ': ' + (valueLabels[params.column + ' ' + params.value] || params.value);
        }
        for (const key of ['author', 'series', 'subject', 'publisher', 'year']) {
            if (params[key]) {
                return params[key];
            }
        }
        return params.q ? 'Search results' : 'Books';
    }

    function message(text, isError) {
        const node = $('ol-message');
        node.textContent = text;
        node.hidden = !text;
        node.classList.toggle('ol-error', Boolean(isError));
    }

    // ---------------------------------------------------------------- lists

    async function showKind(kind, mine, parent) {
        $('ol-title').textContent = parent || KINDS[kind];
        content.setAttribute('aria-busy', 'true');
        let data;
        try {
            // The list of virtual libraries is the same in each of them
            data = await api('GET', '/api/browse/' + kind + query({ scope: kind === 'virtual' ? '' : scope }));
        } catch (e) {
            if (mine === requestId) {
                message(e.message, true);
            }
            return;
        } finally {
            content.removeAttribute('aria-busy');
        }
        if (mine !== requestId) {
            return;
        }
        if (kind === 'language') {
            for (const entry of data.entries) {
                languageNames[entry.value] = entry.label;
            }
        }
        for (const entry of data.entries) {
            if (entry.label !== entry.value) {
                valueLabels[kind.slice(COLUMN.length) + ' ' + entry.value] = entry.label;
            }
        }
        const level = data.nested ? nest(data.entries, parent) : data.entries;
        $('ol-count').textContent = level.length ? String(level.length) : '';
        if (data.entries.length === 0) {
            message('Nothing here yet.');
            return;
        }
        const tiles = el('ul', { class: 'ol-tiles' });
        const filter = el('input', { type: 'search', class: 'ol-filter', placeholder: 'Filter ' + KINDS[kind].toLowerCase(), 'aria-label': 'Filter ' + KINDS[kind].toLowerCase() });
        const draw = () => {
            const word = filter.value.trim().toLocaleLowerCase();
            // Searching looks through all levels
            const found = word ? data.entries.filter((e) => e.label.toLocaleLowerCase().includes(word)) : level;
            let shown = 0;
            const more = () => {
                const next = found.slice(shown, shown + 200);
                shown += next.length;
                tiles.append(...next.map((entry) => tile(entry, entry.problem ? null : entry.children
                    ? '#/' + kind + query({ parent: entry.value }) : '#/books' + query(filterFor(kind, entry.value)))));
                $('ol-more').hidden = shown >= found.length;
            };
            tiles.replaceChildren();
            list = { more };
            more();
            $('ol-count').textContent = String(found.length);
        };
        filter.addEventListener('input', draw);
        if (data.nested && parent) {
            const up = parent.includes('.') ? parent.slice(0, parent.lastIndexOf('.')) : '';
            content.append(el('p', { class: 'ol-crumb' }, 'in ', el('a', { href: '#/' + kind + query({ parent: up }) }, up || KINDS[kind])),
                el('nav', { class: 'ol-chips' }, el('a', { class: 'ol-chip', href: '#/books' + query(filterFor(kind, parent)) }, 'All books in ' + parent)));
        }
        content.append(...(data.entries.length > 20 ? [filter] : []), tiles);
        draw();
    }

    /** One level of a list in which "A.B" is below "A" */
    function nest(entries, parent) {
        const known = new Set(entries.map((e) => e.value));
        const upOf = (value) => {
            const up = value.slice(0, Math.max(0, value.lastIndexOf('.')));
            return known.has(up) ? up : '';
        };
        const children = {};
        for (const e of entries) {
            children[upOf(e.value)] = (children[upOf(e.value)] || 0) + 1;
        }
        return entries.filter((e) => upOf(e.value) === parent)
            .map((e) => ({ ...e, label: parent ? e.value.slice(parent.length + 1) : e.label, children: children[e.value] || 0 }));
    }

    function tile(entry, href) {
        const stack = el('span', { class: 'ol-stack', 'aria-hidden': 'true' });
        for (const url of entry.covers) {
            stack.append(el('img', { src: url, alt: '', loading: 'lazy', decoding: 'async' }));
        }
        if (entry.covers.length === 0) {
            const letter = el('span', { class: 'ol-letter' }, (entry.label.trim()[0] || '?').toLocaleUpperCase());
            letter.style.setProperty('--ol-hue', hue(entry.label));
            stack.append(letter);
        }
        const text = el('span', { class: 'ol-tile-text' },
            el('span', { class: 'ol-tile-name' }, entry.label),
            el('span', { class: 'ol-sub' }, entry.problem ? 'Cannot be shown here. ' + entry.problem + '.' : plural(entry.count, 'book')));
        const title = entry.query ? 'Search: ' + entry.query : null;
        return el('li', null, href ? el('a', { class: 'ol-tile', href, title }, stack, text)
            : el('div', { class: 'ol-tile ol-tile-off', title }, stack, text));
    }

    async function showBooks(params, title, mine) {
        $('ol-title').textContent = title;
        const filters = {};
        for (const key of FILTERS) {
            if (params[key]) {
                filters[key] = params[key];
            }
        }
        if (params.author) {
            await showAuthorSeries(params, mine);
            if (mine !== requestId) {
                return;
            }
        }
        const rename = renameControl(params);
        if (rename) {
            content.prepend(rename);
        }
        const grid = el('ul', { class: 'ol-grid' });
        if (state.calibre) {
            content.append(selectBar(grid));
        }
        content.append(grid);
        list = { params: { ...filters, sort: params.sort, order: params.order }, page: 0, pages: 1, grid, busy: false };
        list.more = () => loadPage(mine);
        await loadPage(mine);
    }

    const RENAMED = { author: 'author', series: 'series', subject: 'genre', publisher: 'publisher' };

    /** Renaming the author, series, genre, publisher or value of a column that the list shows, in all Calibre libraries */
    function renameControl(params) {
        if (!state.calibre || params.q) {
            return null;
        }
        const keys = Object.keys(RENAMED).filter((k) => params[k]);
        let kind;
        let key;
        let what;
        if (params.column && params.value && keys.length === 0) {
            const column = (state.columns || []).find((c) => c.key === params.column);
            if (!column || !['text', 'series'].includes(column.type)) {
                return null;
            }
            [kind, key, what] = [COLUMN + params.column, 'value', column.name];
        } else if (keys.length === 1 && !params.column) {
            [kind, key, what] = [keys[0], keys[0], RENAMED[keys[0]]];
        } else if (keys.length === 2 && params.author && params.series) {
            [kind, key, what] = ['series', 'series', 'series'];
        } else {
            return null;
        }
        const from = params[key];
        const box = el('div', { class: 'ol-rename' });
        const open = () => {
            const input = el('input', { type: 'text', value: from, required: true, id: 'ol-rename-to', autocomplete: 'off' });
            const status = el('p', { class: 'ol-status', role: 'status' });
            const save = el('button', { type: 'submit', class: 'primary' }, 'Rename');
            const cancel = el('button', { type: 'button', onclick: () => box.replaceChildren(start) }, 'Cancel');
            box.replaceChildren(el('form', { onsubmit: async (e) => {
                e.preventDefault();
                const to = input.value.trim();
                if (!to || to === from) {
                    box.replaceChildren(start);
                    return;
                }
                save.disabled = cancel.disabled = true;
                status.className = 'ol-status';
                status.textContent = 'Renaming…';
                try {
                    const data = await api('POST', '/api/rename', { kind, from, to });
                    const parts = ['Renamed in ' + plural(data.books, 'book') + '.'];
                    for (const s of data.skipped) {
                        parts.push('Not in ' + s.library + ': ' + s.reason + '.');
                    }
                    notice = parts.join(' ');
                    shownList = null;
                    go('books', { ...params, [key]: data.name, book: undefined });
                } catch (problem) {
                    status.textContent = problem.message;
                    status.className = 'ol-status ol-error';
                    save.disabled = cancel.disabled = false;
                }
            } },
                el('label', { htmlFor: input.id }, 'New name of this ' + what),
                el('div', { class: 'ol-rename-row' }, input, save, cancel),
                el('p', { class: 'ol-sub' }, 'Changes all books with this name in your Calibre libraries, and the folders of the books if it is an author. '
                    + 'If the new name is used already, the two become one. Close Calibre first.'),
                status));
            input.focus();
            input.select();
        };
        const start = el('button', { type: 'button', class: 'ol-rename-start', onclick: open }, 'Rename ' + what + '…');
        box.append(start, el('span', { class: 'ol-beta' }, 'Beta'));
        return box;
    }

    async function showAuthorSeries(params, mine) {
        let data;
        try {
            data = await api('GET', '/api/author' + query({ name: params.author, scope }));
        } catch (e) {
            return;
        }
        if (mine !== requestId || data.series.length === 0) {
            return;
        }
        const base = { author: params.author };
        const chip = (label, count, extra, active) => el('a', {
            class: 'ol-chip', href: '#/books' + query({ ...base, ...extra }), 'aria-current': active ? 'true' : null,
        }, label, el('span', { class: 'ol-chip-count' }, String(count)));
        const chips = el('nav', { class: 'ol-chips', 'aria-label': 'Series by ' + params.author },
            chip('All books', data.total, {}, !params.series && !params.standalone),
            data.series.map((s) => chip(s.label, s.count, { series: s.value }, params.series === s.value)),
            data.standalone > 0 ? chip('Not in a series', data.standalone, { standalone: 1 }, Boolean(params.standalone)) : null);
        if (params.series) {
            content.append(el('p', { class: 'ol-crumb' }, 'by ', el('a', { href: '#/books' + query(base) }, params.author)));
        }
        content.append(chips);
    }

    async function loadPage(mine) {
        const current = list;
        if (!current || current.busy || current.page >= current.pages) {
            return;
        }
        current.busy = true;
        content.setAttribute('aria-busy', 'true');
        try {
            const data = await api('GET', '/api/books' + query({ ...current.params, scope, page: current.page + 1 }));
            if (mine !== requestId) {
                return;
            }
            if (data.page === 1) {
                // What Calibre knows about the author, series and so on, and what a user category holds
                const extra = [
                    ...(data.items && data.items.length ? [categoryItems(data.items)] : []),
                    ...(data.note ? [noteBox(data.note)] : []),
                ];
                const bar = current.grid.previousElementSibling;
                (bar && bar.classList.contains('ol-select') ? bar : current.grid).before(...extra);
            }
            current.page = data.page;
            current.pages = data.pages;
            current.grid.append(...data.books.map(card));
            $('ol-count').textContent = plural(data.total, 'book');
            setSort(data.sort, data.order);
            $('ol-more').hidden = data.page >= data.pages;
            if (data.total === 0) {
                emptyText(current.params);
            }
        } catch (e) {
            if (mine === requestId) {
                message(e.message, true);
                $('ol-more').hidden = current.page === 0;
            }
        } finally {
            current.busy = false;
            if (mine === requestId) {
                content.removeAttribute('aria-busy');
            }
        }
    }

    /** A note of Calibre, shortened when it is long */
    function noteBox(text, title) {
        const box = el('section', { class: 'ol-note' }, title ? el('h4', null, title) : null,
            el('div', { class: 'ol-note-text' }, text.split('\n').map((t) => el('p', null, t))));
        if (text.length > 600) {
            box.classList.add('ol-note-short');
            const more = el('button', { type: 'button', class: 'ol-inline', 'aria-expanded': 'false', onclick: () => {
                const open = !box.classList.toggle('ol-note-short');
                more.textContent = open ? 'Show less' : 'Show more';
                more.setAttribute('aria-expanded', String(open));
            } }, 'Show more');
            box.append(more);
        }
        return box;
    }

    /** The authors, genres and so on of a user category */
    function categoryItems(items) {
        return el('nav', { class: 'ol-chips', 'aria-label': 'In this category' }, items.map((item) => {
            const parts = [item.label, el('span', { class: 'ol-chip-count' }, item.kind)];
            return item.params ? el('a', { class: 'ol-chip', href: '#/books' + query(item.params) }, parts) : el('span', { class: 'ol-chip' }, parts);
        }));
    }

    function emptyText(params) {
        const filtered = FILTERS.some((k) => params[k]);
        if (params.q) {
            message('No book matches “' + params.q + '”' + (scope ? ' in the virtual library “' + scope + '”.' : '.'));
        } else if (scope && !params.virtual) {
            message('None of these books is in the virtual library “' + scope + '”.');
        } else if (filtered) {
            message('There are no books here any more.');
        } else {
            message('No books found in ' + state.root + '. Put e-books into that folder, or choose another one in the settings.');
        }
    }

    function card(book) {
        const sub = seriesText(book);
        const pick = state.calibre ? el('input', {
            type: 'checkbox', class: 'ol-pick', value: book.id, disabled: !book.inCalibre,
            'aria-label': 'Select ' + book.title, title: book.inCalibre ? null : 'Not in a Calibre library',
        }) : null;
        return el('li', { 'data-id': book.id }, pick, el('a', { class: 'ol-card', href: openLink(book.id), onclick: (e) => {
            const grid = e.currentTarget.closest('.ol-grid');
            if (pick && grid && grid.classList.contains('ol-selecting')) {
                // Choosing books instead of opening them
                e.preventDefault();
                if (!pick.disabled) {
                    pick.checked = !pick.checked;
                    pick.dispatchEvent(new Event('change', { bubbles: true }));
                }
                return;
            }
            // The list may have been sorted or filtered since the card was made
            e.currentTarget.href = openLink(book.id);
        } },
            el('span', { class: 'ol-cover' }, cover(book, book.thumb, true)),
            el('span', { class: 'ol-card-title' }, book.title),
            book.authors.length ? el('span', { class: 'ol-sub' }, book.authors.join(', ')) : null,
            sub ? el('span', { class: 'ol-sub ol-series' }, sub) : null));
    }

    // -------------------------------------------------------------- shelves

    async function loadShelves() {
        const data = await api('GET', '/api/shelves');
        shelfCache = data.shelves;
        return data.shelves;
    }

    /** @param {number[]} [ids] books to put on the new shelf */
    function newShelfForm(onCreated, ids) {
        const input = el('input', { type: 'text', required: true, maxLength: 255, placeholder: 'Name of a new shelf', 'aria-label': 'Name of a new shelf', autocomplete: 'off' });
        const button = el('button', { type: 'submit', class: ids ? null : 'primary' }, ids ? 'Make and put the book on it' : 'Make shelf');
        const status = el('p', { class: 'ol-status', role: 'status' });
        const form = el('form', { class: 'ol-new-shelf', onsubmit: async (e) => {
            e.preventDefault();
            const name = input.value.trim();
            if (!name) {
                return;
            }
            button.disabled = true;
            status.className = 'ol-status';
            status.textContent = '';
            try {
                const shelf = await api('POST', '/api/shelves', { name, ids: ids || [] });
                shelfCache = null;
                input.value = '';
                onCreated(shelf);
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
            } finally {
                button.disabled = false;
            }
        } }, el('div', { class: 'ol-rename-row' }, input, button), status);
        form.input = input;
        return form;
    }

    async function showShelves(mine) {
        $('ol-title').textContent = 'Shelves';
        content.setAttribute('aria-busy', 'true');
        let shelves;
        try {
            shelves = await loadShelves();
        } catch (e) {
            if (mine === requestId) {
                message(e.message, true);
            }
            return;
        } finally {
            content.removeAttribute('aria-busy');
        }
        if (mine !== requestId) {
            return;
        }
        $('ol-count').textContent = shelves.length ? String(shelves.length) : '';
        content.append(newShelfForm((shelf) => go('shelf', { id: shelf.id })));
        if (!shelves.length) {
            content.append(el('p', { class: 'ol-explain' }, 'A shelf holds the books you choose, in the order you like: '
                + 'books to read next, favourites to show to guests. Put books on a shelf from their pages. '
                + 'Your shelves are in the OPDS catalog as well, and a shelf can be shown on a TRMNL e-ink screen.'));
            return;
        }
        content.append(el('ul', { class: 'ol-tiles' }, shelves.map((s) => {
            const item = tile({ label: s.name, covers: s.covers, count: s.count }, '#/shelf' + query({ id: s.id }));
            if (s.link) {
                item.querySelector('.ol-sub').append(' · has a link');
            }
            return item;
        })));
    }

    async function showShelf(id, mine) {
        $('ol-title').textContent = 'Shelf';
        content.setAttribute('aria-busy', 'true');
        let shelf;
        try {
            shelf = await api('GET', '/api/shelves/' + id);
        } catch (e) {
            if (mine === requestId) {
                message(e.message, true);
                content.append(el('p', { class: 'ol-crumb' }, el('a', { href: '#/shelves' }, 'All shelves')));
            }
            return;
        } finally {
            content.removeAttribute('aria-busy');
        }
        if (mine !== requestId) {
            return;
        }
        $('ol-title').textContent = shelf.name;
        const grid = el('ul', { class: 'ol-grid ol-shelf' });
        const count = () => {
            $('ol-count').textContent = plural(grid.children.length, 'book');
            message(grid.children.length ? '' : 'This shelf is empty. To put a book on it, open the book and tick “' + shelf.name + '”.');
        };
        const save = async () => {
            try {
                await api('POST', '/api/shelves/' + id + '/order', { ids: [...grid.children].map((li) => Number(li.dataset.id)) });
            } catch (e) {
                message(e.message, true);
            }
        };
        const shelved = (book) => {
            const li = card(book);
            const move = (button, later) => {
                const other = later ? li.nextElementSibling : li.previousElementSibling;
                if (other) {
                    if (later) {
                        other.after(li);
                    } else {
                        other.before(li);
                    }
                    button.focus();
                    save();
                }
            };
            const earlier = el('button', { type: 'button', title: 'Move earlier', 'aria-label': 'Move ' + book.title + ' earlier', onclick: () => move(earlier, false) }, '←');
            const later = el('button', { type: 'button', title: 'Move later', 'aria-label': 'Move ' + book.title + ' later', onclick: () => move(later, true) }, '→');
            const remove = el('button', { type: 'button', title: 'Take off this shelf', 'aria-label': 'Take ' + book.title + ' off this shelf', onclick: async () => {
                remove.disabled = true;
                try {
                    await api('POST', '/api/shelves/' + id + '/remove', { ids: [book.id] });
                    const next = li.nextElementSibling || li.previousElementSibling;
                    li.remove();
                    count();
                    if (next) {
                        next.querySelector('.ol-card').focus();
                    }
                } catch (e) {
                    message(e.message, true);
                    remove.disabled = false;
                }
            } }, '×');
            li.append(el('div', { class: 'ol-shelf-tools' }, earlier, later, remove));
            return li;
        };
        grid.append(...shelf.books.map(shelved));
        content.append(el('p', { class: 'ol-crumb' }, 'in ', el('a', { href: '#/shelves' }, 'Shelves')), shelfTools(shelf), shelfLink(shelf), grid);
        count();
    }

    /** Renaming and deleting a shelf */
    function shelfTools(shelf) {
        const box = el('div', { class: 'ol-rename' });
        const rename = el('button', { type: 'button', onclick: () => {
            const input = el('input', { type: 'text', value: shelf.name, required: true, maxLength: 255, id: 'ol-shelf-name', autocomplete: 'off' });
            const status = el('p', { class: 'ol-status', role: 'status' });
            const save = el('button', { type: 'submit', class: 'primary' }, 'Rename');
            const cancel = el('button', { type: 'button', onclick: start }, 'Cancel');
            box.replaceChildren(el('form', { onsubmit: async (e) => {
                e.preventDefault();
                save.disabled = cancel.disabled = true;
                try {
                    const data = await api('PUT', '/api/shelves/' + shelf.id, { name: input.value });
                    shelf.name = data.name;
                    $('ol-title').textContent = data.name;
                    shelfCache = null;
                    start();
                } catch (problem) {
                    status.textContent = problem.message;
                    status.className = 'ol-status ol-error';
                    save.disabled = cancel.disabled = false;
                }
            } }, el('label', { htmlFor: input.id }, 'New name of this shelf'), el('div', { class: 'ol-rename-row' }, input, save, cancel), status));
            input.focus();
            input.select();
        } }, 'Rename shelf…');
        const remove = el('button', { type: 'button', class: 'ol-delete', onclick: async () => {
            if (!window.confirm('Delete the shelf “' + shelf.name + '”? Its books stay in the library.' + (shelf.link ? ' Its link stops working.' : ''))) {
                return;
            }
            remove.disabled = true;
            try {
                await api('DELETE', '/api/shelves/' + shelf.id);
                shelfCache = null;
                notice = 'Deleted the shelf “' + shelf.name + '”.';
                go('shelves');
            } catch (problem) {
                message(problem.message, true);
                remove.disabled = false;
            }
        } }, 'Delete shelf…');
        function start() {
            box.replaceChildren(rename, remove);
        }
        start();
        return box;
    }

    /** The link that shows a shelf without signing in, to a TRMNL screen for example */
    function shelfLink(shelf) {
        const box = el('section', { class: 'ol-share', 'aria-labelledby': 'ol-share-title' });
        const status = el('p', { class: 'ol-status', role: 'status' });
        const set = async (body, button) => {
            button.disabled = true;
            try {
                const data = await api('POST', '/api/shelves/' + shelf.id + '/link', body);
                shelf.link = data.link;
                draw(body.renew ? 'Made a new link. The old one does not work any more.' : '');
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
                button.disabled = false;
            }
        };
        const draw = (note) => {
            status.className = 'ol-status';
            status.textContent = note || '';
            const heading = el('h3', { id: 'ol-share-title' }, 'Show on a TRMNL screen');
            if (!shelf.link) {
                const make = el('button', { type: 'button', onclick: () => set({ public: true }, make) }, 'Make a link');
                box.replaceChildren(heading,
                    el('p', null, 'The OPDS Bookshelf plugin of TRMNL shows the covers, titles and authors of a shelf. '
                        + 'It needs a link that works without signing in. Anyone who has the link can see these books, '
                        + 'but not their files or anything else of your library.'),
                    el('div', { class: 'ol-actions' }, make), status);
                return;
            }
            const input = el('input', { type: 'text', readOnly: true, value: shelf.link, 'aria-label': 'Link to this shelf', onfocus: (e) => e.target.select() });
            const copy = el('button', { type: 'button', onclick: async () => {
                try {
                    await navigator.clipboard.writeText(shelf.link);
                    status.textContent = 'Copied the link.';
                } catch (e) {
                    input.focus();
                    status.textContent = 'Press Ctrl+C to copy the link.';
                }
            } }, 'Copy');
            const renew = el('button', { type: 'button', onclick: () => {
                if (window.confirm('Make a new link? The current one stops working, also on your TRMNL.')) {
                    set({ public: true, renew: true }, renew);
                }
            } }, 'Make a new link');
            const off = el('button', { type: 'button', class: 'ol-delete', onclick: () => {
                if (window.confirm('Remove the link? The shelf can then only be seen by you, and TRMNL cannot show it any more.')) {
                    set({ public: false }, off);
                }
            } }, 'Remove the link');
            box.replaceChildren(heading,
                el('p', null, 'Paste this link as the Polling URL of the OPDS Bookshelf plugin on TRMNL. '
                    + 'Anyone who has it can see the covers, titles and authors on this shelf, nothing else.'),
                el('div', { class: 'ol-rename-row' }, input, copy),
                el('div', { class: 'ol-actions' }, renew, off), status);
        };
        draw();
        return box;
    }

    /** The shelves on the page of a book, to put it on them or take it off */
    function shelvesBox(book) {
        const box = el('section', { class: 'ol-book-shelves', 'aria-labelledby': 'ol-book-shelves' });
        const on = new Set(book.shelves || []);
        const draw = async () => {
            let shelves;
            try {
                shelves = shelfCache || await loadShelves();
            } catch (e) {
                box.replaceChildren(el('p', { class: 'ol-sub ol-error' }, e.message));
                return;
            }
            const status = el('p', { class: 'ol-status', role: 'status' });
            const checks = shelves.map((shelf) => {
                const input = el('input', { type: 'checkbox', checked: on.has(shelf.id), onchange: async () => {
                    input.disabled = true;
                    status.textContent = '';
                    try {
                        await api('POST', '/api/shelves/' + shelf.id + (input.checked ? '/books' : '/remove'), { ids: [book.id] });
                        if (input.checked) {
                            on.add(shelf.id);
                        } else {
                            on.delete(shelf.id);
                        }
                        shelvesChanged = true;
                    } catch (problem) {
                        input.checked = !input.checked;
                        status.textContent = problem.message;
                        status.className = 'ol-status ol-error';
                    } finally {
                        input.disabled = false;
                    }
                } });
                return el('label', { class: 'ol-check' }, input, shelf.name);
            });
            const more = el('button', { type: 'button', class: 'ol-inline', onclick: () => {
                const form = newShelfForm((shelf) => {
                    on.add(shelf.id);
                    shelvesChanged = true;
                    draw();
                }, [book.id]);
                more.replaceWith(form);
                form.input.focus();
            } }, 'New shelf…');
            box.replaceChildren(el('h4', { id: 'ol-book-shelves' }, 'Shelves'),
                ...(checks.length ? [el('div', { class: 'ol-checks' }, checks)] : []), more, status);
        };
        draw();
        return box;
    }

    // ------------------------------------------------------- several books

    /** Choosing books of the list to change them together */
    function selectBar(grid) {
        const bar = el('div', { class: 'ol-select' });
        const count = el('span', { class: 'ol-select-count', role: 'status' });
        const picked = () => [...grid.querySelectorAll('.ol-pick:checked')].map((i) => Number(i.value));
        const edit = el('button', { type: 'button', class: 'primary', onclick: () => drawBulk(picked()) }, 'Change…');
        const remove = el('button', { type: 'button', class: 'ol-delete', onclick: () => removeBooks(picked(), remove) }, 'Delete…');
        const update = () => {
            const n = picked().length;
            count.textContent = n ? plural(n, 'book') + ' selected' : 'Click books to select them';
            edit.disabled = remove.disabled = n === 0;
        };
        const stop = () => {
            grid.classList.remove('ol-selecting');
            for (const box of grid.querySelectorAll('.ol-pick:checked')) {
                box.checked = false;
            }
            bar.replaceChildren(start, el('span', { class: 'ol-beta' }, 'Beta'));
        };
        const start = el('button', { type: 'button', onclick: () => {
            grid.classList.add('ol-selecting');
            update();
            bar.replaceChildren(count,
                el('button', { type: 'button', onclick: () => {
                    for (const box of grid.querySelectorAll('.ol-pick:not(:disabled)')) {
                        box.checked = true;
                    }
                    update();
                } }, 'Select all shown'),
                edit,
                remove,
                el('button', { type: 'button', onclick: stop }, 'Done'));
            edit.focus();
        } }, 'Select books to change…');
        grid.addEventListener('change', update);
        stop();
        return bar;
    }

    async function removeBooks(ids, button) {
        if (!ids.length || !window.confirm('Delete ' + plural(ids.length, 'book') + ' with all ' + (ids.length === 1 ? 'its' : 'their') + ' files?\n\n'
            + 'Calibre keeps deleted books in the trash of the library for 14 days, from where they can be restored. '
            + 'Libraries of older Calibre versions have no trash; their books go to the trash bin of Nextcloud.')) {
            return;
        }
        button.disabled = true;
        button.textContent = 'Deleting…';
        try {
            const data = await api('POST', '/api/bulk/delete', { ids });
            const parts = ['Deleted ' + plural(data.books, 'book') + '.'];
            if (data.outside || data.unknown) {
                parts.push(plural(data.outside + data.unknown, 'book') + ' left alone because Calibre does not know them.');
            }
            for (const s of data.skipped) {
                parts.push('Not in ' + s.library + ': ' + s.reason + '.');
            }
            notice = parts.join(' ');
        } catch (problem) {
            notice = problem.message;
        }
        shownList = null;
        route();
    }

    /** One form for several books; what is left empty stays as it is in each book */
    async function drawBulk(ids) {
        dialog.replaceChildren(el('p', { class: 'ol-message', id: 'ol-dialog-title' }, 'Loading…'));
        if (!dialog.open) {
            dialog.showModal();
        }
        let form;
        try {
            form = await api('POST', '/api/bulk/form', { ids });
        } catch (e) {
            dialog.replaceChildren(closeButton(), el('p', { class: 'ol-message ol-error', id: 'ol-dialog-title' }, e.message));
            return;
        }
        const problems = [
            ...(form.outside ? [plural(form.outside, 'book') + ' not in a Calibre library'] : []),
            ...form.problems.map((p) => p.library + ': ' + p.reason),
        ];
        if (form.books === 0) {
            dialog.replaceChildren(closeButton(), el('div', { class: 'ol-message', id: 'ol-dialog-title' },
                el('p', null, 'None of these books can be changed.'), problems.map((p) => el('p', { class: 'ol-sub' }, p))));
            return;
        }
        const text = (props) => el('input', { type: 'text', autocomplete: 'off', ...props });
        const check = (label) => {
            const box = el('input', { type: 'checkbox' });
            return { box, node: el('label', { class: 'ol-check' }, box, ' ' + label) };
        };
        const keep = '\u0000';
        const choice = (options) => el('select', null, el('option', { value: keep }, 'Don’t change'), options.map(([v, label]) => el('option', { value: v }, label)));
        // A field with a box that empties it in every book
        const clearable = (input, label) => {
            const c = check(label);
            c.box.addEventListener('change', () => {
                input.disabled = c.box.checked;
            });
            return { input, clear: c.box, extra: c.node };
        };
        const ratings = (half) => (half ? [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] : [2, 4, 6, 8, 10]).map((n) => [String(n), stars(n) + ' (' + n / 2 + ' of 5)']);

        const inputs = {
            authors: text(),
            series: clearable(text(), 'Remove the series'),
            number: check('Number the books in the order shown, starting at'),
            start: el('input', { type: 'number', step: '0.01', value: 1, class: 'ol-start', 'aria-label': 'First number' }),
            tagsAdd: text(),
            tagsRemove: text(),
            tagsClear: check('Remove all tags first'),
            publisher: clearable(text(), 'Remove the publisher'),
            pubdate: clearable(el('input', { type: 'date' }), 'Remove the date'),
            languages: clearable(text(), 'Remove the languages'),
            rating: choice([['0', 'No rating'], ...ratings(true)]),
        };
        inputs.tagsClear.box.addEventListener('change', () => {
            inputs.tagsRemove.disabled = inputs.tagsClear.box.checked;
        });

        // label => how to read the column; null when it is left alone
        const columns = form.columns.map((f) => {
            switch (f.type) {
            case 'text':
                if (f.multiple) {
                    const split = f.names ? splitAuthors : splitTags;
                    const add = text();
                    const remove = text();
                    return { f, nodes: [field('c-' + f.label, f.name + ': add', add, f.names ? 'Separate several with &' : 'Separate with commas'),
                        field('c-' + f.label + '-remove', f.name + ': remove', remove)],
                    suggest: [add, remove], read: (out) => {
                        if (split(add.value).length) {
                            out.custom_add[f.label] = split(add.value);
                        }
                        if (split(remove.value).length) {
                            out.custom_remove[f.label] = split(remove.value);
                        }
                    } };
                }
                // falls through
            case 'series':
            case 'comments':
            case 'datetime':
            case 'int':
            case 'float': {
                const input = f.type === 'comments' ? el('textarea', { rows: 3 })
                    : f.type === 'datetime' ? el('input', { type: 'date' })
                        : f.type === 'int' || f.type === 'float' ? el('input', { type: 'number', step: f.type === 'int' ? '1' : 'any' }) : text();
                const c = clearable(input, 'Remove from every book');
                return { f, nodes: [field('c-' + f.label, f.name, input, f.type === 'series' ? 'The books keep their numbers' : null), c.extra],
                    suggest: ['text', 'series'].includes(f.type) ? [input] : [], read: (out) => {
                        if (c.clear.checked) {
                            out.custom[f.label] = f.type === 'int' || f.type === 'float' ? null : '';
                        } else if (input.value.trim() !== '') {
                            out.custom[f.label] = f.type === 'int' || f.type === 'float' ? Number(input.value) : input.value;
                        }
                    } };
            }
            case 'enumeration':
            case 'bool':
            case 'rating': {
                const input = choice(f.type === 'enumeration' ? [['', '— (none)'], ...f.values.map((v) => [v, v])]
                    : f.type === 'bool' ? [['', '— (none)'], ['yes', 'Yes'], ['no', 'No']]
                        : [['0', 'No rating'], ...ratings(f.half)]);
                return { f, nodes: [field('c-' + f.label, f.name, input)], suggest: [], read: (out) => {
                    if (input.value !== keep) {
                        out.custom[f.label] = f.type === 'bool' ? (input.value === '' ? null : input.value === 'yes')
                            : f.type === 'rating' ? Number(input.value) : input.value;
                    }
                } };
            }
            default:
                return null;
            }
        }).filter(Boolean);

        const lists = el('div', { hidden: true },
            suggest(inputs.authors, 'ol-b-authors', form.names.authors, '&'),
            suggest(inputs.series.input, 'ol-b-series', form.names.series),
            suggest(inputs.tagsAdd, 'ol-b-tags', form.names.tags, ','),
            suggest(inputs.tagsRemove, 'ol-b-tags-r', form.names.tags, ','),
            suggest(inputs.publisher.input, 'ol-b-publishers', form.names.publishers),
            suggest(inputs.languages.input, 'ol-b-languages', state.languages, ','),
            columns.flatMap((x) => x.suggest.map((input, i) => suggest(input, 'ol-b-c-' + x.f.label + '-' + i, form.names.columns[x.f.label] || [],
                x.f.multiple ? (x.f.names ? '&' : ',') : null))));

        const read = () => {
            const out = { custom: {}, custom_add: {}, custom_remove: {} };
            const value = (c) => (c.clear.checked ? '' : c.input.value.trim() || null);
            if (splitAuthors(inputs.authors.value).length) {
                out.authors = splitAuthors(inputs.authors.value);
            }
            for (const key of ['series', 'publisher', 'pubdate']) {
                if (value(inputs[key]) !== null) {
                    out[key] = value(inputs[key]);
                }
            }
            if (inputs.number.box.checked) {
                if (!out.series) {
                    throw new Error('Fill in the series in which the books are numbered.');
                }
                out.series_start = Number(inputs.start.value || 1);
            }
            if (value(inputs.languages) !== null) {
                out.languages = splitTags(value(inputs.languages));
            }
            if (inputs.tagsClear.box.checked) {
                out.tags_clear = true;
            } else if (splitTags(inputs.tagsRemove.value).length) {
                out.tags_remove = splitTags(inputs.tagsRemove.value);
            }
            if (splitTags(inputs.tagsAdd.value).length) {
                out.tags_add = splitTags(inputs.tagsAdd.value);
            }
            if (inputs.rating.value !== keep) {
                out.rating = Number(inputs.rating.value);
            }
            for (const x of columns) {
                x.read(out);
            }
            for (const key of ['custom', 'custom_add', 'custom_remove']) {
                if (!Object.keys(out[key]).length) {
                    delete out[key];
                }
            }
            return out;
        };

        const status = el('p', { class: 'ol-status', role: 'status' });
        const save = el('button', { type: 'submit', class: 'primary' }, 'Change ' + plural(form.books, 'book'));
        const cancel = el('button', { type: 'button', onclick: () => dialog.close() }, 'Cancel');
        const dirty = () => {
            try {
                return Object.keys(read()).length > 0;
            } catch (e) {
                return true;
            }
        };
        dialog.dataset.editing = '1';
        dialog.mayLeave = () => !dirty() || window.confirm('Discard your changes?');

        const body = el('form', { class: 'ol-bulk ol-edit', onsubmit: async (e) => {
            e.preventDefault();
            let changes;
            try {
                changes = read();
                if (!Object.keys(changes).length) {
                    throw new Error('Fill in at least one field.');
                }
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
                return;
            }
            save.disabled = cancel.disabled = true;
            status.className = 'ol-status';
            status.textContent = 'Saving…';
            try {
                const data = await api('POST', '/api/bulk', { ids, changes });
                const parts = [data.books ? 'Changed ' + plural(data.books, 'book') + '.' : 'Nothing needed to change.'];
                if (data.outside || data.unknown) {
                    parts.push(plural(data.outside + data.unknown, 'book') + ' left alone because Calibre does not know them.');
                }
                for (const s of data.skipped) {
                    parts.push('Not in ' + s.library + ': ' + s.reason + '.');
                }
                stopEditing();
                notice = parts.join(' ');
                shownList = null;
                dialog.close();
                route();
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
                save.disabled = cancel.disabled = false;
            }
        } },
            el('h3', { id: 'ol-dialog-title' }, 'Change ' + plural(form.books, 'book') + ' ', el('span', { class: 'ol-beta' }, 'Beta')),
            el('p', { class: 'ol-sub' }, 'Fields left empty stay as they are in each book.'),
            problems.length ? el('p', { class: 'ol-sub' }, 'Left alone: ' + problems.join('; ') + '.') : null,
            field('authors', 'Authors', inputs.authors, 'Replaces the authors of every book. Separate several with &'),
            field('series', 'Series', inputs.series.input), inputs.series.extra,
            el('div', { class: 'ol-numbering' }, inputs.number.node, inputs.start),
            el('div', { class: 'ol-pair ol-pair-even' }, field('tags-add', 'Add tags', inputs.tagsAdd, 'Separate with commas'), field('tags-remove', 'Remove tags', inputs.tagsRemove)),
            inputs.tagsClear.node,
            el('div', { class: 'ol-pair ol-pair-even' },
                el('div', null, field('publisher', 'Publisher', inputs.publisher.input), inputs.publisher.extra),
                el('div', null, field('pubdate', 'Published', inputs.pubdate.input), inputs.pubdate.extra)),
            el('div', { class: 'ol-pair ol-pair-even' },
                el('div', null, field('languages', 'Languages', inputs.languages.input), inputs.languages.extra),
                field('rating', 'Rating', inputs.rating)),
            columns.length ? el('details', { open: true, class: 'ol-columns' }, el('summary', null, 'Columns'), columns.map((x) => el('div', { class: 'ol-bulk-column' }, x.nodes))) : null,
            el('p', { class: 'ol-sub' }, 'Changes metadata.db in ' + form.libraries.join(', ') + '. Books whose first author changes get new folders, as in Calibre. Close Calibre before saving.'),
            status,
            el('div', { class: 'ol-actions' }, save, cancel),
            lists);
        dialog.replaceChildren(closeButton(), body);
        inputs.authors.focus();
    }

    function setSort(sort, order) {
        $('ol-sort-by').value = sort;
        const b = $('ol-order');
        b.textContent = order === 'desc' ? '↓' : '↑';
        b.title = order === 'desc' ? 'Descending' : 'Ascending';
        b.dataset.order = order;
    }

    function changeSort(sort, order) {
        const r = parse();
        delete r.params.book;
        go(r.view, { ...r.params, sort, order });
    }

    // --------------------------------------------------------------- dialog

    let openId = null;

    async function openBook(id) {
        if (openId === id && dialog.open) {
            return;
        }
        openId = id;
        dialog.replaceChildren(el('p', { class: 'ol-message', id: 'ol-dialog-title' }, 'Loading…'));
        if (!dialog.open) {
            dialog.showModal();
        }
        try {
            const book = await api('GET', '/api/books/' + encodeURIComponent(id));
            if (openId === id) {
                drawBook(book);
            }
        } catch (e) {
            if (openId === id) {
                dialog.replaceChildren(closeButton(), el('p', { class: 'ol-message ol-error', id: 'ol-dialog-title' }, e.message));
            }
        }
    }

    function closeButton() {
        return el('button', { type: 'button', class: 'ol-close', 'aria-label': 'Close', title: 'Close', onclick: () => dialog.close() }, '×');
    }

    function link(params, text) {
        return el('a', { href: '#/books' + query(params) }, text);
    }

    function joined(nodes) {
        return nodes.flatMap((n, i) => (i ? [', ', n] : [n]));
    }

    function drawBook(book, note) {
        stopEditing();
        for (const l of book.languages) {
            languageNames[l.code] = l.name;
        }
        const facts = el('dl', { class: 'ol-facts' });
        const fact = (name, value) => {
            if (value && (!Array.isArray(value) || value.length)) {
                facts.append(el('dt', null, name), el('dd', null, value));
            }
        };
        fact('Series', book.series ? [link({ series: book.series }, book.series), book.seriesIndex ? ', number ' + book.seriesIndex : ''] : null);
        fact('Genres', joined(book.subjects.map((s) => link({ subject: s }, s))));
        fact('Publisher', book.publisher ? link({ publisher: book.publisher }, book.publisher) : null);
        fact('Published', book.pubdate);
        fact(book.languages.length > 1 ? 'Languages' : 'Language', joined(book.languages.map((l) => link({ language: l.code }, l.name))));
        if (book.rating) {
            fact('Rating', link({ rating: book.rating }, stars(book.rating) + ' (' + book.rating / 2 + ' of 5)'));
        }
        for (const c of book.columns) {
            for (const v of c.values) {
                if (v.label !== v.value) {
                    valueLabels[c.key + ' ' + v.value] = v.label;
                }
            }
            fact(c.name, c.type === 'comments' ? c.text.split('\n').map((t) => el('p', null, t))
                : c.values.length === 0 ? c.text
                    : c.type === 'series' ? link({ column: c.key, value: c.values[0].value }, c.text)
                        : joined(c.values.map((v) => link({ column: c.key, value: v.value }, v.label))));
        }
        fact('ISBN', book.isbn);
        fact('Identifiers', book.identifiers.join(', '));
        fact('Folder', book.folder);

        const editable = book.calibre && !book.calibre.readOnly;
        const files = el('ul', { class: 'ol-files' }, book.formats.map((f) => el('li', null,
            el('a', { class: 'button primary', href: f.url, download: f.name }, 'Download ' + f.format.toUpperCase()),
            el('span', { class: 'ol-sub' }, size(f.size)),
            el('a', { class: 'ol-inline', href: OC.generateUrl('/f/' + f.id) }, 'Show in Files'),
            editable && book.formats.length > 1 ? el('button', { type: 'button', class: 'ol-inline ol-delete', onclick: () => removeFormat(book, f) }, 'Delete') : null)));

        const actions = [];
        const status = el('p', { class: 'ol-status', role: 'status' }, note || '');
        if (book.calibre && !book.calibre.readOnly) {
            const pick = el('input', { type: 'file', hidden: true, onchange: () => addFormat(book, pick, status) });
            actions.push(el('button', { type: 'button', onclick: () => drawEditor(book) }, 'Edit'),
                el('button', { type: 'button', onclick: () => pick.click() }, 'Add a file…'), pick,
                el('button', { type: 'button', class: 'ol-delete', onclick: () => removeBook(book, status) }, 'Delete…'),
                el('span', { class: 'ol-beta' }, 'Beta'));
        }
        dialog.replaceChildren(closeButton(), el('div', { class: 'ol-book' },
            el('div', { class: 'ol-book-cover' }, cover(book, book.cover, false)),
            el('div', { class: 'ol-book-text' },
                el('h3', { id: 'ol-dialog-title' }, book.title),
                book.authors.length ? el('p', { class: 'ol-authors' }, joined(book.authors.map((a) => link({ author: a }, a)))) : null,
                files,
                actions.length ? el('div', { class: 'ol-actions' }, actions) : null,
                actions.length || note ? status : null,
                shelvesBox(book),
                book.calibre && book.calibre.readOnly ? el('p', { class: 'ol-sub' }, 'Cannot be edited: ' + book.calibre.readOnly + '.') : null,
                book.description ? el('div', { class: 'ol-description' }, book.description.split('\n').map((t) => el('p', null, t))) : null,
                facts,
                (book.notes || []).map((n) => noteBox(n.text, (n.kind === 'series' ? 'About the series ' : 'About ') + n.name)))));
    }

    /** Where deleted books end up, for the question before deleting */
    function trashText(kinds) {
        return kinds.includes('nextcloud')
            ? 'It goes to the trash bin of Nextcloud' + (kinds.length > 1 ? ', or to the trash of Calibre where the library has one.' : '.')
            : 'Calibre keeps it in the trash of the library for 14 days, from where it can be restored.';
    }

    async function removeBook(book, status) {
        if (!window.confirm('Delete "' + book.title + '" with all its files?\n\n' + trashText([book.calibre.trash]))) {
            return;
        }
        status.className = 'ol-status';
        status.textContent = 'Deleting…';
        try {
            await api('DELETE', '/api/books/' + book.id);
            notice = 'Deleted "' + book.title + '".';
            shownList = null;
            // Before closing: the dialog reports that it closed only later, and the book is gone
            history.replaceState(null, '', withoutBook());
            dialog.close();
            route();
        } catch (problem) {
            status.textContent = problem.message;
            status.className = 'ol-status ol-error';
        }
    }

    async function removeFormat(book, file) {
        const format = file.format.toUpperCase();
        if (!window.confirm('Delete the ' + format + ' file of "' + book.title + '"?\n\n' + trashText([book.calibre.trash]).replace(/\bit\b/, 'the file'))) {
            return;
        }
        try {
            await api('DELETE', '/api/books/' + file.id + '/file');
            const rest = book.formats.find((f) => f.id !== file.id);
            notice = 'Deleted the ' + format + ' file of "' + book.title + '".';
            shownList = null;
            openId = null;
            const target = openLink(rest.id);
            if (location.hash === target) {
                route();
            } else {
                location.hash = target;
            }
        } catch (problem) {
            window.alert(problem.message);
        }
    }

    /** Another format for a book of Calibre, or a new file in place of one */
    async function addFormat(book, input, status) {
        const file = input.files[0];
        input.value = '';
        if (!file) {
            return;
        }
        const format = (/\.fb2\.zip$/i.test(file.name) ? 'fb2' : file.name.split('.').pop()).toUpperCase();
        const replace = book.calibre.formats.includes(format);
        if (replace && !window.confirm('This book has a ' + format + ' file already. Replace it with "' + file.name + '"?')) {
            return;
        }
        status.className = 'ol-status';
        status.textContent = 'Adding ' + file.name + '…';
        const data = new FormData();
        data.append('book', file, file.name);
        if (replace) {
            data.append('replace', '1');
        }
        try {
            await api('POST', '/api/books/' + book.id + '/formats', data);
            const fresh = await api('GET', '/api/books/' + book.id);
            drawBook(fresh, (replace ? 'Replaced the ' : 'Added the ') + format + ' file.');
            updateCard(fresh);
        } catch (problem) {
            status.textContent = problem.message;
            status.className = 'ol-status ol-error';
        }
    }

    // --------------------------------------------------------------- adding

    /** Files from the computer into a Calibre library, as "Add books" in Calibre */
    async function drawAdd() {
        stopEditing();
        dialog.replaceChildren(el('p', { class: 'ol-message', id: 'ol-dialog-title' }, 'Loading…'));
        if (!dialog.open) {
            dialog.showModal();
        }
        let info;
        try {
            info = await api('GET', '/api/calibre');
        } catch (e) {
            dialog.replaceChildren(closeButton(), el('p', { class: 'ol-message ol-error', id: 'ol-dialog-title' }, e.message));
            return;
        }
        const title = el('h3', { id: 'ol-dialog-title' }, 'Add books ', el('span', { class: 'ol-beta' }, 'Beta'));
        const usable = info.libraries.filter((l) => !l.problem);
        if (!usable.length) {
            dialog.replaceChildren(closeButton(), el('div', { class: 'ol-edit ol-add' }, title,
                el('p', null, info.libraries.length
                    ? 'No Calibre library can be changed right now. ' + info.libraries.map((l) => l.path + ': ' + l.problem).join('; ') + '.'
                    : 'There is no Calibre library yet. You can make one from your books in the settings.'),
                el('p', null, el('a', { href: state.settingsUrl }, 'Settings'))));
            return;
        }
        // The catalog itself, or the library inside it that has the most books
        const best = usable.find((l) => l.path === info.root) || [...usable].sort((a, b) => b.books - a.books)[0];
        const library = el('select', null, usable.map((l) => el('option', { value: l.path, selected: l === best }, l.path + ' (' + plural(l.books, 'book') + ')')));
        const files = el('input', { type: 'file', multiple: true, required: true, accept: info.extensions.map((x) => '.' + x).join(',') });
        const choice = (value, text) => el('label', { class: 'ol-check' }, el('input', { type: 'radio', name: 'ol-duplicates', value, checked: value === 'format' }), text);
        const duplicates = el('fieldset', { class: 'ol-choices' },
            el('legend', null, 'When a book with the same title and first author is there already'),
            choice('format', 'Add the file to that book, unless it has this type of file already'),
            choice('new', 'Add it as a separate book'),
            choice('skip', 'Leave the file out'));
        const status = el('p', { class: 'ol-status', role: 'status' });
        const save = el('button', { type: 'submit', class: 'primary' }, 'Add');
        const cancel = el('button', { type: 'button', onclick: () => dialog.close() }, 'Cancel');
        let running = false;
        let stopped = false;
        dialog.dataset.editing = '1';
        dialog.mayLeave = () => {
            if (running && !window.confirm('Stop adding the other files? The ones added so far stay.')) {
                return false;
            }
            stopped = true;
            return true;
        };

        const form = el('form', { class: 'ol-edit ol-add', onsubmit: async (e) => {
            e.preventDefault();
            const chosen = [...files.files];
            if (!chosen.length) {
                return;
            }
            const how = duplicates.querySelector('input:checked').value;
            running = true;
            save.disabled = files.disabled = library.disabled = true;
            status.className = 'ol-status';
            const results = [];
            for (const [i, file] of chosen.entries()) {
                if (stopped) {
                    break;
                }
                status.textContent = 'Adding ' + (i + 1) + ' of ' + chosen.length + ': ' + file.name + '…';
                if (info.uploadLimit > 0 && file.size > info.uploadLimit) {
                    results.push({ file, error: 'It is larger than this server accepts (' + size(info.uploadLimit) + ')' });
                    continue;
                }
                const data = new FormData();
                data.append('library', library.value);
                data.append('duplicates', how);
                data.append('book', file, file.name);
                try {
                    results.push({ file, ...(await api('POST', '/api/calibre/books', data)) });
                } catch (problem) {
                    results.push({ file, error: problem.message });
                }
            }
            running = false;
            stopEditing();
            shownList = null;
            if (stopped) {
                route();
            } else {
                drawAdded(results, library.value);
            }
        } },
            title,
            el('p', { class: 'ol-sub' }, 'Title, authors and the other details are read from the files, and can be changed afterwards. Calibre has to be closed while books are added.'),
            usable.length > 1 ? field('library', 'Calibre library', library) : el('p', { class: 'ol-into' }, 'Into the Calibre library ', el('strong', null, best.path)),
            field('files', 'Files', files, 'You can choose several' + (info.uploadLimit > 0 ? ', each at most ' + size(info.uploadLimit) : '')),
            duplicates,
            status,
            el('div', { class: 'ol-actions' }, save, cancel));
        dialog.replaceChildren(closeButton(), form);
        files.focus();
    }

    /** What became of each file */
    function drawAdded(results, library) {
        const counts = { added: 0, format: 0, there: 0, failed: 0 };
        const what = { added: 'New book', format: 'Added to', exists: 'Already there', skipped: 'Left out, already there' };
        const items = results.map((r) => {
            const key = r.error ? 'failed' : r.result === 'exists' || r.result === 'skipped' ? 'there' : r.result;
            counts[key]++;
            if (r.error) {
                return el('li', { class: 'ol-error' }, el('strong', null, r.file.name), ': ' + r.error);
            }
            const name = r.id ? el('a', { href: openLink(r.id) }, r.title) : r.title;
            return el('li', null, what[r.result] + ': ', el('strong', null, name), el('span', { class: 'ol-sub' }, ' ' + r.file.name));
        });
        const parts = [];
        if (counts.added) {
            parts.push('Added ' + plural(counts.added, 'new book') + '.');
        }
        if (counts.format) {
            parts.push(plural(counts.format, 'file') + ' added to books that were there.');
        }
        if (counts.there) {
            parts.push(plural(counts.there, 'file') + ' left out because ' + (counts.there === 1 ? 'its book has' : 'their books have') + ' it already.');
        }
        if (counts.failed) {
            parts.push(plural(counts.failed, 'file') + ' could not be added.');
        }
        dialog.addEventListener('close', () => route(), { once: true });
        dialog.replaceChildren(closeButton(), el('div', { class: 'ol-edit ol-add' },
            el('h3', { id: 'ol-dialog-title' }, 'Add books ', el('span', { class: 'ol-beta' }, 'Beta')),
            el('p', { class: counts.failed && counts.failed === results.length ? 'ol-error' : null }, parts.join(' ') || 'Nothing was added.'),
            el('ul', { class: 'ol-added' }, items),
            el('p', { class: 'ol-sub' }, 'In ' + library + '.'),
            el('div', { class: 'ol-actions' },
                el('button', { type: 'button', class: 'primary', onclick: () => dialog.close() }, 'Done'),
                el('button', { type: 'button', onclick: () => drawAdd() }, 'Add more…'))));
    }

    // --------------------------------------------------------------- editor

    function field(id, label, input, hint) {
        input.id = 'ol-f-' + id;
        const parts = [el('label', { htmlFor: input.id }, label), input];
        if (hint) {
            const h = el('p', { class: 'ol-sub', id: input.id + '-hint' }, hint);
            input.setAttribute('aria-describedby', h.id);
            parts.push(h);
        }
        return el('div', { class: 'ol-field ol-field-' + id }, parts);
    }

    // Names may contain commas, so lists use one line or & / ; as separators
    const splitAuthors = (s) => s.split('&').map((x) => x.trim()).filter(Boolean);
    const splitTags = (s) => s.split(',').map((x) => x.trim()).filter(Boolean);

    function suggest(input, id, names, separator) {
        const options = el('datalist', { id });
        input.setAttribute('list', id);
        const fill = () => {
            const at = separator ? input.value.lastIndexOf(separator) : -1;
            const before = at >= 0 ? input.value.slice(0, at + 1) + ' ' : '';
            const word = input.value.slice(at + 1).trim().toLocaleLowerCase();
            options.replaceChildren(...(word ? names.filter((n) => n.toLocaleLowerCase().includes(word)).slice(0, 12) : [])
                .map((n) => el('option', { value: before + n })));
        };
        input.addEventListener('input', fill);
        return options;
    }

    function drawEditor(book) {
        const c = book.calibre;
        const text = (value, props) => el('input', { type: 'text', value, ...props });
        const inputs = {
            title: text(c.title, { required: true }),
            sort: text(c.sort),
            authors: text(c.authors.join(' & ')),
            author_sort: text(c.author_sort),
            series: text(c.series),
            series_index: el('input', { type: 'number', step: '0.01', value: c.series ? c.series_index : 1 }),
            tags: text(c.tags.join(', ')),
            publisher: text(c.publisher),
            pubdate: el('input', { type: 'date', value: c.pubdate }),
            languages: text(c.languageNames.join(', ')),
            rating: el('select', null, [0, 2, 4, 6, 8, 10, 1, 3, 5, 7, 9].sort((a, b) => a - b)
                .map((n) => el('option', { value: n, selected: n === c.rating }, n ? n / 2 + ' of 5' : 'No rating'))),
            identifiers: text(Object.entries(c.identifiers).map(([k, v]) => k + ':' + v).join(', ')),
            comments: el('textarea', { rows: 7, value: c.comments }),
        };
        const initial = Object.fromEntries(Object.entries(inputs).map(([k, i]) => [k, i.value]));
        const columns = (c.fields || []).filter((f) => f.editable).map(columnInput).filter(Boolean);
        const lists = el('div', { hidden: true });
        api('GET', '/api/books/' + book.id + '/names').then((names) => {
            lists.append(
                suggest(inputs.authors, 'ol-l-authors', names.authors, '&'),
                suggest(inputs.series, 'ol-l-series', names.series),
                suggest(inputs.tags, 'ol-l-tags', names.tags, ','),
                suggest(inputs.publisher, 'ol-l-publishers', names.publishers),
                suggest(inputs.languages, 'ol-l-languages', state.languages, ','),
                columns.filter((x) => names.columns && names.columns[x.f.label])
                    .map((x) => suggest(x.input, 'ol-l-c-' + x.f.label, names.columns[x.f.label], x.f.multiple ? (x.f.names ? '&' : ',') : null)));
        }).catch(() => {});

        // Cover: chosen here, written together with the other fields
        let newCover = null; // File | 'file' | 'remove'
        const picture = el('div', { class: 'ol-book-cover ol-drop' }, cover(book, book.cover, false));
        const coverNote = el('p', { class: 'ol-sub', role: 'status' });
        const pick = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', class: 'ol-visually-hidden', id: 'ol-cover-file', tabIndex: -1, 'aria-hidden': 'true' });
        let preview = null;
        const choose = (file) => {
            if (!file) {
                return;
            }
            if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
                coverNote.textContent = 'Choose a JPEG, PNG, WebP or GIF image.';
                return;
            }
            newCover = file;
            if (preview) {
                URL.revokeObjectURL(preview);
            }
            preview = URL.createObjectURL(file);
            picture.replaceChildren(el('img', { src: preview, alt: 'New cover' }));
            coverNote.textContent = 'New cover, not saved yet.';
        };
        pick.addEventListener('change', () => choose(pick.files[0]));
        for (const type of ['dragenter', 'dragover']) {
            picture.addEventListener(type, (e) => {
                e.preventDefault();
                picture.classList.add('ol-over');
            });
        }
        picture.addEventListener('dragleave', () => picture.classList.remove('ol-over'));
        picture.addEventListener('drop', (e) => {
            e.preventDefault();
            picture.classList.remove('ol-over');
            choose(e.dataTransfer.files[0]);
        });
        const coverButtons = el('div', { class: 'ol-cover-buttons' },
            el('button', { type: 'button', onclick: () => pick.click() }, 'Choose image…'),
            el('button', { type: 'button', onclick: () => {
                newCover = 'file';
                coverNote.textContent = 'The cover inside the book file is used when you save.';
            } }, 'Take from book file'),
            c.has_cover ? el('button', { type: 'button', onclick: () => {
                newCover = 'remove';
                picture.replaceChildren(cover(book, '', false));
                coverNote.textContent = 'The cover is removed when you save.';
            } }, 'Remove cover') : null,
            pick, coverNote);

        const status = el('p', { class: 'ol-status', role: 'status' });
        const save = el('button', { type: 'submit', class: 'primary' }, 'Save');
        const cancel = el('button', { type: 'button', onclick: () => leave() && drawBook(book) }, 'Cancel');
        const changed = () => Object.keys(inputs).filter((k) => inputs[k].value !== initial[k]);
        const changedColumns = () => columns.filter((x) => x.state() !== x.initial);
        const dirty = () => changed().length > 0 || changedColumns().length > 0 || newCover !== null;
        const leave = () => !dirty() || window.confirm('Discard your changes?');
        dialog.dataset.editing = '1';
        dialog.mayLeave = leave;

        const form = el('form', { class: 'ol-book ol-edit', onsubmit: async (e) => {
            e.preventDefault();
            const fields = {};
            try {
                for (const key of changed()) {
                    const value = inputs[key].value;
                    fields[key] = key === 'authors' ? splitAuthors(value)
                        : key === 'tags' || key === 'languages' ? splitTags(value)
                            : key === 'identifiers' ? readIdentifiers(value)
                                : key === 'rating' ? Number(value) : value;
                }
                if (changedColumns().length) {
                    fields.custom = Object.fromEntries(changedColumns().map((x) => [x.f.label, x.read()]));
                }
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
                return;
            }
            save.disabled = cancel.disabled = true;
            status.className = 'ol-status';
            status.textContent = 'Saving…';
            try {
                if (Object.keys(fields).length) {
                    await api('PUT', '/api/books/' + book.id, { fields, rev: c.rev });
                    for (const key of Object.keys(fields)) {
                        if (key in inputs) {
                            initial[key] = inputs[key].value;
                        }
                    }
                    for (const x of columns) {
                        x.initial = x.state();
                    }
                    c.rev = '';
                }
                if (newCover === 'remove') {
                    await api('DELETE', '/api/books/' + book.id + '/cover');
                } else if (newCover === 'file') {
                    await api('POST', '/api/books/' + book.id + '/cover/file');
                } else if (newCover) {
                    const data = new FormData();
                    data.append('cover', newCover);
                    await api('POST', '/api/books/' + book.id + '/cover', data);
                }
                newCover = null;
                const fresh = await api('GET', '/api/books/' + book.id);
                drawBook(fresh);
                updateCard(fresh);
            } catch (problem) {
                status.textContent = problem.message;
                status.className = 'ol-status ol-error';
                save.disabled = cancel.disabled = false;
            }
        } },
            el('div', null, picture, coverButtons),
            el('div', { class: 'ol-book-text' },
                el('h3', { id: 'ol-dialog-title' }, 'Edit book ', el('span', { class: 'ol-beta' }, 'Beta')),
                field('title', 'Title', inputs.title),
                field('authors', 'Authors', inputs.authors, 'Separate several authors with &'),
                el('div', { class: 'ol-pair' }, field('series', 'Series', inputs.series), field('series_index', 'Number', inputs.series_index)),
                field('tags', 'Tags', inputs.tags, 'Separate with commas'),
                el('div', { class: 'ol-pair' }, field('publisher', 'Publisher', inputs.publisher), field('pubdate', 'Published', inputs.pubdate)),
                el('div', { class: 'ol-pair' }, field('languages', 'Languages', inputs.languages), field('rating', 'Rating', inputs.rating)),
                field('comments', 'Description', inputs.comments, c.formatted ? 'This description has formatting, which is lost if you change it here' : null),
                columns.length ? el('details', { open: true, class: 'ol-columns' }, el('summary', null, 'Columns'),
                    columns.map((x) => x.index
                        ? el('div', { class: 'ol-pair' }, field('c-' + x.f.label, x.f.name, x.input, x.hint), field('c-' + x.f.label + '-index', 'Number', x.index))
                        : field('c-' + x.f.label, x.f.name, x.input, x.hint))) : null,
                el('details', null, el('summary', null, 'Sorting and identifiers'),
                    field('sort', 'Sort title as', inputs.sort, 'Follows the title unless you change it'),
                    field('author_sort', 'Sort authors as', inputs.author_sort, 'Follows the authors unless you change it'),
                    field('identifiers', 'Identifiers', inputs.identifiers, 'For example isbn:9780552166591, goodreads:34497')),
                el('p', { class: 'ol-sub' }, 'Changes metadata.db in ' + c.library + ' and renames the folder and files of the book to match. Close Calibre before saving.'),
                status,
                el('div', { class: 'ol-actions' }, save, cancel)),
            lists);
        dialog.replaceChildren(closeButton(), form);
        inputs.title.focus();
    }

    /** An input for a custom column of Calibre, with how to read it */
    function columnInput(f) {
        const text = (value) => el('input', { type: 'text', value });
        const choice = (options, value) => el('select', null, options.map(([v, label]) => el('option', { value: v, selected: v === value }, label)));
        let input;
        let index = null;
        let hint = null;
        let read = () => input.value;
        switch (f.type) {
        case 'text':
            if (f.multiple) {
                input = text(f.value.join(f.names ? ' & ' : ', '));
                hint = f.names ? 'Separate several with &' : 'Separate with commas';
                read = () => (f.names ? splitAuthors : splitTags)(input.value);
            } else {
                input = text(f.value);
            }
            break;
        case 'series':
            input = text(f.value);
            index = el('input', { type: 'number', step: '0.01', value: f.value ? f.index : 1 });
            read = () => ({ value: input.value.trim(), index: index.value === '' ? 1 : Number(index.value) });
            break;
        case 'enumeration':
            input = choice([['', '—'], ...f.values.map((v) => [v, v])], f.value);
            break;
        case 'comments':
            input = el('textarea', { rows: 4, value: f.value });
            hint = f.formatted ? 'This text has formatting, which is lost if you change it here' : null;
            break;
        case 'datetime':
            input = el('input', { type: 'date', value: f.value });
            break;
        case 'int':
        case 'float':
            input = el('input', { type: 'number', step: f.type === 'int' ? '1' : 'any', value: f.value === '' || f.value === null ? '' : String(f.value) });
            read = () => (input.value === '' ? null : Number(input.value));
            break;
        case 'bool':
            input = choice([['', '—'], ['yes', 'Yes'], ['no', 'No']], f.value === true ? 'yes' : f.value === false ? 'no' : '');
            read = () => (input.value === '' ? null : input.value === 'yes');
            break;
        case 'rating': {
            const steps = f.half ? [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10] : [0, 2, 4, 6, 8, 10];
            input = choice(steps.map((n) => [String(n), n ? stars(n) + ' (' + n / 2 + ' of 5)' : 'No rating']), String(f.value || 0));
            read = () => Number(input.value);
            break;
        }
        default:
            return null;
        }
        const snapshot = () => input.value + (index ? '\u0000' + index.value : '');
        return { f, input, index, hint, read, state: snapshot, initial: snapshot() };
    }

    function readIdentifiers(value) {
        const out = {};
        for (const part of splitTags(value)) {
            const at = part.indexOf(':');
            if (at < 1) {
                throw new Error('Identifiers look like isbn:9780552166591');
            }
            out[part.slice(0, at).trim()] = part.slice(at + 1).trim();
        }
        return out;
    }

    function updateCard(book) {
        const old = content.querySelector('li[data-id="' + Number(book.id) + '"]');
        if (old) {
            old.replaceWith(card(book));
        }
    }

    // Leaving the editor by Escape, the close button or the back button
    function stopEditing() {
        delete dialog.dataset.editing;
        dialog.mayLeave = null;
    }

    dialog.addEventListener('cancel', (e) => {
        if (dialog.mayLeave && !dialog.mayLeave()) {
            e.preventDefault();
        }
    });
    const nativeClose = dialog.close.bind(dialog);
    dialog.close = () => {
        if (dialog.mayLeave && !dialog.mayLeave()) {
            return;
        }
        nativeClose();
    };
    dialog.addEventListener('close', () => {
        stopEditing();
        openId = null;
        dialog.replaceChildren();
        if (parse().params.book) {
            history.replaceState(null, '', withoutBook());
        }
        if (shelvesChanged && ['shelf', 'shelves'].includes(parse().view)) {
            shownList = null;
            route();
        }
        shelvesChanged = false;
    });
    dialog.addEventListener('click', (e) => {
        if (e.target === dialog) {
            dialog.close();
        } else if (e.target.closest && e.target.closest('a[href^="#/"]')) {
            stopEditing();
        }
    });

    // --------------------------------------------------------------- events

    /** Lists and sort orders that depend on the books that are there */
    function drawLists(lists) {
        if (!lists.sorts) {
            return;
        }
        const sortBy = $('ol-sort-by').value;
        $('ol-sort-by').replaceChildren(...Object.entries(lists.sorts).map(([key, label]) => el('option', { value: key }, label)));
        if (sortBy in lists.sorts) {
            $('ol-sort-by').value = sortBy;
        }
        for (const kind of extraKinds) {
            delete KINDS[kind];
        }
        extraKinds.clear();
        for (const item of root.querySelectorAll('.ol-nav li.ol-extra')) {
            item.remove();
        }
        const searches = lists.searches || {};
        const extra = [
            ...Object.entries(SEARCH_KINDS).filter(([kind]) => Object.keys(searches[kind] || {}).length).map(([kind, name]) => ({ kind, name })),
            ...(lists.rated ? [{ kind: 'rating', name: 'Ratings' }] : []), ...lists.columns,
        ];
        drawScopes(searches.virtual || {});
        const current = parse();
        for (const { kind, name } of extra) {
            KINDS[kind] = name;
            extraKinds.add(kind);
            const active = kind === (current.view === 'books' ? activeView(current.params) : current.view);
            root.querySelector('.ol-nav ul').append(el('li', { class: 'ol-extra' },
                el('a', { href: '#/' + kind, 'data-view': kind, 'aria-current': active ? 'page' : null }, name)));
        }
    }
    /** The choice of a virtual library at the top of the side bar */
    function drawScopes(virtual) {
        const names = Object.keys(virtual).filter((name) => !virtual[name]);
        if (scope && !names.includes(scope)) {
            scope = '';
        }
        const select = $('ol-scope');
        select.replaceChildren(el('option', { value: '' }, 'All books'), ...names.map((name) => el('option', { value: name }, name)));
        select.value = scope;
        $('ol-scope-box').hidden = names.length === 0;
    }

    function setScope(name) {
        scope = name;
        try {
            if (name) {
                localStorage.setItem(SCOPE_KEY, name);
            } else {
                localStorage.removeItem(SCOPE_KEY);
            }
        } catch (e) {
            // private mode
        }
        $('ol-scope').value = name;
        shownList = null;
        route();
    }

    function drawScopeNote(view) {
        const note = $('ol-scope-note');
        const limited = scope && !['virtual', 'shelves', 'shelf'].includes(view);
        note.hidden = !limited;
        if (limited) {
            const all = el('button', { type: 'button', class: 'ol-inline' }, 'Show all books');
            all.addEventListener('click', () => setScope(''));
            note.replaceChildren('Only books in the virtual library “' + scope + '”. ', all);
        }
    }

    try {
        scope = localStorage.getItem(SCOPE_KEY) || '';
    } catch (e) {
        scope = '';
    }
    $('ol-scope').addEventListener('change', (e) => setScope(e.target.value));
    drawLists(state);
    $('ol-settings').href = state.settingsUrl;
    $('ol-sort-by').addEventListener('change', (e) => {
        const sort = e.target.value;
        changeSort(sort, state.newestFirst.includes(sort) ? 'desc' : 'asc');
    });
    $('ol-order').addEventListener('click', () => changeSort($('ol-sort-by').value, $('ol-order').dataset.order === 'desc' ? 'asc' : 'desc'));

    let typing = null;
    const search = () => {
        clearTimeout(typing);
        const q = $('ol-search').value.trim();
        const r = parse();
        if (q === (r.params.q || '')) {
            return;
        }
        const target = '#/home' + query({ q });
        if (r.params.q) {
            // One history entry per search, not one per letter
            history.replaceState(null, '', target);
            route();
        } else {
            location.hash = target;
        }
    };
    $('ol-search').addEventListener('input', () => {
        clearTimeout(typing);
        typing = setTimeout(search, 300);
    });
    $('ol-search-form').addEventListener('submit', (e) => {
        e.preventDefault();
        search();
    });
    $('ol-more').querySelector('button').addEventListener('click', () => list && list.more && list.more());
    if ('IntersectionObserver' in window) {
        new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting) && list && list.more) {
                list.more();
            }
        }, { root: $('ol-scroll'), rootMargin: '600px' }).observe($('ol-more'));
    }

    async function refresh(force) {
        const button = $('ol-refresh');
        button.disabled = true;
        button.textContent = 'Checking…';
        try {
            let result;
            let changed = false;
            do {
                result = await api('POST', '/api/refresh', { force });
                drawLists(result);
                changed = changed || result.changed;
                force = true;
            } while (!result.complete && !result.error);
            if (result.error) {
                message(result.error, true);
            } else if (changed && !dialog.open) {
                shownList = null;
                route();
            }
        } catch (e) {
            message(e.message, true);
        } finally {
            button.disabled = false;
            button.textContent = 'Check for new books';
        }
    }
    $('ol-refresh').addEventListener('click', () => refresh(true));
    if (state.calibre) {
        $('ol-add').hidden = false;
        $('ol-add').addEventListener('click', () => drawAdd());
    }

    window.addEventListener('hashchange', route);
    route();
    refresh(false);
}());
