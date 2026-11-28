<?php

declare(strict_types=1);

namespace App\Tenant\Fiches;

use App\Tenant\Ecole\ParametresEcole;
use App\Tenant\Pdf\MemoirePdf;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Fiches de classe en PDF : retrait des bulletins (A4 portrait, émargement) et vérification (A4 paysage, matrice des moyennes). */
final class FichesPdf
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/templates/fiches')]
        private readonly string $dossierGabarits,
        #[Autowire('%kernel.project_dir%/var/dompdf')]
        private readonly string $dossierTemporaire,
        private readonly ParametresEcole $parametres,
    ) {
    }

    /** @param array<string, mixed> $fiche issu de FichesClasse::donnees() */
    public function retrait(array $fiche): string
    {
        return $this->rendre('retrait.html.php', $fiche, 'portrait');
    }

    /** @param array<string, mixed> $fiche issu de FichesClasse::donnees() */
    public function verification(array $fiche): string
    {
        return $this->rendre('verification.html.php', $fiche, 'landscape');
    }

    /** @param array<string, mixed> $fiche */
    private function rendre(string $gabarit, array $fiche, string $orientation): string
    {
        MemoirePdf::preparer();
        $id = $this->parametres->identitePdf();
        $d = $fiche;

        ob_start();
        include $this->dossierGabarits.'/'.$gabarit;
        $page = (string) ob_get_clean();

        if (!is_dir($this->dossierTemporaire)) {
            @mkdir($this->dossierTemporaire, 0775, true);
        }
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('tempDir', $this->dossierTemporaire);
        $options->set('fontCache', $this->dossierTemporaire);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', $orientation);
        $dompdf->loadHtml('<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><style>'.file_get_contents($this->dossierGabarits.'/fiches.css').'</style></head><body>'.$page.'</body></html>', 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
