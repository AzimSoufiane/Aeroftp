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
| **FTP** | `21` | Aucun (Clair) | Mode de compatibilité ; double canal TCP (contrôle + données passives) ; idéal sur réseau local de confiance. |
| **FTPS** | `21` / `990` | TLS 1.2 / 1.3 | Chiffre commandes et données ; réutilisation de session TLS pour accélérer les transferts de petits fichiers. |
| **SFTP** | `22` | SSHv2 | Connexion TCP unique multiplexée et chiffrée ; traverse facilement les pare-feux ; accès aléatoire natif par offset. |

---

## Points Forts Techniques

* **Résilience réseau :** Reprise au dernier octet validé sans perte de progression lors des micro-coupures Wi-Fi ou VPN.
* **Sécurité par défaut :** Validation stricte des clés d'hôte et stockage zéro-clair des secrets dans le gestionnaire d'identifiants de l'OS.
* **Performance prévisible :** Isolation complète entre le thread UI et les workers I/O.
