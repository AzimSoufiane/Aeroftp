# AeroFTP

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

## Installation

Python 3.11 ou plus récent est requis.

```bash
git clone https://github.com/azimsoufiane/aeroftp.git
cd aeroftp
pip install -e ".[gui]"        # moteur + interface graphique
# pip install -e .             # moteur + ligne de commande uniquement
# pip install -e ".[gui,dev]"  # + outils de test
```

## Utilisation

### Interface graphique

```bash
aeroftp            # ou : python -m aeroftp
```

* **Gestionnaire de sites** (`Ctrl+S`) : profils SFTP, FTPS explicite/implicite ou FTP. Les mots de passe sont stockés dans le trousseau du système (Trousseau macOS, Gestionnaire d'identifiants Windows, Secret Service sous Linux), jamais en clair.
* **Connexion rapide** : protocole, hôte, port, utilisateur, mot de passe — ou une URL complète (`sftp://alice@exemple.fr/var/www`) dans le champ Hôte.
* **Double panneau** : sélectionnez à gauche puis `→` pour téléverser ; sélectionnez à droite puis `←` (ou double-clic sur un fichier) pour télécharger. Clic droit pour créer, renommer ou supprimer.
* **File de transferts** : progression, débit lissé (EMA), ETA, état ; pause/reprise, annulation, nouvelle tentative. Workers (2 à 8), politique de conflit et limite de bande passante se règlent sous les panneaux.
* **Clés d'hôte SSH** : à la première connexion, l'empreinte SHA-256 est affichée et doit être approuvée. Une clé qui change bloque la connexion.

### Ligne de commande

```bash
aeroftp sites add prod sftp://deploy@exemple.fr:22/var/www -p   # -p : demande et stocke le mot de passe
aeroftp sites list
aeroftp trust prod                                             # affiche et approuve la clé d'hôte
aeroftp ls prod /var/www
aeroftp get prod /var/www/backups ./sauvegardes -w 6 -l 5M     # 6 workers, 5 Mio/s max
aeroftp put prod ./site /var/www -c skip                       # conflits : overwrite, skip, rename, newer
```

Une URL peut remplacer le nom de site (`aeroftp ls ftps://alice@exemple.fr/`). Un transfert interrompu (`Ctrl+C`, coupure réseau) reprend au dernier octet validé lorsqu'on relance la même commande.

---

## Structure du code

| Couche | Modules |
| :--- | :--- |
| **1. Présentation & UI** | `ui/main_window.py`, `ui/site_manager.py`, `ui/models.py`, `cli.py` |
| **2. Gestionnaire de Sessions** | `queue.py` (pool de workers, conflits, reprise), `session.py` (canal de navigation, cache), `checkpoint.py`, `backoff.py`, `ratelimit.py`, `telemetry.py` |
| **3. Abstraction Protocolaire** | `protocols/base.py` (`ProtocolDriver`), `protocols/ftp.py` (FTP/FTPS), `protocols/sftp.py` (SFTP) |
| **4. Transport & Stockage I/O** | `transport.py` (tampon circulaire, blocs 64–256 Kio, SHA-256) |

Les fichiers en cours de transfert portent le suffixe `.aeropart` et ne sont renommés qu'une fois la taille (et l'empreinte, si le serveur la fournit) vérifiée. Configuration, sites, checkpoints et `known_hosts` d'AeroFTP sont dans `~/.config/aeroftp/` (Linux), `~/Library/Application Support/AeroFTP/` (macOS) ou `%APPDATA%\AeroFTP\` (Windows) ; la variable `AEROFTP_HOME` permet de changer ce dossier.

## Tests

```bash
pip install -e ".[gui,dev]"
QT_QPA_PLATFORM=offscreen pytest -q
```

Les tests d'intégration démarrent de vrais serveurs locaux FTP/FTPS (`pyftpdlib`) et SFTP (`asyncssh`), simulent des coupures réseau en plein transfert et vérifient la reprise, l'intégrité et la file.

## Limites connues

* FTP : seul le mode **passif** (`EPSV`/`PASV`) est pris en charge.
* Vérification SHA-256 côté serveur : uniquement si le serveur propose `XSHA256` ou `HASH` (FTP), ou autorise la commande `sha256sum` (SFTP). Sinon, seule la taille finale est contrôlée ; l'empreinte locale est tout de même calculée.
* FTPS implicite (port 990) est implémenté mais n'est pas couvert par les tests automatiques (le serveur de test ne le propose pas).
