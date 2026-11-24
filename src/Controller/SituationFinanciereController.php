<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\Inscription;
use App\Tenant\Finance\SituationFinanciere;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Situation financière d'un élève et liste des impayés (comptabilité et directeur). */
final class SituationFinanciereController
{
    public function __construct(
        private readonly SituationFinanciere $situations,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    #[Route('/api/inscriptions/{id}/situation-financiere', name: 'api_inscription_situation_financiere', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::FINANCE))]
    public function eleve(Inscription $inscription): JsonResponse
    {
        return new JsonResponse($this->situations->pour($inscription) + ['paiements' => $this->situations->paiements($inscription, false)]);
    }

    /** GET /api/annees_scolaires/{id}/impayes?classe=<id> */
    #[Route('/api/annees_scolaires/{id}/impayes', name: 'api_annee_impayes', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::FINANCE))]
    public function impayes(AnneeScolaire $annee, Request $request): JsonResponse
    {
        $classe = null;
        if ($request->query->has('classe')) {
            $classe = $this->tenantEntityManager->getRepository(Classe::class)->find($request->query->getInt('classe'));
            if (null === $classe || $classe->getAnnee()?->getId() !== $annee->getId()) {
                return new JsonResponse(['error' => 'Classe inconnue ou d\'une autre année scolaire.'], 400);
            }
        }

        return new JsonResponse($this->situations->impayes($annee, $classe));
    }
}
