<?php

declare(strict_types=1);

namespace App\Tenant\Finance;

use App\Tenant\Entity\Paiement;
use App\Tenant\Entity\Parametre;
use App\Tenant\Entity\StatutPaiement;
use App\Tenant\Pdf\MemoirePdf;
use Dompdf\Dompdf;
use Dompdf\Options;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Reçu de paiement en PDF (format A5). Un paiement annulé garde son reçu, marqué « ANNULÉ ». */
final class RecuPdf
{
    public function __construct(
        private readonly SituationFinanciere $situations,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
        #[Autowire('%kernel.project_dir%/templates/recu')]
        private readonly string $dossierGabarits,
        #[Autowire('%kernel.project_dir%/var/dompdf')]
        private readonly string $dossierTemporaire,
    ) {
    }

    public function generer(Paiement $paiement): string
    {
        MemoirePdf::preparer();
        $inscription = $paiement->getInscription();
        $eleve = $inscription->getEleve();
        $situation = $this->situations->pour($inscription);
        $ligne = array_values(array_filter($situation['lignes'], static fn (array $l): bool => $l['frais'] === $paiement->getFrais()->getId()))[0] ?? null;

        $r = [
            'ecole' => $this->tenantEntityManager->find(Parametre::class, 'nom_ecole')?->getValeur() ?? '',
            'devise' => $situation['devise'],
            'numero' => $paiement->getNumero(),
            'date' => $paiement->getDatePaiement()->format('d/m/Y'),
            'eleve' => $eleve->getNom().' '.$eleve->getPrenoms(),
            'matricule' => $eleve->getMatricule() ?? '',
            'classe' => $inscription->getClasse()->getLibelle(),
            'annee' => $inscription->getAnnee()->getLibelle(),
            'libelle' => $paiement->getFrais()->getLibelle(),
            'montant' => $paiement->getMontant(),
            'mode' => $paiement->getMode()->libelle(),
            'reference' => $paiement->getReference(),
            'verseur' => $paiement->getVerseur(),
            'encaissePar' => $paiement->getEncaissePar(),
            'annule' => StatutPaiement::Annule === $paiement->getStatut(),
            'motifAnnulation' => $paiement->getMotifAnnulation(),
            'resteLigne' => $ligne['reste'] ?? null,
            'resteTotal' => $situation['total']['reste'],
        ];

        extract(['r' => $r], \EXTR_SKIP);
        ob_start();
        include $this->dossierGabarits.'/recu.html.php';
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
        $dompdf->setPaper('A5', 'portrait');
        $dompdf->loadHtml('<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><style>'.file_get_contents($this->dossierGabarits.'/recu.css').'</style></head><body>'.$page.'</body></html>', 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
