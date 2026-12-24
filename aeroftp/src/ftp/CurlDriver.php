<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Base commune FTP / FTPS / SFTP sur ext-curl.
 * Un seul handle par pilote : libcurl garde la connexion ouverte entre les opérations.
 */
abstract class CurlDriver implements ProtocolDriver
{
    protected const TIMEOUT = 30;          // secondes sans aucun octet : connexion perdue
    protected const HASH_TIMEOUT = 900;    // un gros fichier peut être long à hacher côté serveur
    protected const BLOCK = 256 * 1024;    // blocs de 256 Kio

    protected ?\CurlHandle $ch = null;
    /** @var string[] réponses du serveur à la dernière requête */
    protected array $serverLines = [];
    /** @var array{home:string, features:string[]}|null */
    protected ?array $session = null;
    private bool $cancelled = false;
    private ?string $localError = null;

    /** @param ?\Closure $keepGoing consulté chaque seconde pendant toute opération ; false l'interrompt */
    public function __construct(protected array $site, #[\SensitiveParameter] protected string $password, private ?\Closure $keepGoing = null)
    {
    }

    /** Schémas d'URL et options propres au protocole. */
    abstract protected function scheme(): string;

    abstract protected function protocolOptions(): array;

    /** URL d'un chemin absolu ; $dir ajoute la barre finale (listing). */
    abstract protected function url(string $path, bool $dir = false): string;

    abstract protected function homeUrl(): string;

    /** Commandes protocolaires d'une opération : mkdir, rmdir, delete, rename. */
    abstract protected function quote(string $op, string ...$paths): array;

    /** Ouvre la session si ce n'est pas déjà fait. */
    protected function session(): array
    {
        return $this->session ?? $this->connect();
    }

    protected function entryPath(): string
    {
        $p = curl_getinfo($this->ch, CURLINFO_FTP_ENTRY_PATH);
        return is_string($p) && str_starts_with($p, '/') ? '/' . trim($p, '/') : '/';
    }

    protected static function root(): array
    {
        return ['name' => '/', 'path' => '/', 'is_dir' => true, 'is_link' => false, 'size' => 0, 'mtime' => null, 'perms' => null, 'valid' => true];
    }

    /** Par défaut : recherche dans le listing du dossier parent. */
    public function stat(string $path): ?array
    {
        $path = PathGuard::remote($path);
        if ($path === '/') {
            return self::root();
        }
        try {
            foreach ($this->list(PathGuard::parent($path)) as $e) {
                if ($e['valid'] && $e['name'] === PathGuard::base($path)) {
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
        $this->run($this->quote('mkdir', PathGuard::remote($path)));
    }

    public function delete(string $path, bool $isDir = false): void
    {
        $path = PathGuard::remote($path);
        if ($path === '/') {
            throw new DriverException('La racine du serveur ne peut pas être supprimée.');
        }
        $this->run($this->quote($isDir ? 'rmdir' : 'delete', $path));
    }

    public function rename(string $from, string $to, bool $overwrite = false): void
    {
        [$from, $to] = [PathGuard::remote($from), PathGuard::remote($to)];
        if (!$overwrite) {
            // Beaucoup de serveurs écrasent sans prévenir. (Changer seulement la casse reste permis.)
            if (strcasecmp($from, $to) !== 0 && $this->stat($to) !== null) {
                throw new DriverException('Un élément porte déjà ce nom : ' . PathGuard::base($to), DriverException::EXISTS);
            }
            $this->run($this->quote('rename', $from, $to));
            return;
        }
        try {
            $this->run($this->quote('rename', $from, $to));
            return;
        } catch (DriverException $e) {
            if ($e->kind() !== DriverException::REMOTE && $e->kind() !== DriverException::NOT_FOUND) {
                throw $e;
            }
            $old = $this->stat($to);
            if ($old === null || $old['is_dir']) {
                throw $e;
            }
        }
        // Le serveur refuse de renommer sur un fichier existant : l'ancien est mis de côté, pas supprimé
        // d'abord, pour pouvoir le remettre si l'échange échoue.
        $backup = $to . '.aeroftp-' . bin2hex(random_bytes(3));
        $this->run($this->quote('rename', $to, $backup));
        try {
            $this->run($this->quote('rename', $from, $to));
        } catch (DriverException $e) {
            $this->run($this->quote('rename', $backup, $to));
            throw $e;
        }
        $this->run($this->quote('delete', $backup));
    }

    public function get(string $path, $out, int $offset = 0, ?callable $progress = null): int
    {
        $this->session();
        $received = 0;
        $opts = [
            CURLOPT_BUFFERSIZE => self::BLOCK,
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use ($out, &$received, $progress): int {
                $n = @fwrite($out, $data);
                if ($n !== strlen($data)) {
                    $this->localError = 'Écriture impossible sur ce PC (disque plein ?).';
                    return 0;
                }
                $received += $n;
                if ($progress !== null && $progress($n) === false) {
                    $this->cancelled = true;
                    return 0;
                }
                return $n;
            },
        ] + $this->ticks($progress);
        if ($offset > 0) {
            // Plage « N- » et non CURLOPT_RESUME_FROM : cette option est un « long » C, limité à 2 Go sous Windows.
            $opts[CURLOPT_RANGE] = $offset . '-';
        }
        $this->request($this->url(PathGuard::remote($path)), $opts);
        return $received;
    }

    public function put($in, string $path, int $offset = 0, ?callable $progress = null): int
    {
        $this->session();
        $sent = 0;
        $opts = [
            CURLOPT_UPLOAD => true,
            CURLOPT_APPEND => $offset > 0, // APPE (FTP) ou ajout en fin de fichier (SFTP)
            CURLOPT_READFUNCTION => function ($ch, $fh, int $len) use ($in, &$sent, $progress): string {
                if ($this->cancelled || $this->localError !== null) {
                    return '';
                }
                $data = @fread($in, min($len, self::BLOCK));
                if ($data === false) {
                    $this->localError = 'Lecture impossible du fichier sur ce PC.';
                    return '';
                }
                $sent += strlen($data);
                if ($data !== '' && $progress !== null && $progress(strlen($data)) === false) {
                    $this->cancelled = true;
                }
                return $data;
            },
        ] + $this->ticks($progress);
        if (defined('CURLOPT_UPLOAD_BUFFERSIZE')) {
            $opts[constant('CURLOPT_UPLOAD_BUFFERSIZE')] = self::BLOCK;
        }
        $this->request($this->url(PathGuard::remote($path)), $opts);
        return $sent;
    }

    /** Appelle $progress(0) environ chaque seconde même si rien n'arrive : une opération bloquée reste annulable. */
    private function ticks(?callable $progress): array
    {
        return [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function () use ($progress): int {
                if (!$this->cancelled && $progress !== null && $progress(0) === false) {
                    $this->cancelled = true;
                }
                return $this->cancelled || $this->localError !== null ? 1 : 0;
            },
        ];
    }

    public function sha256(string $path): ?string
    {
        PathGuard::remote($path);
        return null;
    }

    /** Exécute des commandes protocolaires sans transfert de données. */
    protected function run(array $commands, int $timeout = self::TIMEOUT): void
    {
        $this->session();
        $this->request($this->homeUrl(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => $commands], $timeout);
    }

    /** @return string corps de la réponse (vide si diffusé par WRITEFUNCTION) */
    protected function request(string $url, array $opts = [], int $timeout = self::TIMEOUT): string
    {
        $this->ch ??= curl_init();
        curl_reset($this->ch); // conserve les connexions ouvertes
        $this->serverLines = [];
        $this->cancelled = false;
        $this->localError = null;
        $all = $opts + $this->protocolOptions() + $this->ticks($this->keepGoing) + [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS => match ($this->scheme()) {
                'sftp' => CURLPROTO_SFTP, 'ftps' => CURLPROTO_FTPS, default => CURLPROTO_FTP,
            },
            CURLOPT_IPRESOLVE => self::ipv6() ? CURL_IPRESOLVE_WHATEVER : CURL_IPRESOLVE_V4,
            CURLOPT_PROXY => '', // jamais de proxy hérité de l'environnement
            CURLOPT_USERNAME => $this->site['username'],
            CURLOPT_PASSWORD => $this->password,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $timeout,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line): int {
                if (count($this->serverLines) < 500) {
                    $this->serverLines[] = rtrim($line, "\r\n");
                }
                return strlen($line);
            },
        ];
        if (!isset($opts[CURLOPT_WRITEFUNCTION])) {
            $all[CURLOPT_RETURNTRANSFER] = true;
        }
        if (!curl_setopt_array($this->ch, $all)) {
            throw new DriverException('Option refusée par la version de curl installée.');
        }
        $body = curl_exec($this->ch);
        if ($this->localError !== null) {
            throw $this->drop(new DriverException($this->localError, DriverException::LOCAL));
        }
        if ($this->cancelled) {
            throw $this->drop(new DriverException('Opération interrompue.', DriverException::CANCELLED));
        }
        $errno = curl_errno($this->ch);
        if ($errno !== 0) {
            $e = $this->translate($errno, curl_error($this->ch));
            throw $e->transient() || $errno === 13 ? $this->drop($e) : $e; // 13 : dialogue peut-être décalé
        }
        return is_string($body) ? $body : '';
    }

    /** Ce PC a-t-il IPv6 ? Sinon, curl garde « IPv6 non pris en charge » pour toute erreur et masque la vraie. */
    private static function ipv6(): bool
    {
        static $ok = null;
        return $ok ??= @stream_socket_client('udp://[::1]:9', $no, $err, 1) !== false; // n'envoie rien
    }

    /** Abandonne la connexion : la prochaine opération en ouvrira une neuve. */
    private function drop(DriverException $e): DriverException
    {
        $this->ch = null;
        return $e;
    }

    private function serverMessage(): string
    {
        foreach (array_reverse($this->serverLines) as $l) {
            if (preg_match('/^[45]\d\d[ -]/', $l)) {
                return preg_match('//u', $l) === 1 ? $l : (string) preg_replace('/[\x80-\xFF]/', '?', $l);
            }
        }
        return '';
    }

    /** Traduit un code d'erreur libcurl (tous ne sont pas exposés en constantes par PHP). */
    protected function translate(int $errno, string $error): DriverException
    {
        $reply = $this->serverMessage();
        $detail = trim($error . ($reply !== '' && !str_contains($error, $reply) ? " ($reply)" : ''));
        $sftp = $this->scheme() === 'sftp';
        $new = static fn(string $m, string $k) => new DriverException($m, $k);
        switch (true) {
            // 421 : le serveur ferme la connexion ; 425/426 : canal de données coupé.
            case preg_match('/^42[156]/', $reply) === 1:
                return $new("Connexion interrompue par le serveur : $detail", DriverException::NETWORK);
            // Refus de connexion dû au nombre de clients, pas au mot de passe.
            case $errno === 67 && preg_match('/too many|maximum|limit|already (connected|logged)/i', $reply) === 1:
                return $new("Trop de connexions simultanées pour ce serveur : $detail", DriverException::NETWORK);
            case $errno === 67: // LOGIN_DENIED
                return $new('Identifiant ou mot de passe refusé par le serveur.', DriverException::AUTH);
            case $sftp && $errno === 60: // PEER_FAILED_VERIFICATION
                return $new('La clé du serveur SSH a changé : connexion bloquée. Ce peut être une réinstallation du serveur, '
                    . 'ou une attaque. Vérifiez la nouvelle empreinte auprès de son administrateur.', DriverException::HOST_KEY);
            // SSL_CONNECT couvre aussi une simple coupure pendant la négociation.
            case $errno === 35 && preg_match('/reset|SYSCALL|unexpected eof|timed out/i', $error) === 1:
                return $new("Connexion perdue : $detail", DriverException::NETWORK);
            case in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true):
                return $new($errno === 64
                    ? 'Le serveur ne propose pas TLS sur ce port : connexion chiffrée impossible.'
                    : ($errno === 60 ? "Certificat du serveur refusé : $detail" : "Échec de la connexion TLS : $detail"), DriverException::TLS);
            case in_array($errno, [31, 33, 36], true): // REST ou plage refusés
                return $new("Le serveur ne sait pas reprendre à cet endroit. $detail", DriverException::NO_RESUME);
            // Droits insuffisants : inutile de réessayer. En FTPS, curl l'annonce comme une réponse PASV invalide (13).
            case in_array($errno, [9, 13, 18, 19, 21, 25, 78], true) && preg_match('/^55[03].*(permission|denied|not permitted|refus)/i', $reply) === 1:
                return $new("Accès refusé par le serveur : $reply", DriverException::REMOTE);
            // Refusé avec 550 : absent, sauf mention explicite des droits.
            case $errno === 78 || (in_array($errno, [9, 19, 21], true) && str_starts_with($reply, '550')
                    && preg_match('/permission|denied|not empty|exist(s|ing)\b|refus/i', $reply) !== 1):
            case $sftp && in_array($errno, [21, 9], true) && preg_match('/no such/i', $error) === 1:
                return $new("Introuvable sur le serveur. $detail", DriverException::NOT_FOUND);
            // Négociation SSH interrompue : coupure, sauf si aucun algorithme commun n'existe.
            case $sftp && $errno === 2 && preg_match('/kex|algorithm|method|match|: -(5|8|33),/i', $error) !== 1:
                return $new("Connexion perdue pendant la négociation SSH : $detail", DriverException::NETWORK);
            // Réseau : résolution, connexion, canal de données, coupure, délai.
            case in_array($errno, [5, 6, 7, 10, 12, 13, 14, 15, 18, 28, 30, 52, 55, 56, 79, 81], true):
                return $new(($errno === 6 ? 'Serveur introuvable' : ($errno === 7 ? 'Connexion impossible' : 'Connexion perdue'))
                    . " : $detail", DriverException::NETWORK);
            default:
                return $new("Le serveur a refusé l'opération : $detail", DriverException::REMOTE);
        }
    }

    /** Encode un chemin absolu segment par segment. */
    protected static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', array_filter(explode('/', $path), static fn($s) => $s !== '')));
    }

    protected function hostPort(): string
    {
        $h = $this->site['host'];
        return (str_contains($h, ':') ? "[$h]" : $h) . ':' . $this->site['port'];
    }
}
