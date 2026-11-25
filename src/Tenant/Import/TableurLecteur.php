<?php

declare(strict_types=1);

namespace App\Tenant\Import;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Lit un fichier CSV ou Excel (.xlsx) et le ramène à une liste de lignes de texte.
 * CSV : séparateur « ; » « , » ou tabulation détecté, UTF-8 (avec ou sans BOM) ou Windows-1252 (Excel français).
 * Excel : première feuille ; les cellules de date sont converties en AAAA-MM-JJ (nécessite phpoffice/phpspreadsheet).
 */
final class TableurLecteur
{
    public const MAX_OCTETS = 5_000_000;
    public const MAX_LIGNES = 2000;

    /**
     * @return array{entetes: list<string>, lignes: list<array{numero: int, valeurs: list<string>}>} numero = numéro de ligne dans le fichier
     */
    public function lire(UploadedFile $fichier): array
    {
        if (!$fichier->isValid()) {
            throw new TableurException('Fichier non reçu correctement (taille maximale du serveur dépassée ?).');
        }
        if ($fichier->getSize() > self::MAX_OCTETS) {
            throw new TableurException('Fichier trop volumineux (5 Mo maximum).', 413);
        }

        $chemin = $fichier->getPathname();
        $brutes = match (strtolower($fichier->getClientOriginalExtension())) {
            'csv', 'txt' => $this->lireCsv($chemin),
            'xlsx' => $this->lireXlsx($chemin),
            default => throw new TableurException('Format non pris en charge : envoyez un fichier .csv ou .xlsx.'),
        };

        $lignes = [];
        foreach ($brutes as $numero => $cellules) {
            $cellules = array_map(static fn (mixed $c): string => trim((string) $c), $cellules);
            if ('' === implode('', $cellules)) {
                continue;
            }
            $lignes[] = ['numero' => $numero, 'valeurs' => $cellules];
        }
        if ([] === $lignes) {
            throw new TableurException('Le fichier est vide.');
        }

        $entetes = array_shift($lignes)['valeurs'];
        if (\count($lignes) > self::MAX_LIGNES) {
            throw new TableurException(sprintf('Trop de lignes (%d maximum par import).', self::MAX_LIGNES), 413);
        }

        return ['entetes' => $entetes, 'lignes' => $lignes];
    }

    /** @return array<int, list<string>> numéro de ligne => cellules */
    private function lireCsv(string $chemin): array
    {
        $contenu = (string) file_get_contents($chemin);
        $contenu = str_starts_with($contenu, "\xEF\xBB\xBF") ? substr($contenu, 3) : $contenu;
        if (!mb_check_encoding($contenu, 'UTF-8')) {
            $contenu = mb_convert_encoding($contenu, 'UTF-8', 'Windows-1252');
        }

        $premiere = strtok($contenu, "\n") ?: '';
        $separateur = ';';
        $max = substr_count($premiere, ';');
        foreach ([',', "\t"] as $candidat) {
            if (substr_count($premiere, $candidat) > $max) {
                $max = substr_count($premiere, $candidat);
                $separateur = $candidat;
            }
        }

        $flux = fopen('php://memory', 'r+');
        fwrite($flux, $contenu);
        rewind($flux);
        $lignes = [];
        $numero = 0;
        while (false !== ($cellules = fgetcsv($flux, null, $separateur, '"', ''))) {
            ++$numero;
            $lignes[$numero] = array_map(static fn (?string $c): string => (string) $c, $cellules);
        }
        fclose($flux);

        return $lignes;
    }

    /** @return array<int, list<string>> */
    private function lireXlsx(string $chemin): array
    {
        if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            throw new TableurException('Le format Excel demande « composer require phpoffice/phpspreadsheet » sur le serveur. Enregistrez le fichier en CSV (UTF-8) en attendant.', 501);
        }
        if ('PK' !== file_get_contents($chemin, false, null, 0, 2)) {
            throw new TableurException('Ce fichier n\'est pas un classeur Excel (.xlsx) valide.');
        }

        try {
            $lecteur = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
            $lecteur->setReadEmptyCells(false);
            $feuille = $lecteur->load($chemin)->getSheet(0);

            $derniereLigne = $feuille->getHighestDataRow();
            $derniereColonne = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($feuille->getHighestDataColumn());
            $lignes = [];
            for ($ligne = 1; $ligne <= $derniereLigne; ++$ligne) {
                $cellules = [];
                for ($colonne = 1; $colonne <= $derniereColonne; ++$colonne) {
                    $cellule = $feuille->getCell([$colonne, $ligne]);
                    $valeur = $cellule->getCalculatedValue();
                    if (is_numeric($valeur) && \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cellule)) {
                        $valeur = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($valeur)->format('Y-m-d');
                    } elseif (\is_float($valeur) && floor($valeur) === $valeur) {
                        $valeur = (int) $valeur;
                    }
                    $cellules[] = (string) $valeur;
                }
                $lignes[$ligne] = $cellules;
            }

            return $lignes;
        } catch (TableurException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new TableurException('Classeur Excel illisible.');
        }
    }
}
