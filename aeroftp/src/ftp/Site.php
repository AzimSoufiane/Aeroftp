<?php
declare(strict_types=1);

namespace AeroFTP;

/** Sites enregistrés (data/ftp/sites.json). Le mot de passe y est toujours chiffré. */
final class Site
{
    public const PROTOCOLS = ['ftp' => 21, 'ftps' => 21, 'ftps_implicit' => 990, 'sftp' => 22];

    private static function file(): string
    {
        return dossier_ftp() . '/sites.json';
    }

    public static function all(): array
    {
        $sites = array_values(JsonStore::read(self::file()));
        usort($sites, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $sites;
    }

    public static function find(string $id): ?array
    {
        return JsonStore::read(self::file())[$id] ?? null;
    }

    /** Valide la saisie de l'interface et prépare un site (non enregistré), à partir de $old en modification. */
    public static function build(array $in, ?array $old = null): array
    {
        $get = static fn(string $k, string $def = ''): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : (string) ($old[$k] ?? $def);
        $protocol = $get('protocol', 'sftp');
        if (!isset(self::PROTOCOLS[$protocol])) {
            throw new InputException('Protocole inconnu.');
        }
        $host = trim($get('host'), '[]');
        if (!filter_var($host, FILTER_VALIDATE_IP) && !preg_match('/^(?=.{1,253}$)[A-Za-z0-9_]([A-Za-z0-9_-]{0,62})(\.[A-Za-z0-9_-]{1,63})*\.?$/', $host)) {
            throw new InputException('Adresse du serveur invalide (ex. ftp.exemple.com).');
        }
        $port = $get('port');
        $port = $port === '' || $port === '0' ? self::PROTOCOLS[$protocol] : (int) $port;
        if ($port < 1 || $port > 65535) {
            throw new InputException('Port invalide (1 à 65535).');
        }
        $user = is_string($in['username'] ?? null) ? $in['username'] : (string) ($old['username'] ?? '');
        if ($user === '' && $protocol !== 'sftp') {
            $user = 'anonymous';
        }
        self::plain($user, 'Identifiant');
        if ($user === '') {
            throw new InputException('Identifiant obligatoire en SFTP.');
        }
        $secret = $old['secret'] ?? null;
        if (is_string($in['password'] ?? null) && $in['password'] !== '') { // vide = inchangé
            self::plain($in['password'], 'Mot de passe');
            $secret = Crypto::encrypt($in['password']);
        }
        $name = clean_label($get('name') !== '' ? $get('name') : $host);
        $site = [
            'id' => $old['id'] ?? bin2hex(random_bytes(8)), 'name' => $name, 'protocol' => $protocol, 'host' => $host,
            'port' => $port, 'username' => $user, 'secret' => $secret,
            'remote_dir' => $get('remote_dir') === '' ? '' : PathGuard::remote($get('remote_dir')),
            'verify_tls' => array_key_exists('verify_tls', $in) ? $in['verify_tls'] !== false : ($old['verify_tls'] ?? true),
            'host_key' => null,
        ];
        // La clé approuvée ne vaut que pour ce serveur précis.
        if ($old !== null && $protocol === 'sftp' && [$old['host'], $old['port'], $old['protocol']] === [$host, $port, $protocol]) {
            $site['host_key'] = $old['host_key'] ?? null;
        }
        return $site;
    }

    private static function plain(#[\SensitiveParameter] string $v, string $label): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $v) || strlen($v) > 1000) {
            throw new InputException("$label invalide (caractères interdits ou trop long).");
        }
    }

    public static function save(array $in, ?string $id = null): array
    {
        return JsonStore::update(self::file(), static function (array &$sites) use ($in, $id) {
            if ($id !== null && !isset($sites[$id])) {
                throw new InputException('Site introuvable.', 404);
            }
            $site = self::build($in, $id !== null ? $sites[$id] : null);
            return $sites[$site['id']] = $site;
        });
    }

    public static function delete(string $id): void
    {
        JsonStore::update(self::file(), static function (array &$sites) use ($id) {
            unset($sites[$id]);
        });
        if (valid_id($id)) {
            @unlink(dossier_ftp('known_hosts') . "/$id");
        }
    }

    /** Enregistre la clé d'hôte SSH approuvée : « type base64 ». */
    public static function approveHostKey(string $id, string $key): void
    {
        SshKeyScanner::fingerprintOf($key); // valide le format
        JsonStore::update(self::file(), static function (array &$sites) use ($id, $key) {
            if (!isset($sites[$id])) {
                throw new InputException('Site introuvable.', 404);
            }
            $sites[$id]['host_key'] = $key;
        });
    }

    public static function password(array $site): string
    {
        return empty($site['secret']) ? '' : Crypto::decrypt($site['secret']);
    }

    /** Version envoyée au navigateur : jamais le mot de passe, même chiffré. */
    public static function view(array $site): array
    {
        $key = $site['host_key'] ?? null;
        $hasPassword = !empty($site['secret']);
        unset($site['secret'], $site['host_key']);
        return $site + ['has_password' => $hasPassword, 'encrypted' => $site['protocol'] !== 'ftp',
            'fingerprint' => $key ? SshKeyScanner::fingerprintOf($key) : null];
    }
}
