<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

/** Un paiement n'est jamais supprimé ni modifié : on l'annule (avec motif), le reçu reste dans les comptes. */
enum StatutPaiement: string
{
    case Valide = 'valide';
    case Annule = 'annule';
}
