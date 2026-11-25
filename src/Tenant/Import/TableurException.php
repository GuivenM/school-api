<?php

declare(strict_types=1);

namespace App\Tenant\Import;

/** Fichier illisible ou en-têtes invalides : le message est destiné à l'utilisateur. */
final class TableurException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $statut = 422)
    {
        parent::__construct($message);
    }

    public function statut(): int
    {
        return $this->statut;
    }
}
