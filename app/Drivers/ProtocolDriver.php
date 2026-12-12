<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

/**
 * Couche 3 — abstraction protocolaire (diagramme UML : ProtocolDriver).
 * Traduit les opérations abstraites (LIST, GET, PUT, STAT, REST) vers le protocole.
 *
 * Une entrée de listing est un tableau :
 *   ['name', 'path', 'is_dir' => bool, 'size' => int, 'mtime' => ?int (UTC), 'perms' => ?string, 'is_link' => bool]
 */
interface ProtocolDriver
{
    public function connect(): void;

    public function close(): void;

    /** Extensions détectées (FEAT) : UTF8, MLSD, REST, XSHA256… */
    public function features(): array;

    /** Dossier de connexion (répertoire personnel sur le serveur). */
    public function pwd(): string;

    public function list(string $path): array;

    public function stat(string $path): ?array;

    public function mkdir(string $path): void;

    public function rmdir(string $path): void;

    public function delete(string $path): void;

    public function rename(string $from, string $to): void;

    /**
     * Télécharge $path vers le flux $out à partir de $offset (REST / offset SFTP).
     * $progress(int $bytes): bool — appelé à chaque bloc ; retourner false annule.
     * @param resource $out
     */
    public function get(string $path, $out, int $offset = 0, ?callable $progress = null): int;

    /**
     * Envoie le flux $in (déjà positionné à $offset) vers $path ; si $offset > 0, ajoute à la fin
     * d'un fichier partiel de exactement $offset octets.
     * @param resource $in
     */
    public function put($in, string $path, int $offset = 0, ?callable $progress = null): int;

    /** Empreinte SHA-256 calculée par le serveur, ou null si non supporté. */
    public function sha256(string $path): ?string;
}
