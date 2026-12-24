<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * SFTP (SSH). La clé approuvée du serveur est écrite dans un fichier known_hosts propre au site,
 * vérifié par libcurl à chaque connexion avant l'envoi du mot de passe.
 */
final class SFTPDriver extends CurlDriver
{
    protected function scheme(): string
    {
        return 'sftp';
    }

    public function connect(): array
    {
        if (empty($this->site['host_key'])) {
            throw new DriverException('La clé de ce serveur SSH n\'a pas encore été approuvée.', DriverException::HOST_KEY_UNKNOWN);
        }
        $this->request($this->homeUrl(), [CURLOPT_NOBODY => true]);
        return $this->session = ['home' => $this->entryPath(), 'features' => []];
    }

    /**
     * Clé d'un autre type que celle approuvée : selon la bibliothèque SSH de curl, la négociation échoue sans
     * dire pourquoi. On relit donc la clé du serveur pour distinguer ce cas d'une simple coupure.
     */
    protected function translate(int $errno, string $error): DriverException
    {
        if ($errno === 2) {
            try {
                $now = SshKeyScanner::scan($this->site['host'], $this->site['port'], 10, $this->site['host_key'])['key'];
                $errno = $now === $this->site['host_key'] ? 2 : 60;
            } catch (DriverException) {
                // serveur injoignable : l'erreur d'origine reste la bonne
            }
        }
        return parent::translate($errno, $error);
    }

    protected function homeUrl(): string
    {
        return 'sftp://' . $this->hostPort() . '/~/';
    }

    protected function protocolOptions(): array
    {
        return [
            CURLOPT_SSH_KNOWNHOSTS => $this->knownHosts(),
            CURLOPT_SSH_AUTH_TYPES => CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD,
        ];
    }

    private function knownHosts(): string
    {
        $file = dossier_ftp('known_hosts') . '/' . $this->site['id'];
        $host = $this->site['port'] === 22 ? $this->site['host'] : "[{$this->site['host']}]:{$this->site['port']}";
        $line = "$host {$this->site['host_key']}\n";
        if (@file_get_contents($file) !== $line) {
            // Écriture atomique : d'autres workers lisent ce fichier.
            $tmp = $file . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $line) !== strlen($line) || !@rename($tmp, $file)) {
                @unlink($tmp);
                if (@file_get_contents($file) !== $line) {
                    throw new DriverException('Écriture impossible du fichier known_hosts.', DriverException::LOCAL);
                }
            }
        }
        return $file;
    }

    protected function url(string $path, bool $dir = false): string
    {
        $enc = self::encodePath($path);
        return 'sftp://' . $this->hostPort() . '/' . $enc . ($dir && $enc !== '' ? '/' : '');
    }

    public function list(string $path): array
    {
        $path = PathGuard::remote($path);
        $this->session();
        return ListingParser::ls($this->request($this->url($path, true)), $path);
    }

    public function stat(string $path): ?array
    {
        $e = parent::stat($path);
        if ($e !== null && !$e['is_dir'] && !$e['is_link']) {
            // Le listing n'a qu'une date à la minute, au fuseau du serveur : lecture de la date exacte.
            try {
                $this->request($this->url($e['path']), [CURLOPT_NOBODY => true, CURLOPT_FILETIME => true]);
                $t = curl_getinfo($this->ch, CURLINFO_FILETIME);
                $e['mtime'] = $t > 0 ? $t : $e['mtime'];
            } catch (DriverException $x) {
                if ($x->transient()) {
                    throw $x;
                } // fichier illisible pour ce compte : il existe quand même
            }
        }
        return $e;
    }

    protected function quote(string $op, string ...$p): array
    {
        $q = static fn(string $s) => '"' . addcslashes($s, '"\\') . '"';
        return match ($op) {
            'mkdir' => ['mkdir ' . $q($p[0])],
            'rmdir' => ['rmdir ' . $q($p[0])],
            'delete' => ['rm ' . $q($p[0])],
            'rename' => ['rename ' . $q($p[0]) . ' ' . $q($p[1])],
        };
    }
}
