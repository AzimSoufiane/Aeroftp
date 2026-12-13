# AeroFTP

> ## ⚡ Envoi direct de PC à PC (câble RJ45 ou hotspot, hors ligne)
>
> Double-cliquez sur **`AeroFTP.bat`** (Windows) ou lancez **`./aeroftp.sh`** (Linux/macOS) sur chaque PC.
> Les PC reliés par un câble RJ45 ou au même hotspot apparaissent automatiquement : glissez vos fichiers
> ou dossiers sur l'autre PC, il accepte, et le transfert part directement à la vitesse du câble.
> Voir [Transfert PC à PC](#transfert-pc-à-pc-câble-rj45-ou-hotspot).


> **Client de transfert de fichiers haute vitesse, léger et résilient** — Conçu avec une architecture asynchrone non bloquante supportant **FTP**, **FTPS** et **SFTP**.

---

## Présentation & Philosophie

**AeroFTP** relie les espaces de travail locaux aux serveurs distants avec une empreinte mémoire minimale, une gestion d'état déterministe et une reprise réseau résiliente. Contrairement aux clients lourds reposant sur des démons persistants en arrière-plan, AeroFTP sépare strictement son interface graphique d'un moteur de transfert asynchrone capable de saturer la bande passante disponible.

### Objectifs clés
* **Multi-protocoles sécurisés :** Support natif de **FTP**, **FTPS** (TLS 1.2/1.3 explicite & implicite) et **SFTP** (SSHv2).
* **Concurrence non bloquante :** L'interface utilisateur reste fluide à 100 % pendant les opérations I/O réseau, disque et cryptographiques.
* **Reprise déterministe :** Sauvegarde automatique des points de contrôle (*checkpoints*) pour reprendre instantanément les transferts interrompus.

---

## Architecture Système en 4 Couches

| Couche | Responsabilités Principales |
| :--- | :--- |
| **1. Présentation & UI** | Explorateur double panneau (local/distant), suivi de file d'attente en temps réel, télémétrie de débit et gestionnaire de sites. |
| **2. Gestionnaire de Sessions** | Planifie le pool de workers concurrents, gère les reconnexions (*exponential backoff*), limite la bande passante et gère les checkpoints. |
| **3. Abstraction Protocolaire** | Interface unifiée traduisant les opérations abstraites (`LIST`, `GET`, `PUT`, `STAT`) vers des flux FTPS ou des canaux SFTP. |
| **4. Transport & Stockage I/O** | Sockets asynchrones non bloquants, chiffrement TLS/SSH, tampons circulaires par blocs et vérification d'intégrité SHA-256. |

---

## Diagramme UML d'Architecture

```mermaid
classDiagram
    direction LR
    class InterfaceUI {
        +afficherDossier()
        +ajouterFile()
    }
    class QueueManager {
        +planifier()
        +checkpoint(offset)
    }
    class TransferEngine {
        +connecter()
        +streamerBlocs()
    }
    class ProtocolDriver {
        <<interface>>
        +get()
        +put()
        +rest(offset)
    }
    class SFTPDriver {
        +Canal SSHv2 (Port 22)
    }
    class FTPSDriver {
        +TLS + PASV (Port 21)
    }

    InterfaceUI --> QueueManager : 1. Requête
    QueueManager --> TransferEngine : 2. Worker
    TransferEngine --> ProtocolDriver : 3. Délègue
    ProtocolDriver <|.. SFTPDriver : implements
    ProtocolDriver <|.. FTPSDriver : implements
```

---

## Cycle de Vie Opérationnel (Pipeline en 5 Étapes)

1. **Établissement de Connexion & Authentification**
   * Chargement sécurisé des profils (`sftp://hote:22` ou `ftps://hote:21`) depuis le trousseau système chiffré.
   * Validation des certificats X.509 (`AUTH TLS` + `PASV`/`EPSV`) ou des empreintes SSH (`known_hosts`, clés Ed25519/RSA).
   * Détection automatique des extensions serveur via `FEAT` (`UTF8`, `MLSD`, `REST`).

2. **Indexation & Mise en Cache**
   * Listage asynchrone des répertoires avec normalisation des métadonnées (taille exacte, horodatage UTC, permissions POSIX).
   * Mise en cache mémoire avec TTL configurable pour éliminer les requêtes redondantes.

3. **Planification de la File & Pool de Workers**
   * Exploration récursive en largeur pour construire une file atomique de tâches.
   * Exécution parallèle via un pool borné de $N$ workers ($N \in [2, 8]$), gardant un canal dédié à la navigation interactive.
   * Politiques de résolution de conflits : *Écraser*, *Ignorer*, *Renommer* ou *Écraser si plus récent*.

4. **Streaming par Blocs & Reprise (*Checkpointing*)**
   * Transfert par blocs mémoire de $64\text{ Kio}$ à $256\text{ Kio}$ via tampons circulaires pré-alloués (*ring buffers*).
   * En cas de coupure réseau, enregistrement de l'offset exact $B_{\text{ack}}$, reconnexion automatique avec *backoff* exponentiel et reprise via `REST` (FTP) ou offset SFTP.

5. **Vérification d'Intégrité & Télémétrie**
   * Contrôle d'empreinte SHA-256 (`XSHA256`, `HASH` ou commande SSH) et validation stricte de la taille finale.
   * Lissage du débit instantané $R(t)$ et de l'ETA par moyenne mobile exponentielle (EMA) toutes les $500\text{ ms}$ :
     $$R_{\text{ema}}(t) = \alpha \cdot \frac{\Delta B}{\Delta t} + (1 - \alpha) \cdot R_{\text{ema}}(t - 1), \quad \alpha = 0.25$$

---

## Comparatif des Protocoles Supportés

| Protocole | Port | Chiffrement | Comportement Opérationnel dans AeroFTP |
| :--- | :--- | :--- | :--- |
| **FTP** | `21` | (None) | Mode de compatibilité ; double canal TCP (contrôle + données passives) ; idéal sur réseau local de confiance. |
| **FTPS** | `21` / `990` | TLS 1.2 / 1.3 | Chiffre commandes et données ; réutilisation de session TLS pour accélérer les transferts de petits fichiers. |
| **SFTP** | `22` | SSHv2 | Connexion TCP unique multiplexée et chiffrée ; traverse facilement les pare-feux ; accès aléatoire natif par offset. |

---

## Points Forts Techniques

* **Résilience réseau :** Reprise au dernier octet validé sans perte de progression lors des micro-coupures Wi-Fi ou VPN.
* **Sécurité par défaut :** Validation stricte des clés d'hôte et stockage zéro-clair des secrets dans le gestionnaire d'identifiants de l'OS.
* **Performance prévisible :** Isolation complète entre le thread UI et les workers I/O.

---

## Transfert PC à PC (câble RJ45 ou hotspot)

Transfert direct de PC à PC sur le réseau local, **sans Internet, sans serveur, sans compte et sans base de
données**. Même stack : HTML5 / CSS3 / JavaScript natif / PHP (aucune extension supplémentaire).

### Lancer

1. **Récupérer AeroFTP** sur chaque PC : sur GitHub, *Code → Download ZIP*, puis décompressez.
2. **PHP** (une seule fois, aucune installation) :
   - Windows : sur windows.php.net/download, prenez le **Zip « VS17 x64 Thread Safe »** de PHP 8.3 ou plus récent
     et décompressez-le dans le dossier `aeroftp\php\` (on doit avoir `aeroftp\php\php.exe`). Un PHP déjà
     installé (XAMPP…) marche aussi. Si Windows signale `VCRUNTIME140.dll` manquant, installez
     « Microsoft Visual C++ Redistributable » (x64).
   - Linux : `sudo apt install php-cli`.
3. **Pare-feu Windows** (une seule fois) : double-clic sur `aeroftp\pare-feu-windows.bat` et acceptez la
   demande administrateur. Sinon, à la première ouverture, cochez **réseaux privés ET publics** dans la fenêtre
   du pare-feu : un câble direct est classé « réseau public ».
4. **Lancer** : double-clic sur **`AeroFTP.bat`** (ou `./aeroftp.sh`). Si Windows affiche « Windows a protégé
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
