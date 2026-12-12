<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

/**
 * Diagramme UML : FTPSDriver — TLS + PASV (port 21) ou TLS implicite (port 990).
 * Gère aussi le FTP en clair (mode de compatibilité).
 */
final class FtpsDriver extends CurlDriver
{
    protected function scheme(): string
    {
        return $this->site['protocol'] === 'ftps_implicit' ? 'ftps' : 'ftp';
    }

    protected function protocolOptions(): array
    {
        $opts = [
            CURLOPT_FTP_USE_EPSV => true,
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD,
            CURLOPT_FTP_RESPONSE_TIMEOUT => $this->timeout,
        ];
        if ($this->site['protocol'] !== 'ftp') {
            $verify = (bool) $this->site['verify_tls'];
            $opts += [
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2, // TLS 1.2 minimum
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_FTP_SSL_CCC => CURLFTPSSL_CCC_NONE,
            ];
            if ($this->site['protocol'] === 'ftps') {
                $opts[CURLOPT_USE_SSL] = CURLUSESSL_ALL; // AUTH TLS + PROT P obligatoires
            }
        }
        return $opts;
    }

    protected function url(string $path, bool $dir = false): string
    {
        // « %2F » force un chemin absolu (sinon relatif au dossier de connexion).
        $enc = self::encodePath($path);
        return $this->scheme() . '://' . $this->hostPort() . '/%2F' . ($enc !== '' ? '/' . $enc : '') . ($dir ? '/' : '');
    }

    protected function homeUrl(): string
    {
        return $this->scheme() . '://' . $this->hostPort() . '/';
    }

    public function connect(): void
    {
        // FEAT : détection des extensions (UTF8, MLSD, REST, XSHA256, HASH…).
        $this->request($this->homeUrl(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => ['FEAT']]);
        $feats = [];
        foreach ($this->serverLines as $line) {
            if (preg_match('/^\s+([A-Z0-9]+)/', $line, $m)) {
                $feats[] = $m[1];
            }
        }
        $this->features = array_values(array_unique($feats));
        if (in_array('UTF8', $this->features, true)) {
            try {
                $this->runQuote(['OPTS UTF8 ON']);
            } catch (DriverException) {
                // facultatif
            }
        }
        $entry = curl_getinfo($this->ch, CURLINFO_FTP_ENTRY_PATH);
        $this->home = is_string($entry) && $entry !== '' ? '/' . trim($entry, '/') : '/';
        if ($this->home !== '/' && !str_starts_with((string) $entry, '/')) {
            $this->home = '/';
        }
    }

    public function list(string $path): array
    {
        if (in_array('MLSD', $this->features, true) || in_array('MLST', $this->features, true)) {
            $data = $this->request($this->url($path, true), [CURLOPT_CUSTOMREQUEST => 'MLSD']);
            return ListingParser::mlsd($data, $path);
        }
        return ListingParser::unix($this->request($this->url($path, true)), $path);
    }

    protected function quote(string $op, string ...$p): array
    {
        return match ($op) {
            'mkdir' => ["MKD {$p[0]}"],
            'rmdir' => ["RMD {$p[0]}"],
            'delete' => ["DELE {$p[0]}"],
            'rename' => ["RNFR {$p[0]}", "RNTO {$p[1]}"],
        };
    }

    public function rename(string $from, string $to): void
    {
        try {
            parent::rename($from, $to);
        } catch (DriverException $e) {
            // Certains serveurs refusent RNTO vers un fichier existant.
            if ($e->kind() !== DriverException::REMOTE || $this->stat($to) === null) {
                throw $e;
            }
            $this->delete($to);
            parent::rename($from, $to);
        }
    }

    public function sha256(string $path): ?string
    {
        $commands = null;
        if (in_array('XSHA256', $this->features, true)) {
            $commands = ["XSHA256 $path"];
        } elseif (in_array('HASH', $this->features, true)) {
            $commands = ['OPTS HASH SHA-256', "HASH $path"];
        }
        if ($commands === null) {
            return null;
        }
        try {
            $this->runQuote($commands);
        } catch (DriverException) {
            return null;
        }
        foreach (array_reverse($this->serverLines) as $line) {
            if (preg_match('/^2\d\d[ -].*\b([0-9a-fA-F]{64})\b/', $line, $m)) {
                return strtolower($m[1]);
            }
        }
        return null;
    }
}
