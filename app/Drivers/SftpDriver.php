<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

use AeroFTP\Core\App;

/**
 * Diagramme UML : SFTPDriver — canal SSHv2 (port 22).
 * La clé d'hôte approuvée est écrite dans un fichier known_hosts propre au site et
 * vérifiée par libcurl à chaque connexion : une clé inconnue ou différente est refusée.
 */
final class SftpDriver extends CurlDriver
{
    private ?string $knownHosts = null;

    protected function scheme(): string
    {
        return 'sftp';
    }

    public function connect(): void
    {
        if (empty($this->site['host_key'])) {
            throw new DriverException(
                'La clé d\'hôte SSH de ce site n\'a pas encore été approuvée.',
                DriverException::HOST_KEY
            );
        }
        parent::connect();
        $this->features = ['SFTP', 'REST'];
    }

    protected function homeUrl(): string
    {
        return 'sftp://' . $this->hostPort() . '/~/';
    }

    protected function protocolOptions(): array
    {
        return [
            CURLOPT_SSH_KNOWNHOSTS => $this->knownHostsFile(),
            CURLOPT_SSH_AUTH_TYPES => CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD,
        ];
    }

    private function knownHostsFile(): string
    {
        if ($this->knownHosts === null) {
            $dir = App::storageRoot() . '/known_hosts';
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $port = (int) \AeroFTP\Models\Site::port($this->site);
            $pattern = $port === 22 ? $this->site['host'] : "[{$this->site['host']}]:$port";
            $file = $dir . '/site-' . (int) $this->site['id'];
            $line = $pattern . ' ' . trim((string) $this->site['host_key']) . "\n";
            if (!is_file($file) || file_get_contents($file) !== $line) {
                file_put_contents($file, $line, LOCK_EX);
                @chmod($file, 0600);
            }
            $this->knownHosts = $file;
        }
        return $this->knownHosts;
    }

    /**
     * Plage « offset- » plutôt que CURLOPT_RESUME_FROM : avec le moteur libssh, libcurl 8.5
     * soustrait deux fois l'offset de la taille du fichier et refuse la reprise.
     */
    protected function resumeOption(int $offset): array
    {
        return $offset > 0 ? [CURLOPT_RANGE => $offset . '-'] : [];
    }

    protected function url(string $path, bool $dir = false): string
    {
        $enc = self::encodePath($path);
        return 'sftp://' . $this->hostPort() . '/' . $enc . ($dir && $enc !== '' ? '/' : '');
    }

    public function list(string $path): array
    {
        return ListingParser::unix($this->request($this->url($path, true)), $path);
    }

    protected function quote(string $op, string ...$p): array
    {
        $q = fn(string $s) => '"' . addcslashes($s, '"\\') . '"';
        return match ($op) {
            'mkdir' => ['mkdir ' . $q($p[0])],
            'rmdir' => ['rmdir ' . $q($p[0])],
            'delete' => ['rm ' . $q($p[0])],
            'rename' => ['rename ' . $q($p[0]) . ' ' . $q($p[1])],
        };
    }

    public function rename(string $from, string $to): void
    {
        try {
            parent::rename($from, $to);
        } catch (DriverException $e) {
            // SFTP v3 : rename échoue si la destination existe.
            if ($e->kind() === DriverException::AUTH || $this->stat($to) === null) {
                throw $e;
            }
            $this->delete($to);
            parent::rename($from, $to);
        }
    }
}
