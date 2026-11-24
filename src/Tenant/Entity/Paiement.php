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
 * Un encaissement, avec son reçu numéroté. Lecture seule par l'API Platform : on crée par POST /api/paiements (contrôles et
 * numérotation atomique) et on annule par POST /api/paiements/{id}/annuler (directeur) ; jamais de modification ni de suppression.
 */
#[ORM\Entity]
#[ORM\Table(name: 'paiements')]
#[ORM\UniqueConstraint(name: 'uniq_paiements_numero', columns: ['numero'])]
#[ApiResource(
    shortName: 'Paiement',
    operations: [
        new GetCollection(uriTemplate: '/paiements'),
        new Get(uriTemplate: '/paiements/{id}'),
    ],
    security: Acces::FINANCE,
    order: ['id' => 'DESC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['inscription' => 'exact', 'frais' => 'exact', 'statut' => 'exact', 'mode' => 'exact', 'numero' => 'exact'])]
class Paiement
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $numero;

    #[ORM\ManyToOne(targetEntity: Inscription::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Inscription $inscription;

    #[ORM\ManyToOne(targetEntity: Frais::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Frais $frais;

    #[ORM\Column]
    private int $montant;

    #[ORM\Column(length: 20, enumType: ModePaiement::class)]
    private ModePaiement $mode;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $reference;

    #[ORM\Column(length: 150, nullable: true)]
    private ?string $verseur;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $datePaiement;

    #[ORM\Column(length: 20, enumType: StatutPaiement::class)]
    private StatutPaiement $statut = StatutPaiement::Valide;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $motifAnnulation = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $annuleLe = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $annulePar = null;

    #[ORM\Column(length: 180)]
    private string $encaissePar;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $numero,
        Inscription $inscription,
        Frais $frais,
        int $montant,
        ModePaiement $mode,
        \DateTimeImmutable $datePaiement,
        ?string $reference,
        ?string $verseur,
        string $encaissePar,
    ) {
        $this->numero = $numero;
        $this->inscription = $inscription;
        $this->frais = $frais;
        $this->montant = $montant;
        $this->mode = $mode;
        $this->datePaiement = $datePaiement;
        $this->reference = $reference;
        $this->verseur = $verseur;
        $this->encaissePar = $encaissePar;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNumero(): string
    {
        return $this->numero;
    }

    public function getInscription(): Inscription
    {
        return $this->inscription;
    }

    public function getFrais(): Frais
    {
        return $this->frais;
    }

    public function getMontant(): int
    {
        return $this->montant;
    }

    public function getMode(): ModePaiement
    {
        return $this->mode;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getVerseur(): ?string
    {
        return $this->verseur;
    }

    public function getDatePaiement(): \DateTimeImmutable
    {
        return $this->datePaiement;
    }

    public function getStatut(): StatutPaiement
    {
        return $this->statut;
    }

    public function getMotifAnnulation(): ?string
    {
        return $this->motifAnnulation;
    }

    public function getAnnuleLe(): ?\DateTimeImmutable
    {
        return $this->annuleLe;
    }

    public function getAnnulePar(): ?string
    {
        return $this->annulePar;
    }

    public function getEncaissePar(): string
    {
        return $this->encaissePar;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function annuler(string $motif, string $par): void
    {
        $this->statut = StatutPaiement::Annule;
        $this->motifAnnulation = $motif;
        $this->annuleLe = new \DateTimeImmutable();
        $this->annulePar = $par;
    }
}
