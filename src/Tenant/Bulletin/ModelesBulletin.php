<?php

declare(strict_types=1);

namespace App\Tenant\Bulletin;

/**
 * Catalogue des modèles de bulletin et validation des options. Un modèle est un jeu d'options de départ ; une école choisit un
 * modèle puis surcharge les options qu'elle veut (seules les surcharges sont enregistrées).
 */
final class ModelesBulletin
{
    public const DEFAUT = 'compact';

    private const TRANCHES = [[0, 'Insuffisant'], [10, 'Passable'], [12, 'Assez bien'], [14, 'Bien'], [16, 'Très bien'], [18, 'Excellent']];

    private function __construct()
    {
    }

    /** @return array<string, array{libelle: string, description: string, options: array<string, mixed>}> */
    public static function modeles(): array
    {
        $compact = [
            'detailEvaluations' => false,
            'rangMatiere' => true,
            'moyennesClasseMatiere' => false,
            'bilanClasse' => false,
            'distinctions' => false,
            'recapTrimestres' => false,
            'appreciationAutomatique' => false,
            'entetePays' => false,
            'enteteLogo' => true,
            'enteteCoordonnees' => false,
            'orientation' => 'portrait',
            'signatures' => ['Le titulaire de classe', 'Le Directeur', 'Le parent ou tuteur'],
            'tranches' => array_map(static fn (array $t): array => ['min' => $t[0], 'libelle' => $t[1]], self::TRANCHES),
        ];
        $classique = [...$compact,
            'moyennesClasseMatiere' => true,
            'bilanClasse' => true,
            'distinctions' => true,
            'recapTrimestres' => true,
            'appreciationAutomatique' => true,
            'entetePays' => true,
            'enteteCoordonnees' => true,
            'signatures' => ['Le directeur des études'],
        ];

        return [
            'compact' => ['libelle' => 'Compact', 'description' => 'Sobre : matières, coefficients, moyennes, rangs et appréciations.', 'options' => $compact],
            'classique' => ['libelle' => 'Classique', 'description' => 'En-tête institutionnel, moyennes faible et forte de la classe, bilans, distinctions et sanctions, récapitulatif des trimestres.', 'options' => $classique],
            'detaille' => ['libelle' => 'Détaillé', 'description' => 'Classique avec le détail des évaluations (interrogations, devoirs, composition) de chaque matière.', 'options' => [...$classique, 'detailEvaluations' => true]],
        ];
    }

    public static function existe(string $code): bool
    {
        return isset(self::modeles()[$code]);
    }

    /**
     * Valide des options (surcharges) envoyées par une école.
     *
     * @param array<string, mixed> $options
     *
     * @return array{0: array<string, mixed>, 1: list<string>} options normalisées et erreurs
     */
    public static function valider(array $options): array
    {
        $reference = self::modeles()[self::DEFAUT]['options'];
        $propres = [];
        $erreurs = [];

        foreach ($options as $cle => $valeur) {
            if (!\is_string($cle) || !\array_key_exists($cle, $reference)) {
                $erreurs[] = sprintf('Option inconnue : « %s ».', \is_string($cle) ? $cle : '?');
                continue;
            }

            if (\is_bool($reference[$cle])) {
                if (\is_bool($valeur)) {
                    $propres[$cle] = $valeur;
                } else {
                    $erreurs[] = sprintf('%s : vrai ou faux attendu.', $cle);
                }
            } elseif ('orientation' === $cle) {
                if (\in_array($valeur, ['portrait', 'paysage'], true)) {
                    $propres[$cle] = $valeur;
                } else {
                    $erreurs[] = 'orientation : « portrait » ou « paysage » attendu.';
                }
            } elseif ('signatures' === $cle) {
                $signatures = self::signatures($valeur);
                if (null === $signatures) {
                    $erreurs[] = 'signatures : 1 à 4 libellés de 60 caractères au plus.';
                } else {
                    $propres[$cle] = $signatures;
                }
            } elseif ('tranches' === $cle) {
                $tranches = self::tranches($valeur);
                if (null === $tranches) {
                    $erreurs[] = 'tranches : 1 à 10 tranches {min, libelle}, la première à 0, minimums croissants jusqu\'à 20, libellés de 30 caractères au plus.';
                } else {
                    $propres[$cle] = $tranches;
                }
            }
        }

        return [$propres, $erreurs];
    }

    /** @return list<string>|null */
    private static function signatures(mixed $valeur): ?array
    {
        if (!\is_array($valeur) || !array_is_list($valeur) || \count($valeur) < 1 || \count($valeur) > 4) {
            return null;
        }
        $libelles = [];
        foreach ($valeur as $libelle) {
            if (!\is_string($libelle) || '' === trim($libelle) || mb_strlen(trim($libelle)) > 60) {
                return null;
            }
            $libelles[] = trim($libelle);
        }

        return $libelles;
    }

    /** @return list<array{min: float|int, libelle: string}>|null */
    private static function tranches(mixed $valeur): ?array
    {
        if (!\is_array($valeur) || !array_is_list($valeur) || \count($valeur) < 1 || \count($valeur) > 10) {
            return null;
        }
        $tranches = [];
        $precedent = -1;
        foreach ($valeur as $i => $tranche) {
            if (!\is_array($tranche) || !isset($tranche['min'], $tranche['libelle']) || !is_numeric($tranche['min']) || !\is_string($tranche['libelle'])) {
                return null;
            }
            $min = $tranche['min'] + 0;
            $libelle = trim($tranche['libelle']);
            if ($min < 0 || $min > 20 || $min <= $precedent || '' === $libelle || mb_strlen($libelle) > 30 || (0 === $i && 0.0 !== (float) $min)) {
                return null;
            }
            $tranches[] = ['min' => $min, 'libelle' => $libelle];
            $precedent = $min;
        }

        return $tranches;
    }
}
