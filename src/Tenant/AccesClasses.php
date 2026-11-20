<?php

declare(strict_types=1);

namespace App\Tenant;

use App\Tenant\Entity\Classe;
use App\Tenant\Entity\ClasseMatiere;
use App\Tenant\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Quelles classes l'utilisateur connecté peut-il lire (notes, évaluations, résultats, bulletins, appréciations) ?
 *  - secrétariat et directeur : toutes ;
 *  - enseignant : celles dont il est titulaire ou où il enseigne au moins une matière ;
 *  - tout autre profil (comptable...) : aucune.
 * Volontairement sans cache : le service peut survivre à plusieurs requêtes (tests, workers).
 */
final class AccesClasses
{
    public function __construct(
        private readonly Security $security,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** @return list<int>|null null = toutes les classes ; sinon les identifiants autorisés (liste éventuellement vide) */
    public function classesAutorisees(): ?array
    {
        if ($this->security->isGranted('ROLE_SECRETARIAT')) {
            return null;
        }

        $utilisateur = $this->security->getUser();
        $enseignant = $utilisateur instanceof Utilisateur && $this->security->isGranted('ROLE_ENSEIGNANT') ? $utilisateur->getEnseignant() : null;
        if (null === $enseignant) {
            return [];
        }

        return array_map('intval', $this->em->createQuery(
            'SELECT c.id FROM '.Classe::class.' c
             WHERE c.titulaire = :e OR EXISTS (SELECT cm.id FROM '.ClasseMatiere::class.' cm WHERE cm.classe = c AND cm.enseignant = :e)'
        )->setParameter('e', $enseignant)->getSingleColumnResult());
    }

    public function peutLire(?Classe $classe): bool
    {
        if (null === $classe) {
            return false;
        }
        $ids = $this->classesAutorisees();

        return null === $ids || \in_array($classe->getId(), $ids, true);
    }
}
