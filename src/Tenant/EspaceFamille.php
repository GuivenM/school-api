<?php

declare(strict_types=1);

namespace App\Tenant;

use App\Tenant\Calcul\BulletinService;
use App\Tenant\Entity\Eleve;
use App\Tenant\Entity\EleveTuteur;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\Note;
use App\Tenant\Entity\StatutPeriode;
use App\Tenant\Entity\Utilisateur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ce qu'un compte tuteur ou élève a le droit de voir : ses enfants (ou lui-même) et uniquement des résultats PUBLIÉS,
 * c'est-à-dire un trimestre fermé ; la moyenne et le rang annuels seulement une fois l'année clôturée.
 */
final class EspaceFamille
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly BulletinService $bulletins,
    ) {
    }

    /** @return list<Eleve> */
    public function eleves(Utilisateur $utilisateur): array
    {
        if (null !== $utilisateur->getTuteur()) {
            /** @var list<Eleve> $eleves */
            $eleves = $this->em->createQuery(
                'SELECT e FROM '.EleveTuteur::class.' et JOIN et.eleve e WHERE et.tuteur = :tuteur ORDER BY e.nom ASC, e.prenoms ASC, e.id ASC'
            )->setParameter('tuteur', $utilisateur->getTuteur())->getResult();

            return $eleves;
        }

        return null !== $utilisateur->getEleve() ? [$utilisateur->getEleve()] : [];
    }

    /** @return list<array<string, mixed>> */
    public function vueEleves(Utilisateur $utilisateur): array
    {
        $eleves = $this->eleves($utilisateur);
        if ([] === $eleves) {
            return [];
        }

        $parEleve = [];
        /** @var list<Inscription> $inscriptions */
        $inscriptions = $this->em->createQuery(
            'SELECT i, a, c FROM '.Inscription::class.' i JOIN i.annee a JOIN i.classe c WHERE i.eleve IN (:eleves) ORDER BY a.dateDebut DESC, i.id DESC'
        )->setParameter('eleves', $eleves)->getResult();
        foreach ($inscriptions as $i) {
            $parEleve[$i->getEleve()->getId()][] = [
                'id' => $i->getId(),
                'annee' => $i->getAnnee()->getLibelle(),
                'classe' => $i->getClasse()->getLibelle(),
                'statut' => $i->getStatut()->value,
            ];
        }

        return array_map(static fn (Eleve $e): array => [
            'id' => $e->getId(),
            'nom' => $e->getNom(),
            'prenoms' => $e->getPrenoms(),
            'matricule' => $e->getMatricule(),
            'inscriptions' => $parEleve[$e->getId()] ?? [],
        ], $eleves);
    }

    /** Null si l'inscription n'est pas celle d'un enfant du compte : l'appelant répond 404 (on ne révèle pas son existence). */
    public function inscription(Utilisateur $utilisateur, int $id): ?Inscription
    {
        $inscription = $this->em->find(Inscription::class, $id);
        if (null === $inscription) {
            return null;
        }
        foreach ($this->eleves($utilisateur) as $eleve) {
            if ($eleve->getId() === $inscription->getEleve()->getId()) {
                return $inscription;
            }
        }

        return null;
    }

    /** @return array<string, mixed> bulletin limité aux trimestres fermés ; chiffres annuels masqués tant que l'année n'est pas clôturée */
    public function bulletinPublie(Inscription $inscription): array
    {
        $bulletin = $this->bulletins->construire($inscription);

        $bulletin['periodes'] = array_values(array_filter(
            $bulletin['periodes'],
            static fn (array $p): bool => StatutPeriode::Fermee->value === $p['statut'],
        ));

        $anneeCloturee = \in_array($bulletin['anneeStatut'], ['cloturee', 'archivee'], true);
        if (!$anneeCloturee) {
            $bulletin['moyenneAnnuelle'] = $bulletin['rangAnnuel'] = $bulletin['effectifAnnuel'] = null;
            $bulletin['decision'] = null;
        }
        $bulletin['publie'] = ['trimestres' => \count($bulletin['periodes']), 'annee' => $anneeCloturee];

        return $bulletin;
    }

    /** @return list<array<string, mixed>> notes des trimestres fermés, de l'ancienne à la plus récente */
    public function notesPubliees(Inscription $inscription, int $periodeId = 0): array
    {
        $dql = 'SELECT n, ev, cm, m, p FROM '.Note::class.' n JOIN n.evaluation ev JOIN ev.classeMatiere cm JOIN cm.matiere m JOIN ev.periode p
                WHERE n.inscription = :i AND p.statut = :fermee';
        if ($periodeId > 0) {
            $dql .= ' AND p.id = :p';
        }
        $query = $this->em->createQuery($dql.' ORDER BY p.dateDebut ASC, m.libelle ASC, ev.id ASC')
            ->setParameter('i', $inscription)
            ->setParameter('fermee', StatutPeriode::Fermee->value);
        if ($periodeId > 0) {
            $query->setParameter('p', $periodeId);
        }

        $lignes = [];
        /** @var list<Note> $notes */
        foreach ($query->getResult() as $note) {
            $ev = $note->getEvaluation();
            $lignes[] = [
                'periode' => $ev->getPeriode()->getId(),
                'matiere' => ['id' => $ev->getClasseMatiere()->getMatiere()->getId(), 'libelle' => $ev->getClasseMatiere()->getMatiere()->getLibelle()],
                'evaluation' => ['id' => $ev->getId(), 'libelle' => $ev->getLibelle(), 'type' => $ev->getType()?->value, 'date' => $ev->getDate()?->format('Y-m-d')],
                'valeur' => $note->getValeur(),
                'statut' => $note->getStatut()->value,
            ];
        }

        return $lignes;
    }
}
