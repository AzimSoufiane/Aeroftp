<?php
declare(strict_types=1);

namespace AeroFTP\Core;

/** Chiffrement authentifié (libsodium secretbox) des secrets des sites distants. */
final class Crypto
{
    private function __construct(private string $key)
    {
    }

    public static function fromKeyFile(string $path): self
    {
        if (!is_file($path)) {
            $dir = dirname($path);
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new \RuntimeException("Impossible de créer la clé de chiffrement : $path");
            }
            $old = umask(0077);
            file_put_contents($path, base64_encode(sodium_crypto_secretbox_keygen()), LOCK_EX);
            umask($old);
            @chmod($path, 0600);
        }
        $key = base64_decode(trim((string) file_get_contents($path)), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException("Clé de chiffrement invalide : $path");
        }
        return new self($key);
    }

    /** @return array{0:string,1:string} [chiffré, nonce] */
    public function encrypt(string $plain): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return [sodium_crypto_secretbox($plain, $nonce, $this->key), $nonce];
    }

    public function decrypt(string $cipher, string $nonce): string
    {
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);
        if ($plain === false) {
            throw new \RuntimeException('Secret illisible (clé de chiffrement changée ?)');
        }
        return $plain;
    }
}
