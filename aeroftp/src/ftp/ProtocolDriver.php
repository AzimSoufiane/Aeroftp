<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Abstraction protocolaire : les mêmes opérations pour FTP, FTPS et SFTP.
 *
 * Une entrée est un tableau : ['name', 'path', 'is_dir' => bool, 'is_link' => bool, 'size' => int,
 * 'mtime' => ?int (UTC), 'perms' => ?string, 'valid' => bool]. « valid » vaut false si le nom ne peut
 * pas être utilisé sans risque (caractère de contrôle, encodage inconnu) : l'entrée est affichée, pas utilisée.
 *
 * Toutes les méthodes lèvent DriverException en cas d'échec.
 */
interface ProtocolDriver
{
    /** Ouvre la session. @return array{home:string, features:string[]} */
    public function connect(): array;

    public function list(string $path): array;

    /** Entrée d'un chemin, ou null s'il n'existe pas. */
    public function stat(string $path): ?array;

    /**
     * Télécharge $path vers $out à partir de l'octet $offset. $progress(int $octets) est appelé à chaque
     * bloc, et avec 0 environ chaque seconde ; s'il retourne false, le transfert est annulé. Retourne le nombre d'octets reçus.
     * @param resource $out
     */
    public function get(string $path, $out, int $offset = 0, ?callable $progress = null): int;

    /**
     * Envoie $in (déjà positionné à $offset) vers $path ; si $offset > 0, ajoute à la fin d'un fichier
     * partiel de exactement $offset octets. Retourne le nombre d'octets envoyés.
     * @param resource $in
     */
    public function put($in, string $path, int $offset = 0, ?callable $progress = null): int;

    public function mkdir(string $path): void;

    /** Sans $overwrite, échoue si $to existe déjà. */
    public function rename(string $from, string $to, bool $overwrite = false): void;

    /** Supprime un fichier, ou un dossier vide si $isDir. */
    public function delete(string $path, bool $isDir = false): void;

    /** Empreinte SHA-256 calculée par le serveur, ou null s'il ne sait pas la calculer. */
    public function sha256(string $path): ?string;
}
