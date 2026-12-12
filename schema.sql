-- AeroFTP — schéma MySQL 8.0+ / MariaDB 10.6+
-- mysql -u root -p < schema.sql
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS aeroftp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE aeroftp;

-- Comptes utilisateurs
CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username        VARCHAR(50)  NOT NULL,
    email           VARCHAR(255) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,                       -- password_hash(PASSWORD_DEFAULT)
    role            ENUM('admin','user') NOT NULL DEFAULT 'user',
    quota_bytes     BIGINT UNSIGNED NOT NULL DEFAULT 1073741824, -- 1 Gio ; 0 = illimité
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    failed_logins   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until    DATETIME NULL,                               -- verrouillage temporaire
    last_login_at   DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

-- Gestionnaire de sites : serveurs distants, secrets chiffrés (jamais en clair)
CREATE TABLE IF NOT EXISTS sites (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id           INT UNSIGNED NOT NULL,
    name              VARCHAR(100) NOT NULL,
    protocol          ENUM('ftp','ftps','ftps_implicit','sftp') NOT NULL DEFAULT 'sftp',
    host              VARCHAR(255) NOT NULL,
    port              SMALLINT UNSIGNED NULL,                    -- NULL = 21 / 990 / 22 selon le protocole
    username          VARCHAR(255) NOT NULL,
    secret_cipher     VARBINARY(1024) NULL,                      -- sodium secretbox(mot de passe)
    secret_nonce      VARBINARY(24)  NULL,
    remote_dir        VARCHAR(1024) NOT NULL DEFAULT '/',
    verify_tls        TINYINT(1) NOT NULL DEFAULT 1,
    host_key          VARCHAR(2048) NULL,                        -- clé d'hôte SSH approuvée (« type base64 »)
    host_key_sha256   VARCHAR(100) NULL,                         -- son empreinte SHA256:…
    server_features   VARCHAR(255) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sites_user_name (user_id, name),
    CONSTRAINT fk_sites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Métadonnées des fichiers de l'espace de travail de chaque utilisateur
CREATE TABLE IF NOT EXISTS files (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    path            VARCHAR(1024) NOT NULL,                      -- relatif et normalisé, ex. /docs/a.pdf
    path_hash       BINARY(32) NOT NULL,                         -- SHA-256(path) pour l'index unique
    is_dir          TINYINT(1) NOT NULL DEFAULT 0,
    size_bytes      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    mime_type       VARCHAR(127) NULL,                           -- détecté par finfo
    sha256          CHAR(64) NULL,
    modified_at     DATETIME NOT NULL,                           -- UTC
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_files_user_path (user_id, path_hash),
    KEY idx_files_user (user_id),
    CONSTRAINT fk_files_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- File d'attente et historique des transferts
CREATE TABLE IF NOT EXISTS transfers (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id           INT UNSIGNED NOT NULL,
    site_id           INT UNSIGNED NULL,                         -- NULL : navigateur <-> espace
    batch_id          CHAR(32) NULL,                             -- un dossier exploré en largeur
    direction         ENUM('browser_upload','browser_download','get','put') NOT NULL,
    source_path       VARCHAR(1024) NOT NULL,
    dest_path         VARCHAR(1024) NOT NULL,
    state             ENUM('queued','running','retrying','done','skipped','failed','cancelled')
                      NOT NULL DEFAULT 'queued',
    conflict_policy   ENUM('overwrite','skip','rename','newer') NOT NULL DEFAULT 'newer',
    bytes_total       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    bytes_acked       BIGINT UNSIGNED NOT NULL DEFAULT 0,        -- B_ack : offset de reprise
    source_mtime      DATETIME NULL,                             -- source modifiée => reprise à 0
    sha256            CHAR(64) NULL,
    rate_ema_bps      DOUBLE NOT NULL DEFAULT 0,                 -- débit lissé EMA, alpha = 0.25
    attempts          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at   DATETIME NULL,                             -- backoff exponentiel
    worker_id         VARCHAR(64) NULL,                          -- bail détenu par un worker
    heartbeat_at      DATETIME NULL,                             -- bail expiré => tâche remise en file
    error_message     VARCHAR(1000) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at        DATETIME NULL,
    finished_at       DATETIME NULL,
    KEY idx_transfers_queue (state, next_attempt_at),
    KEY idx_transfers_user (user_id, created_at),
    CONSTRAINT fk_transfers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_transfers_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Journal d'audit (une ligne par action, jamais modifiée)
CREATE TABLE IF NOT EXISTS activity_log (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NULL,
    action       VARCHAR(40) NOT NULL,
    target       VARCHAR(1024) NULL,
    site_id      INT UNSIGNED NULL,
    transfer_id  BIGINT UNSIGNED NULL,
    ip_address   VARBINARY(16) NULL,                             -- inet_pton
    user_agent   VARCHAR(255) NULL,
    details      JSON NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_activity_user (user_id, created_at),
    KEY idx_activity_action (action, created_at),
    CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_activity_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL,
    CONSTRAINT fk_activity_transfer FOREIGN KEY (transfer_id) REFERENCES transfers(id) ON DELETE SET NULL
) ENGINE=InnoDB;
