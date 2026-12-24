<?php
declare(strict_types=1);

namespace AeroFTP;

/** Demande invalide de l'utilisateur : le message est affichable tel quel. $code = statut HTTP. */
final class InputException extends \RuntimeException
{
    public function __construct(string $message, int $code = 400)
    {
        parent::__construct($message, $code);
    }
}
