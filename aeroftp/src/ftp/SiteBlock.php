<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Site mis à l'arrêt après une erreur définitive (mot de passe, certificat, clé d'hôte). Sans cela, mille
 * fichiers en file feraient mille connexions refusées, et le serveur finirait par bannir ce PC.
 * Levé dès que le site est modifié, ou que l'utilisateur relance ou ajoute un transfert.
 */
final class SiteBlock
{
    private const KINDS = [DriverException::AUTH, DriverException::TLS, DriverException::HOST_KEY, DriverException::HOST_KEY_UNKNOWN];

    private static function file(): string
    {
        return dossier_ftp() . '/blocages.json';
    }

    private static function signature(array $site): string
    {
        return hash('sha256', json_encode($site, JSON_THROW_ON_ERROR));
    }

    public static function get(array $site): ?DriverException
    {
        $b = JsonStore::read(self::file())[$site['id']] ?? null;
        return $b !== null && $b['site'] === self::signature($site) ? new DriverException($b['error'], $b['kind']) : null;
    }

    public static function set(array $site, DriverException $e): void
    {
        if (in_array($e->kind(), self::KINDS, true)) {
            JsonStore::update(self::file(), static function (array &$b) use ($site, $e) {
                $b[$site['id']] = ['site' => self::signature($site), 'kind' => $e->kind(), 'error' => $e->getMessage()];
            });
        }
    }

    public static function clear(string $siteId): void
    {
        if (isset(JsonStore::read(self::file())[$siteId])) {
            JsonStore::update(self::file(), static function (array &$b) use ($siteId) {
                unset($b[$siteId]);
            });
        }
    }
}
