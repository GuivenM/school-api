<?php

declare(strict_types=1);

namespace App\Tenant\Bulletin;

use App\Tenant\Calcul\CalculMoyennes;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\Note;
use App\Tenant\Entity\Periode;
use App\Tenant\Entity\StatutNote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Données supplémentaires que certains modèles de bulletin affichent, sans changer le bulletin JSON de l'API :
 *  - statistiques de la classe : moyenne faible, forte et moyenne de la classe, par matière et générales ;
 *  - détail des évaluations de chaque matière (interrogations, devoirs, composition).
 * Ne traite que les trimestres présents dans le bulletin reçu (un bulletin « publié » reste limité à ses trimestres fermés).
 */
final class BulletinPresentation implements ResetInterface
{
    /** @var array<string, list<array<string, mixed>>> résultats de classe déjà calculés : [période|classe] */
    private array $lignes = [];

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly CalculMoyennes $calcul,
    ) {
    }

    public function reset(): void
    {
        $this->lignes = [];
    }

    /**
     * @param array<string, mixed> $bulletin issu de BulletinService::construire()
     *
     * @return array<string, mixed>
     */
    public function enrichir(array $bulletin, bool $statistiquesClasse, bool $detailEvaluations): array
    {
        if (!$statistiquesClasse && !$detailEvaluations) {
            return $bulletin;
        }
        $inscription = $this->em->find(Inscription::class, $bulletin['inscription']);
        if (null === $inscription) {
            return $bulletin;
        }

        foreach ($bulletin['periodes'] as $i => $bloc) {
            $periode = $this->em->find(Periode::class, $bloc['periode']);
            if (null === $periode) {
                continue;
            }
            if ($statistiquesClasse) {
                $bulletin['periodes'][$i] = $this->statistiques($bulletin['periodes'][$i], $periode, $inscription);
            }
            if ($detailEvaluations) {
                $bulletin['periodes'][$i] = $this->details($bulletin['periodes'][$i], $periode, $inscription);
            }
        }

        return $bulletin;
    }

    /**
     * @param array<string, mixed> $bloc
     *
     * @return array<string, mixed>
     */
    private function statistiques(array $bloc, Periode $periode, Inscription $inscription): array
    {
        $classe = $inscription->getClasse();
        $cle = $periode->getId().'|'.$classe->getId();
        $lignes = $this->lignes[$cle] ??= $this->calcul->resultatsClasse($periode, $classe);

        $parMatiere = [];
        $generales = [];
        foreach ($lignes as $ligne) {
            if (null !== $ligne['moyenne']) {
                $generales[] = (float) $ligne['moyenne'];
            }
            foreach ($ligne['matieres'] as $matiere) {
                if (null !== $matiere['moyenne']) {
                    $parMatiere[$matiere['matiere']][] = (float) $matiere['moyenne'];
                }
            }
        }

        foreach ($bloc['matieres'] as $j => $matiere) {
            $valeurs = $parMatiere[$matiere['matiere']] ?? [];
            $bloc['matieres'][$j]['min'] = [] === $valeurs ? null : min($valeurs);
            $bloc['matieres'][$j]['max'] = [] === $valeurs ? null : max($valeurs);
            $bloc['matieres'][$j]['moyenneClasse'] = [] === $valeurs ? null : round(array_sum($valeurs) / \count($valeurs), 2);
        }
        $bloc['classe'] = [] === $generales ? null : [
            'forte' => max($generales),
            'faible' => min($generales),
            'moyenne' => round(array_sum($generales) / \count($generales), 2),
        ];

        return $bloc;
    }

    /**
     * @param array<string, mixed> $bloc
     *
     * @return array<string, mixed>
     */
    private function details(array $bloc, Periode $periode, Inscription $inscription): array
    {
        /** @var list<Note> $notes */
        $notes = $this->em->createQuery(
            'SELECT n, ev, cm, m FROM '.Note::class.' n JOIN n.evaluation ev JOIN ev.classeMatiere cm JOIN cm.matiere m
             WHERE n.inscription = :i AND ev.periode = :p ORDER BY ev.id ASC'
        )->setParameter('i', $inscription)->setParameter('p', $periode)->getResult();
        usort($notes, static fn (Note $a, Note $b): int => [$a->getEvaluation()->getDate()?->format('Y-m-d') ?? '', $a->getEvaluation()->getId()] <=> [$b->getEvaluation()->getDate()?->format('Y-m-d') ?? '', $b->getEvaluation()->getId()]);

        $parMatiere = [];
        foreach ($notes as $note) {
            $evaluation = $note->getEvaluation();
            $type = $evaluation->getType()?->value ?? 'devoir';
            $parMatiere[$evaluation->getClasseMatiere()->getMatiere()->getId()][$type][] = match ($note->getStatut()) {
                StatutNote::Saisie => $note->getValeur(),
                StatutNote::Absent => 'ABS',
                StatutNote::Dispense => 'DISP',
                default => 'NE',
            };
        }

        foreach ($bloc['matieres'] as $j => $matiere) {
            $liste = $parMatiere[$matiere['matiere']] ?? [];
            $bloc['matieres'][$j]['evaluations'] = [
                'interrogation' => $liste['interrogation'] ?? [],
                'devoir' => $liste['devoir'] ?? [],
                'composition' => $liste['composition'] ?? [],
            ];
        }

        return $bloc;
    }
}
