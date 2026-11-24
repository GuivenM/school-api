<?php

declare(strict_types=1);

namespace App\Tenant\Audit;

use App\Tenant\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Écrit une ligne du journal en SQL direct, sur la connexion (et donc dans la transaction) de l'opération auditée :
 * le journal ne déclenche aucun événement Doctrine. Une panne d'écriture est journalisée en « critical » mais ne bloque pas l'opération.
 */
final class JournalEcriture
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param array<string, mixed> $changements */
    public function enregistrer(
        Connection $connection,
        string $evenement,
        ?string $entite,
        ?int $entiteId,
        array $changements = [],
        ?UserInterface $acteur = null,
        ?string $acteurEmail = null,
    ): void {
        try {
            $requete = $this->requestStack->getCurrentRequest();
            $connection->insert('journal_audit', [
                'occurred_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'acteur_id' => $acteur instanceof Utilisateur ? $acteur->getId() : null,
                'acteur_email' => null !== $acteur ? mb_substr($acteur->getUserIdentifier(), 0, 180) : $acteurEmail,
                'evenement' => $evenement,
                'entite' => $entite,
                'entite_id' => $entiteId,
                'changements' => [] === $changements ? null : json_encode($changements, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR),
                'ip' => $requete?->getClientIp(),
                'requete' => null === $requete ? 'cli' : mb_substr($requete->getMethod().' '.$requete->getPathInfo(), 0, 150),
            ]);
        } catch (\Throwable $e) {
            $this->logger->critical('Journal d\'audit : écriture impossible', ['evenement' => $evenement, 'entite' => $entite, 'exception' => $e]);
        }
    }
}
