<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Chiffrement authentifié (sodium secretbox) des mots de passe des sites.
 * La clé est dans data/ftp/secret.key : elle protège une copie de sites.json, pas une copie
 * de tout le dossier data/.
 */
final class Crypto
{
    private static function key(): string
    {
        $file = dossier_ftp() . '/secret.key';
        $lock = fopen($file . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            if (!is_file($file)) {
                $old = umask(0077);
                $n = file_put_contents($file, base64_encode(sodium_crypto_secretbox_keygen()));
                umask($old);
                if ($n !== 44) {
                    @unlink($file);
                    throw new \RuntimeException('Création de la clé de chiffrement impossible.');
                }
            }
            $key = base64_decode(trim((string) file_get_contents($file)), true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('Clé de chiffrement illisible (data/ftp/secret.key).');
        }
        return $key;
    }

    public static function encrypt(#[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $box): string
    {
        $raw = base64_decode($box, true);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = $raw !== false && strlen($raw) >= $n + SODIUM_CRYPTO_SECRETBOX_MACBYTES
            ? sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), self::key())
            : false;
        if ($plain === false) {
            throw new InputException('Mot de passe enregistré illisible : saisissez-le de nouveau dans le site.', 409);
        }
        return $plain;
    }
}
