<?php

declare(strict_types=1);

namespace App\Tenant\Fiches;

use App\Tenant\Calcul\CalculMoyennes;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\Evaluation;
use App\Tenant\Entity\Note;
use App\Tenant\Entity\Periode;
use App\Tenant\Entity\StatutNote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Données des fiches de classe (retrait des bulletins, vérification) : un tableau élèves × colonnes.
 *  - pour un trimestre : une colonne par matière (moyenne), plus total des points, coefficients, moyenne et rang ;
 *  - pour l'année (sans période) : une colonne par trimestre, plus moyenne annuelle et rang.
 */
final class FichesClasse
{
    public function __construct(
        private readonly CalculMoyennes $calcul,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param string $ordre alphabetique (défaut) ou rang
     *
     * @return array<string, mixed>
     */
    public function donnees(Classe $classe, ?Periode $periode, string $ordre = 'alphabetique'): array
    {
        $fiche = null === $periode ? $this->annuelle($classe) : $this->trimestrielle($classe, $periode);

        usort($fiche['lignes'], static function (array $a, array $b) use ($ordre): int {
            if ('rang' === $ordre) {
                $comparaison = [$a['rang'] ?? \PHP_INT_MAX] <=> [$b['rang'] ?? \PHP_INT_MAX];
                if (0 !== $comparaison) {
                    return $comparaison;
                }
            }

            return [mb_strtolower($a['eleve']['nom']), mb_strtolower($a['eleve']['prenoms'])] <=> [mb_strtolower($b['eleve']['nom']), mb_strtolower($b['eleve']['prenoms'])];
        });

        $moyennes = array_values(array_filter(array_column($fiche['lignes'], 'moyenne'), static fn (mixed $m): bool => null !== $m));
        $fiche['effectif'] = \count($moyennes);
        $fiche['stats'] = [] === $moyennes ? null : ['forte' => max($moyennes), 'faible' => min($moyennes), 'moyenne' => round(array_sum($moyennes) / \count($moyennes), 2)];

        $fiche['statsColonnes'] = [];
        foreach ($fiche['colonnes'] as $colonne) {
            $valeurs = array_values(array_filter(array_map(static fn (array $l): mixed => $l['valeurs'][$colonne['id']] ?? null, $fiche['lignes']), static fn (mixed $v): bool => null !== $v));
            $fiche['statsColonnes'][$colonne['id']] = [] === $valeurs ? null : ['min' => min($valeurs), 'max' => max($valeurs), 'moyenne' => round(array_sum($valeurs) / \count($valeurs), 2)];
        }

        return ['classe' => $classe->getLibelle(), 'annee' => $classe->getAnnee()?->getLibelle() ?? ''] + $fiche;
    }

    /**
     * Notes de chaque matière du trimestre (pour les onglets du classeur Excel).
     *
     * @return array<int, array{libelle: string, evaluations: list<array<string, mixed>>, notes: array<int, array<int, mixed>>}> par identifiant de matière
     */
    public function detailsMatieres(Classe $classe, Periode $periode): array
    {
        /** @var list<Evaluation> $evaluations */
        $evaluations = $this->em->createQuery(
            'SELECT ev, cm, m FROM '.Evaluation::class.' ev JOIN ev.classeMatiere cm JOIN cm.matiere m WHERE cm.classe = :c AND ev.periode = :p ORDER BY ev.id ASC'
        )->setParameter('c', $classe)->setParameter('p', $periode)->getResult();
        usort($evaluations, static fn (Evaluation $a, Evaluation $b): int => [$a->getDate()?->format('Y-m-d') ?? '', $a->getId()] <=> [$b->getDate()?->format('Y-m-d') ?? '', $b->getId()]);

        $detail = [];
        foreach ($evaluations as $evaluation) {
            $matiere = $evaluation->getClasseMatiere()->getMatiere();
            $detail[$matiere->getId()]['libelle'] = $matiere->getLibelle();
            $detail[$matiere->getId()]['evaluations'][] = [
                'id' => $evaluation->getId(),
                'libelle' => $evaluation->getLibelle(),
                'type' => $evaluation->getType()?->value,
                'date' => $evaluation->getDate()?->format('d/m/Y'),
            ];
            $detail[$matiere->getId()]['notes'] ??= [];
        }

        /** @var list<Note> $notes */
        $notes = $this->em->createQuery(
            'SELECT n, ev FROM '.Note::class.' n JOIN n.evaluation ev JOIN ev.classeMatiere cm WHERE cm.classe = :c AND ev.periode = :p'
        )->setParameter('c', $classe)->setParameter('p', $periode)->getResult();
        foreach ($notes as $note) {
            $evaluation = $note->getEvaluation();
            $detail[$evaluation->getClasseMatiere()->getMatiere()->getId()]['notes'][$note->getInscription()->getId()][$evaluation->getId()] = match ($note->getStatut()) {
                StatutNote::Saisie => $note->getValeur(),
                StatutNote::Absent => 'ABS',
                StatutNote::Dispense => 'DISP',
                default => 'NE',
            };
        }

        return $detail;
    }

    /** @return array<string, mixed> */
    private function trimestrielle(Classe $classe, Periode $periode): array
    {
        $colonnes = [];
        $lignes = [];
        foreach ($this->calcul->resultatsClasse($periode, $classe) as $ligne) {
            $valeurs = [];
            $total = 0.0;
            $coefficients = 0.0;
            foreach ($ligne['matieres'] as $matiere) {
                $colonnes[$matiere['matiere']] ??= ['id' => $matiere['matiere'], 'libelle' => $matiere['libelle'], 'coefficient' => (float) $matiere['coefficient']];
                $valeurs[$matiere['matiere']] = null === $matiere['moyenne'] ? null : (float) $matiere['moyenne'];
                if (null !== $matiere['moyenne']) {
                    $total += (float) $matiere['moyenne'] * (float) $matiere['coefficient'];
                    $coefficients += (float) $matiere['coefficient'];
                }
            }
            $lignes[] = [
                'inscription' => $ligne['inscription'],
                'eleve' => $ligne['eleve'],
                'valeurs' => $valeurs,
                'total' => $coefficients > 0 ? round($total, 2) : null,
                'coefficients' => $coefficients > 0 ? $coefficients : null,
                'moyenne' => null === $ligne['moyenne'] ? null : (float) $ligne['moyenne'],
                'rang' => $ligne['rang'],
            ];
        }

        return ['type' => 'periode', 'periode' => $periode->getLibelle(), 'provisoire' => $periode->estOuverte(), 'colonnes' => array_values($colonnes), 'lignes' => $lignes];
    }

    /** @return array<string, mixed> */
    private function annuelle(Classe $classe): array
    {
        /** @var list<Periode> $periodes */
        $periodes = $this->em->getRepository(Periode::class)->findBy(['annee' => $classe->getAnnee()], ['dateDebut' => 'ASC', 'numero' => 'ASC']);
        $annuelles = $this->calcul->moyennesAnnuelles($classe);

        $colonnes = [];
        $lignes = [];
        $provisoire = false;
        foreach ($periodes as $periode) {
            $colonnes[] = ['id' => $periode->getId(), 'libelle' => $periode->getLibelle(), 'coefficient' => null];
            $provisoire = $provisoire || $periode->estOuverte();
            foreach ($this->calcul->resultatsClasse($periode, $classe) as $ligne) {
                $lignes[$ligne['inscription']] ??= [
                    'inscription' => $ligne['inscription'],
                    'eleve' => $ligne['eleve'],
                    'valeurs' => [],
                    'total' => null,
                    'coefficients' => null,
                    'moyenne' => $annuelles[$ligne['inscription']]['moyenne'] ?? null,
                    'rang' => $annuelles[$ligne['inscription']]['rang'] ?? null,
                ];
                $lignes[$ligne['inscription']]['valeurs'][$periode->getId()] = null === $ligne['moyenne'] ? null : (float) $ligne['moyenne'];
            }
        }

        return ['type' => 'annuel', 'periode' => 'Année scolaire', 'provisoire' => $provisoire, 'colonnes' => $colonnes, 'lignes' => array_values($lignes)];
    }
}
