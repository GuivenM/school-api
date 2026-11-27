<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Un bulletin PDF archivé (ancien système, années antérieures à l'application) rattaché à un élève, pour une année et une période.
 * Le fichier est stocké hors base (DocumentsStockage) ; ici seulement ses métadonnées. Non exposé par l'API Platform :
 * voir BulletinArchiveController et l'espace famille.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bulletins_archives')]
#[ORM\UniqueConstraint(name: 'uniq_bulletins_archives_eleve_periode', columns: ['eleve_id', 'annee', 'periode'])]
class BulletinArchive
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Eleve::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Eleve $eleve;

    #[ORM\Column(length: 20)]
    private string $annee;

    #[ORM\Column(length: 50)]
    private string $periode;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $classe;

    #[ORM\Column(length: 120)]
    private string $fichier;

    #[ORM\Column(length: 150)]
    private string $nomOriginal;

    #[ORM\Column]
    private int $taille;

    #[ORM\Column(length: 64)]
    private string $empreinte;

    #[ORM\Column(length: 180)]
    private string $deposePar;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Eleve $eleve, string $annee, string $periode, ?string $classe, string $fichier, string $nomOriginal, int $taille, string $empreinte, string $deposePar)
    {
        $this->eleve = $eleve;
        $this->annee = $annee;
        $this->periode = $periode;
        $this->classe = $classe;
        $this->fichier = $fichier;
        $this->nomOriginal = $nomOriginal;
        $this->taille = $taille;
        $this->empreinte = $empreinte;
        $this->deposePar = $deposePar;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEleve(): Eleve
    {
        return $this->eleve;
    }

    public function getAnnee(): string
    {
        return $this->annee;
    }

    public function getPeriode(): string
    {
        return $this->periode;
    }

    public function getClasse(): ?string
    {
        return $this->classe;
    }

    public function getFichier(): string
    {
        return $this->fichier;
    }

    public function getNomOriginal(): string
    {
        return $this->nomOriginal;
    }

    public function getTaille(): int
    {
        return $this->taille;
    }

    public function getEmpreinte(): string
    {
        return $this->empreinte;
    }

    public function getDeposePar(): string
    {
        return $this->deposePar;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
