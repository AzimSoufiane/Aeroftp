/*
 * AeroFTP — onglet « Serveur FTP / SFTP » : sites, explorateur à deux panneaux et file de transferts.
 *
 * Rien ne transite par le navigateur : la page demande, les workers du service (bin/ftp-worker.php)
 * transfèrent. On peut donc la fermer sans rien interrompre. app.js (PC à PC) est indépendant.
 */
(() => {
    'use strict';

    const TOKEN = document.querySelector('meta[name="aeroftp-token"]').content;
    const PROTOCOLS = { sftp: ['SFTP (SSH)', 22], ftps: ['FTPS explicite', 21], ftps_implicit: ['FTPS implicite', 990], ftp: ['FTP simple', 21] };
    const PAGE = 500;                       // lignes affichées d'un coup dans un panneau
    const DRAG = 'application/x-aeroftp';   // glisser d'un panneau à l'autre
    const $ = (s, r = document) => r.querySelector(s);
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    let state = null;       // dernière réponse de /api/ftp/state
    let site = null;        // site ouvert dans le panneau distant
    let visible = false;    // onglet affiché

    // ------------------------------------------------------------------ utilitaires
    function el(tag, attrs = {}, ...children) {
        const n = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') n.className = v;
            else if (k === 'text') n.textContent = v;
            else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
            else n.setAttribute(k, v === true ? '' : String(v));
        }
        n.append(...children.filter((c) => c !== null && c !== undefined && c !== false));
        return n;
    }
    const button = (text, onclick, cls = '', title = null) => el('button', { type: 'button', class: 'btn btn-sm ' + cls, text, title, onclick });

    function bytes(n) {
        n = Number(n) || 0;
        const u = ['o', 'Ko', 'Mo', 'Go', 'To'];
        let i = 0;
        while (n >= 1000 && i < u.length - 1) { n /= 1000; i++; }
        return (i === 0 ? n : n.toFixed(n < 10 ? 2 : n < 100 ? 1 : 0)) + ' ' + u[i];
    }
    function duration(sec) {
        sec = Math.max(1, Math.round(sec));
        if (sec < 60) return sec + ' s';
        if (sec < 3600) return Math.floor(sec / 60) + ' min ' + String(sec % 60).padStart(2, '0') + ' s';
        return Math.floor(sec / 3600) + ' h ' + String(Math.floor((sec % 3600) / 60)).padStart(2, '0');
    }
    const date = (t) => (t ? new Date(t * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
    const parent = (p) => p.slice(0, Math.max(1, p.lastIndexOf('/')));
    const base = (p) => p.slice(p.lastIndexOf('/') + 1);
    const plural = (n, one, many) => `${n.toLocaleString('fr-FR')} ${n > 1 ? many : one}`;

    function toast(msg, type = 'info', ms = 6000) {
        const t = el('div', { class: `toast glass ${type}`, text: msg });
        $('#toasts').append(t);
        setTimeout(() => t.remove(), ms);
    }
    const report = (e) => toast(e.message, 'error', 9000);

    // ------------------------------------------------------------------ API
    class ApiError extends Error {
        constructor(msg, kind = '') { super(msg); this.kind = kind; }
    }

    async function api(method, route, body) {
        let res;
        try {
            res = await fetch('/api/ftp/' + route, {
                method,
                headers: { 'X-AeroFTP-Token': TOKEN, ...(body ? { 'Content-Type': 'application/json' } : {}) },
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch {
            throw new ApiError('AeroFTP ne répond plus. Relancez-le puis rechargez cette page.', 'offline');
        }
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new ApiError(data.error || `Erreur ${res.status}`);
        return data;
    }

    /** Demande faite aux workers, puis attente du résultat. */
    async function job(action, args) {
        const { id } = await api('POST', 'job', { action, ...args });
        for (let wait = 60; ; wait = Math.min(700, wait * 1.4)) {
            await sleep(wait);
            const j = await api('GET', 'job?id=' + id);
            if (j.state === 'done') return { ...j.result, job: id };
            if (j.state === 'failed') throw new ApiError(j.error, j.kind);
        }
    }

    /** Opération sur un serveur ; fait approuver sa clé SSH si besoin, puis recommence. */
    async function remote(action, s, args = {}) {
        try {
            return await job(action, { site: s.id, ...args });
        } catch (e) {
            if (!['host_key_unknown', 'host_key'].includes(e.kind) || !await approveKey(s)) throw e;
            return job(action, { site: s.id, ...args });
        }
    }

    // ------------------------------------------------------------------ boîtes de dialogue
    /** Affiche une boîte ; rend la valeur du bouton choisi, ou null si l'on ferme. */
    function dialog(title, content, buttons) {
        return new Promise((resolve) => {
            const d = el('dialog', { 'aria-label': title }, el('h2', { text: title }), ...content,
                el('div', { class: 'actions' }, ...buttons.map((b) => el('button', { type: 'button', class: 'btn ' + (b.class || ''), text: b.text, autofocus: b.focus, onclick: () => d.close(b.value) }))));
            d.addEventListener('close', () => { d.remove(); resolve(d.returnValue || null); });
            document.body.append(d);
            d.showModal();
        });
    }
    const confirmBox = async (title, content, ok, danger = true) => await dialog(title, content, [
        { text: 'Annuler', class: 'btn-ghost', focus: true }, { text: ok, class: danger ? 'btn-danger' : 'btn-primary', value: 'ok' }]) === 'ok';

    /** Formulaire : submit(valeurs, bouton) enregistre ; la boîte reste ouverte avec l'erreur s'il échoue. */
    function formBox(title, fields, buttons, submit) {
        return new Promise((resolve) => {
            const error = el('p', { class: 'error-text', role: 'alert', hidden: true });
            let result = null;
            const form = el('form', {}, ...fields, error, el('div', { class: 'actions' },
                el('button', { type: 'button', class: 'btn btn-ghost', text: 'Annuler', onclick: () => d.close() }),
                ...buttons.map((b) => el('button', { class: 'btn ' + (b.class || ''), text: b.text, value: b.value }))));
            const d = el('dialog', { 'aria-label': title }, el('h2', { text: title }), form);
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const all = form.querySelectorAll('button');
                all.forEach((b) => { b.disabled = true; });
                try {
                    result = await submit(form.elements, e.submitter?.value);
                    d.close();
                } catch (err) {
                    error.textContent = err.message;
                    error.hidden = false;
                    all.forEach((b) => { b.disabled = false; });
                }
            });
            d.addEventListener('close', () => { d.remove(); resolve(result); });
            document.body.append(d);
            d.showModal();
        });
    }

    function askName(title, value, ok, submit) {
        const input = el('input', { name: 'nom', value, required: true, autocomplete: 'off', 'aria-label': title });
        const p = formBox(title, [input], [{ text: ok, class: 'btn-primary' }], async (f) => { await submit(f.nom.value); return true; });
        const dot = value.lastIndexOf('.');
        input.focus();
        input.setSelectionRange(0, dot > 0 ? dot : value.length); // renommer sans toucher à l'extension
        return p;
    }

    // ------------------------------------------------------------------ sites
    async function approveKey(s) {
        const k = await job('host_key', { site: s.id });
        const where = el('p', {}, 'Serveur : ', el('strong', { text: `${k.host}:${k.port}` }));
        const now = el('code', { class: 'key', text: k.fingerprint });
        if (k.known === k.fingerprint) return true;
        const changed = k.known !== null;
        const ok = changed
            ? await confirmBox('⚠ La clé de ce serveur a changé', [where,
                el('p', { text: 'Le serveur a peut-être été réinstallé, mais quelqu\'un peut aussi intercepter la connexion. Ne continuez que si son administrateur confirme cette nouvelle empreinte.' }),
                el('p', { text: 'Empreinte approuvée auparavant :' }), el('code', { class: 'key', text: k.known }),
                el('p', { text: 'Empreinte présentée maintenant :' }), now], 'Remplacer la clé approuvée')
            : await confirmBox('Première connexion à ce serveur', [where,
                el('p', { text: 'Vérifiez que cette empreinte est bien celle de votre serveur (demandez-la à son administrateur) :' }), now,
                el('p', { class: 'muted small', text: 'Elle sera mémorisée. Si elle change un jour, la connexion sera bloquée.' })], 'Approuver et continuer', false);
        if (!ok) return false;
        await api('POST', 'site/approve', { id: s.id, job: k.job, replace: changed });
        return true;
    }

    async function editSite(s = null) {
        const field = (label, input, hint) => el('label', { class: 'field' }, el('span', { class: 'small muted', text: label }), input, hint ? el('span', { class: 'small muted', text: hint }) : null);
        const input = (name, value, attrs = {}) => el('input', { name, value: value ?? '', autocomplete: 'off', spellcheck: 'false', ...attrs });
        const protocol = el('select', { name: 'protocol' }, ...Object.entries(PROTOCOLS).map(([k, [text]]) => el('option', { value: k, text, selected: k === (s?.protocol || 'sftp') })));
        const port = input('port', s?.port ?? 22, { type: 'number', min: 1, max: 65535, required: true });
        const verify = input('verify_tls', '', { type: 'checkbox', checked: s ? s.verify_tls : true });
        const tls = el('div', {}, el('label', { class: 'check' }, verify, el('span', { text: 'Vérifier le certificat du serveur (recommandé)' })));
        const tlsWarning = el('p', { class: 'warn-text small', text: '⚠ Sans vérification, quelqu\'un peut se faire passer pour ce serveur et lire votre mot de passe.' });
        tls.append(tlsWarning);
        const plain = el('p', { class: 'warn-text', text: '⚠ Non chiffré : le mot de passe et les fichiers circulent en clair. Préférez SFTP ou FTPS si le serveur le propose.' });
        let previous = protocol.value;
        const refresh = () => {
            if (Number(port.value) === PROTOCOLS[previous][1] || port.value === '') port.value = PROTOCOLS[protocol.value][1];
            previous = protocol.value;
            plain.hidden = protocol.value !== 'ftp';
            tls.hidden = !protocol.value.startsWith('ftps');
            tlsWarning.hidden = verify.checked;
        };
        protocol.addEventListener('change', refresh);
        verify.addEventListener('change', refresh);
        refresh();
        let test = false;
        const saved = await formBox(s ? 'Modifier le serveur' : 'Ajouter un serveur', [
            field('Protocole', protocol), plain,
            el('div', { class: 'row' }, field('Adresse du serveur', input('host', s?.host, { required: true, placeholder: 'ex. ftp.exemple.com' })), field('Port', port)),
            field('Identifiant', input('username', s?.username), 'Vide : connexion anonyme (FTP et FTPS seulement).'),
            field('Mot de passe', input('password', '', { type: 'password', autocomplete: 'new-password' }), s?.has_password ? 'Laissez vide pour garder le mot de passe enregistré.' : 'Enregistré chiffré sur ce PC.'),
            field('Nom affiché (facultatif)', input('name', s?.name)),
            field('Dossier distant de départ (facultatif)', input('remote_dir', s?.remote_dir, { placeholder: 'ex. /www' })),
            tls,
        ], [{ text: 'Enregistrer', value: 'save' }, { text: 'Enregistrer et tester', value: 'test', class: 'btn-primary' }], async (f, which) => {
            test = which === 'test';
            return (await api('POST', 'site', {
                ...(s ? { id: s.id } : {}), protocol: f.protocol.value, host: f.host.value, port: f.port.value, username: f.username.value,
                password: f.password.value, name: f.name.value, remote_dir: f.remote_dir.value, verify_tls: f.verify_tls.checked,
            })).site;
        });
        if (!saved) return;
        await poll();
        if (site?.id === saved.id) { site = saved; right.load(); }
        if (test) testSite(saved);
    }

    async function testSite(s) {
        toast(`Test de ${s.name}…`, 'info', 2500);
        try {
            const r = await remote('test', s);
            toast(`${s.name} : connexion réussie (dossier ${r.home}).`, 'success');
        } catch (e) { toast(`${s.name} : ${e.message}`, 'error', 10000); }
        poll();
    }

    async function removeSite(s) {
        if (!await confirmBox('Supprimer ce serveur ?', [el('p', { text: `« ${s.name} » et son mot de passe seront effacés de ce PC. Les fichiers du serveur ne sont pas touchés.` })], 'Supprimer')) return;
        try {
            await api('POST', 'site/delete', { id: s.id });
            if (site?.id === s.id) openSite(null);
        } catch (e) { report(e); }
        poll();
    }

    function openSite(s) {
        site = s;
        right.reset();
        if (s) right.load();
        sitesKey = '';
        renderSites();
    }

    const security = (s) => (s.encrypted
        ? el('span', { class: 'badge' + (s.protocol !== 'sftp' && !s.verify_tls ? ' warn' : ''), text: PROTOCOLS[s.protocol][0] + (s.protocol !== 'sftp' && !s.verify_tls ? ' — certificat non vérifié' : '') })
        : el('span', { class: 'badge warn', text: '⚠ FTP — non chiffré' }));

    let sitesKey = '';
    function renderSites() {
        const key = JSON.stringify([state.sites, site?.id]);
        if (key === sitesKey) return;
        sitesKey = key;
        $('#ftp-no-sites').hidden = state.sites.length > 0;
        $('#ftp-sites').replaceChildren(...state.sites.map((s) => el('div', { class: 'site' + (s.id === site?.id ? ' current' : ''), 'data-id': s.id },
            el('div', { class: 'name', text: s.name }),
            el('div', {}, security(s)),
            el('div', { class: 'addr', text: `${s.username}@${s.host}:${s.port}` }),
            s.blocked ? el('div', { class: 'error-text small', text: 'Transferts arrêtés : ' + s.blocked }) : null,
            el('div', { class: 'buttons' },
                s.id === site?.id ? button('Fermer', () => openSite(null)) : button('Ouvrir', () => openSite(s), 'btn-primary'),
                button('Tester', () => testSite(s)),
                button('Modifier', () => editSite(s), 'btn-ghost'),
                button('Supprimer', () => removeSite(s), 'btn-danger')))));
    }

    // ------------------------------------------------------------------ explorateur
    /** Un panneau : local (ce PC) ou distant (site ouvert). */
    class Pane {
        constructor(root, isLocal) {
            this.isLocal = isLocal;
            this.seq = 0;
            this.title = el('h2');
            this.crumbs = el('nav', { class: 'crumbs', 'aria-label': 'Dossier affiché' });
            const tool = (text, fn, title) => button(text, () => fn.call(this), 'btn-ghost', title);
            this.tools = {
                up: tool('↑', () => this.load(parent(this.path)), 'Dossier parent'),
                refresh: tool('↻', () => this.load(), 'Actualiser'),
                mkdir: tool('Nouveau dossier', this.mkdir),
                rename: tool('Renommer', this.rename),
                remove: tool('Supprimer', this.remove),
            };
            for (const k of ['up', 'refresh']) this.tools[k].setAttribute('aria-label', this.tools[k].title);
            this.box = el('div', { class: 'files' });
            root.append(this.title, el('div', { class: 'tools' }, ...Object.values(this.tools)), this.crumbs, this.box);
            this.bindDrop();
            this.reset();
        }

        reset() {
            this.seq++; // une réponse encore attendue sera ignorée
            this.path = null;
            this.entries = [];
            this.selected = new Set();
            this.message = this.isLocal ? 'Lecture…' : 'Ouvrez un serveur ci-dessus.';
            this.shown = PAGE;
            this.busy = false;
            this.render();
        }

        /** Lit un dossier (par défaut, relit celui affiché en gardant la sélection). */
        async load(path = this.path) {
            const seq = ++this.seq;
            const s = site;
            this.busy = true;
            if (this.path === null) this.message = this.isLocal ? 'Lecture…' : 'Connexion…';
            this.render();
            try {
                const r = this.isLocal ? await api('GET', 'local?path=' + encodeURIComponent(path || '/')) : await remote('list', s, path === null ? {} : { path });
                if (seq !== this.seq) return;
                if (r.path !== this.path) { this.selected.clear(); this.shown = PAGE; this.box.scrollTop = 0; }
                this.path = r.path;
                this.entries = r.entries;
                const present = new Set(r.entries.map((e) => e.path));
                for (const p of this.selected) if (!present.has(p)) this.selected.delete(p);
            } catch (e) {
                if (seq !== this.seq) return;
                if (this.path === null) this.message = e.message; else report(e);
                if (!this.isLocal) poll();
            }
            this.busy = false;
            this.render();
        }

        render() {
            const open = this.path !== null;
            this.title.replaceChildren(...(this.isLocal
                ? ['Ce PC ', el('button', { type: 'button', class: 'link small', text: 'Changer de dossier racine', onclick: changeRoot })]
                : site ? [site.name + ' ', security(site)] : ['Serveur']));
            const n = this.selected.size;
            this.tools.up.disabled = !open || this.path === '/';
            this.tools.refresh.disabled = this.busy || (!this.isLocal && !site);
            this.tools.mkdir.disabled = !open;
            this.tools.rename.disabled = n !== 1;
            this.tools.remove.disabled = n === 0;
            updateActions();

            const parts = open ? this.path.split('/').filter(Boolean) : [];
            const crumb = (text, path, title) => el('button', { type: 'button', class: 'link', text, title, onclick: () => this.load(path) });
            const root = this.isLocal ? state?.root || '/' : '/';
            this.crumbs.replaceChildren(...(open ? [crumb(root, '/', 'Racine'), ...parts.flatMap((p, i) => [i || !root.endsWith('/') ? '/' : '', crumb(p, '/' + parts.slice(0, i + 1).join('/'))])] : []));

            this.box.classList.toggle('loading', this.busy);
            this.box.setAttribute('aria-busy', String(this.busy));
            if (!open || !this.entries.length) {
                this.box.replaceChildren(el('div', { class: 'message', text: open ? 'Dossier vide.' : this.message }));
                return;
            }
            const list = this.entries.slice(0, this.shown);
            const usable = list.filter((e) => e.valid);
            const all = el('input', { type: 'checkbox', 'aria-label': 'Tout sélectionner', checked: usable.length > 0 && usable.every((e) => this.selected.has(e.path)) });
            all.addEventListener('change', () => { this.selected = new Set(all.checked ? usable.map((e) => e.path) : []); this.render(); });
            const top = this.box.scrollTop;
            this.box.replaceChildren(el('table', {},
                el('thead', {}, el('tr', {}, el('th', { class: 'c-check' }, all), el('th', { text: 'Nom' }), el('th', { class: 'c-size', text: 'Taille' }), el('th', { class: 'c-date', text: 'Modifié' }))),
                el('tbody', {}, ...list.map((e, i) => this.row(e, i)))));
            if (this.entries.length > this.shown) {
                this.box.append(el('div', { class: 'message' }, button(`Afficher la suite (${plural(this.entries.length - this.shown, 'élément', 'éléments')})`, () => { this.shown += PAGE; this.render(); })));
            }
            this.box.scrollTop = top;
        }

        row(e, i) {
            const name = `${e.is_dir ? '📁' : e.is_link ? '🔗' : '📄'} ${e.name}`;
            const check = el('input', { type: 'checkbox', 'aria-label': 'Sélectionner ' + e.name, checked: this.selected.has(e.path), disabled: !e.valid });
            check.addEventListener('click', (ev) => { ev.stopPropagation(); this.select(i, ev.shiftKey ? 'range' : 'toggle'); });
            const label = e.is_dir && e.valid
                ? el('span', { class: 'open', tabindex: 0, role: 'button', text: name,
                    onclick: (ev) => { if (ev.ctrlKey || ev.metaKey || ev.shiftKey) return; ev.stopPropagation(); this.load(e.path); },
                    onkeydown: (ev) => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); this.load(e.path); } } })
                : name;
            const tr = el('tr', { class: [this.selected.has(e.path) && 'selected', !e.valid && 'invalid'].filter(Boolean).join(' '), draggable: e.valid ? 'true' : null,
                title: e.valid ? e.name : 'Nom inutilisable : élément ignoré', onclick: (ev) => e.valid && this.select(i, ev.shiftKey ? 'range' : ev.ctrlKey || ev.metaKey ? 'toggle' : 'only') },
            el('td', { class: 'c-check' }, check), el('td', {}, label),
            el('td', { class: 'c-size', text: e.is_dir ? '' : bytes(e.size) }), el('td', { class: 'c-date', text: date(e.mtime) }));
            tr.addEventListener('dragstart', (ev) => {
                if (!this.selected.has(e.path)) { // sans redessiner : la ligne saisie doit rester en place
                    this.selected = new Set([e.path]);
                    for (const x of tr.parentNode.children) {
                        x.classList.toggle('selected', x === tr);
                        $('input', x).checked = x === tr;
                    }
                }
                ev.dataTransfer.setData(DRAG, this.isLocal ? 'local' : 'remote');
                ev.dataTransfer.effectAllowed = 'copy';
                dragged = this;
            });
            tr.addEventListener('dragend', () => { dragged = null; this.render(); });
            if (e.is_dir && e.valid) tr.dataset.path = e.path;
            return tr;
        }

        select(i, mode) {
            const p = this.entries[i].path;
            if (mode === 'range' && this.anchor !== undefined) {
                const [a, b] = [Math.min(i, this.anchor), Math.max(i, this.anchor)];
                for (const e of this.entries.slice(a, b + 1)) if (e.valid) this.selected.add(e.path);
            } else {
                if (mode === 'only') this.selected = new Set([p]);
                else if (!this.selected.delete(p)) this.selected.add(p);
                this.anchor = i;
            }
            const y = document.activeElement?.type === 'checkbox' && this.box.contains(document.activeElement);
            this.render();
            if (y) $(`tbody tr:nth-child(${i + 1}) input`, this.box)?.focus({ preventScroll: true });
        }

        /** Dépôt depuis l'autre panneau, sur la liste ou directement sur un dossier. */
        bindDrop() {
            const target = (e) => (dragged && dragged !== this && this.path !== null ? e.target.closest('tr[data-path]') || this.box : null);
            const clear = () => { this.box.classList.remove('over'); this.box.querySelectorAll('.over').forEach((x) => x.classList.remove('over')); };
            this.box.addEventListener('dragover', (e) => {
                const t = target(e);
                clear();
                if (!t) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'copy';
                t.classList.add('over');
            });
            this.box.addEventListener('dragleave', clear);
            this.box.addEventListener('drop', (e) => {
                const t = target(e);
                clear();
                if (!t) return;
                e.preventDefault();
                transfer(dragged, t.dataset?.path || this.path);
            });
        }

        async mkdir() {
            const path = this.path;
            if (await askName('Nouveau dossier', '', 'Créer', (name) => (this.isLocal ? api('POST', 'local/mkdir', { path, name }) : remote('mkdir', site, { path, name })))) this.load();
        }

        async rename() {
            const path = [...this.selected][0];
            if (await askName('Renommer', base(path), 'Renommer', (name) => (this.isLocal ? api('POST', 'local/rename', { path, name }) : remote('rename', site, { path, name })))) this.load();
        }

        async remove() {
            const paths = [...this.selected];
            const s = site;
            const folders = this.entries.some((e) => e.is_dir && this.selected.has(e.path));
            const ok = await confirmBox(`Supprimer ${plural(paths.length, 'élément', 'éléments')} ${this.isLocal ? 'de ce PC' : 'du serveur « ' + s.name + ' »'} ?`, [
                el('ul', {}, ...paths.slice(0, 5).map((p) => el('li', { text: base(p) })), paths.length > 5 ? el('li', { text: `et ${plural(paths.length - 5, 'autre', 'autres')}` }) : null),
                el('p', { class: 'warn-text', text: (folders ? 'Les dossiers seront supprimés avec tout leur contenu. ' : '') + 'Cette action est définitive (pas de corbeille).' })], 'Supprimer');
            if (!ok) return;
            try {
                const r = await (this.isLocal ? job('local_delete', { paths }) : remote('delete', s, { paths }));
                toast(`${plural(r.deleted, 'élément supprimé', 'éléments supprimés')}.`, 'success');
            } catch (e) { report(e); }
            if (this.isLocal || site === s) this.load();
        }
    }

    let dragged = null;

    async function changeRoot() {
        const input = el('input', { name: 'root', value: state.root, required: true, autocomplete: 'off', spellcheck: 'false' });
        const ok = await formBox('Dossier racine du panneau « Ce PC »', [
            el('p', { class: 'muted', text: 'L\'onglet FTP ne voit que ce dossier et ce qu\'il contient. Chemin complet, par exemple D:\\ ou /home/moi.' }), input,
        ], [{ text: 'Enregistrer', class: 'btn-primary' }], async (f) => { await api('POST', 'settings', { root: f.root.value }); return true; });
        if (!ok) return;
        await poll();
        left.reset();
        left.load('/');
    }

    /** Met la sélection d'un panneau en file, vers un dossier de l'autre. */
    async function transfer(from, to) {
        const paths = [...from.selected];
        if (!paths.length || !site) return;
        const s = site;
        toast('Préparation du transfert…', 'info', 2000);
        try {
            const r = await remote(from.isLocal ? 'upload' : 'download', s, { paths, to, policy: $('#ftp-policy').value });
            from.selected.clear();
            from.render();
            toast(`${plural(r.files, 'fichier ajouté', 'fichiers ajoutés')} à la file.`, 'success');
            if (r.ignored) toast(`${plural(r.ignored, 'élément laissé', 'éléments laissés')} de côté (liens ou noms inutilisables) : ${r.examples.join(', ')}`, 'info', 12000);
        } catch (e) { report(e); }
        poll();
        const pane = from.isLocal ? right : left; // les dossiers créés apparaissent tout de suite
        if (pane.path === to && (pane === left || site === s)) pane.load();
    }

    function updateActions() {
        if (!left || !right) return;
        $('#ftp-upload').disabled = !left.selected.size || right.path === null;
        $('#ftp-download').disabled = !right.selected.size || left.path === null;
    }

    // ------------------------------------------------------------------ file de transferts
    const LABELS = { queued: 'En attente', running: 'En cours', retrying: 'Nouvel essai…', done: 'Terminé', skipped: 'Ignoré', failed: 'Échec', cancelled: 'Annulé' };
    const COLORS = { queued: 'waiting', skipped: 'cancelled' };
    const rows = new Map(); // id → éléments de la ligne, mis à jour sur place pour ne pas perdre un clic
    let finished = null;    // transferts déjà vus terminés

    function createRow(t) {
        const r = { progress: el('progress'), meta: el('div', { class: 'meta' }), error: el('div', { class: 'small error-text' }), speed: el('span', { class: 'speed' }), state: el('span') };
        const act = (action) => async () => {
            try { await api('POST', 'transfers', { action, id: t.id }); } catch (e) { report(e); }
            poll();
        };
        r.cancel = button('Annuler', act('cancel'), 'btn-ghost');
        r.retry = button('Relancer', act('retry'));
        r.forget = button('Retirer', act('forget'), 'btn-ghost');
        const up = t.direction === 'put';
        r.node = el('div', { class: 'transfer', 'data-id': t.id },
            el('div', { class: 'dir ' + (up ? 'up' : 'down'), text: up ? '↑' : '↓', 'aria-label': up ? 'Envoi' : 'Téléchargement', role: 'img' }),
            el('div', { class: 'title', title: `${t.source} → ${t.dest}`, text: base(t.source) }),
            el('div', { class: 'side' }, r.speed, r.state, el('div', {}, r.retry, ' ', r.cancel, r.forget)),
            el('div', {}, r.progress, r.meta, r.error));
        return r;
    }

    function updateRow(r, t) {
        const running = t.state === 'running';
        const active = ['queued', 'running', 'retrying'].includes(t.state);
        const size = Math.max(0, t.size);
        const complete = t.state === 'done';
        const done = complete ? size : Math.min(t.done, size);
        const s = state.sites.find((x) => x.id === t.site_id)?.name || 'serveur supprimé';
        r.progress.max = Math.max(1, size);
        r.progress.value = complete ? r.progress.max : done;
        r.meta.textContent = [
            t.direction === 'put' ? `vers ${s} : ${parent(t.dest)}` : `de ${s} vers ${parent(t.dest)}`,
            complete ? bytes(size) : `${size ? Math.floor((done / size) * 100) : 0} % · ${bytes(done)} / ${bytes(size)}`,
            running && t.eta !== null && `reste ${duration(t.eta)}`,
            active && t.resumed > 0 && `repris à ${bytes(t.resumed)}`,
            complete && (t.verified === 'sha256' ? 'SHA-256 vérifié' : 'taille vérifiée'),
            complete && base(t.dest) !== base(t.source) && `enregistré sous ${base(t.dest)}`,
        ].filter(Boolean).join(' · ');
        r.speed.textContent = running && t.rate > 0 ? bytes(t.rate) + '/s' : '';
        r.state.className = 'state state-' + (COLORS[t.state] || t.state);
        r.state.textContent = t.state === 'retrying' ? `Nouvel essai ${t.attempts + 1}` + (t.next_at * 1000 > Date.now() ? ` dans ${duration(t.next_at - Date.now() / 1000)}` : '')
            : running && t.phase ? 'Vérification' : LABELS[t.state];
        r.error.textContent = t.error || '';
        r.error.hidden = !t.error || complete;
        r.cancel.hidden = !active;
        r.retry.hidden = !['failed', 'cancelled'].includes(t.state);
        r.forget.hidden = active;
    }

    function renderTransfers() {
        const list = state.transfers;
        const seen = new Set(list.map((t) => t.id));
        for (const [id, r] of rows) if (!seen.has(id)) { r.node.remove(); rows.delete(id); }
        const box = $('#ftp-transfers');
        list.forEach((t, i) => {
            if (!rows.has(t.id)) rows.set(t.id, createRow(t));
            const r = rows.get(t.id);
            updateRow(r, t);
            if (box.children[i] !== r.node) box.insertBefore(r.node, box.children[i] || null);
        });
        const c = state.counts;
        const total = c.encours + c.attente + c.finis;
        $('#ftp-no-transfers').hidden = total > 0;
        $('#ftp-more').hidden = total <= list.length;
        $('#ftp-more').textContent = `et ${plural(total - list.length, 'autre transfert', 'autres transferts')}`;
        $('#ftp-summary').textContent = [c.encours && `${c.encours} en cours`, c.attente && `${c.attente.toLocaleString('fr-FR')} en attente`, state.rate > 0 && bytes(state.rate) + '/s'].filter(Boolean).join(' · ');
        $('#ftp-cancel-all').hidden = c.encours + c.attente === 0;
        $('#ftp-retry-all').hidden = !list.some((t) => t.state === 'failed') && c.finis <= 200;
        $('#ftp-clear').hidden = c.finis === 0;
        const workers = $('#ftp-workers');
        if (document.activeElement !== workers) workers.value = String(state.workers);
        refreshPanes();
    }

    /** Un fichier vient d'arriver dans un dossier affiché : relire ce dossier, sans insister. */
    function refreshPanes() {
        const ended = state.transfers.filter((t) => t.state === 'done');
        if (finished) {
            for (const t of ended) {
                if (finished.has(t.id)) continue;
                const pane = t.direction === 'get' ? left : right;
                if (pane.path === parent(t.dest) && (pane === left || site?.id === t.site_id)) pane.stale = true;
            }
        }
        finished = new Set(ended.map((t) => t.id));
        const idle = state.counts.encours + state.counts.attente === 0;
        for (const pane of [left, right]) {
            if (!pane.stale || pane.busy || dragged || (!idle && Date.now() - (pane.refreshed || 0) < 5000)) continue;
            pane.stale = false;
            pane.refreshed = Date.now();
            pane.load();
        }
    }

    /** Action sur toute la file ; le serveur travaille par tranches pour ne jamais se bloquer. */
    async function bulk(action, btn) {
        btn.disabled = true;
        try {
            for (let after = ''; after !== null;) after = (await api('POST', 'transfers', { action, all: true, after })).next;
        } catch (e) { report(e); }
        btn.disabled = false;
        poll();
    }

    // ------------------------------------------------------------------ boucle d'état (seulement quand l'onglet est affiché)
    let timer = null;
    let pollSeq = 0;
    async function poll() {
        clearTimeout(timer);
        if (!visible) return;
        const seq = ++pollSeq;
        let next = 3000;
        try {
            const s = await api('GET', 'state');
            if (seq !== pollSeq) return;
            const first = state === null;
            if (!s.available) {
                notice('Client FTP indisponible', `Il manque à PHP : ${s.missing.join(', ')}.`, 'L\'envoi de PC à PC fonctionne normalement.');
                $('#ftp-app').hidden = true;
                next = 15000;
            } else {
                state = s;
                $('#ftp-app').hidden = false;
                s.running ? notice() : notice('Le service de transfert ne tourne pas', 'Relancez AeroFTP. Les transferts en cours reprendront où ils en étaient.');
                renderSites();
                renderTransfers();
                if (first) left.load('/');
                if (s.counts.encours + s.counts.attente > 0) next = 800;
            }
        } catch (e) {
            if (seq !== pollSeq) return;
            notice('Connexion à AeroFTP perdue', e.message);
        }
        if (visible) timer = setTimeout(poll, document.hidden ? 5000 : next);
    }

    let noticeKey = '';
    function notice(title = '', ...lines) {
        const key = [title, ...lines].join('\n');
        if (key === noticeKey) return;
        noticeKey = key;
        $('#ftp-notice').hidden = title === '';
        $('#ftp-notice').replaceChildren(el('strong', { text: title }), ...lines.map((l) => el('p', { text: l })));
    }

    // ------------------------------------------------------------------ onglets
    function showTab(ftp, focus = false) {
        visible = ftp;
        for (const [name, on] of [['pc', !ftp], ['ftp', ftp]]) {
            const b = $('#tab-btn-' + name);
            $('#tab-' + name).hidden = !on;
            b.setAttribute('aria-selected', String(on));
            b.tabIndex = on ? 0 : -1;
            if (on && focus) b.focus();
        }
        history.replaceState(null, '', ftp ? '#ftp' : location.pathname);
        poll();
    }
    $('#tab-btn-pc').addEventListener('click', () => showTab(false));
    $('#tab-btn-ftp').addEventListener('click', () => showTab(true));
    $('.tabs').addEventListener('keydown', (e) => { if (['ArrowLeft', 'ArrowRight'].includes(e.key)) showTab(!visible, true); });

    // Un fichier déposé dans cet onglet ne doit pas partir vers un autre PC : arrêté ici, avant app.js (window).
    for (const type of ['dragenter', 'dragover', 'dragleave', 'drop']) {
        document.addEventListener(type, (e) => {
            if (!visible) return;
            e.stopPropagation();
            if (!Array.from(e.dataTransfer.types).includes('Files')) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy'; // sinon « drop » n'arrive pas, et l'explication non plus
            if (type === 'drop') toast('Ici, choisissez les fichiers dans le panneau « Ce PC » : le navigateur ne dit pas où se trouvent ceux que vous déposez.', 'info', 9000);
        });
    }

    // ------------------------------------------------------------------ démarrage
    let left = null;
    let right = null;
    left = new Pane($('#pane-local'), true);
    right = new Pane($('#pane-remote'), false);
    updateActions();

    $('#ftp-new').addEventListener('click', () => editSite());
    $('#ftp-upload').addEventListener('click', () => transfer(left, right.path));
    $('#ftp-download').addEventListener('click', () => transfer(right, left.path));
    $('#ftp-policy').value = localStorage.getItem('aeroftp.policy') || 'newer';
    $('#ftp-policy').addEventListener('change', (e) => localStorage.setItem('aeroftp.policy', e.target.value));
    $('#ftp-workers').addEventListener('change', async (e) => {
        try { await api('POST', 'settings', { workers: Number(e.target.value) }); } catch (err) { report(err); }
        e.target.blur();
        poll();
    });
    $('#ftp-cancel-all').addEventListener('click', async (e) => {
        const n = state.counts.encours + state.counts.attente;
        if (await confirmBox('Tout annuler ?', [el('p', { text: `${plural(n, 'transfert sera annulé', 'transferts seront annulés')}. Vous pourrez les relancer un par un.` })], 'Tout annuler')) bulk('cancel', e.target);
    });
    $('#ftp-retry-all').addEventListener('click', (e) => bulk('retry', e.target));
    $('#ftp-clear').addEventListener('click', (e) => bulk('forget', e.target));
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

    if (location.hash === '#ftp') showTab(true);
})();
