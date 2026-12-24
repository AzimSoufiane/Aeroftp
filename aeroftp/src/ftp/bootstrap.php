<?php
/**
 * AeroFTP — client FTP / FTPS / SFTP (phase 2). Chargé seulement par les routes /api/ftp/*,
 * les workers et les tests : l'envoi PC à PC n'en dépend pas.
 */
declare(strict_types=1);

namespace AeroFTP;

require_once dirname(__DIR__) . '/lib.php';

spl_autoload_register(static function (string $classe): void {
    if (str_starts_with($classe, 'AeroFTP\\')) {
        $fichier = __DIR__ . '/' . substr($classe, 8) . '.php';
        if (is_file($fichier)) {
            require $fichier;
        }
    }
});

/** Ce qui manque à PHP pour le client FTP (tableau vide si tout est là). @return string[] */
function manques(): array
{
    $out = [];
    if (PHP_VERSION_ID < 80100) {
        $out[] = 'PHP 8.1 ou plus récent';
    }
    foreach (['curl', 'openssl', 'sodium'] as $ext) {
        if (!extension_loaded($ext)) {
            $out[] = "extension PHP « $ext »";
        }
    }
    if (extension_loaded('curl')) {
        foreach (['ftp', 'ftps', 'sftp'] as $p) {
            if (!in_array($p, curl_version()['protocols'], true)) {
                $out[] = 'prise en charge de ' . strtoupper($p) . ' dans curl';
            }
        }
    }
    return $out;
}

/** Dossier des données du client FTP (créé au besoin, privé). */
function dossier_ftp(string $sous = ''): string
{
    $d = cfg()['data'] . '/ftp' . ($sous !== '' ? "/$sous" : '');
    if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
        throw new \RuntimeException("Impossible de créer le dossier $d");
    }
    return $d;
}

/** Réglages du client FTP : nombre de transferts simultanés (2 à 8) et dossier racine du panneau local. */
function reglages_ftp(): array
{
    $r = JsonStore::read(dossier_ftp() . '/reglages.json');
    $n = (int) ($r['workers'] ?? 4);
    $racine = $r['racine'] ?? (getenv('USERPROFILE') ?: getenv('HOME') ?: dirname(default_dir()));
    return ['workers' => max(2, min(8, $n)), 'racine' => (string) $racine];
}
