<?php

declare(strict_types=1);

namespace App\Tenant\Fiches;

use App\Tenant\Import\TableurException;

/**
 * Exports de la fiche de vérification : CSV (toujours disponible, séparateur « ; », UTF-8 avec BOM, décimales à la virgule pour Excel
 * français) et Excel .xlsx (nécessite phpoffice/phpspreadsheet) avec un onglet de synthèse et, pour un trimestre, un onglet par matière.
 */
final class FichesExport
{
    /** @param array<string, mixed> $fiche issu de FichesClasse::donnees() */
    public function csv(array $fiche): string
    {
        $flux = fopen('php://memory', 'r+');
        fwrite($flux, "\xEF\xBB\xBF");
        foreach ($this->tableau($fiche, true) as $ligne) {
            fputcsv($flux, array_map(fn (mixed $c): string => $this->protegerCsv($c), $ligne), ';', '"', '');
        }
        rewind($flux);
        $contenu = (string) stream_get_contents($flux);
        fclose($flux);

        return $contenu;
    }

    /**
     * @param array<string, mixed>                                                                                                  $fiche
     * @param array<int, array{libelle: string, evaluations: list<array<string, mixed>>, notes: array<int, array<int, mixed>>}>|null $details notes par matière (trimestre seulement)
     */
    public function xlsx(array $fiche, ?array $details): string
    {
        if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
            throw new TableurException('L\'export Excel demande « composer require phpoffice/phpspreadsheet » sur le serveur. Utilisez le format CSV en attendant.', 501);
        }

        $classeur = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle('Synthèse');
        $this->ecrire($feuille, $this->tableau($fiche, false));
        $feuille->freezePane('D2');

        if (null !== $details) {
            $noms = ['Synthèse' => true];
            foreach ($details as $matiereId => $matiere) {
                $onglet = $classeur->createSheet();
                $onglet->setTitle($this->nomOnglet($matiere['libelle'], $noms));

                $entetes = ['Nom', 'Prénoms', 'Matricule'];
                foreach ($matiere['evaluations'] as $evaluation) {
                    $entetes[] = trim(sprintf('%s (%s) %s', $evaluation['libelle'], $evaluation['type'] ?? '', $evaluation['date'] ?? ''));
                }
                $entetes[] = 'Moyenne';
                $lignes = [$entetes];
                foreach ($fiche['lignes'] as $ligne) {
                    $row = [$ligne['eleve']['nom'], $ligne['eleve']['prenoms'], $ligne['eleve']['matricule'] ?? ''];
                    foreach ($matiere['evaluations'] as $evaluation) {
                        $row[] = $matiere['notes'][$ligne['inscription']][$evaluation['id']] ?? null;
                    }
                    $row[] = $ligne['valeurs'][$matiereId] ?? null;
                    $lignes[] = $row;
                }
                $this->ecrire($onglet, $lignes);
                $onglet->freezePane('D2');
            }
            $classeur->setActiveSheetIndex(0);
        }

        ob_start();
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($classeur))->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * Tableau de la synthèse : en-têtes, une ligne par élève, puis les statistiques de la classe.
     *
     * @param array<string, mixed> $fiche
     *
     * @return list<list<mixed>>
     */
    private function tableau(array $fiche, bool $virgule): array
    {
        $totaux = 'periode' === $fiche['type'];
        $nombre = static fn (mixed $v): mixed => null === $v ? null : ($virgule ? number_format((float) $v, 2, ',', '') : round((float) $v, 2));

        $entetes = ['N°', 'Nom', 'Prénoms', 'Matricule'];
        foreach ($fiche['colonnes'] as $colonne) {
            $entetes[] = null === $colonne['coefficient'] ? $colonne['libelle'] : sprintf('%s (coef. %s)', $colonne['libelle'], rtrim(rtrim(number_format($colonne['coefficient'], 2, ',', ''), '0'), ','));
        }
        if ($totaux) {
            array_push($entetes, 'Total', 'Coefficients');
        }
        array_push($entetes, 'Moyenne', 'Rang');
        $lignes = [$entetes];

        foreach ($fiche['lignes'] as $i => $ligne) {
            $row = [$i + 1, $ligne['eleve']['nom'], $ligne['eleve']['prenoms'], $ligne['eleve']['matricule'] ?? ''];
            foreach ($fiche['colonnes'] as $colonne) {
                $row[] = $nombre($ligne['valeurs'][$colonne['id']] ?? null);
            }
            if ($totaux) {
                array_push($row, $nombre($ligne['total']), $ligne['coefficients']);
            }
            array_push($row, $nombre($ligne['moyenne']), $ligne['rang']);
            $lignes[] = $row;
        }

        foreach (['moyenne' => 'Moyenne de la classe', 'max' => 'Plus forte', 'min' => 'Plus faible'] as $cle => $libelle) {
            $row = ['', $libelle, '', ''];
            foreach ($fiche['colonnes'] as $colonne) {
                $row[] = $nombre($fiche['statsColonnes'][$colonne['id']][$cle] ?? null);
            }
            if ($totaux) {
                array_push($row, null, null);
            }
            $generale = $fiche['stats'] ?? null;
            array_push($row, null === $generale ? null : $nombre(match ($cle) { 'moyenne' => $generale['moyenne'], 'max' => $generale['forte'], default => $generale['faible'] }), null);
            $lignes[] = $row;
        }

        return $lignes;
    }

    /** @param list<list<mixed>> $lignes */
    private function ecrire(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $feuille, array $lignes): void
    {
        foreach ($lignes as $r => $ligne) {
            foreach ($ligne as $c => $valeur) {
                if (null === $valeur || '' === $valeur) {
                    continue;
                }
                if (\is_string($valeur)) {
                    // Texte brut, jamais une formule (noms commençant par « = », « + », « - » ou « @ »)
                    $feuille->setCellValueExplicit([$c + 1, $r + 1], $valeur, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $feuille->setCellValue([$c + 1, $r + 1], $valeur);
                }
            }
        }
        $feuille->getStyle([1, 1, max(1, \count($lignes[0])), 1])->getFont()->setBold(true);
        for ($c = 1; $c <= \count($lignes[0]); ++$c) {
            $feuille->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
    }

    /** @param array<string, true> $pris */
    private function nomOnglet(string $libelle, array &$pris): string
    {
        $base = trim(mb_substr((string) preg_replace('#[\[\]:*?/\\\\]#u', ' ', $libelle), 0, 28)) ?: 'Matière';
        $nom = $base;
        for ($i = 2; isset($pris[mb_strtolower($nom)]); ++$i) {
            $nom = $base.' '.$i;
        }
        $pris[mb_strtolower($nom)] = true;

        return $nom;
    }

    /** Évite l'interprétation d'une cellule comme formule quand le CSV est ouvert dans un tableur. */
    private function protegerCsv(mixed $valeur): string
    {
        $texte = null === $valeur ? '' : (string) $valeur;

        return '' !== $texte && str_contains('=+-@', $texte[0]) && !is_numeric(str_replace(',', '.', $texte)) ? "'".$texte : $texte;
    }
}
