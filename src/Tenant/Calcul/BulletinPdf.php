<?php

declare(strict_types=1);

namespace App\Tenant\Calcul;

use App\Tenant\Bulletin\BulletinPresentation;
use App\Tenant\Bulletin\ExempleBulletin;
use App\Tenant\Bulletin\FormatBulletin;
use App\Tenant\Ecole\ParametresEcole;
use App\Tenant\Pdf\MemoirePdf;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Génère les bulletins en PDF (A4) à partir des gabarits de templates/bulletin. Plusieurs élèves = un seul PDF, une page chacun.
 * Le modèle et les options viennent des paramètres de l'école (ParametresEcole), ou d'un format passé explicitement.
 */
final class BulletinPdf
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/templates/bulletin')]
        private readonly string $dossierGabarits,
        #[Autowire('%kernel.project_dir%/var/dompdf')]
        private readonly string $dossierTemporaire,
        private readonly ParametresEcole $parametres,
        private readonly BulletinPresentation $presentation,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $bulletins issus de BulletinService::construire()
     */
    public function trimestre(array $bulletins, int $periodeId, ?FormatBulletin $format = null): string
    {
        $format ??= $this->parametres->formatBulletin();
        $cfg = $this->parametres->configurationPdf($format);

        $pages = [];
        foreach ($bulletins as $bulletin) {
            $bulletin = $this->presentation->enrichir($bulletin, $format->actif('moyennesClasseMatiere') || $format->actif('bilanClasse'), $format->actif('detailEvaluations'));
            foreach ($bulletin['periodes'] as $bloc) {
                if ($bloc['periode'] === $periodeId) {
                    $pages[] = $this->gabarit('trimestre.html.php', ['b' => $bulletin, 'bloc' => $bloc, 'provisoire' => 'ouverte' === $bloc['statut'], 'cfg' => $cfg]);
                }
            }
        }

        return $this->pdf($pages, $format);
    }

    /** @param list<array<string, mixed>> $bulletins */
    public function annuel(array $bulletins, ?FormatBulletin $format = null): string
    {
        $format ??= $this->parametres->formatBulletin();
        $cfg = $this->parametres->configurationPdf($format);

        return $this->pdf(array_map(fn (array $b): string => $this->gabarit('annuel.html.php', [
            'b' => $b,
            'provisoire' => [] !== array_filter($b['periodes'], static fn (array $p): bool => 'ouverte' === $p['statut']),
            'cfg' => $cfg,
        ]), $bulletins), $format);
    }

    /** Aperçu d'un format avec un bulletin fictif : une page de trimestre (le dernier, avec son récapitulatif) puis le bulletin annuel. */
    public function apercu(?FormatBulletin $format = null): string
    {
        $format ??= $this->parametres->formatBulletin();
        $cfg = $this->parametres->configurationPdf($format);
        $b = ExempleBulletin::bulletin($cfg['identite']['nom'] ?: 'École Exemple');
        $dernier = $b['periodes'][\count($b['periodes']) - 1];

        return $this->pdf([
            $this->gabarit('trimestre.html.php', ['b' => $b, 'bloc' => $dernier, 'provisoire' => false, 'cfg' => $cfg]),
            $this->gabarit('annuel.html.php', ['b' => $b, 'provisoire' => false, 'cfg' => $cfg]),
        ], $format);
    }

    /** @param array<string, mixed> $variables */
    private function gabarit(string $fichier, array $variables): string
    {
        extract($variables, \EXTR_SKIP);
        ob_start();
        include $this->dossierGabarits.'/'.$fichier;

        return (string) ob_get_clean();
    }

    /** @param list<string> $pages */
    private function pdf(array $pages, FormatBulletin $format): string
    {
        MemoirePdf::preparer();

        if ([] === $pages) {
            throw new \DomainException('Aucun bulletin à produire pour ces critères.');
        }

        if (!is_dir($this->dossierTemporaire)) {
            @mkdir($this->dossierTemporaire, 0775, true);
        }

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('tempDir', $this->dossierTemporaire);
        $options->set('fontCache', $this->dossierTemporaire);

        $css = file_get_contents($this->dossierGabarits.'/bulletin.css');
        $html = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><style>'.$css.'</style></head><body>'
            .implode('<div class="saut"></div>', $pages).'</body></html>';

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'paysage' === $format->option('orientation') ? 'landscape' : 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
