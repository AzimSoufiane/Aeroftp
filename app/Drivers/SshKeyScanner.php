<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

/**
 * Récupère la clé d'hôte publique d'un serveur SSH (équivalent de `ssh-keyscan`) :
 * échange de versions, KEXINIT, puis KEX_ECDH_INIT pour obtenir K_S dans KEX_ECDH_REPLY.
 * Aucune authentification n'est tentée. La clé sert à afficher l'empreinte à l'utilisateur
 * avant qu'il ne l'approuve ; la vérification à chaque connexion est faite par libcurl
 * (fichier known_hosts du site).
 */
final class SshKeyScanner
{
    private const KEX = ['curve25519-sha256', 'curve25519-sha256@libssh.org', 'ecdh-sha2-nistp256'];
    private const HOSTKEY = [
        'ssh-ed25519', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521',
        'rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa',
    ];

    /** @var resource */
    private $sock;

    /** @return array{type:string, key:string, fingerprint:string} key = base64 du blob */
    public static function scan(string $host, int $port, int $timeout = 10): array
    {
        return (new self())->run($host, $port, $timeout);
    }

    private function run(string $host, int $port, int $timeout): array
    {
        $target = (str_contains($host, ':') ? "[$host]" : $host) . ":$port";
        $sock = @stream_socket_client("tcp://$target", $errno, $errstr, $timeout);
        if ($sock === false) {
            throw new DriverException("Connexion impossible à $target : $errstr", DriverException::NETWORK);
        }
        $this->sock = $sock;
        stream_set_timeout($sock, $timeout);
        try {
            fwrite($sock, "SSH-2.0-AeroFTP_keyscan\r\n");
            $this->readVersion();
            $this->sendPacket($this->kexInit());
            $serverKex = $this->readPacket();
            if (ord($serverKex[0]) !== 20) {
                throw new DriverException('Réponse SSH inattendue (KEXINIT).', DriverException::NETWORK);
            }
            $p = 17;
            $kexList = explode(',', $this->readString($serverKex, $p));
            $kex = null;
            foreach (self::KEX as $alg) {
                if (in_array($alg, $kexList, true)) {
                    $kex = $alg;
                    break;
                }
            }
            if ($kex === null) {
                throw new DriverException('Aucun algorithme d\'échange de clés commun avec le serveur SSH.');
            }
            $this->sendPacket(chr(30) . $this->string($this->ephemeralKey($kex)));
            $reply = $this->readPacket();
            if (ord($reply[0]) !== 31) {
                throw new DriverException('Réponse SSH inattendue (KEX_ECDH_REPLY).', DriverException::NETWORK);
            }
            $p = 1;
            $blob = $this->readString($reply, $p);
            $q = 0;
            $type = $this->readString($blob, $q);
            return [
                'type' => $type,
                'key' => base64_encode($blob),
                'fingerprint' => self::fingerprint($blob),
            ];
        } finally {
            fclose($sock);
        }
    }

    public static function fingerprint(string $blob): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    private function readVersion(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $line = fgets($this->sock, 512);
            if ($line === false) {
                throw new DriverException('Le serveur n\'a pas répondu en SSH.', DriverException::NETWORK);
            }
            if (str_starts_with($line, 'SSH-')) {
                if (!str_starts_with($line, 'SSH-2.0-') && !str_starts_with($line, 'SSH-1.99-')) {
                    throw new DriverException('Version SSH non supportée.');
                }
                return;
            }
        }
        throw new DriverException('Bannière SSH introuvable.', DriverException::NETWORK);
    }

    private function kexInit(): string
    {
        $lists = [
            implode(',', self::KEX), implode(',', self::HOSTKEY),
            'aes128-ctr,aes256-ctr,aes128-gcm@openssh.com,chacha20-poly1305@openssh.com',
            'aes128-ctr,aes256-ctr,aes128-gcm@openssh.com,chacha20-poly1305@openssh.com',
            'hmac-sha2-256,hmac-sha2-512', 'hmac-sha2-256,hmac-sha2-512', 'none', 'none', '', '',
        ];
        return chr(20) . random_bytes(16) . implode('', array_map([$this, 'string'], $lists)) . "\0" . pack('N', 0);
    }

    private function ephemeralKey(string $kex): string
    {
        if (str_starts_with($kex, 'curve25519')) {
            return sodium_crypto_box_publickey(sodium_crypto_box_keypair());
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $d = openssl_pkey_get_details($key)['ec'];
        return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    }

    private function string(string $s): string
    {
        return pack('N', strlen($s)) . $s;
    }

    private function readString(string $buf, int &$pos): string
    {
        if ($pos + 4 > strlen($buf)) {
            throw new DriverException('Paquet SSH tronqué.', DriverException::NETWORK);
        }
        $len = unpack('N', substr($buf, $pos, 4))[1];
        $s = substr($buf, $pos + 4, $len);
        $pos += 4 + $len;
        return $s;
    }

    private function sendPacket(string $payload): void
    {
        $pad = 8 - ((strlen($payload) + 5) % 8);
        if ($pad < 4) {
            $pad += 8;
        }
        fwrite($this->sock, pack('NC', strlen($payload) + $pad + 1, $pad) . $payload . random_bytes($pad));
    }

    private function readPacket(): string
    {
        $head = $this->readExact(5);
        ['len' => $len, 'pad' => $pad] = unpack('Nlen/Cpad', $head);
        if ($len < 5 || $len > 256 * 1024) {
            throw new DriverException('Paquet SSH invalide.', DriverException::NETWORK);
        }
        $body = $this->readExact($len - 1);
        return substr($body, 0, $len - 1 - $pad);
    }

    private function readExact(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new DriverException('Connexion SSH interrompue.', DriverException::NETWORK);
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
