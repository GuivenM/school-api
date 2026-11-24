<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Entity\Frais;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\ModePaiement;
use App\Tenant\Entity\Paiement;
use App\Tenant\Entity\StatutPaiement;
use App\Tenant\Entity\Utilisateur;
use App\Tenant\Finance\NumeroRecu;
use App\Tenant\Finance\RecuPdf;
use App\Tenant\Finance\SituationFinanciere;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Encaissements. Création par la comptabilité (et le directeur), annulation par le directeur seul, reçu PDF.
 * Un paiement ne se modifie ni ne se supprime ; il s'annule avec un motif.
 */
final class PaiementController
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
        private readonly SituationFinanciere $situations,
        private readonly NumeroRecu $numeros,
        private readonly RecuPdf $recu,
    ) {
    }

    /**
     * POST {"inscription": 12, "frais": 3, "montant": 50000, "mode": "especes", "datePaiement": "2026-10-05",
     *       "reference": "...", "verseur": "Mme Koffi"}   (inscription et frais : identifiant ou IRI ; date, référence et verseur facultatifs)
     * Le paiement s'impute sur une ligne de frais et ne peut pas dépasser son reste à payer.
     */
    #[Route('/api/paiements', name: 'api_paiement_creer', methods: ['POST'])]
    #[IsGranted(new Expression(Acces::FINANCE))]
    public function creer(Request $request, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Corps JSON attendu.'], 400);
        }

        $inscriptionId = $this->identifiant($data['inscription'] ?? null);
        $fraisId = $this->identifiant($data['frais'] ?? null);
        if (null === $inscriptionId || null === $fraisId) {
            return new JsonResponse(['error' => 'Les champs « inscription » et « frais » sont requis.'], 422);
        }

        $montant = $data['montant'] ?? null;
        if (\is_string($montant) && ctype_digit($montant)) {
            $montant = (int) $montant;
        }
        if (!\is_int($montant) || $montant <= 0 || $montant > 1_000_000_000) {
            return new JsonResponse(['error' => 'Le montant doit être un entier positif (francs CFA).'], 422);
        }

        $mode = ModePaiement::tryFrom((string) ($data['mode'] ?? ''));
        if (null === $mode) {
            return new JsonResponse(['error' => 'Mode invalide : '.implode(', ', array_map(static fn (ModePaiement $m): string => $m->value, ModePaiement::cases())).'.'], 422);
        }

        $aujourdhui = new \DateTimeImmutable('today');
        $date = $aujourdhui;
        if (isset($data['datePaiement'])) {
            $date = \is_string($data['datePaiement']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $data['datePaiement']) : false;
            if (false === $date || $date->format('Y-m-d') !== $data['datePaiement'] || $date > $aujourdhui) {
                return new JsonResponse(['error' => 'Date de paiement invalide (AAAA-MM-JJ, pas dans le futur).'], 422);
            }
        }

        $reference = $this->texte($data['reference'] ?? null, 100);
        $verseur = $this->texte($data['verseur'] ?? null, 150);
        if (false === $reference || false === $verseur) {
            return new JsonResponse(['error' => 'Référence (100 caractères) ou nom du verseur (150) invalide.'], 422);
        }

        return $this->tenantEntityManager->wrapInTransaction(function () use ($inscriptionId, $fraisId, $montant, $mode, $date, $reference, $verseur, $utilisateur): JsonResponse {
            // Verrou sur l'inscription : deux encaissements simultanés ne peuvent pas dépasser ensemble le reste à payer.
            $inscription = $this->tenantEntityManager->find(Inscription::class, $inscriptionId, LockMode::PESSIMISTIC_WRITE);
            $frais = $this->tenantEntityManager->find(Frais::class, $fraisId);
            if (null === $inscription || null === $frais) {
                return new JsonResponse(['error' => 'Inscription ou ligne de frais introuvable.'], 422);
            }
            if ($frais->getAnnee()?->getId() !== $inscription->getAnnee()->getId() || !$frais->concerne($inscription->getClasse()->getNiveau())) {
                return new JsonResponse(['error' => 'Cette ligne de frais ne concerne pas cet élève (autre année ou autre niveau).'], 422);
            }

            $ligne = array_values(array_filter(
                $this->situations->pour($inscription)['lignes'],
                static fn (array $l): bool => $l['frais'] === $frais->getId(),
            ))[0];
            if ($montant > $ligne['reste']) {
                return new JsonResponse(['error' => sprintf('Le montant dépasse le reste à payer sur cette ligne (%d).', max(0, $ligne['reste'])), 'reste' => max(0, $ligne['reste'])], 422);
            }

            $paiement = new Paiement(
                $this->numeros->suivant($inscription->getAnnee()),
                $inscription,
                $frais,
                $montant,
                $mode,
                $date,
                $reference,
                $verseur,
                $utilisateur->getUserIdentifier(),
            );
            $this->tenantEntityManager->persist($paiement);
            $this->tenantEntityManager->flush();

            return new JsonResponse($this->situations->vuePaiement($paiement) + ['resteLigne' => $ligne['reste'] - $montant], 201);
        });
    }

    /** POST {"motif": "Erreur de saisie"} : directeur uniquement ; le reçu reste consultable, marqué ANNULÉ. */
    #[Route('/api/paiements/{id}/annuler', name: 'api_paiement_annuler', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_DIRECTEUR')]
    public function annuler(Paiement $paiement, Request $request, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $motif = \is_array($data) && \is_string($data['motif'] ?? null) ? trim($data['motif']) : '';
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 255) {
            return new JsonResponse(['error' => 'Motif d\'annulation requis (3 à 255 caractères).'], 422);
        }
        if (StatutPaiement::Annule === $paiement->getStatut()) {
            return new JsonResponse(['error' => 'Ce paiement est déjà annulé.'], 409);
        }

        $paiement->annuler($motif, $utilisateur->getUserIdentifier());
        $this->tenantEntityManager->flush();

        return new JsonResponse($this->situations->vuePaiement($paiement));
    }

    #[Route('/api/paiements/{id}/recu.pdf', name: 'api_paiement_recu_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::FINANCE))]
    public function recu(Paiement $paiement): Response
    {
        return new Response($this->recu->generer($paiement), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, strtolower($paiement->getNumero()).'.pdf'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Identifiant entier ou IRI (« /api/inscriptions/12 »). */
    private function identifiant(mixed $valeur): ?int
    {
        if (\is_int($valeur) && $valeur > 0) {
            return $valeur;
        }
        if (\is_string($valeur) && 1 === preg_match('#^(?:/[a-z_]+)*?/?(\d+)$#', $valeur, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /** @return string|null|false null si absent, false si invalide */
    private function texte(mixed $valeur, int $max): string|null|false
    {
        if (null === $valeur || '' === $valeur) {
            return null;
        }
        if (!\is_string($valeur) || mb_strlen(trim($valeur)) > $max) {
            return false;
        }

        return trim($valeur);
    }
}
