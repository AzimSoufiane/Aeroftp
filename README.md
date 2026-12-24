# AeroFTP

> ## ⚡ Envoi direct de PC à PC (câble RJ45 ou hotspot, hors ligne)
>
> Double-cliquez sur **`AeroFTP.bat`** (Windows) ou lancez **`./aeroftp.sh`** (Linux/macOS) sur chaque PC.
> Les PC reliés par un câble RJ45 ou au même hotspot apparaissent automatiquement : glissez vos fichiers
> ou dossiers sur l'autre PC, il accepte, et le transfert part directement à la vitesse du câble.
> Voir [Transfert PC à PC](#transfert-pc-à-pc-câble-rj45-ou-hotspot).

> ## 🌐 Client FTP / FTPS / SFTP
>
> L'onglet **Serveur FTP / SFTP** de la même application envoie et télécharge des fichiers et des dossiers sur un
> serveur distant, avec reprise et vérification. Voir [Client FTP](#client-ftp--ftps--sftp).

> **Transfert de fichiers pair à pair, hors ligne, haute vitesse et résilient** — l'idée d'AirDrop pour les PC
> Windows, Linux et macOS, sur un câble RJ45 ou un hotspot, sans Internet, sans serveur central et sans compte.

---

## Présentation & Philosophie

**AeroFTP** envoie des fichiers et des dossiers entiers d'un PC à un autre sur le même réseau local. Chaque PC
exécute la même application : il peut envoyer et recevoir. Il n'y a ni serveur central, ni base de données, ni
compte utilisateur : les PC se trouvent seuls et se parlent directement.

AeroFTP réunit deux usages indépendants dans la même interface :

| Onglet | Pour | Protocoles |
| :--- | :--- | :--- |
| **PC à PC** | Envoyer à un autre PC du même réseau, sans Internet | **HTTP** (TCP 47800), découverte par **diffusion UDP** (47801) |
| **Serveur FTP / SFTP** | Échanger des fichiers avec un serveur existant | **FTP**, **FTPS** explicite et implicite, **SFTP** |

> L'envoi de PC à PC n'utilise **pas** FTP : voir [Protocoles utilisés](#protocoles-utilisés).

### Objectifs clés
* **Hors ligne :** fonctionne sur un câble RJ45 direct (adresses automatiques `169.254.x.x`) ou un hotspot, sans Internet.
* **Vitesse :** envoi en blocs de 8 Mio, 4 en parallèle, directement du navigateur de l'expéditeur au destinataire (119 Mo/s mesurés sur 1 Gbit/s).
* **Reprise automatique :** après une coupure, seuls les blocs manquants sont renvoyés.
* **Consentement :** rien n'est écrit chez le destinataire avant qu'il clique *Accepter*.
* **Zéro installation :** PHP natif (sans extension pour l'envoi PC à PC ; `curl`, `openssl` et `sodium` pour le client FTP) + HTML5 / CSS3 / JavaScript sans bibliothèque ; sous Windows, PHP est livré dans le ZIP de la release.

---

## Architecture en 4 Couches (PC à PC)

| Couche | Fichiers | Responsabilités |
| :--- | :--- | :--- |
| **1. Interface (navigateur)** | `public/app.js`, `public/app.css`, `src/page.php` | Radar des appareils, glisser-déposer de fichiers et dossiers, demandes *Accepter / Refuser*, progression, vitesse et temps restant. |
| **2. Moteur d'envoi (navigateur)** | `public/app.js` (classe `Outgoing`) | Découpe en blocs, 4 envois parallèles, délai adaptatif par bloc, renvoi avec *backoff* exponentiel, calcul du débit (EMA). |
| **3. Serveur local (PHP)** | `public/index.php`, `src/lib.php` | Routes `/p/*` pour les autres PC (offre, blocs, fin, annulation) et `/api/*` pour l'interface locale ; écriture des blocs, vérification, nettoyage des noms. |
| **4. Découverte & stockage** | `bin/discovery.php`, `data/` | Annonce UDP toutes les 2 s et écoute des autres PC (`peers.json`) ; offres en JSON avec verrous `flock` ; blocs dans `.aeroftp-parts/`. |

---

## Diagramme UML d'Architecture (PC à PC)

```mermaid
classDiagram
    direction LR
    class InterfaceNavigateur {
        +glisserDeposer()
        +accepter()
        +refuser()
    }
    class Outgoing {
        +run()
        +upload()
        +finish()
        +cancel()
    }
    class ServeurPHP {
        +offer()
        +chunk(f, c)
        +finish()
        +cancel()
    }
    class Decouverte {
        +annoncer()
        +ecouter()
    }
    class Stockage {
        peers.json
        offres JSON
        .aeroftp-parts/
    }

    InterfaceNavigateur --> Outgoing : 1. Fichiers déposés
    Outgoing --> ServeurPHP : 2. HTTP vers le PC distant
    InterfaceNavigateur --> ServeurPHP : /api/* (local + jeton)
    Decouverte --> Stockage : peers.json
    ServeurPHP --> Stockage : blocs + offres
```

---

## Cycle de Vie d'un Transfert (Pipeline en 5 Étapes)

1. **Découverte**
   * Chaque PC diffuse toutes les 2 s un message UDP (nom, identifiant, port) vers l'adresse de diffusion de chaque interface réseau et vers `255.255.255.255`.
   * Les PC entendus sont rangés dans `data/peers.json` et oubliés après 30 s de silence. Un PC peut aussi être ajouté par son adresse IP.

2. **Offre**
   * Le navigateur de l'expéditeur envoie `POST /p/offer` au PC distant : noms relatifs (dossiers compris) et tailles.
   * Le destinataire répond par un identifiant et une clé secrète propre à l'offre ; rien n'est encore écrit. L'offre expire après 120 s.

3. **Acceptation**
   * L'interface du destinataire affiche *Accepter / Refuser*. À l'acceptation, l'espace disque libre est vérifié et un dossier temporaire `.aeroftp-parts/<id>/` est créé.
   * L'expéditeur interroge `/p/status` jusqu'à lire « accepté ».

4. **Envoi par blocs & reprise**
   * Chaque fichier est découpé en blocs de 8 Mio, envoyés 4 à la fois vers `/p/chunk`. Le destinataire écrit chaque bloc à sa position et note son numéro : l'ordre d'arrivée n'importe pas.
   * Chaque requête a un délai maximal calculé d'après le débit mesuré : un câble débranché est détecté au lieu de bloquer. Un bloc échoué est renvoyé avec une attente croissante ; abandon après 10 minutes sans progrès.

5. **Finalisation & télémétrie**
   * `/p/finish` vérifie que tous les blocs sont présents et que la taille est exacte, puis renomme le fichier sous un nom libre (`nom (1).ext`).
   * Le débit est lissé par moyenne mobile exponentielle à chaque bloc reçu :
     $$R_{\text{ema}} = \alpha \cdot \frac{\Delta B}{\Delta t} + (1 - \alpha) \cdot R_{\text{ema, préc.}}, \quad \alpha = 0.3$$

---

## Protocoles Utilisés

| Protocole | Port | Chiffrement | Rôle dans AeroFTP |
| :--- | :--- | :--- | :--- |
| **UDP (diffusion)** | `47801` | Aucun | Découverte automatique des PC du réseau local, sans routeur ni DHCP. |
| **HTTP** | `47800` | Aucun | Offre, acceptation, envoi des blocs et finalisation ; une seule connexion TCP par requête, un seul port à ouvrir dans le pare-feu. |

| **FTP** | `21` | **Aucun** (avertissement « non chiffré ») | Client FTP : vieux serveurs sans chiffrement. |
| **FTPS** | `21` ou `990` | TLS 1.2 minimum, certificat vérifié | Client FTP : explicite (`AUTH TLS`) ou implicite. |
| **SFTP** | `22` | SSH, clé du serveur approuvée par l'utilisateur | Client FTP : transfert de fichiers sur SSH. |

**Pourquoi HTTP et pas FTP entre deux PC ?** Les navigateurs ne savent plus parler FTP, or l'interface et l'envoi tournent dans
le navigateur. FTP suppose aussi un serveur avec des comptes et un second canal de données souvent bloqué par les
pare-feux. HTTP permet l'envoi parallèle par blocs et la reprise bloc par bloc.

---

## Points Forts Techniques

* **Résilience réseau :** reprise après coupure du câble ou du Wi-Fi, en renvoyant seulement les blocs manquants.
* **Sécurité par défaut :** acceptation obligatoire, clé secrète par transfert, chemins nettoyés (pas de `..`, noms Windows réservés), interface locale protégée (adresse locale + jeton), CSP `script-src 'self'`, aucun écrasement.
* **Performance :** pas de copie intermédiaire ni de base de données ; le débit atteint la limite du câble.
* **Limite connue :** le trafic de PC à PC n'est pas chiffré ; prévu pour un câble direct ou un hotspot privé.

---

## Transfert PC à PC (câble RJ45 ou hotspot)

Transfert direct de PC à PC sur le réseau local, **sans Internet, sans serveur, sans compte et sans base de
données**. Même stack : HTML5 / CSS3 / JavaScript natif / PHP (aucune extension supplémentaire).

### Lancer

1. **Récupérer AeroFTP** sur chaque PC depuis la page
   [Releases](https://github.com/AzimSoufiane/Aeroftp/releases/latest) :
   - Windows : `AeroFTP-windows-x64.zip` (PHP inclus, rien à installer). Si Windows signale
     `VCRUNTIME140.dll` manquant, installez « Microsoft Visual C++ Redistributable » (x64).
   - Linux / macOS : `AeroFTP-linux-macos.zip`, avec PHP 8.1 ou plus récent
     (`sudo apt install php-cli php-curl`, ou `brew install php`).
2. **Pare-feu Windows** (une seule fois) : double-clic sur `aeroftp\pare-feu-windows.bat` et acceptez la
   demande administrateur. Sinon, à la première ouverture, cochez **réseaux privés ET publics** dans la fenêtre
   du pare-feu : un câble direct est classé « réseau public ».
3. **Lancer** : double-clic sur **`AeroFTP.bat`** (ou `./aeroftp.sh`). Si Windows affiche « Windows a protégé
   votre ordinateur », cliquez *Informations complémentaires → Exécuter quand même*. L'interface s'ouvre dans le
   navigateur (`http://localhost:47800`). Laissez la fenêtre noire ouverte pendant les transferts.

### Relier les PC

- **Câble RJ45 direct** : branchez le câble, c'est tout. Sans box, Windows donne automatiquement une adresse
  `169.254.x.x` à chaque PC après quelques secondes ; AeroFTP les trouve tout seul. (Linux : profil réseau
  « Link-Local Only » dans NetworkManager, ou une IP fixe, ex. `192.168.10.1/24` et `192.168.10.2/24`.)
- **Hotspot** : connectez les PC au même hotspot (téléphone ou « Point d'accès mobile » de Windows).
- Si un PC n'apparaît pas (Wi-Fi d'école qui isole les appareils…), ajoutez-le par son adresse IP, affichée en
  haut de son interface.

### Envoyer

Glissez des fichiers ou des **dossiers entiers** sur l'appareil voulu (ou boutons *Fichiers…* / *Dossier…*).
L'autre PC voit une demande **Accepter / Refuser** ; les fichiers arrivent dans `Téléchargements\AeroFTP`
(modifiable). Les deux PC peuvent envoyer et recevoir.

### Performances et fiabilité

- Le navigateur de l'expéditeur lit le fichier et l'envoie **directement** au PC destinataire, en blocs de
  8 Mio, 4 en parallèle, sans copie intermédiaire.
- Mesuré sur un lien limité à 1 Gbit/s : **119 Mo/s** (1,5 Go en 13 s), soit le maximum du câble. Sur
  hotspot, la vitesse dépend du Wi-Fi.
- Câble débranché pendant un envoi : l'envoi se met en « Reconnexion… » et **reprend tout seul** au
  rebranchement (testé : fichier reçu identique, octet pour octet), tant que la page d'envoi reste ouverte.
- Sécurité : rien n'est écrit avant l'acceptation ; chaque transfert a une clé secrète ; noms de fichiers
  nettoyés (pas de `..`, noms Windows réservés) ; l'interface et les réglages ne sont accessibles que depuis
  le PC lui-même (jeton + vérification de l'origine) ; pas d'écrasement (`nom (1).ext`).

---

## Client FTP / FTPS / SFTP

Dans l'interface, onglet **Serveur FTP / SFTP** (ou `http://localhost:47800/#ftp`).

### Utiliser

1. **Ajouter un serveur** : protocole, adresse, identifiant, mot de passe. *Enregistrer et tester* vérifie la connexion.
2. **SFTP, première connexion** : AeroFTP affiche l'empreinte de la clé du serveur. Comparez-la à celle donnée par
   son administrateur avant de l'approuver.
3. **Ouvrir** le serveur, choisir des fichiers ou des dossiers, puis **Envoyer →** ou **← Télécharger**. On peut aussi
   les glisser d'un panneau à l'autre, ou directement sur un dossier.
4. Suivre la **file de transferts** : progression, vitesse, temps restant, annulation, relance. On peut fermer la page :
   les transferts continuent tant qu'AeroFTP tourne.

Le panneau « Ce PC » ne voit que son dossier racine (le dossier personnel au départ, modifiable ; ex. `D:\`). Un fichier
glissé depuis le bureau ne peut pas être déposé dans cet onglet : le navigateur ne dit pas où il se trouve sur le disque.

| Si le fichier existe déjà | Effet |
| :--- | :--- |
| Écraser si plus ancien | Remplace la destination seulement si la source est plus récente |
| Toujours écraser | Remplace toujours |
| Ignorer | Ne touche pas à la destination |
| Garder les deux | Enregistre sous `nom (1).ext` |

### Fiabilité

- **Reprise** à la position déjà reçue (`REST` en FTP, décalage en SFTP), après une coupure, un redémarrage d'AeroFTP
  ou un processus tué. Si la source a changé entre-temps, le fichier repart de zéro.
- **Nouvel essai automatique** après une coupure : 8 tentatives, attente croissante. Un mot de passe refusé, un
  certificat invalide ou une clé SSH changée arrêtent tout de suite les transferts du serveur, sans insister.
- **Fichier temporaire** (`….aeropart`) renommé seulement une fois complet : jamais de fichier à moitié écrit sous son vrai nom.
- **Vérification** de la taille exacte, et du SHA-256 si le serveur sait le calculer (certains serveurs FTP et FTPS,
  jamais SFTP). La ligne du transfert indique laquelle a été faite.

### Sécurité

- Mots de passe chiffrés sur le disque (sodium), jamais renvoyés au navigateur ni écrits dans les journaux. La clé est
  dans le même dossier `data/` : cela ne protège pas d'une personne qui a accès à toute votre session.
- FTPS : TLS 1.2 minimum et certificat vérifié par défaut. SFTP : connexion bloquée si la clé du serveur change.
- FTP simple : tout circule en clair ; l'interface l'affiche.
- Les routes `/api/ftp/*` ne répondent qu'à ce PC, avec le jeton de la page ; rien n'est exposé aux autres PC (`/p/*`).
- Chemins contrôlés : ni `..`, ni lien sortant du dossier racine, ni retour à la ligne injecté dans une commande FTP.

### Architecture

Une requête HTTP ne touche jamais un serveur distant : elle dépose une demande, et des **processus séparés** l'exécutent.
C'est indispensable sous Windows, où `php -S` ne traite qu'une requête à la fois.

```mermaid
classDiagram
    direction LR
    class ProtocolDriver {
        <<interface>>
        +connect()
        +list()
        +stat()
        +get()
        +put()
        +mkdir()
        +rename()
        +delete()
        +sha256()
    }
    class CurlDriver {
        <<abstract>>
    }
    class FTPSDriver {
        ftp, ftps, ftps_implicit
    }
    class SFTPDriver
    class DriverFactory {
        +forSite(site)
    }
    class TransferEngine {
        blocs de 64 à 256 Kio
        points de reprise
        vérification
    }
    class QueueManager {
        2 à 8 workers
    }
    class Worker {
        attente exponentielle
    }
    class Site {
        JSON
    }
    class Transfer {
        JSON
        queued, running, retrying
        done, skipped, failed, cancelled
    }

    ProtocolDriver <|.. CurlDriver
    CurlDriver <|-- FTPSDriver
    CurlDriver <|-- SFTPDriver
    DriverFactory ..> ProtocolDriver : crée
    DriverFactory ..> Site : lit
    QueueManager --> Worker : lance et surveille
    Worker --> Transfer : prend dans la file
    Worker --> TransferEngine
    TransferEngine --> ProtocolDriver
```

Les sites, la file et les réglages sont des fichiers JSON dans `aeroftp/data/ftp/`, écrits de façon atomique sous verrou
`flock`.

### Extensions PHP

`curl` (avec FTP, FTPS et SFTP), `openssl` et `sodium`. Le ZIP Windows les contient et `AeroFTP.bat` les charge. S'il en
manque une, l'onglet dit laquelle et l'envoi de PC à PC fonctionne normalement.

---

## Tests

Tout lancer, en une commande (environ une minute) :

```bash
sudo php tests/run.php
```

Les tests démarrent de vrais serveurs FTP, FTPS et SFTP jetables sur cette machine, jamais de serveur public. `sudo` sert
à ProFTPD, qui doit enfermer le compte de test dans son dossier. Préparation sur Ubuntu ou Debian :

```bash
sudo apt install php-cli php-curl proftpd-core proftpd-mod-crypto openssh-client
```

Ce qui ne peut pas tourner est annoncé « ignoré », jamais compté comme réussi. Facultatif : `vsftpd` ; OpenSSH, avec
`AEROFTP_TEST_SSH=compte:motdepasse` ; l'interface dans Chromium, avec Node.js et Playwright. Une seule partie :
`sudo php tests/run.php p2p` (ou `unitaires`, `pilotes`, `file`, `transferts`, `api`, `interface`, `lanceur`).

La publication d'une version (`.github/workflows/release.yml`) passe d'abord par ces tests, puis lance le ZIP Windows sur
un vrai Windows : rien n'est publié si l'un des deux échoue.

---

## Fichiers

```
AeroFTP.bat / aeroftp.sh      lanceurs (serveur PHP, découverte, service de transfert)
aeroftp/bin/discovery.php     découverte automatique (diffusion UDP, port 47801)
aeroftp/bin/ftp-worker.php    service de transfert FTP / FTPS / SFTP (superviseur et workers)
aeroftp/public/index.php      serveur : offres, réception des blocs, interface locale (port 47800)
aeroftp/public/app.js|.css    interface PC à PC : appareils, glisser-déposer, envoi parallèle, progression
aeroftp/public/ftp.js         interface du client FTP : sites, explorateur, file de transferts
aeroftp/src/                  fonctions communes, page HTML
aeroftp/src/ftp/              client FTP : pilotes, moteur, file, routes /api/ftp/*
aeroftp/pare-feu-windows.bat  règles du pare-feu Windows (PC à PC seulement)
tests/                        tests (php tests/run.php)
```
