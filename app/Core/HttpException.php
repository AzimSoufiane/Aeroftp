<?php
declare(strict_types=1);

namespace AeroFTP\Core;

/** Erreur destinée à l'utilisateur, avec code HTTP et données JSON facultatives. */
class HttpException extends \RuntimeException
{
    public function __construct(string $message, private int $status = 400, private array $extra = [])
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function extra(): array
    {
        return $this->extra;
    }
}
