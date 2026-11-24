<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\ApiPlatform\Acces;
use App\ApiPlatform\DbExceptionMap;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une ligne du barème de l'année : inscription, scolarité, cantine... « niveau » vide = tous les niveaux.
 * Montant en francs CFA entiers. Les paiements et les remises s'imputent sur une ligne.
 */
#[ORM\Entity]
#[ORM\Table(name: 'frais')]
#[ApiResource(
    shortName: 'Frais',
    operations: [
        new GetCollection(uriTemplate: '/frais'),
        new Get(uriTemplate: '/frais/{id}'),
        new Post(uriTemplate: '/frais', security: Acces::ADMINISTRATION),
        new Patch(uriTemplate: '/frais/{id}', security: Acces::ADMINISTRATION.' and object.getAnnee().estModifiable()'),
        new Delete(uriTemplate: '/frais/{id}', security: Acces::ADMINISTRATION.' and object.getAnnee().estModifiable()'),
    ],
    security: Acces::FRAIS_LECTURE,
    order: ['echeance' => 'ASC', 'id' => 'ASC'],
    exceptionToStatus: DbExceptionMap::TO_STATUS,
)]
#[ApiFilter(SearchFilter::class, properties: ['annee' => 'exact', 'niveau' => 'exact'])]
class Frais
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AnneeScolaire::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?AnneeScolaire $annee = null;

    #[ORM\ManyToOne(targetEntity: Niveau::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Niveau $niveau = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $libelle = '';

    #[ORM\Column(nullable: false)]
    #[Assert\NotNull]
    #[Assert\Positive]
    private ?int $montant = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $echeance = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAnnee(): ?AnneeScolaire
    {
        return $this->annee;
    }

    public function setAnnee(?AnneeScolaire $annee): void
    {
        $this->annee = $annee;
    }

    public function getNiveau(): ?Niveau
    {
        return $this->niveau;
    }

    public function setNiveau(?Niveau $niveau): void
    {
        $this->niveau = $niveau;
    }

    public function getLibelle(): string
    {
        return $this->libelle;
    }

    public function setLibelle(string $libelle): void
    {
        $this->libelle = $libelle;
    }

    public function getMontant(): ?int
    {
        return $this->montant;
    }

    public function setMontant(?int $montant): void
    {
        $this->montant = $montant;
    }

    public function getEcheance(): ?\DateTimeImmutable
    {
        return $this->echeance;
    }

    public function setEcheance(?\DateTimeImmutable $echeance): void
    {
        $this->echeance = $echeance;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Une ligne sans niveau concerne tous les élèves ; sinon seulement ceux de ce niveau. */
    public function concerne(?Niveau $niveau): bool
    {
        return null === $this->niveau || (null !== $niveau && $niveau->getId() === $this->niveau->getId());
    }
}
