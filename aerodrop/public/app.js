/*
 * AeroDrop — envoi direct de PC à PC sur le réseau local (câble RJ45 ou hotspot).
 *
 * Le navigateur de l'expéditeur lit les fichiers et les envoie DIRECTEMENT au PC destinataire
 * (aucun serveur intermédiaire, aucune copie locale) : blocs de 8 Mio envoyés en parallèle,
 * renvoyés automatiquement si le câble est débranché puis rebranché.
 */
(() => {
    'use strict';

    const TOKEN = document.querySelector('meta[name="aerodrop-token"]').content;
    const CHUNK = 8 * 1024 * 1024;   // taille de bloc proposée
    const PARALLEL = 4;              // blocs en vol simultanément
    const GIVE_UP_MS = 10 * 60 * 1000; // abandon après 10 min sans aucun progrès (câble débranché)
    const $ = (s, r = document) => r.querySelector(s);
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    let me = null;
    let discovered = [];
    let manual = JSON.parse(localStorage.getItem('aerodrop.manual') || '[]'); // [{ip, port, id?, name?, ok}]
    const outgoing = new Map(); // clé locale → Outgoing
    const incomingSeen = new Map(); // id offre → {received, t, rate}
    let offers = [];

    // ------------------------------------------------------------------ utilitaires
    function el(tag, attrs = {}, ...children) {
        const n = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') n.className = v;
            else if (k === 'text') n.textContent = v;
            else if (k === 'onclick') n.addEventListener('click', v);
            else n.setAttribute(k, v === true ? '' : String(v));
        }
        for (const c of children) if (c !== null && c !== undefined) n.append(c);
        return n;
    }

    function bytes(n) {
        n = Number(n) || 0;
        const u = ['o', 'Ko', 'Mo', 'Go', 'To'];
        let i = 0;
        while (n >= 1000 && i < u.length - 1) { n /= 1000; i++; }
        return (i === 0 ? n : n.toFixed(n < 10 ? 2 : n < 100 ? 1 : 0)) + ' ' + u[i];
    }
    const speed = (bps) => (bps > 0 ? bytes(bps) + '/s' : '');
    function eta(sec) {
        if (!isFinite(sec) || sec <= 0) return '';
        sec = Math.round(sec);
        if (sec < 60) return sec + ' s';
        if (sec < 3600) return Math.floor(sec / 60) + ' min ' + String(sec % 60).padStart(2, '0') + ' s';
        return Math.floor(sec / 3600) + ' h ' + String(Math.floor((sec % 3600) / 60)).padStart(2, '0');
    }
    function summary(names, count) {
        if (!names.length) return 'Fichiers';
        const first = names[0].split('/').pop();
        return count > 1 ? `${first} et ${count - 1} autre(s)` : first;
    }
    const initials = (name) => {
        const words = (name || '?').trim().split(/[\s\-_.]+/).filter(Boolean);
        return (words.length > 1 ? words[0][0] + words[1][0] : words[0].slice(0, 2)).toUpperCase();
    };

    function toast(msg, type = 'info', ms = 5000) {
        const t = el('div', { class: `toast glass ${type}`, text: msg });
        $('#toasts').append(t);
        setTimeout(() => t.remove(), ms);
    }

    class HttpError extends Error {
        constructor(msg, status) { super(msg); this.status = status; }
    }

    /** Signal d'annulation + délai maximal (un câble débranché ne fait pas échouer la requête : elle reste bloquée). */
    function withTimeout(signal, ms) {
        if (!ms) return signal;
        const t = AbortSignal.timeout(ms);
        if (!signal) return t;
        if (AbortSignal.any) return AbortSignal.any([signal, t]);
        const c = new AbortController();
        const stop = () => c.abort();
        signal.addEventListener('abort', stop);
        t.addEventListener('abort', stop);
        return c.signal;
    }

    async function request(url, opts = {}) {
        let res;
        const { timeout, ...rest } = opts;
        const userSignal = rest.signal;
        rest.signal = withTimeout(userSignal, timeout);
        try {
            res = await fetch(url, rest);
        } catch (e) {
            if (userSignal?.aborted) { const a = new Error('Annulé'); a.name = 'AbortError'; throw a; }
            throw new HttpError('Appareil injoignable.', 0);
        }
        let data = {};
        try { data = await res.json(); } catch { /* vide */ }
        if (!res.ok) throw new HttpError(data.error || `Erreur ${res.status}`, res.status);
        return data;
    }

    const local = (method, path, body) => request(path, {
        method,
        headers: { 'X-AeroDrop-Token': TOKEN, ...(body ? { 'Content-Type': 'application/json' } : {}) },
        body: body ? JSON.stringify(body) : undefined,
    });

    function peerUrl(peer, path, query) {
        return `http://${peer.ip}:${peer.port}${path}` + (query ? '?' + new URLSearchParams(query) : '');
    }

    // ------------------------------------------------------------------ envoi (expéditeur)
    class Outgoing {
        constructor(peer, items) {
            this.key = 'o' + Math.random().toString(36).slice(2);
            this.peer = { ...peer };
            this.items = items; // [{file?, relative, dir?}]
            this.files = items.filter((i) => !i.dir);
            this.total = this.files.reduce((s, i) => s + i.file.size, 0);
            this.sent = 0;
            this.state = 'waiting';
            this.error = '';
            this.rate = 0;
            this.controller = new AbortController();
            this.started = 0;
            outgoing.set(this.key, this);
        }

        get label() { return summary(this.items.map((i) => i.relative), this.files.length || this.items.length); }

        set(state, error = '') {
            this.state = state;
            this.error = error;
            render();
        }

        async run() {
            try {
                const offer = await request(peerUrl(this.peer, '/p/offer'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        from: { id: me.id, name: me.name },
                        chunk: CHUNK,
                        items: this.items.map((i) => ({ path: i.relative, size: i.dir ? 0 : i.file.size, dir: !!i.dir })),
                    }),
                    signal: this.controller.signal,
                });
                this.id = offer.id;
                this.secret = offer.key;
                this.chunk = offer.chunk;
                this.set('waiting');
                // Attente de l'acceptation sur l'autre PC.
                for (;;) {
                    await sleep(800);
                    if (this.state === 'cancelled') return;
                    let st;
                    try { st = await this.status(); } catch (e) { if (e.name === 'AbortError') return; continue; }
                    if (st.status === 'accepted') break;
                    if (st.status !== 'pending') {
                        const msg = { refused: 'Refusé par le destinataire.', expired: 'Pas de réponse du destinataire.', cancelled: 'Annulé par le destinataire.' };
                        return this.set(st.status === 'refused' ? 'refused' : st.status === 'expired' ? 'expired' : 'cancelled', msg[st.status] || st.status);
                    }
                }
                await this.upload();
            } catch (e) {
                if (e.name === 'AbortError' || this.state === 'cancelled') return;
                this.set('failed', e.message);
                toast(`${this.peer.name} : ${e.message}`, 'error', 8000);
            }
        }

        /** Délai par bloc adapté au débit mesuré (hotspot lent ≠ câble coupé). */
        chunkTimeout() {
            const rate = Math.max(this.rate || 2e6, 250e3);
            return Math.min(180000, 10000 + ((this.chunk * PARALLEL) / rate) * 1500);
        }

        status(have = false) {
            return request(peerUrl(this.peer, '/p/status', { id: this.id, key: this.secret, ...(have ? { have: 1 } : {}) }), { signal: this.controller.signal });
        }

        async upload() {
            this.set('running');
            this.started = performance.now();
            const tasks = [];
            const remaining = new Map();
            const indexOf = new Map(this.items.map((it, idx) => [it, idx]));
            const finishes = [];
            for (const it of this.items) {
                const f = indexOf.get(it);
                const n = it.dir ? 0 : Math.ceil(it.file.size / this.chunk);
                remaining.set(f, n);
                if (n === 0) finishes.push(f);
                for (let c = 0; c < n; c++) tasks.push({ f, c, it });
            }
            tasks.reverse(); // pop() → ordre croissant
            let lastProgress = Date.now();
            let win = { t: performance.now(), bytes: 0 };

            const tick = setInterval(() => {
                const now = performance.now();
                const dt = (now - win.t) / 1000;
                if (dt >= 0.5) {
                    const inst = win.bytes / dt;
                    this.rate = this.rate ? 0.3 * inst + 0.7 * this.rate : inst;
                    win = { t: now, bytes: 0 };
                    render();
                }
            }, 250);

            const finish = async (f) => {
                for (let attempt = 0; ; attempt++) {
                    try {
                        await request(peerUrl(this.peer, '/p/finish', { id: this.id, key: this.secret, f }), { method: 'POST', signal: this.controller.signal, timeout: 20000 });
                        return;
                    } catch (e) {
                        if (e.name === 'AbortError' || e.status === 410) throw e;
                        if (e.status && e.status !== 0 && e.status < 500) throw e;
                        if (Date.now() - lastProgress > GIVE_UP_MS) throw e;
                        await sleep(Math.min(10000, 500 * 2 ** attempt));
                    }
                }
            };

            const worker = async () => {
                while (tasks.length && this.state !== 'cancelled') {
                    const t = tasks.pop();
                    const start = t.c * this.chunk;
                    const end = Math.min(t.it.file.size, start + this.chunk);
                    for (let attempt = 0; ; attempt++) {
                        try {
                            await request(peerUrl(this.peer, '/p/chunk', { id: this.id, key: this.secret, f: t.f, c: t.c }), {
                                method: 'POST', body: t.it.file.slice(start, end), signal: this.controller.signal,
                                timeout: this.chunkTimeout(),
                            });
                            break;
                        } catch (e) {
                            if (e.name === 'AbortError') throw e;
                            if (e.status === 410) { this.state = 'cancelled'; throw new HttpError('Annulé par le destinataire.', 410); }
                            if (e.status && e.status !== 0 && e.status < 500 && e.status !== 422) throw e;
                            if (Date.now() - lastProgress > GIVE_UP_MS) throw new HttpError('Connexion perdue depuis trop longtemps.', 0);
                            if (this.state !== 'retrying') this.set('retrying', 'Connexion perdue — nouvel essai automatique…');
                            await sleep(Math.min(5000, 300 * 2 ** attempt));
                        }
                    }
                    if (this.state === 'retrying') this.set('running');
                    lastProgress = Date.now();
                    this.sent += end - start;
                    win.bytes += end - start;
                    const left = remaining.get(t.f) - 1;
                    remaining.set(t.f, left);
                    if (left === 0) await finish(t.f);
                }
            };

            try {
                await Promise.all(Array.from({ length: PARALLEL }, worker));
                for (const f of finishes) await finish(f);
                clearInterval(tick);
                if (this.state === 'cancelled') return;
                const secs = (performance.now() - this.started) / 1000;
                this.rate = this.total / Math.max(secs, 0.001);
                this.set('done');
                toast(`Envoyé à ${this.peer.name} : ${this.label} (${bytes(this.total)} en ${eta(secs) || '1 s'}, ${speed(this.rate)})`, 'success', 8000);
            } catch (e) {
                clearInterval(tick);
                this.controller.abort();
                if (e.status === 410 || this.state === 'cancelled') return this.set('cancelled', 'Annulé par le destinataire.');
                throw e;
            }
        }

        async cancel() {
            const wasActive = ['waiting', 'running', 'retrying'].includes(this.state);
            this.state = 'cancelled';
            this.controller.abort();
            render();
            if (wasActive && this.id) {
                try { await request(peerUrl(this.peer, '/p/cancel', { id: this.id, key: this.secret }), { method: 'POST' }); } catch { /* injoignable */ }
            }
        }
    }

    function send(peer, items) {
        if (!items.length) return;
        if (items.every((i) => i.dir)) return toast('Dossier vide : rien à envoyer.');
        const o = new Outgoing(peer, items);
        render();
        o.run();
    }

    // ------------------------------------------------------------------ lecture des fichiers / dossiers déposés
    async function collectDropped(dt) {
        const out = [];
        const entries = [];
        for (const item of Array.from(dt.items || [])) {
            if (item.kind !== 'file') continue;
            const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
            if (entry) entries.push(entry);
            else { const f = item.getAsFile(); if (f) out.push({ file: f, relative: f.name }); }
        }
        if (!entries.length && !out.length) {
            for (const f of Array.from(dt.files || [])) out.push({ file: f, relative: f.name });
            return out;
        }
        const readAll = (reader) => new Promise((resolve, reject) => {
            const acc = [];
            const next = () => reader.readEntries((batch) => (batch.length ? (acc.push(...batch), next()) : resolve(acc)), reject);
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

    function pick(peer, folder) {
        const input = el('input', { type: 'file', multiple: true });
        if (folder) input.webkitdirectory = true;
        input.addEventListener('change', () => {
            send(peer, Array.from(input.files).map((f) => ({ file: f, relative: f.webkitRelativePath || f.name })));
        });
        input.click();
    }

    // ------------------------------------------------------------------ appareils
    function peers() {
        const list = discovered.map((p) => ({ ...p, auto: true }));
        for (const m of manual) {
            if (!list.some((p) => p.ip === m.ip && p.port === m.port) && m.id !== me?.id) list.push({ ...m, auto: false });
        }
        return list;
    }

    async function checkManual() {
        for (const m of manual) {
            try {
                const h = await request(peerUrl(m, '/p/hello'), { signal: AbortSignal.timeout(2500) });
                Object.assign(m, { id: h.id, name: h.name, ok: true });
            } catch { m.ok = false; }
        }
        localStorage.setItem('aerodrop.manual', JSON.stringify(manual.map(({ ip, port, id, name }) => ({ ip, port, id, name }))));
        renderDevices();
    }

    function renderDevices() {
        const box = $('#devices');
        const list = peers();
        const cards = list.map((p) => {
            const card = el('div', { class: 'device' + (p.auto || p.ok ? '' : ' offline'), 'data-key': `${p.ip}:${p.port}` },
                el('div', { class: 'avatar', text: initials(p.name) }),
                el('div', { class: 'name', text: p.name || p.ip }),
                el('div', { class: 'addr', text: `${p.ip}${p.port !== 47800 ? ':' + p.port : ''}` }),
                el('div', { class: 'hint', text: p.auto || p.ok ? 'Glissez des fichiers ici' : 'Injoignable' }),
                el('div', { class: 'buttons' },
                    el('button', { class: 'btn btn-primary btn-sm', text: 'Fichiers…', onclick: () => pick(p, false) }),
                    el('button', { class: 'btn btn-sm', text: 'Dossier…', onclick: () => pick(p, true) })));
            if (!p.auto) {
                card.append(el('button', {
                    class: 'link remove', title: 'Retirer', text: '✕',
                    onclick: () => { manual = manual.filter((m) => !(m.ip === p.ip && m.port === p.port)); checkManual(); },
                }));
            }
            bindDrop(card, p);
            return card;
        });
        box.replaceChildren(...cards);
        $('#no-devices').hidden = list.length > 0;
    }

    function bindDrop(card, peer) {
        card.addEventListener('dragover', (e) => {
            if (!Array.from(e.dataTransfer.types).includes('Files')) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            card.classList.add('over');
        });
        card.addEventListener('dragleave', (e) => { if (!card.contains(e.relatedTarget)) card.classList.remove('over'); });
        card.addEventListener('drop', async (e) => {
            e.preventDefault();
            e.stopPropagation();
            card.classList.remove('over');
            $('#page-drop').hidden = true;
            try { send(peer, await collectDropped(e.dataTransfer)); } catch (err) { toast(err.message, 'error'); }
        });
    }

    // Dépôt ailleurs sur la page : envoi direct s'il n'y a qu'un seul appareil.
    let dragDepth = 0;
    window.addEventListener('dragenter', (e) => {
        if (!Array.from(e.dataTransfer.types).includes('Files')) return;
        dragDepth++;
        $('#page-drop').hidden = false;
        $('#page-drop').textContent = peers().length === 1 ? `Déposez pour envoyer à ${peers()[0].name}` : 'Déposez sur un appareil';
    });
    window.addEventListener('dragleave', () => { if (--dragDepth <= 0) { dragDepth = 0; $('#page-drop').hidden = true; } });
    window.addEventListener('dragover', (e) => e.preventDefault());
    window.addEventListener('drop', async (e) => {
        e.preventDefault();
        dragDepth = 0;
        $('#page-drop').hidden = true;
        const list = peers();
        if (list.length === 1) send(list[0], await collectDropped(e.dataTransfer));
        else if (list.length > 1) toast('Déposez les fichiers sur l\'appareil de destination.');
        else toast('Aucun appareil connecté.');
    });

    $('#add-ip').addEventListener('submit', async (e) => {
        e.preventDefault();
        const raw = $('#ip-input').value.trim();
        const m = raw.match(/^(\d{1,3}(?:\.\d{1,3}){3})(?::(\d{1,5}))?$/);
        if (!m) return toast('Adresse IP invalide (ex. 192.168.137.12).', 'error');
        const peer = { ip: m[1], port: Number(m[2] || 47800) };
        try {
            const h = await request(peerUrl(peer, '/p/hello'), { signal: AbortSignal.timeout(3000) });
            if (h.id === me.id) return toast('C\'est l\'adresse de ce PC.');
            manual = manual.filter((x) => !(x.ip === peer.ip && x.port === peer.port)).concat({ ...peer, id: h.id, name: h.name, ok: true });
            $('#ip-input').value = '';
            toast(`${h.name} ajouté.`, 'success');
            checkManual();
        } catch {
            toast(`Aucun AeroDrop sur ${peer.ip}:${peer.port}. Vérifiez le câble, l'IP et le pare-feu de l'autre PC.`, 'error', 8000);
        }
    });

    // ------------------------------------------------------------------ réception (destinataire)
    function renderIncoming() {
        const box = $('#incoming');
        const pending = offers.filter((o) => o.status === 'pending');
        box.replaceChildren(...pending.map((o) => el('div', { class: 'offer glass' },
            el('div', { class: 'avatar', text: initials(o.from.name) }),
            el('div', { class: 'what' },
                el('div', {}, el('strong', { text: o.from.name }), ` (${o.from.ip}) veut vous envoyer `,
                    el('strong', { text: `${o.count} fichier(s) — ${bytes(o.total)}` })),
                el('div', { class: 'files', text: o.names.join(' · ') + (o.count > o.names.length ? ' …' : '') }),
                el('div', { class: 'small muted', text: `Expire dans ${o.ttl} s · reçu dans ${o.dir}` })),
            el('div', { class: 'actions' },
                el('button', { class: 'btn btn-primary', text: 'Accepter', onclick: () => act('accept', o.id) }),
                el('button', { class: 'btn btn-danger', text: 'Refuser', onclick: () => act('refuse', o.id) })))));
        document.title = pending.length ? `(${pending.length}) AeroDrop` : 'AeroDrop';
    }

    async function act(action, id) {
        try { await local('POST', '/api/' + action, { id }); } catch (e) { toast(e.message, 'error'); }
        poll(true);
    }

    // ------------------------------------------------------------------ liste des transferts
    function row({ dir, title, sub, state, stateText, total, done, rate, actions }) {
        const p = el('progress', { max: Math.max(1, total), value: Math.min(done, total) });
        const pct = total ? Math.floor((done / total) * 100) : (state === 'done' ? 100 : 0);
        const active = state === 'running';
        return el('div', { class: 'transfer' },
            el('div', { class: 'dir ' + (dir === 'up' ? 'up' : 'down'), text: dir === 'up' ? '↑' : '↓' }),
            el('div', { class: 'title', title, text: title }),
            el('div', { class: 'side' },
                active && rate ? el('span', { class: 'speed', text: speed(rate) }) : null,
                el('span', { class: 'state state-' + state, text: stateText, title: stateText }),
                actions),
            el('div', {},
                p,
                el('div', { class: 'meta', text: `${sub} · ${pct} % · ${bytes(done)} / ${bytes(total)}` + (active && rate ? ` · reste ${eta((total - done) / rate)}` : '') })));
    }

    const OUT_LABEL = { waiting: 'En attente d\'acceptation…', running: 'Envoi', retrying: 'Reconnexion…', done: 'Envoyé', failed: 'Échec', refused: 'Refusé', expired: 'Sans réponse', cancelled: 'Annulé' };
    const IN_LABEL = { pending: 'Demande en attente', accepted: 'Réception', done: 'Reçu', refused: 'Refusé', cancelled: 'Annulé', expired: 'Expiré' };

    function render() {
        const rows = [];
        for (const o of [...outgoing.values()].reverse()) {
            const active = ['waiting', 'running', 'retrying'].includes(o.state);
            rows.push(row({
                dir: 'up', title: o.label, sub: `vers ${o.peer.name}`, state: o.state,
                stateText: o.error && !['done'].includes(o.state) ? `${OUT_LABEL[o.state]} — ${o.error}` : OUT_LABEL[o.state],
                total: o.total, done: o.sent, rate: o.state === 'running' ? o.rate : (o.state === 'done' ? 0 : 0),
                actions: active
                    ? el('button', { class: 'btn btn-ghost btn-sm', text: 'Annuler', onclick: () => o.cancel() })
                    : el('button', { class: 'btn btn-ghost btn-sm', text: 'Retirer', onclick: () => { outgoing.delete(o.key); render(); } }),
            }));
        }
        for (const o of offers) {
            if (o.status === 'pending') continue;
            const seen = incomingSeen.get(o.id);
            const state = o.status === 'accepted' ? 'running' : o.status;
            rows.push(row({
                dir: 'down', title: summary(o.names, o.count), sub: `de ${o.from.name}`, state,
                stateText: IN_LABEL[o.status] || o.status, total: o.total, done: o.received, rate: seen?.rate || 0,
                actions: o.status === 'accepted'
                    ? el('button', { class: 'btn btn-ghost btn-sm', text: 'Annuler', onclick: () => act('cancel', o.id) })
                    : el('button', { class: 'btn btn-ghost btn-sm', text: 'Retirer', onclick: () => act('dismiss', o.id) }),
            }));
        }
        $('#transfers').replaceChildren(...rows);
        $('#no-transfers').hidden = rows.length > 0;
    }

    $('#clear').addEventListener('click', async () => {
        for (const [k, o] of outgoing) if (!['waiting', 'running', 'retrying'].includes(o.state)) outgoing.delete(k);
        for (const o of offers) if (!['pending', 'accepted'].includes(o.status)) await local('POST', '/api/dismiss', { id: o.id }).catch(() => {});
        poll(true);
    });

    // ------------------------------------------------------------------ réglages
    $('#rename').addEventListener('click', async () => {
        const name = prompt('Nom de cet appareil (visible par les autres) :', me?.name || '');
        if (!name) return;
        try { await local('POST', '/api/settings', { name }); poll(true); } catch (e) { toast(e.message, 'error'); }
    });
    $('#change-dir').addEventListener('click', async () => {
        const dir = prompt('Dossier de réception (chemin complet) :', me?.dir || '');
        if (!dir) return;
        try { await local('POST', '/api/settings', { dir }); toast('Dossier de réception modifié.', 'success'); poll(true); } catch (e) { toast(e.message, 'error'); }
    });

    // ------------------------------------------------------------------ boucle d'état
    let timer = null;
    let lastPeersKey = '';
    async function poll(now = false) {
        clearTimeout(timer);
        try {
            const s = await local('GET', '/api/state');
            me = s.self;
            $('#me-name').textContent = me.name;
            $('#me-ips').textContent = me.ips.length ? 'IP : ' + me.ips.join(', ') : 'Aucun réseau';
            $('#me-dir').textContent = me.dir;
            $('#radar').classList.toggle('off', !me.discovery);
            $('#radar').lastChild.textContent = me.discovery ? ' Recherche…' : ' Découverte arrêtée';
            $('#discovery-warning').hidden = me.discovery;
            discovered = s.peers;
            const key = JSON.stringify(peers().map((p) => [p.id, p.name, p.ip, p.port, p.ok]));
            if (key !== lastPeersKey) { lastPeersKey = key; renderDevices(); }

            const t = performance.now();
            for (const o of s.offers) {
                const prev = incomingSeen.get(o.id);
                if (prev && o.status === 'accepted') {
                    const dt = (t - prev.t) / 1000;
                    const inst = dt > 0 ? (o.received - prev.received) / dt : 0;
                    incomingSeen.set(o.id, { received: o.received, t, rate: prev.rate ? 0.4 * inst + 0.6 * prev.rate : inst });
                } else {
                    incomingSeen.set(o.id, { received: o.received, t, rate: 0 });
                }
                if (prev && prev.status !== o.status && o.status === 'done') {
                    toast(`Reçu de ${o.from.name} : ${summary(o.names, o.count)} → ${o.dir}`, 'success', 8000);
                }
                incomingSeen.get(o.id).status = o.status;
            }
            offers = s.offers;
            renderIncoming();
            render();
        } catch (e) {
            $('#radar').classList.add('off');
            $('#radar').lastChild.textContent = ' AeroDrop arrêté ?';
        }
        const busy = offers.some((o) => ['pending', 'accepted'].includes(o.status));
        timer = setTimeout(poll, document.hidden ? 3000 : busy ? 700 : 1500);
    }

    window.addEventListener('beforeunload', (e) => {
        if ([...outgoing.values()].some((o) => ['waiting', 'running', 'retrying'].includes(o.state))) { e.preventDefault(); e.returnValue = ''; }
    });

    poll().then(() => { renderDevices(); checkManual(); });
    setInterval(checkManual, 10000);
})();
