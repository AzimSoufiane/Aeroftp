<?php
declare(strict_types=1);

namespace AeroFTP;

/** FTP en clair (« ftp »), FTPS explicite (« ftps », AUTH TLS) et FTPS implicite (« ftps_implicit »). */
final class FTPSDriver extends CurlDriver
{
    /** @var array<string, string> extensions annoncées par FEAT => paramètres */
    private array $feat = [];
    /**
     * Session en TLS 1.2 : beaucoup de serveurs exigent que le canal de données réutilise la session TLS
     * du canal de commande, ce que curl ne garantit pas en TLS 1.3 (envois refusés une fois sur deux).
     * TLS 1.3 n'est utilisé que si le serveur n'accepte rien d'autre ; jamais moins que TLS 1.2.
     */
    private bool $tls13 = false;

    protected function scheme(): string
    {
        return $this->site['protocol'] === 'ftps_implicit' ? 'ftps' : 'ftp';
    }

    protected function protocolOptions(): array
    {
        $opts = [
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_NOCWD,
            CURLOPT_FTP_SKIP_PASV_IP => true, // ignore une adresse PASV vers une autre machine
        ];
        if ($this->site['protocol'] === 'ftp') {
            return $opts;
        }
        $verify = $this->site['verify_tls'] !== false;
        $opts += [
            // Commandes ET données chiffrées, sinon échec. Le curl 8.5 corrigé d'Ubuntu 24.04 rouvre alors une
            // connexion à chaque opération en FTPS explicite : plus lent, mais CURLUSESSL_TRY, qui l'éviterait,
            // pourrait envoyer le mot de passe en clair.
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSLVERSION => $this->tls13 ? CURL_SSLVERSION_TLSv1_3 : CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ];
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
            $opts[CURLOPT_SSL_OPTIONS] = constant('CURLSSLOPT_NATIVE_CA'); // magasin de certificats de Windows
        }
        return $opts;
    }

    protected function url(string $path, bool $dir = false): string
    {
        // « %2F » : chemin absolu, et non relatif au dossier de connexion.
        $enc = self::encodePath($path);
        return $this->homeUrl() . '%2F' . $enc . ($dir && $enc !== '' ? '/' : '');
    }

    protected function homeUrl(): string
    {
        return $this->scheme() . '://' . $this->hostPort() . '/';
    }

    public function connect(): array
    {
        // « * » : l'échec de la commande est ignoré (FEAT est facultatif).
        $hello = fn() => $this->request($this->homeUrl(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => ['*FEAT']]);
        try {
            $hello();
        } catch (DriverException $e) {
            // Le texte de l'erreur varie selon curl et OpenSSL : seul un second essai dit si le serveur exige TLS 1.3.
            if ($e->kind() !== DriverException::TLS || $this->tls13 || curl_errno($this->ch) !== 35) {
                throw $e;
            }
            $this->tls13 = true;
            try {
                $hello();
            } catch (DriverException $second) {
                $this->tls13 = false;
                throw $second->transient() ? $second : $e;
            }
        }
        $this->feat = [];
        foreach ($this->serverLines as $l) {
            if (preg_match('/^ ([A-Za-z0-9-]+)(?: (.*))?$/', $l, $m)) {
                $this->feat[strtoupper($m[1])] = $m[2] ?? '';
            }
        }
        return $this->session = ['home' => $this->entryPath(), 'features' => array_keys($this->feat)];
    }

    protected function request(string $url, array $opts = [], int $timeout = self::TIMEOUT): string
    {
        // Certains serveurs (IIS) n'acceptent les accents qu'après cette commande, à refaire à chaque
        // connexion : elle accompagne donc chaque opération qui en contient, et les listings.
        if (isset($this->feat['UTF8']) && (str_ends_with($url, '/') && !isset($opts[CURLOPT_NOBODY])
                || preg_match('/[\x80-\xFF]/', rawurldecode($url) . implode('', $opts[CURLOPT_QUOTE] ?? [])))) {
            $opts[CURLOPT_QUOTE] = array_merge(['*OPTS UTF8 ON'], $opts[CURLOPT_QUOTE] ?? []);
        }
        return parent::request($url, $opts, $timeout);
    }

    public function list(string $path): array
    {
        $path = PathGuard::remote($path);
        $this->session();
        if (isset($this->feat['MLSD']) || isset($this->feat['MLST'])) {
            return ListingParser::mlsd($this->request($this->url($path, true), [CURLOPT_CUSTOMREQUEST => 'MLSD']), $path);
        }
        return ListingParser::ls($this->request($this->url($path, true)), $path);
    }

    public function stat(string $path): ?array
    {
        $path = PathGuard::remote($path);
        $this->session();
        if ($path === '/' || !isset($this->feat['MLST'])) {
            $e = parent::stat($path);
            return $e === null || $e['is_dir'] ? $e : $this->precise($e);
        }
        try {
            $this->run(["MLST $path"]);
        } catch (DriverException $e) {
            if ($e->kind() === DriverException::NOT_FOUND) {
                return null;
            }
            throw $e;
        }
        foreach ($this->serverLines as $l) {
            // Ligne de faits : « type=file;size=3; /chemin », précédée d'une espace (ou de « 250- »).
            if (preg_match('/^(?: |250-)\s*([^ ]*=[^ ]*;) /', $l, $m)) {
                return ListingParser::mlst($m[1] . ' x', PathGuard::parent($path), PathGuard::base($path));
            }
        }
        return parent::stat($path);
    }

    /** LIST n'a qu'une date à la minute et parfois au fuseau du serveur : MDTM donne la date UTC exacte. */
    private function precise(array $e): array
    {
        if (isset($this->feat['MDTM'])) {
            try {
                $this->run(['MDTM ' . $e['path']]);
                foreach ($this->serverLines as $l) {
                    if (preg_match('/^213 (\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)/', $l, $m)) {
                        $e['mtime'] = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
                    }
                }
            } catch (DriverException $x) {
                if ($x->transient()) {
                    throw $x;
                }
            }
        }
        return $e;
    }

    protected function quote(string $op, string ...$p): array
    {
        return match ($op) {
            'mkdir' => ["MKD $p[0]"],
            'rmdir' => ["RMD $p[0]"],
            'delete' => ["DELE $p[0]"],
            'rename' => ["RNFR $p[0]", "RNTO $p[1]"],
        };
    }

    public function sha256(string $path): ?string
    {
        $path = PathGuard::remote($path);
        $this->session();
        if (stripos($this->feat['HASH'] ?? '', 'SHA-256') !== false) {
            $commands = ['OPTS HASH SHA-256', "HASH $path"];
        } elseif (isset($this->feat['XSHA256'])) {
            $commands = ["XSHA256 $path"];
        } else {
            return null;
        }
        try {
            $this->run($commands, self::HASH_TIMEOUT);
        } catch (DriverException $e) {
            if ($e->transient()) {
                throw $e;
            }
            return null; // annoncé mais refusé (taille maximale, droits…)
        }
        foreach (array_reverse($this->serverLines) as $l) {
            // L'empreinte précède toujours le nom du fichier dans la réponse.
            if (preg_match('/^2\d\d[ -].*?\b([0-9a-fA-F]{64})\b/', $l, $m)) {
                return strtolower($m[1]);
            }
        }
        return null;
    }
}
