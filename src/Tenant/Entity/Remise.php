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
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Réduction accordée à un élève sur une ligne de frais (bourse, fratrie, geste du directeur) : une par élève et par ligne. */
#[ORM\Entity]
#[ORM\Table(name: 'remises')]
#[ORM\UniqueConstraint(name: 'uniq_remises_inscription_frais', columns: ['inscription_id', 'frais_id'])]
#[UniqueEntity(fields: ['inscription', 'frais'], errorPath: 'frais', message: 'Une remise existe déjà pour cet élève sur cette ligne : modifiez-la.')]
#[ApiResource(
    shortName: 'Remise',
    operations: [
        new GetCollection(uriTemplate: '/remises'),
        new Get(uriTemplate: '/remises/{id}'),
        new Post(uriTemplate: '/remises', security: Acces::ADMINISTRATION),
        new Patch(uriTemplate: '/remises/{id}', security: Acces::ADMINISTRATION),
        new Delete(uriTemplate: '/remises/{id}', security: Acces::ADMINISTRATION),
    ],
    security: Acces::FINANCE,
    order: ['id' => 'DESC'],
    exceptionToStatus: DbExceptionMap::TO_STATUS,
)]
#[ApiFilter(SearchFilter::class, properties: ['inscription' => 'exact', 'frais' => 'exact'])]
class Remise
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Inscription::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Inscription $inscription = null;

    #[ORM\ManyToOne(targetEntity: Frais::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?Frais $frais = null;

    #[ORM\Column(nullable: false)]
    #[Assert\NotNull]
    #[Assert\Positive]
    private ?int $montant = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $motif = '';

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

    public function getInscription(): ?Inscription
    {
        return $this->inscription;
    }

    public function setInscription(?Inscription $inscription): void
    {
        $this->inscription = $inscription;
    }

    public function getFrais(): ?Frais
    {
        return $this->frais;
    }

    public function setFrais(?Frais $frais): void
    {
        $this->frais = $frais;
    }

    public function getMontant(): ?int
    {
        return $this->montant;
    }

    public function setMontant(?int $montant): void
    {
        $this->montant = $montant;
    }

    public function getMotif(): string
    {
        return $this->motif;
    }

    public function setMotif(string $motif): void
    {
        $this->motif = $motif;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    #[Assert\Callback]
    public function valider(ExecutionContextInterface $context): void
    {
        if (null === $this->inscription || null === $this->frais || null === $this->montant) {
            return;
        }
        if ($this->frais->getAnnee()?->getId() !== $this->inscription->getAnnee()?->getId()
            || !$this->frais->concerne($this->inscription->getClasse()?->getNiveau())) {
            $context->buildViolation('Cette ligne de frais ne concerne pas cet élève (autre année ou autre niveau).')->atPath('frais')->addViolation();

            return;
        }
        if (null !== $this->inscription->getAnnee() && !$this->inscription->getAnnee()->estModifiable()) {
            $context->buildViolation('L\'année scolaire est clôturée : plus de remise possible.')->atPath('inscription')->addViolation();
        }
        if ($this->montant > $this->frais->getMontant()) {
            $context->buildViolation('La remise ne peut pas dépasser le montant de la ligne ('.$this->frais->getMontant().').')->atPath('montant')->addViolation();
        }
    }
}
