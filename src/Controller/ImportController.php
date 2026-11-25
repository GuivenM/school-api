<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\TypeInscription;
use App\Tenant\Import\ImportEleves;
use App\Tenant\Import\TableurException;
use App\Tenant\Import\TableurLecteur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Imports de données depuis un fichier CSV ou Excel (secrétariat et directeur). Aperçu par défaut ; écriture seulement avec confirmer=1. */
#[IsGranted(new Expression(Acces::ECRITURE))]
final class ImportController
{
    public function __construct(
        private readonly TableurLecteur $lecteur,
        private readonly ImportEleves $importEleves,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    /**
     * POST multipart : fichier (csv/xlsx), annee (id, facultatif : inscrit les élèves), classe (id, facultatif : classe par défaut),
     * type (type d'inscription par défaut, « nouvelle »), confirmer (1 pour écrire ; sinon aperçu).
     * Aperçu : 200 ; import réussi : 201 ; ligne invalide en confirmation : 422 sans aucune écriture.
     */
    #[Route('/api/imports/eleves', name: 'api_import_eleves', methods: ['POST'])]
    public function eleves(Request $request): JsonResponse
    {
        $fichier = $request->files->get('fichier');
        if (!$fichier instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            return new JsonResponse(['error' => 'Envoyez le fichier dans le champ « fichier » (multipart/form-data).'], 400);
        }

        $annee = null;
        if ('' !== (string) $request->request->get('annee', '')) {
            $annee = $this->tenantEntityManager->find(AnneeScolaire::class, $request->request->getInt('annee'));
            if (null === $annee) {
                return new JsonResponse(['error' => 'Année scolaire introuvable.'], 422);
            }
            if (!$annee->estModifiable()) {
                return new JsonResponse(['error' => 'Cette année scolaire est clôturée : plus d\'inscription possible.'], 422);
            }
        }

        $classe = null;
        if ('' !== (string) $request->request->get('classe', '')) {
            $classe = $this->tenantEntityManager->find(Classe::class, $request->request->getInt('classe'));
            if (null === $classe || null === $annee || $classe->getAnnee()?->getId() !== $annee->getId()) {
                return new JsonResponse(['error' => 'Classe introuvable ou d\'une autre année (indiquez aussi « annee »).'], 422);
            }
        }

        $type = TypeInscription::tryFrom((string) $request->request->get('type', 'nouvelle'));
        if (null === $type) {
            return new JsonResponse(['error' => 'Type d\'inscription inconnu.'], 422);
        }
        $confirmer = \in_array(strtolower((string) $request->request->get('confirmer', '0')), ['1', 'true', 'oui'], true);

        try {
            $rapport = $this->importEleves->executer($this->lecteur->lire($fichier), $annee, $classe, $type, $confirmer);
        } catch (TableurException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->statut());
        }

        $statut = 200;
        if ($confirmer) {
            $statut = $rapport['importe'] ? 201 : 422;
        }

        return new JsonResponse($rapport, $statut);
    }

    /** Fichier modèle à remplir (séparateur « ; », UTF-8 avec BOM : s'ouvre correctement dans Excel). */
    #[Route('/api/imports/eleves/modele.csv', name: 'api_import_eleves_modele', methods: ['GET'])]
    public function modele(): Response
    {
        $contenu = "\xEF\xBB\xBF".implode(';', ImportEleves::COLONNES)."\r\n"
            ."Koffi;Awa Marie;F;14/05/2012;Cotonou;Quartier Fidjrossè;;6e A;nouvelle;\r\n";

        return new Response($contenu, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'modele-import-eleves.csv'),
        ]);
    }
}
