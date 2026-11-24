<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

enum ModePaiement: string
{
    case Especes = 'especes';
    case MobileMoney = 'mobile_money';
    case Virement = 'virement';
    case Cheque = 'cheque';

    public function libelle(): string
    {
        return match ($this) {
            self::Especes => 'Espèces',
            self::MobileMoney => 'Mobile money',
            self::Virement => 'Virement',
            self::Cheque => 'Chèque',
        };
    }
}
