<?php

declare(strict_types=1);

namespace App\Tenant\Finance;

use App\Tenant\Entity\AnneeScolaire;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Numéro de reçu « REC-AAAA-NNNNNN » : année de début de l'année scolaire + compteur de l'école.
 * Incrémenté de façon atomique en base, dans la transaction du paiement (jamais deux reçus avec le même numéro).
 */
final class NumeroRecu
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    public function suivant(AnneeScolaire $annee): string
    {
        $debut = (int) $annee->getDateDebut()?->format('Y');
        if ($debut < 1900) {
            throw new \LogicException('Année scolaire sans date de début : numéro de reçu impossible.');
        }

        $connection = $this->tenantEntityManager->getConnection();
        $connection->executeStatement(
            'INSERT INTO sequences (cle, valeur) VALUES (?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE valeur = LAST_INSERT_ID(valeur + 1)',
            ['recu_'.$debut],
        );

        return sprintf('REC-%d-%06d', $debut, (int) $connection->fetchOne('SELECT LAST_INSERT_ID()'));
    }
}
