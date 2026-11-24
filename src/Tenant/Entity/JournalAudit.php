<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\ApiPlatform\Acces;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne du journal d'audit. Écrite uniquement par JournalAuditListener et JournalConnexionListener (jamais par l'API),
 * lisible par le directeur seul, jamais modifiée ni supprimée.
 *
 * evenement : creation, modification, suppression, connexion, echec_connexion.
 * changements : {"champ": {"avant": ..., "apres": ...}} (mots de passe masqués).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'journal_audit')]
#[ORM\Index(name: 'idx_journal_entite', columns: ['entite', 'entite_id'])]
#[ORM\Index(name: 'idx_journal_acteur', columns: ['acteur_id'])]
#[ORM\Index(name: 'idx_journal_date', columns: ['occurred_at'])]
#[ApiResource(
    shortName: 'Journal',
    operations: [
        new GetCollection(uriTemplate: '/journal'),
        new Get(uriTemplate: '/journal/{id}'),
    ],
    security: Acces::ADMINISTRATION,
    order: ['id' => 'DESC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['entite' => 'exact', 'entiteId' => 'exact', 'evenement' => 'exact', 'acteurId' => 'exact', 'acteurEmail' => 'exact'])]
class JournalAudit
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(nullable: true)]
    private ?int $acteurId = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $acteurEmail = null;

    #[ORM\Column(length: 20)]
    private string $evenement;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $entite = null;

    #[ORM\Column(nullable: true)]
    private ?int $entiteId = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $changements = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    #[ORM\Column(length: 150)]
    private string $requete;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActeurId(): ?int
    {
        return $this->acteurId;
    }

    public function getActeurEmail(): ?string
    {
        return $this->acteurEmail;
    }

    public function getEvenement(): string
    {
        return $this->evenement;
    }

    public function getEntite(): ?string
    {
        return $this->entite;
    }

    public function getEntiteId(): ?int
    {
        return $this->entiteId;
    }

    /** @return array<string, mixed>|null */
    public function getChangements(): ?array
    {
        return $this->changements;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function getRequete(): string
    {
        return $this->requete;
    }
}
