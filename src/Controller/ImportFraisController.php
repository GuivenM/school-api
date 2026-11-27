<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Import\ImportFrais;
use App\Tenant\Import\TableurException;
use App\Tenant\Import\TableurLecteur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Import du barème des frais d'une année (directeur : comme la gestion du barème). Aperçu par défaut ; écriture avec confirmer=1. */
#[IsGranted(new Expression(Acces::ADMINISTRATION))]
final class ImportFraisController
{
    public function __construct(
        private readonly TableurLecteur $lecteur,
        private readonly ImportFrais $import,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    /** POST multipart : fichier (csv/xlsx), annee (identifiant, obligatoire), confirmer (1 pour écrire). Aperçu 200 ; import 201 ; erreur en confirmation 422. */
    #[Route('/api/imports/frais', name: 'api_import_frais', methods: ['POST'])]
    public function importer(Request $request): JsonResponse
    {
        $fichier = $request->files->get('fichier');
        if (!$fichier instanceof UploadedFile) {
            return new JsonResponse(['error' => 'Envoyez le fichier dans le champ « fichier » (multipart/form-data).'], 400);
        }
        $annee = $this->tenantEntityManager->find(AnneeScolaire::class, $request->request->getInt('annee'));
        if (null === $annee) {
            return new JsonResponse(['error' => 'Le champ « annee » (identifiant de l\'année scolaire) est requis.'], 422);
        }
        if (!$annee->estModifiable()) {
            return new JsonResponse(['error' => 'Cette année scolaire est clôturée : le barème n\'est plus modifiable.'], 422);
        }
        $confirmer = \in_array(strtolower((string) $request->request->get('confirmer', '0')), ['1', 'true', 'oui'], true);

        try {
            $rapport = $this->import->executer($this->lecteur->lire($fichier), $annee, $confirmer);
        } catch (TableurException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->statut());
        }

        return new JsonResponse($rapport, $confirmer ? ($rapport['importe'] ? 201 : 422) : 200);
    }

    #[Route('/api/imports/frais/modele.csv', name: 'api_import_frais_modele', methods: ['GET'])]
    public function modele(): Response
    {
        return new Response($this->import->modele(), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'modele-import-frais.csv'),
        ]);
    }
}
