# AeroFTP

> ## ⚡ Envoi direct de PC à PC (câble RJ45 ou hotspot, hors ligne)
>
> Double-cliquez sur **`AeroFTP.bat`** (Windows) ou lancez **`./aeroftp.sh`** (Linux/macOS) sur chaque PC.
> Les PC reliés par un câble RJ45 ou au même hotspot apparaissent automatiquement : glissez vos fichiers
> ou dossiers sur l'autre PC, il accepte, et le transfert part directement à la vitesse du câble.
> Voir [Transfert PC à PC](#transfert-pc-à-pc-câble-rj45-ou-hotspot).

> **Transfert de fichiers pair à pair, hors ligne, haute vitesse et résilient** — l'idée d'AirDrop pour les PC
> Windows, Linux et macOS, sur un câble RJ45 ou un hotspot, sans Internet, sans serveur central et sans compte.

---

## Présentation & Philosophie

**AeroFTP** envoie des fichiers et des dossiers entiers d'un PC à un autre sur le même réseau local. Chaque PC
exécute la même application : il peut envoyer et recevoir. Il n'y a ni serveur central, ni base de données, ni
compte utilisateur : les PC se trouvent seuls et se parlent directement.

> Malgré son nom, AeroFTP **n'utilise pas le protocole FTP**. Les fichiers passent par **HTTP** (port TCP 47800)
> et les PC se découvrent par **diffusion UDP** (port 47801). Voir [Protocoles utilisés](#protocoles-utilisés).

### Objectifs clés
* **Hors ligne :** fonctionne sur un câble RJ45 direct (adresses automatiques `169.254.x.x`) ou un hotspot, sans Internet.
* **Vitesse :** envoi en blocs de 8 Mio, 4 en parallèle, directement du navigateur de l'expéditeur au destinataire (119 Mo/s mesurés sur 1 Gbit/s).
* **Reprise automatique :** après une coupure, seuls les blocs manquants sont renvoyés.
* **Consentement :** rien n'est écrit chez le destinataire avant qu'il clique *Accepter*.
* **Zéro installation :** PHP natif (sans extension) + HTML5 / CSS3 / JavaScript sans bibliothèque ; sous Windows, PHP est livré dans le ZIP de la release.

---

## Architecture en 4 Couches

| Couche | Fichiers | Responsabilités |
| :--- | :--- | :--- |
| **1. Interface (navigateur)** | `public/app.js`, `public/app.css`, `src/page.php` | Radar des appareils, glisser-déposer de fichiers et dossiers, demandes *Accepter / Refuser*, progression, vitesse et temps restant. |
| **2. Moteur d'envoi (navigateur)** | `public/app.js` (classe `Outgoing`) | Découpe en blocs, 4 envois parallèles, délai adaptatif par bloc, renvoi avec *backoff* exponentiel, calcul du débit (EMA). |
| **3. Serveur local (PHP)** | `public/index.php`, `src/lib.php` | Routes `/p/*` pour les autres PC (offre, blocs, fin, annulation) et `/api/*` pour l'interface locale ; écriture des blocs, vérification, nettoyage des noms. |
| **4. Découverte & stockage** | `bin/discovery.php`, `data/` | Annonce UDP toutes les 2 s et écoute des autres PC (`peers.json`) ; offres en JSON avec verrous `flock` ; blocs dans `.aeroftp-parts/`. |

---

## Diagramme UML d'Architecture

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

**Pourquoi HTTP et pas FTP ?** Les navigateurs ne savent plus parler FTP, or l'interface et l'envoi tournent dans
le navigateur. FTP suppose aussi un serveur avec des comptes et un second canal de données souvent bloqué par les
pare-feux. HTTP permet l'envoi parallèle par blocs et la reprise bloc par bloc.

---

## Points Forts Techniques

* **Résilience réseau :** reprise après coupure du câble ou du Wi-Fi, en renvoyant seulement les blocs manquants.
* **Sécurité par défaut :** acceptation obligatoire, clé secrète par transfert, chemins nettoyés (pas de `..`, noms Windows réservés), interface locale protégée (adresse locale + jeton), CSP `script-src 'self'`, aucun écrasement.
* **Performance :** pas de copie intermédiaire ni de base de données ; le débit atteint la limite du câble.
* **Limite connue :** le trafic n'est pas chiffré ; prévu pour un câble direct ou un hotspot privé.

---

## Transfert PC à PC (câble RJ45 ou hotspot)

Transfert direct de PC à PC sur le réseau local, **sans Internet, sans serveur, sans compte et sans base de
données**. Même stack : HTML5 / CSS3 / JavaScript natif / PHP (aucune extension supplémentaire).

### Lancer

1. **Récupérer AeroFTP** sur chaque PC depuis la page
   [Releases](https://github.com/AzimSoufiane/Aeroftp/releases/latest) :
   - Windows : `AeroFTP-windows-x64.zip` (PHP inclus, rien à installer). Si Windows signale
     `VCRUNTIME140.dll` manquant, installez « Microsoft Visual C++ Redistributable » (x64).
   - Linux / macOS : `AeroFTP-linux-macos.zip`, avec PHP 8 installé (`sudo apt install php-cli`).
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

### Fichiers

```
AeroFTP.bat / aeroftp.sh     lanceurs (serveur PHP + découverte)
aeroftp/bin/discovery.php     découverte automatique (diffusion UDP, port 47801)
aeroftp/public/index.php      serveur : offres, réception des blocs, interface locale (port 47800)
aeroftp/public/app.js|.css    interface : appareils, glisser-déposer, envoi parallèle, progression
aeroftp/src/                  fonctions communes, page HTML
aeroftp/pare-feu-windows.bat  règles du pare-feu Windows
```
