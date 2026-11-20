<?php

declare(strict_types=1);

namespace App\Tenant\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Jeton à usage unique (seule son empreinte SHA-256 est stockée) pour définir un mot de passe. */
#[ORM\Entity]
#[ORM\Table(name: 'jetons_mot_de_passe')]
#[ORM\UniqueConstraint(name: 'uniq_jetons_mot_de_passe_hash', columns: ['token_hash'])]
class JetonMotDePasse
{
    public const INVITATION = 'invitation';
    public const REINITIALISATION = 'reinitialisation';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Utilisateur $utilisateur;

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(length: 20)]
    private string $type;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Utilisateur $utilisateur, string $tokenHash, string $type, \DateTimeImmutable $expiresAt)
    {
        $this->utilisateur = $utilisateur;
        $this->tokenHash = $tokenHash;
        $this->type = $type;
        $this->expiresAt = $expiresAt;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getUtilisateur(): Utilisateur
    {
        return $this->utilisateur;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function estUtilisable(): bool
    {
        return null === $this->usedAt && $this->expiresAt > new \DateTimeImmutable();
    }

    public function marquerUtilise(): void
    {
        $this->usedAt ??= new \DateTimeImmutable();
    }
}
