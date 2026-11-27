<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Archive\ArchiveBulletins;
use App\Tenant\Calcul\BulletinPdf;
use App\Tenant\Entity\BulletinArchive;
use App\Tenant\Entity\Utilisateur;
use App\Tenant\EspaceFamille;
use App\Tenant\Entity\Paiement;
use App\Tenant\Entity\StatutPaiement;
use App\Tenant\Finance\RecuPdf;
use App\Tenant\Finance\SituationFinanciere;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Espace parents / élèves : comptes « tuteur » (leurs enfants) et « eleve » (lui-même), résultats publiés uniquement.
 * Une inscription qui n'est pas celle d'un enfant du compte répond 404, comme si elle n'existait pas.
 */
#[IsGranted(new Expression(Acces::FAMILLE))]
final class EspaceFamilleController
{
    public function __construct(
        private readonly EspaceFamille $famille,
        private readonly BulletinPdf $pdf,
        private readonly SituationFinanciere $situations,
        private readonly RecuPdf $recu,
        private readonly ArchiveBulletins $archives,
    ) {
    }

    #[Route('/api/me/eleves', name: 'api_me_eleves', methods: ['GET'])]
    public function eleves(#[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        return new JsonResponse($this->famille->vueEleves($utilisateur));
    }

    #[Route('/api/me/inscriptions/{id}/bulletin', name: 'api_me_bulletin', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function bulletin(int $id, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $inscription = $this->famille->inscription($utilisateur, $id);
        if (null === $inscription) {
            return new JsonResponse(['error' => 'Inscription introuvable.'], 404);
        }

        return new JsonResponse($this->famille->bulletinPublie($inscription));
    }

    /** ?periode=<id> : bulletin d'un trimestre fermé ; sans : bulletin annuel (année clôturée seulement). */
    #[Route('/api/me/inscriptions/{id}/bulletin.pdf', name: 'api_me_bulletin_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function bulletinPdf(int $id, Request $request, #[CurrentUser] Utilisateur $utilisateur): Response
    {
        $inscription = $this->famille->inscription($utilisateur, $id);
        if (null === $inscription) {
            return new JsonResponse(['error' => 'Inscription introuvable.'], 404);
        }

        $bulletin = $this->famille->bulletinPublie($inscription);
        $periodeId = $request->query->getInt('periode');
        $nom = sprintf('bulletin-%s-%s', $bulletin['eleve']['nom'], $bulletin['eleve']['prenoms']);

        if ($periodeId > 0) {
            if ([] === array_filter($bulletin['periodes'], static fn (array $p): bool => $p['periode'] === $periodeId)) {
                return new JsonResponse(['error' => 'Ce bulletin n\'est pas encore publié.'], 404);
            }
            $contenu = $this->pdf->trimestre([$bulletin], $periodeId);
            $nom .= '-t'.$periodeId;
        } else {
            if (true !== $bulletin['publie']['annee']) {
                return new JsonResponse(['error' => 'Le bulletin annuel sera publié à la clôture de l\'année.'], 404);
            }
            $contenu = $this->pdf->annuel([$bulletin]);
            $nom .= '-annuel';
        }

        return new Response($contenu, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, (new AsciiSlugger())->slug($nom)->lower()->toString().'.pdf'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** ?periode=<id> (facultatif) : notes des trimestres fermés. */
    #[Route('/api/me/inscriptions/{id}/notes', name: 'api_me_notes', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function notes(int $id, Request $request, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $inscription = $this->famille->inscription($utilisateur, $id);
        if (null === $inscription) {
            return new JsonResponse(['error' => 'Inscription introuvable.'], 404);
        }

        return new JsonResponse($this->famille->notesPubliees($inscription, $request->query->getInt('periode')));
    }

    /** Frais, remises et paiements (valides) d'une inscription : ce qui est payé et ce qui reste à payer. */
    #[Route('/api/me/inscriptions/{id}/frais', name: 'api_me_frais', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function frais(int $id, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $inscription = $this->famille->inscription($utilisateur, $id);
        if (null === $inscription) {
            return new JsonResponse(['error' => 'Inscription introuvable.'], 404);
        }

        return new JsonResponse($this->situations->pour($inscription) + ['paiements' => $this->situations->paiements($inscription, true)]);
    }

    /** Reçu d'un paiement valide d'un enfant du compte (un paiement annulé ou d'un autre élève répond 404). */
    #[Route('/api/me/paiements/{id}/recu.pdf', name: 'api_me_recu_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function recuPdf(Paiement $paiement, #[CurrentUser] Utilisateur $utilisateur): Response
    {
        if (StatutPaiement::Valide !== $paiement->getStatut() || null === $this->famille->inscription($utilisateur, $paiement->getInscription()->getId())) {
            return new JsonResponse(['error' => 'Reçu introuvable.'], 404);
        }

        return new Response($this->recu->generer($paiement), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, strtolower($paiement->getNumero()).'.pdf'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Bulletins PDF archivés (anciens systèmes) d'un enfant du compte. */
    #[Route('/api/me/eleves/{id}/bulletins-archives', name: 'api_me_bulletins_archives', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function bulletinsArchives(int $id, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        foreach ($this->famille->eleves($utilisateur) as $eleve) {
            if ($eleve->getId() === $id) {
                return new JsonResponse($this->archives->liste($eleve));
            }
        }

        return new JsonResponse(['error' => 'Élève introuvable.'], 404);
    }

    #[Route('/api/me/bulletins-archives/{id}/fichier', name: 'api_me_bulletins_archives_fichier', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function bulletinArchive(BulletinArchive $archive, #[CurrentUser] Utilisateur $utilisateur): Response
    {
        foreach ($this->famille->eleves($utilisateur) as $eleve) {
            if ($eleve->getId() === $archive->getEleve()->getId()) {
                return $this->archives->reponse($archive);
            }
        }

        return new JsonResponse(['error' => 'Bulletin introuvable.'], 404);
    }
}
