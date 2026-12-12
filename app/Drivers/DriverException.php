<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

/** Erreur protocolaire. `transient()` = coupure réseau : la tâche peut être reprise. */
class DriverException extends \RuntimeException
{
    public const NETWORK = 'network';
    public const AUTH = 'auth';
    public const HOST_KEY = 'host_key';
    public const TLS = 'tls';
    public const NOT_FOUND = 'not_found';
    public const REMOTE = 'remote';
    public const CANCELLED = 'cancelled';
    public const INTEGRITY = 'integrity';

    public function __construct(string $message, private string $kind = self::REMOTE)
    {
        parent::__construct($message);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function transient(): bool
    {
        return $this->kind === self::NETWORK;
    }
}
