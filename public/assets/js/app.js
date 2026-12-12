/*
 * AeroFTP — interface navigateur (JavaScript natif, sans bibliothèque).
 *
 *  - Explorateur double panneau : « Mon espace » (stockage de la plateforme) ↔ serveur distant.
 *  - Glisser-déposer : depuis l'ordinateur (fichiers et dossiers), entre les panneaux
 *    (mise en file get/put exécutée par le worker), sur un dossier (déplacement).
 *  - Envois découpés en blocs et reprenables (offset validé par le serveur, rattrapage sur 409).
 *  - Suivi de la file de transferts (débit lissé EMA, ETA, annuler / relancer).
 */
(() => {
    'use strict';

    document.documentElement.classList.add('has-js');

    const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';
    const CSRF = meta('csrf-token');
    const BASE = meta('base-path').replace(/\/$/, '');
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    const STATE_LABELS = {
        queued: 'En attente', running: 'En cours', retrying: 'Reconnexion…', done: 'Terminé',
        skipped: 'Ignoré', failed: 'Échec', cancelled: 'Annulé', uploading: 'Envoi…',
    };
    const DIRECTION_LABELS = {
        browser_upload: '↑ Envoi navigateur', browser_download: '↓ Téléchargement navigateur',
        get: '↓ Distant → espace', put: '↑ Espace → distant',
    };
    const ACTIVE = new Set(['queued', 'running', 'retrying']);

    // ------------------------------------------------------------------ utilitaires

    function url(path, params) {
        const qs = params ? '?' + new URLSearchParams(params).toString() : '';
        return BASE + path + qs;
    }

    class ApiError extends Error {
        constructor(message, status, data) {
            super(message);
            this.status = status;
            this.data = data || {};
        }
    }

    /** Appel JSON vers l'API ; jeton CSRF dans l'en-tête X-CSRF-Token pour chaque POST. */
    async function api(method, path, { query, body, raw, signal } = {}) {
        const headers = { Accept: 'application/json' };
        if (method !== 'GET') headers['X-CSRF-Token'] = CSRF;
        let payload;
        if (raw !== undefined) {
            headers['Content-Type'] = 'application/octet-stream';
            payload = raw;
        } else if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            payload = JSON.stringify(body);
        }
        let res;
        try {
            res = await fetch(url(path, query), { method, headers, body: payload, credentials: 'same-origin', signal });
        } catch (e) {
            if (e.name === 'AbortError') throw e;
            throw new ApiError('Réseau indisponible.', 0);
        }
        let data = {};
        try { data = await res.json(); } catch { /* corps vide ou non JSON */ }
        if (res.status === 401) {
            window.location.href = url('/login');
            throw new ApiError('Session expirée.', 401, data);
        }
        if (!res.ok) throw new ApiError(data.error || `Erreur ${res.status}`, res.status, data);
        return data;
    }

    function formatBytes(n) {
        n = Number(n) || 0;
        const units = ['o', 'Kio', 'Mio', 'Gio', 'Tio'];
        let i = 0;
        while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
        return (i === 0 ? n : n.toFixed(n < 10 ? 2 : 1)) + ' ' + units[i];
    }

    function formatEta(seconds) {
        if (!isFinite(seconds) || seconds <= 0) return '';
        seconds = Math.round(seconds);
        if (seconds < 60) return seconds + ' s';
        if (seconds < 3600) return Math.floor(seconds / 60) + ' min ' + String(seconds % 60).padStart(2, '0');
        return Math.floor(seconds / 3600) + ' h ' + String(Math.floor((seconds % 3600) / 60)).padStart(2, '0');
    }

    function formatDate(ts) {
        if (!ts) return '';
        const d = new Date(ts * 1000);
        const p = (v) => String(v).padStart(2, '0');
        return `${d.getUTCFullYear()}-${p(d.getUTCMonth() + 1)}-${p(d.getUTCDate())} ${p(d.getUTCHours())}:${p(d.getUTCMinutes())}`;
    }

    function joinPath(dir, name) {
        return (dir === '/' ? '' : dir.replace(/\/$/, '')) + '/' + name;
    }

    function parentPath(p) {
        const i = p.replace(/\/$/, '').lastIndexOf('/');
        return i <= 0 ? '/' : p.slice(0, i);
    }

    function el(tag, attrs = {}, ...children) {
        const node = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') node.className = v;
            else if (k === 'text') node.textContent = v;
            else if (k.startsWith('data-') || k.startsWith('aria-') || k === 'href' || k === 'title' || k === 'draggable' || k === 'max' || k === 'value' || k === 'colspan') node.setAttribute(k, v === true ? '' : String(v));
            else node[k] = v;
        }
        for (const c of children) if (c !== null && c !== undefined) node.append(c);
        return node;
    }

    // ------------------------------------------------------------------ notifications

    function toast(message, type = 'info', ms = 5000) {
        const box = $('#toasts');
        if (!box) return;
        const t = el('div', { class: `toast glass ${type}`, role: 'status' });
        if (message instanceof Node) t.append(message); else t.textContent = message;
        box.append(t);
        setTimeout(() => t.remove(), ms);
    }

    function toastError(e) {
        if (e && e.name === 'AbortError') return;
        toast(e?.message || String(e), 'error', 7000);
    }

    // ------------------------------------------------------------------ comportements génériques

    document.addEventListener('submit', (ev) => {
        const form = ev.target.closest('form[data-confirm]');
        if (form && !window.confirm(form.dataset.confirm)) ev.preventDefault();
    });

    const protocol = $('#protocol');
    if (protocol) {
        const port = $('input[name="port"]');
        protocol.addEventListener('change', () => {
            const opt = protocol.selectedOptions[0];
            if (port && opt) port.placeholder = opt.dataset.port || '';
        });
    }

    $$('[data-test-site]').forEach((btn) => btn.addEventListener('click', async () => {
        btn.disabled = true;
        const label = btn.textContent;
        btn.textContent = 'Connexion…';
        try {
            const r = await api('POST', '/api/sites/test', { body: { id: btn.dataset.testSite } });
            toast(`Connexion réussie en ${r.ms} ms — dossier d'accueil : ${r.home}` +
                (r.features?.length ? ` — extensions : ${r.features.join(', ')}` : ''), 'success', 8000);
        } catch (e) {
            if (e.data?.kind === 'host_key') {
                toast(hostKeyMessage(btn.dataset.testSite, e.message), 'error', 10000);
            } else {
                toastError(e);
            }
        } finally {
            btn.disabled = false;
            btn.textContent = label;
        }
    }));

    function hostKeyMessage(siteId, message) {
        return el('span', {},
            (message || 'Clé d\'hôte SSH non approuvée.') + ' ',
            el('a', { href: url('/sites/hostkey', { id: siteId }), text: 'Vérifier l\'empreinte' }));
    }

    // ------------------------------------------------------------------ panneaux de l'explorateur

    const explorer = $('#explorer');

    class Pane {
        constructor(root, kind) {
            this.root = root;
            this.kind = kind; // 'local' | 'remote'
            this.rows = $('[data-rows]', root);
            this.empty = $('[data-empty]', root);
            this.crumbs = $('[data-crumbs]', root);
            this.dropTarget = $('[data-drop-target]', root);
            this.path = root.dataset.path || '/';
            this.entries = [];
            this.selected = new Set();
            this.anchor = null;
            this.siteId = '';
            this.loading = 0;
        }

        get ready() { return this.kind === 'local' || this.siteId !== ''; }

        async load(path = this.path, { refresh = false, quiet = false } = {}) {
            if (!this.ready) return;
            const token = ++this.loading;
            this.root.classList.add('loading');
            try {
                const data = this.kind === 'local'
                    ? await api('GET', '/api/local/list', { query: { path } })
                    : await api('GET', '/api/remote/list', { query: { site: this.siteId, path, refresh: refresh ? '1' : '0' } });
                if (token !== this.loading) return;
                const changedDir = data.path !== this.path;
                this.path = data.path;
                this.entries = data.entries || [];
                if (changedDir) this.selected.clear();
                const names = new Set(this.entries.map((e) => e.path));
                for (const p of this.selected) if (!names.has(p)) this.selected.delete(p);
                this.render();
                if (this.kind === 'local') {
                    history.replaceState(null, '', url('/files', { path: this.path }));
                    updateUsage(data.usage);
                } else {
                    sessionStorage.setItem('aeroftp.remote.' + this.siteId, this.path);
                }
            } catch (e) {
                if (token !== this.loading) return;
                if (this.kind === 'remote') this.showMessage(e);
                if (!quiet) {
                    if (e.data?.kind === 'host_key') toast(hostKeyMessage(this.siteId, e.message), 'error', 10000);
                    else toastError(e);
                }
            } finally {
                if (token === this.loading) this.root.classList.remove('loading');
                updateArrows();
            }
        }

        showMessage(e) {
            this.entries = [];
            this.selected.clear();
            this.rows.replaceChildren();
            this.empty.hidden = false;
            if (e?.data?.kind === 'host_key') this.empty.replaceChildren(hostKeyMessage(this.siteId, e.message));
            else this.empty.textContent = e ? e.message : 'Choisissez un site pour parcourir le serveur.';
        }

        render() {
            this.renderCrumbs();
            if (this.dropTarget) this.dropTarget.textContent = this.path;
            const frag = document.createDocumentFragment();
            if (this.path !== '/') {
                frag.append(el('tr', { class: 'row-parent', 'data-parent': '1' },
                    el('td', { colspan: this.kind === 'local' ? 3 : 4 }, el('a', { href: '#', 'data-nav': parentPath(this.path), text: '↰ ..' }))));
            }
            for (const e of this.entries) {
                const isDir = !!e.is_dir;
                const nameCell = el('td', { class: 'name' },
                    el('span', { class: 'ico ' + (isDir ? 'ico-dir' : e.is_link ? 'ico-link' : 'ico-file'), 'aria-hidden': 'true' }));
                if (isDir) {
                    nameCell.append(el('a', { href: '#', 'data-nav': e.path, text: e.name }));
                } else if (this.kind === 'local') {
                    nameCell.append(el('a', { href: url('/files/download', { path: e.path }), text: e.name, title: e.sha256 ? 'SHA-256 : ' + e.sha256 : null }));
                } else {
                    nameCell.append(el('span', { class: 'label', text: e.name, title: e.name }));
                }
                const tr = el('tr', {
                    draggable: 'true', 'data-path': e.path, 'data-name': e.name,
                    'data-dir': isDir ? '1' : '0', 'data-size': e.size || 0,
                    class: this.selected.has(e.path) ? 'selected' : null,
                },
                nameCell,
                el('td', { class: 'num', text: isDir ? '' : formatBytes(e.size) }),
                el('td', { class: 'nowrap', text: formatDate(e.mtime) }));
                if (this.kind === 'remote') tr.append(el('td', { class: 'mono small', text: e.perms || '' }));
                frag.append(tr);
            }
            this.rows.replaceChildren(frag);
            this.empty.hidden = this.entries.length > 0;
            if (!this.entries.length) {
                this.empty.textContent = this.kind === 'local'
                    ? 'Dossier vide — glissez des fichiers ici.'
                    : 'Dossier vide — glissez des fichiers ici pour les envoyer sur le serveur.';
            }
        }

        renderCrumbs() {
            const parts = this.path.split('/').filter(Boolean);
            const nodes = [el('a', { href: '#', 'data-nav': '/', text: '/' })];
            let acc = '';
            for (const p of parts) {
                acc += '/' + p;
                nodes.push(el('span', { text: '›' }), el('a', { href: '#', 'data-nav': acc, text: p }));
            }
            this.crumbs.replaceChildren(...nodes);
        }

        selectedEntries() {
            return this.entries.filter((e) => this.selected.has(e.path));
        }

        refreshSelection() {
            $$('tr[data-path]', this.rows).forEach((tr) => tr.classList.toggle('selected', this.selected.has(tr.dataset.path)));
            updateArrows();
        }

        clickRow(tr, ev) {
            const path = tr.dataset.path;
            const order = $$('tr[data-path]', this.rows).map((r) => r.dataset.path);
            if (ev.shiftKey && this.anchor && order.includes(this.anchor)) {
                const [a, b] = [order.indexOf(this.anchor), order.indexOf(path)].sort((x, y) => x - y);
                if (!(ev.ctrlKey || ev.metaKey)) this.selected.clear();
                order.slice(a, b + 1).forEach((p) => this.selected.add(p));
            } else if (ev.ctrlKey || ev.metaKey) {
                if (this.selected.has(path)) this.selected.delete(path); else this.selected.add(path);
                this.anchor = path;
            } else {
                this.selected.clear();
                this.selected.add(path);
                this.anchor = path;
            }
            this.refreshSelection();
        }

        // --- opérations
        async mkdir() {
            const name = window.prompt('Nom du nouveau dossier :');
            if (!name) return;
            try {
                await this.call('mkdir', { path: this.path, name: name.trim() });
                await this.load(this.path, { refresh: true });
            } catch (e) { toastError(e); }
        }

        async rename() {
            const [entry] = this.selectedEntries();
            if (!entry) return toast('Sélectionnez un élément à renommer.');
            const name = window.prompt('Nouveau nom :', entry.name);
            if (!name || name === entry.name) return;
            try {
                await this.call('rename', { path: entry.path, name: name.trim() });
                this.selected.clear();
                await this.load(this.path, { refresh: true });
            } catch (e) { toastError(e); }
        }

        async remove() {
            const items = this.selectedEntries();
            if (!items.length) return;
            const label = items.length === 1 ? `« ${items[0].name} »` : `${items.length} éléments`;
            const where = this.kind === 'local' ? 'de votre espace' : 'du serveur distant';
            if (!window.confirm(`Supprimer définitivement ${label} ${where} ? Les dossiers sont supprimés avec leur contenu.`)) return;
            try {
                const r = await this.call('delete', { paths: items.map((i) => i.path) });
                toast(`${r.deleted} élément(s) supprimé(s).`, 'success');
                this.selected.clear();
                await this.load(this.path, { refresh: true });
            } catch (e) { toastError(e); }
        }

        async move(paths, dest) {
            paths = paths.filter((p) => p !== dest && parentPath(p) !== dest && !dest.startsWith(p + '/'));
            if (!paths.length) return;
            try {
                await this.call('move', { paths, dest });
                toast(`${paths.length} élément(s) déplacé(s) vers ${dest}.`, 'success');
                this.selected.clear();
                await this.load(this.path, { refresh: true });
            } catch (e) { toastError(e); }
        }

        call(op, body) {
            if (this.kind === 'remote') body = { site: this.siteId, ...body };
            return api('POST', `/api/${this.kind}/${op}`, { body });
        }

        download() {
            const files = this.selectedEntries().filter((e) => !e.is_dir);
            if (!files.length) return toast('Sélectionnez un ou plusieurs fichiers (pas de dossier).');
            files.forEach((f, i) => setTimeout(() => {
                const a = el('a', { href: url('/files/download', { path: f.path }) });
                a.download = f.name;
                document.body.append(a);
                a.click();
                a.remove();
            }, i * 400));
        }
    }

    let local = null;
    let remote = null;
    let activePane = null;

    function updateUsage(bytes) {
        if (bytes === undefined || !local) return;
        const quota = Number(local.root.dataset.quota) || 0;
        const text = $('#usage-text');
        if (text) text.textContent = formatBytes(bytes) + (quota > 0 ? ' / ' + formatBytes(quota) : '');
        const bar = $('#usage-bar');
        if (bar && quota > 0) bar.value = Math.min(100, Math.round((bytes / quota) * 100));
    }

    function updateArrows() {
        if (!explorer) return;
        const put = $('.arrow-btn[data-act="put"]', explorer);
        const get = $('.arrow-btn[data-act="get"]', explorer);
        if (put) put.disabled = !(remote?.ready && local.selected.size);
        if (get) get.disabled = !(remote?.ready && remote.selected.size);
    }

    const policy = () => $('#policy')?.value || 'newer';

    async function queueTransfer(direction, paths, dest) {
        if (!remote?.ready) return toast('Choisissez d\'abord un site distant.');
        if (!paths.length) return;
        try {
            const r = await api('POST', '/api/transfers/queue', {
                body: { site: remote.siteId, direction, paths, dest, policy: policy() },
            });
            toast(r.queued
                ? `${r.queued} fichier(s) en file ${direction === 'put' ? 'vers le serveur' : 'vers votre espace'}.`
                : 'Rien à transférer.', r.queued ? 'success' : 'info');
            queue.poll(true);
        } catch (e) {
            if (e.data?.kind === 'host_key') toast(hostKeyMessage(remote.siteId, e.message), 'error', 10000);
            else toastError(e);
        }
    }

    // ------------------------------------------------------------------ glisser-déposer

    const DRAG_TYPE = 'application/x-aeroftp';
    let dragging = null; // { pane, paths } pour les glisser internes

    /** Lit récursivement les éléments déposés (dossiers via webkitGetAsEntry). */
    async function collectDropped(dataTransfer) {
        const out = []; // { file, relative }
        const entries = [];
        for (const item of Array.from(dataTransfer.items || [])) {
            if (item.kind !== 'file') continue;
            const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
            if (entry) entries.push(entry);
            else { const f = item.getAsFile(); if (f) out.push({ file: f, relative: f.name }); }
        }
        if (!entries.length && !out.length) {
            for (const f of Array.from(dataTransfer.files || [])) out.push({ file: f, relative: f.name });
            return out;
        }
        const readAll = (reader) => new Promise((resolve, reject) => {
            const acc = [];
            const next = () => reader.readEntries((batch) => {
                if (!batch.length) resolve(acc); else { acc.push(...batch); next(); }
            }, reject);
            next();
        });
        const walk = async (entry, prefix) => {
            if (entry.isFile) {
                const file = await new Promise((res, rej) => entry.file(res, rej));
                out.push({ file, relative: prefix + file.name });
            } else if (entry.isDirectory) {
                const children = await readAll(entry.createReader());
                if (!children.length) out.push({ dir: true, relative: prefix + entry.name });
                for (const c of children) await walk(c, prefix + entry.name + '/');
            }
        };
        for (const e of entries) await walk(e, '');
        return out;
    }

    function dropTargetDir(pane, ev) {
        const row = ev.target.closest('tr[data-path]');
        if (row && row.dataset.dir === '1') return { dir: row.dataset.path, row };
        const crumb = ev.target.closest('[data-nav]');
        if (crumb && pane.root.contains(crumb)) return { dir: crumb.dataset.nav, row: crumb };
        return { dir: pane.path, row: null };
    }

    function clearDropMarks() {
        $$('.drop-over').forEach((n) => n.classList.remove('drop-over'));
        $$('.pane.drag-active').forEach((n) => n.classList.remove('drag-active'));
    }

    function bindDnD(pane) {
        const root = pane.root;
        const accepts = (ev) => {
            const types = Array.from(ev.dataTransfer?.types || []);
            return types.includes('Files') || types.includes(DRAG_TYPE);
        };

        root.addEventListener('dragstart', (ev) => {
            const tr = ev.target.closest?.('tr[data-path]');
            if (!tr) return;
            if (!pane.selected.has(tr.dataset.path)) {
                pane.selected.clear();
                pane.selected.add(tr.dataset.path);
                pane.anchor = tr.dataset.path;
                pane.refreshSelection();
            }
            const paths = [...pane.selected];
            dragging = { pane, paths };
            ev.dataTransfer.effectAllowed = 'copyMove';
            ev.dataTransfer.setData(DRAG_TYPE, JSON.stringify({ pane: pane.kind, paths }));
            ev.dataTransfer.setData('text/plain', paths.join('\n'));
            $$('tr[data-path]', pane.rows).forEach((r) => r.classList.toggle('dragging', pane.selected.has(r.dataset.path)));
        });

        root.addEventListener('dragend', () => {
            dragging = null;
            $$('tr.dragging').forEach((r) => r.classList.remove('dragging'));
            clearDropMarks();
        });

        root.addEventListener('dragover', (ev) => {
            if (!accepts(ev)) return;
            if (pane.kind === 'remote' && !pane.ready) return;
            ev.preventDefault();
            const internal = dragging && dragging.pane === pane;
            ev.dataTransfer.dropEffect = internal ? 'move' : 'copy';
            root.classList.add('drag-active');
            $$('.drop-over', root).forEach((n) => n.classList.remove('drop-over'));
            const { row } = dropTargetDir(pane, ev);
            if (row && !(internal && dragging.paths.includes(row.dataset?.path))) row.classList.add('drop-over');
        });

        root.addEventListener('dragleave', (ev) => {
            if (!root.contains(ev.relatedTarget)) {
                root.classList.remove('drag-active');
                $$('.drop-over', root).forEach((n) => n.classList.remove('drop-over'));
            }
        });

        root.addEventListener('drop', async (ev) => {
            if (!accepts(ev)) return;
            ev.preventDefault();
            const { dir, row } = dropTargetDir(pane, ev);
            clearDropMarks();
            const types = Array.from(ev.dataTransfer.types);

            // 1. Glisser interne (entre panneaux ou vers un dossier du même panneau)
            if (types.includes(DRAG_TYPE) && dragging) {
                const src = dragging;
                dragging = null;
                if (src.pane === pane) {
                    if (row || dir !== pane.path) await pane.move(src.paths, dir);
                } else if (src.pane.kind === 'local') {
                    await queueTransfer('put', src.paths, dir);
                } else {
                    await queueTransfer('get', src.paths, dir);
                }
                return;
            }

            // 2. Fichiers et dossiers déposés depuis l'ordinateur
            if (types.includes('Files')) {
                let items;
                try {
                    items = await collectDropped(ev.dataTransfer);
                } catch (e) {
                    return toastError(e);
                }
                if (!items.length) return;
                if (pane.kind === 'local') {
                    uploads.enqueue(items, dir);
                } else {
                    // Vers le serveur : envoi dans « Mon espace », puis mise en file « put ».
                    const stage = local.path;
                    const siteId = pane.siteId;
                    toast(`Envoi de ${items.length} élément(s) dans « Mon espace » (${stage}), puis vers le serveur (${dir}).`);
                    uploads.enqueue(items, stage, async (results) => {
                        // Éléments de premier niveau effectivement présents dans l'espace.
                        const paths = new Set();
                        for (const r of results) {
                            if (!r.ok) continue;
                            const top = r.relative.split('/')[0];
                            paths.add(r.relative.includes('/') || !r.dest ? joinPath(stage, top) : r.dest);
                        }
                        if (!paths.size) return;
                        if (remote.siteId !== siteId) return toast('Site changé : transfert vers le serveur non planifié.', 'error');
                        await queueTransfer('put', [...paths], dir);
                    });
                }
            }
        });
    }

    // ------------------------------------------------------------------ envois découpés et reprenables

    const uploads = {
        pending: [],
        running: 0,
        concurrency: 3,
        rows: new Map(), // id local → { tr, … }
        seq: 0,

        enqueue(items, dir, onBatchDone) {
            const batch = { remaining: 0, results: [], onBatchDone };
            const dirs = items.filter((i) => i.dir);
            const files = items.filter((i) => !i.dir);
            // Dossiers vides : créés directement.
            dirs.forEach((d) => this.mkdirs(dir, d.relative));
            for (const it of files) {
                const job = this.createJob(it.file, it.relative, dir, batch);
                batch.remaining++;
                this.pending.push(job);
            }
            if (!files.length && onBatchDone) onBatchDone([]);
            queue.render();
            this.pump();
        },

        async mkdirs(base, relative) {
            let cur = base;
            for (const seg of relative.split('/')) {
                try { await api('POST', '/api/local/mkdir', { body: { path: cur, name: seg } }); } catch { /* existe déjà */ }
                cur = joinPath(cur, seg);
            }
            local?.load(local.path, { quiet: true });
        },

        createJob(file, relative, dir, batch) {
            const job = {
                key: 'u' + (++this.seq), file, relative, dir, batch,
                state: 'queued', offset: 0, id: null, rate: 0, error: '',
                controller: new AbortController(), cancelled: false,
            };
            const progress = el('progress', { max: Math.max(1, file.size), value: 0 });
            const pct = el('span', { class: 'pct' });
            const cancel = el('button', { class: 'btn btn-ghost btn-sm', text: 'Annuler', type: 'button' });
            cancel.addEventListener('click', () => this.cancel(job));
            job.ui = {
                progress, pct, cancel,
                rate: el('td', { class: 'num' }), eta: el('td', { class: 'num' }),
                state: el('span', { class: 'state state-queued', text: STATE_LABELS.queued }),
            };
            const cells = [
                el('td', { title: joinPath(dir, relative), text: relative }),
                el('td', { text: DIRECTION_LABELS.browser_upload }),
            ];
            if (queue.withSite) cells.push(el('td', { text: '—' }));
            cells.push(el('td', {}, progress, ' ', pct), job.ui.rate, job.ui.eta, el('td', {}, job.ui.state), el('td', {}, cancel));
            job.tr = el('tr', { 'data-upload': job.key }, ...cells);
            this.rows.set(job.key, job);
            return job;
        },

        setState(job, state, text) {
            job.state = state;
            job.ui.state.className = 'state state-' + (state === 'running' ? 'uploading' : state);
            job.ui.state.textContent = text || STATE_LABELS[state === 'running' ? 'uploading' : state] || state;
            if (!['queued', 'running', 'retrying'].includes(state)) {
                job.ui.cancel.hidden = true;
                job.ui.rate.textContent = '';
                job.ui.eta.textContent = '';
                if (job.error) job.ui.state.title = job.error;
                setTimeout(() => { this.rows.delete(job.key); queue.render(); }, state === 'done' ? 4000 : 20000);
            }
        },

        updateProgress(job) {
            const total = job.file.size;
            job.ui.progress.value = job.offset;
            job.ui.pct.textContent = total ? Math.floor((job.offset / total) * 100) + ' %' : '';
            job.ui.rate.textContent = job.rate > 0 ? formatBytes(job.rate) + '/s' : '';
            job.ui.eta.textContent = job.rate > 0 ? formatEta((total - job.offset) / job.rate) : '';
        },

        pump() {
            while (this.running < this.concurrency && this.pending.length) {
                const job = this.pending.shift();
                if (job.cancelled) continue;
                this.running++;
                this.run(job).finally(() => {
                    this.running--;
                    this.finishOne(job);
                    this.pump();
                });
            }
        },

        finishOne(job) {
            const b = job.batch;
            b.results.push({ ok: job.state === 'done' || job.state === 'skipped', relative: job.relative, dest: job.dest, state: job.state });
            if (--b.remaining === 0) {
                local?.load(local.path, { quiet: true });
                const done = b.results.filter((r) => r.state === 'done').length;
                const failed = b.results.filter((r) => r.state === 'failed').length;
                if (b.results.length > 1 || failed) {
                    toast(`Envoi terminé : ${done} réussi(s)` + (failed ? `, ${failed} en échec` : '') + '.', failed ? 'error' : 'success');
                }
                if (b.onBatchDone) Promise.resolve(b.onBatchDone(b.results)).catch(toastError);
            }
        },

        async run(job) {
            const signal = job.controller.signal;
            const maxAttempts = 6;
            let attempt = 0;
            try {
                this.setState(job, 'running');
                const init = await api('POST', '/api/upload/init', {
                    body: { dir: job.dir, name: job.relative, size: job.file.size, mtime: job.file.lastModified || 0, policy: policy() },
                    signal,
                });
                if (init.skipped) {
                    job.offset = job.file.size;
                    this.updateProgress(job);
                    this.setState(job, 'skipped', 'Ignoré');
                    job.ui.state.title = init.reason || '';
                    return;
                }
                job.id = init.transfer_id;
                job.dest = init.dest;
                job.offset = init.offset || 0;
                const chunkSize = init.chunk_size || Number(explorer?.dataset.chunkSize) || 1048576;
                this.updateProgress(job);

                while (job.offset < job.file.size) {
                    const end = Math.min(job.file.size, job.offset + chunkSize);
                    const started = performance.now();
                    try {
                        const r = await api('POST', '/api/upload/chunk', {
                            query: { id: job.id, offset: job.offset }, raw: job.file.slice(job.offset, end), signal,
                        });
                        const sent = r.offset - job.offset;
                        const secs = Math.max(0.001, (performance.now() - started) / 1000);
                        const inst = sent / secs;
                        job.rate = job.rate ? 0.25 * inst + 0.75 * job.rate : inst; // EMA, α = 0,25
                        job.offset = r.offset;
                        attempt = 0;
                        if (job.state !== 'running') this.setState(job, 'running');
                        this.updateProgress(job);
                    } catch (e) {
                        if (e.name === 'AbortError') throw e;
                        if (e.status === 409 && typeof e.data.offset === 'number') {
                            job.offset = e.data.offset; // recalage sur l'octet validé par le serveur
                            continue;
                        }
                        const transient = e.status === 0 || e.status === 409 || e.status >= 500;
                        if (!transient || ++attempt >= maxAttempts) throw e;
                        const delay = Math.min(30, 2 ** attempt) * 1000 * (0.8 + Math.random() * 0.4);
                        this.setState(job, 'retrying', `Nouvel essai (${attempt}/${maxAttempts - 1})…`);
                        await sleep(delay);
                    }
                }
                const done = await api('POST', '/api/upload/complete', { body: { id: job.id }, signal });
                job.dest = done.path || job.dest;
                this.setState(job, 'done');
                job.ui.state.title = done.sha256 ? 'SHA-256 : ' + done.sha256 : '';
            } catch (e) {
                if (e.name === 'AbortError' || job.cancelled) {
                    this.setState(job, 'cancelled');
                    return;
                }
                job.error = e.message;
                this.setState(job, 'failed');
                toast(`${job.relative} : ${e.message}`, 'error', 8000);
            }
        },

        async cancel(job) {
            job.cancelled = true;
            job.controller.abort();
            if (job.state === 'queued') {
                this.pending = this.pending.filter((j) => j !== job);
                this.setState(job, 'cancelled');
                this.finishOne(job);
            }
            if (job.id) {
                try { await api('POST', '/api/upload/abort', { body: { id: job.id } }); } catch { /* déjà terminé */ }
            }
        },

        activeIds() {
            return new Set([...this.rows.values()].filter((j) => j.id).map((j) => j.id));
        },

        busy() {
            return [...this.rows.values()].some((j) => ['queued', 'running', 'retrying'].includes(j.state));
        },
    };

    window.addEventListener('beforeunload', (ev) => {
        if (uploads.busy()) { ev.preventDefault(); ev.returnValue = ''; }
    });

    // ------------------------------------------------------------------ file de transferts

    const queue = {
        tbody: $('#queue-rows'),
        emptyMsg: $('#queue-empty'),
        stats: $('#global-stats'),
        withSite: !!$('#transfers-page'),
        transfers: [],
        known: new Map(), // id → state précédent
        timer: null,
        first: true,

        async poll(soon = false) {
            clearTimeout(this.timer);
            if (!this.tbody) return;
            if (soon) await sleep(300);
            let active = false;
            try {
                const data = await api('GET', '/api/transfers');
                this.transfers = data.transfers;
                active = data.stats.active + data.stats.queued > 0;
                this.detectFinished();
                this.renderStats(data.stats);
                this.render();
            } catch (e) {
                if (e.status !== 401) console.warn(e);
            }
            const delay = document.hidden ? 15000 : (active || uploads.busy() ? 1500 : 6000);
            this.timer = setTimeout(() => this.poll(), delay);
        },

        detectFinished() {
            let refreshLocal = false;
            let refreshRemote = false;
            for (const t of this.transfers) {
                const prev = this.known.get(t.id);
                if (!this.first && prev !== undefined && ACTIVE.has(prev) && t.state === 'done') {
                    if (t.direction === 'get') refreshLocal = true;
                    if (t.direction === 'put') refreshRemote = true;
                }
                if (!this.first && prev !== undefined && ACTIVE.has(prev) && t.state === 'failed') {
                    toast(`Échec : ${t.source} — ${t.error || 'erreur inconnue'}`, 'error', 8000);
                }
                this.known.set(t.id, t.state);
            }
            this.first = false;
            if (refreshLocal && local) local.load(local.path, { quiet: true });
            if (refreshRemote && remote?.ready) remote.load(remote.path, { refresh: true, quiet: true });
        },

        renderStats(s) {
            if (!this.stats) return;
            const parts = [];
            if (s.active) parts.push(`${s.active} en cours`);
            if (s.queued) parts.push(`${s.queued} en attente`);
            if (s.rate > 0) parts.push(formatBytes(s.rate) + '/s');
            if (s.remaining > 0) parts.push('reste ' + formatBytes(s.remaining) + (s.rate > 0 ? ' (' + formatEta(s.remaining / s.rate) + ')' : ''));
            this.stats.textContent = parts.length ? parts.join(' · ') : 'Aucun transfert actif';
        },

        render() {
            if (!this.tbody) return;
            const hide = uploads.activeIds();
            const frag = document.createDocumentFragment();
            for (const job of uploads.rows.values()) frag.append(job.tr);
            for (const t of this.transfers) {
                if (hide.has(t.id)) continue;
                frag.append(this.row(t));
            }
            this.tbody.replaceChildren(frag);
            if (this.emptyMsg) this.emptyMsg.hidden = this.tbody.children.length > 0;
        },

        row(t) {
            const total = Math.max(1, t.total);
            const pct = t.total ? Math.floor((t.acked / t.total) * 100) : (t.state === 'done' ? 100 : 0);
            const active = t.state === 'running';
            const name = t.direction === 'browser_download' ? t.source : `${t.source} → ${t.dest}`;
            const state = el('span', { class: 'state state-' + t.state, text: STATE_LABELS[t.state] || t.state });
            if (t.error) state.title = t.error;
            if (t.state === 'retrying' && t.next) state.title = (t.error ? t.error + ' — ' : '') + 'prochain essai : ' + t.next + ' UTC';
            if (t.state === 'done' && t.sha256) state.title = 'SHA-256 : ' + t.sha256;
            const actions = el('td', { class: 'row-actions' });
            if (ACTIVE.has(t.state)) actions.append(this.button('Annuler', 'cancel', t.id));
            if (t.state === 'failed' || t.state === 'cancelled') {
                if (t.direction === 'get' || t.direction === 'put') actions.append(this.button('Relancer', 'retry', t.id));
            }
            const cells = [
                el('td', { title: `${t.source} → ${t.dest}`, text: name }),
                el('td', { class: 'nowrap', text: DIRECTION_LABELS[t.direction] || t.direction }),
            ];
            if (this.withSite) cells.push(el('td', { text: t.site || '—' }));
            cells.push(
                el('td', {}, el('progress', { max: total, value: Math.min(t.acked, total) }), ' ',
                    el('span', { class: 'pct', text: `${pct} % · ${formatBytes(t.acked)} / ${formatBytes(t.total)}` })),
                el('td', { class: 'num', text: active && t.rate > 0 ? formatBytes(t.rate) + '/s' : '' }),
                el('td', { class: 'num', text: active && t.rate > 0 ? formatEta((t.total - t.acked) / t.rate) : '' }),
                el('td', {}, state, t.attempts > 1 ? el('span', { class: 'muted small', text: ` ×${t.attempts}` }) : null),
                actions,
            );
            return el('tr', { 'data-transfer': t.id }, ...cells);
        },

        button(label, action, id) {
            const b = el('button', { class: 'btn btn-ghost btn-sm', type: 'button', text: label, 'data-transfer-action': action, 'data-id': id });
            return b;
        },
    };

    document.addEventListener('click', async (ev) => {
        const b = ev.target.closest('[data-transfer-action]');
        if (!b) return;
        b.disabled = true;
        try {
            await api('POST', '/api/transfers/' + b.dataset.transferAction, { body: { id: b.dataset.id } });
        } catch (e) { toastError(e); }
        queue.poll();
    });

    $$('[data-act="clear"]').forEach((b) => b.addEventListener('click', async () => {
        try {
            await api('POST', '/api/transfers/clear', { body: {} });
            for (const [k, j] of uploads.rows) if (!['queued', 'running', 'retrying'].includes(j.state)) uploads.rows.delete(k);
            queue.poll();
        } catch (e) { toastError(e); }
    }));

    document.addEventListener('visibilitychange', () => { if (!document.hidden) queue.poll(); });

    // ------------------------------------------------------------------ initialisation de l'explorateur

    if (explorer) {
        local = new Pane($('#pane-local'), 'local');
        remote = new Pane($('#pane-remote'), 'remote');
        remote.path = '';
        const panes = [local, remote];

        // Le panneau local est déjà rendu côté serveur : on récupère la liste via l'API pour l'état JS.
        local.load(local.path);

        const siteSelect = $('#site-select');
        const chooseSite = (id) => {
            remote.siteId = id;
            remote.selected.clear();
            remote.loading++;
            if (!id) {
                remote.crumbs.replaceChildren();
                remote.showMessage(null);
                updateArrows();
                return;
            }
            sessionStorage.setItem('aeroftp.site', id);
            const opt = siteSelect.selectedOptions[0];
            if (opt && opt.dataset.trusted === '0') {
                remote.crumbs.replaceChildren();
                remote.showMessage({ message: 'La clé d\'hôte SSH de ce serveur n\'a pas encore été approuvée.', data: { kind: 'host_key' } });
                updateArrows();
                return;
            }
            remote.showMessage({ message: 'Connexion…', data: {} });
            remote.load(sessionStorage.getItem('aeroftp.remote.' + id) || '');
        };
        if (siteSelect) {
            siteSelect.addEventListener('change', () => chooseSite(siteSelect.value));
            const saved = sessionStorage.getItem('aeroftp.site');
            if (saved && $(`option[value="${CSS.escape(saved)}"]`, siteSelect)) {
                siteSelect.value = saved;
                chooseSite(saved);
            }
        }

        for (const pane of panes) {
            bindDnD(pane);

            pane.root.addEventListener('mousedown', () => { activePane = pane; });

            pane.root.addEventListener('click', (ev) => {
                const nav = ev.target.closest('[data-nav]');
                if (nav && pane.root.contains(nav)) {
                    ev.preventDefault();
                    pane.load(nav.dataset.nav);
                    return;
                }
                const act = ev.target.closest('[data-act]');
                if (act && pane.root.contains(act)) {
                    ev.preventDefault();
                    if (!pane.ready) return toast('Choisissez d\'abord un site distant.');
                    switch (act.dataset.act) {
                        case 'up': return pane.load(parentPath(pane.path));
                        case 'refresh': return pane.load(pane.path, { refresh: true });
                        case 'mkdir': return pane.mkdir();
                        case 'rename': return pane.rename();
                        case 'delete': return pane.remove();
                        case 'download': return pane.download();
                    }
                    return;
                }
                const tr = ev.target.closest('tr[data-path]');
                if (tr && !ev.target.closest('a')) pane.clickRow(tr, ev);
                else if (!tr && ev.target.closest('.table-wrap') && !ev.ctrlKey && !ev.metaKey) {
                    pane.selected.clear();
                    pane.refreshSelection();
                }
            });

            pane.root.addEventListener('dblclick', (ev) => {
                const tr = ev.target.closest('tr[data-path]');
                if (!tr) return;
                if (tr.dataset.dir === '1') return pane.load(tr.dataset.path);
                if (pane.kind === 'remote') queueTransfer('get', [tr.dataset.path], local.path);
                else if (remote.ready) queueTransfer('put', [tr.dataset.path], remote.path);
            });
        }

        // Sélecteurs de fichiers / dossiers
        $$('input[data-upload]', local.root).forEach((input) => input.addEventListener('change', () => {
            const items = Array.from(input.files).map((f) => ({ file: f, relative: f.webkitRelativePath || f.name }));
            if (items.length) uploads.enqueue(items, local.path);
            input.value = '';
        }));

        // Flèches entre panneaux
        $('.arrow-btn[data-act="put"]', explorer)?.addEventListener('click', () => queueTransfer('put', [...local.selected], remote.path));
        $('.arrow-btn[data-act="get"]', explorer)?.addEventListener('click', () => queueTransfer('get', [...remote.selected], local.path));

        // Raccourcis clavier
        document.addEventListener('keydown', (ev) => {
            if (ev.target.closest('input, select, textarea') || !activePane) return;
            const pane = activePane;
            if (ev.key === 'F2') { ev.preventDefault(); pane.rename(); }
            else if (ev.key === 'Delete') { ev.preventDefault(); pane.remove(); }
            else if (ev.key === 'Backspace') { ev.preventDefault(); pane.load(parentPath(pane.path)); }
            else if (ev.key === 'Enter') {
                const [e] = pane.selectedEntries();
                if (e?.is_dir) pane.load(e.path);
            } else if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'a') {
                ev.preventDefault();
                pane.entries.forEach((e) => pane.selected.add(e.path));
                pane.refreshSelection();
            } else if (ev.key === 'Escape') {
                pane.selected.clear();
                pane.refreshSelection();
            }
        });

        // Empêche le navigateur d'ouvrir un fichier lâché hors des zones de dépôt.
        window.addEventListener('dragover', (ev) => ev.preventDefault());
        window.addEventListener('drop', (ev) => { ev.preventDefault(); clearDropMarks(); });
    }

    if (queue.tbody) queue.poll();
})();
