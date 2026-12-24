<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Récupère la clé d'hôte publique d'un serveur SSH (équivalent de `ssh-keyscan`) :
 * échange de versions, KEXINIT, puis première moitié de l'échange de clés, dont la réponse contient K_S.
 * Aucune authentification n'est tentée, aucun secret n'est envoyé. La clé sert à afficher l'empreinte à l'utilisateur
 * avant qu'il ne l'approuve ; la vérification à chaque connexion est faite par libcurl
 * (fichier known_hosts du site).
 */
final class SshKeyScanner
{
    private const KEX = ['curve25519-sha256', 'curve25519-sha256@libssh.org', 'ecdh-sha2-nistp256',
        'diffie-hellman-group14-sha256', 'diffie-hellman-group14-sha1'];
    private const HOSTKEY = [
        'ssh-ed25519', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521',
        'rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa',
    ];

    /** @var resource */
    private $sock;

    /** @var string[] types de clé demandés, par ordre de préférence */
    private array $hostKeys = self::HOSTKEY;

    /**
     * @param ?string $known clé déjà approuvée : son type est demandé en premier, un serveur pouvant en avoir plusieurs
     * @return array{key:string, fingerprint:string} key = « type base64 », comme dans known_hosts
     */
    public static function scan(string $host, int $port, int $timeout = 10, ?string $known = null): array
    {
        $s = new self();
        if ($known !== null) {
            $type = explode(' ', $known)[0];
            $first = $type === 'ssh-rsa' ? ['rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa'] : [$type];
            $s->hostKeys = array_values(array_unique(array_merge($first, self::HOSTKEY)));
        }
        return $s->run($host, $port, $timeout);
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
            @fwrite($sock, "SSH-2.0-AeroFTP_keyscan\r\n");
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
            $key = $this->readString($blob, $q) . ' ' . base64_encode($blob);
            return ['key' => $key, 'fingerprint' => self::fingerprintOf($key)];
        } finally {
            fclose($sock);
        }
    }

    /** Empreinte « SHA256:… » (format OpenSSH) d'une clé « type base64 ». */
    public static function fingerprintOf(string $key): string
    {
        [$type, $b64] = explode(' ', $key, 2) + [1 => ''];
        $blob = base64_decode($b64, true);
        if (!preg_match('/^[a-z0-9@.-]{1,64}$/', $type) || !$blob || !str_starts_with($blob, pack('N', strlen($type)) . $type)) {
            throw new InputException('Clé d\'hôte SSH invalide.');
        }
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
            implode(',', self::KEX), implode(',', $this->hostKeys),
            'aes128-ctr,aes256-ctr,aes128-gcm@openssh.com,chacha20-poly1305@openssh.com',
            'aes128-ctr,aes256-ctr,aes128-gcm@openssh.com,chacha20-poly1305@openssh.com',
            'hmac-sha2-256,hmac-sha2-512', 'hmac-sha2-256,hmac-sha2-512', 'none', 'none', '', '',
        ];
        return chr(20) . random_bytes(16) . implode('', array_map([$this, 'string'], $lists)) . "\0" . pack('N', 0);
    }

    /**
     * Clé publique éphémère. Le secret partagé n'est jamais calculé (la connexion s'arrête à la réponse) :
     * une valeur publique valide suffit. OpenSSL n'est donc pas nécessaire (sous Windows, openssl_pkey_new
     * exige un fichier openssl.cnf).
     */
    private function ephemeralKey(string $kex): string
    {
        return match (true) {
            str_starts_with($kex, 'curve25519') => sodium_crypto_box_publickey(sodium_crypto_box_keypair()),
            $kex === 'ecdh-sha2-nistp256' => (string) hex2bin('04' // point générateur de P-256
                . '6b17d1f2e12c4247f8bce6e563a440f277037d812deb33a0f4a13945d898c296'
                . '4fe342e2fe1a7f9b8ee7eb4a7c0f9e162bce33576b315ececbb6406837bf51f5'),
            default => "\x01" . random_bytes(254), // 1 < e < p - 1 (groupe 14, 2048 bits)
        };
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
        @fwrite($this->sock, pack('NC', strlen($payload) + $pad + 1, $pad) . $payload . random_bytes($pad));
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
