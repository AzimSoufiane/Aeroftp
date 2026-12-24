/* Lancé par interface.php. Chaque test repart d'un AeroFTP vierge partagé, dans l'ordre. */
'use strict';
const { chromium } = require('playwright');
const fs = require('fs');
const crypto = require('crypto');
const path = require('path');

const c = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const PC = c.a.dossier;
const SRV = c.racine;
const sha = (f) => crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex');
const bilan = [0, 0, 0];
function egal(attendu, obtenu, msg = '') {
    if (JSON.stringify(attendu) !== JSON.stringify(obtenu)) throw new Error(`${msg} attendu ${JSON.stringify(attendu)}, obtenu ${JSON.stringify(obtenu)}`);
}
async function attend(fn, quoi, max = 15000) {
    for (const fin = Date.now() + max; Date.now() < fin; await new Promise((r) => setTimeout(r, 50))) if (await fn()) return;
    throw new Error('délai dépassé : ' + quoi);
}

(async () => {
    const nav = await chromium.launch();
    const ctx = await nav.newContext({ viewport: { width: 1200, height: 1000 }, deviceScaleFactor: c.captures ? 2 : 1, locale: 'fr-FR' });
    ctx.setDefaultTimeout(12000);
    const page = await ctx.newPage();
    const erreurs = [];
    const surveille = (p) => {
        p.on('pageerror', (e) => erreurs.push(e.message));
        p.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) erreurs.push(m.text()); });
    };
    surveille(page);
    const test = async (nom, fn) => {
        const t = Date.now();
        try {
            await fn();
            bilan[0]++;
            const s = (Date.now() - t) / 1000;
            console.log(`  ✔ ${nom}${s >= 2 ? ` (${s.toFixed(0)} s)` : ''}`);
        } catch (e) {
            bilan[1]++;
            console.log(`  ✘ ${nom}\n      ${String(e.message).split('\n').slice(0, 4).join('\n      ')}`);
            if (c.captures) await page.screenshot({ path: `${c.captures}/echec-${bilan[1]}.png` }).catch(() => {});
            await page.evaluate(() => document.querySelectorAll('dialog').forEach((d) => d.close())).catch(() => {});
        }
    };
    const capture = async (n, p = page) => { if (c.captures) { await p.screenshot({ path: `${c.captures}/${n}.png`, fullPage: true }); } };

    const local = page.locator('#pane-local');
    const distant = page.locator('#pane-remote');
    const ligne = (pane, nom) => pane.locator('tbody tr', { has: page.locator(`input[aria-label="Sélectionner ${nom}"]`) });
    const coche = (pane, nom) => ligne(pane, nom).locator('input').click();
    const boite = page.locator('dialog');
    const carte = (nom) => page.locator('.site', { has: page.getByText(nom, { exact: true }) });
    const transfert = (nom) => page.locator('#ftp-transfers .transfer', { has: page.locator('.title', { hasText: nom }) }).first();
    const fini = (nom) => transfert(nom).locator('.state-done').waitFor();
    const ajoute = async (nom, protocole, bouton, plus = async () => {}) => {
        await page.click('#ftp-new');
        await boite.locator('[name=protocol]').selectOption(protocole);
        await boite.locator('[name=host]').fill('localhost');
        await boite.locator('[name=port]').fill(String(c.ports[nom] ?? c.ports[protocole]));
        await boite.locator('[name=username]').fill(c.compte);
        await boite.locator('[name=password]').fill(c.passe);
        await boite.locator('[name=name]').fill(nom);
        await plus();
        await boite.getByRole('button', { name: bouton, exact: true }).click();
    };

    fs.mkdirSync(`${PC}/projet é/vide`, { recursive: true });
    fs.writeFileSync(`${PC}/projet é/gros.bin`, crypto.randomBytes(3e6));
    fs.writeFileSync(`${PC}/projet é/rien.txt`, '');
    fs.writeFileSync(`${PC}/note.txt`, 'bonjour');
    fs.writeFileSync(`${PC}/<img src=x onerror=alert(1)>.txt`, 'x');

    await test('l\'onglet s\'ouvre, mémorisé dans l\'adresse, sans toucher à l\'onglet PC à PC', async () => {
        await page.goto(`http://localhost:${c.a.port}/`);
        egal([true, false], [await page.locator('#tab-pc').isVisible(), await page.locator('#tab-ftp').isVisible()]);
        await page.click('#tab-btn-ftp');
        await ligne(local, 'note.txt').waitFor();
        egal([false, true], [await page.locator('#tab-pc').isVisible(), await page.locator('#ftp-notice').isHidden()]);
        await page.reload();
        await ligne(local, 'note.txt').waitFor();
    });
    await test('FTP simple : avertissement « non chiffré » dans le formulaire, la carte et le panneau', async () => {
        await ajoute('ftp', 'ftp', 'Enregistrer', async () => egal(true, await boite.getByText('Non chiffré').isVisible()));
        await carte('ftp').getByText('non chiffré').waitFor();
        await carte('ftp').getByRole('button', { name: 'Ouvrir' }).click();
        await distant.getByText('Dossier vide.').waitFor();
        egal(true, await distant.locator('h2').getByText('non chiffré').isVisible());
    });
    await test('le port suit le protocole ; erreur de saisie affichée sans perdre le formulaire', async () => {
        await page.click('#ftp-new');
        const port = boite.locator('[name=port]');
        const vus = [];
        for (const p of ['ftp', 'ftps_implicit', 'sftp']) { await boite.locator('[name=protocol]').selectOption(p); vus.push(await port.inputValue()); }
        egal(['21', '990', '22'], vus);
        await boite.locator('[name=host]').fill('pas valide');
        await boite.getByRole('button', { name: 'Enregistrer', exact: true }).click();
        await boite.getByRole('alert').getByText('Adresse du serveur invalide').waitFor();
        egal('pas valide', await boite.locator('[name=host]').inputValue());
        await page.keyboard.press('Escape');
        await boite.waitFor({ state: 'detached' });
    });
    await test('modifier un serveur sans ressaisir le mot de passe', async () => {
        await carte('ftp').getByRole('button', { name: 'Modifier' }).click();
        egal('', await boite.locator('[name=password]').inputValue());
        await boite.locator('[name=name]').fill('Mon FTP');
        await boite.getByRole('button', { name: 'Enregistrer et tester' }).click();
        await page.getByText('Mon FTP : connexion réussie').waitFor();
    });
    await test('dossiers : créer, renommer, supprimer avec confirmation, des deux côtés', async () => {
        for (const [pane, dir] of [[local, PC], [distant, SRV]]) {
            await pane.getByRole('button', { name: 'Nouveau dossier' }).click();
            await boite.locator('[name=nom]').fill('essai à');
            await boite.getByRole('button', { name: 'Créer' }).click();
            await coche(pane, 'essai à');
            await pane.getByRole('button', { name: 'Renommer' }).click();
            await boite.locator('[name=nom]').fill('essai 2');
            await boite.getByRole('button', { name: 'Renommer' }).click();
            await coche(pane, 'essai 2');
            await pane.getByRole('button', { name: 'Supprimer' }).click();
            await boite.getByRole('button', { name: 'Annuler' }).click();
            egal(true, fs.existsSync(`${dir}/essai 2`), 'annulé');
            await pane.getByRole('button', { name: 'Supprimer' }).click();
            await boite.getByRole('button', { name: 'Supprimer' }).click();
            await ligne(pane, 'essai 2').waitFor({ state: 'detached' });
            egal(false, fs.existsSync(`${dir}/essai 2`));
        }
    });
    await test('envoyer un dossier (bouton), puis le télécharger ailleurs', async () => {
        await coche(local, 'projet é');
        await page.click('#ftp-upload');
        await fini('gros.bin');
        await fini('rien.txt');
        egal([sha(`${PC}/projet é/gros.bin`), 0, true], [sha(`${SRV}/projet é/gros.bin`), fs.statSync(`${SRV}/projet é/rien.txt`).size, fs.existsSync(`${SRV}/projet é/vide`)]);
        egal(true, /SHA-256 vérifié/.test(await transfert('gros.bin').textContent()));
        await page.click('#ftp-clear');
        await transfert('gros.bin').waitFor({ state: 'detached' });
        await ligne(local, 'Downloads').getByRole('button').click();
        await local.getByText('Dossier vide.').waitFor();
        await coche(distant, 'projet é');
        await page.click('#ftp-download');
        await ligne(local, 'projet é').waitFor();
        await fini('gros.bin');
        egal(sha(`${SRV}/projet é/gros.bin`), sha(`${PC}/Downloads/projet é/gros.bin`));
        await local.getByRole('button', { name: 'Dossier parent' }).click();
        await ligne(local, 'note.txt').waitFor();
    });
    await test('glisser d\'un panneau à l\'autre, sur un dossier précis', async () => {
        await ligne(local, 'note.txt').dragTo(ligne(distant, 'projet é'));
        await fini('note.txt');
        egal('bonjour', fs.readFileSync(`${SRV}/projet é/note.txt`, 'utf8'));
        await ligne(local, 'note.txt').dragTo(distant.locator('.files'), { targetPosition: { x: 200, y: 330 } });
        await ligne(distant, 'note.txt').waitFor(); // relu automatiquement à l'arrivée du fichier
        egal('bonjour', fs.readFileSync(`${SRV}/note.txt`, 'utf8'));
    });
    await test('conflit : « ignorer » puis « garder les deux »', async () => {
        fs.writeFileSync(`${SRV}/note.txt`, 'du serveur');
        fs.chownSync(`${SRV}/note.txt`, fs.statSync(SRV).uid, fs.statSync(SRV).gid);
        for (const [regle, etat] of [['skip', 'Ignoré'], ['rename', 'Terminé']]) {
            await page.click('#ftp-clear');
            await page.waitForFunction(() => !document.querySelector('#ftp-transfers .transfer'));
            await page.selectOption('#ftp-policy', regle);
            await coche(local, 'note.txt');
            await page.click('#ftp-upload');
            await transfert('note.txt').getByText(etat, { exact: true }).waitFor();
        }
        egal('du serveur', fs.readFileSync(`${SRV}/note.txt`, 'utf8'));
        egal(true, /enregistré sous note.*\.txt/.test(await transfert('note.txt').textContent()));
        await page.selectOption('#ftp-policy', 'newer');
    });
    await test('SFTP : empreinte montrée, refus possible, puis approbation', async () => {
        await ajoute('sftp', 'sftp', 'Enregistrer');
        await carte('sftp').getByRole('button', { name: 'Ouvrir' }).click();
        await boite.getByText(c.empreinte).waitFor();
        await capture('cle-ssh');
        await boite.getByRole('button', { name: 'Annuler' }).click();
        await distant.locator('.message').getByText(/clé|empreinte/i).waitFor();
        await distant.getByRole('button', { name: 'Actualiser' }).click();
        await boite.getByRole('button', { name: 'Approuver et continuer' }).click();
        await ligne(distant, 'projet é').waitFor();
    });
    await test('SFTP : clé changée, alerte avec les deux empreintes', async () => {
        const f = `${c.a.env.AEROFTP_DATA}/ftp/sites.json`; // comme si un autre serveur avait été approuvé
        const sites = JSON.parse(fs.readFileSync(f, 'utf8'));
        const s = Object.values(sites).find((x) => x.name === 'sftp');
        s.host_key = fs.readFileSync(path.join(SRV, '..', 'cle2.pub'), 'utf8').split(' ').slice(0, 2).join(' ').trim();
        fs.writeFileSync(f, JSON.stringify(sites));
        await carte('sftp').getByRole('button', { name: 'Tester' }).click();
        await boite.getByText('La clé de ce serveur a changé').waitFor();
        egal(2, await boite.locator('.key').count());
        await capture('cle-changee');
        await boite.getByRole('button', { name: 'Annuler' }).click();
        await page.locator('.toast.error').filter({ hasText: 'sftp' }).first().waitFor();
        await carte('sftp').getByRole('button', { name: 'Tester' }).click();
        await boite.getByRole('button', { name: 'Remplacer la clé approuvée' }).click();
        await page.getByText('sftp : connexion réussie').waitFor();
    });
    await test('certificat refusé : erreur claire', async () => {
        await ajoute('tls_autosigne', 'ftps', 'Enregistrer et tester');
        await page.locator('.toast.error').filter({ hasText: /tls_autosigne.*certificat/i }).waitFor();
        await carte('tls_autosigne').getByRole('button', { name: 'Supprimer' }).click();
        await boite.getByRole('button', { name: 'Supprimer' }).click();
        await carte('tls_autosigne').waitFor({ state: 'detached' });
    });
    await test('gros transfert : vitesse, annulation, relance, page fermée puis rouverte', async () => {
        fs.writeFileSync(`${PC}/film.bin`, crypto.randomBytes(16e6));
        await ajoute('ftps_lent', 'ftps', 'Enregistrer');
        await carte('ftps_lent').getByRole('button', { name: 'Ouvrir' }).click();
        await ligne(distant, 'note.txt').waitFor();
        await local.getByRole('button', { name: 'Actualiser' }).click();
        await coche(local, 'film.bin');
        await page.click('#ftp-upload');
        await transfert('film.bin').getByText(/\/s/).waitFor();
        await capture('transfert');
        await transfert('film.bin').getByRole('button', { name: 'Annuler' }).click();
        await transfert('film.bin').locator('.state-cancelled').waitFor();
        await transfert('film.bin').getByRole('button', { name: 'Relancer' }).click();
        await transfert('film.bin').locator('.state-running').waitFor();
        await page.goto('about:blank');
        await new Promise((r) => setTimeout(r, 1500));
        await page.goto(`http://localhost:${c.a.port}/#ftp`);
        await fini('film.bin');
        egal(sha(`${PC}/film.bin`), sha(`${SRV}/film.bin`));
    });
    await test('changer le dossier racine du panneau local', async () => {
        const racine = async (dossier) => {
            await local.getByRole('button', { name: 'Changer de dossier racine' }).click();
            await boite.locator('[name=root]').fill(dossier);
            await boite.getByRole('button', { name: 'Enregistrer' }).click();
        };
        await racine('/nexiste/pas');
        await boite.getByRole('alert').getByText('dossier existant').waitFor();
        await page.keyboard.press('Escape');
        await racine(`${PC}/projet é`);
        await ligne(local, 'gros.bin').waitFor();
        await racine(PC);
        await ligne(local, 'note.txt').waitFor();
    });
    await test('un nom de fichier piégé s\'affiche comme du texte', async () => {
        await ligne(local, '<img src=x onerror=alert(1)>.txt').waitFor();
        egal(0, await page.locator('img').count());
    });
    await test('un fichier déposé dans l\'onglet FTP ne part pas vers un autre PC', async () => {
        await page.evaluate(() => {
            const dt = new DataTransfer();
            dt.items.add(new File(['x'], 'x.txt'));
            for (const t of ['dragenter', 'dragover', 'drop']) document.querySelector('#pane-local').dispatchEvent(new DragEvent(t, { bubbles: true, cancelable: true, dataTransfer: dt }));
        });
        await page.getByText('le navigateur ne dit pas où').waitFor();
        egal(true, await page.locator('#page-drop').isHidden());
    });
    await test('petit écran : rien ne déborde', async () => {
        await page.setViewportSize({ width: 390, height: 800 });
        egal(true, await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'largeur');
        await capture('mobile');
        await page.setViewportSize({ width: 1200, height: 1000 });
    });
    const b = await ctx.newPage();
    surveille(b);
    await test('PC sans extension : message dans l\'onglet FTP, PC à PC entier', async () => {
        await b.goto(`http://localhost:${c.b.port}/#ftp`);
        await b.getByText('Client FTP indisponible').waitFor();
        egal(false, await b.locator('#ftp-app').isVisible());
        await capture('sans-extension', b);
    });
    await test('PC à PC : envoi réel, demande visible même depuis l\'onglet FTP', async () => {
        await page.click('#tab-btn-pc');
        await page.fill('#ip-input', `127.0.0.1:${c.b.port}`);
        await page.click('#add-ip button');
        const [choix] = await Promise.all([page.waitForEvent('filechooser'), page.locator('.device').getByRole('button', { name: 'Fichiers…' }).click()]);
        await choix.setFiles(`${PC}/film.bin`);
        await b.getByRole('button', { name: 'Accepter' }).click();
        await page.locator('#transfers .state-done').waitFor();
        egal(sha(`${PC}/film.bin`), sha(`${c.b.dossier}/Downloads/AeroFTP/film.bin`));
        await capture('pc-a-pc');
    });
    await test('service arrêté : bandeau d\'avertissement', async () => {
        process.kill(c.pid, 'SIGKILL');
        await page.click('#tab-btn-ftp');
        await page.getByText('Le service de transfert ne tourne pas').waitFor();
    });
    await test('aucune erreur JavaScript ni blocage CSP', async () => egal([], erreurs));
    await nav.close();
    console.log(`@@ ${bilan.join(' ')}`);
    process.exit(bilan[1] ? 1 : 0);
})().catch((e) => { console.log('  ✘ ' + e.stack); process.exit(1); });
