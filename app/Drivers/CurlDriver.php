<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

use AeroFTP\Core\App;
use AeroFTP\Models\Site;

/**
 * Base commune FTP / FTPS / SFTP sur ext-curl (fourni avec PHP).
 * Un seul handle curl par pilote : libcurl réutilise la connexion entre les opérations.
 */
abstract class CurlDriver implements ProtocolDriver
{
    protected \CurlHandle $ch;
    protected array $features = [];
    protected array $serverLines = [];
    protected ?string $home = null;
    protected int $timeout;
    protected int $blockSize;

    public function __construct(protected array $site, protected ?string $password)
    {
        $this->timeout = (int) App::config('transfers.timeout', 30);
        $this->blockSize = max(65536, min(262144, (int) App::config('transfers.block_size', 131072)));
        $this->ch = curl_init();
    }

    abstract protected function scheme(): string;

    abstract protected function protocolOptions(): array;

    /** URL d'un chemin absolu ; $dir ajoute la barre finale (listing). */
    abstract protected function url(string $path, bool $dir = false): string;

    abstract protected function quote(string $op, string ...$paths): array;

    public function connect(): void
    {
        // Établit la session (authentification, TLS, clé d'hôte) et récupère le dossier personnel.
        $this->request($this->homeUrl(), [CURLOPT_NOBODY => true]);
        $entry = curl_getinfo($this->ch, CURLINFO_FTP_ENTRY_PATH);
        $this->home = is_string($entry) && $entry !== '' ? '/' . trim($entry, '/') : '/';
    }

    protected function homeUrl(): string
    {
        return $this->url('/', true);
    }

    public function close(): void
    {
        curl_close($this->ch);
        $this->ch = curl_init();
    }

    public function pwd(): string
    {
        if ($this->home === null) {
            $this->connect();
        }
        return $this->home;
    }

    public function features(): array
    {
        return $this->features;
    }

    public function stat(string $path): ?array
    {
        if ($path === '/' || $path === '') {
            return ['name' => '/', 'path' => '/', 'is_dir' => true, 'size' => 0, 'mtime' => null, 'perms' => null, 'is_link' => false];
        }
        $parent = dirname($path);
        $name = basename($path);
        try {
            foreach ($this->list($parent === '.' ? '/' : $parent) as $e) {
                if ($e['name'] === $name) {
                    return $e;
                }
            }
        } catch (DriverException $e) {
            if ($e->kind() !== DriverException::NOT_FOUND) {
                throw $e;
            }
        }
        return null;
    }

    public function mkdir(string $path): void
    {
        $this->runQuote($this->quote('mkdir', $path));
    }

    public function rmdir(string $path): void
    {
        $this->runQuote($this->quote('rmdir', $path));
    }

    public function delete(string $path): void
    {
        $this->runQuote($this->quote('delete', $path));
    }

    public function rename(string $from, string $to): void
    {
        $this->runQuote($this->quote('rename', $from, $to));
    }

    public function get(string $path, $out, int $offset = 0, ?callable $progress = null): int
    {
        $written = 0;
        $this->request($this->url($path), $this->abortable() + $this->resumeOption($offset) + [
            CURLOPT_BUFFERSIZE => $this->blockSize,
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use ($out, &$written, $progress): int {
                $n = fwrite($out, $data);
                if ($n !== strlen($data)) {
                    return 0; // erreur disque : interrompt le transfert
                }
                $written += $n;
                if ($progress !== null && $progress($n) === false) {
                    $this->cancelled = true;
                }
                return $n;
            },
        ]);
        return $written;
    }

    public function put($in, string $path, int $offset = 0, ?callable $progress = null): int
    {
        $sent = 0;
        $this->request($this->url($path), $this->abortable() + [
            CURLOPT_UPLOAD => true,
            CURLOPT_APPEND => $offset > 0, // APPE (FTP) / O_APPEND (SFTP) sur le fichier partiel
            CURLOPT_UPLOAD_BUFFERSIZE => $this->blockSize,
            CURLOPT_READFUNCTION => function ($ch, $fh, int $len) use ($in, &$sent, $progress): string {
                if ($this->cancelled) {
                    return '';
                }
                $data = fread($in, min($len, $this->blockSize));
                if ($data === false || $data === '') {
                    return '';
                }
                $sent += strlen($data);
                if ($progress !== null && $progress(strlen($data)) === false) {
                    $this->cancelled = true;
                }
                return $data;
            },
        ]);
        if ($this->cancelled) {
            throw new DriverException('Transfert annulé.', DriverException::CANCELLED);
        }
        return $sent;
    }

    /** Reprise à l'octet $offset : REST pour FTP. */
    protected function resumeOption(int $offset): array
    {
        return $offset > 0 ? [CURLOPT_RESUME_FROM => $offset] : [];
    }

    /** Options permettant d'interrompre un transfert depuis un rappel de progression. */
    private function abortable(): array
    {
        return [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn() => $this->cancelled ? 1 : 0,
        ];
    }

    public function sha256(string $path): ?string
    {
        return null;
    }

    /** Exécute des commandes protocolaires (MKD, RNFR/RNTO, rm…) sans transfert de données. */
    protected function runQuote(array $commands): void
    {
        $this->request($this->homeUrl(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => $commands]);
    }

    /** @return string corps de la réponse (si non diffusé via WRITEFUNCTION) */
    protected function request(string $url, array $opts = []): string
    {
        curl_reset($this->ch); // conserve le cache de connexions
        $this->serverLines = [];
        $this->cancelled = false;
        $base = [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS_STR => $this->scheme(),
            CURLOPT_USERNAME => $this->site['username'],
            CURLOPT_PASSWORD => (string) $this->password,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $this->timeout,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line): int {
                if (count($this->serverLines) < 200) {
                    $this->serverLines[] = rtrim($line);
                }
                return strlen($line);
            },
        ];
        if (isset($opts[CURLOPT_WRITEFUNCTION])) {
            unset($base[CURLOPT_RETURNTRANSFER]); // sinon le rappel d'écriture serait ignoré
        }
        $all = $opts + $this->protocolOptions() + $base;
        if (!curl_setopt_array($this->ch, $all)) {
            throw new DriverException('Option curl non supportée par cette installation.');
        }
        $body = curl_exec($this->ch);
        $errno = curl_errno($this->ch);
        if ($errno !== 0) {
            throw $this->translate($errno, curl_error($this->ch));
        }
        return is_string($body) ? $body : '';
    }

    protected function lastServerMessage(): string
    {
        for ($i = count($this->serverLines) - 1; $i >= 0; $i--) {
            if (preg_match('/^[45]\d\d[ -]/', $this->serverLines[$i])) {
                return $this->serverLines[$i];
            }
        }
        return '';
    }

    // Codes d'erreur libcurl (tous ne sont pas exposés en constantes par PHP).
    private const E_COULDNT_RESOLVE = 6, E_COULDNT_CONNECT = 7, E_ACCEPT_FAILED = 10, E_ACCEPT_TIMEOUT = 12,
        E_WEIRD_PASV = 13, E_CANT_GET_HOST = 15, E_PARTIAL_FILE = 18, E_QUOTE = 21, E_WRITE = 23,
        E_TIMEOUT = 28, E_SSL_CONNECT = 35, E_ABORTED = 42, E_GOT_NOTHING = 52, E_SEND = 55, E_RECV = 56,
        E_SSL_CERTPROBLEM = 58, E_PEER_VERIFY = 60, E_SSL_CACERT = 77, E_LOGIN_DENIED = 67,
        E_NOT_FOUND = 78, E_SSH = 79, E_REMOTE_ACCESS_DENIED = 9;

    protected function translate(int $errno, string $error): DriverException
    {
        $detail = trim($error . ' ' . $this->lastServerMessage());
        if ($this->cancelled && in_array($errno, [self::E_ABORTED, self::E_WRITE], true)) {
            return new DriverException('Transfert annulé.', DriverException::CANCELLED);
        }
        return match (true) {
            $errno === self::E_LOGIN_DENIED
                => new DriverException('Authentification refusée.', DriverException::AUTH),
            $errno === self::E_PEER_VERIFY && $this->scheme() === 'sftp'
                => new DriverException('La clé d\'hôte SSH ne correspond pas à la clé approuvée.', DriverException::HOST_KEY),
            in_array($errno, [self::E_PEER_VERIFY, self::E_SSL_CERTPROBLEM, self::E_SSL_CACERT, self::E_SSL_CONNECT], true)
                => new DriverException("Échec TLS / certificat : $detail", DriverException::TLS),
            $errno === self::E_NOT_FOUND,
            // FTP : CWD refusé avec 550 → le dossier n'existe pas.
            $errno === self::E_REMOTE_ACCESS_DENIED && preg_match('/\b550\b|no such/i', $detail) === 1
                => new DriverException("Introuvable sur le serveur. $detail", DriverException::NOT_FOUND),
            in_array($errno, [
                self::E_COULDNT_RESOLVE, self::E_COULDNT_CONNECT, self::E_ACCEPT_FAILED, self::E_ACCEPT_TIMEOUT,
                self::E_WEIRD_PASV, self::E_CANT_GET_HOST, self::E_PARTIAL_FILE, self::E_TIMEOUT,
                self::E_GOT_NOTHING, self::E_SEND, self::E_RECV,
            ], true) => new DriverException("Connexion perdue : $detail", DriverException::NETWORK),
            // Erreur de la couche SSH (session coupée, canal fermé) : transitoire.
            $errno === self::E_SSH => new DriverException("Erreur SSH : $detail", DriverException::NETWORK),
            default => new DriverException("Le serveur a refusé l'opération : $detail", DriverException::REMOTE),
        };
    }

    protected bool $cancelled = false;

    /** Encode un chemin absolu segment par segment. */
    protected static function encodePath(string $path): string
    {
        $segments = array_filter(explode('/', $path), fn($s) => $s !== '');
        return implode('/', array_map('rawurlencode', $segments));
    }

    protected function hostPort(): string
    {
        $host = $this->site['host'];
        if (str_contains($host, ':')) {
            $host = "[$host]";
        }
        return $host . ':' . Site::port($this->site);
    }
}
