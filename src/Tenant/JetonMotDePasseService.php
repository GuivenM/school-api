<?php

declare(strict_types=1);

namespace App\Tenant;

use App\Tenant\Entity\JetonMotDePasse;
use App\Tenant\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Émission et consommation des jetons de mot de passe (base de l'école active). */
final class JetonMotDePasseService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    /** Retourne le jeton en clair (non stocké) ; les jetons encore valides du même compte sont invalidés. */
    public function emettre(Utilisateur $utilisateur, string $type, string $duree = '+7 days'): string
    {
        $this->invaliderJetons($utilisateur);

        $clair = bin2hex(random_bytes(32));
        $this->em->persist(new JetonMotDePasse($utilisateur, hash('sha256', $clair), $type, new \DateTimeImmutable($duree)));
        $this->em->flush();

        return $clair;
    }

    /** @return bool false si le jeton est inconnu, expiré, déjà utilisé ou si le compte est désactivé */
    public function definirMotDePasse(string $clair, string $motDePasse): bool
    {
        $jeton = $this->em->getRepository(JetonMotDePasse::class)->findOneBy(['tokenHash' => hash('sha256', $clair)]);
        if (null === $jeton || !$jeton->estUtilisable() || !$jeton->getUtilisateur()->isActif()) {
            return false;
        }

        $utilisateur = $jeton->getUtilisateur();
        $utilisateur->setPassword($this->hasher->hashPassword($utilisateur, $motDePasse));
        $this->invaliderJetons($utilisateur);
        $jeton->marquerUtilise();
        $this->em->flush();

        return true;
    }

    /** Vrai si le compte a déjà défini un mot de passe grâce à un jeton. */
    public function aDejaServi(Utilisateur $utilisateur): bool
    {
        return null !== $this->em->createQuery(
            'SELECT j.id FROM '.JetonMotDePasse::class.' j WHERE j.utilisateur = :u AND j.usedAt IS NOT NULL',
        )->setParameter('u', $utilisateur)->setMaxResults(1)->getOneOrNullResult();
    }

    /** Vrai si au moins un jeton d'invitation a été émis pour ce compte. */
    public function aEteInvite(Utilisateur $utilisateur): bool
    {
        return null !== $this->em->getRepository(JetonMotDePasse::class)
            ->findOneBy(['utilisateur' => $utilisateur, 'type' => JetonMotDePasse::INVITATION]);
    }

    private function invaliderJetons(Utilisateur $utilisateur): void
    {
        $this->em->createQuery(
            'UPDATE '.JetonMotDePasse::class.' j SET j.usedAt = :now WHERE j.utilisateur = :u AND j.usedAt IS NULL',
        )->setParameter('now', new \DateTimeImmutable())->setParameter('u', $utilisateur)->execute();
    }
}
