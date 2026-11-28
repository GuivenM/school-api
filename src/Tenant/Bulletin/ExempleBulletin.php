<?php

declare(strict_types=1);

namespace App\Tenant\Bulletin;

/** Bulletin fictif (aucune donnée réelle) pour l'aperçu d'un modèle : même structure que BulletinService + BulletinPresentation. */
final class ExempleBulletin
{
    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function bulletin(string $ecole): array
    {
        $matieres = [['Mathématiques', 3], ['Français', 3], ['Anglais', 2], ['Physique-Chimie', 2], ['SVT', 2], ['Histoire-Géographie', 2], ['EPS', 1], ['Éducation civique', 1]];
        $titres = [1 => '1er trimestre', 2 => '2e trimestre', 3 => '3e trimestre'];

        $periodes = [];
        $moyennes = [];
        foreach ($titres as $numero => $titre) {
            $lignes = [];
            $pondere = 0.0;
            $coefficients = 0;
            foreach ($matieres as $m => [$libelle, $coefficient]) {
                $moyenne = round(10.5 + fmod($m * 1.7 + $numero * 1.3, 6.5), 2);
                $pondere += $moyenne * $coefficient;
                $coefficients += $coefficient;
                $lignes[] = [
                    'matiere' => $m + 1,
                    'libelle' => $libelle,
                    'coefficient' => $coefficient,
                    'moyenne' => $moyenne,
                    'rang' => 1 + ($m * 3 + $numero) % 9,
                    'appreciation' => 0 === $m % 3 ? 'Bon travail, à poursuivre.' : null,
                    'min' => round(max(4.0, $moyenne - 5.5), 2),
                    'max' => round(min(19.5, $moyenne + 3.5), 2),
                    'moyenneClasse' => round($moyenne - 1.1, 2),
                    'evaluations' => [
                        'interrogation' => [round($moyenne - 0.5, 1), round($moyenne + 1.0, 1)],
                        'devoir' => [round($moyenne + 0.5, 1), 0 === $m % 5 ? 'ABS' : round($moyenne - 1.0, 1)],
                        'composition' => [round($moyenne + 0.2, 1)],
                    ],
                ];
            }
            $generale = round($pondere / $coefficients, 2);
            $moyennes[] = $generale;
            $periodes[] = [
                'periode' => $numero,
                'numero' => $numero,
                'libelle' => $titre,
                'statut' => 'fermee',
                'source' => 'snapshot',
                'moyenne' => $generale,
                'rang' => 2 + $numero % 3,
                'effectif' => 38,
                'matieres' => $lignes,
                'appreciation' => 'Élève sérieux(se) et appliqué(e). Les résultats sont satisfaisants.',
                'classe' => ['forte' => round($generale + 3.2, 2), 'faible' => round($generale - 5.1, 2), 'moyenne' => round($generale - 1.2, 2)],
            ];
        }

        return [
            'inscription' => 0,
            'eleve' => ['id' => 0, 'nom' => 'EXEMPLE', 'prenoms' => 'Marie', 'matricule' => '2026-0000', 'dateNaissance' => '2013-05-14', 'sexe' => 'F'],
            'classe' => 0,
            'annee' => 0,
            'periodes' => $periodes,
            'moyenneAnnuelle' => round(array_sum($moyennes) / \count($moyennes), 2),
            'rangAnnuel' => 3,
            'effectifAnnuel' => 38,
            'ecole' => $ecole,
            'anneeLibelle' => '2026-2027',
            'anneeStatut' => 'cloturee',
            'classeLibelle' => '6e A',
            'niveau' => '6E',
            'finDeCycle' => false,
            'decision' => 'admis',
        ];
    }
}
